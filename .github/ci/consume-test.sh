#!/usr/bin/env bash
# Prüft, wie docker/consume.sh ein Stoppsignal an den Consumer weiterreicht (#131), mit einer
# Attrappe für bin/console statt Symfony:
# - Kommt SIGTERM, während der Consumer noch startet, verwirft Symfony das erste Signal. consume.sh
#   schickt es erneut, bis er endet.
# - Läuft der Consumer länger als die Startfrist, bekommt er das Signal genau einmal, auch wenn er
#   danach noch arbeitet (sonst bräche jedes weitere Signal das Warten des Anthropic-SDK vor einer
#   Wiederholung ab).
# Läuft als root in einem Debian-Container (setpriv, Nutzer www-data wie im Image), aus der CI:
#   docker run --rm -v "$PWD:/repo:ro" -w /repo debian:trixie bash .github/ci/consume-test.sh

set -euo pipefail

SKRIPT=$PWD/docker/consume.sh

pruefe() {
  local text="$1"; shift
  if "$@"; then
    printf 'OK   %s\n' "$text"
  else
    printf 'FEHL %s\n' "$text" >&2
    exit 1
  fi
}

# Attrappe für bin/console: migrations:up-to-date passt sofort. messenger:consume schreibt jedes
# Signal ins Protokoll; im MODUS start verwirft es das erste Signal (wie Symfony, solange es noch
# keinen Worker gibt). Ab dem ersten angenommenen Signal arbeitet es NACHLAUF Sekunden weiter
# (eine Message zu Ende) und endet dann.
attrappe() {
  cat <<'EOF'
#!/bin/sh
case "$1" in
    doctrine:migrations:up-to-date) exit 0 ;;
    messenger:consume) ;;
    *) exit 1 ;;
esac
signale=0
trap 'signale=$((signale + 1)); echo signal >> "$PROTOKOLL"' TERM
echo gestartet >> "$PROTOKOLL"
noetig=1
if [ "$MODUS" = start ]; then noetig=2; fi
ende=
while :; do
    sleep 0.1
    if [ -z "$ende" ] && [ "$signale" -ge "$noetig" ]; then
        ende=$(($(date +%s) + NACHLAUF))
    fi
    if [ -n "$ende" ] && [ "$(date +%s)" -ge "$ende" ]; then
        exit 0
    fi
done
EOF
}

# fall <modus> <warten vor dem Signal> <nachlauf> <ergebnisdatei>: startet consume.sh, schickt nach
# dem Start des Consumers und der Wartezeit SIGTERM an consume.sh (wie docker-init) und schreibt
# „<dauer_ms> <exit> <signale>“ in die Ergebnisdatei.
fall() {
  local modus=$1 warten=$2 nachlauf=$3 ergebnis=$4 ordner pid start code=0
  ordner=$(mktemp -d)
  mkdir "$ordner/bin"
  attrappe > "$ordner/bin/console"
  chmod 755 "$ordner" "$ordner/bin" "$ordner/bin/console"
  touch "$ordner/protokoll"
  chmod 666 "$ordner/protokoll"
  (cd "$ordner" && MODUS=$modus NACHLAUF=$nachlauf PROTOKOLL=$ordner/protokoll exec sh "$SKRIPT" async) &
  pid=$!
  for _ in $(seq 1 100); do
    if grep -q gestartet "$ordner/protokoll"; then break; fi
    sleep 0.1
  done
  grep -q gestartet "$ordner/protokoll"
  sleep "$warten"
  start=$(date +%s%N)
  kill -TERM "$pid"
  wait "$pid" || code=$?
  echo "$(( ($(date +%s%N) - start) / 1000000 )) $code $(grep -c signal "$ordner/protokoll" || true)" > "$ergebnis"
}

ergebnisse=$(mktemp -d)
# Beide Fälle parallel. Die Startfrist in consume.sh ist 10 s (ganze Sekunden, also höchstens
# knapp 11 s nach dem Start); 12 s liegen sicher dahinter.
fall start 0.2 0 "$ergebnisse/start" &
p1=$!
fall betrieb 12 3 "$ergebnisse/betrieb" &
p2=$!
wait "$p1"
wait "$p2"

read -r dauer code signale < "$ergebnisse/start"
echo "Signal beim Start: ${dauer} ms, Exit $code, $signale Signale beim Consumer"
pruefe "beim Start verworfenes Signal kommt erneut, Consumer endet in unter 3 s" \
  test "$dauer" -lt 3000 -a "$code" -eq 0 -a "$signale" -ge 2

read -r dauer code signale < "$ergebnisse/betrieb"
echo "Signal im laufenden Betrieb (3 s Nachlauf): ${dauer} ms, Exit $code, $signale Signale beim Consumer"
pruefe "nach der Startfrist genau ein Signal, Consumer arbeitet zu Ende" \
  test "$signale" -eq 1 -a "$code" -eq 0 -a "$dauer" -ge 2000
