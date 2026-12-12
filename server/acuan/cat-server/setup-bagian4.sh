#!/usr/bin/env bash
# Tahap 1.1 Bagian 4 (otomatis) — MariaDB + phpMyAdmin untuk kelompok cat-server.my.id.
# Sama dengan materi Pak Iman (Langkah 4.1 & 4.2), dengan nama kelompok:
#   catpanel_admin@127.0.0.1                  (admin backend panel, GRANT OPTION; acuan: sanpanel_admin)
#   DB user1_web    + user1_user@127.0.0.1  (akun user1)
#   DB user2_webapp + user2_admin@127.0.0.1 (akun user2)
# Password dibuat acak lalu disimpan di /root/kredensial-database.txt (hanya root).
#
# Jalankan di DALAM container hosting-server:
#   bash /root/Komputasi-Awan/server/acuan/cat-server/setup-bagian4.sh
# Aman dijalankan ulang: password yang sudah ada di file kredensial dipakai lagi.
set -euo pipefail

CRED=/root/kredensial-database.txt
PMA=/var/www/phpmyadmin

say() { echo -e "\n==> $*"; }
[[ $EUID -eq 0 ]] || { echo "Jalankan sebagai root di dalam container"; exit 1; }

say "1. Instal & jalankan MariaDB"
export DEBIAN_FRONTEND=noninteractive
apt-get install -y -q mariadb-server >/dev/null
systemctl enable --now mariadb

say "2. Password (acak, disimpan di $CRED)"
gen() { openssl rand -base64 18 | tr -d '/+=' | cut -c1-20; }
if [[ -f $CRED ]]; then
  # shellcheck source=/dev/null
  . "$CRED"
  echo "   memakai password yang sudah ada di $CRED"
  ADMIN_USER=${ADMIN_USER:-catpanel_admin}
else
  ADMIN_USER=catpanel_admin
  ADMIN_PASS=$(gen); USER1_PASS=$(gen); USER2_PASS=$(gen)
  install -m 600 /dev/null "$CRED"
  cat > "$CRED" <<EOF
# Kredensial MariaDB (dibuat setup-bagian4.sh). JANGAN dibagikan / di-commit.
ADMIN_USER=$ADMIN_USER
ADMIN_PASS=$ADMIN_PASS
USER1_DB=user1_web
USER1_USER=user1_user
USER1_PASS=$USER1_PASS
USER2_DB=user2_webapp
USER2_USER=user2_admin
USER2_PASS=$USER2_PASS
EOF
fi

# Nama admin MariaDB boleh diganti di $CRED (baris ADMIN_USER=), lalu jalankan ulang skrip ini.
[[ $ADMIN_USER =~ ^[a-z][a-z0-9_]{2,31}$ ]] || { echo "ADMIN_USER '$ADMIN_USER' tidak valid (huruf kecil/angka/_)"; exit 1; }
[[ $ADMIN_USER =~ ^(root|mysql|mariadb\.sys|user1_user|user2_admin)$ ]] && { echo "ADMIN_USER '$ADMIN_USER' tidak boleh dipakai"; exit 1; }
echo "   admin MariaDB: $ADMIN_USER@127.0.0.1"
DROP_OLD=""
[[ $ADMIN_USER != sanpanel_admin ]] && DROP_OLD="DROP USER IF EXISTS 'sanpanel_admin'@'127.0.0.1';"

say "3. User & database (Langkah 4.1)"
LIMITS="MAX_QUERIES_PER_HOUR 5000 MAX_UPDATES_PER_HOUR 1000 MAX_CONNECTIONS_PER_HOUR 500 MAX_USER_CONNECTIONS 15"
mariadb <<SQL
DELETE FROM mysql.user WHERE User='';
DROP DATABASE IF EXISTS test;
$DROP_OLD
CREATE USER IF NOT EXISTS '$ADMIN_USER'@'127.0.0.1' IDENTIFIED BY '$ADMIN_PASS';
ALTER USER '$ADMIN_USER'@'127.0.0.1' IDENTIFIED BY '$ADMIN_PASS';
GRANT ALL PRIVILEGES ON *.* TO '$ADMIN_USER'@'127.0.0.1' WITH GRANT OPTION;
CREATE DATABASE IF NOT EXISTS user1_web;
CREATE USER IF NOT EXISTS 'user1_user'@'127.0.0.1' IDENTIFIED BY '$USER1_PASS';
ALTER USER 'user1_user'@'127.0.0.1' IDENTIFIED BY '$USER1_PASS';
GRANT ALL PRIVILEGES ON user1_web.* TO 'user1_user'@'127.0.0.1';
ALTER USER 'user1_user'@'127.0.0.1' WITH $LIMITS;
CREATE DATABASE IF NOT EXISTS user2_webapp;
CREATE USER IF NOT EXISTS 'user2_admin'@'127.0.0.1' IDENTIFIED BY '$USER2_PASS';
ALTER USER 'user2_admin'@'127.0.0.1' IDENTIFIED BY '$USER2_PASS';
GRANT ALL PRIVILEGES ON user2_webapp.* TO 'user2_admin'@'127.0.0.1';
ALTER USER 'user2_admin'@'127.0.0.1' WITH $LIMITS;
FLUSH PRIVILEGES;
SQL
mariadb -e "SELECT User, Host, max_user_connections, max_questions FROM mysql.user WHERE User IN ('$ADMIN_USER','user1_user','user2_admin');"

say "4. phpMyAdmin manual tanpa Apache2 (Langkah 4.2)"
if [[ -f $PMA/index.php ]]; then
  echo "   phpMyAdmin sudah terpasang di $PMA, dilewati"
else
  TMPD=$(mktemp -d)
  if wget -q -O "$TMPD/pma.tar.gz" https://www.phpmyadmin.net/downloads/phpMyAdmin-latest-all-languages.tar.gz; then
    tar -xzf "$TMPD/pma.tar.gz" -C "$TMPD"
    install -d "$PMA"
    cp -a "$TMPD"/phpMyAdmin-*-all-languages/. "$PMA"/
    echo "   phpMyAdmin dipasang ke $PMA"
  else
    echo "   PERINGATAN: gagal mengunduh phpMyAdmin (cek internet), jalankan ulang skrip ini nanti"
  fi
  rm -rf "${TMPD:?}"
fi
if [[ -f $PMA/index.php ]]; then
  install -d "$PMA/tmp"
  if [[ ! -f $PMA/config.inc.php ]]; then
    cat > "$PMA/config.inc.php" <<PHP
<?php
declare(strict_types=1);
\$cfg['blowfish_secret'] = '$(openssl rand -hex 16)';
\$i = 0;
\$i++;
\$cfg['Servers'][\$i]['auth_type'] = 'cookie';
\$cfg['Servers'][\$i]['host'] = '127.0.0.1';
\$cfg['Servers'][\$i]['compress'] = false;
\$cfg['Servers'][\$i]['AllowNoPassword'] = false;
\$cfg['TempDir'] = '/var/www/phpmyadmin/tmp';
PHP
  fi
  chown -R nobody:nogroup "$PMA"
  chmod 750 "$PMA/tmp"
  echo -n "   uji http://127.0.0.1:8080/phpmyadmin/ → "
  curl -s -o /dev/null -w "HTTP %{http_code}\n" http://127.0.0.1:8080/phpmyadmin/ || true
fi

cat <<DONE

Bagian 4 selesai. Semua password tersimpan di $CRED
Lihat dengan:  cat $CRED
(install-panel.sh nanti membaca admin MariaDB $ADMIN_USER dari file ini)
DONE
