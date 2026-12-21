#!/usr/bin/env bash
# Prints the changelog entry in readme.txt for a version: what a release says about itself.
set -euo pipefail
cd "$(dirname "$0")/.."

version="${1:?usage: release-notes.sh <version>}"
awk -v heading="= ${version#v} =" '
  $0 == heading { found = 1; next }
  found && /^= .* =$/ { exit }
  found { print }
' readme.txt | sed -e '/./,$!d'
