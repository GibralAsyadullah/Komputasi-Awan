# Setup PC Server (Acuan Pak Iman)

Urutan kerja dari PC Windows sampai panel online. Langkah inti **Tahap 1.1 dan 1.2 tetap
mengikuti materi Pak Iman**; dokumen ini berisi persiapan sebelumnya, penyesuaian untuk
PC kalian (i5 gen 4, 4 core, 8 GB RAM, 128 GB), dan langkah memasang panel (Tahap 2.0).

| Langkah | Di mana | Isi |
|---------|---------|-----|
| 0 | PC | Ganti Windows → Ubuntu Server 24.04, BIOS always-on |
| 1 | Ubuntu Host | **Tahap 1.1 Bagian 1** (LXD + container `hosting-server`) + batasi cache ZFS |
| 2 | Container | **Tahap 1.1 Bagian 2–6** (isolasi, OpenLiteSpeed, MariaDB, Pure-FTPd, ttyd) |
| 3 | Host + browser | **Tahap 1.2** (Cloudflare Tunnel) — bagian 7 (deploy UI) diganti langkah 4 |
| 4 | Container | **Tahap 2.0**: `install-panel.sh` (panel buatan kelompok) |

---

## 0. Ganti Windows dengan Ubuntu Server

1. **Backup** data penting di PC (disk akan dihapus seluruhnya).
2. Unduh **Ubuntu Server 24.04 LTS**, tulis ke flashdisk dengan **Rufus**, boot dari flashdisk.
3. Saat instalasi: *Use an entire disk*, centang **Install OpenSSH server**, buat user admin.
4. Atur **IP tetap** untuk PC di router (DHCP reservation).
5. BIOS: **Restore on AC Power Loss → Power On** (server hidup lagi setelah mati lampu — syarat "Always-On").
6. Cek disk SSD: `lsblk -d -o NAME,ROTA,SIZE` → `ROTA 0` berarti SSD.
7. Dari laptop: `ssh <user>@<ip-pc>`.

LXD adalah **container** (virtualisasi tingkat OS), bukan VM: tidak perlu VT-x dan bebannya kecil.

## 1. Tahap 1.1 Bagian 1 (Ubuntu Host)

Ikuti materi. Penyesuaian untuk PC 128 GB / 8 GB:

| Pengaturan | Materi | Saran PC kalian |
|------------|--------|-----------------|
| Pool ZFS (`size:` di preseed) | 80GiB | **70–80GiB** (SSD 128 GB ≈ 119 GB terpakai) |
| `limits.cpu` | 2 | 2 |
| `limits.memory` | 2GB | **2GB atau 3GB** (RAM 8 GB masih lega) |
| `root size=` | 60GB | **55–60GB** |

Setelah LXD terpasang, **batasi cache ZFS** agar RAM tidak "habis" dipakai cache (1 GB):

```bash
echo "options zfs zfs_arc_max=1073741824" | sudo tee /etc/modprobe.d/zfs.conf
```

```bash
sudo update-initramfs -u && sudo reboot
```

## 2. Tahap 1.1 Bagian 2–6 (di dalam container)

Ikuti materi apa adanya (`lxc exec hosting-server -- bash`). Catat password yang dipakai,
terutama admin MariaDB (Langkah 4.1; acuan `sanpanel_admin`, kelompok kami `catpanel_admin`) — dibutuhkan saat memasang panel.
Skrip `setup-bagian4.sh` menyimpannya di `/root/kredensial-database.txt` (`ADMIN_USER=` / `ADMIN_PASS=`).

Akun contoh `sanutama` dan `u234421` boleh dibuat sesuai materi; `install-panel.sh` akan
mendaftarkannya ke panel secara otomatis.

## 3. Tahap 1.2 (Cloudflare Tunnel)

Ikuti materi **Bagian 8 dan 9**. Untuk **Bagian 7** (deploy UI prototype) tidak perlu menyalin
folder UI manual — langkah 4 di bawah memasang panel kita ke `/var/www/CatPanel`.

Proxy FTP LAN (Langkah 7.3) tetap dijalankan bila ingin uji FileZilla:

```bash
lxc config device add hosting-server ftp-ctrl proxy listen=tcp:0.0.0.0:21 connect=tcp:127.0.0.1:21
```

```bash
lxc config device add hosting-server ftp-pasv proxy listen=tcp:0.0.0.0:30000-30050 connect=tcp:127.0.0.1:30000-30050
```

Rute wildcard `*` di tunnel (Langkah 8.4) membuat setiap subdomain baru dari panel
(`toko.domainanda.my.id`, dst.) langsung bisa diakses tanpa menambah DNS.

## 4. Tahap 2.0 — Pasang panel

Di dalam container:

```bash
lxc exec hosting-server -- bash
```

```bash
apt install -y git && cd /root && git clone https://github.com/GibralAsyadullah/Komputasi-Awan.git
```

```bash
cd /root/Komputasi-Awan && bash server/install-panel.sh panel.domainanda.my.id
```

Skrip membaca admin MariaDB dari `/root/kredensial-database.txt` (bila tidak ada, menanyakan password `catpanel_admin`), lalu:
- membuat user sistem **`catpanel`** dan menjalankan pool PHP panel (`lsphp_panel`) sebagai user itu;
- memasang skrip `catpanel-*` ke `/usr/local/sbin` + izin sudo terbatas (`/etc/sudoers.d/catpanel`);
- membuat database `catpanel_core` + user `catpanel_app`;
- menyalin frontend ke `/var/www/CatPanel` (UI lama dipindah ke `/var/www/CatPanel.bak-*`)
  dan backend ke `/var/www/CatPanel-app` (di luar document root, berisi `.env`);
- menjalankan migrasi dan mendaftarkan akun anggota `hostingusers` yang sudah ada.

Buat akun admin panel (sekali saja):

```bash
runuser -u catpanel -- /usr/local/lsws/lsphp83/bin/php /var/www/CatPanel-app/backend/scripts/create-user.php admin admin
```

Buka **https://panel.domainanda.my.id** (atau dari LAN `http://10.153.204.10:8080`).

**Memperbarui panel** setelah ada kode baru:

```bash
cd /root/Komputasi-Awan && git pull && bash server/install-panel.sh panel.domainanda.my.id
```

## 5. Uji akhir (sesuai Bagian 9 materi + panel)

Dari panel (login admin):
1. **Akun Hosting** → buat akun (mis. `u345001`, paket Starter) → catat password Linux.
2. **Domain** → `toko.domainanda.my.id` → buka dari HP 4G: tampil halaman awal akun,
   "PHP berjalan sebagai user: u345001", "Uji isolasi: AMAN".
3. **Files** → upload `index.html` → refresh website.
4. **Database** → buat `toko` → login phpMyAdmin dengan user `u345001_toko` → hanya DB miliknya terlihat.
5. **Manage FTP** → buat akun → FileZilla ke IP LAN Ubuntu Host port 21.
6. **Service Stack** → keempat service `active`; tombol **Buka Web Terminal** → login `u345001`.
7. **Provisioning Logs** → semua aksi di atas tercatat.

Cek dari terminal container:

```bash
catpanel-service status
```

## Lokasi penting (di container)

| Apa | Lokasi |
|-----|--------|
| Panel (frontend) | `/var/www/CatPanel` |
| Backend + `.env` | `/var/www/CatPanel-app` |
| Website akun | `/home/<akun>/public_html` (log di `/home/<akun>/logs`) |
| Vhost buatan panel | `/usr/local/lsws/conf/vhosts/sp_<domain>/vhconf.conf` |
| Konfigurasi utama OLS | `/usr/local/lsws/conf/httpd_config.conf` (blok `# catpanel-vhost-*`) |
| Daftar akun & vhost panel | `/etc/catpanel/accounts`, `/etc/catpanel/vhosts` |
| Skrip otomasi | `/usr/local/sbin/catpanel-*` |
