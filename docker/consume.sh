#!/bin/sh
# Startet einen Messenger-Consumer für die Container `worker` (Transport async) und
# `scheduler` (Transport scheduler_default), sobald die Datenbank migriert ist.
# Aufruf: jobfinder-consume <transport>
set -e

# Eigene Signal-Handler: Bis die Migrationen da sind, beenden sie die Shell samt dem laufenden
# Befehl; danach reichen sie das Signal an den Consumer weiter (unten). In compose.yaml und compose.prod.yaml ist docker-init PID 1
# (init: true) und reicht das Signal an diese Shell weiter. Ohne init (z. B. `docker run`) ist die
# Shell selbst PID 1; PID 1 ignoriert Signale ohne eigenen Handler, `docker stop` würde dann 10 s
# warten und den Container hart beenden (Exit 137). Das Image erbt von php-fpm STOPSIGNAL SIGQUIT,
# deshalb auch QUIT. Das Signal erreicht nur diese Shell, deshalb beendet der trap auch den gerade
# laufenden Befehl. Die Befehle laufen im Hintergrund
# mit `wait`, weil die Shell einen trap erst nach einem Vordergrundbefehl ausführt, `wait` aber
# sofort unterbricht.
kind=
beenden() {
    if [ -n "$kind" ]; then kill "$kind" 2>/dev/null || true; fi
    exit "$1"
}
trap 'beenden 130' INT
trap 'beenden 131' QUIT
trap 'beenden 143' TERM

warten_auf() {
    "$@" &
    kind=$!
    wait "$kind"
}

until warten_auf setpriv --reuid=www-data --regid=www-data --init-groups \
    bin/console doctrine:migrations:up-to-date --quiet; do
    echo "Warte auf die Datenbank-Migrationen (bin/console doctrine:migrations:migrate) …"
    warten_auf sleep 5
done

# Nach einer Stunde beendet sich der Consumer und Docker startet ihn neu (restart in compose.yaml).
# So lädt er geänderten Code nach und wächst nicht unbegrenzt.
setpriv --reuid=www-data --regid=www-data --init-groups \
    bin/console messenger:consume "$@" -vv --time-limit=3600 --memory-limit=256M &
kind=$!

# Ab hier reichen die Handler das Signal an messenger:consume weiter, statt die Shell zu beenden:
# Der Consumer schließt die laufende Message ab und endet dann von selbst. Kommt das Signal, während
# er noch startet, verwirft Symfony es (es gibt noch keinen Worker, den es stoppen könnte), und er
# liefe weiter, bis docker stop ihn nach 10 s hart beendet (Exit 137, #131). Deshalb kein exec,
# und ein Hintergrundprozess schickt das Signal alle 0,5 s erneut, bis der Consumer endet. Ein
# Worker, der schon stoppt, vermerkt es nur im Log. Jedes Signal bricht ein sleep() in PHP ab. Die
# Drosseln der Quellen warten trotzdem bis zum Zielzeitpunkt weiter (App\Service\Warten). Nicht
# abgesichert ist das Warten des Anthropic-SDK vor seinen Wiederholungen (429, 529, 5xx, auch
# retry-after): Bewertet ein stoppender Worker gerade, wiederholt er den LLM-Call ohne die volle
# Wartezeit (siehe PROGRESS.md, „Bekannte Lücken“).
signal=
weiterreichen() {
    kill -s "$1" "$kind" 2>/dev/null || true
    if [ -z "$signal" ]; then
        signal=$1
        (while sleep 0.5 && kill -s "$1" "$kind" 2>/dev/null; do :; done) &
    fi
}
trap 'weiterreichen INT' INT
trap 'weiterreichen QUIT' QUIT
trap 'weiterreichen TERM' TERM

# wait kehrt auch zurück, wenn ein Signal kommt. Läuft der Consumer dann noch, weiter warten.
while :; do
    code=0
    wait "$kind" || code=$?
    if [ -z "$signal" ] || ! kill -0 "$kind" 2>/dev/null; then
        exit "$code"
    fi
done
