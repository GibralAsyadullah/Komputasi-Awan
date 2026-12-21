# Masuk / daftar dengan Google

Pelanggan bisa **mendaftar dan masuk dengan satu klik** memakai akun Google. Tombol "Masuk dengan Google" dan
"Daftar dengan Google" **baru muncul setelah admin mengisi kredensial di `.env`** (panel mengeceknya lewat
`GET /auth/providers`), jadi aman dipasang lebih dulu.

## 1. Buat kredensial di Google Cloud Console

> Nama menu di Google sering berubah; intinya sama.

1. Buka <https://console.cloud.google.com>, buat **project** baru (mis. `CatPanel`).
2. **APIs & Services → OAuth consent screen** (atau *Google Auth Platform*):
   - User type **External**, isi nama aplikasi (mis. *Cat-Server Hosting*), email dukungan, email kontak.
   - Scope cukup bawaan: `openid`, `email`, `profile` (tidak perlu verifikasi tambahan dari Google).
   - **Publishing status**: selama masih *Testing*, hanya **Test users** yang terdaftar yang bisa masuk.
     Agar semua orang bisa, klik **Publish app** (*In production*).
3. **Credentials → Create credentials → OAuth client ID** → Application type **Web application**:
   - **Authorized redirect URIs** (harus sama persis):
     `https://panel.cat-server.my.id/api/v1/auth/google/callback`
   - Authorized JavaScript origins tidak perlu diisi.
4. Salin **Client ID** dan **Client secret**.

## 2. Isi `.env` di container

Edit `/var/www/CatPanel-app/.env`:

```ini
GOOGLE_CLIENT_ID=xxxx.apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=rahasia_dari_google
GOOGLE_REDIRECT_URI=https://panel.cat-server.my.id/api/v1/auth/google/callback
```

Lalu `git pull` dan `bash server/install-panel.sh panel.cat-server.my.id` (menjalankan migrasi 017).
Container harus bisa membuka `accounts.google.com` dan `oauth2.googleapis.com` (internet keluar).
Client secret **jangan** dibagikan atau di-commit.

## Cara kerja dan aturan

- Alur **authorization code + PKCE**: browser dialihkan ke Google, Google mengembalikan `code`, **server** menukarnya
  dengan ID token lewat TLS lalu memvalidasi `iss`, `aud`, `exp`, `nonce`, dan `email_verified`.
  `state` disimpan di server, sekali pakai, berlaku 10 menit. Token login **tidak** lewat URL: callback hanya memberi
  kode sekali pakai (2 menit) yang ditukar lewat `POST /auth/google/exchange`.
- **Pendaftar baru**: akun pelanggan dibuat otomatis (username dari bagian depan email, nama dari Google, tanpa nomor
  WhatsApp). Pelanggan diminta melengkapi nomor WhatsApp di menu Profil sebelum memesan layanan.
- **Email sudah terdaftar dengan password**: **tidak** disambungkan otomatis (email panel tidak diverifikasi, jadi
  kesamaan email bisa dipakai membajak akun). Pelanggan masuk dengan password dulu, lalu klik
  **Profil → Hubungkan dengan Google**.
- **Admin tidak bisa memakai Google** (tetap username + password).
- Akun yang dibuat lewat Google tidak punya password panel. Bila perlu, admin mereset lewat menu Pelanggan
  (password baru langsung aktif dan kartu Keamanan muncul kembali).
- Pendaftaran lewat Google ikut batas 5 akun/jam/IP.
