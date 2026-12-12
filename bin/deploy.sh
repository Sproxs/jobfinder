#!/usr/bin/env bash
#
# Jobfinder: einen Stand auf dem Server ausrollen (Konzept § 4.10, ADR 0004, #69).
#
# Läuft AUF DEM SERVER als deploy, im Verzeichnis mit compose.prod.yaml und .env.local
# (Standard /opt/jobfinder, anders mit JOBFINDER_DIR). Der Workflow „Deployment“ kopiert dieses
# Skript nach jedem Merge auf main zusammen mit compose.prod.yaml dorthin und ruft es auf:
#   /opt/jobfinder/deploy.sh sha-1a2b3c4
#
# Rollback auf einen früheren Stand: dasselbe mit einem älteren Tag (README, „Deployment“).
# Migrations laufen dabei nicht zurück; dafür gibt es den Dump vor dem Deploy.
#
# Schritte, jeder bricht bei einem Fehler ab (Exit-Code ≠ 0):
#   1. Dump der Datenbank nach /backups/vor-deploy-<Datum>-<Uhrzeit>.dump (Volume backups),
#      die letzten 3 bleiben. Die wöchentlichen Backups und der Drive-Spiegel sehen nur
#      jobfinder-*.dump und bleiben davon unberührt.
#   2. Image <image>:<tag> ziehen (lädt schon während des Dumps im Hintergrund); ein Image von
#      vor #157 (nginx und php-fpm über Supervisor in einem Container) lehnt das Skript hier ab
#   3. Migrations mit dem neuen Image
#   4. Tag in .env.local schreiben (JOBFINDER_IMAGE_TAG), app, web, worker und scheduler neu starten;
#      caddy nur, wenn sich sein Caddyfile in compose.prod.yaml geändert hat (JOBFINDER_CADDYFILE_STAND)
#   5. https://<JOBFINDER_DOMAIN>/anmelden prüfen (über 127.0.0.1, ohne Umweg über DNS),
#      alle 0,5 s, höchstens 3 Minuten lang
#
# Nur für die CI: DEPLOY_PRUEF_CA=<Datei> nimmt für Schritt 5 diese CA (Caddy mit local_certs).

set -Eeuo pipefail

APP_DIR="${JOBFINDER_DIR:-/opt/jobfinder}"
ENV_DATEI=.env.local
DUMPS_BEHALTEN=3
STANDARD_IMAGE=ghcr.io/sproxs/jobfinder

AKTUELLER_SCHRITT="Vorbereitung"

schritt() {
  AKTUELLER_SCHRITT="$1"
  printf '\n── %s\n' "$1"
}
ok() { printf '  ✓ %s\n' "$1"; }

abbruch() {
  local code="$1"
  trap - ERR
  # Ein noch laufendes Ziehen im Hintergrund (Schritt 2) nicht weiterlaufen lassen
  if [[ -n "${PULL_PID:-}" ]]; then
    kill "$PULL_PID" 2>/dev/null || true
  fi
  rm -f "${PULL_LOG:-}"
  printf '\n✗ Deployment abgebrochen im Schritt „%s“ (Exit-Code %s).\n' "$AKTUELLER_SCHRITT" "$code" >&2
  printf '  Bis einschließlich Schritt 3 läuft der vorherige Stand unverändert weiter.\n' >&2
  exit "$code"
}
trap 'abbruch $?' ERR

fehler() {
  printf '  ✗ %s\n' "$1" >&2
  abbruch 1
}

compose() {
  docker compose "$@"
}

# Wert aus .env.local (letzte Zeile gewinnt, wie bei Compose); leer, wenn nicht gesetzt
env_wert() {
  local zeile
  zeile=$(grep "^${1}=" "$ENV_DATEI" | tail -n 1) || true
  printf '%s' "${zeile#*=}"
}

# Setzt KEY=WERT in .env.local (ersetzt eine vorhandene Zeile), Rechte bleiben 600
env_setzen() {
  local tmp
  tmp=$(mktemp "$APP_DIR/.env.local.XXXXXX")
  grep -v "^${1}=" "$ENV_DATEI" > "$tmp" || true
  printf '%s=%s\n' "$1" "$2" >> "$tmp"
  chmod 600 "$tmp"
  mv "$tmp" "$ENV_DATEI"
}

TAG="${1:-}"
if [[ -z "$TAG" || "$TAG" == -h || "$TAG" == --help ]]; then
  sed -n '2,/^$/p' "$0" | sed 's/^# \{0,1\}//' >&2
  exit 2
fi
# Grammatik eines Docker-Tags; schließt auch Leerzeichen und Shell-Sonderzeichen aus
[[ "$TAG" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$ ]] || fehler "Ungültiger Image-Tag: $TAG (erwartet z. B. sha-1a2b3c4)."

cd "$APP_DIR" || fehler "$APP_DIR fehlt (erst bin/wizard-server.sh ausführen)."
[[ -f compose.prod.yaml ]] || fehler "$APP_DIR/compose.prod.yaml fehlt."
[[ -f "$ENV_DATEI" ]] || fehler "$APP_DIR/$ENV_DATEI fehlt."
export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES="$ENV_DATEI"

DOMAIN=$(env_wert JOBFINDER_DOMAIN)
[[ -n "$DOMAIN" ]] || fehler "JOBFINDER_DOMAIN fehlt in $ENV_DATEI."
IMAGE=$(env_wert JOBFINDER_IMAGE)
IMAGE="${IMAGE:-$STANDARD_IMAGE}"
VORHER=$(env_wert JOBFINDER_IMAGE_TAG)

# Nie zwei Deployments gleichzeitig (Workflow und Aufruf von Hand); das zweite wartet bis zu 10 Minuten
exec 9>"$APP_DIR/.deploy.lock"
flock -w 600 9 || fehler "Ein anderes Deployment läuft seit über 10 Minuten; abgebrochen."

printf 'Deployment von %s:%s (bisher: %s) in %s\n' "$IMAGE" "$TAG" "${VORHER:-main}" "$APP_DIR"

# Schritt 2 beginnt schon hier im Hintergrund: Auf dem Server dauert das Ziehen meist länger als der
# Dump, und beides braucht das andere nicht (PO-Entscheidung vom 11.12.2026, #131). Ein Wert aus der
# Umgebung geht bei Compose dem aus .env.local vor.
PULL_LOG=$(mktemp)
# Ohne die ERR-Falle und mit exec: Einen Fehler meldet Schritt 2, und PULL_PID ist docker selbst.
(
  trap - ERR
  JOBFINDER_IMAGE_TAG="$TAG" exec docker compose pull --quiet app web worker scheduler
) >"$PULL_LOG" 2>&1 &
PULL_PID=$!

# ── 1 ──────────────────────────────────────────────────────────────────────
schritt "1/5 Dump vor dem Deploy"
compose up -d --wait --wait-timeout 120 db
DUMP="vor-deploy-$(date +%Y-%m-%d-%H%M%S).dump"
# Im Container db: pg_dump passt dort immer zur Version des Servers. Die Datei bekommt den Besitzer
# des Verzeichnisses (www-data der App), damit app:backup:wiederherstellen sie lesen kann.
# Die Tabelle sessions kommt nur leer in den Dump: Session-IDs sind gültige Anmeldungen (#141),
# wie beim wöchentlichen Backup (PostgresDatenbankdump).
# Die $-Ausdrücke expandiert erst die Shell im Container.
# shellcheck disable=SC2016
compose exec -T db sh -euc '
  ziel="/backups/$1"
  pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc --exclude-table-data=sessions -f "$ziel.tmp"
  chown "$(stat -c %u:%g /backups)" "$ziel.tmp"
  chmod 600 "$ziel.tmp"
  mv "$ziel.tmp" "$ziel"
  ls -1 /backups | grep -E "^vor-deploy-[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6}\.dump$" | sort -r | tail -n "+$(($2 + 1))" \
    | while read -r alt; do rm -f "/backups/$alt"; echo "  - alter Dump gelöscht: $alt"; done
' sh "$DUMP" "$DUMPS_BEHALTEN"
ok "/backups/$DUMP (die letzten $DUMPS_BEHALTEN bleiben)"

# ── 2 ──────────────────────────────────────────────────────────────────────
schritt "2/5 Image ziehen"
pull_code=0
wait "$PULL_PID" || pull_code=$?
PULL_PID=
if (( pull_code != 0 )); then
  cat "$PULL_LOG" >&2
fi
rm -f "$PULL_LOG"
(( pull_code == 0 )) || fehler "$IMAGE:$TAG ließ sich nicht ziehen (Exit-Code $pull_code, Ausgabe oben)."
# Images von vor #157 starten nginx und php-fpm über Supervisor in einem Container. Zu dieser
# compose.prod.yaml mit dem eigenen Dienst web passen sie nicht (web fände dort kein php-fpm):
# abbrechen, solange der laufende Stand noch unberührt ist.
standardbefehl=$(docker image inspect -f '{{json .Config.Cmd}}' "$IMAGE:$TAG")
if [[ "$standardbefehl" == *supervisord* ]]; then
  fehler "$IMAGE:$TAG ist ein Stand von vor #157 (Supervisor) und passt nicht zu dieser compose.prod.yaml (README, Abschnitt Rollback)."
fi
ok "$IMAGE:$TAG"

# ── 3 ──────────────────────────────────────────────────────────────────────
schritt "3/5 Migrations"
# Mit dem neuen Image, bevor es live geht: Scheitert eine Migration, läuft der alte Stand weiter
JOBFINDER_IMAGE_TAG="$TAG" compose run --rm --no-deps -T -u www-data app \
  bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
ok "Datenbank auf dem Stand von $TAG"

# ── 4 ──────────────────────────────────────────────────────────────────────
schritt "4/5 app, web, worker und scheduler neu starten"
env_setzen JOBFINDER_IMAGE_TAG "$TAG"
ok "JOBFINDER_IMAGE_TAG=$TAG in $ENV_DATEI"
# Compose legt einen Container nicht neu an, wenn sich nur der Inhalt einer Config (configs: …
# content:) ändert: caddy liefe mit dem alten Caddyfile weiter, beim ersten Deploy nach #157 also
# mit reverse_proxy app:80, wo niemand mehr lauscht. Deshalb steht der Hash des Abschnitts
# „configs:“ als Label an caddy (compose.prod.yaml); ändert er sich, ersetzt das up unten auch caddy.
# In .env.local statt nur in der Umgebung, damit ein docker compose up von Hand caddy nicht ersetzt.
caddyfile=$(awk '/^configs:/ { drin = 1; print; next } /^[^ #]/ { drin = 0 } drin' compose.prod.yaml)
[[ -n "$caddyfile" ]] || fehler "Abschnitt configs: fehlt in $APP_DIR/compose.prod.yaml."
caddyfile_stand=$(sha256sum <<<"$caddyfile")
caddyfile_stand="${caddyfile_stand:0:16}"
if [[ "$(env_wert JOBFINDER_CADDYFILE_STAND)" != "$caddyfile_stand" ]]; then
  env_setzen JOBFINDER_CADDYFILE_STAND "$caddyfile_stand"
  ok "Caddyfile geändert: caddy wird neu angelegt (JOBFINDER_CADDYFILE_STAND=$caddyfile_stand)"
fi
compose up -d --wait --wait-timeout 300
for dienst in app web worker scheduler; do
  id=$(compose ps -q "$dienst")
  [[ -n "$id" ]] || fehler "$dienst läuft nicht."
  read -r laeuft image < <(docker inspect -f '{{.State.Running}} {{.Config.Image}}' "$id")
  [[ "$laeuft" == true ]] || fehler "$dienst läuft nicht."
  [[ "$image" == "$IMAGE:$TAG" ]] || fehler "$dienst läuft mit $image statt $IMAGE:$TAG."
  ok "$dienst läuft mit $IMAGE:$TAG"
done

# ── 5 ──────────────────────────────────────────────────────────────────────
schritt "5/5 Anmeldeseite prüfen"
curl_optionen=(-fsS --resolve "$DOMAIN:443:127.0.0.1")
if [[ -n "${DEPLOY_PRUEF_CA:-}" ]]; then
  curl_optionen+=(--cacert "$DEPLOY_PRUEF_CA")
fi
# Alle 0,5 s statt alle 5 s (PO-Entscheidung vom 11.12.2026, #131), mit einer festen Frist von
# 3 Minuten statt einer Zahl von Versuchen: Ein Versuch darf nur so lange dauern, wie von der Frist
# noch übrig ist (höchstens 10 s), die Prüfung endet also spätestens nach 3 Minuten.
frist=$((SECONDS + 180))
while (( SECONDS < frist )); do
  rest=$((frist - SECONDS))
  # Erst die ganze Seite lesen, dann suchen: Bei `curl | grep -q` hört grep beim Treffer auf,
  # curl scheitert am Rest (Exit 23) und pipefail wertet den Versuch als Fehlschlag (#105)
  if seite=$(curl "${curl_optionen[@]}" --max-time "$(( rest < 10 ? rest : 10 ))" "https://$DOMAIN/anmelden" 2>/dev/null) \
    && grep -q '<h1>Jobfinder</h1>' <<<"$seite"; then
    ok "https://$DOMAIN/anmelden antwortet"
    printf '\n✓ Deployment von %s fertig.\n' "$TAG"
    exit 0
  fi
  sleep 0.5
done
compose logs --tail 30 app web caddy >&2 || true
fehler "https://$DOMAIN/anmelden antwortet nach 3 Minuten nicht (Logs von app, web und caddy oben)."
