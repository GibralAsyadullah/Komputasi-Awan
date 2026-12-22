# Backup & Pemulihan CatPanel

Backup berjalan di **Ubuntu Host** (`cat-server@cat-server`, bukan di dalam container) setiap hari **02:30**.

## Isi backup
Folder per hari: `/var/backups/catpanel/YYYY-MM-DD_HHMM/` (7 terbaru disimpan, `latest` menunjuk yang terbaru).

| File | Isi |
|------|-----|
| `db.sql.gz` | Semua database MariaDB: panel (`catpanel_core`), database pelanggan, dan akun/hak akses DB |
| `files.tar.gz` | `/home/<akun>` semua akun hosting terdaftar (tanpa `logs` dan `tmp`), konfigurasi OpenLiteSpeed, `/etc/catpanel`, `.env` panel, bukti pembayaran, akun FTP, kredensial Tahap 1.1, config phpMyAdmin |
| `SHA256SUMS`, `info.txt` | Pemeriksa keutuhan dan ringkasan |

Tiap hari **Minggu** dibuat juga **snapshot LXD** `auto-YYYYMMDD` (4 terbaru disimpan). Snapshot ini mencakup seluruh isi container.

**Tidak ikut dibackup:** token Cloudflare (`/etc/cloudflared/token`), yang bisa dibuat ulang dari dashboard Cloudflare; dan kode panel, yang ada di GitHub dan dipasang ulang dengan `install-panel.sh`.

> Folder backup berisi kredensial (password database, bukti transfer), jadi izinnya 700 dan hanya bisa dibuka user `cat-server`/root.
> Backup di disk yang sama **tidak melindungi dari kerusakan disk**. Salin ke laptop atau flashdisk secara berkala (lihat bawah).

## Pasang (sekali, di host)
```bash
cd ~/Komputasi-Awan && git pull
sudo bash server/host/install-backup.sh --run
```
`--run` langsung membuat backup pertama. Hasil yang benar: baris `== selesai` tanpa `GAGAL`. Cek:
```bash
ls /var/backups/catpanel/ && cat /var/backups/catpanel/latest/info.txt
tail -n 20 /var/log/catpanel-backup.log
```

## Backup manual kapan saja
```bash
sudo catpanel-backup
```
Disarankan sebelum perubahan besar (mis. pembaruan panel).

## Salin ke laptop (disarankan tiap minggu)
Di PowerShell laptop:
```powershell
mkdir $env:USERPROFILE\Backup-CatServer -Force
scp -r cat-server:/var/backups/catpanel/latest $env:USERPROFILE\Backup-CatServer\
```
Simpan juga di flashdisk. Backup berisi kredensial, jadi **jangan diunggah ke tempat publik**.

## Salinan otomatis di luar PC (rclone, disarankan)
Backup di disk yang sama tidak menolong bila SSD rusak, PC hilang, atau terkena listrik. Skrip `catpanel-offsite` menyalin tiap backup harian ke penyimpanan awan lewat **rclone**, memverifikasi ukuran, dan menghapus salinan lebih tua dari 14 hari. Kalau gagal, admin dikabari lewat WhatsApp.

1. Di host: `sudo apt install rclone`, lalu `sudo rclone config` (jalankan sebagai root, karena cron berjalan sebagai root).
   - Buat remote tujuan, mis. `gdrive` (Google Drive; di host tanpa browser pilih "headless" dan ikuti `rclone authorize` dari laptop).
   - **Buat remote kedua bertipe `crypt`** yang membungkus `gdrive:catpanel-backup` (mis. `gdrive-crypt`). Backup berisi data dan kredensial pelanggan, jadi harus terenkripsi sebelum diunggah. **Simpan password crypt di tempat aman di luar server**; tanpa itu backup tidak bisa dibuka.
2. Buat `/etc/catpanel-backup.env` (izin 600):
   ```bash
   echo 'OFFSITE_REMOTE=gdrive-crypt:catpanel' | sudo tee /etc/catpanel-backup.env
   echo 'OFFSITE_KEEP_DAYS=14' | sudo tee -a /etc/catpanel-backup.env
   sudo chmod 600 /etc/catpanel-backup.env
   ```
3. Pasang ulang skrip, lalu uji sekali: `sudo bash server/host/install-backup.sh --run`. Hasilnya muncul di `rclone ls gdrive-crypt:catpanel`.

Tanpa `OFFSITE_REMOTE`, langkah ini dilewati dan backup berjalan seperti biasa.

## Pemulihan
Semua perintah di host. Ganti `FOLDER` dengan nama folder backup, mis. `2026-12-18_0230`.

**Database** (menimpa semua database dengan isi backup):
```bash
B=/var/backups/catpanel/FOLDER
gzip -dc $B/db.sql.gz | lxc exec hosting-server -- mariadb
```

**File pelanggan dan konfigurasi:**
```bash
B=/var/backups/catpanel/FOLDER
lxc exec hosting-server -- tar -xzf - -C / < $B/files.tar.gz
lxc exec hosting-server -- ln -sf /etc/pure-ftpd/conf/PureDB /etc/pure-ftpd/auth/50pure
lxc exec hosting-server -- sh -c 'pure-pw mkdb; /usr/local/lsws/bin/lswsctrl restart; systemctl restart pure-ftpd mariadb'
```

**Hanya satu akun** (mis. `user2`), tanpa menyentuh yang lain:
```bash
lxc exec hosting-server -- tar -xzf - -C / home/user2 < $B/files.tar.gz
```

**Seluruh container** (cara tercepat bila semuanya rusak): `lxc restore hosting-server auto-YYYYMMDD` (snapshot mingguan).

Setelah pemulihan, jalankan `catpanel-service status` di container dan buka panel untuk memastikan semuanya normal.

## Cek keutuhan backup
```bash
cd /var/backups/catpanel/latest && sha256sum -c SHA256SUMS
```
