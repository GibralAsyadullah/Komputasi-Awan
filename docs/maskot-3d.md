# Maskot 3D di Company Profile

Hero company profile (`cat-server.my.id`) menampilkan kucing 3D (Three.js) yang berkedip, menggoyang ekor,
mengikuti kursor/jari, dan melompat saat diklik. Semua berjalan di browser, tanpa CDN.

## Berkas
| Berkas | Isi |
|--------|-----|
| `web-official/src/mascot.js` | Sumber: kucing bawaan (dibuat dari bentuk dasar) + pemuat model `.glb` |
| `web-official/assets/mascot.js` | Hasil build (Three.js + sumber di atas jadi satu file, ±590 KB, ±150 KB terkompresi). **Di-commit.** |
| `web-official/assets/mascot.glb` | Model Tripo (kucing hitam bertopeng putih, ±14.700 segitiga, ±1 MB). Bila file ini dihapus, dipakai kucing bawaan |
| `web-official/build-mascot.sh` | Membangun `assets/mascot.js` (butuh Node.js 18+, tidak perlu di server) |
| `web-official/assets/THIRD-PARTY.txt` | Lisensi MIT Three.js |

## Memakai model sendiri (mis. dari Tripo)
1. Di Tripo: **Buat Model HD** (atau Smart Mesh), batasi wajah ±15.000, tekstur 2K, lalu unduh **GLB**.
2. Ganti namanya menjadi `mascot.glb`, taruh di `web-official/assets/` (ukuran ideal < 5 MB), commit.
3. Di server (container): `git pull && bash server/deploy-web-official.sh`. Tidak perlu build ulang.

Model otomatis dipusatkan dan diskalakan agar muat; animasi bawaan file GLB (bila ada) diputar.
Model GLB yang dikompres Draco/Meshopt belum didukung, ekspor tanpa kompresi.

## Mengubah kucing bawaan
Edit `web-official/src/mascot.js` (warna di objek `C`, bentuk di `buildCat()`), lalu `bash web-official/build-mascot.sh`
dan commit `assets/mascot.js`. Catatan keamanan: halaman memakai CSP `script-src 'self'`; jangan menambah skrip inline/CDN.

## Animasi
- **Maskot**: napas, kedip, ekor/bulu pipi bergoyang, kepala mengikuti kursor. Klik/ketuk memutar urutan *lompat → goyang → putar → mengangguk*;
  sesekali ia mengangguk atau bergoyang sendiri, dan melompat menyapa saat pertama muncul. Aksi bekerja juga pada model `.glb`.
- **Halaman** (`assets/site.js` + CSS): teks hero masuk bertahap, lencana mengambang dan muncul satu per satu, bagian di bawah layar
  muncul halus saat digulir, hover kartu/harga/ikon/menu, tanda +/- pada FAQ, bayangan menu saat digulir.
- Semua mati bila pengguna memilih "kurangi gerakan" di sistem operasi; tanpa JavaScript semua konten tetap terlihat.
