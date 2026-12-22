#!/usr/bin/env bash
# Prints nayvara-flow.json for the plugin's current version: the small file every release carries,
# which installed plugins read to learn that there is a newer version (includes/class-updater.php).
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(bin/check-version.sh)
field() { sed -n "s/^$1: *//p" readme.txt | head -n 1; }

jq -n \
  --arg version "$version" \
  --arg requires "$(field 'Requires at least')" \
  --arg requires_php "$(field 'Requires PHP')" \
  --arg tested "$(field 'Tested up to')" \
  --arg notes "$(bin/release-notes.sh "$version")" \
  '{version: $version, requires: $requires, requires_php: $requires_php, tested: $tested, notes: $notes}'
