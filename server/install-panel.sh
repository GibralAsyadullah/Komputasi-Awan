#!/usr/bin/env bash
# Tahap 2.0 — Memasang CatPanel (panel buatan kelompok) di DALAM container hosting-server.
# Prasyarat: Tahap 1.1 (OpenLiteSpeed, MariaDB, Pure-FTPd, ttyd, grup hostingusers, vhost catpanel_ui)
#            dan Tahap 1.2 (Cloudflare Tunnel) sudah selesai.
#
# Jalankan dari root repo di dalam container (prompt root@hosting-server):
#   bash server/install-panel.sh panel.domainanda.my.id
#
# Aman dijalankan ulang setiap ada kode baru (git pull lalu jalankan lagi).
set -euo pipefail
umask 022

PANEL_DOMAIN=${1:-}
REPO_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
SRC=$REPO_DIR/server
LSWS=/usr/local/lsws
PHP_CLI=$LSWS/lsphp83/bin/php
APP=/var/www/CatPanel-app          # backend + .env (di LUAR document root)
WEB=/var/www/CatPanel              # document root vhost catpanel_ui (port 8080)
PANEL_VHOST=${PANEL_VHOST:-catpanel_ui}   # nama vhost panel port 8080 (acuan: sanpanel_ui)
HTTP_LISTENER=${HTTP_LISTENER:-HTTP}      # nama listener port 80 (acuan: HTTP)
UI_CONF=$LSWS/conf/vhosts/$PANEL_VHOST/vhconf.conf
DB_CRED=/root/kredensial-database.txt  # dibuat setup-bagian4.sh (ADMIN_USER / ADMIN_PASS)
IMPORT_PLAN=${IMPORT_PLAN:-bisnis} # paket untuk akun yang sudah ada (mis. user1, user2) saat didaftarkan

say() { echo -e "\n==> $*"; }
die() { echo "ERROR: $*" >&2; exit 1; }
sed_esc() { printf '%s' "$1" | sed -e 's/[\\|&]/\\&/g'; }  # aman untuk pengganti sed s|..|..|

[[ $EUID -eq 0 ]] || die "jalankan sebagai root di dalam container hosting-server"
[[ $PANEL_DOMAIN =~ ^([a-z0-9-]{1,63}\.)+[a-z]{2,63}$ ]] || die "pemakaian: bash server/install-panel.sh panel.domainanda.my.id"
BASE_DOMAIN=${PANEL_DOMAIN#panel.}
[[ -x $LSWS/bin/lswsctrl ]] || die "OpenLiteSpeed belum terpasang (Tahap 1.1 Bagian 3)"
[[ -x $PHP_CLI ]] || die "lsphp83 belum terpasang (Tahap 1.1 Langkah 3.1)"
[[ -f $UI_CONF ]] || die "vhost $PANEL_VHOST belum ada (Tahap 1.1 Langkah 3.2 C); nama lain? jalankan dengan PANEL_VHOST=<nama>"
getent group hostingusers >/dev/null || die "grup hostingusers belum ada (Tahap 1.1 Langkah 2.2)"
mariadb -e "SELECT 1" >/dev/null 2>&1 || die "MariaDB belum jalan (Tahap 1.1 Bagian 4)"

say "1. Paket pendukung"
apt-get install -y -q acl rsync cron >/dev/null

say "2. User sistem 'catpanel' (PHP panel berjalan sebagai user ini, bukan nobody)"
id catpanel &>/dev/null || useradd --system --no-create-home --home-dir "$APP" --shell /usr/sbin/nologin catpanel

say "3. Skrip otomasi catpanel-* + sudoers"
install -d -m 755 /usr/local/lib/catpanel /usr/local/share/catpanel/templates
install -d -m 750 /etc/catpanel /etc/catpanel/accounts /etc/catpanel/vhosts
install -m 644 "$SRC/lib/common.sh" /usr/local/lib/catpanel/common.sh
echo "HTTP_LISTENER=$HTTP_LISTENER" > /etc/catpanel/catpanel.conf
install -m 644 "$SRC"/templates/* /usr/local/share/catpanel/templates/
for f in "$SRC"/sbin/catpanel-*; do install -m 755 "$f" /usr/local/sbin/; done
cat > /etc/sudoers.d/catpanel <<'SUDO'
# Backend panel (user "catpanel") HANYA boleh menjalankan skrip berikut sebagai root.
Defaults:catpanel !requiretty
catpanel ALL=(root) NOPASSWD: /usr/local/sbin/catpanel-account-create, \
  /usr/local/sbin/catpanel-account-delete, /usr/local/sbin/catpanel-account-passwd, \
  /usr/local/sbin/catpanel-account-suspend, /usr/local/sbin/catpanel-account-unsuspend, \
  /usr/local/sbin/catpanel-vhost-add, /usr/local/sbin/catpanel-vhost-remove, \
  /usr/local/sbin/catpanel-ftp, /usr/local/sbin/catpanel-service, /usr/local/sbin/catpanel-usage, \
  /usr/local/sbin/catpanel-sitelog, /usr/local/sbin/catpanel-php-version
SUDO
chmod 440 /etc/sudoers.d/catpanel
visudo -cf /etc/sudoers.d/catpanel >/dev/null

say "4. Pool PHP panel (lsphp_panel) dijalankan sebagai user catpanel"
if ! sed -n '/^extprocessor lsphp_panel/,/^}/p' "$UI_CONF" | grep -q 'extUser'; then
  cp "$UI_CONF" "$UI_CONF.bak-catpanel"
  sed -i '/^extprocessor lsphp_panel {/a\  extUser                 catpanel\n  extGroup                catpanel' "$UI_CONF"
fi
# Batas unggah untuk File Manager (unggah ZIP proyek). Cloudflare membatasi body 100 MB, jadi 64 MB aman.
if ! grep -q 'upload_max_filesize' "$UI_CONF"; then
  cp -n "$UI_CONF" "$UI_CONF.bak-catpanel" || true
  cat >> "$UI_CONF" <<'INI'

phpIniOverride  {
php_admin_value upload_max_filesize 64M
php_admin_value post_max_size 70M
php_admin_value max_execution_time 300
}
INI
  echo "   batas unggah panel: 64 MB (OpenLiteSpeed di-restart di akhir)"
fi
"$PHP_CLI" -r 'exit(extension_loaded("zlib") ? 0 : 1);' || echo "   PERINGATAN: ekstensi zlib lsphp83 tidak aktif, fitur Ekstrak ZIP tidak akan jalan"
[[ -d /var/www/phpmyadmin/tmp ]] && chown -R catpanel:nogroup /var/www/phpmyadmin/tmp

say "4b. Batas PHP website pelanggan: unggah 64 MB, memori 256 MB (vhost yang sudah ada ikut diperbarui)"
patched=()
for f in "$LSWS"/conf/vhosts/*/vhconf.conf; do
  [[ -f $f && $f != "$UI_CONF" ]] || continue
  grep -q 'php_admin_value open_basedir' "$f" || continue     # hanya vhost pelanggan
  grep -q 'upload_max_filesize' "$f" && continue              # sudah diperbarui
  cp --update=none "$f" "$f.bak-limit" 2>/dev/null || true
  sed -i '/php_admin_value open_basedir/a\  php_admin_value upload_max_filesize 64M\n  php_admin_value post_max_size 70M\n  php_admin_value memory_limit 256M\n  php_admin_value max_execution_time 60' "$f"
  patched+=("$f")
done
if (( ${#patched[@]} )); then
  ols_test=$(timeout 15 "$LSWS/bin/openlitespeed" -t 2>&1 || true)   # tanpa pipa: pipefail akan menyembunyikan [ERROR]
  if grep -q '\[ERROR\]' <<<"$ols_test"; then
    for f in "${patched[@]}"; do cp "$f.bak-limit" "$f"; done
    echo "   PERINGATAN: konfigurasi OpenLiteSpeed tidak valid, perubahan batas PHP dibatalkan"
  else
    echo "   ${#patched[@]} vhost pelanggan diperbarui (OpenLiteSpeed di-restart di akhir)"
  fi
else
  echo "   semua vhost pelanggan sudah memakai batas baru"
fi

say "5. Database panel (catpanel_core) + akun admin MariaDB"
if [[ -f $APP/.env ]]; then
  echo "   $APP/.env sudah ada, kredensial lama dipakai"
else
  ADMIN_USER=${CATPANEL_ADMIN_USER:-}; ADMIN_PASS=${CATPANEL_ADMIN_PASS:-}
  if [[ -f $DB_CRED ]]; then
    # Hanya ambil baris ADMIN_USER / ADMIN_PASS dari file kredensial Bagian 4.
    [[ -z $ADMIN_USER ]] && ADMIN_USER=$(sed -n 's/^ADMIN_USER=//p' "$DB_CRED" | head -1)
    [[ -z $ADMIN_PASS ]] && ADMIN_PASS=$(sed -n 's/^ADMIN_PASS=//p' "$DB_CRED" | head -1)
  fi
  ADMIN_USER=${ADMIN_USER:-catpanel_admin}
  [[ $ADMIN_USER =~ ^[a-z][a-z0-9_]{2,31}$ ]] || die "nama admin MariaDB '$ADMIN_USER' tidak valid"
  if [[ -z $ADMIN_PASS ]]; then
    read -rsp "   Password MariaDB '$ADMIN_USER' (dari Tahap 1.1 Langkah 4.1): " ADMIN_PASS; echo
  fi
  MYSQL_PWD=$ADMIN_PASS mariadb -h 127.0.0.1 -u "$ADMIN_USER" -e "SELECT 1" >/dev/null 2>&1 \
    || die "login $ADMIN_USER@127.0.0.1 gagal, cek password di $DB_CRED"
  echo "   admin MariaDB: $ADMIN_USER@127.0.0.1"
  APP_PASS=$(openssl rand -base64 24 | tr -d '/+=')
  mariadb <<SQL
CREATE DATABASE IF NOT EXISTS catpanel_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'catpanel_app'@'127.0.0.1' IDENTIFIED BY '$APP_PASS';
ALTER USER 'catpanel_app'@'127.0.0.1' IDENTIFIED BY '$APP_PASS';
GRANT ALL PRIVILEGES ON catpanel_core.* TO 'catpanel_app'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
fi

say "6. Salin kode panel"
install -d -o root -g catpanel -m 750 "$APP"
rsync -a --delete --exclude vendor --exclude tests --exclude 'storage/*' --exclude requests.http \
  "$REPO_DIR/backend/" "$APP/backend/"
install -d -o catpanel -g catpanel -m 770 "$APP/backend/storage"
chown -R root:catpanel "$APP/backend"; chown catpanel:catpanel "$APP/backend/storage"
find "$APP/backend" -type d -exec chmod 750 {} +; find "$APP/backend" -type f -exec chmod 640 {} +
# storage/ (bukti pembayaran, QRIS, dll.) harus tetap milik & bisa ditulis user catpanel, termasuk isinya:
# chown/chmod rekursif di atas tadi menjadikannya root:catpanel 750 sehingga unggah bukti gagal.
chown -R catpanel:catpanel "$APP/backend/storage"
find "$APP/backend/storage" -type d -exec chmod 770 {} +; find "$APP/backend/storage" -type f -exec chmod 660 {} +

# UI prototype lama (jika ada) disimpan dulu, lalu diganti frontend CatPanel.
if [[ -d $WEB && ! -f $WEB/.catpanel ]] && [[ -n $(ls -A "$WEB" 2>/dev/null) ]]; then
  mv "$WEB" "$WEB.bak-$(date +%Y%m%d%H%M%S)"; echo "   isi lama $WEB dipindah ke $WEB.bak-*"
fi
install -d "$WEB"
rsync -a --delete --exclude api --exclude .catpanel "$REPO_DIR/frontend/" "$WEB/"
# Penanda versi pada app.js/app.css agar browser & cache Cloudflare memuat file baru setelah pembaruan.
ver=$(date +%s)
sed -i -e "s|assets/app.css\"|assets/app.css?v=$ver\"|" -e "s|assets/app.js\"|assets/app.js?v=$ver\"|" "$WEB/index.html"
install -d "$WEB/api"
cat > "$WEB/api/index.php" <<'PHP'
<?php
// Pintu masuk API. Kode backend & .env berada di luar document root.
require '/var/www/CatPanel-app/backend/public/index.php';
PHP
cat > "$WEB/api/.htaccess" <<'HT'
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ index.php [L]
HT
touch "$WEB/.catpanel"
chown -R root:nogroup "$WEB"; find "$WEB" -type d -exec chmod 755 {} +; find "$WEB" -type f -exec chmod 644 {} +

say "7. Konfigurasi $APP/.env"
if [[ ! -f $APP/.env ]]; then
  sed -e "s|^PROVISIONER_MODE=.*|PROVISIONER_MODE=live|" \
      -e "s|^APP_URL=.*|APP_URL=https://$PANEL_DOMAIN|" \
      -e "s|^CORS_ORIGIN=.*|CORS_ORIGIN=|" \
      -e "s|^DB_HOST=.*|DB_HOST=127.0.0.1|" \
      -e "s|^DB_NAME=.*|DB_NAME=catpanel_core|" \
      -e "s|^DB_USER=.*|DB_USER=catpanel_app|" \
      -e "s|^DB_PASS=.*|DB_PASS=$APP_PASS|" \
      -e "s|^DB_ADMIN_USER=.*|DB_ADMIN_USER=$(sed_esc "$ADMIN_USER")|" \
      -e "s|^DB_ADMIN_PASS=.*|DB_ADMIN_PASS=$(sed_esc "$ADMIN_PASS")|" \
      -e "s|^TERMINAL_URL=.*|TERMINAL_URL=https://term.$BASE_DOMAIN|" \
      -e "s|^PHPMYADMIN_URL=.*|PHPMYADMIN_URL=https://$PANEL_DOMAIN/phpmyadmin/|" \
      "$REPO_DIR/.env.example" > "$APP/.env"
fi
# Kunci baru di versi panel yang lebih baru ditambahkan ke .env lama tanpa menimpa isinya.
grep -q '^ORDER_BASE_DOMAIN=' "$APP/.env" || echo "ORDER_BASE_DOMAIN=$BASE_DOMAIN" >> "$APP/.env"
sed -i "s|^ORDER_BASE_DOMAIN=$|ORDER_BASE_DOMAIN=$BASE_DOMAIN|" "$APP/.env"
# Data rekening untuk tagihan (tampil di Area Klien). Ubah nilainya di .env, bukan di sini.
grep -q '^BILLING_BANK=' "$APP/.env" || cat >> "$APP/.env" <<ENVBILL
BILLING_BANK=isi_nama_bank
BILLING_ACCOUNT_NO=isi_nomor_rekening
BILLING_ACCOUNT_NAME=isi_nama_pemilik_rekening
BILLING_NOTE=Transfer sesuai nominal tagihan, lalu unggah bukti pembayaran di Area Klien.
ENVBILL
chown root:catpanel "$APP/.env"; chmod 640 "$APP/.env"

say "8. Migrasi database panel"
runuser -u catpanel -- "$PHP_CLI" "$APP/backend/scripts/migrate.php"

say "9. Daftarkan akun hosting yang sudah ada (anggota grup hostingusers)"
for u in $(getent group hostingusers | cut -d: -f4 | tr ',' ' '); do
  if /usr/local/sbin/catpanel-account-adopt "$u" >/dev/null 2>&1; then
    runuser -u catpanel -- "$PHP_CLI" "$APP/backend/scripts/import-account.php" "$u" "$IMPORT_PLAN" || true
  else
    echo "   $u dilewati (tidak sesuai format akun panel)"
  fi
done

say "10. Jadwal harian: tagihan perpanjangan otomatis, penangguhan layanan lewat jatuh tempo, bersihkan tempat sampah"
cat > /etc/cron.d/catpanel <<CRON
# Setiap hari 02:15: tagihan perpanjangan dibuat otomatis; layanan lewat jatuh tempo + masa tenggang ditangguhkan.
15 2 * * * root runuser -u catpanel -- $PHP_CLI $APP/backend/scripts/check-expiry.php >> /var/log/catpanel-expiry.log 2>&1
# Setiap hari 02:45: isi tempat sampah file manager yang melewati masa simpan dihapus permanen.
45 2 * * * root runuser -u catpanel -- $PHP_CLI $APP/backend/scripts/purge-trash.php >> /var/log/catpanel-expiry.log 2>&1
# Setiap 5 menit: periksa service, database, disk, memori; kabari admin lewat WhatsApp hanya saat status berubah (HEALTH_ALERT=0 untuk mematikan).
*/5 * * * * root runuser -u catpanel -- $PHP_CLI $APP/backend/scripts/health-check.php >> /var/log/catpanel-health.log 2>&1
CRON
chmod 644 /etc/cron.d/catpanel
systemctl enable --now cron >/dev/null 2>&1 || true

say "11. Restart OpenLiteSpeed"
"$LSWS/bin/lswsctrl" restart >/dev/null
sleep 2

cat <<DONE

CatPanel terpasang.
- Panel   : https://$PANEL_DOMAIN   (lokal: http://10.153.204.10:8080)
- Backend : $APP/backend   Konfigurasi: $APP/.env
Buat akun admin panel (sekali saja):
  runuser -u catpanel -- $PHP_CLI $APP/backend/scripts/create-user.php admin admin
DONE
