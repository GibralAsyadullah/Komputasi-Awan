# Konfigurasi OpenLiteSpeed milik kelompok (cat-server.my.id)

Hasil dari acuan Tahap 1.1 Bagian 3 dengan nama kelompok:

| Acuan (contoh) | Kelompok |
|----------------|----------|
| akun `sanutama` / `u234421` | `user1` / `user2` |
| vhost `sanpanel_utama` / `budi_site` | `userpanel1` / `userpanel2` |
| `domainanda.my.id` | `cat-server.my.id` |
| `budi.domainanda.my.id` | `user2.cat-server.my.id` |
| `panel.domainanda.my.id` | `panel.cat-server.my.id` |

Pasang di DALAM container (folder vhost sudah dibuat dengan mkdir):

```bash
cd /root/Komputasi-Awan/server/acuan/cat-server
cp userpanel1.vhconf.conf  /usr/local/lsws/conf/vhosts/userpanel1/vhconf.conf
cp userpanel2.vhconf.conf  /usr/local/lsws/conf/vhosts/userpanel2/vhconf.conf
cp sanpanel_ui.vhconf.conf /usr/local/lsws/conf/vhosts/sanpanel_ui/vhconf.conf
cp /usr/local/lsws/conf/httpd_config.conf.bak /usr/local/lsws/conf/httpd_config.conf
cat httpd_config-tambahan.conf >> /usr/local/lsws/conf/httpd_config.conf
```

## Bagian 4 otomatis (MariaDB + phpMyAdmin)

Tanpa mengetik SQL maupun password: skrip membuat password acak dan menyimpannya di
`/root/kredensial-database.txt` (hanya bisa dibaca root).

```bash
bash /root/Komputasi-Awan/server/acuan/cat-server/setup-bagian4.sh
cat /root/kredensial-database.txt
```

## Bagian 5 & 6 otomatis (Pure-FTPd, Web Terminal, halaman uji)

```bash
bash /root/Komputasi-Awan/server/acuan/cat-server/setup-bagian5.sh
cat /root/kredensial-ftp.txt
bash /root/Komputasi-Awan/server/acuan/cat-server/setup-bagian6.sh
```

Bagian 6 memakai password database dari `/root/kredensial-database.txt` (hasil Bagian 4) untuk
halaman uji `index.php` milik user1 dan user2, lalu menjalankan uji isolasi Langkah 6.5.
