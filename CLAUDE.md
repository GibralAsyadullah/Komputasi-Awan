# CLAUDE.md — Panduan Proyek Mini Hosting Panel

File ini adalah panduan utama untuk anggota tim **dan** untuk Claude Code saat
bekerja di repositori ini. Baca sampai selesai sebelum menulis kode.

---

## 1. Ringkasan Proyek

Final project mata kuliah **Komputasi Awan**: membangun **panel web hosting
sederhana** (mirip cPanel versi mini) yang berjalan di **1 mini PC
(Intel i5 gen 4, 4 thread)** dan melayani **2 pelanggan (tenant)**.

Fitur yang harus ada:

| # | Fitur | Penjelasan singkat |
|---|-------|--------------------|
| 1 | **Files** | File manager: lihat, upload, download, rename, hapus, buat folder di direktori website pelanggan |
| 2 | **Domain** | Tambah/hapus domain atau subdomain, otomatis membuat konfigurasi Nginx (virtual host) |
| 3 | **Database** | Buat/hapus database MariaDB + user database milik pelanggan |
| 4 | **Service Stack (service control)** | Lihat status & start/stop/restart PHP-FPM milik pelanggan |
| 5 | **Manage FTP** | Buat/hapus/ganti password akun FTP agar pelanggan bisa memindahkan file dari komputer lokal ke server |
| 6 | **Provisioning Logs** | Riwayat semua aktivitas (siapa, melakukan apa, kapan, berhasil/gagal) |
| 7 | **DNS (otomatis)** | Record DNS dibuat otomatis lewat Cloudflare API saat domain ditambah; admin juga bisa tambah record manual (TXT, MX, dll.) |

Keputusan tim:
- **Linux murni, tanpa Docker.** Semua layanan dipasang langsung di Ubuntu
  (alasan: CPU hanya 4 thread, jadi hemat resource dan mirip hosting sungguhan).
- **PHP native** (tanpa framework) untuk **website pelanggan** dan **backend panel**.
- **Tidak ada fitur ganti server** (hanya 1 mini PC).

Tahap saat ini: **backend (REST API) dulu**, frontend menyusul.
Mockup tampilan admin: https://claude.ai/artifact/BVVrBD4L5feRnVv64ygsSz

---

## 2. Arsitektur

```
                Internet / Jaringan Kampus
                           │
     Cloudflare (DNS + Tunnel, HTTP/HTTPS)      LAN / port forward (FTP)
                           │                              │
┌──────────── Mini PC: Ubuntu Server 24.04 (i5 gen 4, 4 thread) ────────────┐
│                                                                           │
│  Nginx (port 80/443)                                                      │
│    ├── panel.domain  ──► PHP-FPM pool "panel" (user panel) → backend PHP  │
│    ├── tokokopi.test ──► php-fpm-tenant@tenant1 (user tenant1)            │
│    └── studiolensa…  ──► php-fpm-tenant@tenant2 (user tenant2)            │
│                                                                           │
│  Backend panel (user "panel")                                             │
│    ├── sudo -n /usr/local/sbin/minihost-*  → user Linux, vhost, PHP-FPM,  │
│    │                                         systemctl, akun FTP          │
│    ├── PDO → MariaDB (DB panel + DB tenant, user panel_admin)             │
│    ├── fungsi file PHP → /home/<slug>/public_html (lewat ACL)             │
│    ├── curl → Cloudflare API (DNS)                                        │
│    └── catat semua aksi ke tabel provisioning_logs                        │
│                                                                           │
│  Pure-FTPd (akun virtual, chroot ke public_html, wajib TLS)               │
│                                                                           │
│  /home/tenant1  (user tenant1, 750)     /home/tenant2  (user tenant2, 750)│
│    public_html/ logs/ tmp/ sessions/      public_html/ logs/ tmp/ ...     │
└───────────────────────────────────────────────────────────────────────────┘
```

### Cara memisahkan pelanggan (isolasi)

| Kebutuhan | Cara di Linux murni |
|---|---|
| Pemisahan file | 1 **user Linux** per tenant, home `/home/<slug>` mode 750 (owner tenant, group www-data) |
| PHP | 1 **instance PHP-FPM** per tenant (`php-fpm-tenant@<slug>.service`), berjalan sebagai user tenant, `open_basedir` + `disable_functions` |
| Batas CPU/RAM | **systemd/cgroups**: `CPUQuota=150%`, `MemoryMax=2048M` di drop-in service tenant |
| Batas disk | **quota** Linux (`setquota`) pada partisi `/home` |
| Akses panel ke file tenant | **ACL** (`setfacl`): user `panel` boleh baca/tulis `public_html` |
| FTP | Akun virtual Pure-FTPd dipetakan ke UID tenant, chroot ke folder tenant |
| Database | User MariaDB per tenant, hanya punya hak di database miliknya |

### Alokasi resource (4 thread)

| Komponen | CPU | RAM (contoh total 8 GB) |
|----------|-----|-------------------------|
| Sistem + Nginx + MariaDB + Pure-FTPd + panel | ±1 thread (tidak dibatasi) | ±3–4 GB |
| PHP tenant1 | `CPUQuota=150%` | 2 GB |
| PHP tenant2 | `CPUQuota=150%` | 2 GB |

Catatan: batas di atas berlaku untuk proses PHP tenant. Nginx dan MariaDB dipakai
bersama dan tidak dibatasi per tenant.

---

## 3. Tech Stack

| Bagian | Pilihan |
|--------|---------|
| OS server | Ubuntu Server 24.04 LTS (langsung di mini PC, tanpa Docker) |
| Website pelanggan | **PHP 8.3 native** (PHP-FPM per tenant) + Nginx |
| Backend panel | **PHP 8.3 native** (minimal 8.2 di laptop), tanpa framework (tidak pakai Laravel/CodeIgniter/Slim) |
| Akses database | PDO (`pdo_mysql`) dengan prepared statement |
| Migrasi | File `.sql` berurutan + skrip `backend/scripts/migrate.php` |
| Database | MariaDB 10.11 dari repo Ubuntu (database `panel` + database tenant berawalan `<slug>_`) |
| Provisioning sistem | Skrip bash `server/sbin/minihost-*`, dipanggil backend lewat `sudo` terbatas |
| Isolasi & batas | User Linux, ACL, systemd (cgroups), quota |
| Web server | Nginx |
| FTP | Pure-FTPd (akun virtual PureDB, FTPS wajib) |
| DNS & akses publik | Cloudflare (DNS + Cloudflare Tunnel), lewat Cloudflare API (curl) |
| Auth | Token acak (`random_bytes`) yang disimpan dalam bentuk hash + `password_hash()` untuk password |
| Autoload | Autoloader sendiri di `backend/src/bootstrap.php` (`App\` → `src/`). Composer hanya untuk PHPUnit (dev) |
| Testing | PHPUnit (backend), uji manual skrip di VM Ubuntu |
| Gaya kode | PHP: PSR-12 + `declare(strict_types=1);`. Bash: `set -euo pipefail` |

---

## 4. Struktur Folder

```
Komputasi-Awan/
├── CLAUDE.md
├── README.md
├── .env.example                 # contoh konfigurasi backend (JANGAN commit .env)
├── docs/
│   ├── setup-mini-pc.md         # ✅ panduan instal Ubuntu + setup server
│   └── menjalankan-backend-lokal.md  # ✅ panduan jalan backend + frontend di laptop (dryrun)
├── server/                      # ✅ teruji di Ubuntu 24.04 (mode live)
│   ├── setup-server.sh          # setup awal mini PC (sekali, idempotent)
│   ├── deploy-panel.sh          # pasang/perbarui backend+frontend ke /opt/minihost
│   ├── lib/common.sh            # validasi input & fungsi bersama skrip
│   ├── sbin/                    # dipasang ke /usr/local/sbin, dipanggil panel via sudo
│   │   ├── minihost-tenant-create   <slug> [cpu%] [ram_mb] [disk_mb]
│   │   ├── minihost-tenant-delete   <slug> --yes
│   │   ├── minihost-service         <slug> start|stop|restart|status
│   │   ├── minihost-domain-add      <slug> <domain> [folder]
│   │   ├── minihost-domain-remove   <slug> <domain>
│   │   └── minihost-ftp             add|passwd|del <ftpuser> <slug> [folder]  (password via stdin)
│   ├── templates/               # php-fpm-tenant.conf, nginx-vhost.conf, index.php
│   └── systemd/php-fpm-tenant@.service
├── frontend/                    # ✅ panel web: HTML + CSS + JavaScript murni (tanpa framework)
│   ├── index.html               # satu halaman, Content-Security-Policy ketat
│   └── assets/                  # app.css, app.js (login, dashboard, semua menu fitur)
└── backend/                     # ✅ REST API semua fitur
    ├── public/index.php         # front controller: semua request /api/v1/* masuk sini
    ├── src/
    │   ├── bootstrap.php        # autoload, baca .env, warning → exception
    │   ├── routes.php           # DAFTAR ENDPOINT — tambah route fitur baru di sini
    │   ├── Config.php           # baca .env
    │   ├── Database.php         # koneksi PDO
    │   ├── Router.php           # method + pola path, opsi auth/role/tenant
    │   ├── Http/                # Request, Response (json), HttpException
    │   ├── Middleware/          # Auth (cek token), TenantAccess (cek hak tenant)
    │   ├── Controllers/         # Health, Server, Auth, Tenant, File, Domain, Dns,
    │   │                        #   Database, Service, Ftp, Log
    │   ├── Services/            # logika bisnis + provisioning log per fitur
    │   ├── Provisioners/        # SATU-SATUNYA tempat yang menyentuh sistem
    │   │   ├── Contracts/       # interface per fitur (TenantProvisioner, ServiceProvisioner, ...)
    │   │   ├── Live/            # implementasi asli (sudo minihost-*, PDO admin, curl)
    │   │   ├── DryRun/          # versi palsu untuk laptop (status disimpan di storage/)
    │   │   ├── TenantFilesystem.php     # file manager dengan cek realpath (anti path traversal)
    │   │   ├── CommandRunner.php        # proc_open([...]) + stdin, satu-satunya pemanggil program
    │   │   └── ProvisionerFactory.php   # pilih Live / DryRun dari PROVISIONER_MODE
    │   └── Support/             # Validator, ProvisioningLogger
    ├── migrations/              # 001_create_tenants.sql ... 008_create_dns_records.sql
    ├── scripts/                 # migrate.php, create-user.php
    ├── storage/                 # file sementara (tidak di-commit)
    ├── tests/                   # PHPUnit
    ├── requests.http            # contoh request (VS Code REST Client)
    └── composer.json            # hanya PHPUnit
```

Di server, `deploy-panel.sh` menyalin kode ke `/opt/minihost/backend` dan
`/opt/minihost/frontend` (milik user `panel`); konfigurasi di `/opt/minihost/.env`.
Nginx menyajikan frontend dan meneruskan `/api/` ke backend di domain yang sama.

---

## 5. Desain API (v1)

Semua endpoint diawali `/api/v1`, request & response berformat JSON.
Role: `admin` (bisa semua tenant) dan `customer` (hanya tenant miliknya sendiri).
Login → dapat token → kirim di header `Authorization: Bearer <token>`.

Semua endpoint fitur berada di bawah tenant: `{t}` = `/tenants/{id}`, dan `{item}` adalah
id data milik tenant itu (dicek di service: `WHERE id = ? AND tenant_id = ?`).

| Fitur | Method & Path | Di belakangnya |
|-------|---------------|----------------|
| Health | `GET /health` (publik), `GET /server` (admin) | cek DB; info CPU/RAM/disk untuk dashboard |
| Auth | `POST /auth/login`, `POST /auth/logout`, `GET /auth/me` | tabel `users`, `api_tokens` |
| Tenant | `GET /tenants`, `GET {t}`, `POST /tenants` (admin), `DELETE {t}` (admin) | `minihost-tenant-create` / `-delete` (+ hapus DB & DNS tenant) |
| Files | `GET {t}/files?path=`, `GET {t}/files/download?path=`, `DELETE {t}/files?path=` | `TenantFilesystem` pada `/home/<slug>/public_html` |
| | `POST {t}/files/upload` (multipart: `path`, `file`, `overwrite`), `POST {t}/files/mkdir` `{path,name}`, `POST {t}/files/rename` `{path,new_name}` | |
| Domain | `GET/POST {t}/domains` `{domain, document_root}`, `DELETE {t}/domains/{item}` | `minihost-domain-add` / `-remove` → DNS otomatis; DNS gagal = vhost di-rollback |
| DNS | `GET/POST {t}/dns-records` `{type,name,content,ttl,proxied,priority}`, `DELETE {t}/dns-records/{item}` | Cloudflare API; nama wajib domain milik tenant |
| Database | `GET/POST {t}/databases` `{name}`, `POST {t}/databases/{item}/reset-password`, `DELETE {t}/databases/{item}` | PDO sebagai `panel_admin`; nama `db_<slug>_<name>`, user `<slug>_<name>` |
| Service | `GET {t}/services`, `POST {t}/services/{start\|stop\|restart}` | `minihost-service` |
| FTP | `GET/POST {t}/ftp-accounts` `{username, folder, password?}`, `POST {t}/ftp-accounts/{item}/reset-password`, `DELETE {t}/ftp-accounts/{item}` | `minihost-ftp` (password via stdin); username `<slug>_<name>` |
| Logs | `GET /logs?tenant_id=&action=&status=&page=&per_page=` | tabel `provisioning_logs` |

Password database/FTP yang dibuat acak hanya muncul **sekali** di respons (`password`).

Format error seragam:
```json
{ "error": { "code": "DOMAIN_EXISTS", "message": "Domain sudah terdaftar" } }
```

---

## 6. Skema Database Panel

```
users            (id, username, email, password_hash, role [admin|customer],
                  tenant_id NULL, created_at)
api_tokens       (id, user_id, token_hash, expires_at, created_at)
tenants          (id, name, slug UNIQUE, cpu_percent, mem_mb, disk_mb,
                  status, created_at)
domains          (id, tenant_id, name UNIQUE, document_root, ssl_enabled, created_at)
tenant_databases (id, tenant_id, db_name UNIQUE, db_user UNIQUE, created_at)
ftp_accounts     (id, tenant_id, username UNIQUE, home_dir, created_at)
dns_records      (id, tenant_id, domain_id NULL, cf_record_id, type, name, content,
                  ttl, proxied, priority, source [auto|manual], created_at)
provisioning_logs(id, user_id, tenant_id, action, target, status
                  [pending|success|failed], message, created_at, updated_at)
migrations       (id, filename UNIQUE, applied_at)   -- dicatat oleh migrate.php
```

Tabel fitur memakai `ON DELETE CASCADE` ke `tenants`; log memakai `SET NULL` agar riwayat tetap ada.
Selalu ambil `lastInsertId()` **langsung** setelah INSERT (query berikutnya, mis. log, akan menimpanya).

**Setiap** aksi provisioning wajib membuat baris di `provisioning_logs`:
status `pending` di awal → diubah ke `success`/`failed` di akhir (beserta pesan
error, mis. isi stderr skrip).

---

## 7. Aturan Keamanan (WAJIB)

Panel ini menjalankan perintah sebagai root lewat sudo, jadi kesalahan kecil =
server bisa diambil alih.

1. **Dilarang** memakai `exec`, `shell_exec`, `system`, `passthru`, `popen`,
   backtick, atau menyusun perintah shell dari string. Satu-satunya cara
   menjalankan program: `CommandRunner` dengan `proc_open([...array argumen...])`
   (tanpa shell), dan hanya untuk `sudo -n /usr/local/sbin/minihost-*`.
2. **Password tidak pernah jadi argumen** perintah (terlihat di `ps`); kirim lewat stdin.
3. **Validasi berlapis**: backend memvalidasi (`Support/Validator.php`) **dan** skrip
   `minihost-*` memvalidasi lagi (`server/lib/common.sh`). Pola yang sama:
   - slug tenant, user DB, user FTP: `^[a-z][a-z0-9_]{2,31}$`
   - domain: `^([a-z0-9-]{1,63}\.)+[a-z]{2,63}$` (maks 253 karakter)
   - folder di public_html: `^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$` (tanpa `..`)
   - tipe record DNS: hanya `A`, `AAAA`, `CNAME`, `TXT`, `MX`
4. **sudo dibatasi**: user `panel` hanya boleh menjalankan skrip di
   `/etc/sudoers.d/minihost`. Skrip baru harus didaftarkan di sana dan di
   `setup-server.sh`. Skrip tidak boleh menerima path/perintah bebas.
5. **Kepemilikan dicek di skrip**: hapus domain/akun FTP hanya jika milik tenant
   yang disebut (sudah diterapkan, pertahankan).
6. **File manager — cegah path traversal**: gabungkan path dengan
   `/home/<slug>/public_html`, `realpath()`, pastikan hasilnya diawali root + `/`
   (`str_starts_with`). File baru: cek `realpath()` folder induknya. Tolak symlink.
7. **Otorisasi**: customer hanya boleh mengakses `tenant_id` miliknya. Cek di
   middleware `TenantAccess`, bukan manual di tiap controller.
8. **SQL**: PDO prepared statement, `PDO::ATTR_EMULATE_PREPARES => false`. Identifier
   (nama DB/user) divalidasi regex lalu dibungkus backtick. Nama DB tenant wajib
   `db_<slug>_<nama>` (user `panel_admin` hanya punya hak pada pola `db%`).
9. Rahasia hanya di `.env` dan `/etc/minihost/secrets.env`, **jangan di-commit**.
10. Password panel: `password_hash()`/`password_verify()`. Password DB/FTP dibuat acak
    (`random_bytes`), ditampilkan sekali. Token login disimpan sebagai `hash('sha256', $token)`.
11. FTP wajib TLS (sudah diatur `TLS=2` di Pure-FTPd). FTP tidak lewat Cloudflare Tunnel.
12. Token Cloudflare API dengan izin minimal (Zone:DNS:Edit + Cloudflare Tunnel:Edit).
13. Output HTML wajib `htmlspecialchars()`. API selalu `json_encode` +
    `Content-Type: application/json`. CORS hanya untuk origin di `CORS_ORIGIN` (dipisah koma).
    Frontend memasukkan data ke halaman **hanya** lewat `textContent` (fungsi `h()`), tidak pernah `innerHTML`.
14. Jangan longgarkan `open_basedir`/`disable_functions` di
    `server/templates/php-fpm-tenant.conf`, dan jangan ubah mode 750 home tenant.

---

## 8. Mode Development (laptop) vs Live (mini PC)

Variabel `PROVISIONER_MODE` di `.env`:

- `dryrun` — default untuk laptop (Windows/Mac/Linux). Provisioner hanya **mencatat**
  apa yang akan dilakukan (dan menulis ke `provisioning_logs`). Cukup PHP 8.3 +
  MariaDB/MySQL lokal (XAMPP/Laragon juga bisa).
- `live` — di mini PC atau VM Ubuntu 24.04 yang sudah menjalankan
  `server/setup-server.sh`. Aksi benar-benar dijalankan lewat `sudo minihost-*`.

Kode di `Controllers/` dan `Services/` **tidak boleh** tahu mode mana yang aktif;
hanya memanggil interface di `Provisioners/Contracts/` dari `ProvisionerFactory`.

Untuk mencoba skrip server sebelum mini PC datang, pakai VM (Multipass/VirtualBox),
lihat `docs/setup-mini-pc.md` bagian 7.

---

## 9. Perintah Umum

```bash
# Server (mini PC / VM Ubuntu 24.04) — lihat docs/setup-mini-pc.md
sudo bash server/setup-server.sh panel.domainkita.com
sudo bash server/deploy-panel.sh                 # pasang/perbarui panel (jalankan lagi setelah git pull)
sudo -u panel php /opt/minihost/backend/scripts/create-user.php admin admin
sudo minihost-tenant-create tenant1
sudo minihost-domain-add tenant1 tokokopi.test
sudo minihost-service tenant1 status
echo 'PasswordKuat123' | sudo minihost-ftp add tenant1_upload tenant1
bash -n server/sbin/* server/lib/common.sh server/setup-server.sh   # cek sintaks skrip

# Backend panel di laptop (lengkap: docs/menjalankan-backend-lokal.md)
cp .env.example .env               # di root repo, isi DB_* dan PROVISIONER_MODE=dryrun
cd backend
php scripts/migrate.php
php scripts/create-user.php admin admin
php -S localhost:8000 -t public public/index.php   # API: http://localhost:8000/api/v1/health
php -S localhost:5500 -t ../frontend               # terminal kedua — panel: http://localhost:5500
composer install && vendor/bin/phpunit             # test (opsional)
find src public scripts -name '*.php' -exec php -l {} \;
```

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
- Perubahan skrip `server/` harus diuji di VM Ubuntu 24.04 dan dijelaskan cara ujinya di PR.
- Perubahan skema database **wajib** lewat file migrasi baru di `backend/migrations/`
  (jangan ubah file migrasi yang sudah di-merge).

### Pembagian modul (isi sesuai kelompok)

| Modul | Penanggung jawab |
|-------|------------------|
| Auth, Tenant, Provisioning Logs, Router/kerangka, integrasi (admin) | _(nama)_ |
| Files | _(nama)_ |
| Domain (Nginx) | _(nama)_ |
| Database (MariaDB) | _(nama)_ |
| Service Control (systemd) | _(nama)_ |
| FTP (Pure-FTPd) | _(nama)_ |
| DNS (Cloudflare) | _(nama)_ |
| Server mini PC (instal Ubuntu, jaringan, tunnel, skrip `server/`) | _(nama)_ |

---

## 11. Roadmap

1. ✅ **Fondasi**: skrip server, kerangka backend, login, tenant, provisioning log.
2. ✅ **Fitur backend**: Files, Domain, DNS, Database, Service Control, FTP, Logs
   (dryrun + PHPUnit, dan diuji mode `live` di Ubuntu 24.04).
3. ✅ **Frontend**: panel web seperti mockup (`frontend/`), deploy lewat `deploy-panel.sh`.
4. ⏳ **Server asli**: instal Ubuntu di mini PC, `setup-server.sh` + `deploy-panel.sh`,
   aktifkan kuota, Cloudflare Tunnel + isi `CF_*`, uji 2 tenant + batas CPU/RAM (systemd asli).
5. ⏳ **Demo**: SSL (Cloudflare), data contoh 2 pelanggan, laporan & presentasi.
6. Ide lanjutan (opsional): suspend tenant, ganti password user panel, SSL Let's Encrypt
   untuk akses tanpa Cloudflare, backup database tenant.

---

## 12. Catatan untuk Claude Code

- Jawab & tulis komentar/dokumentasi dalam **Bahasa Indonesia**; nama variabel,
  fungsi, class, dan endpoint dalam **bahasa Inggris**.
- **Tanpa Docker** dan **PHP native**: jangan menambahkan Docker, framework, atau
  library pihak ketiga selain PHPUnit. Backend harus tetap jalan tanpa `composer install`.
- Pola menambah fitur: route di `src/routes.php` → Controller (validasi input) →
  Service (logika + `ProvisioningLogger`) → interface di `Provisioners/Contracts/` →
  implementasi `Live/` + `DryRun/` → migrasi SQL baru (jika perlu tabel) → test.
- Setiap file PHP diawali `declare(strict_types=1);`, ikuti PSR-12.
- Patuhi struktur folder di bagian 4 dan aturan keamanan di bagian 7 tanpa pengecualian.
- Logika yang menyentuh sistem hanya di `backend/src/Provisioners/Live/` (lewat
  `CommandRunner`), dan setiap provisioner baru harus punya pasangan di `DryRun/`.
- Operasi yang butuh root ditambahkan sebagai skrip `server/sbin/minihost-*` baru
  (validasi input di skrip, daftarkan di sudoers pada `setup-server.sh`), bukan
  dengan memperluas izin sudo.
- Setiap aksi provisioning baru harus menulis ke `provisioning_logs`.
- Tambahkan/ubah test saat menambah endpoint; jalankan `vendor/bin/phpunit` dan
  `php -l` sebelum selesai. Untuk skrip bash jalankan `bash -n`.
- Jangan commit `.env`, file kunci, atau kredensial apa pun.
- Jika ada keputusan arsitektur baru, perbarui file ini.
