# Komputasi-Awan

Final project Komputasi Awan: panel web hosting mini (PHP native, Linux murni tanpa Docker)
untuk 2 pelanggan di 1 mini PC (i5 gen 4, 4 thread).

- Panduan tim & aturan kode: [CLAUDE.md](CLAUDE.md)
- Setup mini PC / VM Ubuntu: [docs/setup-mini-pc.md](docs/setup-mini-pc.md)
- Jalankan backend di laptop: [docs/menjalankan-backend-lokal.md](docs/menjalankan-backend-lokal.md)

## Mulai cepat (Ubuntu Server 24.04)

```bash
sudo bash server/setup-server.sh panel.domainkita.com
sudo minihost-tenant-create tenant1
sudo minihost-domain-add tenant1 tokokopi.test
curl -H "Host: tokokopi.test" http://127.0.0.1/
```
