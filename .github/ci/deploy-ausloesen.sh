#!/usr/bin/env bash
#
# Für den Workflow „Deployment“ (.github/workflows/deploy.yml, #69): kopiert bin/deploy.sh und
# compose.prod.yaml per SSH nach /opt/jobfinder auf den Server und ruft dort deploy.sh <tag> auf.
#
# Aufruf aus dem Projektordner:
#   .github/ci/deploy-ausloesen.sh <tag>
#
# Umgebung (GitHub-Secrets, erzeugt von bin/wizard-server.sh):
#   DEPLOY_HOST          Adresse des Servers (IPv4 oder Name)
#   DEPLOY_SSH_KEY       privater Deploy-Key (ed25519) für den Nutzer deploy
#   DEPLOY_KNOWN_HOSTS   Host-Keys des Servers als known_hosts-Zeilen
# ANLASS=automatisch (nach einem Merge) oder manuell (Run workflow). Fehlen automatisch ALLE drei
# Secrets, ist der Server noch nicht eingerichtet: Hinweis, Exit 0. Sonst ist jedes fehlende Secret
# ein Fehler.
#
# NUR_PRUEFEN=1 prüft Tag und Secrets und hört vor der SSH-Verbindung auf (CI-Test).

set -euo pipefail

NUTZER=deploy
APP_DIR=/opt/jobfinder

zusammenfassung() {
  if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then
    printf '%s\n' "$@" >> "$GITHUB_STEP_SUMMARY"
  fi
}

fehler() {
  printf '::error title=Deployment nicht möglich::%s\n' "$1"
  zusammenfassung "### Deployment nicht möglich" "" "$1"
  exit 1
}

TAG="${1:-}"
ANLASS="${ANLASS:-manuell}"

[[ "$TAG" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$ ]] \
  || fehler "Ungültiger Image-Tag: '$TAG'. Erwartet wird ein Tag aus der Registry, z. B. sha-1a2b3c4."

fehlend=()
for name in DEPLOY_HOST DEPLOY_SSH_KEY DEPLOY_KNOWN_HOSTS; do
  [[ -n "${!name:-}" ]] || fehlend+=("$name")
done

if (( ${#fehlend[@]} == 3 )) && [[ "$ANLASS" == automatisch ]]; then
  meldung="Kein Server eingerichtet: Die GitHub-Secrets DEPLOY_HOST, DEPLOY_SSH_KEY und DEPLOY_KNOWN_HOSTS fehlen. Sie entstehen mit bin/wizard-server.sh (README, Abschnitt Deployment). $TAG wurde nicht ausgerollt."
  printf '::warning title=Deployment übersprungen::%s\n' "$meldung"
  zusammenfassung "### Deployment übersprungen" "" "$meldung"
  exit 0
fi
if (( ${#fehlend[@]} )); then
  fehler "Es fehlen die GitHub-Secrets ${fehlend[*]}. Sie entstehen mit bin/wizard-server.sh (README, Abschnitt Deployment)."
fi

if [[ "${NUR_PRUEFEN:-0}" == 1 ]]; then
  echo "Tag und Secrets in Ordnung: $TAG"
  exit 0
fi

ssh_dir=$(mktemp -d)
trap 'rm -rf "$ssh_dir"' EXIT
printf '%s\n' "$DEPLOY_SSH_KEY" > "$ssh_dir/key"
printf '%s\n' "$DEPLOY_KNOWN_HOSTS" > "$ssh_dir/known_hosts"
chmod 600 "$ssh_dir/key" "$ssh_dir/known_hosts"

# Nur mit dem bekannten Host-Key, ohne Rückfragen. APP_DIR und der geprüfte TAG werden hier
# eingesetzt und auf dem Server ausgeführt; das ist gewollt.
# shellcheck disable=SC2029
fern() {
  ssh -i "$ssh_dir/key" -o IdentitiesOnly=yes -o BatchMode=yes \
    -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$ssh_dir/known_hosts" \
    -o ConnectTimeout=20 -o ServerAliveInterval=30 \
    "$NUTZER@$DEPLOY_HOST" "$@"
}

echo "Kopiere bin/deploy.sh und compose.prod.yaml nach $DEPLOY_HOST:$APP_DIR"
fern "cat > $APP_DIR/deploy.sh.neu" < bin/deploy.sh
fern "cat > $APP_DIR/compose.prod.yaml.neu" < compose.prod.yaml
fern "cd $APP_DIR && chmod 755 deploy.sh.neu && chmod 644 compose.prod.yaml.neu && mv deploy.sh.neu deploy.sh && mv compose.prod.yaml.neu compose.prod.yaml"

echo "Starte $APP_DIR/deploy.sh $TAG"
if fern "$APP_DIR/deploy.sh $TAG" </dev/null; then
  zusammenfassung "### Deployment von \`$TAG\` fertig" "" "Ausgerollt auf \`$DEPLOY_HOST\`."
else
  code=$?
  zusammenfassung "### Deployment von \`$TAG\` fehlgeschlagen" "" "Exit-Code $code, Einzelheiten im Log dieses Schritts. Rollback: README, Abschnitt Deployment."
  printf '::error title=Deployment fehlgeschlagen::deploy.sh %s endete mit Exit-Code %s\n' "$TAG" "$code"
  exit "$code"
fi
