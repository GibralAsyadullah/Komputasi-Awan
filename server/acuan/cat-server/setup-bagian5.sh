#!/usr/bin/env bash
# Tahap 1.1 Bagian 5 (otomatis) — Pure-FTPd: virtual user, chroot jail, kuota, batas bandwidth.
# Sama dengan materi Pak Iman (Langkah 5.1 & 5.2), dengan nama kelompok:
#   FTP user1_main -> /home/user1/public_html (kuota 2048 MB, 5 MB/s)
#   FTP user2_main -> /home/user2/public_html (kuota 1024 MB, 5 MB/s)
# Password FTP dibuat acak lalu disimpan di /root/kredensial-ftp.txt (hanya root).
#
# Jalankan di DALAM container hosting-server:
#   bash /root/Komputasi-Awan/server/acuan/cat-server/setup-bagian5.sh
set -euo pipefail

CRED=/root/kredensial-ftp.txt
C=/etc/pure-ftpd/conf
say() { echo -e "\n==> $*"; }
[[ $EUID -eq 0 ]] || { echo "Jalankan sebagai root di dalam container"; exit 1; }
for u in user1 user2; do id "$u" >/dev/null 2>&1 || { echo "User $u belum ada (Tahap 1.1 Langkah 2.3)"; exit 1; }; done

say "1. Instal Pure-FTPd"
export DEBIAN_FRONTEND=noninteractive
apt-get install -y -q pure-ftpd >/dev/null

say "2. Konfigurasi (8 file di $C, Langkah 5.1)"
echo yes                          > $C/ChrootEveryone
echo yes                          > $C/NoAnonymous
echo no                           > $C/PAMAuthentication
echo no                           > $C/UnixAuthentication
echo /etc/pure-ftpd/pureftpd.pdb  > $C/PureDB
echo "30000 30050"                > $C/PassivePortRange
echo yes                          > $C/CreateHomeDir
echo 1                            > $C/TLS

say "3. Sertifikat TLS + modul PureDB"
install -d -m 700 /etc/ssl/private
if [[ ! -f /etc/ssl/private/pure-ftpd.pem ]]; then
  openssl req -x509 -nodes -days 3650 -newkey rsa:2048 \
    -keyout /etc/ssl/private/pure-ftpd.pem -out /etc/ssl/private/pure-ftpd.pem \
    -subj "/C=ID/ST=Local/L=Server/O=CatServer/CN=ftp.cat-server.my.id" 2>/dev/null
fi
chmod 600 /etc/ssl/private/pure-ftpd.pem
ln -sf /etc/pure-ftpd/conf/PureDB /etc/pure-ftpd/auth/50pure
systemctl enable pure-ftpd >/dev/null 2>&1 || true

say "4. Akun FTP virtual (Langkah 5.2)"
gen() { openssl rand -base64 18 | tr -d '/+=' | cut -c1-16; }
if [[ -f $CRED ]]; then
  # shellcheck source=/dev/null
  . "$CRED"; echo "   memakai password yang sudah ada di $CRED"
else
  FTP1_PASS=$(gen); FTP2_PASS=$(gen)
  install -m 600 /dev/null "$CRED"
  printf '# Kredensial FTP (dibuat setup-bagian5.sh). JANGAN dibagikan.\nFTP1_USER=user1_main\nFTP1_PASS=%s\nFTP2_USER=user2_main\nFTP2_PASS=%s\n' \
    "$FTP1_PASS" "$FTP2_PASS" > "$CRED"
fi
touch /etc/pure-ftpd/pureftpd.passwd
add_ftp() { # ftpuser linuxuser kuota_mb password
  if pure-pw show "$1" >/dev/null 2>&1; then
    echo "   $1 sudah ada, dilewati"
  else
    printf '%s\n%s\n' "$4" "$4" | pure-pw useradd "$1" -u "$2" -g nogroup -d "/home/$2/public_html" \
      -N "$3" -t 5120 -T 5120 >/dev/null
    echo "   $1 -> /home/$2/public_html (kuota $3 MB, 5 MB/s)"
  fi
}
add_ftp user1_main user1 2048 "$FTP1_PASS"
add_ftp user2_main user2 1024 "$FTP2_PASS"
pure-pw mkdb
pure-pw list

say "5. Restart Pure-FTPd"
systemctl restart pure-ftpd
systemctl is-active pure-ftpd || true

cat <<DONE

Bagian 5 selesai. Password FTP tersimpan di $CRED
Lihat dengan:  cat $CRED
Uji dari laptop (FileZilla) butuh proxy port 21 di Ubuntu Host (Tahap 1.2 Langkah 7.3).
DONE
