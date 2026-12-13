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

/**
 * Dialog standar (pengganti confirm/prompt bawaan browser).
 * opts: title, message, confirmText, danger, typeToConfirm, input {label,type,value,placeholder,minlength,optional}, select {label,options,value}
 * Hasil: false/null bila dibatalkan; true (konfirmasi) atau nilai input/select.
 */
function dialog(opts) {
  return new Promise((resolve) => {
    const prev = document.activeElement;
    let field = null;
    if (opts.select) {
      field = h('select', { name: 'v', required: true }, opts.select.options.map((o) => h('option', { value: o.value, selected: o.value === opts.select.value }, o.label)));
    } else if (opts.input) {
      field = h('input', { name: 'v', type: opts.input.type || 'text', value: opts.input.value ?? '', placeholder: opts.input.placeholder || '',
        minlength: opts.input.minlength || null, required: !opts.input.optional, autocomplete: 'off' });
    } else if (opts.typeToConfirm) {
      field = h('input', { name: 'v', autocomplete: 'off', spellcheck: 'false', placeholder: opts.typeToConfirm });
    }
    const ok = h('button', { class: `btn ${opts.danger ? 'danger-solid' : 'primary'}`, type: 'submit' }, opts.confirmText || 'Lanjutkan');
    const done = (value) => { bg.remove(); document.removeEventListener('keydown', onKey); prev?.focus?.(); resolve(value); };
    const onKey = (e) => { if (e.key === 'Escape') done(opts.input || opts.select ? null : false); };
    if (opts.typeToConfirm) {
      ok.disabled = true;
      field.addEventListener('input', () => { ok.disabled = field.value.trim() !== opts.typeToConfirm; });
    }
    const form = h('form', {
      class: 'modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': opts.title,
      onsubmit: (e) => { e.preventDefault(); done(opts.input || opts.select ? field.value.trim() : true); },
    },
    h('h2', {}, opts.title),
    opts.message ? h('p', { class: 'dialog-msg' }, opts.message) : null,
    opts.warning ? h('div', { class: 'alert' }, opts.warning) : null,
    field ? h('label', {}, h('span', {}, opts.select?.label || opts.input?.label || ['Ketik ', h('b', { class: 'mono' }, opts.typeToConfirm), ' untuk konfirmasi']), field) : null,
    h('div', { class: 'actions end' },
      h('button', { class: 'btn', type: 'button', onclick: () => done(opts.input || opts.select ? null : false) }, 'Batal'), ok));
    const bg = h('div', { class: 'modal-bg', onclick: (e) => { if (e.target === bg) done(opts.input || opts.select ? null : false); } }, form);
    document.body.append(bg);
    document.addEventListener('keydown', onKey);
    (field || ok).focus();
  });
}
const confirmDialog = (opts) => dialog(opts);
const promptDialog = (opts) => dialog(opts);

/** Ikon garis sederhana (SVG dibuat lewat DOM, bukan innerHTML). */
const ICONS = {
  dashboard: 'M3 13h8V3H3zM13 21h8V11h-8zM3 21h8v-6H3zM13 3v6h8V3z',
  orders: 'M6 2h12l2 4v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6zM4 6h16M9 10a3 3 0 0 0 6 0',
  tenants: 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8',
  files: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
  domains: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20',
  dns: 'M4 4h16v6H4zM4 14h16v6H4zM8 7h.01M8 17h.01',
  databases: 'M12 8c4.4 0 8-1.3 8-3s-3.6-3-8-3-8 1.3-8 3 3.6 3 8 3M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3',
  services: 'M22 12h-4l-3 9L9 3l-3 9H2',
  ftp: 'M12 3v12M7 10l5 5 5-5M5 21h14',
  logs: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h5',
  menu: 'M3 6h18M3 12h18M3 18h18',
  folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
  file: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6',
  logout: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
};
function icon(name, cls = 'ico') {
  const NS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('class', cls); svg.setAttribute('aria-hidden', 'true');
  const path = document.createElementNS(NS, 'path');
  path.setAttribute('d', ICONS[name] || ICONS.file);
  svg.append(path);
  return svg;
}

const STATUS_LABEL = { success: 'Berhasil', active: 'Aktif', running: 'Berjalan', created: 'Dibuat', auto: 'Otomatis', approved: 'Disetujui',
  failed: 'Gagal', rejected: 'Ditolak', pending: 'Menunggu', provisioning: 'Diproses', skipped: 'Dilewati', inactive: 'Mati', manual: 'Manual' };

function badge(status) {
  const map = { success: 'ok', active: 'ok', running: 'ok', created: 'ok', auto: 'ok', approved: 'ok',
    failed: 'fail', rejected: 'fail', pending: 'pend', provisioning: 'pend', skipped: 'pend' };
  return h('span', { class: `badge ${map[status] || 'off'}`, title: status }, STATUS_LABEL[status] || status);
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
  if (button) { button.disabled = true; button.classList.add('loading'); }
  try { return await fn(); } catch (e) { toast(e.message, 'fail'); return undefined; } finally { if (button) { button.disabled = false; button.classList.remove('loading'); } }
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
  { id: 'dashboard', group: 'Utama', label: 'Dashboard', desc: 'Ringkasan server dan akun hosting.', render: renderDashboard },
  { id: 'orders', group: 'Utama', label: 'Pesanan', desc: 'Pesanan dari Web Official. Setujui untuk membuat akun dan login pelanggan otomatis.', admin: true, render: renderOrders },
  { id: 'tenants', group: 'Utama', label: 'Akun Hosting', desc: 'Akun pelanggan beserta paket hostingnya.', admin: true, render: renderTenants },
  { id: 'files', group: 'Website', label: 'Files', desc: 'Kelola file website di folder public_html.', tenant: true, render: renderFiles },
  { id: 'domains', group: 'Website', label: 'Domain', desc: 'Domain dan subdomain yang mengarah ke website ini.', tenant: true, render: renderDomains },
  { id: 'dns', group: 'Website', label: 'DNS', desc: 'Record DNS di Cloudflare, dibuat otomatis saat domain ditambahkan.', tenant: true, render: renderDns },
  { id: 'databases', group: 'Website', label: 'Database', desc: 'Database MariaDB untuk website (maks 15 koneksi per user).', tenant: true, render: renderDatabases },
  { id: 'ftp', group: 'Website', label: 'Manage FTP', desc: 'Akun FTP untuk mengunggah file dari komputer, mis. lewat FileZilla.', tenant: true, render: renderFtp },
  { id: 'services', group: 'Sistem', label: 'Service Stack', desc: 'Status layanan server dan pemakaian sumber daya akun.', tenant: 'optional', render: renderServices },
  { id: 'logs', group: 'Sistem', label: 'Provisioning Logs', desc: 'Riwayat semua aksi: siapa, apa, kapan, dan hasilnya.', render: renderLogs },
];

/** Alamat Web Official, mis. panel.cat-server.my.id → cat-server.my.id. */
const websiteUrl = () => (location.hostname.startsWith('panel.') ? `https://${location.hostname.slice(6)}` : null);

function render() {
  const app = document.getElementById('app');
  app.replaceChildren(store.token ? renderLayout() : renderLogin());
}

function renderLogin() {
  const error = h('div', { class: 'alert', role: 'alert', hidden: true });
  const pw = h('input', { name: 'password', type: 'password', autocomplete: 'current-password', required: true });
  const toggle = h('button', { type: 'button', class: 'pw-toggle', 'aria-label': 'Tampilkan password',
    onclick: () => { const show = pw.type === 'password'; pw.type = show ? 'text' : 'password'; toggle.textContent = show ? 'Sembunyikan' : 'Tampilkan'; toggle.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password'); } }, 'Tampilkan');
  const site = websiteUrl();
  const form = h('form', {
    class: 'login-card',
    onsubmit: async (e) => {
      e.preventDefault();
      const btn = form.querySelector('button[type=submit]');
      error.hidden = true; btn.disabled = true; btn.classList.add('loading');
      try {
        const res = await api('POST', '/auth/login', formData(form));
        store.token = res.token; store.user = res.user; saveSession();
        location.hash = store.section; render();
      } catch (err) { error.textContent = err.message; error.hidden = false; } finally { btn.disabled = false; btn.classList.remove('loading'); }
    },
  },
  h('div', { class: 'brand' }, h('div', { class: 'brand-logo', 'aria-hidden': 'true' }, 'C'),
    h('div', {}, h('div', { class: 'brand-name' }, 'CatPanel'), h('div', { class: 'small muted' }, 'Panel hosting Cat-Server'))),
  h('div', {}, h('h1', {}, 'Masuk'), h('p', { class: 'muted small' }, 'Kelola website, domain, database, dan FTP Anda.')),
  error,
  h('label', {}, 'Username', h('input', { name: 'username', autocomplete: 'username', autocapitalize: 'none', spellcheck: 'false', required: true, autofocus: true })),
  h('label', {}, 'Password', h('div', { class: 'pw-wrap' }, pw, toggle)),
  h('button', { class: 'btn primary block', type: 'submit' }, 'Masuk'),
  h('p', { class: 'small muted center' }, 'Belum punya akun? ', h('a', { href: 'pesan.html' }, 'Pesan hosting'),
    site ? [' · ', h('a', { href: site }, 'Kembali ke website')] : null),
  location.port === '5500' ? h('p', { class: 'small muted center' }, `API: ${API_BASE}`) : null);
  return h('main', { class: 'login' }, form);
}

function renderLayout() {
  const visible = SECTIONS.filter((s) => !s.admin || isAdmin());
  if (!visible.some((s) => s.id === store.section)) store.section = 'dashboard';
  const section = visible.find((s) => s.id === store.section);
  const needsTenant = section.tenant || (!isAdmin() && section.id === 'dashboard');

  const content = h('div', { class: 'content' }, h('div', { class: 'card skeleton', 'aria-busy': 'true' }, 'Memuat…'));
  const tenantSelect = h('select', {
    'aria-label': 'Akun yang dikelola',
    onchange: (e) => { store.tenantId = Number(e.target.value); store.filePath = ''; saveSession(); render(); },
  });
  const tenantBox = h('div', { class: 'tenant-box', hidden: !needsTenant });

  const closeMenu = () => layout.classList.remove('menu-open');
  const groups = [...new Set(visible.map((s) => s.group))];
  const navButtons = {};
  const nav = h('div', { class: 'nav' }, groups.map((g) => [
    h('div', { class: 'nav-group' }, g),
    visible.filter((s) => s.group === g).map((s) => {
      navButtons[s.id] = h('button', {
        'aria-current': s.id === store.section ? 'page' : null,
        onclick: () => { closeMenu(); location.hash = s.id; },
      }, icon(s.id), h('span', {}, s.label));
      return navButtons[s.id];
    }),
  ]));

  const layout = h('div', { class: 'layout' },
    h('nav', { class: 'sidebar', id: 'sidebar', 'aria-label': 'Menu utama' },
      h('div', { class: 'brand' }, h('div', { class: 'brand-logo', 'aria-hidden': 'true' }, 'C'),
        h('div', {}, h('div', { class: 'brand-name' }, 'CatPanel'), h('div', { class: 'small' }, 'Cat-Server Hosting'))),
      nav,
      h('div', { class: 'side-info' },
        h('div', { class: 'user-chip' }, h('span', { class: 'avatar', 'aria-hidden': 'true' }, store.user.username.slice(0, 1).toUpperCase()),
          h('div', {}, h('b', {}, store.user.username), h('div', { class: 'small' }, store.user.role === 'admin' ? 'Administrator' : 'Pelanggan'))),
        h('button', { class: 'btn sm ghost-dark', onclick: logout }, icon('logout'), 'Keluar'))),
    h('div', { class: 'scrim', onclick: closeMenu }),
    h('main', { class: 'main' },
      h('div', { class: 'mobilebar' },
        h('button', { class: 'icon-btn', 'aria-label': 'Buka menu', 'aria-controls': 'sidebar', onclick: () => layout.classList.add('menu-open') }, icon('menu')),
        h('b', {}, 'CatPanel')),
      h('header', { class: 'topbar' },
        h('div', {}, h('h1', {}, section.label), h('p', { class: 'muted' }, section.desc)),
        tenantBox),
      content));

  (async () => {
    try {
      await loadTenants();
      if (store.tenants.length > 1 || isAdmin()) {
        tenantSelect.replaceChildren(...store.tenants.map((t) => h('option', { value: t.id, selected: t.id === store.tenantId }, `${t.name} (${t.slug})`)));
        tenantSelect.disabled = !store.tenants.length;
        tenantBox.replaceChildren(h('label', { class: 'check' }, h('span', { class: 'muted' }, 'Akun'), tenantSelect));
      } else if (currentTenant()) {
        const t = currentTenant();
        tenantBox.replaceChildren(h('div', { class: 'tenant-chip' }, h('b', {}, t.name), h('span', { class: 'mono muted' }, ` ${t.slug}`)));
      }
      api('GET', '/health').then((r) => { store.links = r.links || {}; }).catch(() => {});
      if (isAdmin()) {
        api('GET', '/orders?status=pending').then((r) => {
          if (r.data.length && navButtons.orders) navButtons.orders.append(h('span', { class: 'count', 'aria-label': `${r.data.length} pesanan menunggu` }, r.data.length));
        }).catch(() => {});
      }

      if (section.tenant === true && !currentTenant()) {
        content.replaceChildren(h('div', { class: 'card empty' },
          isAdmin() ? ['Belum ada akun hosting. ', h('button', { class: 'btn link', onclick: () => { location.hash = 'tenants'; } }, 'Buat akun dulu')]
            : 'Akun panel Anda belum terhubung ke akun hosting. Hubungi call center.'));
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

  const approve = (o) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: 'Setujui pesanan?', confirmText: 'Setujui & buat akun',
      message: `Akun hosting "${o.slug}" (${planLabel(o.plan)}) untuk ${o.name} akan dibuat, beserta login CatPanel dan subdomainnya.` })) return;
    busy(btn, async () => {
      const r = (await api('POST', `/orders/${o.id}/approve`)).data;
      const rows = [['Nama', r.name], ['Login panel', `${location.origin}`], ['Username', r.username], ['Password', r.password]];
      if (r.website) rows.push(['Website', r.website]);
      if (store.links.terminal) rows.push(['Web Terminal', store.links.terminal]);
      showSecret('Pesanan disetujui', rows,
        `${r.website_note ? `${r.website_note}. ` : ''}Kirim data ini ke pelanggan lewat WhatsApp (${r.phone}). Password sama untuk CatPanel dan Web Terminal, dan tidak bisa dilihat lagi.`);
      refresh();
    });
  };
  const reject = (o) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: 'Tolak pesanan?', message: `Pesanan ${o.name} (${o.slug}) akan ditandai ditolak.`, confirmText: 'Tolak pesanan', danger: true })) return;
    busy(btn, async () => { await api('POST', `/orders/${o.id}/reject`); toast('Pesanan ditolak'); refresh(); });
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

  const del = (t) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: `Hapus akun ${t.slug}?`, danger: true, confirmText: 'Hapus permanen', typeToConfirm: t.slug,
      message: `Semua website, domain, database, akun FTP, dan login milik "${t.name}" akan dihapus permanen dan tidak bisa dikembalikan.`,
      warning: t.plan === 'utama' ? 'Ini akun UTAMA (domain utama / company profile). Menghapusnya membuat website utama tidak bisa diakses.' : null })) return;
    busy(btn, async () => { await api('DELETE', `/tenants/${t.id}`); toast(`Akun ${t.slug} dihapus`); refresh(); });
  };
  const changePlan = (t) => async (e) => {
    const btn = e.currentTarget;
    const key = await promptDialog({ title: `Ganti paket ${t.slug}`, confirmText: 'Simpan paket',
      message: 'Batas domain, database, FTP, dan kuota disk langsung mengikuti paket baru.',
      select: { label: 'Paket', value: t.plan, options: store.plans.map((p) => ({ value: p.key, label: `${p.label} — ${rupiah(p.price_month)}` })) } });
    if (!key || key === t.plan) return;
    busy(btn, async () => { await api('PATCH', `/tenants/${t.id}`, { plan: key }); toast(`Paket ${t.slug} → ${planLabel(key)}`); refresh(); });
  };
  const resetPw = (t) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: 'Buat password baru?', confirmText: 'Buat password baru',
      message: `Password Linux (login Web Terminal) milik ${t.slug} diganti. Password lama tidak berlaku lagi. Login CatPanel tidak berubah.` })) return;
    busy(btn, async () => {
      const r = (await api('POST', `/tenants/${t.id}/reset-password`)).data;
      showSecret('Password Linux baru', [['Username', r.slug], ['Password', r.password]]);
    });
  };

  return h('div', { class: 'stack' },
    h('section', { class: 'card' }, h('h2', {}, 'Buat akun hosting baru'), form,
      h('p', { class: 'small muted' }, 'Akun baru otomatis mendapat folder website, login Web Terminal, dan batas sesuai paket. Password tampil sekali setelah akun dibuat.')),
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
      ? h('button', { class: 'btn link file-name', onclick: go(f.path) }, icon('folder', 'ico folder'), `${f.name}/`)
      : h('span', { class: 'file-name' }, icon('file', 'ico'), f.name),
    f.type === 'dir' ? 'folder' : fmtBytes(f.size), fmtDate(f.modified), h('span', { class: 'mono' }, f.permissions),
    h('div', { class: 'actions' },
      f.type === 'file' ? h('button', { class: 'btn sm', onclick: (e) => busy(e.target, () => downloadFile(f.path)) }, 'Unduh') : null,
      h('button', { class: 'btn sm', onclick: async (e) => {
        const btn = e.currentTarget;
        const name = await promptDialog({ title: 'Ganti nama', confirmText: 'Simpan', input: { label: 'Nama baru', value: f.name } });
        if (!name || name === f.name) return;
        busy(btn, async () => { await api('POST', `/tenants/${tid}/files/rename`, { path: f.path, new_name: name }); toast('Nama diganti'); refresh(); });
      } }, 'Ganti nama'),
      h('button', { class: 'btn sm danger', onclick: async (e) => {
        const btn = e.currentTarget;
        if (!await confirmDialog({ title: `Hapus ${f.type === 'dir' ? 'folder' : 'file'}?`, danger: true, confirmText: 'Hapus',
          message: `"${f.name}"${f.type === 'dir' ? ' beserta seluruh isinya' : ''} akan dihapus permanen.` })) return;
        busy(btn, async () => { await api('DELETE', `/tenants/${tid}/files?path=${encodeURIComponent(f.path)}`); toast(`${f.name} dihapus`); refresh(); });
      } }, 'Hapus')),
  ]);
  if (path) rows.unshift([h('button', { class: 'btn link mono', onclick: go(parts.slice(0, -1).join('/')) }, '../'), '', '', '', '']);

  return h('section', { class: 'card flush' },
    h('div', { class: 'toolbar' },
      h('div', { class: 'topbar' }, crumbs,
        h('div', { class: 'actions' },
          h('button', { class: 'btn', onclick: async (e) => {
            const btn = e.currentTarget;
            const name = await promptDialog({ title: 'Folder baru', confirmText: 'Buat folder', input: { label: 'Nama folder', placeholder: 'mis. gambar' } });
            if (!name) return;
            busy(btn, async () => { await api('POST', `/tenants/${tid}/files/mkdir`, { path, name }); toast('Folder dibuat'); refresh(); });
          } }, 'Folder baru'),
          h('button', { class: 'btn primary', onclick: () => upload.click() }, 'Upload file'), upload))),
    table(['Nama', 'Ukuran', 'Diubah', 'Izin', 'Aksi'], rows, 'Folder kosong. Upload file website Anda di sini atau lewat FTP.'),
    h('p', { class: 'note' }, 'Anda hanya dapat mengelola file di dalam folder website (public_html) akun ini.'));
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
        h('button', { class: 'btn sm danger', onclick: async (e) => {
          const btn = e.currentTarget;
          if (!await confirmDialog({ title: `Hapus domain ${d.name}?`, danger: true, confirmText: 'Hapus domain',
            message: 'Website di alamat ini berhenti bisa diakses. File di folder website tidak ikut terhapus.' })) return;
          busy(btn, async () => { await api('DELETE', `/tenants/${tid}/domains/${d.id}`); toast('Domain dihapus'); refresh(); });
        } }, 'Hapus')]), 'Belum ada domain.'),
      h('p', { class: 'note' }, 'Domain baru langsung aktif lewat HTTPS. Bila ada yang gagal, perubahan dibatalkan otomatis.')));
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
        h('button', { class: 'btn sm danger', onclick: async (e) => {
          const btn = e.currentTarget;
          if (!await confirmDialog({ title: 'Hapus record DNS?', danger: true, confirmText: 'Hapus record', message: `${r.type} ${r.name} akan dihapus dari Cloudflare.` })) return;
          busy(btn, async () => { await api('DELETE', `/tenants/${tid}/dns-records/${r.id}`); toast('Record dihapus'); refresh(); });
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
          h('button', { class: 'btn sm', onclick: async (e) => {
            const btn = e.currentTarget;
            if (!await confirmDialog({ title: 'Buat password database baru?', confirmText: 'Buat password baru',
              message: `Website yang memakai user ${d.db_user} harus diperbarui dengan password baru.` })) return;
            busy(btn, async () => {
              const r = (await api('POST', `/tenants/${tid}/databases/${d.id}/reset-password`)).data;
              showSecret('Password database baru', [['User', r.db_user], ['Password', r.password]]);
            });
          } }, 'Reset password'),
          h('button', { class: 'btn sm danger', onclick: async (e) => {
            const btn = e.currentTarget;
            if (!await confirmDialog({ title: `Hapus database ${d.db_name}?`, danger: true, confirmText: 'Hapus database', typeToConfirm: d.db_name,
              message: 'Seluruh tabel dan data di database ini akan dihapus permanen.' })) return;
            busy(btn, async () => { await api('DELETE', `/tenants/${tid}/databases/${d.id}`); toast('Database dihapus'); refresh(); });
          } }, 'Hapus'))]), 'Belum ada database.')));
}

// ---------------------------------------------------------------- Service Stack

async function renderServices() {
  const services = (await api('GET', '/services')).data;
  const t = currentTenant();
  const usage = t ? (await api('GET', `/tenants/${t.id}/usage`)).data : null;
  const restart = (name) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: `Restart ${name}?`, confirmText: 'Restart', message: 'Layanan berhenti beberapa detik untuk semua pelanggan.' })) return;
    busy(btn, async () => { const r = await api('POST', `/services/${name}/restart`); toast(r.message); refresh(); });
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
          h('button', { class: 'btn sm', onclick: async (e) => {
            const btn = e.currentTarget;
            const pw = await promptDialog({ title: `Ganti password ${a.username}`, confirmText: 'Simpan',
              message: 'Kosongkan untuk dibuat acak (ditampilkan sekali).',
              input: { label: 'Password baru (min 8 karakter)', type: 'password', minlength: 8, optional: true } });
            if (pw === null) return;
            busy(btn, async () => {
              const r = (await api('POST', `/tenants/${tid}/ftp-accounts/${a.id}/reset-password`, { password: pw })).data;
              if (r.password) showSecret('Password FTP baru', [['Username', r.username], ['Password', r.password]]); else toast('Password diganti');
            });
          } }, 'Ganti password'),
          h('button', { class: 'btn sm danger', onclick: async (e) => {
            const btn = e.currentTarget;
            if (!await confirmDialog({ title: `Hapus akun FTP ${a.username}?`, danger: true, confirmText: 'Hapus akun FTP', message: 'File website tidak ikut terhapus.' })) return;
            busy(btn, async () => { await api('DELETE', `/tenants/${tid}/ftp-accounts/${a.id}`); toast('Akun FTP dihapus'); refresh(); });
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
