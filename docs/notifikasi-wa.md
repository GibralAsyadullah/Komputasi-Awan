# Notifikasi chat ke WhatsApp

Saat **pelanggan menulis di Chat**, panel otomatis mengirim WhatsApp ke **nomor admin** (berisi nama pelanggan,
cuplikan pesan, dan tautan ke panel). Opsional: **pelanggan dikabari saat admin membalas** (tanpa isi pesan).

Pengiriman memakai **gateway pihak ketiga** (bukan API resmi Meta). Kredensial hanya ada di `.env` server.

| | Fonnte | CallMeBot |
|--|--------|-----------|
| Biaya | berbayar/paket (cek fonnte.com) | gratis, untuk notifikasi ke nomor sendiri |
| Ke admin | ya | ya |
| Ke pelanggan | ya (`WA_NOTIFY_CUSTOMERS=1`) | **tidak** (hanya ke nomor yang mengaktifkan API key) |
| Cara kerja | nomor pengirim dihubungkan lewat QR (seperti WhatsApp Web) | bot mengirim ke nomor Anda |

> **Risiko**: gateway semacam ini tidak resmi. Nomor pengirim Fonnte adalah nomor WhatsApp biasa yang
> dihubungkan seperti WhatsApp Web; bila dipakai massal, nomor bisa dibatasi WhatsApp. Pakai **nomor khusus**
> (bukan nomor pribadi) dan biarkan jeda notifikasi bawaan aktif. Jalur resmi (WhatsApp Cloud API) butuh
> verifikasi bisnis Meta dan template pesan; belum disediakan panel.

## Pasang

1. **Siapkan gateway**
   - *Fonnte*: daftar di fonnte.com, tambahkan perangkat (nomor pengirim), pindai QR, salin **token** perangkat.
   - *CallMeBot*: ikuti petunjuk aktivasi di callmebot.com (menambah kontak bot dan mengirim pesan aktivasi)
     sampai mendapat **API key** untuk nomor admin. Nomor bot bisa berubah, jadi ikuti halaman resminya.
2. Di container `hosting-server`, edit `/var/www/CatPanel-app/.env`:

   ```ini
   WA_NOTIFY=1
   WA_PROVIDER=fonnte            # atau callmebot
   WA_TOKEN=token_atau_apikey
   WA_ADMIN_NUMBER=081234567890
   WA_NOTIFY_CUSTOMERS=0         # 1 = kabari pelanggan saat dibalas (hanya Fonnte)
   WA_INCLUDE_PREVIEW=1          # 0 = jangan kirim cuplikan pesan ke WhatsApp
   WA_COOLDOWN_MIN=10            # jeda antar notifikasi per percakapan
   ```
3. Container harus bisa membuka `https://api.fonnte.com` / `https://api.callmebot.com` (internet keluar).
4. Di panel: **Akun Saya → Notifikasi WhatsApp → Kirim pesan tes**. Bila pesan sampai, selesai.

Bila gagal, galatnya muncul di toast dan tercatat di **Provisioning Logs** (aksi `notify.test` / `chat.notify`).

## Aturan notifikasi

- Pesan pelanggan pertama memicu WhatsApp ke admin. Pesan berikutnya dari pelanggan yang sama **tidak**
  memicu lagi selama jeda (`WA_COOLDOWN_MIN`) berjalan **dan** admin belum membalas. Setelah admin membalas,
  pesan pelanggan berikutnya memicu notifikasi baru.
- Sebaliknya untuk pelanggan: dikabari saat balasan admin pertama, lalu jeda sampai pelanggan membalas.
- Notifikasi dikirim **setelah** respons chat sampai ke pengguna, jadi chat tidak melambat. Bila gateway
  gagal, chat tetap berjalan dan kegagalan dicatat.
- Admin yang sedang "masuk sebagai" pelanggan tidak bisa mengirim chat, jadi tidak memicu notifikasi palsu.
- Nomor pelanggan diambil dari profilnya (kolom WhatsApp). Nomor tidak valid dilewati.

## Privasi

Isi chat yang dikirim ke WhatsApp admin melewati server gateway. Bila itu mengkhawatirkan, set
`WA_INCLUDE_PREVIEW=0` agar WhatsApp hanya berisi "ada chat baru dari ..." tanpa isi pesan.
