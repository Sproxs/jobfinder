#!/usr/bin/env bash
# Füllt den Composer-Cache aus composer.lock, ohne Zip-Downloads von GitHub.
#
# In Cloud-Sitzungen sind die Zipballs von api.github.com/codeload für fremde Repos gesperrt
# (403), `git fetch` geht aber. Für jedes Paket holt das Skript deshalb den Commit aus
# composer.lock flach per Git, packt ihn mit `git archive` als Zip und legt ihn dort ab, wo
# Composer die Zip-Datei der Dist-URL sucht: <cache-files-dir>/<paket>/<sha1(dist-url)>.zip.
# Danach lädt `composer install --prefer-dist` nichts mehr herunter.
#
# Aufruf: bin/composer-cache-aus-git.sh [cache-files-dir]
#   Ohne Argument das cache-files-dir von Composer (COMPOSER_CACHE_DIR, sonst ~/.cache/composer).
#   JOBS=<n> legt fest, wie viele Pakete gleichzeitig geholt werden (Standard 8).
# Braucht git, jq und sha1sum. Vorhandene, nicht leere Cache-Dateien bleiben unangetastet,
# deshalb ist ein zweiter Lauf schnell und mehrere Läufe gleichzeitig stören sich nicht. Schlägt
# ein Paket fehl, bleibt dafür keine Datei im Cache, und das Skript endet mit Exit 1.
# Hat ein Paket in composer.lock kein Zip als Dist oder lässt sich keine Git-URL bestimmen,
# bricht das Skript vor dem ersten Download mit Exit 1 ab und nennt alle betroffenen Pakete.
# Metapakete haben nichts zum Herunterladen und werden nur gezählt.

set -euo pipefail

projekt_dir=$(cd "$(dirname "$0")/.." && pwd)
lock="$projekt_dir/composer.lock"
cache_dir=${1:-${COMPOSER_CACHE_DIR:-${XDG_CACHE_HOME:-$HOME/.cache}/composer}/files}
jobs=${JOBS:-8}

for befehl in git jq sha1sum; do
    command -v "$befehl" >/dev/null || { echo "$befehl fehlt" >&2; exit 1; }
done

mkdir -p "$cache_dir"
arbeit=$(mktemp -d)
trap 'rm -rf "$arbeit"' EXIT

# Temporäre Dateien abgebrochener Läufe (älter als eine Stunde) entfernen. Jüngere können
# einem gleichzeitig laufenden Lauf gehören und bleiben liegen.
find "$cache_dir" -type f -name '*.zip.??????' -mmin +60 -delete 2>/dev/null || true

# Ein Paket holen. Argumente: Name, Git-URL, Commit, Dist-URL
# Läuft über xargs in einer eigenen Shell, in der `set -e` nicht gilt: Jeder Schritt prüft
# deshalb selbst, und bei einem Fehler bleibt keine Datei im Cache zurück.
paket_holen() {
    local name=$1 git_url=$2 commit=$3 dist_url=$4
    local ziel repo tmp
    ziel="$cache_dir/$name/$(printf '%s' "$dist_url" | sha1sum | cut -d' ' -f1).zip"
    # Nur eine nicht leere Datei gilt als vorhanden
    [ -s "$ziel" ] && return 0

    repo="$arbeit/${name//\//--}"
    if ! git init -q --bare "$repo" \
        || ! git -C "$repo" fetch -q --depth 1 "$git_url" "$commit"; then
        echo "FEHLER $name: $git_url $commit nicht abrufbar" >&2
        rm -rf "$repo"
        return 1
    fi
    # Erst unter temporärem Namen schreiben, dann umbenennen: Ein paralleler Lauf sieht nie
    # eine halbe Datei. Das Präfix entspricht dem Ordner in einem GitHub-Zipball.
    if ! mkdir -p "$(dirname "$ziel")" || ! tmp=$(mktemp "$ziel.XXXXXX"); then
        echo "FEHLER $name: temporäre Datei neben $ziel nicht anlegbar" >&2
        rm -rf "$repo"
        return 1
    fi
    if ! git -C "$repo" archive --format=zip --prefix="${name//\//-}-${commit:0:7}/" -o "$tmp" "$commit" \
        || [ ! -s "$tmp" ] \
        || ! mv -f "$tmp" "$ziel"; then
        echo "FEHLER $name: Zip für $commit nicht erzeugt" >&2
        rm -f "$tmp"
        rm -rf "$repo"
        return 1
    fi
    rm -rf "$repo"
    echo "$name"
}
export -f paket_holen
export cache_dir arbeit

# Je Paket eine Zeile: "OK", Name, Git-URL, Commit, Dist-URL (durch Tabs getrennt), "META"
# für ein Metapaket oder "FEHLER" mit Grund. Git-URL: die Quelle aus composer.lock; fehlt sie
# (z. B. phpstan/phpstan), das GitHub-Repo aus der Dist-URL
# https://api.github.com/repos/<owner>/<repo>/zipball/<commit>. Jedes Feld muss ein nicht
# leerer Text ohne Tab und Zeilenumbruch sein, sonst verrutschen bei xargs die Argumente.
zeilen=$(jq -r '
    def git_url:
        .source.url
        // ((.dist.url // "")
            | capture("^https://api\\.github\\.com/repos/(?<r>[^/]+/[^/]+)/zipball/")
            | "https://github.com/\(.r).git")
        // "";
    def feld_ok: type == "string" and length > 0 and (test("[\\t\\n]") | not);
    (.packages + (."packages-dev" // []))[]
    | (.name // "<ohne Namen>") as $name
    | if .type == "metapackage" then "META\t\($name)"
      elif .dist == null then "FEHLER\t\($name): keine Dist in composer.lock"
      elif .dist.type != "zip" then "FEHLER\t\($name): Dist-Typ \(.dist.type | tojson) statt \"zip\""
      elif (git_url | feld_ok | not) then "FEHLER\t\($name): keine Git-URL (weder source.url noch GitHub-Zipball als dist.url)"
      elif ([.name, .dist.reference, .dist.url] | all(feld_ok) | not) then "FEHLER\t\($name): Name, dist.reference oder dist.url fehlt oder enthält Tab/Zeilenumbruch"
      else ["OK", .name, git_url, .dist.reference, .dist.url] | @tsv
      end
' "$lock")

# Felder ab dem zweiten; sed endet auch ohne Treffer mit 0 (anders als grep unter pipefail)
felder() { printf '%s\n' "$zeilen" | sed -n "s/^$1"$'\t'"//p"; }
pakete=$(felder OK)
probleme=$(felder FEHLER)
anzahl=$(printf '%s' "$pakete" | awk 'END { print NR }')
anzahl_meta=$(felder META | awk 'END { print NR }')

if [ -n "$probleme" ]; then
    printf '%s\n' "$probleme" | sed 's/^/FEHLER /' >&2
    echo "Composer-Cache nicht gefüllt: $(printf '%s\n' "$probleme" | awk 'END { print NR }') Paket(e) aus composer.lock nicht unterstützt, siehe oben" >&2
    exit 1
fi

# Unabhängig vom jq-Filter: jede Zeile hat genau vier nicht leere Felder
if ! printf '%s' "$pakete" | awk -F'\t' 'NF != 4 || $1 == "" || $2 == "" || $3 == "" || $4 == "" { exit 1 }'; then
    echo "Composer-Cache nicht gefüllt: Paketliste aus composer.lock fehlerhaft" >&2
    exit 1
fi

meta_hinweis=""
[ "$anzahl_meta" -eq 0 ] || meta_hinweis=" ($anzahl_meta Metapakete ohne Download)"
echo "Composer-Cache: $anzahl Pakete nach $cache_dir$meta_hinweis"

# Tabs trennen die Felder; xargs ruft paket_holen je Zeile mit vier Argumenten auf
fehler=0
if [ "$anzahl" -gt 0 ]; then
    printf '%s\n' "$pakete" | tr '\t' '\n' \
        | xargs -d '\n' -n 4 -P "$jobs" bash -c 'paket_holen "$@"' _ >/dev/null || fehler=1
fi

if [ "$fehler" -ne 0 ]; then
    echo "Composer-Cache unvollständig, siehe Fehler oben" >&2
    exit 1
fi
echo "Composer-Cache vollständig"
