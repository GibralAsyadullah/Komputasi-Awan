#!/usr/bin/env bash
# Setup awal mini PC (Ubuntu Server 24.04) untuk MiniHost Panel — Linux murni, tanpa Docker.
# Jalankan SEKALI dari root repo:  sudo bash server/setup-server.sh [domain_panel]
# Aman dijalankan ulang (idempotent).
set -euo pipefail
umask 022

PANEL_DOMAIN=${1:-panel.local}
PHP=8.3
REPO_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
SRC="$REPO_DIR/server"
PANEL_HOME=/opt/minihost
SECRETS=/etc/minihost/secrets.env

say() { echo -e "\n==> $*"; }
[[ $EUID -eq 0 ]] || { echo "Jalankan dengan sudo"; exit 1; }
[[ $PANEL_DOMAIN =~ ^([a-z0-9-]{1,63}\.)+[a-z]{2,63}$ ]] || { echo "domain panel tidak valid"; exit 1; }
. /etc/os-release
[[ ${VERSION_ID:-} == 24.04 ]] || echo "PERINGATAN: skrip diuji di Ubuntu 24.04, sistem ini $PRETTY_NAME"

say "1. Instal paket"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q nginx mariadb-server pure-ftpd acl quota ufw openssl curl unzip rsync composer \
  php$PHP-fpm php$PHP-cli php$PHP-mysql php$PHP-curl php$PHP-mbstring php$PHP-xml \
  php$PHP-zip php$PHP-gd php$PHP-intl

say "2. Timezone dan pengaturan PHP global"
timedatectl set-timezone Asia/Jakarta 2>/dev/null || ln -sf /usr/share/zoneinfo/Asia/Jakarta /etc/localtime
cat > /etc/php/$PHP/fpm/conf.d/99-minihost.ini <<'INI'
expose_php = Off
date.timezone = Asia/Jakarta
INI

say "3. User panel dan folder sistem minihost"
id panel &>/dev/null || useradd --system --create-home --home-dir "$PANEL_HOME" --shell /usr/sbin/nologin panel
chmod 0711 "$PANEL_HOME"   # nginx perlu masuk ke $PANEL_HOME/frontend, tapi tidak bisa melihat isi folder
install -d -m 0755 /etc/minihost /usr/local/lib/minihost /usr/local/share/minihost/templates /var/log/minihost
install -d -m 0750 /etc/minihost/tenants
install -d -m 0755 /etc/php/$PHP/fpm/tenants
# Folder socket PHP-FPM tenant harus bisa dilewati nginx (dibuat ulang tiap boot).
echo "d /run/minihost 0755 root root -" > /etc/tmpfiles.d/minihost.conf
systemd-tmpfiles --create /etc/tmpfiles.d/minihost.conf 2>/dev/null || install -d -m 0755 /run/minihost
install -m 0644 "$SRC/lib/common.sh" /usr/local/lib/minihost/common.sh
install -m 0644 "$SRC"/templates/* /usr/local/share/minihost/templates/
for f in "$SRC"/sbin/minihost-*; do install -m 0755 "$f" /usr/local/sbin/; done
[[ -f /etc/minihost/minihost.conf ]] || cat > /etc/minihost/minihost.conf <<'CONF'
# Ubah sesuai kapasitas mini PC (4 thread). Total tenant jangan melebihi ~300%.
DEFAULT_CPU_PERCENT=150
DEFAULT_MEM_MB=2048
DEFAULT_DISK_MB=10240
CONF

say "4. Unit systemd PHP-FPM per tenant"
install -m 0644 "$SRC/systemd/php-fpm-tenant@.service" /etc/systemd/system/
systemctl daemon-reload

say "5. sudoers: user panel hanya boleh menjalankan skrip minihost-*"
cat > /etc/sudoers.d/minihost <<'SUDO'
# Backend panel (user "panel") hanya boleh menjalankan skrip berikut sebagai root.
Defaults:panel !requiretty
panel ALL=(root) NOPASSWD: /usr/local/sbin/minihost-tenant-create, \
  /usr/local/sbin/minihost-tenant-delete, /usr/local/sbin/minihost-service, \
  /usr/local/sbin/minihost-domain-add, /usr/local/sbin/minihost-domain-remove, \
  /usr/local/sbin/minihost-ftp
SUDO
chmod 0440 /etc/sudoers.d/minihost
visudo -cf /etc/sudoers.d/minihost

say "6. PHP-FPM untuk panel (pool www bawaan dimatikan)"
[[ -f /etc/php/$PHP/fpm/pool.d/www.conf ]] && mv /etc/php/$PHP/fpm/pool.d/www.conf /etc/php/$PHP/fpm/pool.d/www.conf.disabled
cat > /etc/php/$PHP/fpm/pool.d/panel.conf <<POOL
[panel]
user = panel
group = panel
listen = /run/php/panel.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 5
php_admin_flag[display_errors] = off
php_admin_value[error_log] = /var/log/minihost/panel-php.log
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 64M
POOL
touch /var/log/minihost/panel-php.log && chown panel:panel /var/log/minihost/panel-php.log
install -d -o panel -g panel -m 0755 "$PANEL_HOME/frontend" "$PANEL_HOME/backend/public"
[[ -f $PANEL_HOME/frontend/index.html ]] || {
  echo '<!doctype html><title>MiniHost</title><p>Panel belum dipasang. Jalankan: sudo bash server/deploy-panel.sh</p>' > "$PANEL_HOME/frontend/index.html"
  chown panel:panel "$PANEL_HOME/frontend/index.html"
}

say "7. Nginx: vhost panel ($PANEL_DOMAIN)"
rm -f /etc/nginx/sites-enabled/default
cat > /etc/nginx/sites-available/panel.conf <<NGINX
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name $PANEL_DOMAIN;
    # Frontend (HTML/CSS/JS) dan API berada di satu domain: tidak perlu CORS.
    root $PANEL_HOME/frontend;
    index index.html;
    client_max_body_size 64m;

    location /api/ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $PANEL_HOME/backend/public/index.php;
        fastcgi_pass unix:/run/php/panel.sock;
    }
    location / {
        try_files \$uri \$uri/ /index.html;
    }
    location ~ /\. { deny all; }
}
NGINX
ln -sf /etc/nginx/sites-available/panel.conf /etc/nginx/sites-enabled/panel.conf
nginx -t

say "8. MariaDB: database panel + user"
systemctl enable --now mariadb
install -m 0640 -o root -g panel /dev/null "$SECRETS.tmp"
if [[ -f $SECRETS ]]; then rm -f "$SECRETS.tmp"; else
  gen() { openssl rand -base64 24 | tr -d '/+=' ; }
  { echo "DB_PASS=$(gen)"; echo "DB_ADMIN_PASS=$(gen)"; } > "$SECRETS.tmp"
  mv "$SECRETS.tmp" "$SECRETS"
fi
# shellcheck source=/dev/null
. "$SECRETS"
mariadb <<SQL
CREATE DATABASE IF NOT EXISTS panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'panel'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON panel.* TO 'panel'@'localhost';
-- panel_admin: membuat database tenant (nama selalu berawalan db_) + user-nya.
-- Catatan: pola harus db% (tanpa escape); MariaDB menolak GRANT lanjutan untuk pola db\\_%.
CREATE USER IF NOT EXISTS 'panel_admin'@'localhost' IDENTIFIED BY '$DB_ADMIN_PASS';
GRANT CREATE USER ON *.* TO 'panel_admin'@'localhost';
GRANT ALL PRIVILEGES ON \`db%\`.* TO 'panel_admin'@'localhost' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL

say "9. Pure-FTPd: akun virtual, chroot, wajib TLS"
C=/etc/pure-ftpd/conf
echo yes          > $C/ChrootEveryone
echo yes          > $C/NoAnonymous
echo no           > $C/UnixAuthentication
echo no           > $C/PAMAuthentication
echo /etc/pure-ftpd/pureftpd.pdb > $C/PureDB
echo "30000 30049" > $C/PassivePortRange
echo 2            > $C/TLS
echo 1000         > $C/MinUID
# File 660 / folder 770 supaya ACL (panel, nginx) tetap berlaku pada file upload.
echo "117 007"    > $C/Umask
ln -sf ../conf/PureDB /etc/pure-ftpd/auth/50puredb
[[ -f /etc/pure-ftpd/pureftpd.passwd ]] || touch /etc/pure-ftpd/pureftpd.passwd
pure-pw mkdb /etc/pure-ftpd/pureftpd.pdb -f /etc/pure-ftpd/pureftpd.passwd
install -d -m 0700 /etc/ssl/private
[[ -f /etc/ssl/private/pure-ftpd.pem ]] || {
  openssl req -x509 -nodes -newkey rsa:2048 -days 825 -subj "/CN=$PANEL_DOMAIN" \
    -keyout /etc/ssl/private/pure-ftpd.pem -out /etc/ssl/private/pure-ftpd.pem 2>/dev/null
  chmod 0600 /etc/ssl/private/pure-ftpd.pem
}

say "10. Firewall (ufw)"
if ufw allow OpenSSH >/dev/null 2>&1; then
  ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null
  ufw allow 21/tcp >/dev/null;  ufw allow 30000:30049/tcp >/dev/null
  ufw --force enable
else
  echo "PERINGATAN: ufw tidak bisa diatur di sistem ini, dilewati"
fi

say "11. Restart layanan"
systemctl enable --now mariadb nginx php$PHP-fpm pure-ftpd
systemctl restart php$PHP-fpm pure-ftpd
systemctl reload nginx

cat <<DONE

Setup selesai.
- Panel      : http://$PANEL_DOMAIN  (pasang kodenya: sudo bash server/deploy-panel.sh)
- Rahasia DB : $SECRETS (jangan dibagikan)
- Buat tenant: sudo minihost-tenant-create tenant1
               sudo minihost-domain-add tenant1 tokokopi.test
- Kuota disk : belum aktif sampai /home dipasang dengan opsi usrquota (lihat docs/setup-mini-pc.md)
DONE
