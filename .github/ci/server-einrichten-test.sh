#!/usr/bin/env bash
# Die Prüfungen in bash -c '…' expandieren erst dort, nicht hier
# shellcheck disable=SC2016
#
# Prüft bin/server-einrichten.sh in einem frischen Debian-13-Container (ohne systemd).
# Aufruf aus dem Projektordner:
#   docker run --rm -v "$PWD:/repo:ro" -w /repo debian:trixie bash .github/ci/server-einrichten-test.sh
#
# Prüft die Schritte ohne systemd (Nutzer, Docker-Konfiguration, /opt/jobfinder, SSH-Konfiguration),
# dass ein zweiter Lauf nichts mehr ändert und dass compose.prod.yaml die erzeugte .env.local annimmt.

set -euo pipefail

SKRIPT=/repo/bin/server-einrichten.sh
KEY='ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBeispielBeispielBeispielBeispielBeispie ci@jobfinder'
DEPLOY_KEY='ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDeployDeployDeployDeployDeployDeployDep jobfinder-deploy@github-actions'
export OHNE_SYSTEMD=1

pruefe() {
  local text="$1"; shift
  if "$@"; then
    printf 'OK   %s\n' "$text"
  else
    printf 'FEHL %s\n' "$text" >&2
    exit 1
  fi
}

# Wie ein frischer Debian-Server: Cloud-Image erlaubt Passwort-Login in sshd_config.d
mkdir -p /etc/ssh/sshd_config.d
printf 'PasswordAuthentication yes\n' > /etc/ssh/sshd_config.d/50-cloud-init.conf

echo '── Erster Lauf'
bash "$SKRIPT" grundeinrichtung "$KEY"
bash "$SKRIPT" ssh-absichern
bash "$SKRIPT" deploy-key "$DEPLOY_KEY"
bash "$SKRIPT" app-verzeichnis
printf 'JOBFINDER_DOMAIN=jobfinder.example.org\nHEARTBEAT_PING_URL=\n# Kommentar\nBACKUP_DRIVE_TOKEN=%s\n' \
  "'{\"access_token\":\"x\",\"expiry\":\"2026-01-01T00:00:00Z\"}'" | bash "$SKRIPT" env-setzen
cp /opt/jobfinder/.env.local /tmp/env-nach-lauf-1

echo '── Zweiter Lauf: darf nichts ändern'
ausgabe=$( {
  bash "$SKRIPT" grundeinrichtung "$KEY"
  bash "$SKRIPT" ssh-absichern
  bash "$SKRIPT" deploy-key "$DEPLOY_KEY"
  bash "$SKRIPT" app-verzeichnis
} 2>&1 )
printf '%s\n' "$ausgabe"
pruefe "zweiter Lauf ohne Änderung" bash -c '! grep -q "^  + " <<<"$1"' _ "$ausgabe"
pruefe "Secrets bleiben beim zweiten Lauf" cmp -s /tmp/env-nach-lauf-1 /opt/jobfinder/.env.local

echo '── Nutzer'
pruefe "deploy existiert" id deploy
pruefe "deploy in sudo und docker" bash -c 'id -nG deploy | tr " " "\n" | grep -qx sudo && id -nG deploy | tr " " "\n" | grep -qx docker'
pruefe "deploy ohne Passwort (gesperrt)" bash -c '[[ "$(passwd -S deploy | cut -d" " -f2)" == L ]]'
pruefe "sudo ohne Passwort für deploy" bash -c 'sudo -l -U deploy | grep -q "NOPASSWD: ALL"'
pruefe "deploy darf sudo ohne Passwort" su deploy -c 'sudo -n true'
pruefe ".ssh hat 700" bash -c '[[ "$(stat -c "%a %U" /home/deploy/.ssh)" == "700 deploy" ]]'
pruefe "authorized_keys hat 600 und den Key genau einmal" bash -c \
  '[[ "$(stat -c "%a %U" /home/deploy/.ssh/authorized_keys)" == "600 deploy" && "$(grep -cxF "$1" /home/deploy/.ssh/authorized_keys)" == 1 ]]' _ "$KEY"
pruefe "Deploy-Key genau einmal, mit restrict" bash -c \
  '[[ "$(grep -cxF "restrict $1" /home/deploy/.ssh/authorized_keys)" == 1 ]]' _ "$DEPLOY_KEY"
pruefe "deploy-key lehnt andere Key-Typen ab" bash -c '! bash "$1" deploy-key "ssh-rsa AAAAB3Nza x" 2>/dev/null' _ "$SKRIPT"

echo '── System'
pruefe "Zeitzone Europe/Berlin" bash -c '[[ "$(readlink -f /etc/localtime)" == /usr/share/zoneinfo/Europe/Berlin ]]'
pruefe "automatische Updates an" grep -q 'Unattended-Upgrade "1"' /etc/apt/apt.conf.d/20auto-upgrades
pruefe "nur Sicherheitsupdates (Debian-Security)" grep -q 'label=Debian-Security' /etc/apt/apt.conf.d/50unattended-upgrades
pruefe "ufw installiert" command -v ufw

echo '── Docker'
pruefe "Docker-Repository für trixie" grep -qx 'Suites: trixie' /etc/apt/sources.list.d/docker.sources
pruefe "Docker Engine aus dem Docker-Repository" bash -c 'apt-cache policy docker-ce | grep -q download.docker.com'
pruefe "Compose-Plugin" docker compose version

echo '── SSH'
wirksam=$(sshd -T -C user=root,host=localhost,addr=127.0.0.1)
pruefe "kein root-Login" grep -qx 'permitrootlogin no' <<<"$wirksam"
pruefe "kein Passwort-Login trotz 50-cloud-init.conf" grep -qx 'passwordauthentication no' <<<"$wirksam"
pruefe "Key-Login an" grep -qx 'pubkeyauthentication yes' <<<"$wirksam"

echo '── /opt/jobfinder'
pruefe "/opt/jobfinder gehört deploy" bash -c '[[ "$(stat -c "%U" /opt/jobfinder)" == deploy ]]'
pruefe ".env.local hat 600 und gehört deploy" bash -c '[[ "$(stat -c "%a %U" /opt/jobfinder/.env.local)" == "600 deploy" ]]'
pruefe "APP_SECRET erzeugt (64 Hex)" grep -qE '^APP_SECRET=[0-9a-f]{64}$' /opt/jobfinder/.env.local
pruefe "POSTGRES_PASSWORD erzeugt (64 Hex)" grep -qE '^POSTGRES_PASSWORD=[0-9a-f]{64}$' /opt/jobfinder/.env.local
pruefe "Setup-Token erzeugt (48 Hex)" grep -qE '^REGISTRIERUNG_SETUP_TOKEN=[0-9a-f]{48}$' /opt/jobfinder/.env.local
pruefe "LLM_KEY_SCHLUESSEL erzeugt (32 Byte base64)" bash -c \
  'wert=$(grep "^LLM_KEY_SCHLUESSEL=" /opt/jobfinder/.env.local | cut -d= -f2-) && [[ "$wert" =~ ^[A-Za-z0-9+/]{43}=$ ]] && [[ "$(printf "%s" "$wert" | base64 -d | wc -c)" == 32 ]]'

# Bestehender Server ohne LLM_KEY_SCHLUESSEL (#117): app-verzeichnis ergänzt ihn, alles andere bleibt
grep -v '^LLM_KEY_SCHLUESSEL=' /opt/jobfinder/.env.local > /tmp/env-ohne-llm-key
install -m 0600 -o deploy -g deploy /tmp/env-ohne-llm-key /opt/jobfinder/.env.local
ausgabe=$(bash "$SKRIPT" app-verzeichnis 2>&1)
printf '%s\n' "$ausgabe"
pruefe "fehlender LLM_KEY_SCHLUESSEL wird ergänzt" grep -q '^  + LLM_KEY_SCHLUESSEL erzeugt' <<<"$ausgabe"
pruefe "dabei bleiben die übrigen Secrets" bash -c 'diff <(grep -v "^LLM_KEY_SCHLUESSEL=" /opt/jobfinder/.env.local) /tmp/env-ohne-llm-key'
pruefe "LLM_KEY_SCHLUESSEL steht genau einmal da" bash -c '[[ "$(grep -c "^LLM_KEY_SCHLUESSEL=" /opt/jobfinder/.env.local)" == 1 ]]'
cp /opt/jobfinder/.env.local /tmp/env-mit-llm-key
ausgabe=$(bash "$SKRIPT" app-verzeichnis 2>&1)
pruefe "ein vorhandener LLM_KEY_SCHLUESSEL wird nicht überschrieben" cmp -s /tmp/env-mit-llm-key /opt/jobfinder/.env.local
pruefe "und nicht erneut als erzeugt gemeldet" bash -c '! grep -q "LLM_KEY_SCHLUESSEL erzeugt" <<<"$1"' _ "$ausgabe"
pruefe "Domain übernommen" grep -qx 'JOBFINDER_DOMAIN=jobfinder.example.org' /opt/jobfinder/.env.local
pruefe "leerer Wert wird nicht geschrieben" bash -c '! grep -q "^HEARTBEAT_PING_URL=" /opt/jobfinder/.env.local'
pruefe "env-hat erkennt gesetzte Werte" bash "$SKRIPT" env-hat JOBFINDER_DOMAIN
pruefe "env-hat erkennt fehlende Werte" bash -c '! bash "$1" env-hat HEARTBEAT_PING_URL' _ "$SKRIPT"

printf 'JOBFINDER_DOMAIN=jobfinder2.example.org\n' | bash "$SKRIPT" env-setzen
pruefe "env-setzen ersetzt statt anzuhängen" bash -c '[[ "$(grep -c "^JOBFINDER_DOMAIN=" /opt/jobfinder/.env.local)" == 1 ]] && grep -qx "JOBFINDER_DOMAIN=jobfinder2.example.org" /opt/jobfinder/.env.local'

echo '── Ping-URL (#84)'
# ping-url-pruefen liest die URL von stdin; Exit 0 nur für eine gültige URL von healthchecks.io
ping_url_gueltig() { printf '%s' "$1" | bash "$SKRIPT" ping-url-pruefen >/dev/null 2>&1; }
ping_url_ungueltig() { ! ping_url_gueltig "$1"; }
CHECK_ID=0b7a1c52-1d2f-4f0e-9a3b-6c4d5e6f7a8b
pruefe "Check-ID gültig" ping_url_gueltig "https://hc-ping.com/$CHECK_ID"
pruefe "Ping-Key mit Slug gültig" ping_url_gueltig 'https://hc-ping.com/fqOOd6-F4MMNuCEnzTU01w/jobfinder'
pruefe "leer ungültig" ping_url_ungueltig ''
for ungueltig in \
  "http://hc-ping.com/$CHECK_ID" \
  "https://hc-ping.com/" \
  "https://example.org/$CHECK_ID" \
  "https://hc-ping.com/$CHECK_ID https://hc-ping.com/$CHECK_ID" \
  "https://hc-ping.com/${CHECK_ID}https://hc-ping.com/$CHECK_ID" \
  "https://hc-ping.com/$CHECK_ID"$'\e[A' \
  "https://hc-ping.com/$CHECK_ID"$'\e[A'"https://hc-ping.com/$CHECK_ID" \
  "https://hc-ping.com/$CHECK_ID/jobfinder/mehr" \
  "https://hc-ping.com/$CHECK_ID?x=1"; do
  pruefe "ungültig: $(printf '%q' "$ungueltig")" ping_url_ungueltig "$ungueltig"
done
pruefe "Fehlermeldung nennt die URL nicht" bash -c \
  '! printf "%s" "https://hc-ping.com/$1 https://hc-ping.com/$1" | bash "$2" ping-url-pruefen 2>&1 | grep -q "$1"' _ "$CHECK_ID" "$SKRIPT"
pruefe "ping-url-pruefen braucht kein root" su deploy -c \
  "printf '%s' 'https://hc-ping.com/$CHECK_ID' | bash $SKRIPT ping-url-pruefen"

pruefe "env-setzen lehnt eine verstümmelte Ping-URL ab" bash -c \
  '! printf "HEARTBEAT_PING_URL=https://hc-ping.com/%s\e[Ahttps://hc-ping.com/%s\n" "$1" "$1" | bash "$2" env-setzen' _ "$CHECK_ID" "$SKRIPT"
pruefe "die verstümmelte Ping-URL steht nicht in .env.local" bash -c '! grep -q "^HEARTBEAT_PING_URL=" /opt/jobfinder/.env.local'
printf 'HEARTBEAT_PING_URL=https://hc-ping.com/%s\n' "$CHECK_ID" | bash "$SKRIPT" env-setzen
pruefe "env-setzen übernimmt eine gültige Ping-URL" grep -qx "HEARTBEAT_PING_URL=https://hc-ping.com/$CHECK_ID" /opt/jobfinder/.env.local

install -m 0644 -o deploy -g deploy /repo/compose.prod.yaml /opt/jobfinder/compose.prod.yaml
pruefe "compose.prod.yaml nimmt .env.local an (als deploy)" su deploy -c \
  'cd /opt/jobfinder && docker compose -f compose.prod.yaml --env-file .env.local config --quiet'
pruefe "Werte kommen in der Datenbank-URL an" su deploy -c \
  'cd /opt/jobfinder && docker compose -f compose.prod.yaml --env-file .env.local config --format json | grep -q "postgresql://jobfinder:$(grep ^POSTGRES_PASSWORD= .env.local | cut -d= -f2)@db:5432"'

echo 'Alles geprüft.'
