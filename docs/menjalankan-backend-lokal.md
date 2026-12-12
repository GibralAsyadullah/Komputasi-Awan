# Menjalankan Backend + Panel di Komputer Lokal

Backend panel bisa dijalankan di laptop (Windows, Mac, atau Linux) dalam mode
**`dryrun`**: semua aksi ke server (membuat tenant, start/stop service, dll.) hanya
**dicatat** di provisioning log, tidak benar-benar dijalankan. Aman untuk belajar
dan mengembangkan API.

Yang dibutuhkan:
- **PHP 8.2 atau lebih baru** dengan ekstensi `pdo_mysql` dan `mbstring`
- **MariaDB atau MySQL**
- (opsional) **Composer**, hanya untuk menjalankan test PHPUnit

---

## 1. Pasang PHP + MariaDB

### Windows — pilih salah satu

**XAMPP** (paling umum di kampus)
1. Unduh XAMPP versi **PHP 8.2+** dari apachefriends.org, instal ke `C:\xampp`.
2. Buka **XAMPP Control Panel** → klik **Start** pada **MySQL** (Apache tidak perlu).
3. Tambahkan `C:\xampp\php` ke **PATH** Windows supaya perintah `php` dikenali:
   Start → "Edit the system environment variables" → Environment Variables →
   Path → New → `C:\xampp\php` → OK. Tutup lalu buka lagi terminal.
4. Cek di PowerShell: `php -v` dan `php -m` (harus ada `pdo_mysql` dan `mbstring`).

**Laragon** (lebih ringan)
1. Instal Laragon Full, klik **Start All**.
2. Klik kanan Laragon → Tools → Path → **Add Laragon to Path**.
3. Cek: `php -v`.

### macOS

```bash
brew install php mariadb
```

```bash
brew services start mariadb
```

### Linux (Ubuntu/Debian)

```bash
sudo apt install php8.3-cli php8.3-mysql php8.3-mbstring mariadb-server
```

---

## 2. Buat database dan user

Buka konsol MariaDB:
- **XAMPP**: XAMPP Control Panel → **Shell** → ketik `mysql -u root`
  (atau pakai phpMyAdmin → tab SQL).
- **Laragon**: tombol **Database** / **Terminal** → `mysql -u root`
- **Mac/Linux**: `sudo mariadb`

Jalankan SQL ini (boleh ganti passwordnya):

```sql
CREATE DATABASE panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'panel'@'localhost' IDENTIFIED BY 'panel12345';
GRANT ALL PRIVILEGES ON panel.* TO 'panel'@'localhost';
FLUSH PRIVILEGES;
```

---

## 3. Ambil kode dan buat file `.env`

```bash
git clone https://github.com/GibralAsyadullah/Komputasi-Awan.git
cd Komputasi-Awan
```

Salin `.env.example` menjadi `.env` **di folder root repo** (bukan di dalam `backend/`):
- Windows PowerShell: `Copy-Item .env.example .env`
- Mac/Linux: `cp .env.example .env`

Buka `.env` lalu ubah:

```
PROVISIONER_MODE=dryrun
DB_HOST=127.0.0.1
DB_NAME=panel
DB_USER=panel
DB_PASS=panel12345
```

---

## 4. Siapkan tabel dan user admin

```bash
cd backend
php scripts/migrate.php
php scripts/create-user.php admin admin
```

`create-user.php` akan menanyakan password admin (minimal 8 karakter).

---

## 5. Jalankan API

```bash
php -S localhost:8000 -t public public/index.php
```

Biarkan terminal ini terbuka. Cek di browser: http://localhost:8000/api/v1/health

Hasil yang benar:

```json
{"status":"ok","database":"ok","provisioner_mode":"dryrun","time":"..."}
```

Matikan server dengan `Ctrl + C`.

---

## 6. Mencoba endpoint

### Cara termudah: VS Code + REST Client
1. Pasang extension **REST Client** (Huachao Mao) di VS Code.
2. Buka file `backend/requests.http`.
3. Klik **Send Request** di atas tiap request, urut dari atas (login dulu).
   Token dari login otomatis dipakai request berikutnya.

### Postman / Thunder Client
- `POST http://localhost:8000/api/v1/auth/login`, body JSON
  `{"username":"admin","password":"..."}` → salin `token`.
- Request lain: tab Authorization → **Bearer Token** → tempel token.

### curl (Git Bash / Mac / Linux)

```bash
curl -X POST http://localhost:8000/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"PASSWORD_ADMIN"}'
```

```bash
curl http://localhost:8000/api/v1/tenants -H "Authorization: Bearer TOKEN_DARI_LOGIN"
```

Di PowerShell pakai `curl.exe` (bukan `curl`), atau lebih mudah pakai REST Client/Postman.

---

## 7. Membuka panel (frontend) di browser

Buka **terminal kedua** (terminal pertama tetap menjalankan API), dari folder root repo:

```bash
php -S localhost:5500 -t frontend
```

Lalu buka **http://localhost:5500** → login dengan akun admin. Semua menu (Akun Hosting, Files,
Domain, DNS, Database, Service Stack, Manage FTP, Provisioning Logs) bisa diklik.
Di laptop tidak perlu OpenLiteSpeed, LXD, maupun `sanpanel_admin`: mode dryrun hanya mencatat aksi.

Pastikan `.env` berisi:

```
CORS_ORIGIN=http://localhost:5500,http://127.0.0.1:5500
```

Jika muncul "Tidak bisa menghubungi API", cek terminal API masih jalan dan isi `CORS_ORIGIN`.

Di mode dryrun, file website tenant disimpan di `backend/storage/dryrun-tenants/<slug>/public_html`,
jadi menu **Files** bisa dicoba sungguhan. Aksi lain (domain, database, FTP, DNS, service)
hanya dicatat di Provisioning Logs.

Untuk mencoba sebagai **customer**: buat akun hosting `u234421` di menu Akun Hosting, lalu
`php scripts/create-user.php budi customer u234421` dan login sebagai `budi`.

Coba juga batas paket: akun paket **Starter** hanya boleh 1 domain, 2 database, dan 1 FTP.
Penambahan berikutnya ditolak dengan pesan "Batas paket tercapai" sampai paketnya dinaikkan.

## Setelah `git pull`

Selalu jalankan migrasi lagi (tabel/kolom baru tidak dibuat otomatis, mis. `009_hosting_plans.sql`):

```bash
cd backend
php scripts/migrate.php
```

Lalu bandingkan `.env` dengan `.env.example`; tambahkan variabel baru jika ada.

## 8. Menjalankan test (opsional)

```bash
cd backend
composer install
vendor/bin/phpunit
```

---

## Masalah yang sering terjadi

| Gejala | Penyebab & solusi |
|--------|-------------------|
| `'php' is not recognized` | Folder PHP belum masuk PATH (langkah 1), buka ulang terminal |
| `could not find driver` | Ekstensi `pdo_mysql` mati. Buka `php.ini` (lihat `php --ini`), hapus `;` di depan `extension=pdo_mysql` |
| `Access denied for user 'panel'` | Password di `.env` tidak sama dengan SQL langkah 2 |
| `Connection refused` / `No such file` | MariaDB/MySQL belum di-Start |
| `Unknown database 'panel'` | Langkah 2 belum dijalankan |
| `health` → `"database":"error"` | Cek isi `.env` (harus di root repo) dan MariaDB menyala |
| Port 8000 dipakai | Ganti port: `php -S localhost:8080 -t public public/index.php` |
