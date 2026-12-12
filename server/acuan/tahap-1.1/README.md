# Salinan konfigurasi Tahap 1.1 Bagian 3 (materi Pak Iman)

Isi file di folder ini **sama persis** dengan blok konfigurasi di materi
*Tahap 1.1 — Langkah 3.2 (A, B, C) dan Langkah 3.3*. Gunanya agar tidak perlu mengetik
ulang ratusan baris di `nano` (rawan salah ketik). Domain contoh: `domainanda.my.id`.

Pemakaian di DALAM container `hosting-server`, dari folder repo:

```bash
cp server/acuan/tahap-1.1/sanpanel_utama.vhconf.conf /usr/local/lsws/conf/vhosts/sanpanel_utama/vhconf.conf
cp server/acuan/tahap-1.1/budi_site.vhconf.conf      /usr/local/lsws/conf/vhosts/budi_site/vhconf.conf
cp server/acuan/tahap-1.1/sanpanel_ui.vhconf.conf    /usr/local/lsws/conf/vhosts/sanpanel_ui/vhconf.conf
cat server/acuan/tahap-1.1/httpd_config-tambahan.conf >> /usr/local/lsws/conf/httpd_config.conf
```

Jika domain kalian sudah ada, ganti domain contoh sekaligus, mis.:

```bash
sed -i 's/domainanda\.my\.id/domainkalian.my.id/g' /usr/local/lsws/conf/vhosts/*/vhconf.conf /usr/local/lsws/conf/httpd_config.conf
```
