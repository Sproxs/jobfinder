#!/usr/bin/env bash
# Die Prüfungen in bash -c '…' expandieren erst dort, nicht hier
# shellcheck disable=SC2016
#
# Prüft .github/ci/deploy-ausloesen.sh ohne Server (#69): Hinweis statt Fehler, wenn nach einem
# Merge alle Secrets fehlen; Fehler bei fehlenden Secrets von Hand oder bei einem Teil der Secrets;
# ungültige Tags werden abgelehnt. Aufruf aus dem Projektordner:
#   .github/ci/deploy-ausloesen-test.sh

set -euo pipefail

SKRIPT=.github/ci/deploy-ausloesen.sh
ausgabe=$(mktemp)
trap 'rm -f "$ausgabe"' EXIT
unset DEPLOY_HOST DEPLOY_SSH_KEY DEPLOY_KNOWN_HOSTS GITHUB_STEP_SUMMARY NUR_PRUEFEN || true

pruefe() {
  local text="$1"; shift
  if "$@"; then
    printf 'OK   %s\n' "$text"
  else
    printf 'FEHL %s\n' "$text" >&2
    cat "$ausgabe" >&2
    exit 1
  fi
}

scheitert() {
  ! "$@" > "$ausgabe" 2>&1
}

pruefe "nach einem Merge ohne alle Secrets: kein Fehler" bash -c 'ANLASS=automatisch "$1" sha-1a2b3c4 > "$2"' _ "$SKRIPT" "$ausgabe"
pruefe "… aber eine klare Meldung" grep -q '::warning title=Deployment übersprungen::Kein Server eingerichtet' "$ausgabe"

pruefe "von Hand ohne Secrets: Fehler" scheitert env ANLASS=manuell "$SKRIPT" sha-1a2b3c4
pruefe "… nennt alle drei" grep -q '::error.*DEPLOY_HOST DEPLOY_SSH_KEY DEPLOY_KNOWN_HOSTS' "$ausgabe"

pruefe "nach einem Merge mit einem Teil der Secrets: Fehler" scheitert env ANLASS=automatisch DEPLOY_HOST=192.0.2.1 "$SKRIPT" sha-1a2b3c4
pruefe "… nennt die fehlenden" grep -q 'fehlen die GitHub-Secrets DEPLOY_SSH_KEY DEPLOY_KNOWN_HOSTS' "$ausgabe"

export DEPLOY_HOST=192.0.2.1 DEPLOY_SSH_KEY=schluessel DEPLOY_KNOWN_HOSTS=hostkeys NUR_PRUEFEN=1
pruefe "ungültiger Tag wird abgelehnt" scheitert env ANLASS=manuell "$SKRIPT" 'sha-1; rm -rf /'
pruefe "… mit Meldung" grep -q 'Ungültiger Image-Tag' "$ausgabe"
pruefe "leerer Tag wird abgelehnt" scheitert env ANLASS=manuell "$SKRIPT" ''
pruefe "mit allen Secrets und gültigem Tag geht es weiter" bash -c 'ANLASS=automatisch "$1" sha-1a2b3c4 > "$2"' _ "$SKRIPT" "$ausgabe"
pruefe "… bis zur SSH-Verbindung" grep -q 'in Ordnung: sha-1a2b3c4' "$ausgabe"

echo 'Alles geprüft.'
