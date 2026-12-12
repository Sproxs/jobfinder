#!/usr/bin/env bash
# Die Prüfungen in bash -c '…' expandieren erst dort, nicht hier
# shellcheck disable=SC2016
#
# Spielt bin/deploy.sh gegen compose.prod.yaml durch, ohne SSH (#69): erster Start im Aufbau von
# vor #157 (.github/ci/vor-157/compose.prod.yaml), erster Deploy mit den neuen Dateien, Deploy eines
# neuen Stands, Rollback ohne und mit Datenbank, Aufräumen der Dumps, Abbruch bei einem Fehler. Die Images kommen aus einer lokalen Registry, deploy.sh zieht sie also
# wirklich.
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

# Die Anmeldeseite antwortet über Caddy (wie Schritt 5 von deploy.sh, hier ein Versuch)
anmeldeseite() {
  local seite
  seite=$(curl -fsS --max-time 10 --resolve "$DOMAIN:443:127.0.0.1" --cacert "$DEPLOY_PRUEF_CA" "https://$DOMAIN/anmelden") || return 1
  grep -q '<h1>Jobfinder</h1>' <<<"$seite"
}

# Das Caddyfile im laufenden Container caddy leitet an $1 weiter (app vor #157, web danach)
caddy_leitet_an() {
  local inhalt
  inhalt=$(compose exec -T caddy cat /etc/caddy/Caddyfile) || return 1
  grep -qE "^[[:space:]]*reverse_proxy $1:80[[:space:]]*$" <<<"$inhalt"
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
# Ein Stand von vor #157: nginx und php-fpm in einem Container, Standardbefehl supervisord. Statt des
# echten Supervisors startet ein Skript dieses Namens beide; nginx findet php-fpm unter dem Namen
# „app“, also im eigenen Container. Damit beginnt der Test, und deploy.sh muss den Stand ablehnen.
docker build -q -t "$IMAGE:vor-157" - >/dev/null <<'EOF'
FROM jobfinder:ci
RUN printf '#!/bin/sh\nphp-fpm -D\nexec nginx -g "daemon off;"\n' > /usr/local/bin/supervisord \
    && chmod 755 /usr/local/bin/supervisord
CMD ["supervisord", "-n"]
EOF
docker push -q "$IMAGE:vor-157" >/dev/null
echo '   vor-157 gepusht'
# Nur noch in der Registry: deploy.sh muss sie ziehen
docker rmi "$IMAGE:neu" "$IMAGE:alt" "$IMAGE:vor-157" >/dev/null

echo '── Server im Aufbau von vor #157 (Caddy leitet an app), erster Start mit vor-157'
cp "$PROJEKT/.github/ci/vor-157/compose.prod.yaml" "$SERVER/compose.prod.yaml"
cat > "$SERVER/.env.local" <<EOF
APP_SECRET=$(openssl rand -hex 16)
POSTGRES_PASSWORD=$(openssl rand -hex 16)
JOBFINDER_DOMAIN=$DOMAIN
JOBFINDER_IMAGE=$IMAGE
CADDY_GLOBAL_OPTIONS=local_certs
JOBFINDER_IMAGE_TAG=vor-157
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
pruefe "kein Container web" test -z "$(compose ps -a -q web 2>/dev/null)"
pruefe "Caddy leitet an app weiter" caddy_leitet_an app
pruefe "die Anmeldeseite antwortet im alten Aufbau" anmeldeseite
caddy_vor_157=$(compose ps -q caddy)

echo '── Erster Deploy nach #157: neue compose.prod.yaml und neues deploy.sh, Deploy von alt'
# Wie der Workflow „Deployment“: beide Dateien ersetzen, dann deploy.sh. Compose legt caddy wegen des
# geänderten Caddyfiles allein nicht neu an; deploy.sh sorgt dafür (JOBFINDER_CADDYFILE_STAND).
cp "$PROJEKT/compose.prod.yaml" "$PROJEKT/bin/deploy.sh" "$SERVER/"
deploy alt
pruefe "app, web, worker und scheduler laufen mit alt" laeuft_mit alt
pruefe "caddy ist neu angelegt" test "$(compose ps -q caddy)" != "$caddy_vor_157"
pruefe "Caddy leitet an web weiter" caddy_leitet_an web
pruefe "die Anmeldeseite antwortet" anmeldeseite
pruefe "Stand des Caddyfiles steht genau einmal in .env.local" \
  test "$(grep -cE '^JOBFINDER_CADDYFILE_STAND=[0-9a-f]{16}$' "$SERVER/.env.local")" = 1
pruefe "ein Dump vor dem Deploy" test "$(dumps | wc -l)" = 1
caddy_nach_157=$(compose ps -q caddy)
sql "INSERT INTO einstellung (schluessel, wert) VALUES ('ci_deploy', 'start')"
# Eine Session, die in keinen Dump darf (#141)
sql "INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES ('ci_deploy', decode('78', 'hex'), 2147483647, 0)"
compose exec -T -u www-data app bin/console app:backup >/dev/null
woechentlich=$(compose exec -T app ls -1 /backups | grep '^jobfinder-')
pruefe "ein wöchentliches Backup liegt vor" test -n "$woechentlich"
pruefe "das wöchentliche Backup hat keine Sessions" ohne_sessions "$woechentlich"

echo '── Deploy von neu'
deploy neu
pruefe "app, web, worker und scheduler laufen mit neu" laeuft_mit neu
pruefe "Tag steht genau einmal in .env.local" tag_in_env neu
pruefe ".env.local behält die Rechte 600" test "$(stat -c %a "$SERVER/.env.local")" = 600
pruefe "app meldet den Commit von neu" commit_im_app "$COMMIT_NEU"
pruefe "Migrations sind aktuell" compose exec -T -u www-data app bin/console doctrine:migrations:up-to-date
pruefe "caddy läuft weiter (Caddyfile unverändert)" test "$(compose ps -q caddy)" = "$caddy_nach_157"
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
deploy neu
pruefe "drei Dumps" test "$(dumps | wc -l)" = 3
pruefe "der älteste ist weg" bash -c '! grep -qx "$1" <<<"$2"' _ "$aeltester" "$(dumps)"
pruefe "läuft mit neu" laeuft_mit neu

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
pruefe "Abbruch im Schritt 2 (Image ziehen)" grep -q 'abgebrochen im Schritt „2/5 Image ziehen“' <<<"$ausgabe"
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
pruefe "Abbruch im Schritt 2 bei einem Image mit Supervisor" grep -q 'abgebrochen im Schritt „2/5 Image ziehen“' <<<"$ausgabe"
pruefe "die Meldung nennt den Grund" grep -q 'Stand von vor #157' <<<"$ausgabe"
pruefe "läuft weiter mit neu" laeuft_mit neu
pruefe "Tag neu bleibt in .env.local" tag_in_env neu
if "$SERVER/deploy.sh" 'neu; true'; then
  echo 'FEHL deploy.sh nimmt einen ungültigen Tag' >&2
  exit 1
fi
pruefe "ohne Tag zeigt es die Hilfe (Exit 2)" bash -c '"$1" >/dev/null 2>&1; test $? = 2' _ "$SERVER/deploy.sh"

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
