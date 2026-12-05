# Komputasi-Awan

Final project Komputasi Awan: panel web hosting mini (PHP native) untuk 2 pelanggan
di 1 mini PC. Panduan lengkap untuk tim ada di [CLAUDE.md](CLAUDE.md).

## Mulai cepat (tahap 1)

Butuh Docker + Docker Compose.

```bash
cp .env.example .env    # isi semua password
docker compose --env-file .env -f infra/docker-compose.yml up -d --build
```

- tenant1 → http://localhost:8081
- tenant2 → http://localhost:8082

Halaman tersebut menampilkan versi PHP, koneksi ke database tenant, dan uji isolasi.
