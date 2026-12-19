#!/usr/bin/env bash
# Membangun maskot 3D: src/mascot.js + Three.js (dibundel jadi SATU file, tanpa CDN) → assets/mascot.js
# Jalankan di laptop/sandbox yang punya Node.js 18+ (TIDAK perlu di server). Hasil build di-commit.
#   bash web-official/build-mascot.sh
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"
TMP=$(mktemp -d); trap 'rm -rf "${TMP:?}"' EXIT
cp src/mascot.js "$TMP/"
( cd "$TMP" && npm init -y >/dev/null && npm install --silent three@0.170.0 esbuild@0.24.0 )
"$TMP/node_modules/.bin/esbuild" "$TMP/mascot.js" --bundle --minify --format=iife --target=es2020 \
  --legal-comments=none --outfile=assets/mascot.js
ls -l assets/mascot.js
