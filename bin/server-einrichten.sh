#!/usr/bin/env bash
#
# Jobfinder: Einrichtung eines Debian-13-Servers (Konzept § 4.10, #68).
#
# Läuft AUF DEM SERVER als root. bin/wizard-server.sh kopiert es dorthin und ruft die
# Schritte einzeln auf; von Hand geht es genauso:
#   sudo bash server-einrichten.sh <schritt> [argumente]
#
# Jeder Schritt prüft erst, ob er schon erledigt ist, und lässt sich beliebig oft ausführen.
#
# Schritte:
#   grundeinrichtung "<öffentlicher SSH-Key>"   alle Schritte von pakete bis firewall
#   pakete                       Grundpakete (sudo, ufw, unattended-upgrades, curl …)
#   zeitzone                     Europe/Berlin
#   nutzer "<öffentlicher SSH-Key>"  Nutzer deploy mit sudo und diesem Key
#   swap                         2 GB Swap-Datei /swapfile
#   updates                      automatische Sicherheitsupdates
#   docker                       Docker Engine mit Compose-Plugin aus dem Repository von Docker
#   firewall                     ufw: nur 22, 80, 443 eingehend
#   ssh-absichern                Anmeldung nur per Key, kein root
#   deploy-key "<öffentlicher Key>"  Deploy-Key für GitHub Actions bei deploy eintragen (restrict)
#   app-verzeichnis              /opt/jobfinder mit .env.local (Rechte 600) und erzeugten Secrets;
#                                fehlende ergänzt es, vorhandene bleiben
#   env-setzen                   KEY=WERT-Zeilen von stdin in /opt/jobfinder/.env.local übernehmen
#   env-hat KEY                  Exit 0, wenn KEY in .env.local einen Wert hat
#   ping-url-pruefen             Ping-URL von healthchecks.io von stdin prüfen (Exit 0: gültig);
#                                braucht kein root, der Wizard ruft es auch lokal auf
#
# Umgebungsvariable OHNE_SYSTEMD=1 überspringt alles, was einen laufenden systemd oder Kernel-Rechte
# braucht (Dienste neu laden, Swap aktivieren, Firewall). Damit prüft die CI die übrigen Schritte
# in einem Debian-13-Container.

set -euo pipefail

NUTZER=deploy
APP_DIR=/opt/jobfinder
ENV_DATEI="$APP_DIR/.env.local"
SWAP_DATEI=/swapfile
SWAP_GROESSE=2G
SSH_KONFIG=/etc/ssh/sshd_config.d/10-jobfinder.conf

export DEBIAN_FRONTEND=noninteractive

ok()    { printf '  ✓ %s\n' "$1"; }
neu()   { printf '  + %s\n' "$1"; }
fehler() { printf '  ✗ %s\n' "$1" >&2; exit 1; }

ohne_systemd() { [[ "${OHNE_SYSTEMD:-0}" == 1 ]]; }

pruefe_root() {
  [[ "$(id -u)" -eq 0 ]] || fehler "Bitte als root ausführen (sudo bash $0 …)."
}

# Zufälliger Hex-Wert, nur Buchstaben und Ziffern (steht unverändert in der Datenbank-URL)
zufall_hex() {
  od -An -tx1 -N "$1" /dev/urandom | tr -d ' \n'
}

pakete_fehlen() {
  local p
  for p in "$@"; do
    dpkg-query -W -f='${Status}' "$p" 2>/dev/null | grep -q 'install ok installed' || return 0
  done
  return 1
}

installiere() {
  if pakete_fehlen "$@"; then
    apt-get update -qq
    apt-get install -y -qq --no-install-recommends "$@" >/dev/null
    neu "installiert: $*"
  else
    ok "schon installiert: $*"
  fi
}

schritt_pakete() {
  installiere sudo ufw unattended-upgrades apt-listchanges ca-certificates curl
}

schritt_zeitzone() {
  if [[ "$(readlink -f /etc/localtime)" == /usr/share/zoneinfo/Europe/Berlin ]]; then
    ok "Zeitzone ist Europe/Berlin"
    return
  fi
  ln -sf /usr/share/zoneinfo/Europe/Berlin /etc/localtime
  echo Europe/Berlin > /etc/timezone
  neu "Zeitzone auf Europe/Berlin gesetzt"
}

schritt_nutzer() {
  local key="${1:-}"
  [[ "$key" =~ ^(ssh-|ecdsa-|sk-) ]] || fehler "Öffentlicher SSH-Key fehlt oder sieht nicht wie einer aus."

  if id "$NUTZER" >/dev/null 2>&1; then
    ok "Nutzer $NUTZER gibt es"
  else
    useradd --create-home --shell /bin/bash "$NUTZER"
    neu "Nutzer $NUTZER angelegt"
  fi
  # Kein Passwort: Anmeldung nur per Key, sudo ohne Passwort (siehe unten)
  passwd -l "$NUTZER" >/dev/null 2>&1 || true

  if id -nG "$NUTZER" | tr ' ' '\n' | grep -qx sudo; then
    ok "$NUTZER ist in der Gruppe sudo"
  else
    usermod -aG sudo "$NUTZER"
    neu "$NUTZER in die Gruppe sudo aufgenommen"
  fi

  # deploy hat kein Passwort, also sudo ohne Passwort. Mit der Gruppe docker hat deploy ohnehin
  # root-gleiche Rechte; geschützt wird der Zugang durch den SSH-Key.
  local sudoers=/etc/sudoers.d/90-jobfinder-deploy
  local inhalt="$NUTZER ALL=(ALL) NOPASSWD:ALL"
  if [[ -f "$sudoers" ]] && [[ "$(cat "$sudoers")" == "$inhalt" ]]; then
    ok "sudo ohne Passwort für $NUTZER"
  else
    local tmp
    tmp=$(mktemp)
    printf '%s\n' "$inhalt" > "$tmp"
    visudo -cqf "$tmp" || fehler "sudoers-Eintrag ungültig"
    install -m 0440 -o root -g root "$tmp" "$sudoers"
    rm -f "$tmp"
    neu "sudo ohne Passwort für $NUTZER eingerichtet"
  fi

  local home ssh_dir keys
  home=$(getent passwd "$NUTZER" | cut -d: -f6)
  ssh_dir="$home/.ssh"
  keys="$ssh_dir/authorized_keys"
  install -d -m 0700 -o "$NUTZER" -g "$NUTZER" "$ssh_dir"
  touch "$keys"
  if grep -qxF "$key" "$keys"; then
    ok "SSH-Key ist für $NUTZER eingetragen"
  else
    printf '%s\n' "$key" >> "$keys"
    neu "SSH-Key für $NUTZER eingetragen"
  fi
  chown "$NUTZER:$NUTZER" "$keys"
  chmod 0600 "$keys"
}

# Deploy-Key für den Workflow „Deployment“ (#69). restrict: kein Terminal, keine Weiterleitungen;
# Befehle wie deploy.sh gehen weiter.
schritt_deploy_key() {
  local key="${1:-}"
  [[ "$key" =~ ^ssh-ed25519\ [A-Za-z0-9+/=]+(\ .*)?$ ]] || fehler "Öffentlicher Deploy-Key fehlt oder ist kein ed25519-Key."
  local home keys eintrag
  home=$(getent passwd "$NUTZER" | cut -d: -f6) || fehler "Nutzer $NUTZER fehlt, erst den Schritt nutzer ausführen."
  keys="$home/.ssh/authorized_keys"
  [[ -f "$keys" ]] || fehler "$keys fehlt, erst den Schritt nutzer ausführen."
  eintrag="restrict $key"
  if grep -qxF "$eintrag" "$keys"; then
    ok "Deploy-Key ist für $NUTZER eingetragen"
  else
    printf '%s\n' "$eintrag" >> "$keys"
    neu "Deploy-Key für $NUTZER eingetragen (restrict)"
  fi
  chown "$NUTZER:$NUTZER" "$keys"
  chmod 0600 "$keys"
}

schritt_swap() {
  if ohne_systemd; then
    ok "Swap übersprungen (OHNE_SYSTEMD)"
    return
  fi
  if [[ ! -f "$SWAP_DATEI" ]]; then
    fallocate -l "$SWAP_GROESSE" "$SWAP_DATEI" || dd if=/dev/zero of="$SWAP_DATEI" bs=1M count=2048 status=none
    chmod 0600 "$SWAP_DATEI"
    mkswap "$SWAP_DATEI" >/dev/null
    neu "Swap-Datei $SWAP_DATEI ($SWAP_GROESSE) angelegt"
  fi
  if swapon --show=NAME --noheadings | grep -qx "$SWAP_DATEI"; then
    ok "Swap $SWAP_DATEI ist aktiv"
  else
    swapon "$SWAP_DATEI"
    neu "Swap $SWAP_DATEI aktiviert"
  fi
  if grep -qE "^${SWAP_DATEI}[[:space:]]" /etc/fstab; then
    ok "Swap steht in /etc/fstab"
  else
    printf '%s none swap sw 0 0\n' "$SWAP_DATEI" >> /etc/fstab
    neu "Swap in /etc/fstab eingetragen (bleibt nach Neustart)"
  fi
}

schritt_updates() {
  installiere unattended-upgrades apt-listchanges
  # Täglich Paketlisten holen und Updates einspielen. Debians Standard in 50unattended-upgrades
  # nimmt nur die Sicherheitsupdates (Debian-Security).
  local datei=/etc/apt/apt.conf.d/20auto-upgrades
  local inhalt='APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";'
  if [[ -f "$datei" ]] && [[ "$(cat "$datei")" == "$inhalt" ]]; then
    ok "automatische Sicherheitsupdates sind an"
  else
    printf '%s\n' "$inhalt" > "$datei"
    neu "automatische Sicherheitsupdates eingeschaltet"
  fi
  grep -q 'Debian-Security' /etc/apt/apt.conf.d/50unattended-upgrades \
    || fehler "50unattended-upgrades enthält keine Debian-Security-Quelle"
}

schritt_docker() {
  # Offizielles Repository von Docker: https://docs.docker.com/engine/install/debian/
  local codename
  # shellcheck source=/dev/null
  codename=$(. /etc/os-release && echo "$VERSION_CODENAME")
  local quelle=/etc/apt/sources.list.d/docker.sources
  local inhalt
  inhalt="Types: deb
URIs: https://download.docker.com/linux/debian
Suites: $codename
Components: stable
Signed-By: /etc/apt/keyrings/docker.asc"

  if [[ -s /etc/apt/keyrings/docker.asc ]]; then
    ok "Schlüssel des Docker-Repositorys liegt vor"
  else
    installiere ca-certificates curl
    install -d -m 0755 /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/debian/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    neu "Schlüssel des Docker-Repositorys geholt"
  fi
  if [[ -f "$quelle" ]] && [[ "$(cat "$quelle")" == "$inhalt" ]]; then
    ok "Docker-Repository ist eingetragen ($codename)"
  else
    printf '%s\n' "$inhalt" > "$quelle"
    apt-get update -qq
    neu "Docker-Repository eingetragen ($codename)"
  fi

  installiere docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin

  if id -nG "$NUTZER" | tr ' ' '\n' | grep -qx docker; then
    ok "$NUTZER ist in der Gruppe docker"
  else
    usermod -aG docker "$NUTZER"
    neu "$NUTZER in die Gruppe docker aufgenommen"
  fi

  if ohne_systemd; then
    ok "Docker-Dienst übersprungen (OHNE_SYSTEMD)"
  else
    systemctl enable --now docker >/dev/null
    ok "Docker läuft: $(docker --version)"
  fi
}

schritt_firewall() {
  if ohne_systemd; then
    ok "Firewall übersprungen (OHNE_SYSTEMD)"
    return
  fi
  installiere ufw
  # Idempotent: ufw überspringt vorhandene Regeln. 443/udp für HTTP/3 (Caddy).
  ufw default deny incoming >/dev/null
  ufw default allow outgoing >/dev/null
  ufw allow 22/tcp >/dev/null
  ufw allow 80/tcp >/dev/null
  ufw allow 443/tcp >/dev/null
  ufw allow 443/udp >/dev/null
  if ufw status | grep -q '^Status: active'; then
    ufw reload >/dev/null
    ok "Firewall ist an (22, 80, 443)"
  else
    ufw --force enable >/dev/null
    neu "Firewall eingeschaltet (22, 80, 443)"
  fi
}

schritt_ssh_absichern() {
  installiere openssh-server
  # Liegt vor anderen Dateien in sshd_config.d (z. B. 50-cloud-init.conf); bei sshd gilt der
  # erste Wert, deshalb gewinnt diese Datei.
  local inhalt='# Jobfinder (bin/server-einrichten.sh): Anmeldung nur per SSH-Key, kein root
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes'

  local home
  home=$(getent passwd "$NUTZER" | cut -d: -f6) || fehler "Nutzer $NUTZER fehlt, erst den Schritt nutzer ausführen."
  [[ -s "$home/.ssh/authorized_keys" ]] || fehler "$NUTZER hat keinen SSH-Key; root-Login bleibt an."

  if [[ -f "$SSH_KONFIG" ]] && [[ "$(cat "$SSH_KONFIG")" == "$inhalt" ]]; then
    ok "SSH: nur Key, kein root (schon eingestellt)"
  else
    printf '%s\n' "$inhalt" > "$SSH_KONFIG"
    chmod 0644 "$SSH_KONFIG"
    neu "SSH: nur Key, kein root eingestellt"
  fi
  # Ohne gültige Konfiguration nicht neu laden, sonst sperrt man sich aus
  mkdir -p /run/sshd
  sshd -t || { rm -f "$SSH_KONFIG"; fehler "sshd-Konfiguration ungültig, Änderung zurückgenommen"; }
  local wirksam
  wirksam=$(sshd -T -C user=root,host=localhost,addr=127.0.0.1 2>/dev/null)
  grep -qx 'permitrootlogin no' <<<"$wirksam" || fehler "PermitRootLogin ist nicht no (andere Datei in sshd_config.d?)"
  grep -qx 'passwordauthentication no' <<<"$wirksam" || fehler "PasswordAuthentication ist nicht no (andere Datei in sshd_config.d?)"
  grep -qx 'kbdinteractiveauthentication no' <<<"$wirksam" || fehler "KbdInteractiveAuthentication ist nicht no"

  if ohne_systemd; then
    ok "SSH-Dienst neu laden übersprungen (OHNE_SYSTEMD)"
  else
    systemctl reload ssh
    ok "SSH-Dienst neu geladen"
  fi
}

# Setzt KEY=WERT in .env.local (ersetzt eine vorhandene Zeile). WERT wird unverändert geschrieben.
env_setzen() {
  local key="$1" wert="$2" tmp
  [[ "$key" =~ ^[A-Z_][A-Z0-9_]*$ ]] || fehler "Ungültiger Name: $key"
  tmp=$(mktemp)
  grep -v "^${key}=" "$ENV_DATEI" > "$tmp" || true
  printf '%s=%s\n' "$key" "$wert" >> "$tmp"
  install -m 0600 -o "$NUTZER" -g "$NUTZER" "$tmp" "$ENV_DATEI"
  rm -f "$tmp"
}

env_wert() {
  local zeile
  zeile=$(grep "^${1}=" "$ENV_DATEI" 2>/dev/null | tail -n 1) || return 1
  printf '%s' "${zeile#*=}"
}

# Zufälliger Wert aus so vielen Bytes, base64 in einer Zeile (für LLM_KEY_SCHLUESSEL, 32 Byte)
zufall_base64() {
  head -c "$1" /dev/urandom | base64 -w 0
}

# Erzeugt KEY nur, wenn er fehlt: ein geändertes POSTGRES_PASSWORD passt nicht mehr zur Datenbank,
# ein geänderter LLM_KEY_SCHLUESSEL nicht mehr zu den gespeicherten API-Keys. Format hex (Standard) oder base64.
env_erzeugen() {
  local key="$1" bytes="$2" format="${3:-hex}"
  if [[ -n "$(env_wert "$key" || true)" ]]; then
    ok "$key ist gesetzt"
  elif [[ "$format" == base64 ]]; then
    env_setzen "$key" "$(zufall_base64 "$bytes")"
    neu "$key erzeugt"
  else
    env_setzen "$key" "$(zufall_hex "$bytes")"
    neu "$key erzeugt"
  fi
}

schritt_app_verzeichnis() {
  id "$NUTZER" >/dev/null 2>&1 || fehler "Nutzer $NUTZER fehlt, erst den Schritt nutzer ausführen."
  if [[ -d "$APP_DIR" ]]; then
    ok "$APP_DIR gibt es"
  else
    neu "$APP_DIR angelegt"
  fi
  install -d -m 0750 -o "$NUTZER" -g "$NUTZER" "$APP_DIR"

  if [[ ! -f "$ENV_DATEI" ]]; then
    printf '# Werte und Secrets für compose.prod.yaml (README, „Produktion“). Nur für %s lesbar.\n' "$NUTZER" > "$ENV_DATEI"
    neu "$ENV_DATEI angelegt"
  fi
  chown "$NUTZER:$NUTZER" "$ENV_DATEI"
  chmod 0600 "$ENV_DATEI"

  env_erzeugen APP_SECRET 32
  env_erzeugen POSTGRES_PASSWORD 32
  env_erzeugen REGISTRIERUNG_SETUP_TOKEN 24
  # Server-Schlüssel für die eigenen API-Keys der Jobsuchenden (ADR 0006); bin/wizard-server.sh zeigt ihn
  # nach dem Erzeugen einmal an (Passwortmanager, er liegt nicht im Backup)
  env_erzeugen LLM_KEY_SCHLUESSEL 32 base64
}

# Prüft eine Ping-URL von healthchecks.io (#84): genau eine URL der Form https://hc-ping.com/<check-id>
# oder https://hc-ping.com/<ping-key>/<slug>. Bei einer ungültigen URL steht der Grund auf stdout
# (nie die URL selbst, sie ist geheim) und der Exit-Code ist 1.
ping_url_pruefen() {
  local url="$1"
  if [[ -z "$url" ]]; then
    echo "Die Ping-URL ist leer."
  elif [[ "$url" == *[[:cntrl:]]* ]]; then
    echo "Die Ping-URL enthält Steuerzeichen (z. B. von Pfeiltasten oder einem Zeilenumbruch)."
  elif [[ "${url#*://}" == *://* ]]; then
    echo "Die Ping-URL enthält mehr als ein https://, wohl mehrfach eingefügt."
  elif [[ "$url" == *[[:space:]]* ]]; then
    echo "Die Ping-URL enthält Leerzeichen."
  elif [[ "$url" != https://hc-ping.com/* ]]; then
    echo "Die Ping-URL muss mit https://hc-ping.com/ beginnen."
  elif ! [[ "$url" =~ ^https://hc-ping\.com/[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)?$ ]]; then
    echo "Nach https://hc-ping.com/ darf nur die Check-ID oder Ping-Key/Slug folgen (Buchstaben, Ziffern, - und _)."
  else
    return 0
  fi
  return 1
}

schritt_ping_url_pruefen() {
  local url grund
  url=$(cat)
  grund=$(ping_url_pruefen "$url") || { printf '%s\n' "$grund" >&2; exit 1; }
}

# Liest KEY=WERT-Zeilen von stdin (Secrets nicht als Argument, damit sie nicht in ps auftauchen).
# Leere Zeilen und Kommentare werden übersprungen, leere Werte ändern nichts.
schritt_env_setzen() {
  [[ -f "$ENV_DATEI" ]] || fehler "$ENV_DATEI fehlt, erst den Schritt app-verzeichnis ausführen."
  local zeile key wert grund
  while IFS= read -r zeile || [[ -n "$zeile" ]]; do
    [[ -z "$zeile" || "$zeile" == \#* ]] && continue
    key="${zeile%%=*}"
    wert="${zeile#*=}"
    [[ -z "$wert" ]] && continue
    if [[ "$key" == HEARTBEAT_PING_URL ]]; then
      grund=$(ping_url_pruefen "$wert") || fehler "HEARTBEAT_PING_URL nicht übernommen: $grund"
    fi
    env_setzen "$key" "$wert"
    neu "$key in .env.local gesetzt"
  done
}

schritt_env_hat() {
  [[ -n "${1:-}" ]] || fehler "Name fehlt"
  [[ -n "$(env_wert "$1" || true)" ]]
}

main() {
  local schritt="${1:-}"
  shift || true
  # Reine Prüfung ohne Wirkung auf das System, deshalb ohne root
  if [[ "$schritt" == ping-url-pruefen ]]; then
    schritt_ping_url_pruefen
    return
  fi
  pruefe_root
  case "$schritt" in
    grundeinrichtung)
      schritt_pakete
      schritt_zeitzone
      schritt_nutzer "${1:-}"
      schritt_swap
      schritt_updates
      schritt_docker
      schritt_firewall
      ;;
    pakete)          schritt_pakete ;;
    zeitzone)        schritt_zeitzone ;;
    nutzer)          schritt_nutzer "${1:-}" ;;
    deploy-key)      schritt_deploy_key "${1:-}" ;;
    swap)            schritt_swap ;;
    updates)         schritt_updates ;;
    docker)          schritt_docker ;;
    firewall)        schritt_firewall ;;
    ssh-absichern)   schritt_ssh_absichern ;;
    app-verzeichnis) schritt_app_verzeichnis ;;
    env-setzen)      schritt_env_setzen ;;
    env-hat)         schritt_env_hat "${1:-}" ;;
    *)
      sed -n '2,/^$/p' "$0" | sed 's/^# \{0,1\}//' >&2
      exit 2
      ;;
  esac
}

main "$@"
