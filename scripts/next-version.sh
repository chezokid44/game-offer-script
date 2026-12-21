#!/usr/bin/env bash
# Print the version number for the next full release.
#
# This is the number in the VERSION file, or, once that has been released, the
# latest v<major>.<minor>.<patch> tag with its patch number raised by one.
# Needs the repository's tags to have been fetched.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

version=$(tr -d '[:space:]' < VERSION)
if [[ ! $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "VERSION must look like 1.2.3, not: $version" >&2
  exit 1
fi

latest=$(git tag --list 'v*' | sed -nE 's/^v([0-9]+\.[0-9]+\.[0-9]+)$/\1/p' | sort -V | tail -n1)
if [[ -n $latest && $(printf '%s\n' "$version" "$latest" | sort -V | tail -n1) == "$latest" ]]; then
  version=${latest%.*}.$((${latest##*.} + 1))
fi
echo "$version"
