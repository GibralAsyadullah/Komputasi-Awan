# Komputasi-Awan

Final project Komputasi Awan (UBP Karawang): layanan shared hosting dengan panel buatan sendiri (PHP native),
mengikuti acuan Pak Iman (LXD + OpenLiteSpeed + MariaDB + Pure-FTPd + ttyd + Cloudflare Tunnel)
di 1 PC server (i5 gen 4, 8 GB RAM, 128 GB SSD).

- Panduan tim & aturan kode: [CLAUDE.md](CLAUDE.md)
- Setup PC server: [docs/setup-server.md](docs/setup-server.md)
- Jalankan backend di laptop: [docs/menjalankan-backend-lokal.md](docs/menjalankan-backend-lokal.md)
- Backup & pemulihan: [docs/backup.md](docs/backup.md)
- Skenario demo sidang: [docs/skenario-demo.md](docs/skenario-demo.md)
- SOP Call Center: [docs/sop-call-center.md](docs/sop-call-center.md)
- Dokumen penilaian dan persiapan klien pertama (HAKI, klien nyata): [docs/dokumen-penilaian.md](docs/dokumen-penilaian.md)
- Maskot 3D company profile: [docs/maskot-3d.md](docs/maskot-3d.md)
- Domain milik pelanggan (tokoku.com): [docs/domain-sendiri.md](docs/domain-sendiri.md)
- Notifikasi chat ke WhatsApp: [docs/notifikasi-wa.md](docs/notifikasi-wa.md)
- Masuk/daftar dengan Google: [docs/login-google.md](docs/login-google.md)
- Panduan admin (operasional harian): [docs/panduan-admin.md](docs/panduan-admin.md)

Isi repo:
- `backend/` REST API (PHP native): tenant, files, domain, DNS, database, service stack, FTP, provisioning logs
- `frontend/` panel web (HTML + CSS + JavaScript murni)
- `server/` skrip yang dijalankan di container `hosting-server`: `install-panel.sh` + otomasi `catpanel-*`

## Mulai cepat di laptop (mode dryrun)

```bash
cp .env.example .env              # isi DB_*
cd backend && php scripts/migrate.php && php scripts/create-user.php admin admin
php -S localhost:8000 -t public public/index.php
```

Di terminal kedua, dari root repo:

```bash
php -S localhost:5500 -t frontend
```

Buka http://localhost:5500

## Di server (acuan Pak Iman: Ubuntu Host → LXD `hosting-server` → OpenLiteSpeed)

Ikuti [docs/setup-server.md](docs/setup-server.md): Tahap 1.1 dan 1.2 sesuai materi, lalu di dalam container:

```bash
bash server/install-panel.sh panel.domainanda.my.id
```
