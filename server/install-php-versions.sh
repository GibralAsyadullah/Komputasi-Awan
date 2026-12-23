#!/usr/bin/env bash
# Memasang versi PHP tambahan (LiteSpeed lsphpNN) di container hosting-server.
# Pemakaian: bash server/install-php-versions.sh [74] [81] [84] [85] [86]     (tanpa argumen: 74 dan 81; 83 sudah terpasang dari Tahap 1.1)
# Aman diulang. Setiap versi memakai ±30–80 MB RAM hanya saat ada website yang memakainya.
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo "ERROR: jalankan sebagai root"; exit 1; }
versions=("$@"); (( ${#versions[@]} )) || versions=(74 81)
for v in "${versions[@]}"; do
  [[ $v =~ ^(74|81|83|84|85|86)$ ]] || { echo "ERROR: versi tidak didukung: $v (pilihan 74, 81, 83, 84, 85, 86)"; exit 1; }
done
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
for v in "${versions[@]}"; do
  echo "==> PHP ${v:0:1}.${v:1}"
  pkgs=(lsphp$v lsphp$v-common lsphp$v-mysql lsphp$v-curl lsphp$v-intl lsphp$v-opcache lsphp$v-imagick lsphp$v-imap lsphp$v-ldap lsphp$v-sqlite3)
  avail=()
  for p in "${pkgs[@]}"; do apt-cache show "$p" >/dev/null 2>&1 && avail+=("$p") || echo "   (lewati paket tidak tersedia: $p)"; done
  apt-get install -y "${avail[@]}"
  bin=/usr/local/lsws/lsphp$v/bin/php
  [[ -x $bin ]] || { echo "ERROR: $bin tidak ditemukan setelah pemasangan"; exit 1; }
  echo "   $("$bin" -v | head -1)"
  "$bin" -m | grep -ciE '^(pdo_mysql|mysqli|mbstring|curl|zip|gd|xml)$' | sed 's/^/   ekstensi inti terdeteksi: /'
done
echo "Selesai. Pilih versi per akun di panel (menu Domain), atau: catpanel-php-version <akun> <versi>"
