#!/usr/bin/env bash
# Fungsi bersama untuk semua skrip minihost-*.
# Dipasang ke /usr/local/lib/minihost/common.sh oleh setup-server.sh.
set -euo pipefail
umask 027

MH_ETC=/etc/minihost
MH_TEMPLATES=/usr/local/share/minihost/templates
MH_TENANTS_DIR="$MH_ETC/tenants"
PHP_VERSION=8.3
TENANTS_ROOT=/home
DEFAULT_CPU_PERCENT=150     # 150% = 1.5 core
DEFAULT_MEM_MB=2048
DEFAULT_DISK_MB=10240

# Nilai di atas bisa ditimpa oleh /etc/minihost/minihost.conf
# shellcheck source=/dev/null
[[ -r "$MH_ETC/minihost.conf" ]] && . "$MH_ETC/minihost.conf"

die()  { echo "ERROR: $*" >&2; exit 1; }
info() { echo "INFO: $*"; }
warn() { echo "WARN: $*" >&2; }

require_root() { [[ $EUID -eq 0 ]] || die "harus dijalankan sebagai root (lewat sudo)"; }

# ---- Validasi (whitelist) ----
validate_slug() {
  [[ ${1:-} =~ ^[a-z][a-z0-9_]{2,31}$ ]] || die "slug tidak valid: '${1:-}' (pola ^[a-z][a-z0-9_]{2,31}$)"
}
validate_domain() {
  [[ ${#1} -le 253 && $1 =~ ^([a-z0-9-]{1,63}\.)+[a-z]{2,63}$ ]] || die "domain tidak valid: '$1'"
}
validate_ftp_user() {
  [[ ${1:-} =~ ^[a-z][a-z0-9_]{2,31}$ ]] || die "username FTP tidak valid: '${1:-}'"
}
validate_int() { # nama nilai min max
  [[ $2 =~ ^[0-9]+$ ]] && (( $2 >= $3 && $2 <= $4 )) || die "$1 harus angka $3..$4, didapat '$2'"
}
# Path relatif di dalam public_html, contoh "" atau "blog" atau "blog/v2"
validate_relpath() {
  local p=${1:-}
  [[ -z $p ]] && return 0
  [[ $p =~ ^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$ ]] || die "path tidak valid: '$p'"
}

tenant_exists() { [[ -f "$MH_TENANTS_DIR/$1" ]]; }
require_tenant() { tenant_exists "$1" || die "tenant '$1' tidak terdaftar"; }
tenant_home() { echo "$TENANTS_ROOT/$1"; }

# render_template <file template> <file tujuan> KEY=VALUE...
# Nilai sudah tervalidasi (tanpa karakter khusus), jadi aman untuk sed.
render_template() {
  local src=$1 dst=$2; shift 2
  local args=() kv
  for kv in "$@"; do
    args+=(-e "s|{{${kv%%=*}}}|${kv#*=}|g")
  done
  sed "${args[@]}" "$src" > "$dst"
}

# Password dibaca dari stdin (bukan argumen, supaya tidak terlihat di `ps`).
read_password() {
  local pw
  IFS= read -r pw || true
  [[ ${#pw} -ge 8 ]] || die "password minimal 8 karakter (dibaca dari stdin)"
  [[ $pw != *$'\n'* ]] || die "password tidak boleh berisi baris baru"
  printf '%s' "$pw"
}
