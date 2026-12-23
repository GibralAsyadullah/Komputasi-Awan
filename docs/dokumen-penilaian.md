# Dokumen untuk penilaian (4 pilar) dan persiapan klien pertama

> **Catatan jujur:** slide/materi Pak Iman tidak ada di repositori ini, jadi daftar di bawah disusun dari empat pilar
> yang sudah tercatat di `CLAUDE.md` dan `docs/skenario-demo.md`. **Cocokkan tiap baris dengan slide asli** dan tambahkan
> yang kurang. Kolom "Pemilik" diisi nama anggota kelompok.

## 1. Peta pilar → dokumen → status

| Pilar | Dokumen / bukti | Status | Lokasi / langkah | Pemilik |
|-------|-----------------|--------|------------------|---------|
| 1. Klien nyata | Daftar klien + bukti layanan berjalan (pesanan, tagihan lunas, website pelanggan, tangkapan layar) | Menunggu klien | Bagian 3 di bawah | _(nama)_ |
| 1. Klien nyata | Persetujuan klien menampilkan datanya saat sidang | Belum | Pesan WhatsApp singkat sudah cukup; simpan tangkapan layarnya | _(nama)_ |
| 2. Panel buatan sendiri | Kode sumber + PHPUnit, arsitektur, desain API, skema DB | Ada | `CLAUDE.md`, `backend/tests`, `docs/` | _(nama)_ |
| 2. Panel buatan sendiri | Skenario demo + pertanyaan penguji | Ada | `docs/skenario-demo.md` | _(nama)_ |
| 3. HAKI | Pendaftaran hak cipta program komputer "CatPanel" | **Belum** | Bagian 2 di bawah | _(nama)_ |
| 4. Web Official + price list | Company profile, price list, Syarat Layanan, Kebijakan Privasi | Ada | `web-official/` (`syarat.html`, `privasi.html`) | _(nama)_ |
| 4. Call center / SOP | SOP layanan pelanggan, template balasan | Ada | `docs/sop-call-center.md` | _(nama)_ |
| Operasional | Backup + uji pemulihan, panduan admin, setup server | Ada | `docs/backup.md`, `docs/panduan-admin.md`, `docs/setup-server.md` | _(nama)_ |

Yang masih perlu dipertimbangkan (tanyakan ke Pak Iman bila diminta): **SLA** ringkas (ketersediaan, waktu respon; waktu respon sudah ada di SOP),
dokumen **anggaran/biaya server** (listrik, domain, perangkat), dan **laporan akhir**.

## 2. HAKI: hak cipta program komputer

Software dilindungi sebagai **hak cipta (program komputer)**, bukan paten. Pendaftaran dilakukan online lewat layanan resmi
Direktorat Jenderal Kekayaan Intelektual (DJKI), **e-Hak Cipta**. **Periksa persyaratan dan tarif terbaru di situs resmi
DJKI sebelum mulai**, karena biaya dan formulir bisa berubah.

Yang umumnya perlu disiapkan (verifikasi di situs):
- Akun pemohon dan identitas semua pencipta (KTP/identitas lain), serta data pemegang hak cipta.
- **Judul** dan **uraian ciptaan** (draf di bawah).
- **Tanggal pengumuman pertama** (kapan pertama kali dipublikasikan, mis. saat panel tayang di `panel.cat-server.my.id`)
  dan **kota** pengumuman.
- **Contoh ciptaan**: untuk program komputer biasanya berupa tangkapan layar/cuplikan program atau berkas pendukung; siapkan juga
  PDF manual singkat.
- **Surat pernyataan** dan, bila pemegang hak berbeda dari pencipta, surat pengalihan hak (formatnya tersedia di situs).
- Bukti pembayaran biaya pendaftaran.

### Draf uraian ciptaan (sesuaikan)
- **Judul:** CatPanel: Panel Manajemen Shared Hosting.
- **Jenis ciptaan:** Program komputer.
- **Bahasa pemrograman / teknologi:** PHP 8.3 (tanpa framework), JavaScript murni, HTML/CSS, skrip Bash, MariaDB; berjalan di OpenLiteSpeed pada container LXD.
- **Uraian singkat:** CatPanel adalah panel web untuk mengelola layanan shared hosting. Admin membuat akun hosting
  terisolasi; pelanggan mendaftar sendiri, memesan paket, membayar dan mengunggah bukti, lalu mengelola website
  (file manager dengan editor dan tempat sampah, subdomain/domain, database MariaDB, akun FTP, versi PHP, DNS Cloudflare),
  melihat penggunaan, dan berkomunikasi lewat chat. Sistem menagih otomatis, menangguhkan layanan yang lewat jatuh tempo,
  mengirim notifikasi WhatsApp, mencatat seluruh aktivitas, dan menyajikan laporan grafik untuk admin.
- **Keunikan:** pemisahan lima lapis antar pelanggan; seluruh operasi sistem lewat skrip terbatas (tanpa eksekusi perintah dari string);
  panel berjalan tanpa framework sehingga ringan di satu PC server.
- **Pencipta:** nama-nama anggota kelompok sesuai kontribusi (isi).
- **Kota dan tanggal pengumuman pertama:** _(isi)_.

Simpan juga bukti pendukung kepemilikan: riwayat commit Git (siapa menulis apa dan kapan) dan tangkapan layar panel.

## 3. Menyiapkan klien nyata (Pilar 1)

1. **Pilih 1–3 calon klien nyata** (UMKM/teman usaha/organisasi kampus), bukan akun demo. Akun `user1`/`user2` tidak dihitung klien.
2. **Pelanggan mendaftar dan memesan sendiri** di `panel.cat-server.my.id` (supaya jejaknya ada di Pelanggan, Tagihan, dan Provisioning Logs). Bantu lewat WhatsApp sesuai `docs/sop-call-center.md`.
3. **Terima pembayaran sungguhan** (transfer/QRIS), konfirmasi di Tagihan, dan berikan Kwitansi dari menu Tagihan.
4. **Pasang websitenya** bersama klien (Files/ZIP) dan pastikan terbuka lewat HTTPS dari HP data seluler.
5. **Kumpulkan bukti:** tangkapan layar tagihan lunas, halaman Pelanggan/Akun Hosting (**samarkan data pribadi**), website klien, dan testimoni singkat (WhatsApp/surat).
6. **Minta izin tertulis** (cukup chat) untuk menampilkan nama website dan testimoninya saat sidang.
7. Pastikan Syarat Layanan dan Kebijakan Privasi di website terbuka, dan **rekening pembayaran** di `.env` sudah benar (`BILLING_BANK`, `BILLING_ACCOUNT_NO`, `BILLING_ACCOUNT_NAME`).
8. Sebelum klien pertama masuk: ganti password bawaan, uji pemulihan backup, dan pastikan **BIOS "Restore on AC Power Loss"** aktif (lihat `docs/backup.md` dan roadmap).
