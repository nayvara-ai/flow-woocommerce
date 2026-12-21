#!/usr/bin/env bash
# Builds build/nayvara-flow.zip: the plugin as people install it, in a folder called nayvara-flow.
# Made from what is committed (HEAD, or the commit given), without the files .gitattributes leaves out.
set -euo pipefail
cd "$(dirname "$0")/.."

ref="${1:-HEAD}"
mkdir -p build
rm -f build/nayvara-flow.zip
git archive --format=zip --prefix=nayvara-flow/ -o build/nayvara-flow.zip "$ref"
echo "build/nayvara-flow.zip ($(git rev-parse --short "$ref"))"
