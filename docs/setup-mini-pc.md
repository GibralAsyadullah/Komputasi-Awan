# Setup Mini PC (Linux murni)

Panduan menyiapkan mini PC (Intel i5 gen 4, 4 thread) menjadi server MiniHost.
Semua layanan dipasang langsung di Ubuntu, tanpa Docker.

## 1. Instal Ubuntu Server 24.04 LTS

1. Unduh ISO **Ubuntu Server 24.04 LTS**, tulis ke flashdisk (Rufus / balenaEtcher).
2. Saat instalasi:
   - Pilih **Ubuntu Server (minimized)** boleh, atau standar.
   - **Partisi**: sebaiknya buat partisi **`/home` terpisah** (ext4). Di sinilah
     website pelanggan disimpan, dan kuota disk lebih mudah diaktifkan.
     Contoh disk 256 GB: `/` 40 GB, swap 4 GB, `/home` sisanya.
   - Centang **Install OpenSSH server**.
   - Buat user admin (mis. `admin`). Jangan pakai nama `tenant…` atau `panel`.
3. Setelah boot, atur **IP statis** di router (DHCP reservation) supaya IP mini PC tidak berubah.
4. Dari laptop: `ssh admin@<ip-mini-pc>`.

## 2. Jalankan skrip setup

```bash
sudo apt update && sudo apt install -y git
git clone https://github.com/GibralAsyadullah/Komputasi-Awan.git
cd Komputasi-Awan
sudo bash server/setup-server.sh panel.domainkita.com
```

Skrip ini (aman dijalankan ulang) akan:
- memasang Nginx, PHP 8.3-FPM, MariaDB, Pure-FTPd, ACL, quota, ufw, Composer;
- membuat user sistem `panel` untuk backend dan vhost Nginx panel;
- memasang skrip `minihost-*` ke `/usr/local/sbin` dan izin `sudo` terbatas untuk user `panel`;
- membuat database `panel`, user MariaDB `panel` dan `panel_admin`
  (password acak di `/etc/minihost/secrets.env`);
- mengatur Pure-FTPd: akun virtual, chroot, **wajib TLS**, port pasif 30000–30049;
- menyalakan firewall (SSH, 80, 443, 21, 30000–30049).

## 2b. Pasang panel (backend + frontend)

```bash
sudo bash server/deploy-panel.sh
```

```bash
sudo -u panel php /opt/minihost/backend/scripts/create-user.php admin admin
```

Buka `http://<ip-mini-pc>/` dari laptop di jaringan yang sama, lalu login.
Konfigurasi panel ada di `/opt/minihost/.env` (mode `live`, password DB sudah terisi).
Setiap ada kode baru: `git pull` lalu jalankan `deploy-panel.sh` lagi (migrasi ikut jalan).

## 3. Aktifkan kuota disk (sekali saja)

Tanpa langkah ini tenant tetap jalan, hanya batas disk yang belum berlaku.

```bash
sudo nano /etc/fstab
# tambahkan ",usrquota" pada opsi baris /home, contoh:
# UUID=xxxx  /home  ext4  defaults,usrquota  0  2
```

```bash
sudo mount -o remount /home
```

```bash
sudo quotacheck -cum /home && sudo quotaon -v /home
```

Jika `/home` tidak dipisah, lakukan hal yang sama pada baris `/`.

## 4. Membuat tenant dan domain (manual, untuk uji)

```bash
sudo minihost-tenant-create tenant1            # default 150% CPU (1.5 thread), 2048 MB RAM, 10 GB disk
sudo minihost-tenant-create tenant2 150 2048 10240
sudo minihost-domain-add tenant1 tokokopi.test
sudo minihost-domain-add tenant1 blog.tokokopi.test blog
```

Uji dari mini PC: `curl -H "Host: tokokopi.test" http://127.0.0.1/`

Uji dari laptop: tambahkan ke file hosts laptop
(`C:\Windows\System32\drivers\etc\hosts` atau `/etc/hosts`):

```
192.168.1.50  tokokopi.test blog.tokokopi.test
```

Lalu buka http://tokokopi.test. Halaman awal menampilkan versi PHP, user Linux yang
menjalankan PHP, dan hasil uji isolasi.

## 5. Service control dan FTP

```bash
sudo minihost-service tenant1 status           # start | stop | restart | status
```

```bash
echo 'PasswordKuat123' | sudo minihost-ftp add tenant1_upload tenant1
```

Di FileZilla: Host `192.168.1.50`, Port `21`, Protokol **FTP**, Enkripsi
**Require explicit FTP over TLS**, user `tenant1_upload`. Sertifikatnya buatan sendiri,
jadi terima peringatan sertifikat saat pertama kali terhubung.

> FTP **tidak bisa** lewat Cloudflare Tunnel (Tunnel hanya untuk HTTP/HTTPS).
> FTP dipakai lewat jaringan lokal (LAN), port forward di router, atau VPN (Tailscale).

## 5b. Domain publik dengan Cloudflare Tunnel + DNS otomatis

Tanpa IP publik, website tenant tetap bisa diakses dari internet lewat Cloudflare Tunnel.

1. Daftarkan domain (mis. `minihost.my.id`) di Cloudflare (paket gratis) dan arahkan
   nameserver domain ke Cloudflare.
2. Di mini PC, pasang `cloudflared` (lihat dokumentasi Cloudflare), lalu:

```bash
cloudflared tunnel login
```

```bash
cloudflared tunnel create minihost
```

3. Buat `/etc/cloudflared/config.yml`. Satu aturan "tangkap semua" cukup, karena Nginx
   yang memilih website berdasarkan nama domain:

```yaml
tunnel: <ID-TUNNEL>
credentials-file: /root/.cloudflared/<ID-TUNNEL>.json
ingress:
  - service: http://localhost:80
```

```bash
sudo cloudflared service install
```

4. Buat **API Token** di Cloudflare (My Profile → API Tokens) dengan izin
   `Zone → DNS → Edit` untuk zona Anda saja.
5. Isi di `/opt/minihost/.env`:

```
CF_API_TOKEN=<token>
CF_ZONE_ID=<zone id, terlihat di halaman Overview domain>
CF_ZONE_NAME=minihost.my.id
CF_TUNNEL_ID=<ID-TUNNEL>
```

Sekarang setiap domain yang ditambahkan di panel (mis. `tokokopi.minihost.my.id`)
otomatis mendapat record CNAME ke tunnel dan langsung bisa diakses dari internet.
Panel sendiri bisa dibuat publik dengan menambahkan domain panel di DNS Cloudflare
(CNAME ke `<ID-TUNNEL>.cfargotunnel.com`). Untuk keamanan, sebaiknya panel cukup diakses dari LAN.

## 6. Pembagian resource (i5 gen 4, 4 thread)

| Komponen | CPU | Keterangan |
|----------|-----|------------|
| Sistem, Nginx, MariaDB, Pure-FTPd, panel | ±1 thread | tidak dibatasi |
| PHP tenant1 | `CPUQuota=150%` | `php-fpm-tenant@tenant1` |
| PHP tenant2 | `CPUQuota=150%` | `php-fpm-tenant@tenant2` |

RAM per tenant (`MemoryMax`) diatur saat membuat tenant. Sesuaikan dengan RAM mini PC.
Contoh 8 GB: 2 GB per tenant, sisanya untuk sistem dan MariaDB.
Nilai default ada di `/etc/minihost/minihost.conf`.

## 7. Latihan di laptop sebelum mini PC datang

Pakai VM Ubuntu 24.04, misalnya dengan **Multipass** (Windows/Mac/Linux):

```bash
multipass launch 24.04 --name minihost --cpus 4 --memory 4G --disk 20G
```

```bash
multipass shell minihost
```

Di dalam VM, jalankan langkah 2 dan 4. VirtualBox + ISO Ubuntu Server juga bisa.

## 8. Lokasi penting

| Apa | Lokasi |
|-----|--------|
| Website tenant | `/home/<slug>/public_html` |
| Log PHP tenant | `/home/<slug>/logs/php_error.log` |
| Config PHP-FPM tenant | `/etc/php/8.3/fpm/tenants/<slug>.conf` |
| Batas CPU/RAM tenant | `/etc/systemd/system/php-fpm-tenant@<slug>.service.d/limits.conf` |
| Vhost domain | `/etc/nginx/sites-available/minihost-<domain>.conf` |
| Daftar tenant | `/etc/minihost/tenants/` |
| Password DB panel | `/etc/minihost/secrets.env` |
| Kode panel | `/opt/minihost/backend`, `/opt/minihost/frontend` |
| Konfigurasi panel | `/opt/minihost/.env` |
| Skrip provisioning | `/usr/local/sbin/minihost-*` |
