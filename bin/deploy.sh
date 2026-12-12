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
# Ohne Unterbrechung (#153, ADR 0004): Ein neues Paar aus web (nginx) und app (php-fpm) startet neben
# dem bisherigen. Caddy leitet erst an das neue web weiter, wenn es zusammen mit dem neuen app die
# Anmeldeseite ausliefert; danach endet das bisherige Paar. Migrations laufen vorher, während der
# alte Stand noch arbeitet, und müssen deshalb mit dem alten und dem neuen Stand funktionieren
# (Konzept § 4.10). worker und scheduler laufen nie doppelt: erst stoppen, dann starten.
#
# Schritte, jeder bricht bei einem Fehler ab (Exit-Code ≠ 0):
#   1. Dump der Datenbank nach /backups/vor-deploy-<Datum>-<Uhrzeit>.dump (Volume backups),
#      die letzten 3 bleiben. Die wöchentlichen Backups und der Drive-Spiegel sehen nur
#      jobfinder-*.dump und bleiben davon unberührt.
#   2. Image <image>:<tag> ziehen (lädt schon während des Dumps im Hintergrund); ein Image von
#      vor #157 (nginx und php-fpm über Supervisor in einem Container) lehnt das Skript hier ab
#   3. Migrations mit dem neuen Image
#   4. web und app wechseln: caddy neu anlegen, falls sich sein Caddyfile in compose.prod.yaml
#      geändert hat (JOBFINDER_CADDYFILE_STAND; nur dann kurze Unterbrechung). Caddy auf den
#      laufenden web-Container festlegen, ein zweites Paar aus web und app mit dem neuen Image
#      starten (das neue web kennt nur das neue app, das bisherige nur das bisherige:
#      JOBFINDER_STAND), dessen Healthcheck abwarten (Anmeldeseite direkt im neuen web, alle 0,5 s,
#      höchstens 3 Minuten), Caddy auf das neue web umschalten, über Caddy prüfen, Tag und Stand in
#      .env.local schreiben (JOBFINDER_IMAGE_TAG, JOBFINDER_STAND), das bisherige Paar beenden.
#      Scheitert der Healthcheck oder die Prüfung über Caddy, bleibt das bisherige Paar aktiv, das
#      neue wird entfernt (Rollback), Abbruch.
#      Läuft kein Paar aus web und app zum Stand in .env.local (Wartungsfenster, erster Start,
#      Container von vor #153), starten beide ohne Wechsel, also mit kurzer Unterbrechung.
#   5. worker und scheduler stoppen, dann mit dem neuen Image starten. Der Worker bekommt
#      5 Minuten, um die laufende Message abzuschließen (PO-Entscheidung vom 12.12.2026, #153);
#      endet er trotzdem hart, warnt das Skript und macht weiter.
#   6. https://<JOBFINDER_DOMAIN>/anmelden prüfen (über 127.0.0.1, ohne Umweg über DNS),
#      alle 0,5 s, höchstens 3 Minuten lang
#
# Nur für die CI: DEPLOY_PRUEF_CA=<Datei> nimmt für die Prüfungen über Caddy diese CA (Caddy mit
# local_certs), DEPLOY_HEALTH_FRIST=<Sekunden> verkürzt die Frist für den Healthcheck in Schritt 4.

set -Eeuo pipefail

APP_DIR="${JOBFINDER_DIR:-/opt/jobfinder}"
ENV_DATEI=.env.local
DUMPS_BEHALTEN=3
HEALTH_FRIST="${DEPLOY_HEALTH_FRIST:-180}"
# So lange dürfen Anfragen, die beim Umschalten noch am bisherigen web-Container laufen, zu Ende laufen
AUSLAUF_FRIST=60
# So lange darf der Worker beim Stoppen die laufende Message abschließen, bevor Docker ihn hart
# beendet (wie stop_grace_period in compose.prod.yaml; hier noch einmal, weil ein Container, den
# eine compose.prod.yaml von vor #153 angelegt hat, die Frist nicht kennt)
STOPP_FRIST=300
# Im Container caddy; den Upstream setzt {$JOBFINDER_WEB_UPSTREAM:web:80} (compose.prod.yaml)
CADDYFILE=/etc/caddy/Caddyfile
# Label an web und app mit dem Wert von JOBFINDER_STAND, mit dem sie angelegt wurden
STAND_LABEL=de.jobfinder.stand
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
  # Rollback in Schritt 4: Caddy zurück auf den bisherigen web-Container, das neue Paar entfernen
  if [[ -n "${ROLLBACK_ALT:-}" ]]; then
    caddy_upstream "$ROLLBACK_ALT" || true
    local neu
    for neu in "${ROLLBACK_NEU[@]}"; do
      docker rm -f "$neu" >/dev/null 2>&1 || true
    done
    caddy_upstream || true
    printf '\n  Rollback: Das bisherige Paar aus web und app (%s) bleibt aktiv, das neue ist entfernt.\n' "$ROLLBACK_ALT" >&2
  fi
  printf '\n✗ Deployment abgebrochen im Schritt „%s“ (Exit-Code %s).\n' "$AKTUELLER_SCHRITT" "$code" >&2
  printf '  Bis einschließlich Schritt 4 läuft der vorherige Stand weiter (Schritt 3 hat die Datenbank\n' >&2
  printf '  schon migriert); worker und scheduler wechseln erst in Schritt 5.\n' >&2
  exit "$code"
}
trap 'abbruch $?' ERR
# Auch bei einem Abbruch von außen (Workflow abgebrochen, SSH-Verbindung weg) zurückrollen
trap 'abbruch 130' INT TERM HUP

fehler() {
  printf '  ✗ %s\n' "$1" >&2
  abbruch 1
}

compose() {
  docker compose "$@"
}

# Liest $1 aus der Admin-API von Caddy (nur im Container erreichbar; über 127.0.0.1, weil
# „localhost“ im Container auch ::1 sein kann und Caddy dort nicht lauscht). Bis zu 5 s lang alle 0,2 s:
# Nach einem caddy reload startet Caddy auch den Admin-Endpunkt neu und lehnt einen Moment lang
# Verbindungen ab.
caddy_admin() {
  local versuch
  for versuch in $(seq 1 25); do
    if compose exec -T caddy wget -qO- "http://127.0.0.1:2019$1" 2>/dev/null; then
      return 0
    fi
    sleep 0.2
  done
  printf '  ✗ Die Admin-API von Caddy antwortet nicht (%s, %s Versuche).\n' "$1" "$versuch" >&2
  return 1
}

# Legt fest, an welche web-Container Caddy weiterleitet: Namen der Container, der erste bekommt
# alle neuen Anfragen (lb_policy first), weitere stehen nur noch in der Konfiguration, damit Caddy
# ihre laufenden Anfragen weiter zählt. Ohne Namen: alle web-Container über den Namen des Dienstes
# (Normalzustand, wie nach einem Neustart von Caddy). caddy reload liest das Caddyfile mit der
# Umgebung dieses Aufrufs und tauscht die Konfiguration im laufenden Caddy, ohne Verbindungen zu
# trennen; laufende Anfragen laufen dabei weiter.
caddy_upstream() {
  local ausgabe ziel="" name
  for name in "$@"; do
    ziel+="${ziel:+ }$name:80"
  done
  if ! ausgabe=$(compose exec -T ${ziel:+-e "JOBFINDER_WEB_UPSTREAM=$ziel"} caddy \
    caddy reload --config "$CADDYFILE" --adapter caddyfile 2>&1); then
    printf '%s\n' "$ausgabe" >&2
    return 1
  fi
  # Wirkt nur, wenn der laufende Caddy das Caddyfile mit dem Platzhalter hat: nachlesen statt annehmen
  ausgabe=$(caddy_admin /config/) || return 1
  grep -q "\"upstreams\":\[{\"dial\":\"${1:-web}:80\"}" <<<"$ausgabe"
}

# Hat Caddy keine laufende Anfrage mehr an den web-Container $1? (Admin-API von Caddy im Container)
ohne_laufende_anfragen() {
  local ausgabe
  ausgabe=$(caddy_admin /reverse_proxy/upstreams) || return 1
  grep -q "\"address\":\"$1:80\",\"num_requests\":0[,}]" <<<"$ausgabe"
}

# Healthcheck eines Paars: Liefert der web-Container $1 (ohne Caddy) zusammen mit seinem app die
# Anmeldeseite? web erreicht nur das app mit demselben JOBFINDER_STAND (compose.prod.yaml). Mit PHP
# statt curl, das Image braucht dafür kein weiteres Werkzeug (web läuft mit demselben Image wie
# app). Die Seite liest die Datenbank.
web_gesund() {
  # shellcheck disable=SC2016
  docker exec "$1" php -r '
    $kontext = stream_context_create(["http" => [
      "header" => "Host: ".$argv[1]."\r\nX-Forwarded-Proto: https",
      "timeout" => 10,
    ]]);
    $seite = @file_get_contents("http://127.0.0.1/anmelden", false, $kontext);
    exit(false !== $seite && str_contains($seite, "<h1>Jobfinder</h1>") ? 0 : 1);
  ' "$DOMAIN" >/dev/null 2>&1
}

# Wartet bis zu $3 Sekunden, alle 0,5 s, bis das Paar aus web-Container $1 und app-Container $2
# gesund ist
auf_paar_warten() {
  local frist=$((SECONDS + $3))
  while (( SECONDS < frist )); do
    [[ "$(docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null)" == true ]] || return 1
    [[ "$(docker inspect -f '{{.State.Running}}' "$2" 2>/dev/null)" == true ]] || return 1
    if web_gesund "$1"; then
      return 0
    fi
    sleep 0.5
  done
  return 1
}

# Liefert Caddy die Anmeldeseite? Ein Versuch, höchstens $1 Sekunden.
# Erst die ganze Seite lesen, dann suchen: Bei `curl | grep -q` hört grep beim Treffer auf,
# curl scheitert am Rest (Exit 23) und pipefail wertet den Versuch als Fehlschlag (#105)
anmeldeseite_antwortet() {
  local seite
  seite=$(curl "${CURL_OPTIONEN[@]}" --max-time "$1" "https://$DOMAIN/anmelden" 2>/dev/null) \
    && grep -q '<h1>Jobfinder</h1>' <<<"$seite"
}

# Wartet bis zu $1 Sekunden, alle 0,5 s, bis Caddy die Anmeldeseite liefert. Ein Versuch darf nur so
# lange dauern, wie von der Frist noch übrig ist (höchstens 10 s).
auf_anmeldeseite_warten() {
  local frist=$((SECONDS + $1)) rest
  while (( SECONDS < frist )); do
    rest=$((frist - SECONDS))
    if anmeldeseite_antwortet "$(( rest < 10 ? rest : 10 ))"; then
      return 0
    fi
    sleep 0.5
  done
  return 1
}

container_name() {
  local name
  name=$(docker inspect -f '{{.Name}}' "$1")
  printf '%s' "${name#/}"
}

# ID des laufenden Containers von Dienst $1, der mit JOBFINDER_STAND=$2 angelegt wurde; leer, wenn
# es keinen gibt (auch bei Containern von vor #153, die das Label nicht tragen)
container_zum_stand() {
  local id
  while read -r id; do
    if [[ -n "$id" && "$(docker inspect -f "{{index .Config.Labels \"$STAND_LABEL\"}}" "$id")" == "$2" ]]; then
      printf '%s' "$id"
      return 0
    fi
  done < <(compose ps -q --status running "$1")
  return 0
}

# Die ID des Containers von Dienst $1, der nicht $2 ist (auch ein gestoppter); leer, wenn es keinen gibt
anderer_container() {
  local id
  while read -r id; do
    if [[ -n "$id" && "$id" != "$2" ]]; then
      printf '%s' "$id"
      return 0
    fi
  done < <(compose ps -a -q "$1")
  return 0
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
[[ "$HEALTH_FRIST" =~ ^[0-9]+$ ]] || fehler "DEPLOY_HEALTH_FRIST muss eine Zahl von Sekunden sein."
CURL_OPTIONEN=(-fsS --resolve "$DOMAIN:443:127.0.0.1")
if [[ -n "${DEPLOY_PRUEF_CA:-}" ]]; then
  CURL_OPTIONEN+=(--cacert "$DEPLOY_PRUEF_CA")
fi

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
schritt "1/6 Dump vor dem Deploy"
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
schritt "2/6 Image ziehen"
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
schritt "3/6 Migrations"
# Mit dem neuen Image, bevor es live geht: Scheitert eine Migration, läuft der alte Stand weiter.
# Der alte Stand arbeitet danach noch bis Schritt 5 mit dem neuen Schema (Regel: Konzept § 4.10).
JOBFINDER_IMAGE_TAG="$TAG" compose run --rm --no-deps -T -u www-data app \
  bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
ok "Datenbank auf dem Stand von $TAG"

# ── 4 ──────────────────────────────────────────────────────────────────────
schritt "4/6 web und app wechseln"
# Compose legt einen Container nicht neu an, wenn sich nur der Inhalt einer Config (configs: …
# content:) ändert: caddy liefe mit dem alten Caddyfile weiter. Deshalb steht der Hash des Abschnitts
# „configs:“ als Label an caddy (compose.prod.yaml); ändert er sich, ersetzt das up unten caddy
# (kurze Unterbrechung, nur bei einer solchen Änderung). In .env.local statt nur in der Umgebung,
# damit ein docker compose up von Hand caddy nicht ersetzt. Sonst ändert das up nichts.
caddyfile=$(awk '/^configs:/ { drin = 1; print; next } /^[^ #]/ { drin = 0 } drin' compose.prod.yaml)
[[ -n "$caddyfile" ]] || fehler "Abschnitt configs: fehlt in $APP_DIR/compose.prod.yaml."
caddyfile_stand=$(sha256sum <<<"$caddyfile")
caddyfile_stand="${caddyfile_stand:0:16}"
if [[ "$(env_wert JOBFINDER_CADDYFILE_STAND)" != "$caddyfile_stand" ]]; then
  env_setzen JOBFINDER_CADDYFILE_STAND "$caddyfile_stand"
  ok "Caddyfile geändert: caddy wird neu angelegt (JOBFINDER_CADDYFILE_STAND=$caddyfile_stand)"
fi
compose up -d --no-deps --wait --wait-timeout 120 caddy

# web und app gehören paarweise zusammen: web erreicht nur das app, das mit demselben
# JOBFINDER_STAND angelegt wurde (Alias app-stand-<n>, compose.prod.yaml). Das neue Paar bekommt
# den nächsten Stand; ohne Eintrag in .env.local gilt 0 wie in compose.prod.yaml.
STAND_ALT=$(env_wert JOBFINDER_STAND)
STAND_ALT="${STAND_ALT:-0}"
if [[ "$STAND_ALT" =~ ^[0-9]+$ ]]; then
  STAND_NEU=$((10#$STAND_ALT + 1))
else
  STAND_NEU=1
fi
# Reste eines hart abgebrochenen Deployments: gestoppte Container von web und app würde
# --no-recreate unten mit dem alten Image wieder starten
compose rm -f app web >/dev/null 2>&1
ALT_WEB=$(container_zum_stand web "$STAND_ALT")
ALT_APP=$(container_zum_stand app "$STAND_ALT")

if [[ -z "$ALT_WEB" || -z "$ALT_APP" ]]; then
  # Kein laufendes Paar zum Stand in .env.local (Wartungsfenster, erster Start, Container von vor
  # #153, deren web jedes app unter dem Namen des Dienstes anspricht): Hier gibt es nichts, was
  # sauber weiterlaufen könnte. Compose ersetzt, was da ist, und startet beide mit dem neuen Image.
  JOBFINDER_IMAGE_TAG="$TAG" JOBFINDER_STAND="$STAND_NEU" \
    compose up -d --no-deps --wait --wait-timeout 300 app web
  NEU_WEB=$(container_zum_stand web "$STAND_NEU")
  NEU_APP=$(container_zum_stand app "$STAND_NEU")
  [[ -n "$NEU_WEB" && -n "$NEU_APP" ]] || fehler "web oder app läuft nach dem Start nicht."
  if ! auf_paar_warten "$NEU_WEB" "$NEU_APP" "$HEALTH_FRIST"; then
    docker logs --tail 30 "$NEU_APP" >&2 || true
    docker logs --tail 30 "$NEU_WEB" >&2 || true
    fehler "web und app liefern die Anmeldeseite nach $HEALTH_FRIST s nicht (Logs oben)."
  fi
  env_setzen JOBFINDER_IMAGE_TAG "$TAG"
  env_setzen JOBFINDER_STAND "$STAND_NEU"
  ok "kein laufendes Paar aus web und app zum Stand $STAND_ALT: beide sind mit $IMAGE:$TAG gestartet (kein Wechsel ohne Unterbrechung)"
else
  ALT_WEB_NAME=$(container_name "$ALT_WEB")
  ALT_APP_NAME=$(container_name "$ALT_APP")
  caddy_upstream "$ALT_WEB_NAME" \
    || fehler "Caddy lässt sich nicht auf $ALT_WEB_NAME festlegen (läuft caddy mit dem Caddyfile aus compose.prod.yaml?)."
  ROLLBACK_ALT="$ALT_WEB_NAME"
  ROLLBACK_NEU=()
  # Mehr als ein Container je Dienst läuft nur nach einem hart abgebrochenen Deployment; die
  # übrigen enden jetzt, wo Caddy festgelegt ist. Das bisherige web spricht sie nicht an.
  while read -r id; do
    if [[ -n "$id" && "$id" != "$ALT_WEB" && "$id" != "$ALT_APP" ]]; then
      docker rm -f "$id" >/dev/null
      ok "überzähligen Container entfernt: ${id::12}"
    fi
  done < <(compose ps -q --status running web app)
  ok "Caddy leitet nur an $ALT_WEB_NAME (bisheriger Stand, mit $ALT_APP_NAME)"

  # --no-recreate lässt das bisherige Paar stehen, --scale stellt je einen zweiten Container mit dem
  # neuen Image und dem neuen Stand daneben
  JOBFINDER_IMAGE_TAG="$TAG" JOBFINDER_STAND="$STAND_NEU" \
    compose up -d --no-deps --no-recreate --scale app=2 --scale web=2 app web
  NEU_WEB=$(anderer_container web "$ALT_WEB")
  NEU_APP=$(anderer_container app "$ALT_APP")
  if [[ -n "$NEU_WEB" ]]; then ROLLBACK_NEU+=("$NEU_WEB"); fi
  if [[ -n "$NEU_APP" ]]; then ROLLBACK_NEU+=("$NEU_APP"); fi
  [[ -n "$NEU_WEB" && -n "$NEU_APP" ]] || fehler "Das zweite Paar aus web und app ist nicht entstanden."
  NEU_WEB_NAME=$(container_name "$NEU_WEB")
  NEU_APP_NAME=$(container_name "$NEU_APP")
  for id in "$NEU_WEB" "$NEU_APP"; do
    read -r image stand < <(docker inspect -f "{{.Config.Image}} {{index .Config.Labels \"$STAND_LABEL\"}}" "$id")
    [[ "$image" == "$IMAGE:$TAG" ]] || fehler "$(container_name "$id") läuft mit $image statt $IMAGE:$TAG."
    [[ "$stand" == "$STAND_NEU" ]] || fehler "$(container_name "$id") trägt den Stand $stand statt $STAND_NEU."
  done
  ok "$NEU_WEB_NAME und $NEU_APP_NAME mit $IMAGE:$TAG gestartet, $ALT_WEB_NAME bedient weiter alle Anfragen"

  if ! auf_paar_warten "$NEU_WEB" "$NEU_APP" "$HEALTH_FRIST"; then
    docker logs --tail 30 "$NEU_APP" >&2 || true
    docker logs --tail 30 "$NEU_WEB" >&2 || true
    fehler "Healthcheck gescheitert: $NEU_WEB_NAME liefert die Anmeldeseite nach $HEALTH_FRIST s nicht (Logs oben)."
  fi
  ok "Healthcheck: $NEU_WEB_NAME liefert mit $NEU_APP_NAME die Anmeldeseite"

  # Neue Anfragen gehen ab jetzt an das neue web; das bisherige bleibt für seine laufenden Anfragen bekannt
  caddy_upstream "$NEU_WEB_NAME" "$ALT_WEB_NAME" || fehler "Caddy lässt sich nicht auf $NEU_WEB_NAME umschalten."
  if ! auf_anmeldeseite_warten 30; then
    compose logs --tail 30 caddy >&2 || true
    fehler "https://$DOMAIN/anmelden antwortet über $NEU_WEB_NAME nach 30 s nicht (Logs von caddy oben)."
  fi
  ok "Caddy leitet an $NEU_WEB_NAME, https://$DOMAIN/anmelden antwortet"

  # Ab hier gilt der neue Stand, kein Rollback mehr
  env_setzen JOBFINDER_IMAGE_TAG "$TAG"
  env_setzen JOBFINDER_STAND "$STAND_NEU"
  ROLLBACK_ALT=
  ROLLBACK_NEU=()
  # Anfragen, die noch am bisherigen web laufen, zu Ende laufen lassen
  frist=$((SECONDS + AUSLAUF_FRIST))
  until ohne_laufende_anfragen "$ALT_WEB_NAME"; do
    if (( SECONDS >= frist )); then
      printf '  ! %s hat nach %s s noch laufende Anfragen; sie brechen jetzt ab.\n' "$ALT_WEB_NAME" "$AUSLAUF_FRIST" >&2
      break
    fi
    sleep 0.5
  done
  # Erst web, dann app: Ohne das bisherige web bekommt das bisherige app keine Anfragen mehr
  docker stop "$ALT_WEB" >/dev/null
  docker rm "$ALT_WEB" >/dev/null
  docker stop "$ALT_APP" >/dev/null
  docker rm "$ALT_APP" >/dev/null
  ok "$ALT_WEB_NAME und $ALT_APP_NAME beendet, nachdem ihre laufenden Anfragen fertig waren"
  caddy_upstream || fehler "Caddy lässt sich nicht auf den Dienst web zurückstellen."
fi
ok "JOBFINDER_IMAGE_TAG=$TAG und JOBFINDER_STAND=$STAND_NEU in $ENV_DATEI"

# ── 5 ──────────────────────────────────────────────────────────────────────
schritt "5/6 worker und scheduler ersetzen"
# Erst stoppen, dann starten: Nie verarbeiten zwei Worker dieselbe Message, nie lösen zwei Scheduler
# denselben Task aus. Der Worker schließt die laufende Message ab (docker/consume.sh) und hat dafür
# STOPP_FRIST Sekunden; so lange wartet dieser Schritt höchstens. web und app sind schon gewechselt,
# die Seite bleibt dabei erreichbar.
mapfile -t alte_worker < <(compose ps -q --status running worker)
compose stop -t "$STOPP_FRIST" scheduler worker
laufende_consumer=$(compose ps -q --status running worker scheduler)
[[ -z "$laufende_consumer" ]] || fehler "worker oder scheduler läuft nach dem Stoppen noch."
ok "worker und scheduler gestoppt"
# Exit-Code 137: Docker hat den Worker nach der Frist hart beendet (SIGKILL). Kein Abbruch, der
# neue Stand läuft schon; die Message bleibt im Transport und wird erneut zugestellt.
for id in "${alte_worker[@]}"; do
  if [[ -n "$id" && "$(docker inspect -f '{{.State.ExitCode}}' "$id" 2>/dev/null)" == 137 ]]; then
    printf '  ! Der Worker hat seine laufende Message nach %s s nicht abgeschlossen und wurde hart beendet.\n' "$STOPP_FRIST" >&2
    printf '    Sie wird nach einer Stunde erneut zugestellt und läuft dann noch einmal von vorn.\n' >&2
  fi
done
compose up -d --no-deps --wait --wait-timeout 300 worker scheduler
for dienst in app web worker scheduler; do
  mapfile -t ids < <(compose ps -q --status running "$dienst")
  (( ${#ids[@]} == 1 )) || fehler "$dienst läuft ${#ids[@]}-mal statt einmal."
  image=$(docker inspect -f '{{.Config.Image}}' "${ids[0]}")
  [[ "$image" == "$IMAGE:$TAG" ]] || fehler "$dienst läuft mit $image statt $IMAGE:$TAG."
  ok "$dienst läuft mit $IMAGE:$TAG"
done

# ── 6 ──────────────────────────────────────────────────────────────────────
schritt "6/6 Anmeldeseite prüfen"
# Alle 0,5 s statt alle 5 s (PO-Entscheidung vom 11.12.2026, #131), mit einer festen Frist von
# 3 Minuten statt einer Zahl von Versuchen: Die Prüfung endet spätestens nach 3 Minuten.
if auf_anmeldeseite_warten 180; then
  ok "https://$DOMAIN/anmelden antwortet"
  printf '\n✓ Deployment von %s fertig.\n' "$TAG"
  exit 0
fi
compose logs --tail 30 app web caddy >&2 || true
fehler "https://$DOMAIN/anmelden antwortet nach 3 Minuten nicht (Logs von app, web und caddy oben)."
