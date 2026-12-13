#!/usr/bin/env bash
# Die Prüfungen in bash -c '…' expandieren erst dort, nicht hier
# shellcheck disable=SC2016
#
# Spielt bin/deploy.sh gegen compose.prod.yaml durch, ohne SSH (#69): erster Start im Stand von
# vor #153 (.github/ci/vor-153/compose.prod.yaml), erster Deploy mit den neuen Dateien, Deploy eines
# neuen Stands, Rollback ohne und mit Datenbank, Aufräumen der Dumps, Abbruch bei einem Fehler. Die
# Images kommen aus einer lokalen Registry, deploy.sh zieht sie also wirklich.
#
# Deployment ohne Unterbrechung (#153): Während eines Deployments schickt eine Schleife fortlaufend
# Anfragen, keine darf scheitern. Die Ereignisse von Docker belegen die Reihenfolge: Das neue Paar
# aus web und app startet, bevor das bisherige endet; worker und scheduler enden, bevor der neue
# startet. Ein Image, dessen app die Anmeldeseite nicht liefert, belegt den Rollback. Eine Message,
# die beim Wechsel noch läuft, belegt, dass der Worker sie abschließt (Stoppfrist 5 Minuten).
#
# Übergang vom Stand vor #153: Der Server startet mit der compose.prod.yaml, wie sie vor #153 auf
# main lag (Caddyfile ohne Platzhalter für den Upstream, web und app ohne JOBFINDER_STAND). Das
# erste Deployment bringt wie der Workflow die neue compose.prod.yaml und deploy.sh mit, legt caddy
# neu an und ersetzt web und app einmal mit kurzer Unterbrechung; erst danach laufen Paare.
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
  kill "${ANFRAGEN_PID:-}" "${EREIGNISSE_PID:-}" "${SPERRE_PID:-}" "${FREIGABE_PID:-}" 2>/dev/null || true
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
  for dienst in app web worker scheduler; do
    id=$(compose ps -q "$dienst")
    [[ -n "$id" ]] || return 1
    [[ "$(docker inspect -f '{{.State.Running}} {{.Config.Image}}' "$id")" == "true $IMAGE:$1" ]] || return 1
  done
}

tag_in_env() {
  [[ "$(grep -c '^JOBFINDER_IMAGE_TAG=' "$SERVER/.env.local")" == 1 ]] \
    && grep -qx "JOBFINDER_IMAGE_TAG=$1" "$SERVER/.env.local"
}

# Die Anmeldeseite antwortet über Caddy (wie Schritt 6 von deploy.sh, hier ein Versuch)
anmeldeseite() {
  local seite
  seite=$(curl -fsS --max-time 10 --resolve "$DOMAIN:443:127.0.0.1" --cacert "$DEPLOY_PRUEF_CA" "https://$DOMAIN/anmelden") || return 1
  grep -q '<h1>Jobfinder</h1>' <<<"$seite"
}

# Das Caddyfile im laufenden Container caddy enthält den Text $1
caddyfile_hat() {
  local inhalt
  inhalt=$(compose exec -T caddy cat /etc/caddy/Caddyfile) || return 1
  grep -cF -- "$1" <<<"$inhalt" >/dev/null
}

# Genau ein Paar aus web und app, auch kein gestoppter Container
ein_paar() {
  local dienst
  for dienst in web app; do
    [[ "$(compose ps -a -q "$dienst" | wc -l)" == 1 && "$(compose ps -q --status running "$dienst" | wc -l)" == 1 ]] || return 1
  done
}

# web leitet an das app mit dem Stand $1 weiter, und das laufende app trägt den Alias dazu
web_und_app_zum_stand() {
  local konfiguration aliase
  konfiguration=$(compose exec -T web cat /etc/nginx/sites-available/default) || return 1
  aliase=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{join .Aliases " "}}{{end}}' "$(compose ps -q app)") || return 1
  grep -cF "set \$jobfinder_fpm app-stand-$1:9000;" <<<"$konfiguration" >/dev/null \
    && grep -cw "app-stand-$1" <<<"$aliase" >/dev/null
}

stand_in_env() {
  [[ "$(grep -c '^JOBFINDER_STAND=' "$SERVER/.env.local")" == 1 ]] \
    && grep -qx "JOBFINDER_STAND=$1" "$SERVER/.env.local"
}

# IDs der laufenden Container von web, app, worker und scheduler
container_ids() {
  compose ps -q --status running web app worker scheduler | sort
}

# Caddy leitet wieder an den Dienst web weiter, nicht mehr an einen einzelnen Container
caddy_im_normalzustand() {
  local konfiguration="" _
  # Nach einem caddy reload startet auch der Admin-Endpunkt neu: kurz wiederholen
  for _ in $(seq 1 25); do
    konfiguration=$(compose exec -T caddy wget -qO- http://127.0.0.1:2019/config/ 2>/dev/null) && break
    sleep 0.2
  done
  grep -q '"upstreams":\[{"dial":"web:80"}\]' <<<"$konfiguration"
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

# Schreibt bis ereignisse_ende mit, wann Container des Projekts starten, das Stoppsignal bekommen
# und enden. ereignisse.roh: „<Zeit in ns> <Dienst> start|kill|die <Exit-Code bei die>“ pro Zeile,
# ohne die einmaligen Container von `compose run` (Migrations). ereignisse.log enthält daraus nur
# „<Dienst> start|die“.
EREIGNISSE_PID=
ereignisse_start() {
  : > "$SERVER/ereignisse.log"
  docker events --filter label=com.docker.compose.project=jobfinder --filter type=container \
    --filter event=start --filter event=kill --filter event=die \
    --format '{{index .Actor.Attributes "com.docker.compose.oneoff"}} {{.TimeNano}} {{index .Actor.Attributes "com.docker.compose.service"}} {{.Action}} {{index .Actor.Attributes "exitCode"}}' \
    > "$SERVER/ereignisse.alle" &
  EREIGNISSE_PID=$!
  # docker events meldet erst, was nach dem Verbinden geschieht
  sleep 1
}

ereignisse_ende() {
  sleep 1
  kill "$EREIGNISSE_PID" 2>/dev/null || true
  wait "$EREIGNISSE_PID" 2>/dev/null || true
  EREIGNISSE_PID=
  sed -n 's/^False //p' "$SERVER/ereignisse.alle" > "$SERVER/ereignisse.roh"
  awk '$3 != "kill" { print $2, $3 }' "$SERVER/ereignisse.roh" > "$SERVER/ereignisse.log"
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

# Im Protokoll $1 von deploy.sh stehen die Zeilen mit den Mustern $2, $3, … in dieser Reihenfolge
reihenfolge_im_protokoll() {
  local datei="$1" muster zeile letzte=0
  shift
  for muster in "$@"; do
    zeile=$(grep -n -m 1 -- "$muster" "$datei" | cut -d: -f1)
    if [[ -z "$zeile" ]] || (( zeile <= letzte )); then
      printf '     fehlt oder zu früh: %s\n' "$muster" >&2
      return 1
    fi
    letzte=$zeile
  done
}

# Führt SQL im Container db aus (psql), ohne Kopfzeile und Ausrichtung
psql_db() {
  # Die $-Ausdrücke expandiert erst die Shell im Container
  compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -qAt -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "$1"' sh "$1"
}

# Der Worker hat zwischen Stoppsignal und Ende mehr als $1 Sekunden gebraucht und ist mit Exit-Code 0
# geendet (aus ereignisse.roh; das erste kill ist das Stoppsignal von docker compose stop)
worker_hat_abgeschlossen() {
  local signal ende code
  signal=$(awk '$2 == "worker" && $3 == "kill" { print $1; exit }' "$SERVER/ereignisse.roh")
  read -r ende code < <(awk '$2 == "worker" && $3 == "die" { print $1, $4; exit }' "$SERVER/ereignisse.roh")
  [[ -n "$signal" && -n "$ende" ]] || return 1
  printf '     worker: %s s zwischen Stoppsignal und Ende, Exit-Code %s\n' "$(( (ende - signal) / 1000000000 ))" "$code"
  (( ende - signal > $1 * 1000000000 )) && [[ "$code" == 0 ]]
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
# Ein Stand von vor #157: nginx und php-fpm in einem Container, Standardbefehl supervisord (hier
# ein Skript dieses Namens statt des echten Supervisors). deploy.sh muss den Stand ablehnen.
docker build -q -t "$IMAGE:vor-157" - >/dev/null <<'EOF'
FROM jobfinder:ci
RUN printf '#!/bin/sh\nphp-fpm -D\nexec nginx -g "daemon off;"\n' > /usr/local/bin/supervisord \
    && chmod 755 /usr/local/bin/supervisord
CMD ["supervisord", "-n"]
EOF
docker push -q "$IMAGE:vor-157" >/dev/null
echo '   vor-157 gepusht'
# Ein Stand, dessen app die Anmeldeseite nicht liefert (php-fpm findet index.php nicht); bin/console
# und damit die Migrations laufen
printf 'FROM jobfinder:ci\nRUN rm /app/public/index.php\n' | docker build -q -t "$IMAGE:kaputt" - >/dev/null
docker push -q "$IMAGE:kaputt" >/dev/null
echo '   kaputt gebaut und gepusht'
# Nur noch in der Registry: deploy.sh muss sie ziehen
docker rmi "$IMAGE:neu" "$IMAGE:alt" "$IMAGE:vor-157" "$IMAGE:kaputt" >/dev/null

echo '── Server im Stand von vor #153 (web und app ohne JOBFINDER_STAND), erster Start mit alt'
cp "$PROJEKT/.github/ci/vor-153/compose.prod.yaml" "$SERVER/compose.prod.yaml"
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
# DIAGNOSE #187 (vorläufig)
belegte_ports() {
  echo "     ip_local_port_range: $(cat /proc/sys/net/ipv4/ip_local_port_range)  reserviert: $(cat /proc/sys/net/ipv4/ip_local_reserved_ports)"
  sudo -n ss -Htuanp '( sport = :80 or sport = :443 or sport = :5000 )' 2>/dev/null || ss -Htuanp '( sport = :80 or sport = :443 or sport = :5000 )' || true
}
echo '   Sockets auf den Ports 80, 443, 5000 vor dem Start:'
belegte_ports
if ! compose up -d --wait --wait-timeout 300; then
  echo '   Sockets auf den Ports 80, 443, 5000 nach dem gescheiterten Start:'
  belegte_ports
  sudo -n lsof -nP -i :443 || true
  docker ps -a
  ps -eo pid,ppid,user,lstart,cmd | grep -v ' \[' || true
  exit 1
fi
compose exec -T -u www-data app bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
for _ in $(seq 1 120); do
  compose cp caddy:/data/caddy/pki/authorities/local/root.crt "$SERVER/caddy-root.crt" >/dev/null 2>&1 && break
  sleep 0.5
done
export DEPLOY_PRUEF_CA="$SERVER/caddy-root.crt"
pruefe "caddy läuft mit dem Caddyfile von vor #153" caddyfile_hat 'reverse_proxy web:80'
pruefe "die Anmeldeseite antwortet im Stand von vor #153" anmeldeseite
caddy_vor_153=$(compose ps -q caddy)

echo '── Erster Deploy nach #153: neue compose.prod.yaml und neues deploy.sh, Deploy von alt'
# Wie der Workflow „Deployment“: beide Dateien ersetzen, dann deploy.sh. Compose legt caddy wegen des
# geänderten Caddyfiles allein nicht neu an; deploy.sh sorgt dafür (JOBFINDER_CADDYFILE_STAND).
# web und app von vor #153 bilden noch kein Paar: Dieses eine Mal ersetzt deploy.sh sie ohne Wechsel.
cp "$PROJEKT/compose.prod.yaml" "$PROJEKT/bin/deploy.sh" "$SERVER/"
ereignisse_start
deploy alt 2>&1 | tee "$SERVER/deploy.log"
# Hinter der Pipe läuft deploy in einer Subshell: Zeitstempel hier setzen
ende_letzter_deploy=$(date +%s)
ereignisse_ende
pruefe "app, web, worker und scheduler laufen mit alt" laeuft_mit alt
pruefe "caddy ist neu angelegt" test "$(compose ps -q caddy)" != "$caddy_vor_153"
pruefe "caddy ist genau einmal ersetzt" ereignisse caddy 'die start'
pruefe "caddy läuft mit dem neuen Caddyfile" caddyfile_hat 'reverse_proxy {$JOBFINDER_WEB_UPSTREAM:web:80} {'
pruefe "Caddy leitet an den Dienst web" caddy_im_normalzustand
pruefe "web und app sind dieses eine Mal ohne Wechsel ersetzt" grep -q 'kein Wechsel ohne Unterbrechung' "$SERVER/deploy.log"
pruefe "genau ein Paar aus web und app bleibt" ein_paar
pruefe "Stand 1 steht genau einmal in .env.local" stand_in_env 1
pruefe "web leitet an das app zum Stand 1" web_und_app_zum_stand 1
pruefe "worker läuft nie doppelt: der alte endet, danach startet der neue" ereignisse worker 'die start'
pruefe "scheduler läuft nie doppelt: der alte endet, danach startet der neue" ereignisse scheduler 'die start'
pruefe "der Worker hat beim Stoppen 5 Minuten" \
  test "$(docker inspect -f '{{.Config.StopTimeout}}' "$(compose ps -q worker)")" = 300
pruefe "die Anmeldeseite antwortet" anmeldeseite
pruefe "Stand des Caddyfiles steht genau einmal in .env.local" \
  test "$(grep -cE '^JOBFINDER_CADDYFILE_STAND=[0-9a-f]{16}$' "$SERVER/.env.local")" = 1
pruefe "ein Dump vor dem Deploy" test "$(dumps | wc -l)" = 1
caddy_nach_153=$(compose ps -q caddy)
sql "INSERT INTO einstellung (schluessel, wert) VALUES ('ci_deploy', 'start')"
# Eine Session, die in keinen Dump darf (#141)
sql "INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES ('ci_deploy', decode('78', 'hex'), 2147483647, 0)"
compose exec -T -u www-data app bin/console app:backup >/dev/null
woechentlich=$(compose exec -T app ls -1 /backups | grep '^jobfinder-')
pruefe "ein wöchentliches Backup liegt vor" test -n "$woechentlich"
pruefe "das wöchentliche Backup hat keine Sessions" ohne_sessions "$woechentlich"

echo '── Deploy von neu, ohne Unterbrechung'
ereignisse_start
anfragen_start
deploy neu 2>&1 | tee "$SERVER/deploy.log"
ende_letzter_deploy=$(date +%s)
anfragen_ende
ereignisse_ende
pruefe "app, web, worker und scheduler laufen mit neu" laeuft_mit neu
pruefe "während des Deployments ist keine Anfrage gescheitert" keine_anfrage_gescheitert 20
pruefe "web: der neue Container startet, danach endet der alte" ereignisse web 'start die'
pruefe "app: der neue Container startet, danach endet der alte" ereignisse app 'start die'
pruefe "das neue Paar wird erst nach dem Healthcheck in Caddy aktiv, danach endet das bisherige" \
  reihenfolge_im_protokoll "$SERVER/deploy.log" 'Caddy leitet nur an ' 'Healthcheck: .* liefert mit .* die Anmeldeseite' \
  'Caddy leitet an ' ' beendet, nachdem ihre laufenden Anfragen fertig waren'
pruefe "worker läuft nie doppelt: der alte endet, danach startet der neue" ereignisse worker 'die start'
pruefe "scheduler läuft nie doppelt: der alte endet, danach startet der neue" ereignisse scheduler 'die start'
pruefe "genau ein Paar aus web und app bleibt" ein_paar
pruefe "Stand 2 steht genau einmal in .env.local" stand_in_env 2
pruefe "web leitet an das app zum Stand 2" web_und_app_zum_stand 2
pruefe "Caddy leitet wieder an den Dienst web" caddy_im_normalzustand
# Was deploy.sh angelegt hat, passt zu compose.prod.yaml und .env.local: Compose ersetzt nichts
ids_vorher=$(compose ps -q | sort)
compose up -d
pruefe "ein docker compose up von Hand ersetzt danach keinen Container" test "$(compose ps -q | sort)" = "$ids_vorher"
pruefe "Tag steht genau einmal in .env.local" tag_in_env neu
pruefe ".env.local behält die Rechte 600" test "$(stat -c %a "$SERVER/.env.local")" = 600
pruefe "app meldet den Commit von neu" commit_im_app "$COMMIT_NEU"
pruefe "Migrations sind aktuell" compose exec -T -u www-data app bin/console doctrine:migrations:up-to-date
pruefe "caddy läuft weiter (Caddyfile unverändert)" test "$(compose ps -q caddy)" = "$caddy_nach_153"
pruefe "zwei Dumps" test "$(dumps | wc -l)" = 2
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
pruefe "drei Dumps" test "$(dumps | wc -l)" = 3

echo '── Nur die letzten 3 Dumps bleiben'
aeltester=$(dumps | tail -n 1)
# Rest eines hart abgebrochenen Deployments: ein zweites Paar aus web und app läuft noch
(cd "$SERVER" && JOBFINDER_STAND=abgebrochen COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local \
  docker compose up -d --no-deps --no-recreate --scale app=2 --scale web=2 app web)
pruefe "zwei Paare aus web und app laufen" test "$(compose ps -q --status running web app | wc -l)" = 4
anfragen_start
deploy neu
anfragen_ende
pruefe "läuft mit neu" laeuft_mit neu
pruefe "das überzählige Paar ist weg, genau ein Paar bleibt" ein_paar
pruefe "währenddessen ist keine Anfrage gescheitert" keine_anfrage_gescheitert 20
# Wartungsfenster (Konzept § 4.10): app, worker und scheduler stehen, das Deployment startet sie
compose stop app worker scheduler
deploy neu 2>&1 | tee "$SERVER/deploy.log"
ende_letzter_deploy=$(date +%s)
pruefe "ohne laufende app startet das Deployment web und app ohne Wechsel" grep -q 'kein Wechsel ohne Unterbrechung' "$SERVER/deploy.log"
pruefe "drei Dumps" test "$(dumps | wc -l)" = 3
pruefe "der älteste ist weg" bash -c '! grep -qx "$1" <<<"$2"' _ "$aeltester" "$(dumps)"
pruefe "läuft mit neu" laeuft_mit neu
pruefe "genau ein Paar aus web und app bleibt" ein_paar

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
# Ein Image von vor #157 passt nicht zum Dienst web: Abbruch, bevor sich etwas ändert
if ausgabe=$(deploy vor-157 2>&1); then
  printf '%s\n' "$ausgabe"
  echo 'FEHL deploy.sh rollt ein Image von vor #157 aus' >&2
  exit 1
fi
ende_letzter_deploy=$(date +%s)
printf '%s\n' "$ausgabe"
pruefe "Abbruch im Schritt 2 bei einem Image mit Supervisor" grep -q 'abgebrochen im Schritt „2/6 Image ziehen“' <<<"$ausgabe"
pruefe "die Meldung nennt den Grund" grep -q 'Stand von vor #157' <<<"$ausgabe"
pruefe "läuft weiter mit neu" laeuft_mit neu
pruefe "Tag neu bleibt in .env.local" tag_in_env neu
if "$SERVER/deploy.sh" 'neu; true'; then
  echo 'FEHL deploy.sh nimmt einen ungültigen Tag' >&2
  exit 1
fi
pruefe "ohne Tag zeigt es die Hilfe (Exit 2)" bash -c '"$1" >/dev/null 2>&1; test $? = 2' _ "$SERVER/deploy.sh"

echo '── Healthcheck des neuen Paars scheitert: das bisherige bleibt aktiv, Rollback'
# Leitete das bisherige web auch an das neue app weiter, scheiterten hier Anfragen (404 vom neuen app)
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
pruefe "Abbruch im Schritt 4 (web und app wechseln)" grep -q 'abgebrochen im Schritt „4/6 web und app wechseln“' <<<"$ausgabe"
pruefe "deploy.sh meldet den Rollback" grep -q 'Rollback: Das bisherige Paar aus web und app .* bleibt aktiv' <<<"$ausgabe"
pruefe "läuft weiter mit neu" laeuft_mit neu
pruefe "web, app, worker und scheduler sind dieselben Container wie vorher" test "$(container_ids)" = "$ids_vorher"
pruefe "das gescheiterte Paar ist entfernt" ein_paar
pruefe "Tag neu bleibt in .env.local" tag_in_env neu
pruefe "währenddessen ist keine Anfrage gescheitert" keine_anfrage_gescheitert 20
pruefe "Caddy leitet wieder an den Dienst web" caddy_im_normalzustand

echo '── Der Worker schließt eine Message ab, die beim Wechsel noch läuft (länger als 10 s)'
# Eine Heartbeat-Message, deren Handler an einer Zeilensperre hängt: Eine zweite Verbindung hält die
# Zeile scheduler_heartbeat in einstellung gesperrt, bis der Worker sein Stoppsignal seit 13 s hat.
# Mit den 10 s, die Docker ohne Stoppfrist wartet, wäre er dann schon hart beendet (Exit-Code 137)
# und die Message liefe später noch einmal.
psql_db "INSERT INTO einstellung (schluessel, wert) VALUES ('scheduler_heartbeat', 'ci-sperre')
  ON CONFLICT (schluessel) DO UPDATE SET wert = EXCLUDED.wert" >/dev/null
compose exec -T db sh -c 'PGAPPNAME=ci-sperre psql -q -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "
  BEGIN; SELECT 1 FROM einstellung WHERE schluessel = \$\$scheduler_heartbeat\$\$ FOR UPDATE; SELECT pg_sleep(600);"' >/dev/null 2>&1 &
SPERRE_PID=$!
gesperrt() {
  local _
  for _ in $(seq 1 50); do
    [[ "$(psql_db "SELECT count(*) FROM pg_stat_activity WHERE application_name = 'ci-sperre' AND query LIKE '%pg_sleep%'")" == 1 ]] && return 0
    sleep 0.2
  done
  return 1
}
pruefe "die Zeile scheduler_heartbeat ist gesperrt" gesperrt
# Der Worker wartet auf eine Benachrichtigung von PostgreSQL (pg_notify) und sieht sonst nur einmal
# pro Minute nach (check_delayed_interval). Er hört zu, sobald er nach einer leeren Abfrage
# LISTEN "messenger_messages" ausgeführt hat; ab dann hält PostgreSQL jede Benachrichtigung für ihn
# bereit, auch wenn er sie erst bei der nächsten Abfrage abholt. Davor ginge sie verloren.
zuhoerend() {
  local _
  for _ in $(seq 1 50); do
    [[ "$(psql_db "SELECT count(*) FROM pg_stat_activity WHERE state = 'idle' AND query LIKE 'LISTEN \"messenger_messages\"%'")" -ge 1 ]] && return 0
    sleep 0.2
  done
  return 1
}
pruefe "der Worker hört auf Benachrichtigungen" zuhoerend
# Die Message so, wie der Messenger sie in den Transport schreibt (PhpSerializer, Doctrine-Transport
# 7.4): Zeitstempel auf die Sekunde abgeschnitten (PHP formatiert ohne Bruchteil) und genau eine
# Benachrichtigung in derselben Transaktion wie das Einfügen, wie in Produktion.
# Ursache von #180: Der Test schrieb früher now(). Die Spalten haben TIMESTAMP(0), PostgreSQL rundet
# dort ab ,5 auf die nächste Sekunde, available_at lag dann in der Zukunft. Fragte der Worker auf die
# Benachrichtigung hin noch vor dieser Sekunde nach, fand er nichts, hatte die Benachrichtigung
# verbraucht und sah erst nach einer Minute wieder nach. Wiederholen: hier now() statt
# date_trunc('second', now()) einsetzen und kurz vor einer halben Sekunde einfügen (PROGRESS.md, #180).
nachricht=$(compose exec -T app php -r '
  require "/app/vendor/autoload.php";
  echo addslashes(serialize(new Symfony\Component\Messenger\Envelope(new App\Message\Heartbeat())));
')
message_id=$(psql_db "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at)
  VALUES (\$ci\$${nachricht}\$ci\$, '[]', 'default', date_trunc('second', now() AT TIME ZONE 'UTC'),
    date_trunc('second', now() AT TIME ZONE 'UTC')) RETURNING id;
  SELECT pg_notify('messenger_messages', 'default')")
pruefe "die Message liegt im Transport" bash -c '[[ "$1" =~ ^[0-9]+$ ]]' _ "$message_id"
in_arbeit() {
  local _
  for _ in $(seq 1 100); do
    [[ "$(psql_db "SELECT count(*) FROM messenger_messages WHERE id = $message_id AND delivered_at IS NOT NULL")" == 1 ]] && return 0
    sleep 0.2
  done
  return 1
}
pruefe "der Worker verarbeitet die Message und hängt an der Sperre" in_arbeit
ereignisse_start
# Gibt die Sperre 13 s nach dem Stoppsignal an den Worker frei
(
  until grep -q ' worker kill' "$SERVER/ereignisse.alle"; do sleep 0.2; done
  sleep 13
  psql_db "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = 'ci-sperre'" >/dev/null
) &
FREIGABE_PID=$!
anfragen_start
deploy neu 2>&1 | tee "$SERVER/deploy.log"
ende_letzter_deploy=$(date +%s)
anfragen_ende
ereignisse_ende
wait "$FREIGABE_PID" "$SPERRE_PID" 2>/dev/null || true
FREIGABE_PID=
SPERRE_PID=
pruefe "der Worker hat die Message nach mehr als 10 s abgeschlossen und ist sauber geendet" worker_hat_abgeschlossen 10
pruefe "deploy.sh meldet kein hartes Ende des Workers" bash -c '! grep -q "hart beendet" "$1"' _ "$SERVER/deploy.log"
pruefe "die Message ist verarbeitet und aus dem Transport gelöscht" \
  test "$(psql_db "SELECT count(*) FROM messenger_messages WHERE id = $message_id")" = 0
pruefe "der Handler hat den Heartbeat geschrieben" \
  test "$(psql_db "SELECT count(*) FROM einstellung WHERE schluessel = 'scheduler_heartbeat' AND wert <> 'ci-sperre'")" = 1
pruefe "keine Message im Failure-Transport" \
  test "$(psql_db "SELECT count(*) FROM messenger_messages WHERE queue_name = 'failed'")" = 0
pruefe "worker läuft nie doppelt: der alte endet, danach startet der neue" ereignisse worker 'die start'
pruefe "die Seite blieb währenddessen erreichbar" keine_anfrage_gescheitert 50
pruefe "läuft mit neu" laeuft_mit neu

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
