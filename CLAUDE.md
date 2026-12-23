# CLAUDE.md — Panduan Proyek Mini Hosting Panel

File ini adalah panduan utama untuk anggota tim **dan** untuk Claude Code saat
bekerja di repositori ini. Baca sampai selesai sebelum menulis kode.

---

## 1. Ringkasan Proyek

Final project **Komputasi Awan (UBP Karawang)**: layanan **shared hosting** dengan
**panel buatan sendiri**, berjalan di **1 PC server (Intel i5 gen 4, 4 core, 8 GB RAM,
128 GB SSD)**. Infrastruktur **mengikuti acuan Pak Iman** (materi Tahap 1.1, 1.2, 2.0, 3.0).

Fitur panel (Tahap 2.0):

| # | Fitur | Penjelasan singkat |
|---|-------|--------------------|
| 1 | **Akun Hosting** | Admin membuat akun Linux pelanggan (grup `hostingusers`) + paket hosting |
| 2 | **Files** | File manager di `/home/<akun>/public_html` (anti path traversal); file yang dihapus masuk **Tempat sampah** (`/home/<akun>/.trash`, bisa dipulihkan, dibersihkan otomatis setelah 30 hari) |
| 3 | **Domain** | Tambah/hapus domain & subdomain → vhost **OpenLiteSpeed** otomatis |
| 4 | **Database** | Database MariaDB `<akun>_<nama>` + user DB dengan batas koneksi |
| 5 | **Service Stack** | Status/restart `lshttpd`, `mariadb`, `pure-ftpd`, `catpanel-terminal` + pemakaian akun |
| 6 | **Manage FTP** | Akun FTP Pure-FTPd: chroot, kuota, batas bandwidth |
| 7 | **Provisioning Logs** | Riwayat semua aktivitas (siapa, apa, kapan, berhasil/gagal) |
| 8 | **DNS (opsional)** | Record Cloudflare via API (dengan rute wildcard `*` di tunnel, subdomain sudah otomatis) |
| 9 | **Area Klien** | Pelanggan daftar sendiri, pesan paket, bayar (transfer manual + unggah bukti), perpanjang, kelola banyak layanan; admin memverifikasi pembayaran |
| 10 | **Tagihan & masa aktif** | Invoice, konfirmasi pembayaran oleh admin → akun dibuat/diperpanjang otomatis; **tagihan bulanan dibuat otomatis** 7 hari sebelum berakhir; belum dibayar → ditangguhkan setelah masa tenggang (cron harian). Dashboard admin menampilkan tabel **Langganan bulanan** (pendapatan, sisa hari, status, tagihan terbuka) |

Alur pelanggan (mirip IDCloudHost/Hostinger): **Web Official** (`cat-server.my.id`) → Daftar/Masuk di
`panel.cat-server.my.id` → **Area Klien** (Ringkasan, Layanan Saya, Pesan Layanan, Tagihan, Profil)
→ tombol **Kelola** membuka panel hosting (Files, Domain, DNS, Database, FTP, Pemakaian).
Admin yang masuk mendapat tampilan admin (Dashboard, Tagihan, Pelanggan, Akun Hosting, Sistem).

Tautan pendukung dari acuan: **Web Terminal** (`ttyd`, `term.<domain>`) dan **phpMyAdmin**
(`panel.<domain>/phpmyadmin/`) — panel menampilkan tombol menuju keduanya.

Keputusan tim:
- **Ikuti acuan Pak Iman sepenuhnya**: Ubuntu Host → **LXD** container `hosting-server`
  → OpenLiteSpeed + MariaDB/phpMyAdmin + Pure-FTPd + ttyd; Cloudflare Named Tunnel di host.
- **Panel buatan sendiri** (wajib, slide Pilar 2): backend & frontend **PHP native**, tanpa framework.
- Tidak ada fitur ganti server. VPS (Tahap 3.0) opsional.
- Nama di acuan hanya contoh. Kelompok kami memakai: panel **CatPanel** (acuan: SanPanel) —
  user sistem `catpanel`, skrip `catpanel-*`, DB `catpanel_core`, vhost `catpanel_ui`,
  service `catpanel-terminal`; admin MariaDB `catpanel_admin`; akun `user1`/`user2`;
  domain `cat-server.my.id`. Server lama bernama sanpanel dipindah dengan
  `server/migrate-sanpanel-to-catpanel.sh`.

Domain milik pelanggan (mis. `tokoku.com`): pelanggan mengganti nameserver ke Cloudflare akun kita lalu admin menambah zona + rute tunnel, panel memberi panduan dan tombol Cek DNS; lihat `docs/domain-sendiri.md`.

Mockup awal tampilan admin: https://claude.ai/artifact/BVVrBD4L5feRnVv64ygsSz

---

## 2. Arsitektur

```
Internet (HP 4G / mana saja)
   │  https://domainanda.my.id, *.domainanda.my.id, panel.…, term.…
   ▼
Cloudflare (DNS + SSL Flexible + Named Tunnel "catpanel-host")
   │  terowongan keluar, tanpa IP publik / port forward
   ▼
PC Server: Ubuntu Server 24.04 (Ubuntu Host)          ← diinstal langsung, menggantikan Windows
 ├── cloudflared (service)                              → 10.153.204.10:80 / :8080 / :7681
 ├── LXD + bridge lxdbr0 (10.153.204.0/24) + pool ZFS
 │    └── container "hosting-server" (Ubuntu 22.04, 2 core, 2–3 GB RAM, 60 GB, IP 10.153.204.10)
 │         ├── OpenLiteSpeed :80   → vhost per domain, PHP lsphp83 per akun (SuEXEC, open_basedir)
 │         │                  :8080 → vhost catpanel_ui: /var/www/CatPanel (panel) + /phpmyadmin/
 │         ├── MariaDB :3306       → catpanel_core (DB panel) + DB akun (batas 15 koneksi/user)
 │         ├── Pure-FTPd :21       → akun virtual, chroot, kuota, 5 MB/s
 │         ├── ttyd :7681          → Web Terminal (gerbang login, hanya grup hostingusers)
 │         ├── Panel (PHP sbg user "catpanel") → sudo -n /usr/local/sbin/catpanel-*
 │         └── /home/<akun>/{public_html,logs,tmp}  (owner <akun>, grup nogroup, 750)
 └── proxy LXD :21, :30000-30050 → container (FTP lewat LAN, Tahap 1.2 Langkah 7.3)
```

### 5 lapis isolasi (acuan Pak Iman) + tambahan panel

| Lapis | Mekanisme |
|-------|-----------|
| 1. Container | LXD `hosting-server`: `limits.cpu 2`, `limits.memory`, kuota disk ZFS |
| 2. User Linux | 1 akun = 1 user di grup `hostingusers`, home `chmod 750`, grup `nogroup` |
| 3. PAM limits | `nproc 64`, `nofile 1024`, `as 768 MB`, `priority 10` (anti fork bomb) |
| 4. PHP per akun | pool lsphp sendiri (`extUser`), maks 5 worker, `memHardLimit 512M`, `open_basedir`; batas PHP `memory_limit 256M`, unggah 64 MB (`post_max_size 70M`), `max_execution_time 60` di `phpIniOverride` (`install-panel.sh` langkah 4b memperbarui vhost yang sudah ada) |
| 5. DB & FTP | user DB per akun (`MAX_USER_CONNECTIONS 15`…), FTP chroot + kuota + bandwidth |
| + Panel | PHP panel jalan sebagai user `catpanel` (bukan `nobody`), sudo hanya ke skrip `catpanel-*`, ACL untuk file manager, `disable_functions` di vhost buatan panel |

---

## 3. Tech Stack

| Bagian | Pilihan |
|--------|---------|
| Host | Ubuntu Server 24.04 LTS di PC, LXD (snap) + ZFS |
| Container hosting | Ubuntu 22.04 (`hosting-server`) |
| Web server | **OpenLiteSpeed** + **lsphp83** (SuEXEC per akun) |
| Database | MariaDB + phpMyAdmin manual (tanpa Apache2) |
| FTP | Pure-FTPd (PureDB virtual user) |
| Web Terminal | ttyd (service `catpanel-terminal`, port 7681) |
| Akses publik | Cloudflare Named Tunnel (`cloudflared` di host) |
| Backend panel | **PHP 8.3 native** (laptop minimal 8.2), tanpa framework, PDO |
| Frontend panel | HTML + CSS + JavaScript murni |
| Provisioning | Skrip bash `server/sbin/catpanel-*` dipanggil backend lewat `sudo` terbatas |
| Testing | PHPUnit (backend), uji manual skrip di container |
| Gaya kode | PHP: PSR-12 + `declare(strict_types=1);`. Bash: `set -euo pipefail` |

---

## 4. Struktur Folder

```
Komputasi-Awan/
├── CLAUDE.md
├── README.md
├── .env.example                 # contoh konfigurasi backend (JANGAN commit .env)
├── docs/
│   ├── setup-server.md          # urutan kerja PC server: Ubuntu → Tahap 1.1 → 1.2 → install panel
│   └── menjalankan-backend-lokal.md  # jalan panel di laptop (Laragon/XAMPP, mode dryrun)
├── server/                      # dijalankan DI DALAM container hosting-server
│   ├── install-panel.sh         # Tahap 2.0: pasang/perbarui panel (aman diulang)
│   ├── install-php-versions.sh  # pasang lsphp tambahan: 74/81 (bawaan) atau 84/85/86 (8.3 dari Tahap 1.1)
│   ├── lib/common.sh            # validasi input & fungsi bersama (lock + rollback OLS)
│   ├── sbin/                    # → /usr/local/sbin, dipanggil panel via sudo
│   │   ├── catpanel-account-create   <user>              (password via stdin)
│   │   ├── catpanel-account-adopt    <user>              (akun manual Tahap 1.1 → panel)
│   │   ├── catpanel-account-passwd   <user>              (password via stdin)
│   │   ├── catpanel-account-suspend|unsuspend <user>     (masa aktif habis / diaktifkan lagi)
│   │   ├── catpanel-account-delete   <user> --yes
│   │   ├── catpanel-vhost-add        <user> <domain> [folder]
│   │   ├── catpanel-vhost-remove     <user> <domain>
│   │   ├── catpanel-ftp              add|passwd|del <ftpuser> <user> [kuota_mb] [folder]
│   │   ├── catpanel-service          status | restart <service>
│   │   ├── catpanel-sitelog          <user> <domain> <error|access> [baris]  (log web server, dibaca dengan hak akun)
│   │   ├── catpanel-php-version      <user> <74|81|83|84|85|86|show>  (versi PHP akun: ganti `path` lsphpNN di vhost milik akun, cek OLS, rollback)
│   │   └── catpanel-usage            <user>
│   └── templates/               # vhconf.conf (format Tahap 1.1 Bagian 3), index.php
├── server/host/                 # dijalankan di UBUNTU HOST: catpanel-backup, install-backup.sh, lxd-preseed.yaml
├── web-official/                # company profile + price list → public_html user1 (server/deploy-web-official.sh)
│   ├── src/mascot.js, build-mascot.sh, assets/mascot.js (hasil build, di-commit), assets/mascot.glb (opsional) → maskot 3D Three.js, lihat docs/maskot-3d.md
│   ├── assets/theme.js (tema terang/gelap, dimuat di <head>), site.js (menu HP, scrollspy, tab pratinjau panel, harga per periode, pemuat maskot 3D yang malas: hanya layar lebar + perangkat/koneksi baik, selain itu gambar statis mascot.webp), panel-*-light/dark.webp (tangkapan layar panel dengan data contoh, ikut tema), og.png (gambar bagikan sosial)
├── frontend/                    # → /var/www/CatPanel (document root port 8080)
│   ├── index.html               # satu halaman, Content-Security-Policy ketat
│   └── assets/                  # app.css, app.js, logo.svg, mascot.webp (gambar maskot dirender dari web-official/assets/mascot.glb)
└── backend/                     # → /var/www/CatPanel-app/backend (di LUAR document root)
    ├── public/index.php         # front controller (dipanggil /var/www/CatPanel/api/index.php)
    ├── src/
    │   ├── bootstrap.php, routes.php, Config.php, Database.php, Router.php
    │   ├── Http/                # Request, Response, HttpException
    │   ├── Middleware/          # Auth (token), TenantAccess (hak akun)
    │   ├── Controllers/         # Health, Server, Plan, Auth, Tenant, File, Domain, Dns,
    │   │                        #   Database, Service, Ftp, Log, Billing, Customer, Chat
    │   ├── Services/            # logika bisnis + ProvisioningLogger + batas paket
    │   ├── Provisioners/
    │   │   ├── Contracts/       # interface per fitur
    │   │   ├── Live/            # sudo catpanel-*, PDO catpanel_admin, Cloudflare API
    │   │   ├── DryRun/          # versi palsu untuk laptop
    │   │   ├── TenantFilesystem.php  # file manager (realpath, anti symlink keluar, ekstrak ZIP)
    │   │   ├── ZipReader.php         # pembaca ZIP murni PHP (zlib), aliran + batas ukuran
    │   │   ├── CommandRunner.php     # proc_open([...]) + stdin — satu-satunya pemanggil program
    │   │   └── ProvisionerFactory.php
    │   └── Support/             # Validator, ProvisioningLogger, Plans, DomainCheck
    ├── migrations/              # 001 … 011_client_area.sql, 012_customer_note.sql, 013_upgrade_impersonate.sql, 014_chat.sql, 015_chat_notify.sql, 016_tenant_internal.sql, 017_google_login.sql, 018_chat_templates.sql, 019_chat_hide.sql, 020_password_reset_codes.sql, 021_addons.sql, 022_addons_domain_disk.sql, 023_php_version.sql
    ├── scripts/                 # migrate.php, create-user.php, import-account.php, check-expiry.php (cron 02:15: tagihan otomatis + tangguhkan), purge-trash.php (cron 02:45)
    └── storage/, tests/, requests.http, composer.json (hanya PHPUnit)
```

Istilah: di kode, **tenant** = akun hosting; `slug` = **username Linux** akun (mis. `u234421`).

---

## 5. Desain API (v1)

Base: `/api/v1`, JSON. Login → token → header `Authorization: Bearer <token>`.
Role `admin` (semua akun) dan `customer` (hanya akun miliknya). `{t}` = `/tenants/{id}`.

| Fitur | Method & Path | Di belakangnya |
|-------|---------------|----------------|
| Publik | `GET /health` (status + tautan terminal/phpMyAdmin), `GET /plans` | — |
| Server | `GET /server` (admin) | CPU, RAM, disk, jumlah data |
| Auth | `GET /auth/providers` (publik: tombol Google aktif?), `GET /auth/google/start` + `GET /auth/google/callback` (publik, OAuth Google + PKCE → redirect `#google=<kode sekali pakai>`), `POST /auth/google/exchange` `{code}` (publik → token), `POST /auth/google/link` (pelanggan: hubungkan akun, kembali `#profile?google=linked`), `POST /auth/login` (username **atau email**), `POST /auth/register` (publik), `POST /auth/forgot` (publik: kode 6 digit dikirim ke WhatsApp terdaftar; bila WhatsApp mati / tanpa nomor → antrean admin; respons selalu sama; 5/jam/IP), `POST /auth/reset` `{username, code, new_password}` (publik: kode benar → password baru, semua sesi dicabut), `POST /auth/logout`, `GET\|PATCH /auth/me`, `POST /auth/password` | `users`, `api_tokens` |
| Akun | `GET /tenants`, `GET {t}`, `POST /tenants` `{name,slug,plan}` (admin), `PATCH {t}` `{plan}` (admin), `DELETE {t}` (admin) | `catpanel-account-*` |
| | `POST {t}/reset-password` `{password?}` (password Linux untuk Web Terminal; kosong = acak tampil sekali, diisi = pilihan pemilik 8–72 karakter tanpa `:`), `GET {t}/usage` | `catpanel-account-passwd`, `catpanel-usage` |
| | `PATCH {t}` `{name}` (pemilik/admin: ubah nama tampilan), `{php_version}` (pemilik/admin: `7.4`/`8.1`/`8.3`/`8.4`/`8.5`/`8.6`, semua website layanan ikut; hanya layanan aktif; `catpanel-php-version`), `{plan}` atau `{internal}` (admin; akun internal/demo tidak dihitung dalam pendapatan & ringkasan langganan) | `tenants` |
| | `GET {t}/addons` (topping: jumlah aktif, batas, sisa hari, `available`, `open_invoice`), `POST {t}/addons` `{kind, quantity}` (pemilik: beli topping, invoice `kind=addon`, harga = harga/bulan × jumlah × sisa hari ÷ 30, dibulatkan ke Rp1.000; batas bertambah saat admin mengonfirmasi), `PATCH {t}/addons/{kind}` `{quantity}` (kurangi, tanpa pengembalian dana; `409 ADDON_IN_USE` bila database terpakai melebihi batas baru) | invoice `kind=addon`, `tenants.addon_databases` |
| | `GET {t}/upgrade-quote`, `POST {t}/upgrade` `{plan}` (pemilik: upgrade paket, biaya = selisih harga × sisa hari ÷ 30, dibulatkan ke Rp1.000; paket berubah saat admin mengonfirmasi) | invoice `kind=upgrade` |
| | `POST {t}/suspend\|unsuspend` (admin), `POST {t}/renew` `{period_months}` (pemilik) | `catpanel-account-suspend`, invoice perpanjangan |
| Area Klien | `GET /client/summary`, `POST /orders` `{plan,slug,period_months,note}` (pelanggan) | ringkasan, pesanan + invoice |
| Tagihan | `GET /invoices?status=`, `POST /invoices/{id}/payment` (multipart: payer_name, payment_method, payment_note?, proof?), `…/cancel`, `GET …/proof`, `GET /billing/info` | `invoices` |
| | `POST /invoices/{id}/confirm\|reject\|void` (admin) | konfirmasi → akun dibuat / diperpanjang |
| QRIS | `GET /billing/qris` (gambar, semua user login), `POST /billing/qris` (multipart `qris`) dan `DELETE /billing/qris` (admin) | gambar disimpan di `backend/storage/proofs/qris.<ext>` (tidak di repo) |
| Pelanggan | `GET /customers`, `POST /customers/{id}/reset-password`, `PATCH /customers/{id}` `{admin_note}` (catatan internal), `POST /customers/{id}/impersonate` (admin "masuk sebagai" pelanggan, token 2 jam, dicatat di log; profil/password diblokir), `GET /password-resets` (antrean lupa password), `DELETE /customers/{id}` (admin; hanya bila tidak punya akun hosting, tagihan & bukti bayarnya ikut terhapus) | `users` |
| Notifikasi WA | `GET /notifications/whatsapp` (status, admin), `POST /notifications/whatsapp/test` (kirim pesan tes, admin) | `.env` WA_*; chat baru → WhatsApp admin lewat gateway Fonnte/CallMeBot (`Support/WhatsApp`, `Services/ChatNotifier`), dikirim setelah respons (`Response::afterSend`) |
| Chat otomatis | `GET /chat/templates`, `PUT /chat/templates/{event}` `{enabled, body}`, `DELETE /chat/templates/{event}` (reset ke bawaan) — admin. Pesan otomatis dari "Tim CatPanel" (`sender_id=0`, tampil berlabel Otomatis) saat: daftar (`register`), pesanan dibuat, bukti bayar dikirim (pertama kali), pembayaran dikonfirmasi/ditolak, tagihan perpanjangan otomatis, layanan ditangguhkan otomatis; placeholder `{nama}` dst. | `chat_templates` (bawaan di `Services/ChatAuto`), pemicu di `BillingService`, `TenantService::suspendExpired`, `AuthController::register`, `GoogleLoginService` |
| Hapus chat | `DELETE /chat/messages/{id}` (admin: hapus permanen satu pesan), `DELETE /chat/conversations/{customer}` (admin: hapus permanen seluruh percakapan), `DELETE /chat/messages` (pelanggan: bersihkan riwayat dari tampilannya saja — `hidden_customer`, salinan admin tetap ada); semua tercatat di Provisioning Logs (`chat.delete`/`chat.clear`) | `chat_messages` |
| Chat | `GET /chat/unread` (lencana), `GET /chat/conversations` (admin), `GET /chat/messages?customer_id=&after=&read=1`, `POST /chat/messages` `{body, customer_id?}` — satu percakapan per pelanggan ↔ admin, polling (tanpa WebSocket); pelanggan hanya percakapannya sendiri; kirim diblokir saat impersonate (`403 IMPERSONATING`); 20 pesan/menit/pengirim (`429`); maks 1000 karakter | `chat_messages` |
| Laporan | `GET /reports/revenue?months=` (pendapatan per bulan), `GET /invoices/export?status=&from=&to=` (CSV Excel; sel berawalan `= + - @` dinetralkan) — admin | `invoices` |
| Laporan grafik | `GET /reports/overview?months=` (admin; 3–24 bulan): pertumbuhan pelanggan/layanan per bulan, komposisi paket, status layanan, status tagihan, aktivitas provisioning 14 hari; dipakai halaman **Laporan** (grafik SVG murni di `app.js`, tanpa pustaka) | `Services/ReportService`, `users`, `tenants`, `invoices`, `provisioning_logs` |
| Langganan | `GET /subscriptions` (admin) — daftar langganan + ringkasan pendapatan bulanan untuk Dashboard | `tenants`, `invoices` |
| Files | `GET {t}/files?path=`, `GET {t}/files/download?path=`, `POST {t}/files/upload\|mkdir\|rename`, `DELETE {t}/files?path=` (**pindah ke tempat sampah**) | `TenantFilesystem` |
| Editor teks | `GET {t}/files/content?path=` (baca file teks ≤ 1 MB; biner → `422 NOT_TEXT`, besar → `422 FILE_TOO_LARGE`), `PUT {t}/files/content` `{path, content, version?, create?}` (simpan; `version` dari GET untuk mendeteksi perubahan di tempat lain → `409 FILE_CHANGED`; `create` membuat file baru, tidak menimpa → `409 FILE_EXISTS`); tercatat `file.edit`/`file.create` | `TenantFilesystem::readText/writeText` |
| Cadangan | `GET {t}/files/backup` — unduh seluruh public_html sebagai ZIP (maks 500 MB / 40.000 berkas; symlink dilewati; 1×/2 menit/layanan → `429`; tercatat `file.backup`); database tidak ikut | `TenantFilesystem::backupZip` |
| Ekstrak ZIP | `POST {t}/files/extract` `{path, folder?, overwrite?, strip_root?, delete_zip?}` — ekstrak `.zip` yang sudah ada di public_html (bentrok → `409 EXTRACT_CONFLICT` + `details`; ZIP dipindah ke sampah bila `delete_zip`) | `TenantFilesystem::extract`, `ZipReader` |
| Tempat sampah | `GET {t}/trash`, `POST {t}/trash/{item}/restore`, `DELETE {t}/trash/{item}` (permanen), `DELETE {t}/trash` (kosongkan) | `TenantFilesystem`, folder `.trash` di luar public_html |
| Domain | `GET/POST {t}/domains` `{domain,document_root}`, `DELETE {t}/domains/{item}`, `GET {t}/domains/{item}/log?type=error\|access&lines=` (log web server domain itu, 10–500 baris, lewat `catpanel-sitelog`), `GET {t}/domains/{item}/check` (cek DNS domain milik sendiri: membaca DNS publik, tanpa membuka koneksi ke domain) | `catpanel-vhost-*` (+ DNS opsional), `Support/DomainCheck` |
| DNS | `GET/POST {t}/dns-records`, `DELETE {t}/dns-records/{item}` | Cloudflare API |
| Database | `GET/POST {t}/databases` `{name}`, `POST {t}/databases/{item}/reset-password`, `DELETE …` | PDO `catpanel_admin@127.0.0.1` |
| Service | `GET /services`, `POST /services/{name}/restart` (admin) | `catpanel-service` |
| FTP | `GET/POST {t}/ftp-accounts` `{username,folder,password?}`, `POST …/{item}/reset-password`, `DELETE …` | `catpanel-ftp` |
| Logs | `GET /logs?tenant_id=&action=&status=&page=&per_page=` | `provisioning_logs` |

Password akun/DB/FTP yang dibuat acak hanya muncul **sekali** di respons. Batas paket
terlampaui → `409 PLAN_LIMIT`. Layanan ditangguhkan: hanya `GET` dan `renew` → `403 TENANT_SUSPENDED`. Format error: `{ "error": { "code", "message", "details"? } }`. Kegagalan provisioning/gateway memakai status **500**, bukan 502/504: Cloudflare mengganti 502/504 dari server asal dengan halaman errornya sendiri sehingga pesan JSON hilang.

### Paket (`Support/Plans.php`, sesuai price list Web Official)

| Paket | Harga | Disk (kuota FTP) | Domain | Database | FTP |
|-------|-------|------------------|--------|----------|-----|
| `starter` Starter Mahasiswa | Rp20.000/bln | 1 GB | 1 | 2 | 1 |
| `bisnis` Bisnis UMKM | Rp45.000/bln | 5 GB | 3 | 5 | 3 |
| `utama` Akun Utama (base domain) | — | 20 GB | 10 | 10 | 10 |

Lama berlangganan 1/3/6/12 bulan (`Plans::PERIODS`); **12 bulan bayar 10 bulan**; upgrade paket (starter → bisnis) ditagih prorata untuk sisa masa aktif. **Topping** (`Plans::ADDONS`: `database` Rp5.000, `domain` Rp5.000, `disk` Rp3.000 per GB — semuanya per bulan per unit, maks 10 per jenis per layanan; `step` = tambahan batas per unit, disk 1024 MB) ditagih prorata saat dibeli, ikut tagihan perpanjangan (manual dan otomatis; 12 bulan bayar 10 bulan) dan dihitung dalam pendapatan bulanan; batas total = paket + topping dan tidak hilang saat ganti paket. Menambah jenis topping = satu entri di `Plans::ADDONS` + kolom `addon_*` di `tenants` + entri `ADDON_UI` di frontend. Disk tambahan hanya menaikkan `disk_mb` (kuota akun FTP baru dan batas tampilan), unggahan web tidak dipaksa. Hanya `starter` dan `bisnis`
yang bisa dipesan/diperpanjang. Akun `utama` dan akun lama (tanpa `expires_at`) tidak pernah kedaluwarsa.

---

## 6. Skema Database Panel (`catpanel_core`)

```
users             (id, username, full_name, email, google_sub NULL UNIQUE, phone, admin_note NULL, password_hash, password_set [0 = akun Google tanpa password panel], role [admin|customer], tenant_id NULL [tautan lama], created_ip, created_at)
api_tokens        (id, user_id, token_hash, expires_at, impersonated_by NULL [admin yang "masuk sebagai"], created_at)
password_resets   (id, user_id NULL, ip, status [pending|done], created_at, handled_at)   # antrean lupa password
tenants           (id, name, slug UNIQUE, owner_id NULL→users, plan, php_version [7.4|8.1|8.3|8.4|8.5|8.6, bawaan 8.3], disk_mb, max_domains, max_databases [batas TOTAL = paket + topping], max_ftp, addon_databases, addon_domains, addon_disk_gb [topping aktif], status [provisioning|active|suspended|failed], internal [akun internal/demo, tidak dihitung pendapatan; user1/user2/paket utama], expires_at NULL, created_at)
domains           (id, tenant_id, name UNIQUE, document_root, ssl_enabled, created_at)
tenant_databases  (id, tenant_id, db_name UNIQUE, db_user UNIQUE, created_at)
ftp_accounts      (id, tenant_id, username UNIQUE, home_dir, created_at)
dns_records       (id, tenant_id, domain_id NULL, cf_record_id, type, name, content, ttl, proxied, priority, source, created_at)
provisioning_logs (id, user_id, tenant_id, action, target, status [pending|success|failed], message, created_at, updated_at)
orders            (id, user_id, name, email, phone, plan, period_months, slug, note, status [pending|approved|rejected|cancelled], tenant_id, handled_by, created_at)
invoices          (id, number UNIQUE, user_id, order_id, tenant_id, kind [new|renewal|upgrade|addon], description, plan, period_months, addon_kind NULL, addon_qty NULL, amount, status [unpaid|verifying|paid|cancelled],
                   due_date, payer_name, payment_method, payment_note, proof_file, admin_note, paid_at, handled_by, created_at)
chat_messages     (id, customer_id→users, sender_id [0 = pesan otomatis sistem], sender_role [admin|customer], body ≤1000, read_at NULL, notified_at NULL, hidden_customer [pelanggan membersihkan riwayat], created_at)   # chat dukungan
chat_templates    (event PK, enabled, body ≤1000, updated_at)   # template pesan otomatis; bila belum diubah dipakai bawaan di kode
oauth_flows       (id, kind [state|code], token_hash, verifier, nonce, mode [login|link], user_id NULL, expires_at, created_at)   # state OAuth 10 mnt / kode masuk 2 mnt, sekali pakai
password_reset_codes (id, user_id→users, code_hash [sha256], attempts ≤5, expires_at [10 mnt], used_at, created_at)   # reset password mandiri lewat WhatsApp
login_attempts    (id, ip, created_at)         # pembatas percobaan login gagal (10 / 15 menit / IP)
migrations        (id, filename UNIQUE, applied_at)
```

Tabel fitur `ON DELETE CASCADE` ke `tenants`; log `SET NULL` agar riwayat tetap ada.
Ambil `lastInsertId()` **langsung** setelah INSERT. Setiap aksi provisioning wajib dicatat
`pending` → `success`/`failed` (beserta stderr skrip).

---

## 7. Aturan Keamanan (WAJIB)

1. **Dilarang** `exec`, `shell_exec`, `system`, `passthru`, `popen`, backtick, atau menyusun
   perintah dari string. Hanya `CommandRunner` (`proc_open` dengan array) untuk
   `sudo -n /usr/local/sbin/catpanel-*`.
2. **Password tidak pernah jadi argumen** perintah; kirim lewat stdin.
3. **Validasi berlapis** — backend (`Support/Validator.php`) **dan** skrip (`server/lib/common.sh`):
   - username akun: `^[a-z][a-z0-9_]{2,20}$` (+ daftar nama dicadangkan: root, catpanel, …)
   - domain: `^([a-z0-9-]{1,63}\.)+[a-z]{2,63}$` (maks 253)
   - folder: `^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$` (tanpa `..`)
   - DB/FTP: `<akun>_<nama>`, nama `^[a-z0-9][a-z0-9_]{0,15}$`, total ≤ 32 karakter
4. **sudo dibatasi**: user `catpanel` hanya boleh skrip di `/etc/sudoers.d/catpanel`
   (dibuat `install-panel.sh`). Skrip baru wajib didaftarkan di sana. Jangan beri sudo ke `nobody`.
5. **Kepemilikan dicek di skrip**: hapus vhost/FTP hanya jika milik akun yang disebut;
   skrip hanya mengelola akun yang terdaftar di `/etc/catpanel/accounts`.
6. **Edit `httpd_config.conf` hanya lewat skrip**: dikunci `flock`, di-backup, dicek
   `openlitespeed -t`, di-restart, dan **dikembalikan otomatis** bila OLS gagal jalan.
   Blok buatan panel ditandai `# catpanel-vhost-begin/end <vh>`; jangan diedit manual.
7. **File manager**: `realpath()` harus di dalam `/home/<akun>/public_html`; tolak symlink keluar.
8. **Otorisasi** customer di middleware `TenantAccess`; restart service hanya admin.
9. **SQL**: prepared statement, `EMULATE_PREPARES=false`; identifier divalidasi lalu di-backtick.
10. Rahasia hanya di `.env` (`/var/www/CatPanel-app/.env`, di luar document root), **jangan di-commit**.
    Ganti password default Tahap 1.1 (mis. `catpanel_admin`) sebelum presentasi.
11. Password panel `password_hash()`; token disimpan `sha256`; password akun/DB/FTP acak, tampil sekali.
12. Frontend hanya memakai `textContent` (fungsi `h()`), tidak pernah `innerHTML`.
13. Jangan longgarkan `open_basedir`/`disable_functions` di `server/templates/vhconf.conf`.
14. **Kepemilikan layanan** dicek di `TenantAccess` lewat `tenants.owner_id` (tautan lama `users.tenant_id` tetap berlaku);
    tagihan hanya bisa dibuka pemiliknya atau admin (selain itu `404`). Layanan `suspended` read-only.
15. **Tempat sampah**: folder `/home/<akun>/.trash` (di luar public_html, dibuat `ensure_trash` di `common.sh`); id item divalidasi regex, `meta.json` divalidasi ulang saat pulihkan (bisa diubah pemilik akun), symlink `.trash`/`public_html` ditolak.
15b. **Ekstrak ZIP**: nama entri divalidasi per segmen (`Validator::FILENAME`; `..`, path absolut, backslash traversal dan symlink dalam ZIP dilewati), tidak pernah menulis lewat symlink yang sudah ada, semua dicek sebelum menulis (bentrok → 409), batas 40.000 berkas / 100 MB per berkas / 300 MB total, ukuran & CRC diverifikasi saat aliran (anti zip bomb), ZIP terenkripsi/ZIP64 ditolak, ZIP asal dipindah ke sampah. Batas unggah panel 64 MB (`phpIniOverride` di vhost `catpanel_ui`, ditulis `install-panel.sh`).
16. **Bukti pembayaran**: hanya JPG/PNG/WEBP ≤ 2 MB (dicek isi file, bukan ekstensi), disimpan dengan nama acak di
    `backend/storage/proofs/` (di luar document root), diunduh lewat endpoint ber-otorisasi.
17. **Impersonate**: hanya admin → role `customer`, token 2 jam berpenanda `impersonated_by`, ubah profil/password diblokir (`403 IMPERSONATING`), tercatat di Provisioning Logs; sesi admin hanya disimpan di `sessionStorage`.
18. **Lupa password**: respons selalu sama (tidak membocorkan akun terdaftar) dan pengiriman WhatsApp dilakukan setelah respons (waktu tanggap sama); kode 6 digit disimpan sebagai hash, berlaku 10 menit, sekali pakai, hangus setelah 5 kali salah, maks 3 kode/jam & 8/hari per akun, 5 permintaan/jam/IP; hanya role customer (admin tidak bisa direset lewat sini); berhasil → semua sesi dicabut; kode tidak pernah masuk log. Bila WhatsApp mati atau pelanggan tanpa nomor valid → antrean admin (admin memastikan identitas lewat WhatsApp lalu memberi password sementara).
19. Pendaftaran dibatasi 5/jam/IP, login gagal 10/15 menit/IP (IP asli dari `CF-Connecting-IP`); password 8–72 karakter;
    reset password admin mencabut semua sesi login pelanggan.
20. **Chat**: pesan otomatis dipicu `ChatAuto::trigger` yang tidak pernah menggagalkan aksi utama (galat ditelan dan dicatat); isi pesan hanya teks (frontend memakai `textContent`, tidak pernah HTML); pelanggan tidak bisa membaca/menulis percakapan orang lain (id diambil dari token, `customer_id` diabaikan); admin yang "masuk sebagai" pelanggan tidak bisa mengirim dan tidak menandai pesan terbaca; pembatas 20 pesan/menit.
21. **Notifikasi WhatsApp**: alamat API gateway dikunci di kode (bukan input pengguna), token hanya di `.env` dan tidak masuk pesan error/log, jeda per percakapan (`WA_COOLDOWN_MIN`), pelanggan hanya dikabari tanpa isi pesan, kegagalan tidak menggagalkan chat (dicatat `chat.notify`).
22. **Masuk dengan Google**: alamat Google dikunci di kode, client secret hanya di `.env`; `state` + PKCE + `nonce` disimpan di server (sekali pakai, 10 menit); ID token divalidasi (`iss`, `aud`, `exp`, `nonce`, `email_verified`); token login tidak lewat URL (hanya kode sekali pakai 2 menit); **tidak pernah** menyambungkan akun lama otomatis lewat kesamaan email (anti pembajakan akun); hanya role `customer`; ikut batas pendaftaran 5/jam/IP. Lihat `docs/login-google.md`.
23. **Peringatan kesehatan**: `scripts/health-check.php` (cron 5 menit) memeriksa service, DB, disk, memori; WhatsApp ke admin hanya saat status berubah (`Support/HealthCheck`, `AdminNotifier`); `catpanel-backup` mengabari bila backup/salinan luar PC gagal; `server/host/catpanel-offsite` (rclone, remote `crypt` disarankan) menyalin backup ke luar PC dan memangkas >14 hari. Web Official punya `syarat.html`, `privasi.html`, `robots.txt`, `sitemap.xml`.

---

## 8. Mode Development vs Live

`PROVISIONER_MODE` di `.env`:
- `dryrun` — laptop (Laragon/XAMPP). Aksi hanya dicatat; file website disimulasikan di
  `backend/storage/dryrun-tenants/`.
- `live` — di container `hosting-server` setelah `install-panel.sh`.

Controller & Service tidak boleh tahu mode aktif; hanya memakai `Provisioners/Contracts/`.

---

## 9. Perintah Umum

```bash
# Di container hosting-server (lxc exec hosting-server -- bash), dari root repo:
bash server/install-panel.sh panel.domainanda.my.id        # pasang / perbarui panel
runuser -u catpanel -- /usr/local/lsws/lsphp83/bin/php /var/www/CatPanel-app/backend/scripts/create-user.php admin admin
catpanel-service status                                      # cek 4 service
bash -n server/sbin/* server/lib/common.sh server/install-panel.sh

# Setelah git pull di server: bash server/install-panel.sh panel.domainanda.my.id   (menjalankan migrasi, cron harian, sudoers)
# Isi rekening pembayaran di /var/www/CatPanel-app/.env: BILLING_BANK, BILLING_ACCOUNT_NO, BILLING_ACCOUNT_NAME
# Backup (di host, bukan container): sudo bash server/host/install-backup.sh --run   (lihat docs/backup.md)
# Uji jadwal masa aktif manual: runuser -u catpanel -- php /var/www/CatPanel-app/backend/scripts/check-expiry.php
# Opsi .env langganan: BILLING_AUTO_INVOICE (1/0), BILLING_REMIND_DAYS (7), BILLING_GRACE_DAYS (3), TRASH_RETENTION_DAYS (30)

# Di laptop (docs/menjalankan-backend-lokal.md)
cd backend && php scripts/migrate.php && php scripts/create-user.php admin admin
php -S localhost:8000 -t public public/index.php            # API
php -S localhost:5500 -t frontend                           # panel (terminal kedua, dari root repo)
composer install && vendor/bin/phpunit
```

---

## 10. Alur Kerja Git (tim)

- `main` selalu bisa dijalankan; jangan push langsung. Branch `feat/…`, `fix/…`, `docs/…`.
- Pull Request + minimal 1 reviewer. Conventional Commits.
- Endpoint baru wajib test di `backend/tests/`. Skema DB baru wajib file migrasi baru.
- Perubahan `server/` diuji di container (atau VM) dan cara ujinya ditulis di PR.

| Modul | Penanggung jawab |
|-------|------------------|
| Server Host, LXD, Tahap 1.1 & 1.2 (Cloudflare) | _(nama)_ |
| Backend inti, Akun Hosting, Logs, integrasi (admin) | _(nama)_ |
| Files & Domain (OpenLiteSpeed) | _(nama)_ |
| Database & FTP | _(nama)_ |
| Frontend panel | _(nama)_ |
| Web Official + price list, HAKI, Call Center/SOP | _(nama)_ |

---

## 11. Roadmap & Checklist Sidang

1. ✅ **Tahap 1.1** — Ubuntu di PC (`cat-server`), LXD `hosting-server`, 5 lapis isolasi, 4 service stack
   (skrip `server/acuan/cat-server/setup-bagian4-6.sh`; snapshot `tahap-1-1-selesai`).
2. ✅ **Tahap 1.2** — `cat-server.my.id` (IDCloudHost) → Cloudflare, tunnel `catpanel-host`,
   rute apex/www/`*` → :80, `panel` → :8080, `term` → :7681; diuji dari HP data seluler.
3. ✅ **Tahap 2.0** — CatPanel terpasang (`install-panel.sh`), live di `https://panel.cat-server.my.id`.
4. ✅ **Pilar 4** Web Official + price list + Area Klien (daftar, pesan, bayar, perpanjang) · ⏳ **Pilar 1** klien nyata · ⏳ **Pilar 3** HAKI.
5. ✅ **Backup harian** (db + file + snapshot mingguan, `docs/backup.md`) · ⏳ **Always-on** (BIOS restore on power loss) · **Call Center** + SOP.
6. Opsional: Tahap 3.0 VPS, suspend akun, backup otomatis, impersonate user.

---

## 12. Catatan untuk Claude Code

- Bahasa Indonesia untuk penjelasan/komentar; nama kode & endpoint bahasa Inggris.
- Infrastruktur **mengikuti materi Pak Iman**; perubahan arsitektur harus dibicarakan dulu.
- PHP native: jangan tambah framework/library selain PHPUnit; backend jalan tanpa `composer install`. Satu-satunya pustaka JS pihak ketiga: Three.js untuk maskot web-official (di-bundle lokal, bukan di panel).
- Pola fitur: route → Controller (validasi) → Service (logika + log + batas paket) →
  `Provisioners/Contracts` → `Live/` + `DryRun/` → migrasi → test.
- Operasi root = skrip `server/sbin/catpanel-*` baru (validasi di skrip + daftar di sudoers
  pada `install-panel.sh`), bukan memperluas sudo. Di skrip root, `rm` wajib memakai `${VAR:?}`.
- Jalankan `vendor/bin/phpunit`, `php -l`, `bash -n`, `node --check frontend/assets/app.js` sebelum selesai.
- Desain publik (web-official dan halaman masuk/daftar panel): **"kertas & tinta"** dari warna maskot (tinta hitam, kertas krem, satu aksen merah kerah). Hindari teks gradien, emoji sebagai ikon, ikon pastel warna-warni, kartu identik yang melayang saat disentuh, dan hiasan yang berdenyut; pakai ikon garis SVG yang konsisten, judul serif sistem, dan garis tipis sebagai pemisah. Ikon (web official dan panel, kelas `tone-*`) berwarna **oranye di atas petak krem** (warna lonceng maskot), bukan warna-warni. Panel setelah login memakai palet yang sama, bukan biru; mode gelap hangat (`#101216`). Interaksi klik yang disukai pengguna: ikon kartu dan maskot "terbang" lalu kembali, logo berputar; semuanya mati bila pengguna memilih kurangi gerakan. Domain: kita hanya **penyedia subdomain** (`*.cat-server.my.id`); kami tidak menjual/mendaftarkan domain, domain milik pelanggan hanya bisa **disambungkan** (tulis begitu di semua teks publik).
- Jangan commit `.env`, kunci, atau kredensial.
