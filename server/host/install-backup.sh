#!/usr/bin/env bash
# Memasang backup harian di Ubuntu Host (BUKAN di dalam container).
#   sudo bash server/host/install-backup.sh          (pasang + jadwal 02:30 setiap hari)
#   sudo bash server/host/install-backup.sh --run    (pasang, lalu langsung backup sekarang)
# Aman diulang.
set -euo pipefail
SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
die() { echo "ERROR: $*" >&2; exit 1; }
[[ $EUID -eq 0 ]] || die "jalankan dengan sudo"
command -v lxc >/dev/null || die "ini harus dijalankan di Ubuntu Host (perintah lxc tidak ada). Di container, keluar dulu dengan: exit"

install -m 755 "$SRC/catpanel-backup" /usr/local/sbin/catpanel-backup
install -m 755 "$SRC/catpanel-offsite" /usr/local/sbin/catpanel-offsite
cat > /etc/cron.d/catpanel-backup <<'CRON'
# Backup harian CatPanel (database + file pelanggan + konfigurasi), simpan 7 hari. Log: /var/log/catpanel-backup.log
30 2 * * * root /usr/local/sbin/catpanel-backup >> /var/log/catpanel-backup.log 2>&1
CRON
chmod 644 /etc/cron.d/catpanel-backup
systemctl enable --now cron >/dev/null 2>&1 || true
echo "Backup harian terpasang (02:30). Folder: /var/backups/catpanel  Log: /var/log/catpanel-backup.log"
if [[ ${1:-} == --run ]]; then /usr/local/sbin/catpanel-backup; fi
