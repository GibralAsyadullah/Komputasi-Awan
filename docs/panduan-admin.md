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

## Backup dan pemulihan
Backup harian berjalan di **host** (database + file, disimpan 7 hari, snapshot mingguan): `docs/backup.md`.
File yang dihapus pelanggan lewat Files masuk **Tempat sampah** (30 hari) dan bisa dipulihkan sendiri oleh pelanggan.

## Keamanan singkat
- Jangan membagikan `.env`, token Cloudflare, token WhatsApp, atau client secret Google. Bila sempat terkirim ke chat/screenshot, buat ulang (rotasi) kuncinya.
- Ganti password bawaan Tahap 1.1 (`catpanel_admin`, akun uji) sebelum presentasi.
- Folder backup dan bukti pembayaran berisi data pribadi: jangan dibagikan.
