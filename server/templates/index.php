<?php
// Halaman awal akun hosting baru (dibuat panel). Ganti dengan menimpa/menghapus berkas ini dan mengunggah index.html atau index.php milik Anda.
$h = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$user = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid())['name'] : get_current_user();
$spy = @file_get_contents('/etc/passwd') === false;   // true = akses di luar folder akun ditolak (aman)
$host = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
$parts = explode('.', $host, 2);
$panel = count($parts) === 2 && str_contains($parts[1], '.') ? 'https://panel.' . $parts[1] : null;   // sksa.contoh.id -> panel.contoh.id
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Website {{USER}} sudah aktif</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;font:16px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#0f172a;
    background:radial-gradient(circle at 85% 8%,#dbe7ff,transparent 45%),linear-gradient(180deg,#f8faff,#fff)}
  main{width:100%;max-width:560px;background:#fff;border:1px solid #e2e8f0;border-radius:20px;padding:34px 32px;box-shadow:0 24px 60px rgba(15,23,42,.08);text-align:center}
  .logo{width:84px;height:84px;margin:0 auto 6px;display:block}
  .badge{display:inline-flex;align-items:center;gap:8px;background:#ecfdf5;color:#047857;font-weight:600;font-size:.85rem;padding:4px 12px;border-radius:99px}
  .badge i{width:8px;height:8px;border-radius:50%;background:#22c55e}
  h1{margin:14px 0 6px;font-size:1.6rem;letter-spacing:-.02em}
  h1 code{background:#eef3ff;color:#1d4ed8;padding:1px 9px;border-radius:8px;font-size:.92em}
  .lead{margin:0 0 22px;color:#475569}
  ol{list-style:none;counter-reset:s;margin:0 0 22px;padding:0;display:grid;gap:10px;text-align:left}
  li{counter-increment:s;display:grid;grid-template-columns:34px 1fr;gap:12px;align-items:start;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px}
  li::before{content:counter(s);display:grid;place-items:center;width:34px;height:34px;border-radius:50%;background:#2563eb;color:#fff;font-weight:700}
  li b{display:block} li span{color:#475569;font-size:.93rem}
  code{font-family:ui-monospace,Consolas,monospace;font-size:.9em}
  .btn{display:inline-block;background:#2563eb;color:#fff;text-decoration:none;font-weight:600;padding:11px 22px;border-radius:10px}
  .btn:hover{background:#1d4ed8}
  details{margin-top:22px;text-align:left;font-size:.92rem;color:#475569;border-top:1px solid #e2e8f0;padding-top:14px}
  summary{cursor:pointer;font-weight:600;color:#334155}
  dl{margin:10px 0 0;display:grid;grid-template-columns:auto 1fr;gap:4px 14px}
  dt{color:#64748b} dd{margin:0;overflow-wrap:anywhere}
  .ok{color:#047857;font-weight:600}.bad{color:#b91c1c;font-weight:700}
  footer{margin-top:20px;font-size:.82rem;color:#94a3b8}
</style>
</head>
<body>
<main>
  <svg class="logo" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" aria-hidden="true"><defs><clipPath id="head"><ellipse cx="32" cy="38" rx="23" ry="20"/></clipPath></defs><g fill="#8b7fae" stroke="#8b7fae" stroke-width="5.2" stroke-linejoin="round"><path d="M9.5 31 12 7l17 11z"/><path d="M54.5 31 52 7 35 18z"/><ellipse cx="32" cy="38" rx="23" ry="20" stroke-width="2.4"/></g><path d="M9.5 31 12 7l17 11z" fill="#1f1b2e" stroke="#1f1b2e" stroke-width="3" stroke-linejoin="round"/><path d="M54.5 31 52 7 35 18z" fill="#1f1b2e" stroke="#1f1b2e" stroke-width="3" stroke-linejoin="round"/><path d="M15 24l.9-9 7.6 5.2z" fill="#e0889f"/><path d="M49 24l-.9-9-7.6 5.2z" fill="#e0889f"/><ellipse cx="32" cy="38" rx="23" ry="20" fill="#1f1b2e"/><g clip-path="url(#head)"><path d="M33 14c9 2 22 8 22 24v26H30c4-6 5-12 3-20-1-5-2-12 0-18z" fill="#fff"/></g><ellipse cx="22.5" cy="37" rx="5" ry="5.6" fill="#d2dc4c"/><ellipse cx="22.5" cy="37.4" rx="2.3" ry="3.4" fill="#120d17"/><circle cx="21" cy="35" r="1.1" fill="#fff"/><ellipse cx="41.5" cy="37" rx="5.2" ry="5.8" fill="#d2dc4c" stroke="#1f1b2e" stroke-width="1"/><ellipse cx="41.5" cy="37.4" rx="2.4" ry="3.5" fill="#120d17"/><circle cx="40" cy="35" r="1.1" fill="#fff"/><path d="M30 46.5h4l-2 2.4z" fill="#c9728a"/><path d="M14 52q18 7 36 0" fill="none" stroke="#e0434f" stroke-width="3" stroke-linecap="round"/><circle cx="32" cy="57" r="2.6" fill="#e6b04a"/></svg>
  <span class="badge"><i></i>Online</span>
  <h1>Website <code>{{USER}}</code> sudah aktif</h1>
  <p class="lead">Alamat ini sudah tersambung ke internet. Tinggal unggah website Anda.</p>
  <ol>
    <li><div><b>Buka panel</b><span>Masuk ke CatPanel, pilih <b style="display:inline">Layanan Saya → Kelola → Files</b>.</span></div></li>
    <li><div><b>Unggah website Anda</b><span>Letakkan <code>index.html</code> atau <code>index.php</code> di folder <code>public_html</code>. Halaman ini adalah <code>index.php</code> bawaan: timpa atau hapus agar website Anda tampil.</span></div></li>
    <li><div><b>Muat ulang halaman ini</b><span>Website Anda langsung terbuka di alamat ini.</span></div></li>
  </ol>
  <?php if ($panel !== null): ?><a class="btn" href="<?= $h($panel) ?>">Buka panel</a><?php endif; ?>
  <details>
    <summary>Detail teknis</summary>
    <dl>
      <dt>Web server</dt><dd><?= $h($_SERVER['SERVER_SOFTWARE'] ?? 'OpenLiteSpeed') ?></dd>
      <dt>PHP</dt><dd><?= $h(PHP_VERSION) ?>, dijalankan sebagai <code><?= $h($user) ?></code> (user akun ini)</dd>
      <dt>Batas folder</dt><dd><code><?= $h(ini_get('open_basedir')) ?></code></dd>
      <dt>Uji isolasi</dt><dd><?= $spy ? '<span class="ok">Aman: akses di luar folder akun ditolak</span>' : '<span class="bad">Bocor: hubungi admin</span>' ?></dd>
    </dl>
  </details>
  <footer>Cat-Server Hosting</footer>
</main>
</body>
</html>
