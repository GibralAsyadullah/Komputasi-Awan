# Komputasi-Awan

Final project Komputasi Awan: panel web hosting mini (PHP native, Linux murni tanpa Docker)
untuk 2 pelanggan di 1 mini PC (i5 gen 4, 4 thread).

- Panduan tim & aturan kode: [CLAUDE.md](CLAUDE.md)
- Setup mini PC / VM Ubuntu: [docs/setup-mini-pc.md](docs/setup-mini-pc.md)
- Jalankan backend di laptop: [docs/menjalankan-backend-lokal.md](docs/menjalankan-backend-lokal.md)

Isi repo:
- `backend/` REST API (PHP native): tenant, files, domain, DNS, database, service stack, FTP, provisioning logs
- `frontend/` panel web (HTML + CSS + JavaScript murni)
- `server/` skrip setup mini PC dan provisioning (`minihost-*`)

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

## Di mini PC (Ubuntu Server 24.04, mode live)

```bash
sudo bash server/setup-server.sh panel.domainkita.com
sudo bash server/deploy-panel.sh
sudo -u panel php /opt/minihost/backend/scripts/create-user.php admin admin
```
