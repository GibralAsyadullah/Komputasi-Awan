# SOP Call Center — Cat-Server Hosting

Dokumen ini mengatur cara tim melayani pelanggan lewat **WhatsApp 0812-8520-1568**.

## 1. Identitas layanan
| Hal | Ketentuan |
|-----|-----------|
| Kanal resmi | WhatsApp 0812-8520-1568 (tombol di company profile dan footer) |
| Jam layanan | Senin–Sabtu, 08.00–21.00 WIB |
| Target respon pertama | ≤ 15 menit pada jam layanan; di luar jam dijawab di jam buka berikutnya (gunakan balasan otomatis, template T1) |
| Target penyelesaian | Pertanyaan umum: seketika · verifikasi pembayaran: ≤ 1×24 jam · gangguan teknis: ≤ 4 jam kerja |
| Bahasa | Indonesia, sopan, singkat, dan jelas |

## 2. Peran
| Peran | Tugas | Penanggung jawab |
|-------|-------|------------------|
| **Petugas Call Center (L1)** | Menjawab pertanyaan, memandu pendaftaran/pemesanan, mencatat tiket, verifikasi identitas | _(nama)_ |
| **Admin Teknis (L2)** | Konfirmasi pembayaran, reset password, aktivasi/penangguhan akun, penanganan gangguan server | _(nama)_ |
| **Penanggung jawab (L3)** | Keputusan di luar SOP (refund, pengecualian, insiden besar) | _(nama)_ |

## 3. Prosedur per jenis permintaan

### A. Tanya paket, harga, fitur
1. Sapa dan tanyakan kebutuhan (blog, portofolio, toko online).
2. Rekomendasikan: **Starter** (Rp20.000/bln, 1 GB, 1 domain) atau **Bisnis** (Rp45.000/bln, 5 GB, 3 domain). Langganan 12 bulan bayar 10 bulan.
3. Kirim tautan: `https://cat-server.my.id/#harga` dan `https://panel.cat-server.my.id/#register`. Template T2.

### B. Membantu mendaftar dan memesan
1. Pelanggan daftar di Area Klien (nama, username, WhatsApp, email, password minimal 8 karakter).
2. Menu **Pesan Layanan**: pilih paket, username layanan (menjadi subdomain `username.cat-server.my.id`), lama berlangganan.
3. Tagihan terbit; jelaskan cara bayar (QRIS atau transfer) dan unggah bukti. Template T3.

### C. Verifikasi pembayaran (L2)
1. Buka **Tagihan** → filter **Perlu diverifikasi**; periksa bukti.
2. Cocokkan **nominal**, **tanggal**, dan **nama pengirim** dengan mutasi rekening/e-wallet.
3. Sesuai → **Konfirmasi**: akun hosting dan subdomain dibuat otomatis. Kabari pelanggan (template T4), dan ingatkan membuat password Web Terminal di menu *Layanan Saya*.
4. Tidak sesuai → **Tolak** dengan alasan jelas (nominal kurang, bukti buram, dst.); pelanggan bisa kirim ulang. Template T5.
5. Target: selesai ≤ 1×24 jam sejak bukti diunggah.

### D. Lupa password
1. Pelanggan memakai **Lupa password?** di halaman masuk (atau menghubungi WhatsApp); permintaan muncul di **Pelanggan** → *Permintaan reset password*.
2. **Verifikasi identitas** lewat WhatsApp: nama lengkap, username, email terdaftar, dan pastikan nomor pengirim sama dengan nomor yang terdaftar. Bila ragu, **jangan reset**.
3. Klik **Reset password** (admin), kirim password sementara, minta segera diganti di **Profil**. Template T6.
4. Jangan pernah meminta password lama pelanggan.

### E. Website tidak bisa dibuka
1. Minta alamat website, waktu kejadian, dan pesan error (tangkapan layar).
2. Cek di panel: status layanan (**Ditangguhkan**? masa aktif?), Provisioning Logs, dan **Service Stack** (OpenLiteSpeed/MariaDB berjalan?).
3. Ditangguhkan karena masa aktif → arahkan ke **Tagihan** untuk perpanjang (data aman). Template T7.
4. Masalah di sisi server → eskalasi ke L2 (bagian 5). Masalah di kode pelanggan (error PHP, database salah) → bantu arahkan ke File Manager/phpMyAdmin.

### F. Perpanjangan dan keterlambatan
1. Tagihan perpanjangan dibuat otomatis **7 hari** sebelum masa aktif habis.
2. Masa tenggang **3 hari** setelah jatuh tempo; setelah itu layanan ditangguhkan (website tidak bisa dibuka, **data tetap utuh**).
3. Setelah pembayaran dikonfirmasi, layanan aktif kembali. Admin dapat mengirim pengingat lewat tombol **Ingatkan via WA** di Dashboard → Langganan bulanan. Template T8.

### G. Upgrade paket
Pelanggan memilih **Upgrade paket** di *Layanan Saya*; biaya = selisih harga × sisa hari ÷ 30 (dibulatkan Rp1.000). Paket berubah setelah pembayaran dikonfirmasi; masa aktif tetap.

### H. Permintaan penghapusan akun atau data (L2 + L3)
Hanya setelah verifikasi identitas dan **konfirmasi tertulis** pelanggan. Beri tahu bahwa penghapusan permanen. Admin menghapus lewat *Akun Hosting*; backup harian berusia ≤ 7 hari masih memuat datanya sampai terhapus otomatis.

### I. Gangguan server (insiden)
1. L2 memastikan penyebab dan perkiraan pulih; L1 mengirim pengumuman singkat ke pelanggan terdampak (template T9).
2. Setelah pulih, kabari dan catat penyebab serta perbaikan.

## 4. Template pesan WhatsApp
**T1 — Di luar jam layanan**: "Halo, terima kasih sudah menghubungi Cat-Server Hosting. Layanan kami Senin–Sabtu 08.00–21.00 WIB. Pesan Anda kami balas begitu jam layanan dimulai."

**T2 — Info paket**: "Halo Kak {nama}, kami punya dua paket: Starter Rp20.000/bln (1 GB, 1 domain) dan Bisnis UMKM Rp45.000/bln (5 GB, 3 domain). Rincian dan pendaftaran: https://cat-server.my.id/#harga. Ada yang ingin ditanyakan?"

**T3 — Cara bayar**: "Setelah memesan, tagihan muncul di menu Tagihan. Bayar lewat QRIS atau transfer sesuai nominal, lalu unggah foto bukti di tagihan yang sama. Kami verifikasi maksimal 1×24 jam."

**T4 — Layanan aktif**: "Halo Kak {nama}, pembayaran {nomor tagihan} sudah kami konfirmasi dan layanan {alamat website} sudah aktif. Kelola di https://panel.cat-server.my.id → Layanan Saya → Kelola. Butuh bantuan? Balas pesan ini."

**T5 — Bukti ditolak**: "Halo Kak {nama}, bukti pembayaran {nomor tagihan} belum bisa kami konfirmasi karena {alasan}. Silakan unggah ulang bukti yang sesuai di menu Tagihan. Terima kasih."

**T6 — Reset password**: "Halo Kak {nama}, identitas Anda sudah kami verifikasi. Password sementara: {password}. Segera login dan ganti di menu Profil. Jangan bagikan password ini ke siapa pun."

**T7 — Layanan ditangguhkan**: "Halo Kak {nama}, layanan {alamat website} sedang ditangguhkan karena masa aktif habis. Data Anda aman. Perpanjang di menu Tagihan, dan layanan aktif kembali setelah pembayaran kami konfirmasi."

**T8 — Pengingat perpanjangan**: "Halo Kak {nama}, layanan {alamat website} berakhir pada {tanggal}. Tagihan perpanjangan sudah tersedia di https://panel.cat-server.my.id/#billing. Terima kasih."

**T9 — Gangguan**: "Mohon maaf, saat ini layanan Cat-Server sedang mengalami gangguan. Tim kami sedang menangani, perkiraan pulih {waktu}. Data Anda aman. Kami kabari begitu normal kembali."

## 5. Eskalasi
| Kondisi | Naik ke | Batas waktu |
|---------|---------|-------------|
| Bukti pembayaran belum terverifikasi | L2 | segera setelah diterima |
| Website pelanggan mati, layanan tidak ditangguhkan | L2 | ≤ 30 menit |
| Banyak pelanggan melapor serentak / server mati | L2 → L3 | segera |
| Permintaan refund atau pengecualian aturan | L3 | ≤ 1×24 jam |
| Dugaan penyalahgunaan (spam, peretasan) | L2 → L3 | segera; tangguhkan akun bila perlu |

## 6. Pencatatan tiket
Catat setiap permintaan (spreadsheet bersama atau kolom **Catatan** di halaman Pelanggan untuk riwayat singkat):

| Tanggal & jam | Nama / username | Kategori (A–I) | Ringkasan | Status (baru / diproses / selesai) | Penanggung jawab | Waktu selesai |
|---|---|---|---|---|---|---|

Aksi teknis tercatat otomatis di **Provisioning Logs** (siapa, apa, kapan, berhasil/gagal).

## 7. Aturan keamanan dan etika
- **Jangan** meminta atau menyimpan password pelanggan; password sementara hanya dikirim setelah verifikasi identitas dan wajib diganti.
- Bukti pembayaran dan data pelanggan bersifat pribadi: jangan dibagikan atau diunggah ke tempat umum.
- Jangan menjanjikan hal di luar paket (kuota, domain, uptime tertentu).
- Tidak ada pengecualian aturan tanpa persetujuan L3.
- Tutup setiap percakapan dengan menanyakan apakah masih ada yang bisa dibantu.

## 8. Indikator kinerja
Waktu respon pertama, waktu penyelesaian, jumlah tiket per kategori, dan kepuasan pelanggan (tanya "Sudah terbantu?" di akhir). Tinjau mingguan dan perbaiki template/FAQ bila ada pertanyaan yang berulang.
