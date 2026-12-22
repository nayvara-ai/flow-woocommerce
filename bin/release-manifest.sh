#!/usr/bin/env bash
# Prints nayvara-flow.json for the plugin's current version: the small file every release carries,
# which installed plugins read to learn that there is a newer version (includes/class-updater.php).
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(bin/check-version.sh)
# A line of readme.txt's header, which must be there and be a version.
field() {
  local value
  value=$(sed -n "s/^$1: *//p" readme.txt | head -n 1)
  [[ "$value" =~ ^[0-9]+(\.[0-9]+){0,2}$ ]] || { echo "readme.txt: '$1' is '$value', not a version" >&2; exit 1; }
  echo "$value"
}

requires=$(field 'Requires at least')
requires_php=$(field 'Requires PHP')
tested=$(field 'Tested up to')
notes=$(bin/release-notes.sh "$version")
[ -n "$notes" ] || { echo "readme.txt: the changelog entry for $version is empty" >&2; exit 1; }

jq -n \
  --arg version "$version" \
  --arg requires "$requires" \
  --arg requires_php "$requires_php" \
  --arg tested "$tested" \
  --arg notes "$notes" \
  '{version: $version, requires: $requires, requires_php: $requires_php, tested: $tested, notes: $notes}'
