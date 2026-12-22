#!/usr/bin/env bash
# Memasang Web Official / Company Profile (Pilar 4) ke domain utama.
# Website ini milik akun utama (default user1 → cat-server.my.id).
#
# Jalankan di DALAM container hosting-server, dari root repo:
#   bash server/deploy-web-official.sh            (akun user1)
#   bash server/deploy-web-official.sh namaakun domain.my.id   (akun lain)
#
# Halaman uji Tahap 1.1 (index.php) tidak dihapus: dipindah menjadi uji-server.php
# sehingga tetap bisa dibuka di https://cat-server.my.id/uji-server.php untuk demo isolasi.
# Aman dijalankan ulang setiap kali isi web-official/ diperbarui.
set -euo pipefail

ACCOUNT=${1:-user1}
DOMAIN=${2:-cat-server.my.id}   # hanya untuk uji lokal di akhir skrip
REPO_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
SRC=$REPO_DIR/web-official

die() { echo "ERROR: $*" >&2; exit 1; }
[[ $EUID -eq 0 ]] || die "jalankan sebagai root di dalam container hosting-server"
[[ $ACCOUNT =~ ^[a-z][a-z0-9_]{2,20}$ ]] || die "nama akun tidak valid"
id "$ACCOUNT" &>/dev/null || die "akun $ACCOUNT tidak ada"
DOCROOT=/home/$ACCOUNT/public_html
[[ -d $DOCROOT ]] || die "$DOCROOT tidak ada"
[[ -f $SRC/index.html ]] || die "$SRC/index.html tidak ada (git pull dulu)"

# index.php didahulukan OpenLiteSpeed daripada index.html, jadi halaman uji dipindah.
if [[ -f $DOCROOT/index.php ]]; then
  if [[ -e $DOCROOT/uji-server.php ]]; then
    # cadangan disimpan DI LUAR public_html: file .bak akan tampil sebagai teks (berisi password DB)
    mv "$DOCROOT/index.php" "/home/$ACCOUNT/index.php.bak-$(date +%Y%m%d%H%M%S)"
  else
    mv "$DOCROOT/index.php" "$DOCROOT/uji-server.php"
  fi
  echo "   halaman uji lama → $DOCROOT/uji-server.php"
fi

install -d -o "$ACCOUNT" -g nogroup -m 2750 "$DOCROOT/assets"
install -o "$ACCOUNT" -g nogroup -m 640 "$SRC/index.html" "$DOCROOT/index.html"
for f in "$SRC"/assets/*; do
  install -o "$ACCOUNT" -g nogroup -m 640 "$f" "$DOCROOT/assets/"
done
for f in syarat.html privasi.html robots.txt sitemap.xml; do
  [[ -f $SRC/$f ]] && install -o "$ACCOUNT" -g nogroup -m 640 "$SRC/$f" "$DOCROOT/$f"
done
# Penanda versi agar browser & cache Cloudflare tidak menyajikan style.css / mascot.js lama (hanya salinan di server).
ver=$(date +%s)
sed -i -e "s|assets/style.css\"|assets/style.css?v=$ver\"|" -e "s|assets/mascot.js\"|assets/mascot.js?v=$ver\"|" -e "s|assets/site.js\"|assets/site.js?v=$ver\"|" -e "s|assets/theme.js\"|assets/theme.js?v=$ver\"|" "$DOCROOT/index.html" $( [[ -f $DOCROOT/syarat.html ]] && echo "$DOCROOT/syarat.html" "$DOCROOT/privasi.html" )

echo "Web Official terpasang di $DOCROOT"
echo -n "   uji lokal: "
curl -s -H "Host: $DOMAIN" http://127.0.0.1/ | grep -o "<title>[^<]*" | sed 's/<title>//' || echo "(belum terbaca)"
