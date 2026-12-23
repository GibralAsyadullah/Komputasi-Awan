#!/usr/bin/env bash
# Fungsi bersama skrip catpanel-* (dijalankan DI DALAM container hosting-server).
# Dipasang ke /usr/local/lib/catpanel/common.sh oleh install-panel.sh.
set -euo pipefail
umask 027

LSWS=/usr/local/lsws
HTTPD_CONF=$LSWS/conf/httpd_config.conf
VHOSTS_DIR=$LSWS/conf/vhosts
SP_ETC=/etc/catpanel
SP_ACCOUNTS=$SP_ETC/accounts          # daftar akun hosting yang dikelola panel
SP_VHOSTS=$SP_ETC/vhosts              # daftar vhost yang dibuat panel
SP_TEMPLATES=/usr/local/share/catpanel/templates
PANEL_USER=catpanel
HOSTING_GROUP=hostingusers
HOME_ROOT=/home
FTP_BANDWIDTH_KB=5120                 # -t / -T Pure-FTPd (5 MB/s), sesuai Tahap 1.1
HTTP_LISTENER=HTTP                    # nama listener port 80 di httpd_config.conf (acuan: HTTP)
# Semua nilai di atas boleh diganti di /etc/catpanel/catpanel.conf (nama di acuan hanya contoh).
# shellcheck source=/dev/null
[[ -r $SP_ETC/catpanel.conf ]] && . "$SP_ETC/catpanel.conf"

die()  { echo "ERROR: $*" >&2; exit 1; }
info() { echo "INFO: $*"; }
warn() { echo "PERINGATAN: $*" >&2; }
require_root() { [[ $EUID -eq 0 ]] || die "harus dijalankan sebagai root (lewat sudo)"; }

# ---- Validasi (whitelist, sama dengan backend/src/Support/Validator.php) ----
validate_user() {   # username Linux akun hosting, aturan Tahap 2.0: ^[a-z][a-z0-9_]{2,20}$
  [[ ${1:-} =~ ^[a-z][a-z0-9_]{2,20}$ ]] || die "username tidak valid: '${1:-}'"
  case $1 in root|admin|catpanel|nobody|lsadm|mysql|www_data|ubuntu|daemon|ftp) die "username '$1' dicadangkan sistem";; esac
}
validate_domain() {
  [[ ${#1} -le 253 && $1 =~ ^([a-z0-9-]{1,63}\.)+[a-z]{2,63}$ ]] || die "domain tidak valid: '$1'"
}
validate_relpath() {
  [[ -z ${1:-} || $1 =~ ^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$ ]] || die "folder tidak valid: '$1'"
}
# Versi PHP yang boleh dipilih akun (kode = nama paket lsphpNN di OpenLiteSpeed: 74 = 7.4, 81 = 8.1, 83 = 8.3, 84 = 8.4, 85 = 8.5, 86 = 8.6).
PHP_VERSIONS=(74 81 83 84 85 86)
PHP_DEFAULT=83
validate_phpver() {
  local v
  for v in "${PHP_VERSIONS[@]}"; do [[ ${1:-} == "$v" ]] && return 0; done
  die "versi PHP tidak valid: '${1:-}' (pilihan: ${PHP_VERSIONS[*]})"
}
# Versi PHP akun (disimpan di /etc/catpanel/php/<akun>); tanpa catatan = bawaan.
account_phpver() {
  local f=$SP_ETC/php/$1 v=""
  [[ -f $f ]] && v=$(tr -dc '0-9' < "$f")
  local x; for x in "${PHP_VERSIONS[@]}"; do [[ $v == "$x" ]] && { echo "$v"; return; }; done
  echo "$PHP_DEFAULT"
}
validate_ftp_user() { [[ ${1:-} =~ ^[a-z][a-z0-9_]{2,31}$ ]] || die "username FTP tidak valid: '${1:-}'"; }
validate_int() { [[ $2 =~ ^[0-9]+$ ]] && (( $2 >= $3 && $2 <= $4 )) || die "$1 harus angka $3..$4"; }

# Tempat sampah file manager: /home/<akun>/.trash (di LUAR public_html, jadi tidak bisa dibuka lewat web).
ensure_trash() {
  local user=$1 trash=$HOME_ROOT/$1/.trash
  install -d -m 700 -o "$user" -g nogroup "$trash"
  setfacl -m u:$PANEL_USER:rwx "$trash"
  setfacl -d -m u:$PANEL_USER:rwx "$trash"
}

account_exists()  { [[ -f $SP_ACCOUNTS/$1 ]]; }
require_account() {
  account_exists "$1" || die "akun '$1' tidak dikelola panel"
  id -nG "$1" 2>/dev/null | grep -qw "$HOSTING_GROUP" || die "akun '$1' bukan anggota $HOSTING_GROUP"
}

# Nama vhost OpenLiteSpeed dari domain: budi.domainanda.my.id -> sp_budi_domainanda_my_id
vhost_name() { local d=${1//./_}; echo "sp_${d//-/_}"; }

render_template() { # src dst KEY=VALUE... (nilai sudah tervalidasi, aman untuk sed)
  local src=$1 dst=$2; shift 2; local args=() kv
  for kv in "$@"; do args+=(-e "s|{{${kv%%=*}}}|${kv#*=}|g"); done
  sed "${args[@]}" "$src" > "$dst"
}

read_password() { # dari stdin, bukan argumen (tidak terlihat di `ps`)
  local pw; IFS= read -r pw || true
  [[ ${#pw} -ge 8 && ${#pw} -le 128 ]] || die "password 8-128 karakter (dibaca dari stdin)"
  [[ $pw != *:* ]] || die "password tidak boleh mengandung ':'"
  printf '%s' "$pw"
}

# Satu proses saja yang boleh mengubah httpd_config.conf pada satu waktu.
lock_ols() { exec 9>/run/catpanel-ols.lock; flock -w 30 9 || die "konfigurasi OpenLiteSpeed sedang dipakai proses lain"; }

# Terapkan perubahan httpd_config.conf: cek -> restart -> pastikan jalan, jika gagal kembalikan backup.
ols_apply() {
  local backup=$1
  local ols_test; ols_test=$(timeout 15 "$LSWS/bin/openlitespeed" -t 2>&1 || true)   # tanpa pipa: pipefail akan menyembunyikan [ERROR]
  if grep -q '\[ERROR\]' <<<"$ols_test"; then
    cp "$backup" "$HTTPD_CONF"; die "konfigurasi OpenLiteSpeed tidak valid, perubahan dibatalkan"
  fi
  "$LSWS/bin/lswsctrl" restart >/dev/null 2>&1 || true
  sleep 2
  if ! "$LSWS/bin/lswsctrl" status 2>/dev/null | grep -q 'is running'; then
    cp "$backup" "$HTTPD_CONF"; "$LSWS/bin/lswsctrl" start >/dev/null 2>&1 || true
    die "OpenLiteSpeed gagal jalan dengan konfigurasi baru, perubahan dibatalkan"
  fi
}
