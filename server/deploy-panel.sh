#!/usr/bin/env bash
# Memasang / memperbarui kode panel (backend + frontend) di mini PC.
# Jalankan dari root repo SETELAH setup-server.sh:  sudo bash server/deploy-panel.sh
# Aman dijalankan ulang setiap ada kode baru (git pull lalu jalankan lagi).
set -euo pipefail

REPO_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
PANEL_HOME=/opt/minihost
ENV_FILE=$PANEL_HOME/.env
SECRETS=/etc/minihost/secrets.env

say() { echo -e "\n==> $*"; }
[[ $EUID -eq 0 ]] || { echo "Jalankan dengan sudo"; exit 1; }
[[ -f $SECRETS ]] || { echo "Jalankan server/setup-server.sh dulu"; exit 1; }

say "1. Salin kode ke $PANEL_HOME"
rsync -a --delete --exclude vendor --exclude tests --exclude 'storage/*' --exclude requests.http \
  "$REPO_DIR/backend/" "$PANEL_HOME/backend/"
rsync -a --delete "$REPO_DIR/frontend/" "$PANEL_HOME/frontend/"
install -d -o panel -g panel -m 0750 "$PANEL_HOME/backend/storage"
chown -R panel:panel "$PANEL_HOME/backend" "$PANEL_HOME/frontend"

say "2. File konfigurasi $ENV_FILE"
if [[ ! -f $ENV_FILE ]]; then
  # shellcheck source=/dev/null
  . "$SECRETS"
  sed -e "s|^PROVISIONER_MODE=.*|PROVISIONER_MODE=live|" \
      -e "s|^APP_URL=.*|APP_URL=|" \
      -e "s|^CORS_ORIGIN=.*|CORS_ORIGIN=|" \
      -e "s|^DB_PASS=.*|DB_PASS=$DB_PASS|" \
      -e "s|^DB_ADMIN_PASS=.*|DB_ADMIN_PASS=$DB_ADMIN_PASS|" \
      "$REPO_DIR/.env.example" > "$ENV_FILE"
  echo "   dibuat dari .env.example (mode live). Isi CF_* di file ini untuk DNS otomatis."
else
  echo "   sudah ada, tidak diubah"
fi
chown root:panel "$ENV_FILE"
chmod 0640 "$ENV_FILE"

say "3. Migrasi database panel"
runuser -u panel -- php "$PANEL_HOME/backend/scripts/migrate.php"

say "4. Muat ulang PHP-FPM panel"
systemctl reload php8.3-fpm || systemctl restart php8.3-fpm

cat <<DONE

Panel terpasang di $PANEL_HOME.
Buat akun admin (sekali saja):
  sudo -u panel php $PANEL_HOME/backend/scripts/create-user.php admin admin
Lalu buka http://<domain-panel-atau-ip-mini-pc>/
DONE
