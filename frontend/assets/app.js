/*
 * CatPanel — frontend PHP-native project (HTML + CSS + JavaScript murni, tanpa framework).
 * Semua data diambil dari backend API (/api/v1).
 *
 * Keamanan: data dari server SELALU dimasukkan lewat textContent (fungsi h()),
 * tidak pernah lewat innerHTML, supaya kebal XSS.
 */
'use strict';

// Lokal: frontend di :5500, API di :8000. Di server: satu domain, API di /api/v1.
const API_BASE = location.port === '5500'
  ? `${location.protocol}//${location.hostname}:8000/api/v1`
  : '/api/v1';

const store = {
  token: sessionStorage.getItem('mh_token'),
  user: JSON.parse(sessionStorage.getItem('mh_user') || 'null'),
  tenants: [],
  tenantId: Number(sessionStorage.getItem('mh_tenant')) || null,
  section: location.hash.slice(1) || 'dashboard',
  filePath: '',
  logPage: 1,
  plans: [],
  links: {},
};

// ---------------------------------------------------------------- utilitas DOM

/** Membuat elemen: h('button', {class: 'btn', onclick: fn}, 'Teks', anak2...). */
function h(tag, props = {}, ...children) {
  const el = document.createElement(tag);
  for (const [key, value] of Object.entries(props || {})) {
    if (value === null || value === undefined || value === false) continue;
    if (key === 'class') el.className = value;
    else if (key === 'text') el.textContent = value;
    else if (key.startsWith('on')) el.addEventListener(key.slice(2), value);
    else if (key === 'value') el.value = value;
    else if (value === true) el.setAttribute(key, '');
    else el.setAttribute(key, String(value));
  }
  for (const child of children.flat(Infinity)) {
    if (child === null || child === undefined || child === false) continue;
    el.append(child instanceof Node ? child : document.createTextNode(String(child)));
  }
  return el;
}

function toast(message, type = 'ok') {
  const el = h('div', { class: `toast ${type}`, role: 'status' }, message);
  document.getElementById('toasts').append(el);
  setTimeout(() => el.remove(), type === 'fail' ? 7000 : 4000);
}

/** Tampilkan data rahasia (password) sekali saja. */
function showSecret(title, rows, note) {
  const close = () => bg.remove();
  const bg = h('div', { class: 'modal-bg', onclick: (e) => { if (e.target === bg) close(); } },
    h('div', { class: 'modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
      h('h2', {}, title),
      h('dl', { class: 'secret' }, rows.map(([k, v]) => [h('dt', {}, k), h('dd', {}, v)])),
      h('p', { class: 'small muted' }, note || 'Catat sekarang. Password tidak bisa dilihat lagi setelah jendela ini ditutup.'),
      h('div', { class: 'actions' },
        h('button', { class: 'btn', onclick: () => navigator.clipboard?.writeText(rows.map(([k, v]) => `${k}: ${v}`).join('\n')).then(() => toast('Disalin')) }, 'Salin'),
        h('button', { class: 'btn primary', onclick: close }, 'Tutup')),
    ));
  document.body.append(bg);
  bg.querySelector('.btn.primary').focus();
}

function badge(status) {
  const map = { success: 'ok', active: 'ok', running: 'ok', created: 'ok', auto: 'ok', approved: 'ok',
    failed: 'fail', rejected: 'fail', pending: 'pend', provisioning: 'pend', skipped: 'pend' };
  return h('span', { class: `badge ${map[status] || 'off'}` }, status);
}

function fmtBytes(bytes) {
  if (bytes === null || bytes === undefined) return '—';
  const units = ['B', 'KB', 'MB', 'GB', 'TB'];
  let i = 0; let n = Number(bytes);
  while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
  return `${n.toFixed(n < 10 && i > 0 ? 1 : 0)} ${units[i]}`;
}

function fmtDate(value) {
  if (!value) return '—';
  const d = new Date(String(value).replace(' ', 'T'));
  return isNaN(d) ? value : d.toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' });
}

function table(headers, rows, emptyText = 'Belum ada data.') {
  if (!rows.length) return h('div', { class: 'empty' }, emptyText);
  return h('div', { class: 'table-wrap' },
    h('table', {},
      h('thead', {}, h('tr', {}, headers.map((t) => h('th', {}, t)))),
      h('tbody', {}, rows.map((cells) => h('tr', {}, cells.map((c) => (c instanceof Node && c.tagName === 'TD') ? c : h('td', {}, c)))))));
}

/** Jalankan aksi dengan tombol dinonaktifkan sementara; error tampil sebagai toast. */
async function busy(button, fn) {
  if (button) button.disabled = true;
  try { return await fn(); } catch (e) { toast(e.message, 'fail'); return undefined; } finally { if (button) button.disabled = false; }
}

function formData(form) {
  const data = {};
  for (const el of form.elements) {
    if (!el.name) continue;
    if (el.type === 'checkbox') data[el.name] = el.checked;
    else if (el.type === 'number') data[el.name] = el.value === '' ? null : Number(el.value);
    else data[el.name] = el.value.trim();
  }
  return data;
}

// ---------------------------------------------------------------- API

class ApiError extends Error {
  constructor(status, code, message, details) { super(message); this.status = status; this.code = code; this.details = details; }
}

async function api(method, path, body) {
  const headers = {};
  if (store.token) headers.Authorization = `Bearer ${store.token}`;
  const options = { method, headers };
  if (body instanceof FormData) options.body = body;
  else if (body !== undefined) { headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(body); }

  let res;
  try { res = await fetch(API_BASE + path, options); } catch {
    throw new ApiError(0, 'NETWORK', `Tidak bisa menghubungi API (${API_BASE}). Apakah backend sudah dijalankan?`);
  }
  if (res.status === 204) return null;
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    if (res.status === 401 && store.token && path !== '/auth/login') { logout(); toast('Sesi berakhir, silakan login lagi', 'fail'); }
    const err = data?.error || {};
    throw new ApiError(res.status, err.code, err.message || `HTTP ${res.status}`, err.details);
  }
  return data;
}

async function downloadFile(path) {
  const res = await fetch(`${API_BASE}/tenants/${store.tenantId}/files/download?path=${encodeURIComponent(path)}`,
    { headers: { Authorization: `Bearer ${store.token}` } });
  if (!res.ok) { const d = await res.json().catch(() => null); throw new Error(d?.error?.message || 'Gagal mengunduh'); }
  const url = URL.createObjectURL(await res.blob());
  const a = h('a', { href: url, download: path.split('/').pop() });
  document.body.append(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

// ---------------------------------------------------------------- sesi

function saveSession() {
  if (store.token) {
    sessionStorage.setItem('mh_token', store.token);
    sessionStorage.setItem('mh_user', JSON.stringify(store.user));
  } else {
    sessionStorage.removeItem('mh_token'); sessionStorage.removeItem('mh_user');
  }
  if (store.tenantId) sessionStorage.setItem('mh_tenant', String(store.tenantId));
}

function logout() {
  if (store.token) api('POST', '/auth/logout').catch(() => {});
  store.token = null; store.user = null; store.tenants = [];
  saveSession(); render();
}

const isAdmin = () => store.user?.role === 'admin';
const currentTenant = () => store.tenants.find((t) => t.id === store.tenantId) || null;
const planLabel = (key) => store.plans.find((p) => p.key === key)?.label ?? key;
const rupiah = (n) => (n ? `Rp${Number(n).toLocaleString('id-ID')}/bln` : 'gratis');
/** Tombol tautan ke layanan pendukung (Web Terminal / phpMyAdmin) jika URL-nya diatur di .env. */
const linkButton = (key, text) => (store.links[key]
  ? h('a', { class: 'btn', href: store.links[key], target: '_blank', rel: 'noopener' }, text) : null);

async function loadTenants() {
  if (!store.plans.length) store.plans = (await api('GET', '/plans')).data;
  store.tenants = (await api('GET', '/tenants')).data;
  if (!store.tenants.some((t) => t.id === store.tenantId)) store.tenantId = store.tenants[0]?.id ?? null;
  saveSession();
}

// ---------------------------------------------------------------- halaman

const SECTIONS = [
  { id: 'dashboard', label: 'Dashboard', desc: 'Ringkasan server dan tenant.', render: renderDashboard },
  { id: 'orders', label: 'Pesanan', desc: 'Pesanan hosting dari Web Official. Setujui untuk membuat akun + login pelanggan otomatis.', admin: true, render: renderOrders },
  { id: 'tenants', label: 'Akun Hosting', desc: 'Akun Linux pelanggan (grup hostingusers) beserta paket hostingnya.', admin: true, render: renderTenants },
  { id: 'files', label: 'Files', desc: 'File manager untuk folder public_html tenant.', tenant: true, render: renderFiles },
  { id: 'domains', label: 'Domain', desc: 'Domain dan subdomain (virtual host OpenLiteSpeed).', tenant: true, render: renderDomains },
  { id: 'dns', label: 'DNS', desc: 'Record DNS di Cloudflare, otomatis saat domain ditambahkan.', tenant: true, render: renderDns },
  { id: 'databases', label: 'Database', desc: 'Database MariaDB milik akun (maks 15 koneksi per user DB).', tenant: true, render: renderDatabases },
  { id: 'services', label: 'Service Stack', desc: 'Status service di hosting-server dan pemakaian resource akun.', render: renderServices },
  { id: 'ftp', label: 'Manage FTP', desc: 'Akun FTP untuk memindahkan file dari komputer lokal ke server.', tenant: true, render: renderFtp },
  { id: 'logs', label: 'Provisioning Logs', desc: 'Riwayat semua aksi: siapa, apa, kapan, dan hasilnya.', render: renderLogs },
];

function render() {
  const app = document.getElementById('app');
  app.replaceChildren(store.token ? renderLayout() : renderLogin());
}

function renderLogin() {
  const error = h('div', { class: 'alert', hidden: true });
  const form = h('form', {
    class: 'login-card',
    onsubmit: async (e) => {
      e.preventDefault();
      const btn = form.querySelector('button');
      error.hidden = true; btn.disabled = true;
      try {
        const res = await api('POST', '/auth/login', formData(form));
        store.token = res.token; store.user = res.user; saveSession();
        location.hash = store.section; render();
      } catch (err) { error.textContent = err.message; error.hidden = false; } finally { btn.disabled = false; }
    },
  },
  h('div', { class: 'brand' }, h('div', { class: 'brand-logo', 'aria-hidden': 'true' }, 'C'),
    h('div', {}, h('div', { class: 'brand-name' }, 'CatPanel'), h('div', { class: 'small muted' }, 'Final Project Komputasi Awan'))),
  h('h1', {}, 'Masuk'),
  error,
  h('label', {}, 'Username', h('input', { name: 'username', autocomplete: 'username', required: true, autofocus: true })),
  h('label', {}, 'Password', h('input', { name: 'password', type: 'password', autocomplete: 'current-password', required: true })),
  h('button', { class: 'btn primary', type: 'submit' }, 'Masuk'),
  h('p', { class: 'small muted' }, `API: ${API_BASE}`));
  return h('main', { class: 'login' }, form);
}

function renderLayout() {
  const visible = SECTIONS.filter((s) => !s.admin || isAdmin());
  if (!visible.some((s) => s.id === store.section)) store.section = 'dashboard';
  const section = visible.find((s) => s.id === store.section);

  const content = h('div', { class: 'content' }, h('p', { class: 'muted' }, 'Memuat…'));
  const tenantSelect = h('select', {
    'aria-label': 'Pilih tenant',
    onchange: (e) => { store.tenantId = Number(e.target.value); store.filePath = ''; saveSession(); render(); },
  });

  const layout = h('div', { class: 'layout' },
    h('nav', { class: 'sidebar', 'aria-label': 'Menu utama' },
      h('div', { class: 'brand' }, h('div', { class: 'brand-logo', 'aria-hidden': 'true' }, 'C'),
        h('div', {}, h('div', { class: 'brand-name' }, 'CatPanel'), h('div', { class: 'small' }, 'Komputasi Awan'))),
      h('div', { class: 'nav' }, visible.map((s) => h('button', {
        'aria-current': s.id === store.section ? 'page' : null,
        onclick: () => { location.hash = s.id; },
      }, s.label))),
      h('div', { class: 'side-info' },
        h('div', {}, h('b', {}, store.user.username), ` · ${store.user.role}`),
        h('div', { id: 'mode-info' }, 'Mode: …'),
        h('button', { class: 'btn sm', onclick: logout }, 'Keluar'))),
    h('main', { class: 'main' },
      h('header', { class: 'topbar' },
        h('div', {}, h('h1', {}, section.label), h('p', { class: 'muted' }, section.desc)),
        h('div', { class: 'topbar-right' }, h('label', { class: 'check' }, 'Akun', tenantSelect))),
      content));

  (async () => {
    try {
      await loadTenants();
      tenantSelect.replaceChildren(...store.tenants.map((t) => h('option', { value: t.id, selected: t.id === store.tenantId }, `${t.slug} — ${t.name}`)));
      tenantSelect.disabled = !store.tenants.length;
      api('GET', '/health').then((r) => {
        store.links = r.links || {};
        layout.querySelector('#mode-info').textContent = `Mode: ${r.provisioner_mode}`;
      }).catch(() => {});

      if (section.tenant && !currentTenant()) {
        content.replaceChildren(h('div', { class: 'card empty' },
          isAdmin() ? ['Belum ada akun hosting. ', h('button', { class: 'btn link', onclick: () => { location.hash = 'tenants'; } }, 'Buat akun dulu')]
            : 'Akun panel Anda belum terhubung ke akun hosting.'));
        return;
      }
      content.replaceChildren(await section.render());
    } catch (e) {
      content.replaceChildren(h('div', { class: 'alert' }, e.message));
    }
  })();
  return layout;
}

/** Muat ulang isi halaman yang sedang dibuka. */
function refresh() { render(); }

// ---------------------------------------------------------------- Dashboard

async function renderDashboard() {
  const [logs, server] = await Promise.all([
    api('GET', '/logs?per_page=6'),
    isAdmin() ? api('GET', '/server').then((r) => r.data) : Promise.resolve(null),
  ]);

  const stat = (label, value, pct, note) => h('div', { class: 'card' },
    h('div', { class: 'stat-label' }, label), h('div', { class: 'stat-value' }, value),
    pct === null ? null : (() => { const s = h('span'); s.style.width = `${Math.min(100, Math.max(0, pct))}%`; return h('div', { class: 'bar' }, s); })(),
    h('div', { class: 'small muted' }, note));

  const stats = [];
  if (server) {
    const mem = server.memory; const disk = server.disk;
    const load = server.load_average?.[0];
    stats.push(stat('Akun hosting', `${server.counts.tenants}`, null, `${server.counts.domains} domain · ${server.counts.tenant_databases} database`));
    stats.push(stat('Beban CPU (1 menit)', load ?? '—', load !== undefined && server.cpu_count ? (load / server.cpu_count) * 100 : null, `${server.cpu_count ?? '?'} thread · ${server.os}`));
    stats.push(stat('RAM terpakai', mem ? `${fmtBytes(mem.total_bytes - mem.available_bytes)} / ${fmtBytes(mem.total_bytes)}` : '—',
      mem ? ((mem.total_bytes - mem.available_bytes) / mem.total_bytes) * 100 : null, mem ? 'dari /proc/meminfo' : 'tidak tersedia di sistem ini'));
    stats.push(stat('Disk terpakai', disk.total_bytes ? `${fmtBytes(disk.total_bytes - disk.free_bytes)} / ${fmtBytes(disk.total_bytes)}` : '—',
      disk.total_bytes ? ((disk.total_bytes - disk.free_bytes) / disk.total_bytes) * 100 : null, disk.path));
  } else {
    const t = currentTenant();
    if (t) {
      stats.push(stat('Akun', t.name, null, `${t.slug} · ${planLabel(t.plan)}`));
      stats.push(stat('Domain', `${t.used_domains} / ${t.max_domains}`, (t.used_domains / t.max_domains) * 100, 'batas paket'));
      stats.push(stat('Database', `${t.used_databases} / ${t.max_databases}`, (t.used_databases / t.max_databases) * 100, 'batas paket'));
      stats.push(stat('Kuota disk', fmtBytes(t.disk_mb * 1048576), null, 'kuota FTP (Pure-FTPd -N)'));
    }
  }

  return h('div', { class: 'stack' },
    h('div', { class: 'grid' }, stats),
    h('div', { class: 'row' },
      h('section', { class: 'card flush' }, h('h2', {}, 'Akun hosting'),
        table(['Akun', 'Paket', 'Status', 'Dibuat'], store.tenants.map((t) => [
          h('div', {}, h('div', {}, h('b', {}, t.name)), h('div', { class: 'mono muted' }, t.slug)),
          planLabel(t.plan), badge(t.status), fmtDate(t.created_at)]), 'Belum ada akun.')),
      h('section', { class: 'card' }, h('h2', {}, 'Aktivitas terakhir'),
        logs.data.length ? h('div', { class: 'stack' }, logs.data.map((l) => h('div', {},
          badge(l.status), ' ', h('span', { class: 'mono' }, l.action), ' ', l.target,
          h('div', { class: 'small muted' }, `${fmtDate(l.created_at)} · ${l.username ?? '—'}`)))) : h('p', { class: 'muted' }, 'Belum ada aktivitas.'),
        h('button', { class: 'btn link', onclick: () => { location.hash = 'logs'; } }, 'Lihat semua log →'))),
    server ? h('p', { class: 'small muted' }, `Mode provisioner: ${server.mode} · PHP ${server.php_version} · host ${server.hostname ?? '?'}`) : null);
}

// ---------------------------------------------------------------- Pesanan (admin)

/** Nomor WhatsApp → format 62xxx untuk tautan wa.me. */
const waNumber = (phone) => String(phone).replace(/^\+/, '').replace(/^0/, '62');

async function renderOrders() {
  const status = sessionStorage.getItem('mh_order_status') ?? 'pending';
  const res = await api('GET', `/orders${status ? `?status=${status}` : ''}`);
  const orderUrl = `${location.origin}/pesan.html`;

  const filter = h('select', {
    'aria-label': 'Filter status pesanan',
    onchange: (e) => { sessionStorage.setItem('mh_order_status', e.target.value); refresh(); },
  }, [['pending', 'Menunggu'], ['approved', 'Disetujui'], ['rejected', 'Ditolak'], ['', 'Semua']].map(([v, t]) =>
    h('option', { value: v, selected: v === status }, t)));

  const approve = (o) => (e) => {
    if (!confirm(`Setujui pesanan ${o.name}?\nAkun hosting "${o.slug}" (${planLabel(o.plan)}) dan login CatPanel akan dibuat.`)) return;
    busy(e.target, async () => {
      const r = (await api('POST', `/orders/${o.id}/approve`)).data;
      const rows = [['Nama', r.name], ['Login panel', `${location.origin}`], ['Username', r.username], ['Password', r.password]];
      if (r.website) rows.push(['Website', r.website]);
      if (store.links.terminal) rows.push(['Web Terminal', store.links.terminal]);
      showSecret('Pesanan disetujui', rows,
        `${r.website_note ? `${r.website_note}. ` : ''}Kirim data ini ke pelanggan lewat WhatsApp (${r.phone}). Password sama untuk CatPanel dan Web Terminal, dan tidak bisa dilihat lagi.`);
      refresh();
    });
  };
  const reject = (o) => (e) => {
    if (!confirm(`Tolak pesanan ${o.name} (${o.slug})?`)) return;
    busy(e.target, async () => { await api('POST', `/orders/${o.id}/reject`); toast('Pesanan ditolak'); refresh(); });
  };

  return h('div', { class: 'stack' },
    h('section', { class: 'card' },
      h('div', { class: 'topbar' },
        h('div', {}, h('b', {}, 'Halaman pemesanan publik: '), h('a', { href: orderUrl, target: '_blank', rel: 'noopener', class: 'mono' }, orderUrl)),
        h('label', { class: 'check' }, 'Status', filter))),
    h('section', { class: 'card flush' },
      table(['Waktu', 'Pemesan', 'Paket', 'Username', 'Catatan', 'Status', 'Aksi'], res.data.map((o) => [
        fmtDate(o.created_at),
        h('div', {}, h('b', {}, o.name), h('div', { class: 'small muted' }, o.email),
          h('a', { class: 'small', href: `https://wa.me/${waNumber(o.phone)}`, target: '_blank', rel: 'noopener' }, `WA ${o.phone}`)),
        planLabel(o.plan), h('span', { class: 'mono' }, o.slug), h('td', { class: 'wrap small muted' }, o.note ?? '—'),
        h('div', {}, badge(o.status), o.handled_by_name ? h('div', { class: 'small muted' }, `oleh ${o.handled_by_name}`) : null),
        o.status === 'pending'
          ? h('div', { class: 'actions' },
            h('button', { class: 'btn sm primary', onclick: approve(o) }, 'Setujui'),
            h('button', { class: 'btn sm danger', onclick: reject(o) }, 'Tolak'))
          : '—']), status === 'pending' ? 'Tidak ada pesanan yang menunggu.' : 'Tidak ada pesanan.')));
}

// ---------------------------------------------------------------- Tenant (admin)

async function renderTenants() {
  const planSelect = (name, selected) => h('select', { name }, store.plans.map((p) =>
    h('option', { value: p.key, selected: p.key === selected }, `${p.label} — ${rupiah(p.price_month)}`)));
  const form = h('form', {
    class: 'inline',
    onsubmit: (e) => {
      e.preventDefault();
      busy(form.querySelector('button'), async () => {
        const res = (await api('POST', '/tenants', formData(form))).data;
        showSecret('Akun hosting dibuat', [['Username Linux', res.slug], ['Password', res.password],
          ['Folder website', `/home/${res.slug}/public_html`], ['Web Terminal', store.links.terminal || '-']],
        'Berikan ke pelanggan. Password ini untuk login Web Terminal dan tidak bisa dilihat lagi.');
        store.tenantId = res.id; saveSession(); refresh();
      });
    },
  },
  h('label', {}, 'Nama pelanggan', h('input', { name: 'name', required: true, minlength: 3, placeholder: 'Budi Santoso' })),
  h('label', {}, 'Username Linux', h('input', { name: 'slug', required: true, pattern: '[a-z][a-z0-9_]{2,20}', placeholder: 'u234421', title: 'huruf kecil/angka/_, 3-21 karakter, diawali huruf' })),
  h('label', {}, 'Paket', planSelect('plan', 'starter')),
  h('button', { class: 'btn primary', type: 'submit' }, 'Buat akun'));

  const del = (t) => (e) => {
    const typed = prompt(`Hapus akun "${t.name}" beserta SEMUA website, domain, database, dan akun FTP-nya?\nKetik username "${t.slug}" untuk konfirmasi:`);
    if (typed !== t.slug) return;
    busy(e.target, async () => { await api('DELETE', `/tenants/${t.id}`); toast(`Akun ${t.slug} dihapus`); refresh(); });
  };
  const changePlan = (t) => (e) => {
    const keys = store.plans.map((p) => p.key);
    const key = prompt(`Paket baru untuk ${t.slug} (${keys.join(' / ')}):`, t.plan);
    if (!key || key === t.plan) return;
    busy(e.target, async () => { await api('PATCH', `/tenants/${t.id}`, { plan: key }); toast(`Paket ${t.slug} → ${planLabel(key)}`); refresh(); });
  };
  const resetPw = (t) => (e) => {
    if (!confirm(`Buat password Linux baru untuk ${t.slug}? Password lama tidak berlaku lagi.`)) return;
    busy(e.target, async () => {
      const r = (await api('POST', `/tenants/${t.id}/reset-password`)).data;
      showSecret('Password Linux baru', [['Username', r.slug], ['Password', r.password]]);
    });
  };

  return h('div', { class: 'stack' },
    h('section', { class: 'card' }, h('h2', {}, 'Buat akun hosting baru'), form,
      h('p', { class: 'small muted' }, 'Di server: useradd -G hostingusers, folder /home/<user>/{public_html,logs,tmp}, chown <user>:nogroup + chmod 750 (Tahap 1.1 Langkah 2.3).')),
    h('section', { class: 'card flush' },
      table(['Akun', 'Paket', 'Kuota', 'Domain', 'DB', 'FTP', 'Status', 'Aksi'], store.tenants.map((t) => [
        h('div', {}, h('b', {}, t.name), h('div', { class: 'mono muted' }, t.slug)),
        planLabel(t.plan), fmtBytes(t.disk_mb * 1048576),
        `${t.used_domains}/${t.max_domains}`, `${t.used_databases}/${t.max_databases}`, `${t.used_ftp}/${t.max_ftp}`, badge(t.status),
        h('div', { class: 'actions' },
          h('button', { class: 'btn sm', onclick: changePlan(t) }, 'Ganti paket'),
          h('button', { class: 'btn sm', onclick: resetPw(t) }, 'Reset password'),
          h('button', { class: 'btn sm danger', onclick: del(t) }, 'Hapus'))]), 'Belum ada akun hosting.')),
    h('section', { class: 'card' }, h('h2', {}, 'Daftar paket'),
      table(['Paket', 'Harga', 'Disk', 'Domain', 'Database', 'FTP'], store.plans.map((p) => [
        h('b', {}, p.label), rupiah(p.price_month), fmtBytes(p.disk_mb * 1048576), p.max_domains, p.max_databases, p.max_ftp]))));
}

// ---------------------------------------------------------------- Files

async function renderFiles() {
  const tid = store.tenantId;
  const path = store.filePath;
  let listing;
  try {
    listing = (await api('GET', `/tenants/${tid}/files?path=${encodeURIComponent(path)}`)).data;
  } catch (e) {
    if (e.code === 'FILE_NOT_FOUND' && path) { store.filePath = ''; return renderFiles(); }
    throw e;
  }
  const go = (p) => () => { store.filePath = p; refresh(); };

  const parts = path ? path.split('/') : [];
  const crumbs = h('div', { class: 'crumbs' },
    h('button', { class: 'btn link mono', onclick: go('') }, 'public_html'),
    parts.map((p, i) => ['/', h('button', { class: 'btn link mono', onclick: go(parts.slice(0, i + 1).join('/')) }, p)]));

  const upload = h('input', {
    type: 'file', multiple: true, hidden: true,
    onchange: async () => {
      for (const file of upload.files) {
        const fd = new FormData(); fd.append('path', path); fd.append('file', file);
        try { await api('POST', `/tenants/${tid}/files/upload`, fd); toast(`${file.name} diunggah`); } catch (e) { toast(`${file.name}: ${e.message}`, 'fail'); }
      }
      refresh();
    },
  });

  const rows = listing.entries.map((f) => [
    f.type === 'dir'
      ? h('button', { class: 'btn link mono', onclick: go(f.path) }, `${f.name}/`)
      : h('span', { class: 'mono' }, f.name),
    f.type === 'dir' ? 'folder' : fmtBytes(f.size), fmtDate(f.modified), h('span', { class: 'mono' }, f.permissions),
    h('div', { class: 'actions' },
      f.type === 'file' ? h('button', { class: 'btn sm', onclick: (e) => busy(e.target, () => downloadFile(f.path)) }, 'Unduh') : null,
      h('button', { class: 'btn sm', onclick: (e) => {
        const name = prompt('Nama baru:', f.name); if (!name || name === f.name) return;
        busy(e.target, async () => { await api('POST', `/tenants/${tid}/files/rename`, { path: f.path, new_name: name }); toast('Nama diganti'); refresh(); });
      } }, 'Ganti nama'),
      h('button', { class: 'btn sm danger', onclick: (e) => {
        if (!confirm(`Hapus ${f.type === 'dir' ? 'folder (beserta isinya)' : 'file'} "${f.name}"?`)) return;
        busy(e.target, async () => { await api('DELETE', `/tenants/${tid}/files?path=${encodeURIComponent(f.path)}`); toast(`${f.name} dihapus`); refresh(); });
      } }, 'Hapus')),
  ]);
  if (path) rows.unshift([h('button', { class: 'btn link mono', onclick: go(parts.slice(0, -1).join('/')) }, '../'), '', '', '', '']);

  return h('section', { class: 'card flush' },
    h('div', { class: 'toolbar' },
      h('div', { class: 'topbar' }, crumbs,
        h('div', { class: 'actions' },
          h('button', { class: 'btn', onclick: (e) => {
            const name = prompt('Nama folder baru:'); if (!name) return;
            busy(e.target, async () => { await api('POST', `/tenants/${tid}/files/mkdir`, { path, name }); toast('Folder dibuat'); refresh(); });
          } }, 'Folder baru'),
          h('button', { class: 'btn primary', onclick: () => upload.click() }, 'Upload file'), upload))),
    table(['Nama', 'Ukuran', 'Diubah', 'Izin', 'Aksi'], rows, 'Folder kosong. Upload file website Anda di sini atau lewat FTP.'),
    h('p', { class: 'note' }, 'Semua path dicek di backend agar tidak bisa keluar dari folder public_html tenant.'));
}

// ---------------------------------------------------------------- Domain

async function renderDomains() {
  const tid = store.tenantId;
  const list = (await api('GET', `/tenants/${tid}/domains`)).data;
  const form = h('form', {
    class: 'inline',
    onsubmit: (e) => {
      e.preventDefault();
      busy(form.querySelector('button'), async () => {
        const res = await api('POST', `/tenants/${tid}/domains`, formData(form));
        toast(`Domain ${res.data.name} aktif. DNS: ${res.dns.message}`, res.dns.status === 'created' ? 'ok' : undefined);
        refresh();
      });
    },
  },
  h('label', {}, 'Nama domain', h('input', { name: 'domain', required: true, placeholder: 'budi.domainanda.my.id' })),
  h('label', {}, 'Folder di public_html (opsional)', h('input', { name: 'document_root', placeholder: 'kosong = public_html, atau mis. blog' })),
  h('button', { class: 'btn primary', type: 'submit' }, 'Tambah domain'));

  return h('div', { class: 'stack' },
    h('section', { class: 'card' }, form),
    h('section', { class: 'card flush' },
      table(['Domain', 'Document root', 'DNS otomatis', 'Ditambahkan', 'Aksi'], list.map((d) => [
        h('a', { href: `http://${d.name}`, target: '_blank', rel: 'noopener', class: 'mono' }, d.name),
        h('span', { class: 'mono' }, `public_html${d.document_root ? `/${d.document_root}` : ''}`),
        d.dns_auto ? badge('auto') : h('span', { class: 'badge off' }, 'manual'), fmtDate(d.created_at),
        h('button', { class: 'btn sm danger', onclick: (e) => {
          if (!confirm(`Hapus domain ${d.name}? Record DNS otomatisnya ikut dihapus.`)) return;
          busy(e.target, async () => { await api('DELETE', `/tenants/${tid}/domains/${d.id}`); toast('Domain dihapus'); refresh(); });
        } }, 'Hapus')]), 'Belum ada domain.'),
      h('p', { class: 'note' }, 'Alur: validasi → vhost Nginx → nginx -t → reload → CNAME ke Cloudflare Tunnel. Jika gagal, perubahan dibatalkan.')));
}

// ---------------------------------------------------------------- DNS

async function renderDns() {
  const tid = store.tenantId;
  const res = await api('GET', `/tenants/${tid}/dns-records`);
  const domains = (await api('GET', `/tenants/${tid}/domains`)).data;
  const type = h('select', { name: 'type' }, ['A', 'AAAA', 'CNAME', 'TXT', 'MX'].map((t) => h('option', {}, t)));
  const form = h('form', {
    class: 'inline',
    onsubmit: (e) => {
      e.preventDefault();
      busy(form.querySelector('button'), async () => {
        await api('POST', `/tenants/${tid}/dns-records`, formData(form));
        toast('Record DNS ditambahkan'); refresh();
      });
    },
  },
  h('label', { class: 'narrow' }, 'Tipe', type),
  h('label', {}, 'Nama', h('input', { name: 'name', required: true, list: 'dns-domains', placeholder: domains[0]?.name || 'domain milik tenant' }),
    h('datalist', { id: 'dns-domains' }, domains.map((d) => h('option', { value: d.name })))),
  h('label', {}, 'Isi', h('input', { name: 'content', required: true, placeholder: 'mis. 192.168.1.50 atau v=spf1 -all' })),
  h('label', {}, 'TTL (1 = otomatis)', h('input', { name: 'ttl', type: 'number', min: 1, max: 86400, value: 1 })),
  h('label', {}, 'Prioritas (MX)', h('input', { name: 'priority', type: 'number', min: 0, max: 65535, placeholder: '10' })),
  h('label', { class: 'check' }, h('input', { name: 'proxied', type: 'checkbox' }), 'Proxy Cloudflare'),
  h('button', { class: 'btn primary', type: 'submit' }, 'Tambah record'));

  const m = res.meta;
  return h('div', { class: 'stack' },
    h('div', { class: 'info' },
      `Mode: ${m.mode} · Zona: ${m.zone ?? '(tidak dibatasi)'} · Cloudflare: ${m.configured ? 'terhubung' : 'belum dikonfigurasi'} · Target tunnel: `,
      h('span', { class: 'mono' }, m.tunnel_target)),
    h('section', { class: 'card' }, form),
    h('section', { class: 'card flush' },
      table(['Tipe', 'Nama', 'Isi', 'Proxy', 'TTL', 'Sumber', 'Aksi'], res.data.map((r) => [
        h('span', { class: 'badge off' }, r.type), h('span', { class: 'mono' }, r.name),
        h('td', { class: 'wrap mono' }, r.priority !== null ? `${r.priority} ${r.content}` : r.content),
        r.proxied ? 'Ya' : 'Tidak', r.ttl === 1 ? 'Auto' : r.ttl, badge(r.source),
        h('button', { class: 'btn sm danger', onclick: (e) => {
          if (!confirm(`Hapus record ${r.type} ${r.name}?`)) return;
          busy(e.target, async () => { await api('DELETE', `/tenants/${tid}/dns-records/${r.id}`); toast('Record dihapus'); refresh(); });
        } }, 'Hapus')]), 'Belum ada record DNS.'),
      h('p', { class: 'note' }, 'Record "auto" dibuat saat domain ditambahkan (CNAME ke Cloudflare Tunnel). FTP tidak bisa lewat Tunnel: pakai record A ke IP publik/LAN.')));
}

// ---------------------------------------------------------------- Database

async function renderDatabases() {
  const tid = store.tenantId;
  const t = currentTenant();
  const list = (await api('GET', `/tenants/${tid}/databases`)).data;
  const form = h('form', {
    class: 'inline',
    onsubmit: (e) => {
      e.preventDefault();
      busy(form.querySelector('button'), async () => {
        const res = (await api('POST', `/tenants/${tid}/databases`, formData(form))).data;
        showSecret('Database dibuat', [['Host', res.host], ['Database', res.db_name], ['User', res.db_user], ['Password', res.password]]);
        refresh();
      });
    },
  },
  h('label', {}, 'Nama database', h('div', { class: 'prefix' }, h('span', {}, `${t.slug}_`),
    h('input', { name: 'name', required: true, pattern: '[a-z0-9][a-z0-9_]{0,15}', placeholder: 'toko', title: 'huruf kecil/angka/_, maks 16' }))),
  h('button', { class: 'btn primary', type: 'submit' }, 'Buat database'));

  return h('div', { class: 'stack' },
    h('section', { class: 'card' }, form,
      h('p', { class: 'small muted' }, `User DB bernama sama (${t.slug}_<nama>), host 127.0.0.1, password acak ditampilkan sekali. Dibatasi 15 koneksi & 5000 query/jam.`),
      h('div', { class: 'actions' }, linkButton('phpmyadmin', 'Buka phpMyAdmin'))),
    h('section', { class: 'card flush' },
      table(['Database', 'User', 'Ukuran', 'Dibuat', 'Aksi'], list.map((d) => [
        h('span', { class: 'mono' }, d.db_name), h('span', { class: 'mono' }, d.db_user), fmtBytes(d.size_bytes), fmtDate(d.created_at),
        h('div', { class: 'actions' },
          h('button', { class: 'btn sm', onclick: (e) => {
            if (!confirm(`Buat password baru untuk ${d.db_user}? Website yang memakai password lama harus diperbarui.`)) return;
            busy(e.target, async () => {
              const r = (await api('POST', `/tenants/${tid}/databases/${d.id}/reset-password`)).data;
              showSecret('Password database baru', [['User', r.db_user], ['Password', r.password]]);
            });
          } }, 'Reset password'),
          h('button', { class: 'btn sm danger', onclick: (e) => {
            if (!confirm(`Hapus database ${d.db_name} beserta SEMUA isinya?`)) return;
            busy(e.target, async () => { await api('DELETE', `/tenants/${tid}/databases/${d.id}`); toast('Database dihapus'); refresh(); });
          } }, 'Hapus'))]), 'Belum ada database.')));
}

// ---------------------------------------------------------------- Service Stack

async function renderServices() {
  const services = (await api('GET', '/services')).data;
  const t = currentTenant();
  const usage = t ? (await api('GET', `/tenants/${t.id}/usage`)).data : null;
  const restart = (name) => (e) => {
    if (!confirm(`Restart ${name}? Layanan berhenti sebentar.`)) return;
    busy(e.target, async () => { const r = await api('POST', `/services/${name}/restart`); toast(r.message); refresh(); });
  };
  const bar = (used, max) => { const s = h('span'); s.style.width = `${max ? Math.min(100, (used / max) * 100) : 0}%`; return h('div', { class: 'bar' }, s); };

  return h('div', { class: 'stack' },
    h('div', { class: 'grid' }, services.map((s) => h('div', { class: 'card stack' },
      h('div', {}, h('b', { class: 'mono' }, s.name), h('div', { class: 'small muted' }, s.label)),
      h('div', { class: 'actions' }, badge(s.state === 'active' ? 'running' : s.state),
        isAdmin() ? h('button', { class: 'btn sm', onclick: restart(s.name) }, 'Restart') : null)))),
    usage ? h('section', { class: 'card stack' },
      h('h2', {}, `Pemakaian akun ${t.slug}`),
      h('div', { class: 'grid' },
        h('div', {}, h('div', { class: 'stat-label' }, 'Disk /home'), h('div', { class: 'stat-value' }, `${fmtBytes(usage.disk_bytes)} / ${fmtBytes(usage.disk_quota_bytes)}`), bar(usage.disk_bytes, usage.disk_quota_bytes)),
        h('div', {}, h('div', { class: 'stat-label' }, 'Proses aktif'), h('div', { class: 'stat-value' }, `${usage.processes ?? '—'} / 64`), bar(usage.processes ?? 0, 64)),
        h('div', {}, h('div', { class: 'stat-label' }, 'Domain · Database · FTP'),
          h('div', { class: 'stat-value' }, `${usage.domains.used}/${usage.domains.max} · ${usage.databases.used}/${usage.databases.max} · ${usage.ftp.used}/${usage.ftp.max}`))),
      h('div', { class: 'actions' }, linkButton('terminal', 'Buka Web Terminal'), linkButton('phpmyadmin', 'Buka phpMyAdmin'))) : null,
    h('p', { class: 'small muted' }, 'Proses akun dibatasi PAM limits (maks 64 proses, nice +10) dan pool PHP per akun (maks 5 worker, 512 MB). cloudflared berjalan di Ubuntu Host, di luar container.'));
}

// ---------------------------------------------------------------- FTP

async function renderFtp() {
  const tid = store.tenantId;
  const t = currentTenant();
  const list = (await api('GET', `/tenants/${tid}/ftp-accounts`)).data;
  const form = h('form', {
    class: 'inline',
    onsubmit: (e) => {
      e.preventDefault();
      busy(form.querySelector('button'), async () => {
        const res = (await api('POST', `/tenants/${tid}/ftp-accounts`, formData(form))).data;
        if (res.password) showSecret('Akun FTP dibuat', [['Host', 'IP LAN Ubuntu Host'], ['Port', '21'], ['Username', res.username], ['Password', res.password]]);
        else toast(`Akun ${res.username} dibuat`);
        refresh();
      });
    },
  },
  h('label', {}, 'Username', h('div', { class: 'prefix' }, h('span', {}, `${t.slug}_`),
    h('input', { name: 'username', required: true, pattern: '[a-z0-9][a-z0-9_]{0,15}', placeholder: 'upload' }))),
  h('label', {}, 'Folder (opsional)', h('input', { name: 'folder', placeholder: 'kosong = public_html' })),
  h('label', {}, 'Password (opsional)', h('input', { name: 'password', type: 'password', minlength: 8, autocomplete: 'new-password', placeholder: 'kosong = dibuat acak' })),
  h('button', { class: 'btn primary', type: 'submit' }, 'Buat akun FTP'));

  return h('div', { class: 'stack' },
    h('div', { class: 'row' },
      h('section', { class: 'card' }, h('h2', {}, 'Info koneksi (FileZilla)'),
        h('div', {}, 'Host: ', h('span', { class: 'mono' }, 'IP LAN Ubuntu Host'), ' (proxy LXD port 21, Tahap 1.2 Langkah 7.3 — FTP tidak lewat Cloudflare Tunnel)'),
        h('div', {}, 'Port: ', h('span', { class: 'mono' }, '21'), ' · Enkripsi: ', h('span', { class: 'mono' }, 'Use explicit FTP over TLS if available')),
        h('div', {}, 'Mode pasif: port ', h('span', { class: 'mono' }, '30000–30050')),
        h('div', {}, 'Kuota: ', h('span', { class: 'mono' }, fmtBytes(t.disk_mb * 1048576)), ' · Kecepatan maks ', h('span', { class: 'mono' }, '5 MB/s'))),
      h('section', { class: 'card' }, form)),
    h('section', { class: 'card flush' },
      table(['Username', 'Folder', 'Dibuat', 'Aksi'], list.map((a) => [
        h('span', { class: 'mono' }, a.username), h('span', { class: 'mono' }, `public_html${a.home_dir ? `/${a.home_dir}` : ''}`), fmtDate(a.created_at),
        h('div', { class: 'actions' },
          h('button', { class: 'btn sm', onclick: (e) => {
            const pw = prompt(`Password baru untuk ${a.username} (min 8 karakter).\nKosongkan untuk dibuat acak:`);
            if (pw === null) return;
            busy(e.target, async () => {
              const r = (await api('POST', `/tenants/${tid}/ftp-accounts/${a.id}/reset-password`, { password: pw })).data;
              if (r.password) showSecret('Password FTP baru', [['Username', r.username], ['Password', r.password]]); else toast('Password diganti');
            });
          } }, 'Ganti password'),
          h('button', { class: 'btn sm danger', onclick: (e) => {
            if (!confirm(`Hapus akun FTP ${a.username}? File di server tidak ikut terhapus.`)) return;
            busy(e.target, async () => { await api('DELETE', `/tenants/${tid}/ftp-accounts/${a.id}`); toast('Akun FTP dihapus'); refresh(); });
          } }, 'Hapus'))]), 'Belum ada akun FTP.')));
}

// ---------------------------------------------------------------- Logs

async function renderLogs() {
  const filters = JSON.parse(sessionStorage.getItem('mh_log_filters') || '{}');
  const q = new URLSearchParams({ page: store.logPage, per_page: 20 });
  for (const [k, v] of Object.entries(filters)) if (v) q.set(k, v);
  const res = await api('GET', `/logs?${q}`);
  const pages = Math.max(1, Math.ceil(res.meta.total / res.meta.per_page));

  const form = h('form', {
    class: 'inline',
    onsubmit: (e) => {
      e.preventDefault();
      sessionStorage.setItem('mh_log_filters', JSON.stringify(formData(form)));
      store.logPage = 1; refresh();
    },
  },
  isAdmin() ? h('label', {}, 'Tenant', h('select', { name: 'tenant_id' }, h('option', { value: '' }, 'Semua'),
    store.tenants.map((t) => h('option', { value: t.id, selected: String(t.id) === String(filters.tenant_id) }, t.slug)))) : null,
  h('label', {}, 'Aksi', h('input', { name: 'action', value: filters.action || '', placeholder: 'mis. domain.create', list: 'log-actions' }),
    h('datalist', { id: 'log-actions' }, ['tenant.create', 'tenant.delete', 'domain.create', 'domain.delete', 'dns.create', 'dns.delete',
      'db.create', 'db.delete', 'db.reset_password', 'ftp.create', 'ftp.delete', 'ftp.reset_password', 'service.start', 'service.stop',
      'service.restart', 'file.upload', 'file.mkdir', 'file.rename', 'file.delete'].map((a) => h('option', { value: a })))),
  h('label', {}, 'Status', h('select', { name: 'status' }, ['', 'success', 'failed', 'pending'].map((s) => h('option', { value: s, selected: s === (filters.status || '') }, s || 'Semua')))),
  h('button', { class: 'btn', type: 'submit' }, 'Terapkan filter'));

  return h('div', { class: 'stack' },
    h('section', { class: 'card' }, form),
    h('section', { class: 'card flush' },
      table(['Waktu', 'User', 'Tenant', 'Aksi', 'Target', 'Status', 'Pesan'], res.data.map((l) => [
        fmtDate(l.created_at), l.username ?? '—', h('span', { class: 'mono' }, l.tenant_slug ?? '—'), h('span', { class: 'mono' }, l.action),
        h('span', { class: 'mono' }, l.target), badge(l.status), h('td', { class: 'wrap small muted' }, l.message ?? '')]), 'Tidak ada log.'),
      h('div', { class: 'topbar note' }, `Halaman ${res.meta.page} dari ${pages} · ${res.meta.total} log`,
        h('div', { class: 'actions' },
          h('button', { class: 'btn sm', disabled: res.meta.page <= 1, onclick: () => { store.logPage--; refresh(); } }, 'Sebelumnya'),
          h('button', { class: 'btn sm', disabled: res.meta.page >= pages, onclick: () => { store.logPage++; refresh(); } }, 'Berikutnya')))));
}

// ---------------------------------------------------------------- mulai

window.addEventListener('hashchange', () => {
  store.section = location.hash.slice(1) || 'dashboard';
  store.logPage = 1;
  render();
});
render();
