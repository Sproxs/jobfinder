#!/usr/bin/env bash
# Die Prüfungen in bash -c '…' expandieren erst dort, nicht hier
# shellcheck disable=SC2016
#
# Spielt bin/deploy.sh gegen compose.prod.yaml durch, ohne SSH (#69): erster Start wie nach dem
# Server-Wizard, Deploy eines neuen Stands, Rollback ohne und mit Datenbank, Aufräumen der Dumps,
# Abbruch bei einem Fehler. Die Images kommen aus einer lokalen Registry, deploy.sh zieht sie also
# wirklich.
#
# Deployment ohne Unterbrechung (#153): Während eines Deployments schickt eine Schleife fortlaufend
# Anfragen, keine darf scheitern. Die Ereignisse von Docker belegen die Reihenfolge: Der neue
# app-Container startet, bevor der alte endet; worker und scheduler enden, bevor der neue startet.
# Ein Image, dessen app die Anmeldeseite nicht liefert, belegt den Rollback.
#
# Übergang vom Stand vor #153: Der Server startet mit der compose.prod.yaml, wie sie vor #153 auf
# main lag (.github/ci/compose.prod.vor-153.yaml, Caddyfile ohne Platzhalter für den Upstream). Das
# erste Deployment bringt wie der Workflow die neue compose.prod.yaml und deploy.sh mit, ersetzt
# caddy einmal und wechselt dann app.
#
# Voraussetzung: Produktions-Image jobfinder:ci (mit JOBFINDER_COMMIT), Ports 80, 443 und 5000 frei.
# Aufruf aus dem Projektordner:
#   .github/ci/deploy-test.sh

set -euo pipefail

PROJEKT=$(pwd)
REGISTRY_NAME=jobfinder-ci-registry
IMAGE=localhost:5000/jobfinder
DOMAIN=jobfinder.test
COMMIT_ALT=0000000000000000000000000000000000000a17
SERVER=$(mktemp -d)
export JOBFINDER_DIR="$SERVER"

pruefe() {
  local text="$1"; shift
  if "$@"; then
    printf 'OK   %s\n' "$text"
  else
    printf 'FEHL %s\n' "$text" >&2
    exit 1
  fi
}

compose() {
  (cd "$SERVER" && COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local docker compose "$@")
}

sql() {
  compose exec -T -u www-data app bin/console dbal:run-sql "$1"
}

aufraeumen() {
  local code=$?
  kill "${ANFRAGEN_PID:-}" "${EREIGNISSE_PID:-}" 2>/dev/null || true
  if (( code != 0 )); then
    compose logs --tail 50 || true
  fi
  compose down -v --remove-orphans >/dev/null 2>&1 || true
  docker rm -f "$REGISTRY_NAME" >/dev/null 2>&1 || true
  rm -rf "$SERVER"
  exit "$code"
}
trap aufraeumen EXIT

laeuft_mit() {
  local dienst id
  for dienst in app worker scheduler; do
    id=$(compose ps -q "$dienst")
    [[ -n "$id" ]] || return 1
    [[ "$(docker inspect -f '{{.State.Running}} {{.Config.Image}}' "$id")" == "true $IMAGE:$1" ]] || return 1
  done
}

tag_in_env() {
  [[ "$(grep -c '^JOBFINDER_IMAGE_TAG=' "$SERVER/.env.local")" == 1 ]] \
    && grep -qx "JOBFINDER_IMAGE_TAG=$1" "$SERVER/.env.local"
}

# Genau ein app-Container, auch kein gestoppter
ein_app_container() {
  [[ "$(compose ps -a -q app | wc -l)" == 1 && "$(compose ps -q --status running app | wc -l)" == 1 ]]
}

# IDs der laufenden Container von app, worker und scheduler
container_ids() {
  compose ps -q --status running app worker scheduler | sort
}

# Caddy leitet wieder an den Dienst app weiter, nicht mehr an einen einzelnen Container
caddy_im_normalzustand() {
  local konfiguration="" _
  # Nach einem caddy reload startet auch der Admin-Endpunkt neu: kurz wiederholen
  for _ in $(seq 1 25); do
    konfiguration=$(compose exec -T caddy wget -qO- http://127.0.0.1:2019/config/ 2>/dev/null) && break
    sleep 0.2
  done
  grep -q '"upstreams":\[{"dial":"app:80"}\]' <<<"$konfiguration"
}

# Schickt bis anfragen_ende fortlaufend Anfragen an die Anmeldeseite (über Caddy, per HTTPS) und
# schreibt pro Anfrage den HTTP-Status in eine Zeile; 000 heißt: keine Antwort.
ANFRAGEN_PID=
anfragen_start() {
  : > "$SERVER/anfragen.log"
  (
    while :; do
      code=$(curl -sS -o /dev/null -w '%{http_code}' --cacert "$DEPLOY_PRUEF_CA" --max-time 10 \
        --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/anmelden" 2>/dev/null) || true
      echo "${code:-000}" >> "$SERVER/anfragen.log"
      sleep 0.05
    done
  ) &
  ANFRAGEN_PID=$!
}

anfragen_ende() {
  kill "$ANFRAGEN_PID" 2>/dev/null || true
  wait "$ANFRAGEN_PID" 2>/dev/null || true
  ANFRAGEN_PID=
}

# Mindestens $1 Anfragen, alle mit 200 beantwortet
keine_anfrage_gescheitert() {
  local gesamt ok
  gesamt=$(wc -l < "$SERVER/anfragen.log")
  ok=$(grep -cx 200 "$SERVER/anfragen.log" || true)
  printf '     %s Anfragen, davon %s mit 200\n' "$gesamt" "$ok"
  if (( gesamt != ok )); then
    sort "$SERVER/anfragen.log" | uniq -c >&2
  fi
  (( gesamt >= $1 && gesamt == ok ))
}

# Schreibt bis ereignisse_ende mit, wann Container des Projekts starten und enden:
# „<Dienst> start|die“ pro Zeile, ohne die einmaligen Container von `compose run` (Migrations)
EREIGNISSE_PID=
ereignisse_start() {
  : > "$SERVER/ereignisse.log"
  docker events --filter label=com.docker.compose.project=jobfinder --filter type=container \
    --filter event=start --filter event=die \
    --format '{{index .Actor.Attributes "com.docker.compose.oneoff"}} {{index .Actor.Attributes "com.docker.compose.service"}} {{.Action}}' \
    > "$SERVER/ereignisse.roh" &
  EREIGNISSE_PID=$!
  # docker events meldet erst, was nach dem Verbinden geschieht
  sleep 1
}

ereignisse_ende() {
  sleep 1
  kill "$EREIGNISSE_PID" 2>/dev/null || true
  wait "$EREIGNISSE_PID" 2>/dev/null || true
  EREIGNISSE_PID=
  sed -n 's/^False //p' "$SERVER/ereignisse.roh" > "$SERVER/ereignisse.log"
}

# Reihenfolge der Ereignisse des Dienstes $1 ist genau $2, z. B. „die start“
ereignisse() {
  local folge
  folge=$(sed -n "s/^$1 //p" "$SERVER/ereignisse.log" | tr '\n' ' ')
  if [[ "${folge% }" == "$2" ]]; then
    return 0
  fi
  printf '     %s: erwartet „%s“, gelesen „%s“\n' "$1" "$2" "${folge% }" >&2
  return 1
}

commit_im_app() {
  [[ "$(compose exec -T app printenv JOBFINDER_COMMIT)" == "$1" ]]
}

# Keine Pipe aus `compose exec` in einen Leser, der vorzeitig aufhört (grep -q, head): Hört er
# auf, bevor docker compose exec alles geschrieben hat, endet docker compose exec mit Exit 255
# und pipefail macht die Prüfung rot, obwohl der Inhalt stimmt (#105). Deshalb die Ausgabe erst
# ganz einlesen und dann prüfen.

# Namen der Dumps vor einem Deploy, neueste zuerst
dumps() {
  compose exec -T app ls -1 /backups | grep '^vor-deploy-' | sort -r || true
}

# Name des neuesten Dumps vor einem Deploy (sed liest anders als head die ganze Liste)
neuester_dump() {
  dumps | sed -n 1p
}

ist_pg_dump() {
  compose exec -T -u www-data app pg_restore --list "/backups/$1" >/dev/null
}

# Der Dump $1 hat die Daten von einstellung und die Tabelle sessions, aber nicht deren Daten (#141)
ohne_sessions() {
  local inhalt
  inhalt=$(compose exec -T -u www-data app pg_restore --list "/backups/$1") || return 1
  grep -qE ' TABLE DATA public einstellung( |$)' <<<"$inhalt" \
    && grep -qE ' TABLE public sessions( |$)' <<<"$inhalt" \
    && ! grep -qE ' TABLE DATA public sessions( |$)' <<<"$inhalt"
}

# Wert der Einstellung ci_deploy ist genau $1 (eine Zelle der Tabelle von dbal:run-sql)
wert() {
  local ausgabe
  ausgabe=$(sql "SELECT wert FROM einstellung WHERE schluessel = 'ci_deploy'") || return 1
  if grep -qxE "[[:space:]]*$1[[:space:]]*" <<<"$ausgabe"; then
    return 0
  fi
  printf '     erwartet: %s, gelesen:\n%s\n' "$1" "$ausgabe" >&2
  return 1
}

# Die Dumps heißen nach der Sekunde. Ein Deploy beginnt deshalb frühestens in der Sekunde nach dem
# Ende des vorigen, dessen Dump davor liegt. Im Mittel 0,5 s statt einer festen Sekunde.
ende_letzter_deploy=0
deploy() {
  local code=0
  while (( $(date +%s) <= ende_letzter_deploy )); do sleep 0.1; done
  "$SERVER/deploy.sh" "$@" || code=$?
  ende_letzter_deploy=$(date +%s)
  return "$code"
}

COMMIT_NEU=$(docker image inspect -f '{{range .Config.Env}}{{println .}}{{end}}' jobfinder:ci | sed -n 's/^JOBFINDER_COMMIT=//p')
pruefe "jobfinder:ci trägt einen Commit" test -n "$COMMIT_NEU"

echo '── Registry mit zwei Ständen: alt und neu'
docker run -d --name "$REGISTRY_NAME" -p 5000:5000 registry:2 >/dev/null
for _ in $(seq 1 60); do curl -fsS http://localhost:5000/v2/ >/dev/null 2>&1 && break; sleep 0.5; done
echo '   Registry läuft'
docker tag jobfinder:ci "$IMAGE:neu"
printf 'FROM jobfinder:ci\nENV JOBFINDER_COMMIT=%s\n' "$COMMIT_ALT" | docker build -q -t "$IMAGE:alt" - >/dev/null
echo '   alt gebaut'
docker push -q "$IMAGE:neu" >/dev/null
echo '   neu gepusht'
docker push -q "$IMAGE:alt" >/dev/null
echo '   alt gepusht'
# Ein Stand, dessen app die Anmeldeseite nicht liefert (Nginx findet index.php nicht); bin/console
# und damit die Migrations laufen
printf 'FROM jobfinder:ci\nRUN rm /app/public/index.php\n' | docker build -q -t "$IMAGE:kaputt" - >/dev/null
docker push -q "$IMAGE:kaputt" >/dev/null
echo '   kaputt gebaut und gepusht'
# Nur noch in der Registry: deploy.sh muss sie ziehen
docker rmi "$IMAGE:neu" "$IMAGE:alt" "$IMAGE:kaputt" >/dev/null

echo '── Server wie nach bin/wizard-server.sh, erster Start mit alt und der compose.prod.yaml vor #153'
cp "$PROJEKT/.github/ci/compose.prod.vor-153.yaml" "$SERVER/compose.prod.yaml"
cat > "$SERVER/.env.local" <<EOF
APP_SECRET=$(openssl rand -hex 16)
POSTGRES_PASSWORD=$(openssl rand -hex 16)
JOBFINDER_DOMAIN=$DOMAIN
JOBFINDER_IMAGE=$IMAGE
CADDY_GLOBAL_OPTIONS=local_certs
JOBFINDER_IMAGE_TAG=alt
EOF
chmod 600 "$SERVER/.env.local"
compose pull --quiet
compose up -d --wait --wait-timeout 300
compose exec -T -u www-data app bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
for _ in $(seq 1 120); do
  compose cp caddy:/data/caddy/pki/authorities/local/root.crt "$SERVER/caddy-root.crt" >/dev/null 2>&1 && break
  sleep 0.5
done
export DEPLOY_PRUEF_CA="$SERVER/caddy-root.crt"
pruefe "erster Start läuft mit alt" laeuft_mit alt
sql "INSERT INTO einstellung (schluessel, wert) VALUES ('ci_deploy', 'start')"
# Eine Session, die in keinen Dump darf (#141)
sql "INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES ('ci_deploy', decode('78', 'hex'), 2147483647, 0)"
compose exec -T -u www-data app bin/console app:backup >/dev/null
woechentlich=$(compose exec -T app ls -1 /backups | grep '^jobfinder-')
pruefe "ein wöchentliches Backup liegt vor" test -n "$woechentlich"
pruefe "das wöchentliche Backup hat keine Sessions" ohne_sessions "$woechentlich"

echo '── Übergang vom Stand vor #153: das erste Deployment mit der neuen compose.prod.yaml ersetzt caddy'
pruefe "caddy läuft noch mit dem Caddyfile vor #153" bash -c '! grep -q JOBFINDER_APP_UPSTREAM <<<"$1"' _ \
  "$(compose exec -T caddy cat /etc/caddy/Caddyfile)"
# Wie der Workflow „Deployment“: compose.prod.yaml und deploy.sh vom ausgerollten Stand kopieren
cp "$PROJEKT/compose.prod.yaml" "$PROJEKT/bin/deploy.sh" "$SERVER/"
ereignisse_start
deploy alt 2>&1 | tee "$SERVER/deploy.log"
ende_letzter_deploy=$(date +%s)
ereignisse_ende
pruefe "läuft weiter mit alt" laeuft_mit alt
pruefe "caddy ist genau einmal ersetzt" ereignisse caddy 'die start'
pruefe "caddy läuft mit dem neuen Caddyfile" bash -c 'grep -q JOBFINDER_APP_UPSTREAM <<<"$1"' _ \
  "$(compose exec -T caddy cat /etc/caddy/Caddyfile)"
pruefe "deploy.sh hat Caddy danach auf den laufenden app-Container festgelegt" grep -q 'Caddy leitet nur an ' "$SERVER/deploy.log"
pruefe "app: der neue Container startet, danach endet der alte" ereignisse app 'start die'
pruefe "worker läuft nie doppelt: der alte endet, danach startet der neue" ereignisse worker 'die start'
pruefe "scheduler läuft nie doppelt: der alte endet, danach startet der neue" ereignisse scheduler 'die start'
pruefe "genau ein app-Container bleibt" ein_app_container
pruefe "Caddy leitet wieder an den Dienst app" caddy_im_normalzustand
pruefe "die Anmeldeseite antwortet über das ersetzte caddy" bash -c '
  curl -fsS --cacert "$1" --max-time 10 --resolve "$2:443:127.0.0.1" "https://$2/anmelden" | grep -c "<h1>Jobfinder</h1>" >/dev/null
' _ "$DEPLOY_PRUEF_CA" "$DOMAIN"
# Der Dump dieses Deployments zählt unten nicht mit
compose exec -T app sh -c 'rm -f /backups/vor-deploy-*.dump'

echo '── Deploy von neu, ohne Unterbrechung'
ereignisse_start
anfragen_start
# Hinter der Pipe läuft deploy in einer Subshell: Zeitstempel hier setzen
deploy neu 2>&1 | tee "$SERVER/deploy.log"
ende_letzter_deploy=$(date +%s)
anfragen_ende
ereignisse_ende
pruefe "app, worker und scheduler laufen mit neu" laeuft_mit neu
pruefe "während des Deployments ist keine Anfrage gescheitert" keine_anfrage_gescheitert 20
pruefe "app: der neue Container startet, danach endet der alte" ereignisse app 'start die'
pruefe "der neue app-Container wird erst nach dem Healthcheck in Caddy aktiv" bash -c '
  healthcheck=$(grep -n "Healthcheck: .* liefert die Anmeldeseite" "$1" | cut -d: -f1)
  aktiv=$(grep -n "Caddy leitet an " "$1" | cut -d: -f1)
  beendet=$(grep -n " beendet, nachdem seine laufenden Anfragen fertig waren" "$1" | cut -d: -f1)
  [[ -n "$healthcheck" && -n "$aktiv" && -n "$beendet" ]] && (( healthcheck < aktiv && aktiv < beendet ))
' _ "$SERVER/deploy.log"
pruefe "worker läuft nie doppelt: der alte endet, danach startet der neue" ereignisse worker 'die start'
pruefe "scheduler läuft nie doppelt: der alte endet, danach startet der neue" ereignisse scheduler 'die start'
pruefe "genau ein app-Container bleibt" ein_app_container
pruefe "Caddy leitet wieder an den Dienst app" caddy_im_normalzustand
pruefe "Tag steht genau einmal in .env.local" tag_in_env neu
pruefe ".env.local behält die Rechte 600" test "$(stat -c %a "$SERVER/.env.local")" = 600
pruefe "app meldet den Commit von neu" commit_im_app "$COMMIT_NEU"
pruefe "Migrations sind aktuell" compose exec -T -u www-data app bin/console doctrine:migrations:up-to-date
pruefe "ein Dump vor dem Deploy" test "$(dumps | wc -l)" = 1
pruefe "Name vor-deploy-<Datum>-<Uhrzeit>.dump" bash -c '[[ "$1" =~ ^vor-deploy-[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6}\.dump$ ]]' _ "$(neuester_dump)"
pruefe "der Dump gehört www-data (lesbar für app:backup:wiederherstellen)" \
  compose exec -T app sh -c "test \"\$(stat -c '%U %a' /backups/$(neuester_dump))\" = 'www-data 600'"
pruefe "der Dump ist ein pg_dump" ist_pg_dump "$(neuester_dump)"
pruefe "der Dump vor dem Deploy hat keine Sessions" ohne_sessions "$(neuester_dump)"
pruefe "das wöchentliche Backup ist unverändert" test "$(compose exec -T app ls -1 /backups | grep '^jobfinder-')" = "$woechentlich"

echo '── Rollback ohne Datenbank: deploy.sh alt'
deploy alt
pruefe "läuft wieder mit alt" laeuft_mit alt
pruefe "Tag alt in .env.local" tag_in_env alt
pruefe "app meldet den Commit von alt" commit_im_app "$COMMIT_ALT"
pruefe "zwei Dumps" test "$(dumps | wc -l)" = 2

echo '── Nur die letzten 3 Dumps bleiben'
aeltester=$(dumps | tail -n 1)
# Rest eines hart abgebrochenen Deployments: ein zweiter app-Container läuft noch
compose up -d --no-deps --no-recreate --scale app=2 app
pruefe "zwei app-Container laufen" test "$(compose ps -q --status running app | wc -l)" = 2
deploy neu
pruefe "läuft mit neu, der überzählige app-Container ist weg" laeuft_mit neu
pruefe "genau ein app-Container bleibt" ein_app_container
# Wartungsfenster (Konzept § 4.10): app, worker und scheduler stehen, das Deployment startet sie
compose stop app worker scheduler
deploy neu 2>&1 | tee "$SERVER/deploy.log"
ende_letzter_deploy=$(date +%s)
pruefe "ohne laufende app startet das Deployment sie ohne Wechsel" grep -q 'kein Wechsel ohne Unterbrechung' "$SERVER/deploy.log"
pruefe "drei Dumps" test "$(dumps | wc -l)" = 3
pruefe "der älteste ist weg" bash -c '! grep -qx "$1" <<<"$2"' _ "$aeltester" "$(dumps)"
pruefe "läuft mit neu" laeuft_mit neu
pruefe "genau ein app-Container bleibt" ein_app_container

echo '── Ein Fehler bricht ab, der Stand bleibt'
# Das Image zieht deploy.sh während des Dumps im Hintergrund; den Fehler meldet trotzdem Schritt 2
if ausgabe=$(deploy gibt-es-nicht 2>&1); then
  printf '%s\n' "$ausgabe"
  echo 'FEHL deploy.sh mit unbekanntem Tag endet ohne Fehler' >&2
  exit 1
fi
# deploy lief in einer Subshell und hat im Schritt 1 einen Dump geschrieben: Zeitstempel hier setzen
ende_letzter_deploy=$(date +%s)
printf '%s\n' "$ausgabe"
pruefe "Abbruch im Schritt 2 (Image ziehen)" grep -q 'abgebrochen im Schritt „2/6 Image ziehen“' <<<"$ausgabe"
pruefe "läuft weiter mit neu" laeuft_mit neu
pruefe "Tag neu bleibt in .env.local" tag_in_env neu
if "$SERVER/deploy.sh" 'neu; true'; then
  echo 'FEHL deploy.sh nimmt einen ungültigen Tag' >&2
  exit 1
fi
pruefe "ohne Tag zeigt es die Hilfe (Exit 2)" bash -c '"$1" >/dev/null 2>&1; test $? = 2' _ "$SERVER/deploy.sh"

echo '── Healthcheck des neuen app-Containers scheitert: der alte bleibt aktiv, Rollback'
ids_vorher=$(container_ids)
anfragen_start
if ausgabe=$(DEPLOY_HEALTH_FRIST=10 deploy kaputt 2>&1); then
  anfragen_ende
  printf '%s\n' "$ausgabe"
  echo 'FEHL deploy.sh endet ohne Fehler, obwohl die neue app die Anmeldeseite nicht liefert' >&2
  exit 1
fi
anfragen_ende
ende_letzter_deploy=$(date +%s)
printf '%s\n' "$ausgabe"
pruefe "der Healthcheck ist gescheitert" grep -q 'Healthcheck gescheitert' <<<"$ausgabe"
pruefe "Abbruch im Schritt 4 (app wechseln)" grep -q 'abgebrochen im Schritt „4/6 app wechseln“' <<<"$ausgabe"
pruefe "deploy.sh meldet den Rollback" grep -q 'Rollback: Der bisherige app-Container .* bleibt aktiv' <<<"$ausgabe"
pruefe "läuft weiter mit neu" laeuft_mit neu
pruefe "app, worker und scheduler sind dieselben Container wie vorher" test "$(container_ids)" = "$ids_vorher"
pruefe "der gescheiterte app-Container ist entfernt" ein_app_container
pruefe "Tag neu bleibt in .env.local" tag_in_env neu
pruefe "währenddessen ist keine Anfrage gescheitert" keine_anfrage_gescheitert 20
pruefe "Caddy leitet wieder an den Dienst app" caddy_im_normalzustand

echo '── Rollback mit Datenbank (README, Abschnitt Deployment)'
sql "UPDATE einstellung SET wert = 'vor-deploy' WHERE schluessel = 'ci_deploy'"
pruefe "Wert vor dem Deploy gesetzt" wert vor-deploy
dumps_vorher=$(dumps)
deploy alt
dump=$(neuester_dump)
pruefe "der neueste Dump ist der von diesem Deploy" bash -c '[[ -n "$1" ]] && ! grep -qx "$1" <<<"$2"' _ "$dump" "$dumps_vorher"
# Was der fehlerhafte Stand angerichtet hätte
sql "UPDATE einstellung SET wert = 'kaputt' WHERE schluessel = 'ci_deploy'"
pruefe "der fehlerhafte Stand hat die Daten geändert" wert kaputt
compose stop worker scheduler
compose exec -T -u www-data app bin/console app:backup:wiederherstellen "$dump" --force
deploy neu
pruefe "Daten vom Stand vor dem Deploy" wert vor-deploy
pruefe "läuft mit neu, worker und scheduler wieder an" laeuft_mit neu

echo '── Wöchentliches Backup räumt die Dumps vor einem Deploy nicht auf'
vorher=$(dumps)
compose exec -T -u www-data app bin/console app:backup >/dev/null
pruefe "Dumps vor dem Deploy unverändert" test "$(dumps)" = "$vorher"

echo 'Alles geprüft.'
