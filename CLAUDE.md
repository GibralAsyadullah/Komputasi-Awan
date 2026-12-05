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
| 4 | **Service Stack (service control)** | Lihat status & start/stop/restart layanan milik pelanggan (web, PHP, dsb.) |
| 5 | **Manage FTP** | Buat/hapus/ganti password akun FTP agar pelanggan bisa memindahkan file dari komputer lokal ke server |
| 6 | **Provisioning Logs** | Riwayat semua aktivitas (siapa, melakukan apa, kapan, berhasil/gagal) |
| 7 | **DNS (otomatis)** | Record DNS dibuat otomatis lewat Cloudflare API saat domain ditambah; admin juga bisa tambah record manual (TXT, MX, dll.) |

> Keputusan tim: **tidak ada fitur ganti server** (hanya 1 mini PC).

Tahap saat ini: **backend (REST API) dulu**, frontend menyusul.

---

## 2. Arsitektur

```
                Internet / Jaringan Kampus
                           │
                (Cloudflare Tunnel / port forward)
                           │
┌──────────────────── Mini PC (Ubuntu Server 24.04) ────────────────────┐
│                                                                        │
│   Nginx (reverse proxy, port 80/443)                                   │
│     ├── panel.domain.tld  ──► Backend API (FastAPI, port 8000)         │
│     ├── domain-pelanggan-1 ──► container tenant1-web                   │
│     └── domain-pelanggan-2 ──► container tenant2-web                   │
│                                                                        │
│   Backend API (FastAPI) ──► Docker Engine (lewat Docker SDK)           │
│        │                ──► MariaDB (DB panel + DB pelanggan)          │
│        │                ──► Pure-FTPd (akun FTP virtual)               │
│        │                ──► Cloudflare API (record DNS + tunnel)       │
│        └── tulis semua aksi ke tabel provisioning_logs                 │
│                                                                        │
│   ┌── tenant1 (cpus=1.5, mem=2g) ──┐  ┌── tenant2 (cpus=1.5, mem=2g) ─┐│
│   │ nginx + php-fpm container      │  │ nginx + php-fpm container     ││
│   │ volume: /srv/tenants/tenant1   │  │ volume: /srv/tenants/tenant2  ││
│   └────────────────────────────────┘  └───────────────────────────────┘│
└────────────────────────────────────────────────────────────────────────┘
```

### Alokasi resource (4 core)

| Komponen | CPU | RAM (contoh jika total 8 GB) |
|----------|-----|------------------------------|
| Sistem + Nginx + Backend + MariaDB + FTP | ±1 core | ±3 GB |
| Tenant 1 | maks 1.5 core | 2 GB |
| Tenant 2 | maks 1.5 core | 2 GB |

Batas CPU/RAM diterapkan lewat opsi Docker `--cpus` dan `--memory`.
Disk tiap tenant dibatasi dengan kuota (lihat `TENANT_DISK_QUOTA_MB`).

### Kenapa Docker per tenant?
- Isolasi antar pelanggan (file & proses tidak saling terlihat).
- Batas CPU/RAM mudah diatur → sesuai materi komputasi awan (virtualisasi, multi-tenancy).
- Fitur **Service Control** cukup memanggil start/stop/restart container.
- Tenant gampang dihapus/dibuat ulang saat demo.

---

## 3. Tech Stack

| Bagian | Pilihan |
|--------|---------|
| OS server | Ubuntu Server 24.04 LTS |
| Bahasa backend | Python 3.12 |
| Framework API | FastAPI (dokumentasi otomatis di `/docs`) |
| ORM & migrasi | SQLAlchemy 2.x + Alembic |
| Database panel | MariaDB 11 (database `panel`) |
| Database pelanggan | MariaDB yang sama, database per pelanggan (prefix `tenantX_`) |
| Kontainer | Docker Engine + Docker SDK for Python (`docker`) |
| Web server/proxy | Nginx |
| FTP | Pure-FTPd (virtual users, mode FTPS) |
| DNS & akses publik | Cloudflare (DNS + Cloudflare Tunnel), diakses lewat Cloudflare API |
| Auth | JWT (access token) + password hash bcrypt/argon2 |
| Testing | pytest + httpx |
| Lint/format | ruff |

> Jika tim sepakat ganti stack (mis. Node.js/Express), perbarui bagian ini dulu
> sebelum menulis kode.

---

## 4. Struktur Folder (target)

```
Komputasi-Awan/
├── CLAUDE.md
├── README.md
├── .env.example            # contoh variabel lingkungan (JANGAN commit .env)
├── backend/
│   ├── app/
│   │   ├── main.py         # entry point FastAPI
│   │   ├── config.py       # baca .env (pydantic-settings)
│   │   ├── database.py     # koneksi SQLAlchemy
│   │   ├── models/         # tabel: user, tenant, domain, db, ftp, log
│   │   ├── schemas/        # Pydantic request/response
│   │   ├── routers/        # 1 file per fitur: files.py, domains.py, databases.py,
│   │   │                   #   services.py, ftp.py, dns.py, logs.py, auth.py, tenants.py
│   │   ├── services/       # logika bisnis per fitur
│   │   ├── provisioners/   # SATU-SATUNYA tempat yang menyentuh sistem
│   │   │   ├── base.py     #   (docker, nginx, mariadb, ftp, filesystem)
│   │   │   ├── docker_.py
│   │   │   ├── nginx.py
│   │   │   ├── mariadb.py
│   │   │   ├── ftp.py
│   │   │   ├── cloudflare.py # record DNS + hostname tunnel
│   │   │   └── dryrun.py   # versi palsu untuk development di laptop
│   │   └── core/           # security (JWT, hash), dependency, error handler
│   ├── alembic/            # migrasi database
│   ├── tests/
│   └── requirements.txt
├── infra/
│   ├── docker-compose.yml  # MariaDB + Pure-FTPd untuk dev
│   ├── nginx/templates/    # template vhost (*.conf.j2)
│   └── tenant-image/       # Dockerfile image nginx+php untuk tenant
├── scripts/                # skrip setup server (install docker, nginx, dll.)
└── docs/                   # diagram, laporan, dokumentasi API
```

---

## 5. Desain API (v1)

Semua endpoint diawali `/api/v1`. Role: `admin` (bisa semua tenant) dan
`customer` (hanya tenant miliknya sendiri).

| Fitur | Method & Path | Keterangan |
|-------|---------------|-----------|
| Auth | `POST /auth/login` | Kembalikan JWT |
| | `GET /auth/me` | Info user login |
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
users            (id, username, email, password_hash, role, tenant_id NULL, created_at)
tenants          (id, name, slug, container_id, cpu_limit, mem_limit_mb,
                  disk_quota_mb, status, created_at)
domains          (id, tenant_id, name UNIQUE, document_root, ssl_enabled, created_at)
tenant_databases (id, tenant_id, db_name UNIQUE, db_user, created_at)
ftp_accounts     (id, tenant_id, username UNIQUE, home_dir, created_at)
dns_records      (id, tenant_id, domain_id NULL, cf_record_id, type, name, content,
                  ttl, proxied, source [auto|manual], created_at)
provisioning_logs(id, user_id, tenant_id, action, target, status
                  [pending|success|failed], message, created_at)
```

**Setiap** aksi provisioning wajib membuat baris di `provisioning_logs`:
status `pending` di awal → diubah ke `success`/`failed` di akhir (beserta pesan error).

---

## 7. Aturan Keamanan (WAJIB)

Panel ini menjalankan perintah sistem, jadi kesalahan kecil = server bisa diambil alih.

1. **Jangan pernah** memakai `os.system`, `subprocess(..., shell=True)`, atau
   menyusun perintah shell dari string input user. Pakai `subprocess.run([...list...])`
   atau SDK (Docker SDK, konektor MariaDB).
2. **Validasi semua input** dengan regex whitelist sebelum menyentuh sistem:
   - domain: `^(?=.{1,253}$)([a-z0-9-]{1,63}\.)+[a-z]{2,63}$`
   - nama DB / user DB / user FTP: `^[a-z][a-z0-9_]{2,31}$`
3. **File manager — cegah path traversal**: gabungkan path dengan root tenant,
   lalu `Path.resolve()` dan pastikan hasilnya masih di dalam root tenant.
   Tolak symlink yang keluar dari root.
4. **Otorisasi**: customer hanya boleh mengakses `tenant_id` miliknya. Cek di
   dependency FastAPI, bukan di masing-masing endpoint secara manual.
5. Nama database/identifier SQL tidak bisa di-parameterize → validasi regex dulu,
   lalu bungkus dengan backtick. Nilai (password, dsb.) tetap pakai parameter.
6. Rahasia (password root MariaDB, JWT secret) hanya di `.env`, **jangan di-commit**.
7. Backend tidak dijalankan sebagai root. Akses yang butuh hak tinggi (reload
   nginx, dsb.) lewat aturan `sudoers` yang dibatasi ke perintah tertentu saja.
8. Password user/DB/FTP di-hash (panel) atau dibuat acak; jangan disimpan plaintext.
9. Gunakan FTPS (FTP over TLS), bukan FTP polos, saat di server asli.
10. Token Cloudflare API hanya di `.env`, dengan izin minimal (Zone:DNS:Edit untuk
    zona yang dipakai + Cloudflare Tunnel:Edit). Customer hanya boleh mengubah
    record di domain miliknya; validasi tipe record (A, AAAA, CNAME, TXT, MX).

---

## 8. Mode Development (laptop) vs Production (mini PC)

Variabel `PROVISIONER_MODE` di `.env`:

- `dryrun` — default untuk laptop. Semua provisioner hanya **mencatat** apa yang
  akan dilakukan (dan menulis ke `provisioning_logs`), tanpa menyentuh Docker/Nginx/FTP.
  Anggota tim di Windows/Mac tetap bisa mengembangkan API.
- `docker` — dipakai di mini PC / VM Linux. Aksi benar-benar dijalankan.

Seluruh kode di `routers/` dan `services/` **tidak boleh** tahu mode mana yang
aktif; hanya memanggil interface di `provisioners/base.py`.

---

## 9. Perintah Umum

```bash
# Setup pertama kali
cd backend
python -m venv .venv
source .venv/bin/activate          # Windows: .venv\Scripts\activate
pip install -r requirements.txt
cp ../.env.example ../.env

# Jalankan service pendukung (MariaDB, FTP) untuk dev
docker compose -f infra/docker-compose.yml up -d

# Migrasi database
alembic upgrade head

# Jalankan API (dokumentasi: http://localhost:8000/docs)
uvicorn app.main:app --reload

# Test & lint
pytest
ruff check . && ruff format .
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
- Perubahan skema database **wajib** lewat migrasi Alembic.

### Pembagian modul (isi sesuai kelompok)

| Modul | Penanggung jawab |
|-------|------------------|
| Auth, Tenant, Provisioning Logs, integrasi (admin) | _(nama)_ |
| Files | _(nama)_ |
| Domain (Nginx) | _(nama)_ |
| Database (MariaDB) | _(nama)_ |
| Service Control (Docker) | _(nama)_ |
| FTP | _(nama)_ |
| DNS (Cloudflare) | _(nama)_ |
| Infra server (mini PC, jaringan, tunnel) | _(nama)_ |

---

## 11. Roadmap

1. **Minggu 1 — Fondasi**: struktur folder, FastAPI jalan, koneksi MariaDB,
   Alembic, auth JWT, model `users` & `tenants`, `provisioning_logs`, provisioner `dryrun`.
2. **Minggu 2 — Fitur inti**: Files, Domain, Database (mode dryrun + test).
3. **Minggu 3 — Fitur lanjutan**: Service Control, FTP, DNS (dryrun), filter & paginasi Logs.
4. **Minggu 4 — Server asli**: install Ubuntu di mini PC, Docker, Nginx,
   Pure-FTPd, Cloudflare Tunnel, provisioner mode `docker` + DNS Cloudflare,
   uji dengan 2 tenant, batas CPU/RAM.
5. **Minggu 5 — Frontend & demo**: dashboard, SSL, laporan & presentasi.

---

## 12. Catatan untuk Claude Code

- Jawab & tulis komentar/dokumentasi dalam **Bahasa Indonesia**; nama variabel,
  fungsi, dan endpoint dalam **bahasa Inggris**.
- Patuhi struktur folder di bagian 4 dan aturan keamanan di bagian 7 tanpa pengecualian.
- Logika yang menyentuh sistem hanya di `backend/app/provisioners/`, dan setiap
  provisioner baru harus punya pasangan di `dryrun.py`.
- Setiap aksi provisioning baru harus menulis ke `provisioning_logs`.
- Tambahkan/ubah test saat menambah endpoint; jalankan `pytest` dan `ruff` sebelum selesai.
- Jangan commit `.env`, file kunci, atau kredensial apa pun.
- Jika ada keputusan arsitektur baru, perbarui file ini.
