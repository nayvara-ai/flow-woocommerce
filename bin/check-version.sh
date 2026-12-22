#!/usr/bin/env bash
# The plugin says its version in three places. Checks that they agree, and with the tag if one is given.
set -euo pipefail
cd "$(dirname "$0")/.."

header=$(sed -n 's/^ \* Version: *//p' nayvara-flow.php)
constant=$(sed -n "s/^define( 'NAYVARA_FLOW_VERSION', '\(.*\)' );$/\1/p" nayvara-flow.php)
stable=$(sed -n 's/^Stable tag: *//p' readme.txt)

fail() { echo "$1" >&2; exit 1; }
[ -n "$header" ] || fail "No Version in nayvara-flow.php"
# Three numbers and nothing else: installed plugins take no other version for a release
# (includes/class-updater.php), and would not hear of anything newer while it is the latest.
[[ "$header" =~ ^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$ ]] || fail "Version $header is not three numbers, like 1.2.3"
[ "$header" = "$constant" ] || fail "Version $header, but NAYVARA_FLOW_VERSION is $constant"
[ "$header" = "$stable" ] || fail "Version $header, but readme.txt says Stable tag: $stable"
grep -q "^= $header =" readme.txt || fail "readme.txt has no changelog entry for $header"
if [ -n "${1:-}" ]; then
  [ "v$header" = "$1" ] || fail "Tag $1, but the plugin's version is $header"
fi
echo "$header"
