#!/usr/bin/env bash
# Membuat (ulang) akun hosting user1 & user2 lalu memasang kembali semua isinya:
#   1. user Linux + folder (catpanel-account-create) atau adopsi bila user Linux masih ada
#   2. daftar ke CatPanel (paket user1=utama, user2=bisnis)
#   3. login CatPanel role customer (password sama dengan password Linux)
#   4. Bagian 5 (FTP), Web Official (user1), Bagian 6 (halaman uji + Web Terminal)
#
# Jalankan di DALAM container hosting-server:
#   bash /root/Komputasi-Awan/server/acuan/cat-server/pulihkan-akun.sh
# Aman diulang: akun yang sudah ada dilewati.
set -euo pipefail

REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)
PHP=/usr/local/lsws/lsphp83/bin/php
APP=/var/www/CatPanel-app/backend
say() { echo -e "\n==> $*"; }
die() { echo "ERROR: $*" >&2; exit 1; }
[[ $EUID -eq 0 ]] || die "jalankan sebagai root di dalam container hosting-server"
command -v catpanel-account-create >/dev/null || die "CatPanel belum terpasang (install-panel.sh)"

ask_pass() { # $1 = nama akun → hasil di variabel PASS
  local p1 p2
  while true; do
    read -rsp "   Password untuk $1 (min 8 karakter, tidak terlihat saat diketik): " p1; echo
    read -rsp "   Ulangi password $1: " p2; echo
    if [[ ${#p1} -lt 8 ]]; then echo "   terlalu pendek, ulangi"; continue; fi
    if [[ $p1 != "$p2" ]]; then echo "   tidak sama, ulangi"; continue; fi
    PASS=$p1; return
  done
}

panel_login_exists() {
  [[ -n $(mariadb -N catpanel_core -e "SELECT 1 FROM users WHERE username='$1'") ]]
}

setup_account() { # akun paket
  local u=$1 plan=$2
  say "Akun $u (paket $plan)"
  PASS=""
  if [[ -f /etc/catpanel/accounts/$u ]] && id "$u" &>/dev/null; then
    echo "   user Linux $u sudah ada, dilewati"
  elif id "$u" &>/dev/null; then
    catpanel-account-adopt "$u"
  else
    ask_pass "$u"
    printf '%s\n' "$PASS" | catpanel-account-create "$u"
  fi
  runuser -u catpanel -- "$PHP" "$APP/scripts/import-account.php" "$u" "$plan"
  if panel_login_exists "$u"; then
    echo "   login CatPanel '$u' sudah ada"
  else
    [[ -n $PASS ]] || ask_pass "$u (login CatPanel)"
    printf '%s\n' "$PASS" | runuser -u catpanel -- "$PHP" "$APP/scripts/create-user.php" "$u" customer "$u" \
      | sed 's/Password (min 8 karakter, akan terlihat saat diketik): //'
  fi
  PASS=""
}

setup_account user1 utama
setup_account user2 bisnis

say "Bagian 5 — akun FTP"
bash "$REPO/server/acuan/cat-server/setup-bagian5.sh"

say "Web Official di cat-server.my.id (akun user1)"
bash "$REPO/server/deploy-web-official.sh" user1

say "Bagian 6 — halaman uji & Web Terminal"
bash "$REPO/server/acuan/cat-server/setup-bagian6.sh"

cat <<'DONE'

Selesai. Cek:
  https://cat-server.my.id                 → company profile
  https://cat-server.my.id/uji-server.php  → uji SuEXEC + database user1
  https://user2.cat-server.my.id           → halaman uji user2
  https://panel.cat-server.my.id           → login admin / user1 / user2
DONE
