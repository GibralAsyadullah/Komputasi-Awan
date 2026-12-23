# Panduan Admin CatPanel (operasional harian)

Ringkasan tugas rutin admin dan cara menyelesaikan masalah umum. Untuk pemasangan awal lihat
`docs/setup-server.md`; untuk SOP layanan pelanggan lihat `docs/sop-call-center.md`.

## Rutinitas harian
| Tugas | Di mana | Catatan |
|-------|---------|---------|
| Verifikasi pembayaran | **Tagihan** (lencana angka = menunggu verifikasi) | Buka bukti, cek nominal, **Konfirmasi** (akun dibuat/diperpanjang otomatis) atau **Tolak** dengan catatan yang jelas |
| Balas chat | **Chat Pelanggan** (lencana = pesan belum dibaca) | Notifikasi WhatsApp ke admin bila `WA_NOTIFY=1` (`docs/notifikasi-wa.md`) |
| Pantau langganan | **Dashboard → Langganan bulanan** | Akun internal/demo (user1, user2) tidak dihitung |
| Cek kesehatan server | **Service Stack** dan Dashboard | 4 service harus berjalan; restart hanya bila perlu |
| Pelanggan lupa password | **Pelanggan** (antrean lupa password) | Pastikan identitas lewat WhatsApp, lalu **Reset password** (tampil sekali) |

## Pesan otomatis
Chat → **Template pesan otomatis**: daftar, pesanan, bukti dikirim, konfirmasi, penolakan, tagihan perpanjangan,
dan penangguhan. Bisa dimatikan per peristiwa atau diubah isinya (placeholder `{nama}`, `{invoice}`, dst).

## Memperbarui panel di server
Di container `hosting-server`:
```bash
cd /root/Komputasi-Awan && git pull
bash server/install-panel.sh panel.cat-server.my.id      # migrasi database, cron, sudoers (aman diulang)
bash server/deploy-web-official.sh                       # hanya bila web-official berubah
```
Lalu **Ctrl+F5** di browser (berkas statis diberi penanda versi otomatis).

## Masalah umum
| Gejala | Penyebab biasa | Tindakan |
|--------|----------------|----------|
| Tombol Google tidak muncul | `GOOGLE_*` belum diisi di `.env` | `docs/login-google.md` |
| Pesan WhatsApp tidak masuk | Token/nomor salah, perangkat Fonnte terputus | Akun Saya → **Kirim pesan tes**; lihat Provisioning Logs (`chat.notify`) |
| Halaman DNS "Cloudflare belum dikonfigurasi" | `CF_*` belum diisi | Opsional; subdomain tetap jalan lewat rute wildcard tunnel |
| Pelanggan tidak bisa FTP | FTP hanya di jaringan lokal server | Arahkan ke Files + unggah ZIP + editor |
| Unggahan > 64 MB gagal | Batas panel | Unggah per bagian atau minta admin memindahkan lewat Web Terminal |
| Domain milik pelanggan belum tersambung | Nameserver belum ke Cloudflare kita | `docs/domain-sendiri.md` |
| Tampilan tidak berubah setelah update | Cache browser/Cloudflare | Ctrl+F5; pastikan `install-panel.sh` selesai tanpa error |

## Cadangan website untuk pelanggan
Di **Files** ada tombol **Unduh cadangan**: seluruh isi `public_html` diunduh sebagai satu berkas ZIP (maksimal 500 MB / 40.000 berkas, 1 kali per 2 menit per layanan; symlink dilewati dan tidak pernah mengikuti ke luar folder). Tercatat di Provisioning Logs (`file.backup`). **Database tidak ikut**: ekspor lewat phpMyAdmin. Ini cadangan mandiri pelanggan; backup harian server tetap berjalan (`docs/backup.md`).

## Halaman Laporan (admin)
Menu **Laporan** menampilkan grafik: pendapatan per bulan (bertumpuk menurut pesanan baru, perpanjangan, upgrade, topping), pelanggan dan layanan baru per bulan, komposisi paket (donat), status tagihan, dan aktivitas provisioning 14 hari terakhir. Rentang bisa 6, 12, atau 24 bulan. Arahkan kursor (atau Tab) ke batang/bulan untuk rinciannya. Tombol **Cetak laporan** membuat tampilan cetak/PDF tanpa menu; **Ekspor** mengunduh tagihan lunas (CSV). Akun internal/demo tidak dihitung sebagai pendapatan atau pertumbuhan. Data dari `GET /reports/revenue` dan `GET /reports/overview`; grafiknya SVG murni (tanpa pustaka).

## Versi PHP per layanan (7.4, 8.1, 8.3, 8.4, 8.5, 8.6)
Pelanggan memilih versi PHP di menu **Alamat Website → Versi PHP layanan ini** (admin juga bisa untuk layanan mana pun). Pilihan berlaku untuk **semua website di layanan itu** dan domain yang ditambahkan sesudahnya. Bawaan 8.3.

Pasang versi tambahan sekali saja di container (8.3 sudah ada dari Tahap 1.1):
```bash
bash server/install-php-versions.sh          # tanpa argumen: 7.4 dan 8.1; atau sebut yang diinginkan: ... 84 85 86
/usr/local/lsws/lsphp74/bin/php -m | grep -iE "pdo_mysql|mbstring|curl|zip"
```
Dari baris perintah: `catpanel-php-version <akun> <74|81|83|84|85|86>` (atau `show`). Skrip hanya mengubah baris `path` di vhost milik akun itu, mengecek konfigurasi OpenLiteSpeed, dan mengembalikan semuanya bila gagal. Bila versi belum terpasang, panel menampilkan galat dan versi lama tetap dipakai. PHP 7.4 dan 8.1 sudah tidak menerima pembaruan keamanan; panel memberi peringatan sebelum dipilih. Pasang hanya versi yang benar-benar dipakai pelanggan (RAM container terbatas); semua versi tersedia di repositori LiteSpeed. Tiap versi menambah RAM hanya saat ada website yang memakainya.

## Widget WhatsApp di company profile
Tombol "Tanya via WhatsApp" membuka panel lima topik (paket dan harga, website bermasalah, pembayaran, domain sendiri, butuh fitur lain). Tiap topik membuka WhatsApp dengan pesan yang sudah terisi, ditambah tautan Daftar dan Chat di panel. Statusnya menyala hijau pada jam layanan **Senin–Sabtu 08.00–21.00 WIB** (dihitung dari waktu WIB di browser pengunjung, bukan jam perangkat), di luar itu tertulis "dibalas mulai 08.00 WIB". Nomor, topik, dan teks pesan ada di blok `wa-widget` pada `web-official/index.html`; jam layanan di `web-official/assets/site.js`.

## Topping (database, domain, disk tambahan)
Pelanggan membeli sendiri di **Layanan Saya → Topping** (atau tombol di halaman Database dan Domain saat batas tercapai): database Rp5.000, domain Rp5.000, dan disk Rp3.000 per GB, semuanya per bulan dan maksimal 10 tambahan per jenis per layanan. **Disk tambahan menaikkan kuota yang ditampilkan dan kuota akun FTP yang dibuat sesudahnya (`-N` Pure-FTPd); akun FTP lama tidak berubah dan unggahan lewat web belum dipaksa oleh kuota.** Hanya satu tagihan topping yang boleh terbuka per layanan pada satu waktu; dialog topping menampilkannya sebagai peringatan. Biaya dihitung prorata untuk sisa masa aktif, jadi tagihan baru bertipe **Topping** muncul di menu Tagihan. **Batas database bertambah setelah Anda mengonfirmasi pembayaran.** Topping otomatis ikut tagihan perpanjangan (jumlahnya tertulis di deskripsi tagihan) dan masuk ke pendapatan bulanan. Pelanggan boleh mengurangi topping kapan saja selama database yang terpakai masih muat; tidak ada pengembalian dana. Harga dan batas diatur di `backend/src/Support/Plans.php` (`ADDONS`). Setelah `git pull` jalankan `install-panel.sh` agar migrasi 021 dan 022 terpasang.

## Lupa password pelanggan
Pelanggan mengatur ulang sendiri: **Lupa password?** di halaman masuk → kode 6 digit dikirim ke WhatsApp yang terdaftar di akunnya (berlaku 10 menit) → password baru. Tanpa admin. Syaratnya WhatsApp aktif dengan driver Fonnte (`WA_NOTIFY=1`, `docs/notifikasi-wa.md`); `WA_NOTIFY_CUSTOMERS` tidak perlu. Bila WhatsApp mati atau pelanggan tanpa nomor yang valid, permintaan masuk **antrean admin** (menu Pelanggan) seperti dulu. Riwayat pengiriman ada di Provisioning Logs (`auth.reset_code`, `auth.password_reset`). Kasus umum: kode tidak datang karena nomor di profil salah → admin mengatur ulang lewat tombol Reset password di Pelanggan.

## Peringatan otomatis ke WhatsApp admin
Cron di container memeriksa **tiap 5 menit**: 4 service stack, database panel, disk (batas 85%), dan memori (batas 92%). Pesan WhatsApp dikirim ke `WA_ADMIN_NUMBER` **hanya saat status berubah** (masalah muncul atau pulih) dan diulang tiap 6 jam bila belum selesai. Backup harian yang gagal, atau salinan luar PC yang gagal, juga dikabari. Pengaturan di `.env` (semua opsional): `HEALTH_ALERT=0` untuk mematikan, `HEALTH_DISK_PCT`, `HEALTH_MEM_PCT`, `HEALTH_REPEAT_HOURS`. Log: `/var/log/catpanel-health.log`. Syaratnya notifikasi WhatsApp sudah aktif (`docs/notifikasi-wa.md`).

**Batasnya:** pemeriksa ini berjalan di dalam server, jadi **tidak bisa mengabari bila seluruh PC mati** (listrik padam, internet putus). Untuk itu pasang pemantau dari luar yang gratis, mis. UptimeRobot atau Better Stack: tambahkan monitor HTTPS untuk `https://panel.cat-server.my.id/api/v1/health` dan `https://cat-server.my.id`, lalu arahkan peringatannya ke email/HP Anda. Idealnya PC juga memakai UPS dan BIOS diatur "Restore on AC Power Loss".

## Memeriksa dukungan Laravel / framework PHP
Jalankan sekali di container untuk memastikan extension yang dibutuhkan Laravel ada:
```bash
/usr/local/lsws/lsphp83/bin/php -m | grep -iE "pdo_mysql|mysqli|mbstring|xml|curl|zip|openssl|fileinfo|tokenizer|ctype|bcmath|intl|gd"
```
Yang minimal harus muncul: `pdo_mysql`, `mbstring`, `xml`, `curl`, `zip`, `openssl`, `fileinfo`, `tokenizer`, `ctype`. Bila ada yang kurang: `apt install lsphp83-mysql lsphp83-common lsphp83-curl lsphp83-intl` lalu `lswsctrl restart`. Catatan: `exec`, `proc_open`, dan `shell_exec` sengaja dimatikan di vhost pelanggan (jangan dilonggarkan), jadi artisan/composer/queue tidak bisa dijalankan pelanggan; panduan untuk pelanggan ada di menu Bantuan.

**Hasil uji Laravel 13 (di sandbox, PHP 8.3 dengan `open_basedir` + `disable_functions` yang sama seperti vhost pelanggan, MariaDB):** halaman utama, koneksi database, sesi dan cache (driver `file`) berjalan; `.env` tidak bisa dibuka dari web (404); ZIP hasil `composer install --no-dev` setelah folder tests/docs dibuang ±30 MB dan 9.903 entri (batas panel 10.000), ekstrak 0,9 detik. Dua kegagalan yang pasti terjadi bila panduan dilewati: `APP_KEY` kosong dan sesi/cache `database` tanpa tabel (keduanya 500, tercatat di `storage/logs/laravel.log`). **Dicek di server asli (22 Des 2026):** user akun (`user2`) bisa menjalankan `/usr/local/lsws/lsphp83/bin/php` (PHP 8.3.37 CLI) dan menulis ke `public_html`; file hasil ekstrak panel mendapat ACL default `u:<akun>:rwX` sehingga `storage/` bisa ditulis. Perintah `php` tanpa path **tidak ada** (pelanggan harus memakai path lengkap). Belum dicoba: login Web Terminal (ttyd) sebagai pelanggan lalu menjalankan `artisan` sungguhan, dan batas `nproc/as` PAM terhadap `artisan migrate`.

## Batas PHP website pelanggan
Bawaan lsphp terlalu kecil untuk WordPress dan aplikasi dengan fitur unggah (`upload_max_filesize` 2 MB, `post_max_size` 8 MB, `memory_limit` 128 MB). Template vhost pelanggan sekarang menetapkan **unggah 64 MB, `post_max_size` 70 MB, `memory_limit` 256 MB, `max_execution_time` 60 detik** (di bawah batas 100 MB Cloudflare dan `memHardLimit` 512 MB). `install-panel.sh` (langkah 4b) menerapkannya juga ke vhost yang sudah ada, termasuk vhost manual Tahap 1.1, lalu menguji konfigurasi dan membatalkannya sendiri bila tidak valid. `open_basedir` dan `disable_functions` tidak diubah. Ekstensi PHP terverifikasi di server: mysqli, pdo_mysql, gd, imagick, intl, mbstring, exif, zip, curl, bcmath, soap, sodium, sqlite3, opcache.

## Log website pelanggan
Di panel hosting: **Domain → tombol Log** menampilkan log error atau akses terakhir (100–500 baris) untuk domain itu. Berguna saat pelanggan melapor halaman putih atau error 500. Admin dan pemilik layanan bisa membukanya.

## Backup dan pemulihan
Backup harian berjalan di **host** (database + file, disimpan 7 hari, snapshot mingguan) dan bisa disalin otomatis ke luar PC lewat rclone: `docs/backup.md`.
File yang dihapus pelanggan lewat Files masuk **Tempat sampah** (30 hari) dan bisa dipulihkan sendiri oleh pelanggan.

## Keamanan singkat
- Jangan membagikan `.env`, token Cloudflare, token WhatsApp, atau client secret Google. Bila sempat terkirim ke chat/screenshot, buat ulang (rotasi) kuncinya.
- Ganti password bawaan Tahap 1.1 (`catpanel_admin`, akun uji) sebelum presentasi.
- Folder backup dan bukti pembayaran berisi data pribadi: jangan dibagikan.
