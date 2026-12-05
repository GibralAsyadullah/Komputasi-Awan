# CLAUDE.md — Panduan Proyek Mini Hosting Panel

File ini adalah panduan utama untuk anggota tim **dan** untuk Claude Code saat
bekerja di repositori ini. Baca sampai selesai sebelum menulis kode.

---

## 1. Ringkasan Proyek

Final project mata kuliah **Komputasi Awan**: membangun **panel web hosting
sederhana** (mirip cPanel versi mini) yang berjalan di **1 mini PC (4 core)**
dan melayani **2 pelanggan (tenant)**.

Fitur yang harus ada:

| # | Fitur | Penjelasan singkat |
|---|-------|--------------------|
| 1 | **Files** | File manager: lihat, upload, download, rename, hapus, buat folder di direktori website pelanggan |
| 2 | **Domain** | Tambah/hapus domain atau subdomain, otomatis membuat konfigurasi Nginx (virtual host) |
| 3 | **Database** | Buat/hapus database MariaDB + user database milik pelanggan |
| 4 | **Service Stack (service control)** | Lihat status & start/stop/restart layanan milik pelanggan (web, PHP) |
| 5 | **Manage FTP** | Buat/hapus/ganti password akun FTP agar pelanggan bisa memindahkan file dari komputer lokal ke server |
| 6 | **Provisioning Logs** | Riwayat semua aktivitas (siapa, melakukan apa, kapan, berhasil/gagal) |
| 7 | **DNS (otomatis)** | Record DNS dibuat otomatis lewat Cloudflare API saat domain ditambah; admin juga bisa tambah record manual (TXT, MX, dll.) |

Keputusan tim:
- **PHP native** (tanpa framework) dipakai untuk **website pelanggan** dan
  **backend panel**.
- **Tidak ada fitur ganti server** (hanya 1 mini PC).

Tahap saat ini: **backend (REST API) dulu**, frontend menyusul.
Mockup tampilan admin: https://claude.ai/artifact/BVVrBD4L5feRnVv64ygsSz

---

## 2. Arsitektur

```
                Internet / Jaringan Kampus
                           │
               Cloudflare (DNS + Cloudflare Tunnel)
                           │
┌──────────────────── Mini PC (Ubuntu Server 24.04) ────────────────────┐
│                                                                        │
│   Nginx host (reverse proxy, port 80/443)                              │
│     ├── panel.domain.tld   ──► Backend panel (PHP native + PHP-FPM)    │
│     ├── domain-pelanggan-1 ──► container tenant1-web                   │
│     └── domain-pelanggan-2 ──► container tenant2-web                   │
│                                                                        │
│   Backend panel (PHP) ──► Docker Engine API (unix socket, via curl)    │
│        │              ──► MariaDB (DB panel + DB pelanggan)            │
│        │              ──► Pure-FTPd (akun FTP virtual)                 │
│        │              ──► Cloudflare API (record DNS + tunnel)         │
│        └── tulis semua aksi ke tabel provisioning_logs                 │
│                                                                        │
│   ┌──── tenant1 (total 1.5 core, 2 GB) ───┐ ┌── tenant2 (sama) ───────┐│
│   │ tenant1-web : nginx                   │ │ tenant2-web : nginx     ││
│   │ tenant1-php : php-fpm 8.3 (native)    │ │ tenant2-php : php-fpm   ││
│   │ jaringan sendiri: tenant1_net         │ │ tenant2_net             ││
│   │ folder: /srv/tenants/tenant1/public_html │ /srv/tenants/tenant2/...││
│   └───────────────────────────────────────┘ └─────────────────────────┘│
└────────────────────────────────────────────────────────────────────────┘
```

### Alokasi resource (4 core)

| Komponen | CPU | RAM (contoh jika total 8 GB) |
|----------|-----|------------------------------|
| Sistem + Nginx host + backend panel + MariaDB + FTP | ±1 core | ±3 GB |
| Tenant 1 (php 1.25 core/1536 MB + web 0.25 core/512 MB) | 1.5 core | 2 GB |
| Tenant 2 (sama) | 1.5 core | 2 GB |

Batas diterapkan lewat opsi Docker `cpus` dan `mem_limit` (lihat
`infra/docker-compose.yml`). Disk tiap tenant dibatasi kuota (`TENANT_DISK_QUOTA_MB`).

### Kenapa Docker per tenant?
- Isolasi antar pelanggan: file, proses, dan jaringan tidak saling terlihat.
- Batas CPU/RAM mudah diatur → sesuai materi komputasi awan (virtualisasi, multi-tenancy).
- Fitur **Service Control** cukup memanggil start/stop/restart container.
- Tenant gampang dihapus/dibuat ulang saat demo.

---

## 3. Tech Stack

| Bagian | Pilihan |
|--------|---------|
| OS server | Ubuntu Server 24.04 LTS |
| Website pelanggan | **PHP 8.3 native** (php-fpm) + Nginx, di container per tenant |
| Backend panel | **PHP 8.3 native**, tanpa framework (tidak pakai Laravel/CodeIgniter/Slim) |
| Akses database | PDO (`pdo_mysql`) dengan prepared statement |
| Migrasi | File `.sql` berurutan + skrip `backend/scripts/migrate.php` |
| Database | MariaDB 11 (database `panel` + database per tenant berawalan `tenantX_`) |
| Kontainer | Docker Engine, dikontrol lewat **Docker Engine API** (curl ke unix socket) |
| Web server/proxy | Nginx |
| FTP | Pure-FTPd (virtual users, mode FTPS) |
| DNS & akses publik | Cloudflare (DNS + Cloudflare Tunnel), lewat Cloudflare API (curl) |
| Auth | Token acak (`random_bytes`) yang disimpan dalam bentuk hash + `password_hash()` untuk password |
| Composer | Hanya untuk autoload PSR-4 dan PHPUnit (dev). Tidak ada library framework |
| Testing | PHPUnit |
| Gaya kode | PSR-12, `declare(strict_types=1);` di setiap file |

---

## 4. Struktur Folder

```
Komputasi-Awan/
├── CLAUDE.md
├── README.md
├── .env.example                 # contoh variabel lingkungan (JANGAN commit .env)
├── infra/                       # ✅ sudah ada (tahap 1)
│   ├── docker-compose.yml       # MariaDB + 2 tenant (nginx + php-fpm) untuk dev
│   ├── tenant-image/
│   │   ├── Dockerfile           # image PHP native untuk tenant (pdo_mysql, mysqli)
│   │   ├── php-tenant.ini       # open_basedir, disable_functions, batas upload
│   │   └── nginx-site.conf      # vhost default container web tenant
│   ├── mariadb/init/            # buat DB + user tiap tenant saat pertama kali
│   └── dev-tenants/tenantX/public_html/   # contoh website tenant (index.php)
├── backend/                     # ⏳ belum dibuat (panel, PHP native)
│   ├── public/
│   │   └── index.php            # front controller: semua request /api/v1/* masuk sini
│   ├── src/
│   │   ├── bootstrap.php        # autoload, baca .env, error handler → JSON
│   │   ├── Config.php
│   │   ├── Database.php         # koneksi PDO
│   │   ├── Router.php           # router sederhana (method + pola path)
│   │   ├── Http/                # Request.php, Response.php (json)
│   │   ├── Middleware/          # Auth.php (cek token), TenantAccess.php (cek hak tenant)
│   │   ├── Controllers/         # 1 file per fitur: AuthController, TenantController,
│   │   │                        #   FileController, DomainController, DatabaseController,
│   │   │                        #   ServiceController, FtpController, DnsController, LogController
│   │   ├── Services/            # logika bisnis per fitur
│   │   ├── Provisioners/        # SATU-SATUNYA tempat yang menyentuh sistem
│   │   │   ├── Contracts/       # interface: Docker, Nginx, MariaDb, Ftp, Cloudflare, Filesystem
│   │   │   ├── Real/            # implementasi asli (Docker API, nginx, mariadb, pure-ftpd, ...)
│   │   │   ├── DryRun/          # versi palsu untuk laptop (hanya mencatat)
│   │   │   └── ProvisionerFactory.php   # pilih Real / DryRun dari PROVISIONER_MODE
│   │   └── Support/             # Validator.php, ProvisioningLogger.php
│   ├── migrations/              # 001_create_users.sql, 002_create_tenants.sql, ...
│   ├── scripts/migrate.php      # jalankan migrasi yang belum dijalankan
│   ├── templates/nginx/         # template vhost untuk domain tenant
│   ├── tests/                   # PHPUnit
│   └── composer.json
├── scripts/                     # skrip setup server (install docker, nginx, sudoers, dll.)
└── docs/                        # diagram, laporan, dokumentasi API
```

---

## 5. Desain API (v1)

Semua endpoint diawali `/api/v1`, request & response berformat JSON.
Role: `admin` (bisa semua tenant) dan `customer` (hanya tenant miliknya sendiri).
Login → dapat token → kirim di header `Authorization: Bearer <token>`.

| Fitur | Method & Path | Keterangan |
|-------|---------------|-----------|
| Auth | `POST /auth/login` | Kembalikan token |
| | `POST /auth/logout` · `GET /auth/me` | |
| Tenant (admin) | `GET/POST /tenants`, `DELETE /tenants/{id}` | Buat tenant = buat container + folder + kuota |
| Files | `GET /tenants/{id}/files?path=` | List isi folder |
| | `POST /tenants/{id}/files/upload` | Upload (multipart) |
| | `GET /tenants/{id}/files/download?path=` | Download |
| | `POST /tenants/{id}/files/mkdir` · `/rename` | Buat folder / rename |
| | `DELETE /tenants/{id}/files?path=` | Hapus |
| Domain | `GET/POST /tenants/{id}/domains`, `DELETE /domains/{id}` | Tulis vhost Nginx → `nginx -t` → reload → buat CNAME ke tunnel (rollback jika gagal) |
| Database | `GET/POST /tenants/{id}/databases`, `DELETE /databases/{id}` | Buat DB + user + GRANT |
| | `POST /databases/{id}/reset-password` | |
| Service | `GET /tenants/{id}/services` | Status container (running/stopped, CPU, RAM) |
| | `POST /tenants/{id}/services/{name}/{start\|stop\|restart}` | |
| FTP | `GET/POST /tenants/{id}/ftp-accounts`, `DELETE /ftp-accounts/{id}` | |
| | `POST /ftp-accounts/{id}/reset-password` | |
| DNS | `GET/POST /tenants/{id}/dns-records`, `DELETE /dns-records/{id}` | Lewat Cloudflare API; record otomatis dibuat saat domain ditambah |
| Logs | `GET /logs?tenant_id=&action=&status=&page=` | Riwayat aktivitas, ada paginasi |

Format error seragam:
```json
{ "error": { "code": "DOMAIN_EXISTS", "message": "Domain sudah terdaftar" } }
```

---

## 6. Skema Database Panel (awal)

```
users            (id, username, email, password_hash, role [admin|customer],
                  tenant_id NULL, created_at)
api_tokens       (id, user_id, token_hash, expires_at, created_at)
tenants          (id, name, slug, cpu_limit, mem_limit_mb, disk_quota_mb,
                  status, created_at)
domains          (id, tenant_id, name UNIQUE, document_root, ssl_enabled, created_at)
tenant_databases (id, tenant_id, db_name UNIQUE, db_user, created_at)
ftp_accounts     (id, tenant_id, username UNIQUE, home_dir, created_at)
dns_records      (id, tenant_id, domain_id NULL, cf_record_id, type, name, content,
                  ttl, proxied, source [auto|manual], created_at)
provisioning_logs(id, user_id, tenant_id, action, target, status
                  [pending|success|failed], message, created_at)
migrations       (id, filename UNIQUE, applied_at)   -- dicatat oleh migrate.php
```

**Setiap** aksi provisioning wajib membuat baris di `provisioning_logs`:
status `pending` di awal → diubah ke `success`/`failed` di akhir (beserta pesan error).

---

## 7. Aturan Keamanan (WAJIB)

Panel ini menjalankan perintah sistem, jadi kesalahan kecil = server bisa diambil alih.

1. **Dilarang** memakai `exec`, `shell_exec`, `system`, `passthru`, `popen`,
   backtick (`` `...` ``), atau menyusun perintah shell dari string input user.
   Satu-satunya cara menjalankan program: `proc_open([...array argumen...])`
   (tanpa shell), dan **hanya** di dalam `src/Provisioners/Real/`.
2. **Validasi semua input** dengan regex whitelist sebelum menyentuh sistem
   (taruh di `Support/Validator.php`):
   - domain: `^(?=.{1,253}$)([a-z0-9-]{1,63}\.)+[a-z]{2,63}$`
   - nama DB / user DB / user FTP: `^[a-z][a-z0-9_]{2,31}$`
   - tipe record DNS: hanya `A`, `AAAA`, `CNAME`, `TXT`, `MX`
3. **File manager — cegah path traversal**: gabungkan path dengan root tenant,
   lalu `realpath()` dan pastikan hasilnya diawali `root tenant + '/'`
   (`str_starts_with`). Untuk file baru, cek `realpath()` folder induknya.
   Tolak symlink yang keluar dari root.
4. **Otorisasi**: customer hanya boleh mengakses `tenant_id` miliknya. Cek di
   middleware `TenantAccess`, bukan manual di tiap controller.
5. **SQL**: selalu PDO prepared statement dengan
   `PDO::ATTR_EMULATE_PREPARES => false`. Nama database/user (identifier) tidak
   bisa di-bind → validasi regex dulu, lalu bungkus backtick.
6. Rahasia (password root MariaDB, token Cloudflare) hanya di `.env`, **jangan di-commit**.
7. Backend tidak dijalankan sebagai root. Akses yang butuh hak tinggi (reload
   nginx, dsb.) lewat skrip khusus di `scripts/` yang diizinkan di `sudoers`
   (perintah tertentu saja).
8. Akses ke `/var/run/docker.sock` setara root: hanya user backend yang boleh,
   dan socket **tidak pernah** di-mount ke container tenant.
9. Password user panel pakai `password_hash()`/`password_verify()`. Password DB/FTP
   dibuat acak (`random_bytes`), ditampilkan sekali, tidak disimpan plaintext.
   Token login disimpan dalam bentuk hash (`hash('sha256', $token)`).
10. Gunakan FTPS (FTP over TLS), bukan FTP polos, saat di server asli.
11. Token Cloudflare API dengan izin minimal (Zone:DNS:Edit untuk zona yang dipakai
    + Cloudflare Tunnel:Edit). Customer hanya boleh mengubah record di domain miliknya.
12. Semua output HTML wajib `htmlspecialchars()`. Response API selalu
    `json_encode` dengan header `Content-Type: application/json`. Batasi CORS
    ke origin frontend saja.
13. PHP milik tenant dibatasi `open_basedir` dan `disable_functions`
    (`infra/tenant-image/php-tenant.ini`). Jangan dilonggarkan.

---

## 8. Mode Development (laptop) vs Production (mini PC)

Variabel `PROVISIONER_MODE` di `.env`:

- `dryrun` — default untuk laptop. Semua provisioner hanya **mencatat** apa yang
  akan dilakukan (dan menulis ke `provisioning_logs`), tanpa menyentuh
  Docker/Nginx/FTP/Cloudflare. Anggota tim di Windows/Mac tetap bisa mengembangkan API.
- `docker` — dipakai di mini PC / VM Linux. Aksi benar-benar dijalankan.

Kode di `Controllers/` dan `Services/` **tidak boleh** tahu mode mana yang
aktif; hanya memanggil interface di `Provisioners/Contracts/` yang didapat dari
`ProvisionerFactory`.

---

## 9. Perintah Umum

```bash
# Setup pertama kali (dari root repo)
cp .env.example .env               # lalu isi semua password

# Tahap 1: jalankan MariaDB + 2 tenant PHP native
docker compose --env-file .env -f infra/docker-compose.yml up -d --build
#   tenant1 → http://localhost:8081   tenant2 → http://localhost:8082
docker compose --env-file .env -f infra/docker-compose.yml ps     # cek status
docker compose --env-file .env -f infra/docker-compose.yml down   # matikan
docker compose --env-file .env -f infra/docker-compose.yml down -v  # matikan + hapus data DB

# Backend panel (setelah folder backend/ dibuat)
cd backend
composer install
php scripts/migrate.php
php -S localhost:8000 -t public    # API di http://localhost:8000/api/v1
vendor/bin/phpunit                 # test
find src public -name '*.php' -exec php -l {} \;   # cek sintaks
```

Catatan: file `infra/mariadb/init/` hanya dijalankan saat volume MariaDB masih
kosong. Jika password di `.env` diubah, jalankan `down -v` lalu `up` lagi.

---

## 10. Alur Kerja Git (tim)

- Branch `main` selalu bisa dijalankan. **Jangan push langsung ke `main`.**
- Buat branch per fitur: `feat/<fitur>` (mis. `feat/domain`, `feat/ftp`),
  perbaikan: `fix/<topik>`, dokumentasi: `docs/<topik>`.
- Gabung lewat Pull Request, minimal 1 anggota lain mereview.
- Format pesan commit (Conventional Commits):
  `feat(domain): tambah endpoint create domain`,
  `fix(files): cegah path traversal`, `docs: update CLAUDE.md`.
- Setiap PR yang menambah endpoint harus menyertakan test di `backend/tests/`.
- Perubahan skema database **wajib** lewat file migrasi baru di
  `backend/migrations/` (jangan ubah file migrasi yang sudah di-merge).

### Pembagian modul (isi sesuai kelompok)

| Modul | Penanggung jawab |
|-------|------------------|
| Auth, Tenant, Provisioning Logs, Router/kerangka, integrasi (admin) | _(nama)_ |
| Files | _(nama)_ |
| Domain (Nginx) | _(nama)_ |
| Database (MariaDB) | _(nama)_ |
| Service Control (Docker) | _(nama)_ |
| FTP | _(nama)_ |
| DNS (Cloudflare) | _(nama)_ |
| Infra server (mini PC, jaringan, tunnel) | _(nama)_ |

---

## 11. Roadmap

1. **Minggu 1 — Fondasi**
   - ✅ Tahap 1: lingkungan 2 tenant PHP native + MariaDB (`infra/`).
   - Lakukan tiap fitur **secara manual** sekali dan catat perintahnya
     (vhost Nginx, buat DB, akun FTP, start/stop container, record DNS).
   - Kerangka backend: front controller, router, PDO, migrasi, login token,
     tabel `users`, `api_tokens`, `tenants`, `provisioning_logs`, provisioner `DryRun`.
2. **Minggu 2 — Fitur inti**: Files, Domain, Database (mode dryrun + test).
3. **Minggu 3 — Fitur lanjutan**: Service Control, FTP, DNS (dryrun), filter & paginasi Logs.
4. **Minggu 4 — Server asli**: install Ubuntu di mini PC, Docker, Nginx,
   Pure-FTPd, Cloudflare Tunnel, provisioner mode `docker` + DNS Cloudflare,
   uji dengan 2 tenant, batas CPU/RAM.
5. **Minggu 5 — Frontend & demo**: dashboard (PHP native + HTML/CSS/JS), SSL,
   laporan & presentasi.

---

## 12. Catatan untuk Claude Code

- Jawab & tulis komentar/dokumentasi dalam **Bahasa Indonesia**; nama variabel,
  fungsi, class, dan endpoint dalam **bahasa Inggris**.
- **PHP native**: jangan menambahkan framework atau library pihak ketiga selain
  PHPUnit. Composer hanya untuk autoload PSR-4.
- Setiap file PHP diawali `declare(strict_types=1);`, ikuti PSR-12.
- Patuhi struktur folder di bagian 4 dan aturan keamanan di bagian 7 tanpa pengecualian.
- Logika yang menyentuh sistem hanya di `backend/src/Provisioners/Real/`, dan
  setiap provisioner baru harus punya pasangan di `Provisioners/DryRun/`.
- Setiap aksi provisioning baru harus menulis ke `provisioning_logs`.
- Tambahkan/ubah test saat menambah endpoint; jalankan `vendor/bin/phpunit` dan
  `php -l` sebelum selesai.
- Jangan commit `.env`, file kunci, atau kredensial apa pun.
- Jika ada keputusan arsitektur baru, perbarui file ini.
