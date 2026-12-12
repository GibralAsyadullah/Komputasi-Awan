#!/usr/bin/env bash
# Tahap 1.1 Bagian 6 (otomatis) — Web Terminal ttyd + halaman uji PHP + uji isolasi.
# Sama dengan materi Pak Iman (Langkah 6.1 – 6.5), dengan nama kelompok:
#   cat-server.my.id       -> /home/user1/public_html/index.php (DB user1_web)
#   user2.cat-server.my.id -> /home/user2/public_html/index.php (DB user2_webapp + uji intip user1)
# Butuh /root/kredensial-database.txt dari setup-bagian4.sh.
#
# Jalankan di DALAM container hosting-server:
#   bash /root/Komputasi-Awan/server/acuan/cat-server/setup-bagian6.sh
set -euo pipefail

DBCRED=/root/kredensial-database.txt
say() { echo -e "\n==> $*"; }
[[ $EUID -eq 0 ]] || { echo "Jalankan sebagai root di dalam container"; exit 1; }
[[ -f $DBCRED ]] || { echo "Jalankan setup-bagian4.sh dulu ($DBCRED belum ada)"; exit 1; }
# shellcheck source=/dev/null
. "$DBCRED"

say "1. Binary ttyd (Langkah 6.1)"
if [[ ! -x /usr/local/bin/ttyd ]]; then
  curl -fsSL https://github.com/tsl0922/ttyd/releases/latest/download/ttyd.x86_64 -o /usr/local/bin/ttyd
  chmod +x /usr/local/bin/ttyd
fi
/usr/local/bin/ttyd --version

say "2. Gerbang login terminal (Langkah 6.2)"
cat > /usr/local/bin/catpanel-term-login.sh <<'GATE'
#!/bin/bash
clear
echo "=========================================================="
echo "   Cat-Server Web Terminal (Isolated Hosting User Shell)  "
echo "=========================================================="
echo "Info: Sesi ini terisolasi dengan kuota proses & memori."
echo ""

read -r -p "Username Hosting: " TARGET_USER

if [[ ! "$TARGET_USER" =~ ^[a-z0-9_]+$ ]]; then
  echo "[DITOLAK] Format username tidak valid."
  sleep 2
  exit 1
fi

if [[ "$TARGET_USER" == "root" ]] || ! id -nG "$TARGET_USER" 2>/dev/null | grep -qw "hostingusers"; then
  echo "[DITOLAK] Akses Web Terminal hanya untuk akun pelanggan hosting."
  sleep 2
  exit 1
fi

echo "Silakan masukkan password untuk akun '$TARGET_USER':"
exec nice -n 10 su - "$TARGET_USER"
GATE
chmod 755 /usr/local/bin/catpanel-term-login.sh

say "3. Service systemd catpanel-terminal (port 7681, Langkah 6.3)"
cat > /etc/systemd/system/catpanel-terminal.service <<'UNIT'
[Unit]
Description=CatPanel Isolated Web Terminal (ttyd)
After=network.target

[Service]
Type=simple
User=nobody
Group=nogroup
ExecStart=/usr/local/bin/ttyd -W -p 7681 -m 20 -t fontSize=14 /usr/local/bin/catpanel-term-login.sh
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable --now catpanel-terminal
systemctl is-active catpanel-terminal || true

say "4. Halaman uji PHP di public_html (Langkah 6.4)"
page() { # user domain db dbuser dbpass spy_target
  # Bila Web Official (index.html) sudah dipasang, halaman uji ditulis ke uji-server.php.
  local f=index.php
  [[ -f /home/$1/public_html/index.html ]] && f=uji-server.php
  local spy=""
  if [[ -n $6 ]]; then
    spy="\$spyTest = @file_get_contents('/home/$6/public_html/index.php');
\$isolationResult = (\$spyTest === false) ? 'AMAN — Akses ke akun lain DITOLAK!' : 'BAHAYA — Bocor!';"
  fi
  cat > "/home/$1/public_html/$f" <<PHP
<?php
\$phpUser = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid())['name'] : get_current_user();
\$dbStatus = 'Belum dites';
try {
    \$pdo = new PDO('mysql:host=127.0.0.1;dbname=$3', '$4', '$5');
    \$dbStatus = 'TERHUBUNG ($3 @ MariaDB)';
} catch (Exception \$e) {
    \$dbStatus = 'GAGAL: ' . \$e->getMessage();
}
\$isolationResult = null;
$spy
?>
<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><title>Hosting | $2</title>
<style>body{font-family:system-ui,sans-serif;max-width:720px;margin:48px auto;padding:0 20px;line-height:1.6;color:#0f172a}.card{border:1px solid #cbd5e1;border-radius:12px;padding:24px;background:#f8fafc}.ok{color:#15803d;font-weight:700}code{background:#e2e8f0;padding:2px 6px;border-radius:4px}</style>
</head>
<body><div class="card">
  <h1>Selamat Datang di <code>$2</code></h1>
  <p>Halaman ini disajikan dari <code>/home/$1/public_html/$f</code>.</p>
  <ul>
    <li><strong>Web Server:</strong> <?= htmlspecialchars(\$_SERVER['SERVER_SOFTWARE'] ?? 'OpenLiteSpeed') ?></li>
    <li><strong>Versi PHP:</strong> <?= PHP_VERSION ?></li>
    <li><strong>Eksekusi Linux User (SuEXEC):</strong> <code><?= htmlspecialchars(\$phpUser) ?></code></li>
    <li><strong>Status Database MariaDB:</strong> <span class="ok"><?= htmlspecialchars(\$dbStatus) ?></span></li>
    <li><strong>Isolasi PHP (open_basedir):</strong> <code><?= htmlspecialchars((string) ini_get('open_basedir')) ?></code></li>
<?php if (\$isolationResult !== null): ?>
    <li><strong>Uji Isolasi Cross-User:</strong> <span class="ok"><?= htmlspecialchars(\$isolationResult) ?></span></li>
<?php endif; ?>
  </ul>
</div></body>
</html>
PHP
  chown "$1":nogroup "/home/$1/public_html/$f"
  chmod 640 "/home/$1/public_html/$f"
  echo "   /home/$1/public_html/$f ($2)"
}
page user1 cat-server.my.id       "$USER1_DB" "$USER1_USER" "$USER1_PASS" ""
page user2 user2.cat-server.my.id "$USER2_DB" "$USER2_USER" "$USER2_PASS" user1

say "5. Uji lokal (Langkah 6.5)"
sleep 1
echo "--- cat-server.my.id"
U1=""; [[ -f /home/user1/public_html/index.html ]] && U1=uji-server.php
curl -s -H "Host: cat-server.my.id" "http://127.0.0.1:80/$U1" | grep -oE "SuEXEC\):</strong> <code>[^<]*|TERHUBUNG[^<]*|GAGAL[^<]*" || echo "   (halaman belum terbaca)"
echo "--- user2.cat-server.my.id"
curl -s -H "Host: user2.cat-server.my.id" http://127.0.0.1:80/ | grep -oE "SuEXEC\):</strong> <code>[^<]*|TERHUBUNG[^<]*|GAGAL[^<]*|AMAN[^<]*|BAHAYA[^<]*" || echo "   (halaman belum terbaca)"
# Catatan LXD: jangan uji dengan "su - user2" dari root. Di container unprivileged,
# root container bukan root asli, jadi saat su memasang batas nproc 48 lalu fork,
# kernel menghitung proses milik ROOT container (>48) -> "Resource temporarily
# unavailable". Web Terminal aman karena su dipanggil oleh user nobody (ttyd).
echo "--- grup user2 (grup utama TIDAK boleh nogroup)"
id user2
echo "--- user2 mengintip folder user1 (harus Permission denied)"
setpriv --reuid=user2 --regid="$(id -g user2)" --init-groups ls /home/user1/public_html 2>&1 | tail -1 || true
echo "--- batas PAM grup hostingusers (nproc harus 48)"
grep -h "^@hostingusers" /etc/security/limits.conf /etc/security/limits.d/*.conf 2>/dev/null || echo "   (baris @hostingusers tidak ditemukan)"
echo "--- jumlah proses root & nobody (nobody harus jauh di bawah 48)"
echo "   root  : $(ps -L -u root --no-headers | wc -l)"
echo "   nobody: $(ps -L -u nobody --no-headers | wc -l)"
echo "--- port 7681 (Web Terminal)"
ss -tlnp | grep 7681 || echo "   ttyd belum mendengar di 7681"

echo -e "\nBagian 6 selesai."
