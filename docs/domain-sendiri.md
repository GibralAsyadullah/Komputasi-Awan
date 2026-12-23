# Domain milik pelanggan (mis. `tokoku.com`)

Server kita tidak punya IP publik; semua trafik masuk lewat **Cloudflare Tunnel `catpanel-host`**.
Karena itu domain pelanggan hanya bisa sampai ke server bila DNS-nya dikelola Cloudflare **akun kita**.
Panel membantu pelanggan (panduan + tombol **Cek DNS**), sedangkan sisi Cloudflare dikerjakan admin.

> Panel hanya **membaca DNS publik** untuk pengecekan (tidak membuka koneksi ke domain pelanggan).
> Status "Tersambung" berarti nameserver sudah Cloudflare dan domain punya alamat; admin tetap perlu
> memastikan zona itu memang ada di akun Cloudflare kita.

## Alur cara A: pelanggan mengganti nameserver ke Cloudflare kita (dipakai sekarang)

Pelanggan, di panel:

1. Menu **Domain** → tambahkan domainnya (mis. `tokoku.com`, dan `www.tokoku.com` bila ingin dua-duanya).
   Panel membuat vhost OpenLiteSpeed otomatis; DNS belum tersambung.
2. Klik **Sambungkan** → **Kirim permintaan ke admin** (masuk lewat menu Chat).

Admin, di dashboard Cloudflare:

3. **Add a domain** → `tokoku.com` → paket **Free**. Cloudflare memindai record lama
   (**periksa record email `MX`/`TXT` ikut tersalin** bila pelanggan memakai email di domain itu).
4. Catat **dua nameserver** yang diberikan (mis. `ada.ns.cloudflare.com`, `bob.ns.cloudflare.com`)
   dan kirim ke pelanggan lewat Chat.
5. **SSL/TLS → Overview → Flexible** (sama seperti `cat-server.my.id`, karena origin HTTP :80).

Pelanggan:

6. Di registrar, ganti nameserver dengan dua nameserver tadi. Tunggu beberapa menit–jam.

Admin, setelah zona berstatus **Active**:

7. **Zero Trust → Networks → Tunnels → `catpanel-host` → Public Hostname → Add**:
   hostname `tokoku.com` (ulangi untuk `www`), service `HTTP` → `10.153.204.10:80`.
   Cloudflare membuat CNAME ke tunnel otomatis karena zonanya satu akun.
   (Bila tunnel dikelola lewat `config.yml`, tambahkan ingress yang sama lalu
   `cloudflared tunnel route dns catpanel-host tokoku.com`.)

Pelanggan:

8. Klik **Cek DNS** di panduan → status **Tersambung**. Website terbuka lewat HTTPS.

### Status di tombol Cek DNS

| Status | Arti | Tindakan |
|--------|------|----------|
| Otomatis | subdomain `cat-server.my.id` | tidak perlu apa-apa |
| Domain tidak ditemukan | DNS publik tidak punya nameserver untuk domain itu | cek penulisan / masa aktif domain |
| Menunggu nameserver | nameserver belum Cloudflare | pelanggan ganti nameserver (langkah 6) |
| Menunggu admin | nameserver sudah Cloudflare, tetapi belum ada alamat | admin lakukan langkah 7 |
| Tersambung | Cloudflare + ada alamat | selesai |

### Membatalkan / mengembalikan

Hapus domain di menu Alamat Website (vhost dihapus), hapus zona di Cloudflare, dan pelanggan mengembalikan
nameserver ke registrar. Data website pelanggan tidak ikut terhapus.

## Alternatif cara B: Cloudflare for SaaS (CNAME saja), belum dipakai

Pelanggan cukup membuat satu record `CNAME` ke hostname kita tanpa memindahkan nameserver.
Perlu mengaktifkan **SSL/TLS → Custom Hostnames** (fallback origin mis. `origin.cat-server.my.id`
yang dirutekan tunnel) dan bisa diotomatiskan lewat API. **Cek dulu batas gratis dan syarat akun
di dashboard Cloudflare** sebelum menjanjikannya ke pelanggan. Bila dipakai, panel cukup menambah
langkah baru di panduan dan memanggil API Custom Hostnames.
