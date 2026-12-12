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
# Ohne Unterbrechung (#153, ADR 0004): Der neue app-Container startet neben dem alten. Caddy leitet
# erst an ihn weiter, wenn er die Anmeldeseite ausliefert; danach endet der alte. Migrations laufen
# vorher, während der alte Stand noch arbeitet, und müssen deshalb mit dem alten und dem neuen Stand
# funktionieren (Konzept § 4.10). worker und scheduler laufen nie doppelt: erst stoppen, dann starten.
#
# Schritte, jeder bricht bei einem Fehler ab (Exit-Code ≠ 0):
#   1. Dump der Datenbank nach /backups/vor-deploy-<Datum>-<Uhrzeit>.dump (Volume backups),
#      die letzten 3 bleiben. Die wöchentlichen Backups und der Drive-Spiegel sehen nur
#      jobfinder-*.dump und bleiben davon unberührt.
#   2. Image <image>:<tag> ziehen (lädt schon während des Dumps im Hintergrund)
#   3. Migrations mit dem neuen Image
#   4. app wechseln: Caddy auf den laufenden app-Container festlegen, einen zweiten mit dem neuen
#      Image starten, dessen Healthcheck abwarten (Anmeldeseite direkt im Container, alle 0,5 s,
#      höchstens 3 Minuten), Caddy auf den neuen umschalten, über Caddy prüfen, Tag in .env.local
#      schreiben (JOBFINDER_IMAGE_TAG), den alten beenden. Scheitert der Healthcheck oder die
#      Prüfung über Caddy, bleibt der alte aktiv, der neue wird entfernt (Rollback), Abbruch.
#      Läuft kein app-Container (Wartungsfenster, erster Start), startet app ohne Wechsel.
#   5. worker und scheduler stoppen, dann mit dem neuen Image starten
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
# So lange dürfen Anfragen, die beim Umschalten noch am alten app-Container laufen, zu Ende laufen
AUSLAUF_FRIST=60
# Im Container caddy; den Upstream setzt {$JOBFINDER_APP_UPSTREAM:app:80} (compose.prod.yaml)
CADDYFILE=/etc/caddy/Caddyfile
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
  # Rollback in Schritt 4: Caddy zurück auf den alten app-Container, den neuen entfernen
  if [[ -n "${ROLLBACK_ALT:-}" ]]; then
    caddy_upstream "$ROLLBACK_ALT" || true
    if [[ -n "${ROLLBACK_NEU:-}" ]]; then
      docker rm -f "$ROLLBACK_NEU" >/dev/null 2>&1 || true
    fi
    caddy_upstream || true
    printf '\n  Rollback: Der bisherige app-Container %s bleibt aktiv, der neue ist entfernt.\n' "$ROLLBACK_ALT" >&2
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

# Legt fest, an welche app-Container Caddy weiterleitet: Namen der Container, der erste bekommt
# alle neuen Anfragen (lb_policy first), weitere stehen nur noch in der Konfiguration, damit Caddy
# ihre laufenden Anfragen weiter zählt. Ohne Namen: alle app-Container über den Namen des Dienstes
# (Normalzustand, wie nach einem Neustart von Caddy). caddy reload liest das Caddyfile mit der
# Umgebung dieses Aufrufs und tauscht die Konfiguration im laufenden Caddy, ohne Verbindungen zu
# trennen; laufende Anfragen laufen dabei weiter.
caddy_upstream() {
  local ausgabe ziel="" name
  for name in "$@"; do
    ziel+="${ziel:+ }$name:80"
  done
  if ! ausgabe=$(compose exec -T ${ziel:+-e "JOBFINDER_APP_UPSTREAM=$ziel"} caddy \
    caddy reload --config "$CADDYFILE" --adapter caddyfile 2>&1); then
    printf '%s\n' "$ausgabe" >&2
    return 1
  fi
  # Wirkt nur, wenn der laufende Caddy das Caddyfile mit dem Platzhalter hat: nachlesen statt annehmen
  ausgabe=$(caddy_admin /config/) || return 1
  grep -q "\"upstreams\":\[{\"dial\":\"${1:-app}:80\"}" <<<"$ausgabe"
}

# Hat Caddy keine laufende Anfrage mehr an den app-Container $1? (Admin-API von Caddy im Container)
ohne_laufende_anfragen() {
  local ausgabe
  ausgabe=$(caddy_admin /reverse_proxy/upstreams) || return 1
  grep -q "\"address\":\"$1:80\",\"num_requests\":0[,}]" <<<"$ausgabe"
}

# Healthcheck eines app-Containers: Liefert er selbst (Nginx und PHP-FPM, ohne Caddy) die Anmeldeseite?
# Mit PHP statt curl, das Image braucht dafür kein weiteres Werkzeug. Die Seite liest die Datenbank.
app_gesund() {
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

# Wartet bis zu $2 Sekunden, alle 0,5 s, bis der app-Container $1 gesund ist
auf_app_warten() {
  local frist=$((SECONDS + $2))
  while (( SECONDS < frist )); do
    [[ "$(docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null)" == true ]] || return 1
    if app_gesund "$1"; then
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
  JOBFINDER_IMAGE_TAG="$TAG" exec docker compose pull --quiet app worker scheduler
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
ok "$IMAGE:$TAG"

# ── 3 ──────────────────────────────────────────────────────────────────────
schritt "3/6 Migrations"
# Mit dem neuen Image, bevor es live geht: Scheitert eine Migration, läuft der alte Stand weiter.
# Der alte Stand arbeitet danach noch bis Schritt 5 mit dem neuen Schema (Regel: Konzept § 4.10).
JOBFINDER_IMAGE_TAG="$TAG" compose run --rm --no-deps -T -u www-data app \
  bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
ok "Datenbank auf dem Stand von $TAG"

# ── 4 ──────────────────────────────────────────────────────────────────────
schritt "4/6 app wechseln"
# Ein geändertes Caddyfile übernimmt Compose nur, wenn sich der Dienst caddy ändert (Label
# jobfinder.caddyfile in compose.prod.yaml); sonst ändert dieser Aufruf nichts.
compose up -d --no-deps --wait --wait-timeout 120 caddy
# Reste eines hart abgebrochenen Deployments: gestoppte app-Container würde --no-recreate unten
# mit dem alten Image wieder starten
compose rm -f app >/dev/null 2>&1
mapfile -t laufende < <(compose ps -q --status running app)

if (( ${#laufende[@]} == 0 )); then
  # Nichts, was weiterlaufen könnte (Wartungsfenster, erster Start): app einfach starten
  JOBFINDER_IMAGE_TAG="$TAG" compose up -d --no-deps --wait --wait-timeout 300 app
  NEU=$(compose ps -q --status running app)
  if ! auf_app_warten "$NEU" "$HEALTH_FRIST"; then
    docker logs --tail 30 "$NEU" >&2 || true
    fehler "Der app-Container liefert die Anmeldeseite nach $HEALTH_FRIST s nicht (Logs oben)."
  fi
  env_setzen JOBFINDER_IMAGE_TAG "$TAG"
  ok "app lief nicht und ist mit $IMAGE:$TAG gestartet (kein Wechsel ohne Unterbrechung)"
else
  # Der aktive Container: der mit dem bisherigen Tag, sonst der erste. Mehr als einer läuft nur
  # nach einem hart abgebrochenen Deployment; die übrigen enden, sobald Caddy festgelegt ist.
  ALT="${laufende[0]}"
  for id in "${laufende[@]}"; do
    if [[ "$(docker inspect -f '{{.Config.Image}}' "$id")" == "$IMAGE:${VORHER:-main}" ]]; then
      ALT="$id"
      break
    fi
  done
  ALT_NAME=$(container_name "$ALT")
  caddy_upstream "$ALT_NAME" \
    || fehler "Caddy lässt sich nicht auf $ALT_NAME festlegen (läuft caddy mit dem Caddyfile aus compose.prod.yaml?)."
  ROLLBACK_ALT="$ALT_NAME"
  for id in "${laufende[@]}"; do
    if [[ "$id" != "$ALT" ]]; then
      docker rm -f "$id" >/dev/null
      ok "überzähligen app-Container entfernt: ${id::12}"
    fi
  done
  ok "Caddy leitet nur an $ALT_NAME (bisheriger Stand)"

  # --no-recreate lässt den alten stehen, --scale app=2 stellt einen zweiten mit dem neuen Image daneben
  JOBFINDER_IMAGE_TAG="$TAG" compose up -d --no-deps --no-recreate --scale app=2 app
  NEU=
  while read -r id; do
    if [[ "$id" != "$ALT" ]]; then NEU="$id"; fi
  done < <(compose ps -a -q app)
  [[ -n "$NEU" ]] || fehler "Der zweite app-Container ist nicht entstanden."
  ROLLBACK_NEU="$NEU"
  NEU_NAME=$(container_name "$NEU")
  image=$(docker inspect -f '{{.Config.Image}}' "$NEU")
  [[ "$image" == "$IMAGE:$TAG" ]] || fehler "$NEU_NAME läuft mit $image statt $IMAGE:$TAG."
  ok "$NEU_NAME mit $IMAGE:$TAG gestartet, $ALT_NAME bedient weiter alle Anfragen"

  if ! auf_app_warten "$NEU" "$HEALTH_FRIST"; then
    docker logs --tail 30 "$NEU" >&2 || true
    fehler "Healthcheck gescheitert: $NEU_NAME liefert die Anmeldeseite nach $HEALTH_FRIST s nicht (Logs oben)."
  fi
  ok "Healthcheck: $NEU_NAME liefert die Anmeldeseite"

  # Neue Anfragen gehen ab jetzt an den neuen; der alte bleibt für seine laufenden Anfragen bekannt
  caddy_upstream "$NEU_NAME" "$ALT_NAME" || fehler "Caddy lässt sich nicht auf $NEU_NAME umschalten."
  if ! auf_anmeldeseite_warten 30; then
    compose logs --tail 30 caddy >&2 || true
    fehler "https://$DOMAIN/anmelden antwortet über $NEU_NAME nach 30 s nicht (Logs von caddy oben)."
  fi
  ok "Caddy leitet an $NEU_NAME, https://$DOMAIN/anmelden antwortet"

  # Ab hier gilt der neue Stand, kein Rollback mehr
  env_setzen JOBFINDER_IMAGE_TAG "$TAG"
  ROLLBACK_ALT=
  ROLLBACK_NEU=
  # Anfragen, die noch am alten Container laufen, zu Ende laufen lassen
  frist=$((SECONDS + AUSLAUF_FRIST))
  until ohne_laufende_anfragen "$ALT_NAME"; do
    if (( SECONDS >= frist )); then
      printf '  ! %s hat nach %s s noch laufende Anfragen; sie brechen jetzt ab.\n' "$ALT_NAME" "$AUSLAUF_FRIST" >&2
      break
    fi
    sleep 0.5
  done
  docker stop "$ALT" >/dev/null
  docker rm "$ALT" >/dev/null
  ok "$ALT_NAME beendet, nachdem seine laufenden Anfragen fertig waren"
  caddy_upstream || fehler "Caddy lässt sich nicht auf den Dienst app zurückstellen."
fi
ok "JOBFINDER_IMAGE_TAG=$TAG in $ENV_DATEI"

# ── 5 ──────────────────────────────────────────────────────────────────────
schritt "5/6 worker und scheduler ersetzen"
# Erst stoppen, dann starten: Nie verarbeiten zwei Worker dieselbe Message, nie lösen zwei Scheduler
# denselben Task aus. Der Worker schließt die laufende Message ab (docker/consume.sh).
compose stop worker scheduler
laufende_consumer=$(compose ps -q --status running worker scheduler)
[[ -z "$laufende_consumer" ]] || fehler "worker oder scheduler läuft nach dem Stoppen noch."
ok "worker und scheduler gestoppt"
compose up -d --no-deps --wait --wait-timeout 300 worker scheduler
for dienst in app worker scheduler; do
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
compose logs --tail 30 app caddy >&2 || true
fehler "https://$DOMAIN/anmelden antwortet nach 3 Minuten nicht (Logs von app und caddy oben)."
