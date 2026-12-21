#!/usr/bin/env bash
# Build one installable zip per version of the script.
#
# Usage: scripts/build-zips.sh <version-label> [output-dir]
#
# A version is built once its folder contains files:
#   standalone/  -> game-offers-standalone-<label>.zip
#   wordpress/   -> game-offers-wordpress-<label>.zip
#   joomla/      -> game-offers-joomla-<label>.zip
# The shared engine/ folder is copied into each of them.
set -euo pipefail

label=${1:?Usage: build-zips.sh <version-label> [output-dir]}
if [[ ! $label =~ ^[0-9A-Za-z][0-9A-Za-z.-]*$ ]]; then
  echo "Invalid version label: $label" >&2
  exit 1
fi

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
mkdir -p "${2:-$root/dist}"
out=$(cd "${2:-$root/dist}" && pwd)
rm -f "$out"/game-offers-*.zip

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

has_files() {
  [[ -d $1 && -n $(find "$1" -type f ! -name .gitkeep -print -quit) ]]
}

add_engine() {
  if has_files "$root/engine"; then
    cp -R "$root/engine" "$1/engine"
  fi
}

# Put the version into the files that WordPress and Joomla read it from.
set_version() {
  find "$1" -type f \( -name '*.xml' -o -name '*.php' -o -name '*.json' \) -exec sed -i "s/@VERSION@/$label/g" {} +
}

# make_zip <zip-file> <directory> <entry>: zip <entry> from inside <directory>.
make_zip() {
  (cd "$2" && zip -qrX "$1" "$3" -x '*.DS_Store' '*/.gitkeep' '.gitkeep')
}

# Standalone and WordPress unpack to a single game-offers/ folder.
for name in standalone wordpress; do
  has_files "$root/$name" || continue
  mkdir -p "$work/$name"
  cp -R "$root/$name" "$work/$name/game-offers"
  add_engine "$work/$name/game-offers"
  set_version "$work/$name"
  # Never ship a database or settings from a copy that has been run here.
  if [[ -d $work/$name/game-offers/data ]]; then
    find "$work/$name/game-offers/data" -type f ! -name '.*' -delete
  fi
  make_zip "$out/game-offers-$name-$label.zip" "$work/$name" game-offers
done

# Joomla needs its package manifest at the top of the zip, with each extension
# (component, module, task plugin) as its own zip under packages/.
if has_files "$root/joomla"; then
  if ! compgen -G "$root/joomla/pkg_*.xml" >/dev/null; then
    echo "joomla/ has files but no pkg_*.xml package manifest" >&2
    exit 1
  fi
  cp -R "$root/joomla" "$work/joomla"
  set_version "$work/joomla"
  for extension in "$work"/joomla/packages/*/; do
    [[ -d $extension ]] || continue
    extension=${extension%/}
    # The component carries the engine; the module and plugin use it from there.
    if [[ $(basename "$extension") == com_* ]]; then
      add_engine "$extension"
    fi
    make_zip "$extension.zip" "$extension" .
    rm -rf "$extension"
  done
  make_zip "$out/game-offers-joomla-$label.zip" "$work/joomla" .
fi

if compgen -G "$out/game-offers-*.zip" >/dev/null; then
  (cd "$out" && ls -1 game-offers-*.zip)
else
  echo "No versions to build yet: standalone/, wordpress/ and joomla/ are empty." >&2
fi
