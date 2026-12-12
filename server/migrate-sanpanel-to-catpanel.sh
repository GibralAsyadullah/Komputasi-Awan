#!/usr/bin/env bash
# Memindahkan server yang sudah terpasang dengan nama "sanpanel" (nama contoh acuan)
# ke nama kelompok "catpanel". Jalankan SEKALI di DALAM container hosting-server:
#   bash server/migrate-sanpanel-to-catpanel.sh
# Setelah itu jalankan:
#   bash server/acuan/cat-server/setup-bagian6.sh      (service catpanel-terminal)
#   bash server/install-panel.sh panel.cat-server.my.id
#
# Yang diganti:
#   user/grup sistem sanpanel        -> catpanel
#   vhost sanpanel_ui, listener SanPanel -> catpanel_ui, CatPanel (httpd_config.conf)
#   /var/www/SanPanel(-app)          -> /var/www/CatPanel(-app)
#   database sanpanel_core, user sanpanel_app -> catpanel_core, catpanel_app
#   /etc/sanpanel                    -> /etc/catpanel
#   skrip sanpanel-*, sudoers, service sanpanel-terminal -> dihapus (dipasang ulang
#   dengan nama baru oleh install-panel.sh dan setup-bagian6.sh)
# Aman diulang: langkah yang sudah selesai dilewati.
set -euo pipefail

LSWS=/usr/local/lsws
CONF=$LSWS/conf/httpd_config.conf
VHOSTS=$LSWS/conf/vhosts
OLD_WEB=/var/www/SanPanel
NEW_WEB=/var/www/CatPanel
OLD_APP=/var/www/SanPanel-app
NEW_APP=/var/www/CatPanel-app

say() { echo -e "\n==> $*"; }
die() { echo "ERROR: $*" >&2; exit 1; }
[[ $EUID -eq 0 ]] || die "jalankan sebagai root di dalam container hosting-server"
[[ -f $CONF ]] || die "OpenLiteSpeed belum terpasang"

say "1. Hentikan Web Terminal lama (sanpanel-terminal)"
if [[ -f /etc/systemd/system/sanpanel-terminal.service ]]; then
  systemctl disable --now sanpanel-terminal >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/sanpanel-terminal.service
  systemctl daemon-reload
  echo "   sanpanel-terminal dihapus (setup-bagian6.sh memasang catpanel-terminal)"
fi
rm -f /usr/local/bin/sanpanel-term-login.sh

say "2. Konfigurasi OpenLiteSpeed"
TS=$(date +%Y%m%d%H%M%S)
cp -a "$CONF" "$CONF.bak-catpanel-$TS"
echo "   backup: $CONF.bak-catpanel-$TS"
sed -i -e 's/\bsanpanel_ui\b/catpanel_ui/g' \
       -e 's|/var/www/SanPanel/|/var/www/CatPanel/|g' \
       -e 's/^listener SanPanel\b/listener CatPanel/' \
       -e 's/sanpanel-vhost-\(begin\|end\)/catpanel-vhost-\1/g' \
       -e 's/=== SANPANEL /=== CATPANEL /g' "$CONF"
if [[ -d $VHOSTS/sanpanel_ui && ! -e $VHOSTS/catpanel_ui ]]; then
  mv "$VHOSTS/sanpanel_ui" "$VHOSTS/catpanel_ui"
fi
for f in "$VHOSTS"/*/vhconf.conf; do
  sed -i -e 's|/var/www/SanPanel/|/var/www/CatPanel/|g' \
         -e 's/^\(\s*ext\(User\|Group\)\s\+\)sanpanel$/\1catpanel/' \
         -e 's/sanpanel-vhost-add/catpanel-vhost-add/g' "$f"
done
grep -n "catpanel_ui\|listener CatPanel" "$CONF" | sed 's/^/   /'

say "3. User & grup sistem sanpanel -> catpanel"
if id sanpanel &>/dev/null && ! id catpanel &>/dev/null; then
  usermod -l catpanel -d "$NEW_APP" sanpanel
  groupmod -n catpanel sanpanel
fi
id catpanel || die "user catpanel tidak ada"

say "4. Folder panel"
[[ -d $OLD_WEB && ! -e $NEW_WEB ]] && mv "$OLD_WEB" "$NEW_WEB"
[[ -d $OLD_APP && ! -e $NEW_APP ]] && mv "$OLD_APP" "$NEW_APP"
[[ -f $NEW_WEB/.sanpanel ]] && mv "$NEW_WEB/.sanpanel" "$NEW_WEB/.catpanel"   # penanda install-panel.sh
if [[ -f $NEW_WEB/api/index.php ]]; then
  sed -i "s|$OLD_APP/|$NEW_APP/|g" "$NEW_WEB/api/index.php"
fi
if [[ -f $NEW_APP/.env ]]; then
  sed -i -e 's/^DB_NAME=sanpanel_core$/DB_NAME=catpanel_core/' \
         -e 's/^DB_USER=sanpanel_app$/DB_USER=catpanel_app/' \
         -e "s|$OLD_APP|$NEW_APP|g" "$NEW_APP/.env"
  grep -E "^DB_(NAME|USER|ADMIN_USER)=" "$NEW_APP/.env" | sed 's/^/   /'
fi
if [[ -d /etc/sanpanel && ! -e /etc/catpanel ]]; then
  mv /etc/sanpanel /etc/catpanel
  [[ -f /etc/catpanel/sanpanel.conf ]] && mv /etc/catpanel/sanpanel.conf /etc/catpanel/catpanel.conf
fi

say "5. Database sanpanel_core -> catpanel_core"
if mariadb -N -e "SHOW DATABASES LIKE 'sanpanel_core'" | grep -q .; then
  mariadb -e "CREATE DATABASE IF NOT EXISTS catpanel_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  TABLES=$(mariadb -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='sanpanel_core'")
  if [[ -n $TABLES ]]; then
    RENAMES=$(for t in $TABLES; do printf 'sanpanel_core.`%s` TO catpanel_core.`%s`,' "$t" "$t"; done)
    mariadb -e "SET FOREIGN_KEY_CHECKS=0; RENAME TABLE ${RENAMES%,}; SET FOREIGN_KEY_CHECKS=1;"
  fi
  mariadb -e "DROP DATABASE sanpanel_core"
fi
if mariadb -N -e "SELECT 1 FROM mysql.user WHERE User='sanpanel_app' AND Host='127.0.0.1'" | grep -q 1; then
  mariadb -e "RENAME USER 'sanpanel_app'@'127.0.0.1' TO 'catpanel_app'@'127.0.0.1'"
  mariadb -e "REVOKE ALL PRIVILEGES ON sanpanel_core.* FROM 'catpanel_app'@'127.0.0.1'" 2>/dev/null || true
fi
if mariadb -N -e "SELECT 1 FROM mysql.user WHERE User='catpanel_app' AND Host='127.0.0.1'" | grep -q 1; then
  mariadb -e "GRANT ALL PRIVILEGES ON catpanel_core.* TO 'catpanel_app'@'127.0.0.1'; FLUSH PRIVILEGES;"
fi
mariadb -e "SELECT COUNT(*) AS tabel_catpanel_core FROM information_schema.tables WHERE table_schema='catpanel_core'"

say "6. Hapus skrip & sudoers lama (dipasang ulang oleh install-panel.sh)"
rm -f /usr/local/sbin/sanpanel-* /etc/sudoers.d/sanpanel
OLD_LIB=/usr/local/lib/sanpanel
OLD_SHARE=/usr/local/share/sanpanel
[[ -d $OLD_LIB ]] && rm -rf "${OLD_LIB:?}"
[[ -d $OLD_SHARE ]] && rm -rf "${OLD_SHARE:?}"

say "7. Restart OpenLiteSpeed"
"$LSWS/bin/lswsctrl" restart >/dev/null
sleep 3
if pgrep -x litespeed >/dev/null || pgrep -f lshttpd >/dev/null; then
  echo "   OpenLiteSpeed jalan"
else
  echo "   OpenLiteSpeed GAGAL jalan; kembalikan dengan:"
  echo "   cp $CONF.bak-catpanel-$TS $CONF && $LSWS/bin/lswsctrl restart"
  exit 1
fi

cat <<'DONE'

Migrasi ke catpanel selesai. Lanjutkan:
  bash /root/Komputasi-Awan/server/acuan/cat-server/setup-bagian6.sh
  bash /root/Komputasi-Awan/server/install-panel.sh panel.cat-server.my.id
DONE
