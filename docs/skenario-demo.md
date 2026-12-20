# Skenario Demo Sidang — Cat-Server Hosting

Durasi target **± 18 menit** (cadangan 5 menit untuk tanya jawab). Semua alamat memakai domain asli
`cat-server.my.id`; sebaiknya didemokan dari **HP dengan data seluler** untuk membuktikan layanan bisa diakses dari internet,
bukan hanya dari jaringan rumah.

## A. Persiapan (H-1 dan 30 menit sebelum)

**H-1**
- [ ] PC server menyala dan stabil minimal 24 jam (BIOS *Restore on AC Power Loss = Power On*, IP statis).
- [ ] `https://cat-server.my.id`, `https://panel.cat-server.my.id`, `https://term.cat-server.my.id` terbuka dari HP (data seluler).
- [ ] Tunnel **Healthy** di Cloudflare Zero Trust, jam server benar (`timedatectl`).
- [ ] Backup terbaru ada: `sudo ls /var/backups/catpanel/` dan salinannya di laptop (`docs/backup.md`).
- [ ] Rekening di `.env` terisi (`BILLING_BANK`, `BILLING_ACCOUNT_NO`, `BILLING_ACCOUNT_NAME`) dan **QRIS** sudah diunggah di Tagihan.
- [ ] Password latihan sudah diganti, dan password baru dicatat di tempat aman (bukan di slide).
- [ ] Akun demo: admin, `user1` (website utama), `user2` (pelanggan contoh), serta satu pelanggan kosong untuk didaftarkan live.
- [ ] Gambar kecil (< 2 MB) untuk bukti bayar siap di HP/laptop, dan contoh `index.html` untuk diunggah.
- [ ] Rekam video demo penuh sebagai cadangan (lihat bagian F).

**30 menit sebelum**
- [ ] `lxc exec hosting-server -- catpanel-service status` → keempat service aktif.
- [ ] Hapus data uji lama (pelanggan/akun uji) agar daftar bersih.
- [ ] Buka tab: company profile, panel (admin), panel (jendela samaran untuk pelanggan), Web Terminal, phpMyAdmin.

## B. Alur demo

| # | Menit | Yang ditunjukkan | Yang dikatakan |
|---|-------|------------------|----------------|
| 1 | 0–2 | **Company profile** (`cat-server.my.id`): hero maskot, harga, FAQ. Buka dari HP data seluler. | Layanan nyata, bisa diakses publik lewat Cloudflare Tunnel tanpa IP publik. |
| 2 | 2–4 | **Daftar** pelanggan baru di panel, lengkapi profil. | Pelanggan mendaftar sendiri; ada pembatas percobaan dan password di-hash. |
| 3 | 4–6 | **Pesan** paket Starter, isi username (mis. `demo1`), lama 1 bulan. | Tagihan dibuat otomatis; subdomain gratis `demo1.cat-server.my.id`. |
| 4 | 6–8 | **Bayar**: tab QRIS/transfer, unggah bukti. | Pembayaran manual diverifikasi admin; bukti hanya JPG/PNG/WEBP ≤ 2 MB dan hanya bisa dibuka pemilik/admin. |
| 5 | 8–10 | Pindah ke jendela **admin** → Tagihan → **Konfirmasi**. Akun hosting + subdomain jadi otomatis. | Provisioning otomatis: user Linux, folder, pool PHP, vhost OpenLiteSpeed, semuanya lewat skrip ber-sudo terbatas. |
| 6 | 10–12 | Pelanggan: **Kelola** → Files (unggah `index.html`), buka `demo1.cat-server.my.id`, hapus file → **Tempat sampah** → pulihkan. | Website langsung online; penghapusan bisa dibatalkan 30 hari. |
| 7 | 12–14 | **Isolasi**: buat dulu password Web Terminal di *Layanan Saya → Password terminal*, lalu login Web Terminal sebagai `demo1`, coba `ls /home/user2` → ditolak. Buka `cat-server.my.id/uji-server.php` (batas proses/memori, `open_basedir`). | Lima lapis: container, user Linux, PAM limits, PHP per akun, DB & FTP terbatas. |
| 8 | 14–15 | Domain, Database (phpMyAdmin), FTP (FileZilla di jaringan LAN), Pemakaian. | Semua fitur dibatasi paket (domain/DB/FTP). |
| 9 | 15–17 | **Admin**: Dashboard (pendapatan, langganan), Pelanggan, Provisioning Logs; **Masuk sebagai** pelanggan. | Semua aksi tercatat (siapa, apa, kapan, berhasil/gagal); impersonate dicatat dan tidak bisa ubah password. |
| 10 | 17–18 | **Masa aktif**: majukan masa aktif akun `demo1` ke tanggal lampau, jalankan jadwal harian (perintah di bawah) → status **Ditangguhkan**, tagihan otomatis muncul; bayar → konfirmasi → aktif lagi. | Penagihan dan penangguhan otomatis; data tidak hilang. |

### Perintah untuk langkah 10 (di host `cat-server@cat-server`)
```bash
lxc exec hosting-server -- mysql catpanel_core -e "UPDATE tenants SET expires_at = CURDATE() - INTERVAL 5 DAY WHERE slug='demo1';"
lxc exec hosting-server -- runuser -u catpanel -- /usr/local/lsws/lsphp83/bin/php /var/www/CatPanel-app/backend/scripts/check-expiry.php
```
Hasil: baris `tagihan perpanjangan dibuat: INV-…` dan `ditangguhkan: demo1`.

### Bonus bila waktu tersisa
- **Backup**: `sudo ls /var/backups/catpanel/ && sudo cat /var/backups/catpanel/latest/info.txt`.
- **Upgrade paket** oleh pelanggan, **laporan pendapatan** + ekspor CSV, **lupa password** (antrean di halaman Pelanggan).

## C. Pemetaan ke pilar penilaian
| Pilar | Bukti dalam demo |
|-------|------------------|
| 1. Klien nyata | Pelanggan sungguhan di Tagihan/Pelanggan (isi sebelum sidang; belum ada bila belum ada klien). |
| 2. Panel buatan sendiri | Langkah 2–10 seluruhnya (PHP native, tanpa framework, ber-tes PHPUnit). |
| 3. HAKI | Dokumen HAKI (belum dibuat; lihat daftar tugas). |
| 4. Web Official + price list | Langkah 1 dan Area Klien (daftar paket, pesan, bayar). |

## D. Kemungkinan pertanyaan penguji
- **Mengapa LXD, bukan Docker/VM?** Container sistem penuh yang ringan (RAM 8 GB cukup), isolasi kernel namespace + batas CPU/RAM/disk ZFS, mengikuti acuan Pak Iman.
- **Bagaimana satu pelanggan tidak bisa mengintip lainnya?** Lima lapis (lihat langkah 7); setiap akun punya user Linux, PHP (SuEXEC + `open_basedir`), database, dan FTP sendiri.
- **Bagaimana panel aman dari injeksi perintah?** Tanpa `exec`/`shell_exec`; hanya `proc_open` berbentuk array ke skrip `catpanel-*` yang divalidasi ulang dan didaftarkan di sudoers; password lewat stdin, bukan argumen.
- **Bagaimana kalau server mati/disk rusak?** Backup harian (DB + file + snapshot LXD mingguan, simpan 7 hari) dengan uji pemulihan; salinan luar ke laptop (`docs/backup.md`).
- **Bagaimana penagihan?** Invoice otomatis 7 hari sebelum jatuh tempo, masa tenggang 3 hari, lalu penangguhan; pembayaran dikonfirmasi admin.
- **Batas skala?** Satu PC (4 core, ±5 GB RAM container); berikutnya VPS (Tahap 3.0) atau menambah node.

## E. Urutan darurat bila ada yang gagal saat demo
| Masalah | Langkah cepat |
|---------|---------------|
| Situs tidak terbuka dari internet | Cek tunnel di Cloudflare (Healthy?), lalu `sudo systemctl status cloudflared` di host. |
| Panel error saat bayar/unggah | `tail -n 30 /usr/local/lsws/logs/stderr.log` di container; izin `backend/storage` harus `catpanel:catpanel`. |
| Akun baru tidak terbentuk | Tagihan → Provisioning Logs: baca pesan gagalnya; jalankan ulang Konfirmasi (aman diulang). |
| Jam server melenceng | `timedatectl`; sinkronkan NTP. |

## F. Rencana cadangan
- Rekaman video demo penuh (layar + suara) disimpan di laptop dan flashdisk.
- Tangkapan layar tiap langkah di slide cadangan.
- Bila internet ruangan bermasalah: pakai HP sebagai hotspot untuk laptop demo. Alamat container (`10.153.204.10`) hanya terjangkau dari PC server sendiri, jadi bukan cadangan untuk laptop lain.
