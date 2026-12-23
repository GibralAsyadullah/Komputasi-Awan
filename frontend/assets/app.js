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

/** Tema terang/gelap: pilihan tersimpan di browser; bila belum memilih, ikut pengaturan sistem. */
const THEME_KEY = 'mh_theme';
const currentTheme = () => localStorage.getItem(THEME_KEY) || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
const applyTheme = (t) => { document.documentElement.dataset.theme = t; };
applyTheme(currentTheme());

const store = {
  token: sessionStorage.getItem('mh_token'),
  user: JSON.parse(sessionStorage.getItem('mh_user') || 'null'),
  tenants: [],
  tenantId: Number(sessionStorage.getItem('mh_tenant')) || null,
  section: location.hash.slice(1).split('?')[0],
  filePath: '',
  filesView: 'files',
  logPage: 1,
  plans: [],
  links: {},
  payInvoice: null,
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
  help: 'M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3M12 17h.01M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20',
  check: 'M20 6 9 17l-5-5',
  cpu: 'M9 3v3M15 3v3M9 18v3M15 18v3M3 9h3M3 15h3M18 9h3M18 15h3M6 6h12v12H6zM10 10h4v4h-4z',
  memory: 'M2 8h20v8H2zM6 8v8M10 8v8M14 8v8M18 8v8M4 16v3M20 16v3',
  disk: 'M4 6c0-1.7 3.6-3 8-3s8 1.3 8 3-3.6 3-8 3-8-1.3-8-3zM4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6',
  home: 'M3 13h8V3H3zM13 21h8V11h-8zM3 21h8v-6H3zM13 3v6h8V3z',
  dashboard: 'M3 13h8V3H3zM13 21h8V11h-8zM3 21h8v-6H3zM13 3v6h8V3z',
  order: 'M6 2h12l2 4v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6zM4 6h16M9 10a3 3 0 0 0 6 0',
  billing: 'M2 5h20v14H2zM2 10h20M6 15h4',
  customers: 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8',
  profile: 'M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8',
  back: 'M19 12H5M12 19l-7-7 7-7',
  orders: 'M6 2h12l2 4v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6zM4 6h16M9 10a3 3 0 0 0 6 0',
  tenants: 'M4 4h16v6H4zM4 14h16v6H4zM8 7h.01M8 17h.01',
  files: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
  domains: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20',
  dns: 'M4 4h16v6H4zM4 14h16v6H4zM8 7h.01M8 17h.01',
  databases: 'M12 8c4.4 0 8-1.3 8-3s-3.6-3-8-3-8 1.3-8 3 3.6 3 8 3M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3',
  services: 'M4 4h16v6H4zM4 14h16v6H4zM8 7h.01M8 17h.01',
  stack: 'M22 12h-4l-3 9L9 3l-3 9H2',
  reports: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
  ftp: 'M12 3v12M7 10l5 5 5-5M5 21h14',
  logs: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h5',
  menu: 'M3 6h18M3 12h18M3 18h18',
  folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
  file: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6',
  chat: 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2zM8 9h8M8 13h5',
  send: 'M22 2 11 13M22 2l-7 20-4-9-9-4z',
  moon: 'M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z',
  sun: 'M12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10M12 1v2M12 21v2M4.2 4.2l1.4 1.4M18.4 18.4l1.4 1.4M1 12h2M21 12h2M4.2 19.8l1.4-1.4M18.4 5.6l1.4-1.4',
  logout: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
};
/** Ikon dengan isian lembut (duotone) hanya untuk bentuk tertutup supaya tetap bersih. */
const DUO = new Set(['reports', 'dashboard', 'home', 'services', 'tenants', 'dns', 'order', 'orders', 'billing', 'files', 'folder', 'file', 'logs', 'chat', 'databases', 'disk', 'memory', 'cpu', 'customers', 'profile', 'help', 'domains']);
/** Warna ikon per menu: dipakai pada chip ikon di menu, judul halaman, dan kartu statistik. */
const TONES = { dashboard: 'blue', home: 'blue', services: 'indigo', tenants: 'indigo', order: 'amber', orders: 'amber', billing: 'green', customers: 'violet', files: 'amber',
  reports: 'amber', domains: 'teal', dns: 'sky', databases: 'violet', ftp: 'green', stack: 'rose', logs: 'slate', help: 'sky', profile: 'slate', chat: 'pink', cpu: 'blue', memory: 'violet', disk: 'amber', back: 'slate' };
/** Ikon di dalam kotak berwarna. variant: '' (lembut) | 'solid' (gradasi) | 'lg' (besar). */
function iconChip(name, variant = '') {
  return h('span', { class: `chip-ico tone-${TONES[name] || 'blue'} ${variant}`.trim(), 'aria-hidden': 'true' }, icon(name));
}
function icon(name, cls = 'ico') {
  const NS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('class', DUO.has(name) ? `${cls} duo` : cls); svg.setAttribute('aria-hidden', 'true');
  const path = document.createElementNS(NS, 'path');
  path.setAttribute('d', ICONS[name] || ICONS.file);
  svg.append(path);
  return svg;
}

const STATUS_LABEL = { unpaid: 'Belum dibayar', verifying: 'Diverifikasi', paid: 'Lunas', cancelled: 'Dibatalkan', suspended: 'Ditangguhkan', success: 'Berhasil', active: 'Aktif', running: 'Berjalan', created: 'Dibuat', auto: 'Otomatis', approved: 'Disetujui',
  failed: 'Gagal', rejected: 'Ditolak', pending: 'Menunggu', provisioning: 'Diproses', skipped: 'Dilewati', inactive: 'Mati', manual: 'Manual',
  expiring: 'Segera berakhir', overdue: 'Lewat jatuh tempo', no_expiry: 'Tanpa batas' };

function badge(status) {
  const map = { success: 'ok', active: 'ok', running: 'ok', created: 'ok', auto: 'ok', approved: 'ok', paid: 'ok',
    failed: 'fail', rejected: 'fail', suspended: 'fail', pending: 'pend', unpaid: 'pend', verifying: 'info', cancelled: 'off', provisioning: 'pend', skipped: 'pend', expiring: 'pend', overdue: 'fail' };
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
  // data-label dipakai CSS agar di layar kecil tiap baris tampil sebagai kartu (label: nilai).
  const cell = (c, i) => {
    const td = (c instanceof Node && c.tagName === 'TD') ? c : h('td', {}, c);
    if (!td.hasAttribute('data-label')) td.setAttribute('data-label', headers[i] ?? '');
    return td;
  };
  return h('div', { class: 'table-wrap' },
    h('table', { class: 'resp' },
      h('thead', {}, h('tr', {}, headers.map((t) => h('th', {}, t)))),
      h('tbody', {}, rows.map((cells) => h('tr', {}, cells.map(cell))))));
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
    throw new ApiError(0, 'NETWORK', location.port === '5500'
      ? `Tidak bisa menghubungi API (${API_BASE}). Apakah backend sudah dijalankan?`
      : 'Tidak bisa terhubung ke server. Periksa koneksi internet Anda, lalu coba lagi beberapa saat.');
  }
  if (res.status === 204) return null;
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    if (res.status === 401 && store.token && path !== '/auth/login') { logout(); toast('Sesi berakhir, silakan login lagi', 'fail'); }
    const err = data?.error || {};
    const fallback = res.status >= 500
      ? `Server tidak memberi rincian (HTTP ${res.status}). Periksa menu Provisioning Logs untuk penyebabnya, atau coba lagi sebentar lagi.`
      : `HTTP ${res.status}`;
    throw new ApiError(res.status, err.code, err.message || fallback, err.details);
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

/** "#route?kunci=nilai" → { route, params }. */
function hashRoute() {
  const [route, query = ''] = location.hash.slice(1).split('?');
  return { route, params: new URLSearchParams(query) };
}

/** Jendela dialog umum (isi bebas). onClose dipanggil saat ditutup. */
function openModal(title, body, { wide = false, onClose = null } = {}) {
  const prev = document.activeElement;
  const close = () => { bg.remove(); document.removeEventListener('keydown', onKey); onClose?.(); prev?.focus?.(); };
  const onKey = (e) => { if (e.key === 'Escape') close(); };
  const bg = h('div', { class: 'modal-bg', onclick: (e) => { if (e.target === bg) close(); } },
    h('div', { class: `modal${wide ? ' wide' : ''}`, role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
      h('div', { class: 'modal-head' }, h('h2', {}, title),
        h('button', { class: 'icon-btn sm', type: 'button', 'aria-label': 'Tutup', onclick: close }, '×')),
      body));
  document.body.append(bg);
  document.addEventListener('keydown', onKey);
  return { close };
}

const idr = (n) => `Rp${Number(n).toLocaleString('id-ID')}`;
const fmtDay = (value) => (value ? new Date(`${String(value).slice(0, 10)}T00:00:00`).toLocaleDateString('id-ID', { dateStyle: 'medium' }) : '—');
const daysUntil = (value) => Math.round((new Date(`${String(value).slice(0, 10)}T00:00:00`) - new Date(new Date().toDateString())) / 86400000);
const PERIODS = [1, 3, 6, 12];
/** Sama dengan Plans::amount di backend: 12 bulan bayar 10 bulan. */
const amountFor = (planKey, months) => (store.plans.find((p) => p.key === planKey)?.price_month ?? 0) * (months === 12 ? 10 : months);
const periodLabel = (m) => (m === 12 ? '12 bulan (gratis 2 bulan)' : `${m} bulan`);
const waLink = (phone) => `https://wa.me/${String(phone).replace(/^\+/, '').replace(/^0/, '62')}`;
/** Domain dasar untuk contoh alamat website, mis. panel.cat-server.my.id → cat-server.my.id. */
const baseDomain = () => (location.hostname.startsWith('panel.') ? location.hostname.slice(6) : 'cat-server.my.id');
function expiryText(t) {
  if (!t.expires_at) return 'Tanpa batas';
  const d = daysUntil(t.expires_at);
  if (d < 0) return `Berakhir ${fmtDay(t.expires_at)} (lewat ${-d} hari)`;
  return `${fmtDay(t.expires_at)} (${d === 0 ? 'hari ini' : `${d} hari lagi`})`;
}

/** Banner kecil (info / warn / danger) dengan aksi opsional. */
function banner(kind, text, action) {
  return h('div', { class: `banner ${kind}`, role: kind === 'danger' ? 'alert' : null },
    h('span', {}, text), action ? h('button', { class: 'btn sm', onclick: action.onclick }, action.label) : null);
}

/** Ambil gambar bukti (butuh header Authorization) lalu tampilkan di jendela. */
async function viewProof(invoice) {
  const res = await fetch(`${API_BASE}/invoices/${invoice.id}/proof`, { headers: { Authorization: `Bearer ${store.token}` } });
  if (!res.ok) { toast('Bukti pembayaran tidak bisa dibuka', 'fail'); return; }
  const url = URL.createObjectURL(await res.blob());
  openModal(`Bukti pembayaran ${invoice.number}`, h('img', { class: 'proof-img', src: url, alt: `Bukti pembayaran ${invoice.number}` }),
    { wide: true, onClose: () => URL.revokeObjectURL(url) });
}

/** Unduh file (CSV) dari endpoint ber-otorisasi: header Authorization tidak bisa dikirim lewat tautan biasa. */
async function downloadWithAuth(path, fallbackName) {
  const res = await fetch(`${API_BASE}${path}`, { headers: { Authorization: `Bearer ${store.token}` } });
  if (!res.ok) {
    let msg = 'Gagal mengunduh';
    try { msg = (await res.json()).error?.message || msg; } catch { /* bukan JSON */ }
    toast(msg, 'fail'); return;
  }
  const url = URL.createObjectURL(await res.blob());
  const a = h('a', { href: url, download: fallbackName });
  document.body.append(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 5000);
}

/** Ubah nama tampilan layanan (username Linux tidak berubah). */
async function renameService(t) {
  const name = await promptDialog({ title: 'Ubah nama layanan', confirmText: 'Simpan',
    message: `Hanya nama tampilan. Username ${t.slug} dan alamat website tidak berubah.`,
    input: { label: 'Nama layanan', value: t.name, minlength: 3 } });
  if (!name || name === t.name) return;
  try { await api('PATCH', `/tenants/${t.id}`, { name }); toast('Nama layanan diubah'); await loadTenants(); refresh(); } catch (e) { toast(e.message, 'fail'); }
}

/** Kwitansi pembayaran lunas yang bisa dicetak / disimpan sebagai PDF lewat dialog cetak browser. */
function openReceipt(inv) {
  const row = (k, v) => h('div', { class: 'rc-row' }, h('span', { class: 'muted' }, k), h('b', {}, v));
  const body = h('div', { class: 'receipt' },
    h('div', { class: 'rc-head' }, h('div', {}, h('div', { class: 'rc-brand' }, 'CatPanel'), h('div', { class: 'small muted' }, 'Cat-Server Hosting · cat-server.my.id')),
      h('div', { class: 'rc-stamp' }, 'LUNAS')),
    h('h3', {}, 'Kwitansi Pembayaran'),
    row('Nomor', inv.number),
    row('Tanggal bayar', fmtDay(inv.paid_at)),
    row('Diterima dari', inv.customer_name || inv.customer_username),
    row('Untuk pembayaran', inv.description),
    row('Metode', inv.payment_method || '—'),
    h('div', { class: 'rc-total' }, h('span', {}, 'Total dibayar'), h('b', {}, idr(inv.amount))),
    h('p', { class: 'small muted' }, `Terima kasih telah menggunakan layanan hosting Cat-Server. Dokumen ini sah tanpa tanda tangan.`),
    h('div', { class: 'actions end no-print' }, h('button', { class: 'btn primary', onclick: () => window.print() }, 'Cetak / Simpan PDF')));
  openModal(`Kwitansi ${inv.number}`, body, { wide: false });
}

/** Mulai perpanjangan layanan: pilih lama → buat tagihan → ke halaman Tagihan. */
async function startRenew(t) {
  const months = await promptDialog({ title: `Perpanjang ${t.slug}`, confirmText: 'Buat tagihan',
    message: `Masa aktif sekarang: ${expiryText(t)}. Tagihan dibuat dulu, aktif setelah pembayaran dikonfirmasi.`,
    select: { label: 'Lama perpanjangan', value: '1', options: PERIODS.map((m) => ({ value: String(m), label: `${periodLabel(m)} — ${idr(amountFor(t.plan, m))}` })) } });
  if (!months) return;
  try {
    const inv = (await api('POST', `/tenants/${t.id}/renew`, { period_months: Number(months) })).data;
    store.payInvoice = inv.id;
    toast(`Tagihan ${inv.number} dibuat`);
    location.hash = 'billing';
  } catch (e) {
    toast(e.message, 'fail');
    if (e.code === 'INVOICE_OPEN') location.hash = 'billing';   // sudah ada tagihan (mis. tagihan otomatis): bayar di sini
  }
}

// ---------------------------------------------------------------- sesi

/** Admin "masuk sebagai" pelanggan: sesi admin disimpan sementara, token pelanggan berlaku 2 jam. */
async function impersonate(customer) {
  const r = await api('POST', `/customers/${customer.id}/impersonate`);
  sessionStorage.setItem('mh_admin_token', store.token);
  sessionStorage.setItem('mh_admin_user', JSON.stringify(store.user));
  store.token = r.token; store.user = r.user; store.tenants = []; store.tenantId = null;
  saveSession();
  location.hash = 'home'; store.section = 'home'; render();
}

function exitImpersonation() {
  if (store.token) api('POST', '/auth/logout').catch(() => {});   // cabut token pelanggan
  const token = sessionStorage.getItem('mh_admin_token');
  const user = sessionStorage.getItem('mh_admin_user');
  sessionStorage.removeItem('mh_admin_token'); sessionStorage.removeItem('mh_admin_user');
  if (!token || !user) { logout(); return; }
  store.token = token; store.user = JSON.parse(user); store.tenants = []; store.tenantId = null;
  saveSession();
  location.hash = 'customers'; store.section = 'customers'; render();
}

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
  store.token = null; store.user = null; store.tenants = []; store.tenantId = null; store.section = ''; store.chatWith = null; store.chatNav = null; setChatBadge(0);
  sessionStorage.removeItem('mh_admin_token'); sessionStorage.removeItem('mh_admin_user');
  saveSession(); history.replaceState(null, '', location.pathname); render();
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

/*
 * roles: siapa yang boleh. group/label: menu admin. cgroup/clabel: menu Area Klien (pelanggan).
 * manage: bagian "Kelola Hosting" (butuh layanan terpilih); pelanggan melihatnya setelah klik Kelola.
 */
const SECTIONS = [
  { id: 'dashboard', roles: ['admin'], group: 'Utama', label: 'Dashboard', desc: 'Ringkasan server, pelanggan, dan pembayaran.', render: renderDashboard },
  { id: 'home', roles: ['customer'], cgroup: 'Area Klien', label: 'Ringkasan', desc: 'Ringkasan layanan, tagihan, dan masa aktif Anda.', render: renderClientHome },
  { id: 'services', roles: ['customer'], cgroup: 'Area Klien', label: 'Layanan Saya', desc: 'Daftar hosting Anda. Klik Kelola untuk mengatur website.', render: renderMyServices },
  { id: 'order', roles: ['customer'], cgroup: 'Area Klien', label: 'Pesan Layanan', desc: 'Pilih paket hosting dan lama berlangganan.', render: renderOrder },
  { id: 'billing', roles: ['admin', 'customer'], group: 'Utama', cgroup: 'Area Klien', label: 'Tagihan', desc: 'Tagihan dan pembayaran.', render: renderBilling },
  { id: 'customers', roles: ['admin'], group: 'Utama', label: 'Pelanggan', desc: 'Pelanggan yang terdaftar beserta layanan dan tagihannya.', render: renderCustomers },
  { id: 'reports', roles: ['admin'], group: 'Utama', label: 'Laporan', desc: 'Grafik pendapatan, pertumbuhan pelanggan, komposisi paket, dan aktivitas.', render: renderReports },
  { id: 'tenants', roles: ['admin'], group: 'Utama', label: 'Akun Hosting', desc: 'Semua akun hosting beserta paket dan masa aktifnya.', render: renderTenants },
  { id: 'files', roles: ['admin', 'customer'], manage: true, group: 'Website', label: 'Files', desc: 'Kelola file website di folder public_html.', render: renderFiles },
  { id: 'domains', roles: ['admin', 'customer'], manage: true, group: 'Website', label: 'Alamat Website', desc: 'Subdomain, atau domain yang sudah Anda punya, yang mengarah ke website ini.', render: renderDomains },
  { id: 'dns', roles: ['admin', 'customer'], manage: true, group: 'Website', label: 'DNS', desc: 'Record DNS di Cloudflare, dibuat otomatis saat domain ditambahkan.', render: renderDns },
  { id: 'databases', roles: ['admin', 'customer'], manage: true, group: 'Website', label: 'Database', desc: 'Database MariaDB untuk website (maks 15 koneksi per user).', render: renderDatabases },
  { id: 'ftp', roles: ['admin', 'customer'], manage: true, group: 'Website', label: 'Manage FTP', desc: 'Akun FTP untuk mengunggah file dari komputer, mis. lewat FileZilla.', render: renderFtp },
  { id: 'stack', roles: ['admin', 'customer'], manage: true, group: 'Sistem', label: 'Service Stack', clabel: 'Pemakaian', desc: 'Status layanan server dan pemakaian sumber daya akun.', render: renderServices },
  { id: 'logs', roles: ['admin', 'customer'], group: 'Sistem', cgroup: 'Area Klien', label: 'Provisioning Logs', clabel: 'Riwayat Aktivitas', desc: 'Riwayat semua aksi: siapa, apa, kapan, dan hasilnya.', render: renderLogs },
  { id: 'chat', roles: ['admin', 'customer'], group: 'Utama', cgroup: 'Area Klien', label: 'Chat Pelanggan', clabel: 'Chat Bantuan', desc: 'Tanya jawab langsung dengan tim CatPanel.', render: renderChat },
  { id: 'help', roles: ['customer'], cgroup: 'Area Klien', label: 'Bantuan', desc: 'Panduan singkat dan kontak bantuan.', render: renderHelp },
  { id: 'profile', roles: ['admin', 'customer'], group: 'Sistem', cgroup: 'Area Klien', label: 'Akun Saya', clabel: 'Profil', desc: 'Data diri dan keamanan akun login.', render: renderProfile },
];
const defaultSection = () => (isAdmin() ? 'dashboard' : 'home');

function render() {
  const app = document.getElementById('app');
  app.replaceChildren(store.token ? renderLayout() : renderLogin());
}

// ---------------------------------------------------------------- masuk & daftar

/** Login lalu simpan sesi. */
async function signIn(username, password) {
  const res = await api('POST', '/auth/login', { username, password });
  store.token = res.token; store.user = res.user; store.tenants = []; store.tenantId = null;
  saveSession();
}

function passwordField(name, autocomplete, label = 'Password') {
  const input = h('input', { name, type: 'password', autocomplete, required: true, minlength: name === 'password' && autocomplete === 'new-password' ? 8 : null });
  const toggle = h('button', { type: 'button', class: 'pw-toggle', 'aria-label': 'Tampilkan password',
    onclick: () => { const show = input.type === 'password'; input.type = show ? 'text' : 'password'; toggle.textContent = show ? 'Sembunyikan' : 'Tampilkan'; } }, 'Tampilkan');
  const caps = h('span', { class: 'small caps-hint', role: 'status', hidden: true }, '⇪ Caps Lock sedang aktif');
  const check = (e) => { caps.hidden = !e.getModifierState?.('CapsLock'); };
  input.addEventListener('keydown', check); input.addEventListener('keyup', check); input.addEventListener('blur', () => { caps.hidden = true; });
  return h('label', {}, label, h('div', { class: 'pw-wrap' }, input, toggle), caps);
}

/** Logo "G" Google (4 warna resmi). */
function googleMark() {
  const NS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('class', 'g-mark'); svg.setAttribute('aria-hidden', 'true');
  for (const [d, fill] of [
    ['M23.49 12.27c0-.79-.07-1.54-.19-2.27H12v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v3h3.86c2.26-2.09 3.56-5.17 3.56-8.82z', '#4285F4'],
    ['M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.86-3c-1.08.72-2.45 1.16-4.07 1.16-3.13 0-5.78-2.11-6.73-4.96H1.29v3.09C3.26 21.3 7.31 24 12 24z', '#34A853'],
    ['M5.27 14.29c-.25-.72-.38-1.49-.38-2.29s.14-1.57.38-2.29V6.62H1.29C.47 8.24 0 10.06 0 12s.47 3.76 1.29 5.38l3.98-3.09z', '#FBBC05'],
    ['M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.31 0 3.26 2.7 1.29 6.62l3.98 3.09C6.22 6.86 8.87 4.75 12 4.75z', '#EA4335'],
  ]) { const path = document.createElementNS(NS, 'path'); path.setAttribute('d', d); path.setAttribute('fill', fill); svg.append(path); }
  return svg;
}

/** Tombol "dengan Google" + pemisah; hanya muncul bila admin sudah mengaktifkan Google di server. */
function googleSlot(label, dividerText) {
  const slot = h('div', { class: 'google-slot', hidden: true });
  api('GET', '/auth/providers').then((r) => {
    if (!r.google) return;
    slot.replaceChildren(
      h('a', { class: 'btn google block', href: `${API_BASE}/auth/google/start` }, googleMark(), label),
      h('div', { class: 'or-divider' }, h('span', {}, dividerText)));
    slot.hidden = false;
  }).catch(() => {});
  return slot;
}

const GOOGLE_ERRORS = {
  GOOGLE_DISABLED: 'Masuk dengan Google belum diaktifkan.',
  GOOGLE_DENIED: 'Izin Google dibatalkan, Anda belum masuk.',
  GOOGLE_STATE: 'Sesi masuk dengan Google kedaluwarsa. Silakan coba lagi.',
  GOOGLE_CODE: 'Kode masuk kedaluwarsa. Silakan coba lagi.',
  GOOGLE_FAILED: 'Gagal masuk dengan Google. Silakan coba lagi.',
  EMAIL_EXISTS: 'Email Google ini sudah terdaftar dengan password. Masuk dengan username/password dulu, lalu hubungkan Google di menu Profil.',
  GOOGLE_NOT_ALLOWED: 'Akun admin masuk dengan username dan password.',
  GOOGLE_ALREADY_LINKED: 'Akun Google ini sudah terhubung ke akun lain.',
  TOO_MANY_REQUESTS: 'Terlalu banyak pendaftaran dari jaringan Anda. Coba lagi nanti.',
};

/** Kembali dari Google: "#google=KODE" (ditukar token) atau "#google_error=ALASAN". */
async function handleGoogleReturn() {
  const hash = location.hash;
  if (hash.startsWith('#google_error=')) {
    const code = decodeURIComponent(hash.slice('#google_error='.length));
    history.replaceState(null, '', location.pathname);
    toast(GOOGLE_ERRORS[code] || 'Gagal masuk dengan Google.', 'fail');
  } else if (hash.startsWith('#google=')) {
    const code = hash.slice('#google='.length);
    history.replaceState(null, '', location.pathname);   // kode jangan tertinggal di riwayat
    try {
      const res = await api('POST', '/auth/google/exchange', { code });
      store.token = res.token; store.user = res.user; store.tenants = []; store.tenantId = null;
      saveSession();
      location.hash = defaultSection(); store.section = hashRoute().route; render();
      toast(store.user.phone ? 'Berhasil masuk dengan Google' : 'Selamat datang! Lengkapi nomor WhatsApp di menu Profil agar bisa memesan layanan.');
    } catch (e) { toast(GOOGLE_ERRORS[e.code] || e.message, 'fail'); }
  }
}

function authShell(...children) {
  const site = location.hostname.startsWith('panel.') ? `https://${location.hostname.slice(6)}` : null;
  const point = (ico, title, text) => h('li', {}, icon(ico, 'ico'), h('div', {}, h('b', {}, title)));
  const statusChip = h('div', { class: 'status-chip', role: 'status', hidden: true }, h('i'), h('span', {}));
  api('GET', '/health').then((r) => {
    const ok = r.status === 'ok' && r.database === 'ok';
    statusChip.classList.toggle('bad', !ok);
    statusChip.lastChild.textContent = ok ? 'Semua sistem normal' : 'Ada gangguan, kami sedang menangani';
    statusChip.hidden = false;
  }).catch(() => {});
  const themeFab = h('button', { class: 'icon-btn theme-fab', type: 'button', 'aria-label': 'Ganti tema terang/gelap', onclick: (e) => {
    const next = currentTheme() === 'dark' ? 'light' : 'dark';
    localStorage.setItem(THEME_KEY, next); applyTheme(next);
    e.currentTarget.replaceChildren(icon(next === 'dark' ? 'sun' : 'moon'));
  } }, icon(currentTheme() === 'dark' ? 'sun' : 'moon'));
  const onRegister = hashRoute().route === 'register';
  const backBtn = onRegister || site
    ? h('a', { class: 'back-btn', href: onRegister ? '#login' : site }, icon('back', 'ico'), 'Kembali')
    : null;
  return h('main', { class: 'login' },
    backBtn,
    h('aside', { class: 'login-side' },
      h('div', { class: 'brand light' }, h('img', { class: 'brand-img', src: 'assets/logo.svg', alt: '', width: 44, height: 44 }),
        h('div', {}, h('div', { class: 'brand-name' }, 'CatPanel'), h('div', { class: 'small' }, 'Panel hosting Cat-Server'))),
      h('div', { class: 'side-copy' },
        h('h2', {}, 'Kelola hosting Anda dalam satu tempat'),
        h('p', {}, 'Website, domain, database, dan tagihan dalam satu panel.'),
        h('ul', { class: 'points' },
          point('files', 'File Manager, subdomain, database', 'Unggah website, atur alamatnya, dan kelola FTP.'),
          point('billing', 'Tagihan dan perpanjangan otomatis', 'Bayar lewat transfer atau QRIS, kami ingatkan sebelum berakhir.'),
          point('stack', 'Terisolasi dan dicadangkan', 'Setiap akun terpisah, backup berjalan setiap hari.')),
        statusChip),
      h('div', { class: 'side-art', 'aria-hidden': 'true' }, h('div', { class: 'mascot-say' }, 'Meong! Halo'),
        h('img', { src: 'assets/mascot.webp', alt: '', width: 300, height: 407 }))),
    h('div', { class: 'login-main' }, themeFab, h('div', { class: 'login-card' },
      h('div', { class: 'brand' }, h('img', { class: 'brand-img', src: 'assets/logo.svg', alt: '', width: 38, height: 38 }),
        h('div', {}, h('div', { class: 'brand-name' }, 'CatPanel'), h('div', { class: 'small muted' }, 'Panel hosting Cat-Server'))),
      ...children,
      site ? h('p', { class: 'small muted center' }, h('a', { href: site }, '← Kembali ke website')) : null)));
}

// Klik maskot: terbang lalu kembali (dan balon ucapannya ganti kata). Mati bila pengguna memilih "kurangi gerakan".
const MASCOT_SAYS = ['Meong!', 'Terbaaang~', 'Mrrr…', 'Halo lagi!', 'Pssst, klik lagi'];
document.addEventListener('click', (e) => {
  const img = e.target instanceof Element ? e.target.closest('.side-art img, .welcome-art') : null;
  if (!img || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  img.classList.remove('mascot-fly'); img.getBoundingClientRect();
  img.classList.add('mascot-fly');
  img.addEventListener('animationend', () => img.classList.remove('mascot-fly'), { once: true });
  const say = document.querySelector('.mascot-say');
  if (say) say.textContent = MASCOT_SAYS[Math.floor(Math.random() * MASCOT_SAYS.length)];
});

function renderLogin() {
  const { route, params } = hashRoute();
  return route === 'register' ? renderRegister(params) : renderLoginForm();
}

const USER_HINT_KEY = 'mh_user_hint';
function renderLoginForm() {
  const error = h('div', { class: 'alert', role: 'alert', hidden: true });
  const savedUser = localStorage.getItem(USER_HINT_KEY) || '';
  const remember = h('input', { type: 'checkbox', checked: Boolean(savedUser) });
  const userInput = h('input', { name: 'username', autocomplete: 'username', autocapitalize: 'none', spellcheck: 'false', required: true, autofocus: !savedUser, value: savedUser });
  const form = h('form', {
    class: 'auth-form',
    onsubmit: async (e) => {
      e.preventDefault();
      const btn = form.querySelector('button[type=submit]');
      error.hidden = true; btn.disabled = true; btn.classList.add('loading');
      try {
        const d = formData(form);
        await signIn(d.username, d.password);
        if (remember.checked) localStorage.setItem(USER_HINT_KEY, d.username); else localStorage.removeItem(USER_HINT_KEY);
        location.hash = isAdmin() ? defaultSection() : (hashRoute().route && hashRoute().route !== 'login' ? hashRoute().route : defaultSection());
        store.section = hashRoute().route; render();
      } catch (err) { error.textContent = err.message; error.hidden = false; } finally { btn.disabled = false; btn.classList.remove('loading'); }
    },
  },
  h('div', {}, h('h1', {}, 'Selamat datang kembali'), h('p', { class: 'muted small' }, 'Masuk untuk mengelola hosting dan tagihan Anda.')),
  googleSlot('Masuk dengan Google', 'atau dengan username'),
  error,
  h('label', {}, 'Username atau email', userInput),
  passwordField('password', 'current-password'),
  h('div', { class: 'login-opts' },
    h('label', { class: 'check' }, remember, h('span', {}, 'Ingat username saya')),
    h('button', { class: 'btn link', type: 'button', onclick: forgotPassword }, 'Lupa password?')),
  h('button', { class: 'btn primary block', type: 'submit' }, 'Masuk'));
  if (savedUser) setTimeout(() => form.querySelector('input[name=password]')?.focus(), 0);
  return authShell(form, h('p', { class: 'small muted center' }, 'Belum punya akun? ', h('a', { href: '#register' }, 'Daftar sekarang')),
    location.port === '5500' ? h('p', { class: 'small muted center' }, `API: ${API_BASE}`) : null);
}

/** Lupa password: kode 6 digit dikirim ke WhatsApp terdaftar, lalu pelanggan mengatur password baru sendiri. */
function forgotPassword() {
  const body = h('div', { class: 'stack' });
  const modal = openModal('Lupa password', body);

  const stepRequest = (prefill = '') => {
    const form = h('form', {
      class: 'stack',
      onsubmit: (e) => {
        e.preventDefault();
        const id = form.elements.username.value.trim();
        busy(form.querySelector('button[type=submit]'), async () => {
          await api('POST', '/auth/forgot', { username: id });
          stepConfirm(id);
        });
      },
    },
    h('p', { class: 'small muted' }, 'Masukkan username atau email akun Anda. Kode 6 digit akan dikirim ke nomor WhatsApp yang terdaftar di akun.'),
    h('label', {}, 'Username atau email', h('input', { name: 'username', required: true, autocomplete: 'username', autocapitalize: 'none', spellcheck: 'false', value: prefill })),
    h('div', { class: 'actions' }, h('button', { class: 'btn primary', type: 'submit' }, 'Kirim kode')));
    body.replaceChildren(form);
    form.elements.username.focus();
  };

  const stepConfirm = (id) => {
    const form = h('form', {
      class: 'stack',
      onsubmit: (e) => {
        e.preventDefault();
        busy(form.querySelector('button[type=submit]'), async () => {
          const r = await api('POST', '/auth/reset', { username: id, code: form.elements.code.value.trim(), new_password: form.elements.new_password.value });
          modal.close(); toast(r.message);
          const login = document.querySelector('.auth-form input[name=username]');
          if (login) { login.value = id; document.querySelector('.auth-form input[name=password]')?.focus(); }
        });
      },
    },
    h('p', { class: 'small muted' }, 'Jika akun ditemukan, kode dikirim ke WhatsApp Anda (berlaku 10 menit). Masukkan kode itu dan password baru.'),
    h('label', {}, 'Kode 6 digit', h('input', { name: 'code', required: true, inputmode: 'numeric', autocomplete: 'one-time-code', pattern: '[0-9]{6}', maxlength: 6, placeholder: '123456', class: 'mono' })),
    passwordField('new_password', 'new-password', 'Password baru (min 8 karakter)'),
    h('div', { class: 'actions' },
      h('button', { class: 'btn link', type: 'button', onclick: () => stepRequest(id) }, 'Kirim ulang kode'),
      h('button', { class: 'btn primary', type: 'submit' }, 'Ganti password')),
    h('p', { class: 'small muted' }, 'Tidak ada kode setelah beberapa menit? Nomor WhatsApp di akun mungkin salah atau layanan WhatsApp sedang bermasalah. Hubungi call center kami.'));
    form.elements.new_password.minLength = 8;
    body.replaceChildren(form);
    form.elements.code.focus();
  };

  stepRequest();
}

function renderRegister(params) {
  const error = h('div', { class: 'alert', role: 'alert', hidden: true });
  const form = h('form', {
    class: 'auth-form',
    onsubmit: async (e) => {
      e.preventDefault();
      const btn = form.querySelector('button[type=submit]');
      error.hidden = true; btn.disabled = true; btn.classList.add('loading');
      try {
        const d = formData(form);
        await api('POST', '/auth/register', d);
        await signIn(d.username, d.password);
        const paket = params.get('paket');
        location.hash = paket ? `order?paket=${encodeURIComponent(paket)}` : 'home';
        store.section = hashRoute().route; render();
        toast('Akun berhasil dibuat. Selamat datang!');
      } catch (err) { error.textContent = err.message; error.hidden = false; } finally { btn.disabled = false; btn.classList.remove('loading'); }
    },
  },
  h('div', {}, h('h1', {}, 'Daftar'), h('p', { class: 'muted small' }, 'Buat akun baru.')),
  googleSlot('Daftar dengan Google', 'atau isi data berikut'),
  error,
  h('label', {}, 'Nama lengkap', h('input', { name: 'full_name', required: true, minlength: 3, maxlength: 100, autocomplete: 'name', autofocus: true })),
  h('label', {}, 'Username',
    h('input', { name: 'username', required: true, pattern: '[a-z][a-z0-9_]{2,20}', autocapitalize: 'none', spellcheck: 'false', autocomplete: 'username', title: 'huruf kecil/angka/_, 3-21 karakter, diawali huruf' }),
    h('span', { class: 'field-hint' }, 'Huruf kecil dan angka, 3–21 karakter.')),
  h('label', {}, 'Nomor WhatsApp', h('input', { name: 'phone', type: 'tel', required: true, autocomplete: 'tel', placeholder: '081234567890' }),
    h('span', { class: 'field-hint' }, 'Untuk kode reset dan info tagihan.')),
  h('label', {}, 'Email', h('input', { name: 'email', type: 'email', required: true, autocomplete: 'email' })),
  passwordField('password', 'new-password', 'Password (minimal 8 karakter)'),
  h('p', { class: 'small muted legal' }, 'Mendaftar berarti setuju dengan ', h('a', { href: `https://${baseDomain()}/syarat.html`, target: '_blank', rel: 'noopener' }, 'Syarat'), ' dan ', h('a', { href: `https://${baseDomain()}/privasi.html`, target: '_blank', rel: 'noopener' }, 'Privasi'), '.'),
  h('button', { class: 'btn primary block', type: 'submit' }, 'Buat akun'));
  return authShell(form, h('p', { class: 'small muted center' }, 'Sudah punya akun? ', h('a', { href: '#login' }, 'Masuk')));
}

// ---------------------------------------------------------------- kerangka (sidebar + topbar)

function renderLayout() {
  const role = store.user.role;
  const allowed = SECTIONS.filter((s) => s.roles.includes(role));
  let section = allowed.find((s) => s.id === store.section);
  if (!section) { section = allowed.find((s) => s.id === defaultSection()); store.section = section.id; }
  const manage = Boolean(section.manage);
  const inClientManage = !isAdmin() && manage;

  const content = h('div', { class: 'content' }, h('div', { class: 'card skeleton', 'aria-busy': 'true' }, 'Memuat…'));
  const tenantSelect = h('select', {
    'aria-label': 'Layanan yang dikelola',
    onchange: (e) => { store.tenantId = Number(e.target.value); store.filePath = ''; store.filesView = 'files'; saveSession(); render(); },
  });
  const tenantBox = h('div', { class: 'tenant-box', hidden: !manage });
  const closeMenu = () => layout.classList.remove('menu-open');

  // Isi menu: admin = semua; pelanggan = Area Klien, atau "Kelola" saat mengelola satu layanan.
  let items;
  if (isAdmin()) items = allowed.map((s) => ({ s, group: s.group, label: s.label }));
  else if (inClientManage) items = allowed.filter((s) => s.manage).map((s) => ({ s, group: `Kelola · ${currentTenant()?.slug ?? ''}`, label: s.clabel || s.label }));
  else items = allowed.filter((s) => s.cgroup).map((s) => ({ s, group: s.cgroup, label: s.clabel || s.label }));
  const groups = [...new Set(items.map((i) => i.group))];
  const navButtons = {};
  const nav = h('div', { class: 'nav' },
    inClientManage ? h('button', { class: 'nav-back', onclick: () => { closeMenu(); location.hash = 'services'; } }, icon('back'), h('span', {}, 'Kembali ke Area Klien')) : null,
    groups.map((g) => [
      h('div', { class: 'nav-group' }, g),
      items.filter((i) => i.group === g).map(({ s, label }) => {
        navButtons[s.id] = h('button', {
          'aria-current': s.id === store.section ? 'page' : null,
          onclick: () => { closeMenu(); location.hash = s.id; },
        }, iconChip(s.id), h('span', {}, label));
        return navButtons[s.id];
      }),
    ]));

  const layout = h('div', { class: 'layout' },
    h('nav', { class: 'sidebar', id: 'sidebar', 'aria-label': 'Menu utama' },
      h('div', { class: 'brand' }, h('img', { class: 'brand-img', src: 'assets/logo.svg', alt: '', width: 38, height: 38 }),
        h('div', {}, h('div', { class: 'brand-name' }, 'CatPanel'), h('div', { class: 'small' }, 'Cat-Server Hosting'))),
      nav,
      h('div', { class: 'side-info' },
        h('div', { class: 'user-chip' }, h('span', { class: 'avatar', 'aria-hidden': 'true' }, (store.user.full_name || store.user.username).slice(0, 1).toUpperCase()),
          h('div', {}, h('b', {}, store.user.full_name || store.user.username), h('div', { class: 'small' }, isAdmin() ? 'Administrator' : 'Pelanggan'))),
        isAdmin() ? null : h('a', { class: 'btn sm ghost-dark', href: waHelp('Halo Cat-Server, saya butuh bantuan.'), target: '_blank', rel: 'noopener' }, 'Butuh bantuan? WhatsApp'),
        h('button', { class: 'btn sm ghost-dark theme-toggle', onclick: (e) => {
          const next = currentTheme() === 'dark' ? 'light' : 'dark';
          localStorage.setItem(THEME_KEY, next); applyTheme(next);
          e.currentTarget.replaceChildren(icon(next === 'dark' ? 'sun' : 'moon'), next === 'dark' ? 'Mode terang' : 'Mode gelap');
        } }, icon(currentTheme() === 'dark' ? 'sun' : 'moon'), currentTheme() === 'dark' ? 'Mode terang' : 'Mode gelap'),
        h('button', { class: 'btn sm ghost-dark', onclick: logout }, icon('logout'), 'Keluar'))),
    h('div', { class: 'scrim', onclick: closeMenu }),
    h('main', { class: 'main' },
      h('div', { class: 'mobilebar' },
        h('button', { class: 'icon-btn', 'aria-label': 'Buka menu', 'aria-controls': 'sidebar', onclick: () => layout.classList.add('menu-open') }, icon('menu')),
        h('b', {}, 'CatPanel')),
      store.user.impersonated_by ? h('div', { class: 'banner warn imp-bar', role: 'status' },
        h('span', {}, `Mode admin: Anda melihat panel sebagai ${store.user.full_name || store.user.username}. Perubahan profil dan password dinonaktifkan.`),
        h('button', { class: 'btn sm', onclick: exitImpersonation }, 'Kembali ke admin')) : null,
      h('header', { class: 'topbar' },
        h('div', {}, h('h1', {}, iconChip(section.id, 'solid page-ico'), (!isAdmin() && section.clabel) || section.label), h('p', { class: 'muted' }, section.desc)),
        tenantBox),
      content));

  store.chatNav = navButtons.chat ?? null;
  if (store.chatNav) {
    refreshChatBadge();
    const badgeTimer = setInterval(() => { if (!store.chatNav?.isConnected) clearInterval(badgeTimer); else refreshChatBadge(); }, 20000);
  }
  const badgeOn = (id, n, label) => { if (n && navButtons[id]) navButtons[id].append(h('span', { class: 'count', 'aria-label': `${n} ${label}` }, n)); };

  (async () => {
    try {
      await loadTenants();
      if (manage) {
        if (store.tenants.length > 1 || isAdmin()) {
          tenantSelect.replaceChildren(...store.tenants.map((t) => h('option', { value: t.id, selected: t.id === store.tenantId }, `${t.name} (${t.slug})`)));
          tenantSelect.disabled = !store.tenants.length;
          tenantBox.replaceChildren(h('label', { class: 'check' }, h('span', { class: 'muted' }, isAdmin() ? 'Akun' : 'Layanan'), tenantSelect));
        } else if (currentTenant()) {
          const t = currentTenant();
          tenantBox.replaceChildren(h('div', { class: 'tenant-chip' }, h('b', {}, t.name), h('span', { class: 'mono muted' }, ` ${t.slug}`)));
        }
      }
      api('GET', '/health').then((r) => { store.links = r.links || {}; }).catch(() => {});
      api('GET', isAdmin() ? '/invoices?status=verifying' : '/invoices?status=unpaid').then((r) => badgeOn('billing', r.data.length, isAdmin() ? 'pembayaran menunggu verifikasi' : 'tagihan belum dibayar')).catch(() => {});

      if (manage && !currentTenant()) {
        content.replaceChildren(h('div', { class: 'card empty' },
          isAdmin() ? ['Belum ada akun hosting. ', h('button', { class: 'btn link', onclick: () => { location.hash = 'tenants'; } }, 'Buat akun dulu')]
            : ['Anda belum punya layanan hosting. ', h('button', { class: 'btn link', onclick: () => { location.hash = 'order'; } }, 'Pesan sekarang')]));
        return;
      }
      const page = await section.render();
      const t = currentTenant();
      if (manage && !isAdmin() && t?.status === 'suspended') {
        content.replaceChildren(h('div', { class: 'stack' },
          banner('danger', `Layanan ${t.slug} ditangguhkan karena masa aktif habis. Website dan FTP tidak bisa dipakai, data tetap aman.`, { label: 'Perpanjang sekarang', onclick: () => startRenew(t) }), page));
      } else {
        content.replaceChildren(page);
      }
    } catch (e) {
      content.replaceChildren(h('div', { class: 'alert' }, e.message));
    }
  })();
  return layout;
}

/** Muat ulang isi halaman yang sedang dibuka. */
function refresh() { render(); }

// ---------------------------------------------------------------- Chat

const QUICK_REPLIES = ['Website saya tidak bisa dibuka', 'Saya sudah transfer, mohon dicek', 'Bagaimana cara upgrade paket?', 'Tolong bantu sambungkan domain saya'];
const parseTs = (v) => new Date(String(v).replace(' ', 'T'));
const chatTime = (v) => parseTs(v).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
function chatDay(v) {
  const d = parseTs(v); const today = new Date();
  const diff = Math.round((new Date(today.getFullYear(), today.getMonth(), today.getDate()) - new Date(d.getFullYear(), d.getMonth(), d.getDate())) / 86400000);
  return diff === 0 ? 'Hari ini' : diff === 1 ? 'Kemarin' : d.toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long' });
}

/** Lencana pesan belum dibaca pada menu (dan judul tab). */
function setChatBadge(n) {
  document.title = n ? `(${n}) CatPanel` : 'CatPanel';
  const btn = store.chatNav;
  if (!btn?.isConnected) return;
  let c = btn.querySelector('.count');
  if (!n) { c?.remove(); return; }
  if (!c) { c = h('span', { class: 'count', 'aria-label': 'pesan belum dibaca' }); btn.append(c); }
  c.textContent = String(n);
}
const refreshChatBadge = () => api('GET', '/chat/unread').then((r) => setChatBadge(r.data.count)).catch(() => {});

/**
 * Satu percakapan: daftar pesan + kolom ketik. Polling 4 detik selama panelnya masih tampil di layar.
 * customerId hanya dipakai admin; pelanggan selalu percakapannya sendiri.
 */
function chatThread({ customerId = null, canSend = true, quick = false, canDelete = false }) {
  const list = h('div', { class: 'chat-list', role: 'log', 'aria-live': 'polite', 'aria-label': 'Pesan' });
  const empty = h('div', { class: 'chat-empty' },
    icon('chat', 'ico big'), h('b', {}, 'Belum ada pesan'),
    h('p', { class: 'muted' }, quick ? 'Tulis pertanyaan Anda, atau pilih salah satu di bawah.' : 'Tulis pesan pertama untuk memulai percakapan.'));
  list.append(empty);
  let lastId = 0; let lastDay = ''; let peerRead = 0;
  const ticks = new Map();
  /** Hapus pesan dari tampilan, termasuk pemisah hari yang jadi kosong. */
  const dropFromView = (el) => {
    const prev = el.previousElementSibling; const next = el.nextElementSibling;
    el.remove();
    if (prev?.classList.contains('chat-day') && (!next || next.classList.contains('chat-day'))) prev.remove();
    if (!list.querySelector('.chat-msg')) { list.replaceChildren(empty); lastDay = ''; }
  };
  const markTicks = () => ticks.forEach((el, id) => { const read = id <= peerRead; el.textContent = read ? '✓✓' : '✓'; el.classList.toggle('read', read); el.title = read ? 'Dibaca' : 'Terkirim'; });

  const add = (m) => {
    if (m.id <= lastId) return;
    empty.remove(); chips?.remove();
    const day = String(m.created_at).slice(0, 10);
    if (day !== lastDay) { list.append(h('div', { class: 'chat-day' }, h('span', {}, chatDay(m.created_at)))); lastDay = day; }
    const tick = m.mine ? h('span', { class: 'chat-tick' }) : null;
    if (tick) ticks.set(m.id, tick);
    const row = h('div', { class: `chat-msg ${m.mine ? 'mine' : 'theirs'}` });
    const del = canDelete ? h('button', { class: 'msg-del', type: 'button', title: 'Hapus pesan ini', 'aria-label': 'Hapus pesan ini', onclick: async (e) => {
      if (!await confirmDialog({ title: 'Hapus pesan ini?', danger: true, confirmText: 'Hapus permanen',
        message: 'Pesan dihapus permanen dari percakapan. Pelanggan tidak melihatnya lagi setelah memuat ulang chat.' })) return;
      busy(e.currentTarget, async () => { await api('DELETE', `/chat/messages/${m.id}`); dropFromView(row); toast('Pesan dihapus'); });
    } }, '×') : null;
    row.append(
      h('div', { class: 'bubble' }, del, h('div', { class: 'text' }, m.body), h('div', { class: 'meta' }, m.auto ? h('span', { class: 'auto-tag', title: 'Pesan otomatis dari sistem' }, 'Otomatis') : null, chatTime(m.created_at), tick)));
    list.append(row);
    lastId = m.id;
  };

  const load = async (first = false) => {
    const q = new URLSearchParams({ after: String(lastId), read: document.hidden ? '0' : '1' });
    if (customerId) q.set('customer_id', String(customerId));
    const { data } = await api('GET', `/chat/messages?${q}`);
    const stick = first || list.scrollHeight - list.scrollTop - list.clientHeight < 90;
    const fresh = data.messages.filter((m) => m.id > lastId);
    fresh.forEach(add);
    peerRead = data.peer_read_id; markTicks();
    if (fresh.length && stick) list.scrollTop = list.scrollHeight;
    if (fresh.some((m) => !m.mine) || first) refreshChatBadge();
    return data;
  };

  const input = h('textarea', { rows: 1, maxlength: 1000, placeholder: canSend ? 'Tulis pesan… (Enter kirim, Shift+Enter baris baru)' : 'Mode admin: tidak bisa mengirim sebagai pelanggan', 'aria-label': 'Tulis pesan', disabled: !canSend });
  const sendBtn = h('button', { class: 'btn primary send', type: 'submit', disabled: !canSend }, icon('send'), h('span', {}, 'Kirim'));
  const fit = () => { input.style.height = 'auto'; input.style.height = `${Math.min(input.scrollHeight, 120)}px`; };
  const send = async () => {
    const body = input.value.trim();
    if (!body || !canSend) return;
    sendBtn.disabled = true;
    try {
      await api('POST', '/chat/messages', { body, ...(customerId ? { customer_id: customerId } : {}) });
      input.value = ''; fit();
      await load(true);
    } catch (err) { toast(err.message, 'fail'); } finally { sendBtn.disabled = !canSend; input.focus(); }
  };
  const form = h('form', { class: 'chat-form', onsubmit: (e) => { e.preventDefault(); send(); } }, input, sendBtn);
  input.addEventListener('input', fit);
  input.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); form.requestSubmit(); } });

  const chips = quick && canSend ? h('div', { class: 'chat-quick', 'aria-label': 'Pertanyaan cepat' },
    QUICK_REPLIES.map((t) => h('button', { type: 'button', class: 'chip', onclick: () => { input.value = t; fit(); send(); } }, t))) : null;

  const timer = setInterval(async () => {
    if (!list.isConnected) { clearInterval(timer); return; }
    if (document.hidden) return;
    try { await load(false); } catch { /* jaringan putus sesaat: coba lagi di putaran berikut */ }
  }, 4000);

  return { el: h('div', { class: 'chat-panel' }, list, chips, form), load, focus: () => input.focus() };
}

async function renderChat() {
  return isAdmin() ? renderAdminChat() : renderCustomerChat();
}

async function renderCustomerChat() {
  const thread = chatThread({ canSend: !store.user.impersonated_by, quick: true });
  await thread.load(true);
  return h('div', { class: 'stack' },
    hint('Tanyakan apa saja soal layanan, tagihan, atau website Anda. Tim CatPanel membalas secepatnya. Untuk hal mendesak, hubungi juga lewat ',
      h('a', { href: waHelp('Halo Cat-Server, saya butuh bantuan.'), target: '_blank', rel: 'noopener' }, 'WhatsApp'), '.'),
    h('section', { class: 'card chat-card' },
      h('div', { class: 'chat-head' },
        h('span', { class: 'chat-avatar' }, h('img', { src: 'assets/logo.svg', alt: '', width: 28, height: 28 })),
        h('div', {}, h('b', {}, 'Tim CatPanel'), h('div', { class: 'small muted' }, 'Dukungan pelanggan')),
        store.user.impersonated_by ? null : h('button', { class: 'btn sm push', type: 'button', onclick: async (e) => {
          if (!await confirmDialog({ title: 'Bersihkan riwayat chat?', danger: true, confirmText: 'Bersihkan',
            message: 'Semua pesan disembunyikan dari tampilan Anda dan tidak bisa ditampilkan lagi. Tim kami tetap menyimpan salinannya sebagai catatan layanan.' })) return;
          busy(e.currentTarget, async () => { await api('DELETE', '/chat/messages'); toast('Riwayat chat dibersihkan'); refresh(); });
        } }, 'Bersihkan riwayat')),
      thread.el));
}

async function renderAdminChat() {
  let convs = (await api('GET', '/chat/conversations')).data;
  let current = store.chatWith || convs[0]?.id || null;
  const listEl = h('div', { class: 'chat-convs', role: 'list' });
  const search = h('input', { type: 'search', placeholder: 'Cari pelanggan…', 'aria-label': 'Cari pelanggan' });
  const pane = h('div', { class: 'chat-pane' });

  const drawList = () => {
    const q = search.value.trim().toLowerCase();
    const shown = convs.filter((c) => !q || `${c.full_name} ${c.username}`.toLowerCase().includes(q));
    listEl.replaceChildren(...(shown.length ? shown.map((c) => h('button', {
      class: 'chat-conv', role: 'listitem', 'aria-current': c.id === current ? 'true' : null, onclick: () => open(c.id),
    }, h('span', { class: 'avatar sm', 'aria-hidden': 'true' }, (c.full_name || c.username).slice(0, 1).toUpperCase()),
    h('span', { class: 'conv-main' },
      h('span', { class: 'conv-top' }, h('b', {}, c.full_name || c.username), h('span', { class: 'small muted' }, c.last_at ? chatTime(c.last_at) : '')),
      h('span', { class: 'conv-last small muted' }, `${c.last_from === 'admin' ? 'Anda: ' : ''}${c.last_body}`)),
    c.unread ? h('span', { class: 'count' }, c.unread) : null))
      : [h('div', { class: 'empty small' }, convs.length ? 'Tidak ada yang cocok.' : 'Belum ada percakapan. Pelanggan yang menulis akan muncul di sini, atau mulai dari menu Pelanggan → Chat.')]));
  };
  const open = async (id) => {
    current = id; store.chatWith = id; drawList();
    const thread = chatThread({ customerId: id, canDelete: true });
    pane.replaceChildren(h('div', { class: 'card skeleton' }, 'Memuat…'));
    try {
      const data = await thread.load(true);
      const c = data.customer;
      pane.replaceChildren(h('section', { class: 'card chat-card' },
        h('div', { class: 'chat-head' },
          h('span', { class: 'avatar', 'aria-hidden': 'true' }, (c.full_name || c.username).slice(0, 1).toUpperCase()),
          h('div', {}, h('b', {}, c.full_name || c.username), h('div', { class: 'small muted mono' }, c.username)),
          h('button', { class: 'btn sm danger push', onclick: async (e) => {
            if (!await confirmDialog({ title: `Hapus percakapan dengan ${c.full_name || c.username}?`, danger: true, confirmText: 'Hapus permanen',
              message: 'Seluruh pesan dihapus permanen dan tidak bisa dikembalikan. Pelanggan juga tidak lagi melihatnya.' })) return;
            busy(e.currentTarget, async () => { await api('DELETE', `/chat/conversations/${id}`); toast('Percakapan dihapus'); store.chatWith = null; refresh(); });
          } }, 'Hapus percakapan'),
          h('button', { class: 'btn sm', onclick: () => { location.hash = 'customers'; } }, 'Data pelanggan')),
        thread.el));
      convs = (await api('GET', '/chat/conversations')).data; drawList();
      thread.focus();
    } catch (e) { pane.replaceChildren(h('div', { class: 'alert' }, e.message)); }
  };
  search.addEventListener('input', drawList);
  drawList();
  if (current) open(current);
  else pane.replaceChildren(h('div', { class: 'card chat-empty' }, icon('chat', 'ico big'), h('b', {}, 'Pilih percakapan'), h('p', { class: 'muted' }, 'Belum ada pelanggan yang menulis.')));

  const timer = setInterval(async () => {
    if (!listEl.isConnected) { clearInterval(timer); return; }
    if (document.hidden) return;
    try { convs = (await api('GET', '/chat/conversations')).data; drawList(); } catch { /* abaikan */ }
  }, 8000);

  return h('div', { class: 'stack' },
    h('div', { class: 'actions end' }, h('button', { class: 'btn', onclick: chatTemplatesDialog }, icon('chat'), 'Template pesan otomatis')),
    h('div', { class: 'chat-admin' }, h('aside', { class: 'card flush chat-side' }, h('div', { class: 'chat-search' }, search), listEl), pane));
}

/** Admin: edit template pesan otomatis (daftar, pesan, bayar, dst) dengan pratinjau. */
async function chatTemplatesDialog() {
  let list;
  try { list = (await api('GET', '/chat/templates')).data; } catch (e) { toast(e.message, 'fail'); return; }
  const fill = (body, sample) => body.replace(/\{([a-z_]+)\}/g, (m, k) => (k in sample ? sample[k] : m));
  const cards = list.map((t) => {
    const area = h('textarea', { rows: 5, maxlength: 1000, 'aria-label': `Isi template ${t.label}` });
    area.value = t.body;
    const on = h('input', { type: 'checkbox', checked: t.enabled });
    const preview = h('div', { class: 'tpl-preview', 'aria-label': 'Pratinjau' });
    const update = () => { preview.textContent = fill(area.value, t.sample); };
    area.addEventListener('input', update); update();
    const chips = Object.entries(t.placeholders).map(([k, d]) => h('button', { type: 'button', class: 'chip', title: d, onclick: () => {
      area.setRangeText(`{${k}}`, area.selectionStart, area.selectionEnd, 'end'); area.focus(); update();
    } }, `{${k}}`));
    const resetBtn = h('button', { class: 'btn sm', type: 'button', onclick: async (e) => {
      if (!await confirmDialog({ title: 'Kembalikan ke template bawaan?', confirmText: 'Kembalikan', message: `Isi template "${t.label}" kembali seperti bawaan sistem.` })) return;
      busy(e.currentTarget, async () => { await api('DELETE', `/chat/templates/${t.event}`); area.value = t.default_body; on.checked = true; update(); toast('Dikembalikan ke bawaan'); });
    } }, 'Kembalikan bawaan');
    return h('section', { class: 'tpl-card' },
      h('div', { class: 'tpl-head' }, h('div', {}, h('b', {}, t.label), h('div', { class: 'small muted' }, t.when)),
        h('label', { class: 'check' }, on, h('span', {}, 'Aktif'))),
      area,
      h('div', { class: 'tpl-chips' }, h('span', { class: 'small muted' }, 'Sisipkan:'), ...chips),
      h('div', { class: 'small muted' }, 'Pratinjau (data contoh):'), preview,
      h('div', { class: 'actions' },
        h('button', { class: 'btn sm primary', type: 'button', onclick: (e) => busy(e.currentTarget, async () => {
          await api('PUT', `/chat/templates/${t.event}`, { enabled: on.checked, body: area.value }); toast(`Template "${t.label}" disimpan`);
        }) }, 'Simpan'), resetBtn));
  });
  openModal('Template pesan otomatis', h('div', { class: 'stack' },
    hint('Pesan ini dikirim otomatis dari "Tim CatPanel" ke Chat pelanggan saat peristiwanya terjadi. Bila notifikasi WhatsApp pelanggan aktif, mereka juga dikabari lewat WhatsApp (tanpa isi pesan). Klik {placeholder} untuk menyisipkannya.'),
    ...cards), { wide: true });
}

// ---------------------------------------------------------------- Dashboard

/** Tautan WhatsApp berisi pesan pengingat perpanjangan (tanpa API: admin tinggal menekan Kirim). */
function reminderLink(i) {
  if (!i.owner_phone || !['expiring', 'overdue', 'suspended'].includes(i.state)) return h('span', { class: 'muted' }, '—');
  const panel = `https://${location.hostname.startsWith('panel.') ? location.hostname : 'panel.cat-server.my.id'}/#billing`;
  const who = `Halo ${i.owner_name ?? 'Kak'}, `;
  const what = {
    expiring: `layanan hosting ${i.name} (${i.slug}) akan berakhir pada ${fmtDay(i.expires_at)}${i.days_left !== null ? ` (${i.days_left} hari lagi)` : ''}.`,
    overdue: `layanan hosting ${i.name} (${i.slug}) sudah melewati jatuh tempo (${fmtDay(i.expires_at)}) dan akan ditangguhkan pada ${fmtDay(i.suspend_on)} jika belum diperpanjang.`,
    suspended: `layanan hosting ${i.name} (${i.slug}) sedang ditangguhkan karena masa aktif habis.`,
  }[i.state];
  const text = `${who}${what} Perpanjang lewat ${panel}. Terima kasih - Cat-Server Hosting.`;
  return h('a', { class: 'btn sm', href: `${waLink(i.owner_phone)}?text=${encodeURIComponent(text)}`, target: '_blank', rel: 'noopener' }, 'Ingatkan via WA');
}

/** Langganan bulanan semua layanan (admin): pendapatan, status masa aktif, tagihan terbuka. */
function subscriptionsCard(data) {
  const { summary: sm, items } = data;
  const state = (i) => h('div', {}, badge(i.state), i.days_left === null ? null
    : h('div', { class: 'small muted' }, i.days_left < 0 ? `lewat ${-i.days_left} hari` : i.days_left === 0 ? 'berakhir hari ini' : `${i.days_left} hari lagi`));
  const rows = items.map((i) => [
    h('div', {}, h('div', {}, h('b', {}, i.name), i.internal ? ' ' : null, i.internal ? h('span', { class: 'badge off', title: 'Akun internal/demo: tidak dihitung sebagai pendapatan atau langganan pelanggan' }, 'Internal') : null), h('div', { class: 'mono muted' }, i.slug)),
    h('div', {}, i.owner_name ?? '—'),
    h('div', {}, i.plan_label, h('div', { class: 'small muted' }, i.internal ? 'tidak dihitung' : i.price_month ? `${idr(i.price_month)}/bln` : 'gratis')),
    i.expires_at ? h('div', {}, fmtDay(i.expires_at),
      i.state === 'overdue' ? h('div', { class: 'small muted' }, `ditangguhkan ${fmtDay(i.suspend_on)}`) : null) : '—',
    state(i),
    i.open_invoice ? h('button', { class: 'btn sm', onclick: () => { location.hash = 'billing'; } }, `${i.open_invoice.number} · ${STATUS_LABEL[i.open_invoice.status]}`) : h('span', { class: 'muted' }, '—'),
    reminderLink(i)]);
  return h('section', { class: 'card flush' },
    h('div', { class: 'toolbar' }, h('h2', {}, 'Langganan bulanan'),
      h('span', { class: 'small muted' }, sm.auto_invoice
        ? `Tagihan perpanjangan dibuat otomatis ${sm.remind_days} hari sebelum berakhir · belum dibayar → ditangguhkan ${sm.grace_days} hari setelah jatuh tempo`
        : 'Tagihan otomatis dimatikan (BILLING_AUTO_INVOICE=0)')),
    h('div', { class: 'grid pad' },
      statCard('Pendapatan bulanan', idr(sm.monthly_revenue), sm.internal ? `layanan pelanggan aktif · ${sm.internal} akun internal/demo tidak dihitung` : 'dari layanan yang tidak ditangguhkan'),
      statCard('Langganan aktif', `${sm.active + sm.expiring + sm.no_expiry}`, `${sm.expiring} segera berakhir · ${sm.no_expiry} tanpa batas`),
      statCard('Lewat jatuh tempo', `${sm.overdue}`, sm.overdue ? 'masa tenggang, belum ditangguhkan' : 'tidak ada'),
      statCard('Ditangguhkan', `${sm.suspended}`, sm.unpaid_count ? `${sm.unpaid_count} tagihan belum dibayar (${idr(sm.unpaid_total)})` : 'tidak ada tagihan tertunggak')),
    table(['Layanan', 'Pelanggan', 'Paket', 'Berakhir', 'Status', 'Tagihan terbuka', 'Pengingat'], rows, 'Belum ada langganan.'));
}

/** Grafik batang pendapatan per bulan (tagihan lunas) + ringkasan. */
function revenueCard(rep) {
  const max = Math.max(1, ...rep.months.map((m) => m.total));
  const monthName = (key) => new Date(`${key}-01T00:00:00`).toLocaleDateString('id-ID', { month: 'short', year: '2-digit' });
  const diff = rep.summary.this_month - rep.summary.last_month;
  return h('section', { class: 'card' },
    h('div', { class: 'topbar' }, h('h2', {}, 'Pendapatan'),
      h('button', { class: 'btn sm', onclick: (e) => busy(e.currentTarget, () => downloadWithAuth('/invoices/export?status=paid', `pendapatan-catpanel-${new Date().toISOString().slice(0, 10)}.csv`)) }, 'Ekspor tagihan lunas (CSV)')),
    h('div', { class: 'grid pad0' },
      statCard('Bulan ini', idr(rep.summary.this_month), rep.summary.last_month ? `${diff >= 0 ? '▲' : '▼'} ${idr(Math.abs(diff))} dari bulan lalu` : 'belum ada pembanding'),
      statCard('Bulan lalu', idr(rep.summary.last_month), `${rep.months.length} bulan terakhir: ${idr(rep.summary.period_total)}`),
      statCard('Total semua waktu', idr(rep.summary.all_time_total), `${rep.summary.all_time_count} tagihan lunas`)),
    h('div', { class: 'bars', role: 'img', 'aria-label': 'Grafik pendapatan per bulan' }, rep.months.map((m) => {
      const fill = h('span'); fill.style.width = `${(m.total / max) * 100}%`;
      return h('div', { class: 'bar-row' }, h('span', { class: 'bar-label' }, monthName(m.month)), h('div', { class: 'bar-track' }, fill),
        h('span', { class: 'bar-val' }, m.total ? idr(m.total) : '—'));
    })));
}

async function renderDashboard() {
  const [logs, server, verifying, customers, subs, revenue] = await Promise.all([
    api('GET', '/logs?per_page=6'),
    isAdmin() ? api('GET', '/server').then((r) => r.data) : Promise.resolve(null),
    isAdmin() ? api('GET', '/invoices?status=verifying').then((r) => r.data) : Promise.resolve([]),
    isAdmin() ? api('GET', '/customers').then((r) => r.data) : Promise.resolve([]),
    isAdmin() ? api('GET', '/subscriptions').then((r) => r.data) : Promise.resolve(null),
    isAdmin() ? api('GET', '/reports/revenue?months=6').then((r) => r.data) : Promise.resolve(null),
  ]);

  /** "209 GB / 252 GB" → "209 / 252 GB" (satuan sama tidak diulang agar muat di kartu). */
  const pair = (used, total) => {
    const u = fmtBytes(used); const t = fmtBytes(total); const unit = t.split(' ')[1];
    return u.endsWith(` ${unit}`) ? `${u.split(' ')[0]} / ${t}` : `${u} / ${t}`;
  };
  const stat = (label, value, pct, note, ico) => countUp(h('div', { class: 'card stat-card' },
    ico ? h('span', { class: 'stat-ico', 'aria-hidden': 'true' }, iconChip(ico)) : null,
    h('div', { class: 'stat-label' }, label), h('div', { class: 'stat-value' }, value),
    pct === null ? null : (() => { const s = h('span'); s.style.width = `${Math.min(100, Math.max(0, pct))}%`; return h('div', { class: `bar${pct >= 90 ? ' danger' : pct >= 75 ? ' warn' : ''}`, role: 'img', 'aria-label': `${Math.round(pct)} persen terpakai` }, s); })(),
    h('div', { class: 'small muted' }, note)));
  // angka bulat menghitung naik sekali saat kartu muncul (mati bila "kurangi gerakan")
  const countUp = (card) => {
    const el = card.querySelector('.stat-value');
    if (!el || !/^\d{1,6}$/.test(el.textContent) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return card;
    const target = Number(el.textContent); if (target < 2) return card;
    const t0 = performance.now();
    const tick = (now) => { const k = Math.min(1, (now - t0) / 800); el.textContent = String(Math.round(target * (1 - Math.pow(1 - k, 3)))); if (k < 1) requestAnimationFrame(tick); };
    el.textContent = '0'; requestAnimationFrame(tick); return card;
  };

  const stats = [];
  if (server) {
    const mem = server.memory; const disk = server.disk;
    const load = server.load_average?.[0];
    stats.push(stat('Pelanggan', `${customers.length}`, null, `${server.counts.tenants} akun hosting · ${server.counts.domains} domain`, 'customers'));
    stats.push(stat('Perlu diverifikasi', `${verifying.length}`, null, verifying.length ? 'pembayaran menunggu konfirmasi' : 'tidak ada antrean', 'billing'));
    stats.push(stat('Beban CPU (1 menit)', load ?? '—', load !== undefined && server.cpu_count ? (load / server.cpu_count) * 100 : null, `${server.cpu_count ?? '?'} thread · ${server.os}`, 'cpu'));
    stats.push(stat('RAM terpakai', mem ? pair(mem.total_bytes - mem.available_bytes, mem.total_bytes) : '—',
      mem ? ((mem.total_bytes - mem.available_bytes) / mem.total_bytes) * 100 : null, mem ? 'dari /proc/meminfo' : 'tidak tersedia di sistem ini', 'memory'));
    stats.push(stat('Disk terpakai', disk.total_bytes ? pair(disk.total_bytes - disk.free_bytes, disk.total_bytes) : '—',
      disk.total_bytes ? ((disk.total_bytes - disk.free_bytes) / disk.total_bytes) * 100 : null, disk.total_bytes ? `${fmtBytes(disk.free_bytes)} masih kosong` : 'tidak tersedia', 'disk'));
  } else {
    const t = currentTenant();
    if (t) {
      stats.push(stat('Akun', t.name, null, `${t.slug} · ${planLabel(t.plan)}`, 'tenants'));
      stats.push(stat('Domain', `${t.used_domains} / ${t.max_domains}`, (t.used_domains / t.max_domains) * 100, 'batas paket'));
      stats.push(stat('Database', `${t.used_databases} / ${t.max_databases}`, (t.used_databases / t.max_databases) * 100, 'batas paket'));
      stats.push(stat('Kuota disk', fmtBytes(t.disk_mb * 1048576), null, 'kuota FTP (Pure-FTPd -N)'));
    }
  }

  const hello = server ? welcome(`Halo, ${store.user.full_name || store.user.username} 👋`,
    verifying.length ? `${verifying.length} pembayaran menunggu verifikasi Anda. ${customers.length} pelanggan, ${server.counts.tenants} akun hosting.`
      : `Semua tenang: tidak ada pembayaran yang menunggu. ${customers.length} pelanggan, ${server.counts.tenants} akun hosting.`,
    h('button', { class: 'btn light', onclick: () => { location.hash = 'billing'; } }, verifying.length ? 'Verifikasi pembayaran' : 'Buka tagihan'),
    h('button', { class: 'btn ghost-light', onclick: () => { location.hash = 'tenants'; } }, 'Akun hosting')) : null;
  return h('div', { class: 'stack' },
    hello,
    h('div', { class: 'grid stats' }, stats),
    subs ? subscriptionsCard(subs) : null,
    revenue ? revenueCard(revenue) : null,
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

// ---------------------------------------------------------------- Area Klien (pelanggan)

/** Banner sambutan berisi maskot (admin: ringkasan operasional, pelanggan: sapaan). */
function welcome(title, text, ...actions) {
  return h('section', { class: 'welcome' },
    h('div', { class: 'welcome-body' }, h('h2', {}, title), h('p', {}, text), actions.length ? h('div', { class: 'actions' }, actions) : null),
    h('img', { class: 'welcome-art', src: 'assets/mascot.webp', alt: '', width: 124, height: 168, 'aria-hidden': 'true' }));
}

const CS_WA = '6281285201568';   // WhatsApp Call Center (sama dengan company profile)
const waHelp = (text) => `https://wa.me/${CS_WA}?text=${encodeURIComponent(text)}`;
/** Kotak penjelasan singkat di atas halaman agar pengguna baru tidak bingung. */
const hint = (...children) => h('div', { class: 'info hint' }, ...children);

const copyText = (text) => navigator.clipboard?.writeText(text).then(() => toast('Disalin'), () => toast('Tidak bisa menyalin', 'fail'));
const statCard = (label, value, note, onclick, ico) => h(onclick ? 'button' : 'div', { class: `card stat stat-card${onclick ? ' clickable' : ''}`, onclick },
  ico ? h('span', { class: 'stat-ico', 'aria-hidden': 'true' }, iconChip(ico)) : null,
  h('div', { class: 'stat-label' }, label), h('div', { class: 'stat-value' }, value), h('div', { class: 'small muted' }, note));

async function renderClientHome() {
  const s = (await api('GET', '/client/summary')).data;
  const u = store.user;
  const alerts = [];
  if (!u.email || !u.phone) alerts.push(banner('warn', 'Lengkapi email dan nomor WhatsApp agar bisa memesan layanan.', { label: 'Lengkapi profil', onclick: () => { location.hash = 'profile'; } }));
  if (s.unpaid.count) alerts.push(banner('info', `Anda punya ${s.unpaid.count} tagihan belum dibayar (${idr(s.unpaid.total)}).`, { label: 'Bayar sekarang', onclick: () => { location.hash = 'billing'; } }));
  if (s.verifying) alerts.push(banner('info', `${s.verifying} pembayaran sedang diverifikasi admin. Biasanya selesai dalam 1 hari kerja.`));
  for (const t of store.tenants.filter((x) => x.status === 'suspended')) {
    alerts.push(banner('danger', `${t.name} (${t.slug}) ditangguhkan karena masa aktif habis. Data tetap aman.`, { label: 'Perpanjang', onclick: () => startRenew(t) }));
  }
  for (const e of s.expiring.filter((x) => x.status !== 'suspended')) {
    const t = store.tenants.find((x) => x.id === e.id);
    alerts.push(banner(e.days_left < 0 ? 'danger' : 'warn',
      `${e.name} (${e.slug}) ${e.days_left < 0 ? `berakhir ${-e.days_left} hari lalu` : e.days_left === 0 ? 'berakhir hari ini' : `berakhir ${e.days_left} hari lagi`} (${fmtDay(e.expires_at)}).`,
      t ? { label: 'Perpanjang', onclick: () => startRenew(t) } : null));
  }

  const goManage = (t) => () => { store.tenantId = t.id; saveSession(); location.hash = 'files'; };
  const profileDone = !!(u.email && u.phone);
  const ordered = store.tenants.length > 0 || s.unpaid.count > 0 || s.verifying > 0;
  const steps = [
    ['Lengkapi profil', 'Email dan WhatsApp untuk pemesanan.', profileDone, () => { location.hash = 'profile'; }],
    ['Pesan layanan', 'Pilih paket Starter atau Bisnis.', ordered, () => { location.hash = 'order'; }],
    ['Bayar tagihan', 'Transfer atau scan QRIS, lalu unggah bukti.', store.tenants.length > 0, () => { location.hash = 'billing'; }],
    ['Kelola website', 'Unggah file website dan atur alamatnya.', false, () => { location.hash = 'services'; }],
  ];
  const current = steps.findIndex((x) => !x[2]);
  const onboarding = store.tenants.length === 0 ? h('section', { class: 'card' },
    h('h2', {}, 'Mulai dalam 4 langkah'),
    h('ol', { class: 'steps' }, steps.map(([title, text, done, go], i) => h('li', { class: `${done ? 'done' : ''}${i === current ? ' now' : ''}` },
      h('span', { class: 'step-no' }, done ? '✓' : String(i + 1)),
      h('div', {}, h('b', {}, title), h('div', { class: 'small muted' }, text)),
      i === current ? h('button', { class: 'btn sm primary', onclick: go }, 'Mulai') : null)))) : null;
  return h('div', { class: 'stack' },
    welcome(`Halo, ${u.full_name || u.username} 👋`,
      store.tenants.length ? 'Kelola website, domain, dan tagihan layanan hosting Anda dari sini.' : 'Selamat datang di Cat-Server. Pesan layanan pertama Anda dan website bisa online hari ini.',
      h('button', { class: 'btn light', onclick: () => { location.hash = 'order'; } }, '+ Pesan layanan'),
      h('button', { class: 'btn ghost-light', onclick: () => { location.hash = 'billing'; } }, 'Lihat tagihan')),
    alerts.length ? h('div', { class: 'stack tight' }, alerts) : null,
    onboarding,
    h('div', { class: 'grid stats' },
      statCard('Layanan aktif', `${s.services.active}`, s.services.suspended ? `${s.services.suspended} ditangguhkan` : `dari ${s.services.total} layanan`, () => { location.hash = 'services'; }, 'tenants'),
      statCard('Domain', `${s.domains}`, 'terpasang di layanan Anda', () => { location.hash = 'services'; }, 'domains'),
      statCard('Tagihan belum dibayar', s.unpaid.count ? idr(s.unpaid.total) : 'Lunas', s.unpaid.count ? `${s.unpaid.count} tagihan` : 'Tidak ada tagihan', () => { location.hash = 'billing'; }, 'billing')),
    h('section', { class: 'card flush' },
      h('div', { class: 'card-head' }, h('h2', {}, 'Layanan saya'),
        h('button', { class: 'btn sm primary', onclick: () => { location.hash = 'order'; } }, '+ Pesan layanan')),
      store.tenants.length
        ? h('ul', { class: 'svc-list' }, store.tenants.map((t) => h('li', {},
          h('div', { class: 'svc-main' }, h('b', {}, t.name), h('span', { class: 'mono muted' }, t.slug)),
          h('div', { class: 'svc-meta' }, h('span', {}, planLabel(t.plan)), h('span', { class: 'muted' }, expiryText(t)), badge(t.status)),
          h('button', { class: 'btn sm', onclick: goManage(t) }, 'Kelola'))))
        : h('div', { class: 'empty' }, 'Belum ada layanan. Klik "Pesan layanan" untuk memulai.')));
}

/** Kuota paket sebagai batang (merah bila hampir penuh). */
function quota(label, used, max) {
  const pct = max ? Math.min(100, (Number(used) / Number(max)) * 100) : 0;
  const fill = h('span'); fill.style.width = `${pct}%`;
  return [h('dt', {}, label), h('dd', { class: 'quota' }, h('div', { class: `bar${pct >= 90 ? ' full' : ''}` }, fill), h('span', { class: 'small' }, `${used} / ${max}`))];
}

/** Upgrade paket: tampilkan biaya (selisih harga × sisa masa aktif), buat tagihan, lalu ke halaman Tagihan. */
async function startUpgrade(t) {
  let quote;
  try { quote = (await api('GET', `/tenants/${t.id}/upgrade-quote`)).data; } catch (e) { toast(e.message, 'fail'); return; }
  const plan = await promptDialog({ title: `Upgrade ${t.slug}`, confirmText: 'Buat tagihan upgrade',
    message: `Sisa masa aktif ${quote.days_left} hari (sampai ${fmtDay(quote.expires_at)}). Biaya = selisih harga paket × sisa masa aktif. Paket baru aktif setelah pembayaran dikonfirmasi; masa aktif tidak berubah.`,
    select: { label: 'Paket tujuan', value: quote.options[0].plan,
      options: quote.options.map((o) => ({ value: o.plan, label: `${o.label} — ${idr(o.amount)} (${fmtBytes(o.disk_mb * 1048576)}, ${o.max_domains} domain, ${o.max_databases} DB)` })) } });
  if (!plan) return;
  try {
    const inv = (await api('POST', `/tenants/${t.id}/upgrade`, { plan })).data;
    store.payInvoice = inv.id; toast(`Tagihan ${inv.number} dibuat`); location.hash = 'billing';
  } catch (e) {
    toast(e.message, 'fail');
    if (e.code === 'INVOICE_OPEN') location.hash = 'billing';
  }
}

/** Tampilan tiap jenis topping: ikon, deskripsi singkat, dan cara menyebut batas yang berlaku. */
const ADDON_UI = {
  database: { ico: 'databases', blurb: 'Database sendiri untuk website atau aplikasi tambahan di akun yang sama.' },
  domain: { ico: 'domains', blurb: 'Tambah subdomain lain, atau sambungkan domain yang sudah Anda punya.' },
  disk: { ico: 'disk', blurb: 'Menambah kuota penyimpanan akun per 1 GB. Berlaku untuk akun FTP yang dibuat sesudahnya.' },
};

/** Menu kecil "Lainnya ▾" (tutup saat klik di luar atau tekan Esc). items: [teks, fungsi, {disabled}] */
function moreMenu(label, items) {
  const btn = h('button', { class: 'btn', type: 'button', 'aria-haspopup': 'true', 'aria-expanded': 'false' }, label, h('span', { 'aria-hidden': 'true' }, ' ▾'));
  const list = h('div', { class: 'menu-list', role: 'menu', hidden: true }, items.filter(Boolean).map(([text, fn, opts]) =>
    h('button', { type: 'button', role: 'menuitem', disabled: opts?.disabled ?? false, onclick: (e) => { close(); fn(e); } }, text)));
  const wrap = h('div', { class: 'menu' }, btn, list);
  const outside = (e) => { if (!wrap.contains(e.target) && !list.contains(e.target)) close(); };
  const onKey = (e) => { if (e.key === 'Escape') { close(); btn.focus(); } };
  // Menu dipindah ke <body> saat terbuka: induknya punya animasi transform yang membuat posisi fixed salah acuan.
  // Menu memakai posisi fixed (dihitung dari tombol) agar tidak menambah tinggi halaman dan tidak menggeser sidebar;
  // membuka ke atas bila ruang di bawah tidak cukup, dan tidak pernah keluar dari layar.
  const place = () => {
    const r = btn.getBoundingClientRect();
    const w = list.offsetWidth; const hgt = list.offsetHeight;
    const left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8));
    let top = r.bottom + 6;
    if (top + hgt > window.innerHeight - 8) top = Math.max(8, r.top - hgt - 6);
    list.style.left = `${left}px`; list.style.top = `${top}px`;
  };
  function close() {
    list.hidden = true; btn.setAttribute('aria-expanded', 'false'); wrap.append(list);
    document.removeEventListener('click', outside); document.removeEventListener('keydown', onKey);
    window.removeEventListener('scroll', close, true); window.removeEventListener('resize', close);
  }
  btn.addEventListener('click', () => {
    if (!list.hidden) { close(); return; }
    document.body.append(list); list.hidden = false; btn.setAttribute('aria-expanded', 'true'); place();
    setTimeout(() => {
      document.addEventListener('click', outside); document.addEventListener('keydown', onKey);
      window.addEventListener('scroll', close, true); window.addEventListener('resize', close);
    });
  });
  return wrap;
}

/** Topping layanan: lihat pemakaian, beli tambahan (ditagih prorata sisa masa aktif), atau kurangi. */
async function startAddons(t, focusKind = null) {
  let info;
  try { info = (await api('GET', `/tenants/${t.id}/addons`)).data; } catch (e) { toast(e.message, 'fail'); return; }
  const body = h('div', { class: 'addons' });
  let modal;
  const render = () => {
    const open = info.open_invoice;
    const cards = info.items.map((a) => {
      const ui = ADDON_UI[a.kind] || { ico: 'services', blurb: '' };
      const canBuy = info.available && a.can_add > 0 && !open;
      let n = 1;
      const qtyOut = h('output', { class: 'stepper-val', 'aria-live': 'polite' }, '1');
      const total = h('b', { class: 'addon-total' });
      const monthly = h('span', { class: 'small muted' });
      const minus = h('button', { class: 'step-btn', type: 'button', 'aria-label': `Kurangi jumlah ${a.unit}`, disabled: true }, '−');
      const plus = h('button', { class: 'step-btn', type: 'button', 'aria-label': `Tambah jumlah ${a.unit}`, disabled: a.can_add <= 1 }, '+');
      const buy = h('button', { class: 'btn primary', type: 'button', disabled: !canBuy });
      const sync = () => {
        qtyOut.textContent = String(n);
        minus.disabled = n <= 1; plus.disabled = n >= a.can_add;
        const price = info.days_left ? Math.ceil(a.price_month * n * info.days_left / 30 / 1000) * 1000 : 0;
        total.textContent = canBuy ? idr(price) : '—';
        monthly.textContent = canBuy ? `Perpanjangan berikutnya +${idr(a.price_month * n)} per bulan` : '';
        buy.textContent = canBuy ? `Buat tagihan ${idr(price)}` : 'Buat tagihan';
      };
      minus.addEventListener('click', () => { n = Math.max(1, n - 1); sync(); });
      plus.addEventListener('click', () => { n = Math.min(a.can_add, n + 1); sync(); });
      buy.addEventListener('click', (e) => busy(e.currentTarget, async () => {
        const inv = (await api('POST', `/tenants/${t.id}/addons`, { kind: a.kind, quantity: n })).data;
        modal.close(); store.payInvoice = inv.id; toast(`Tagihan ${inv.number} dibuat`); location.hash = 'billing';
      }));
      sync();

      const pct = a.used !== null && a.limit ? Math.min(100, (a.used / a.limit) * 100) : null;
      const fill = h('span'); if (pct !== null) fill.style.width = `${pct}%`;
      return h('section', { class: `addon-card${focusKind === a.kind ? ' focus' : ''}`, 'data-kind': a.kind },
        h('div', { class: 'addon-top' },
          iconChip(ui.ico, 'lg'),
          h('div', { class: 'addon-title' }, h('h3', {}, a.label), h('p', { class: 'small muted' }, ui.blurb)),
          h('div', { class: 'addon-price' }, h('b', {}, idr(a.price_month)), h('span', { class: 'small muted' }, `per ${a.unit} / bulan`))),
        h('div', { class: 'addon-usage' },
          pct !== null ? h('div', { class: `bar${pct >= 90 ? ' full' : ''}` }, fill) : null,
          h('span', { class: 'small' }, a.used !== null ? `Terpakai ${a.used} dari ${a.limit} ${a.unit}` : `Kuota sekarang ${a.limit} GB`),
          a.quantity ? h('span', { class: 'badge ok' }, `+${a.quantity} topping`) : h('span', { class: 'small muted' }, `Maks. ${a.max_quantity} topping`)),
        canBuy
          ? h('div', { class: 'addon-buy' },
            h('div', { class: 'stepper', role: 'group', 'aria-label': `Jumlah ${a.unit} tambahan` }, minus, qtyOut, plus),
            h('div', { class: 'addon-sum' }, h('span', { class: 'small muted' }, `Biaya untuk sisa ${info.days_left} hari`), total, monthly),
            buy)
          : h('p', { class: 'small addon-note' }, open ? 'Selesaikan tagihan topping yang masih terbuka dulu.' : info.available ? 'Jumlah topping sudah mencapai maksimal.' : info.reason),
        a.quantity > 0 ? h('div', { class: 'addon-foot' }, h('button', { class: 'btn link sm', type: 'button', onclick: async (e) => {
          const v = await promptDialog({ title: `Kurangi ${a.label.toLowerCase()}`, confirmText: 'Kurangi',
            message: `Topping aktif sekarang ${a.quantity}. Pengurangan berlaku langsung dan tidak ada pengembalian dana; perpanjangan berikutnya ikut lebih murah.`,
            input: { label: `Jumlah topping baru (0 sampai ${a.quantity - 1})`, type: 'number', value: String(a.quantity - 1) } });
          if (v === null) return;
          busy(e.currentTarget, async () => { info = (await api('PATCH', `/tenants/${t.id}/addons/${a.kind}`, { quantity: Number(v) })).data; toast('Topping dikurangi'); render(); refresh(); });
        } }, 'Kurangi topping')) : null);
    });
    const parts = [
      h('div', { class: 'addon-summary' },
        h('div', {}, h('b', {}, planLabel(t.plan)), h('span', { class: 'muted' }, ` · ${t.name}`)),
        h('div', { class: 'small muted' }, info.expires_at ? `Aktif sampai ${fmtDay(info.expires_at)} (sisa ${info.days_left} hari)` : 'Tanpa batas waktu')),
      open ? banner('warn', `Ada tagihan topping yang belum selesai: ${open.number} (${idr(open.amount)}).`,
        { label: 'Buka tagihan', onclick: () => { modal.close(); store.payInvoice = open.id; location.hash = 'billing'; } }) : null,
      ...cards,
      h('p', { class: 'small muted' }, 'Topping ditagih sekali untuk sisa masa aktif, lalu otomatis ikut tagihan perpanjangan. Batas bertambah setelah pembayaran dikonfirmasi admin.')];
    body.replaceChildren(...parts.filter(Boolean));
  };
  render();
  modal = openModal(`Topping · ${t.slug}`, body, { wide: true });
  if (focusKind) body.querySelector(`[data-kind="${focusKind}"]`)?.scrollIntoView({ block: 'nearest' });
}

function serviceCard(t) {
  const detail = (label, value) => [h('dt', {}, label), h('dd', {}, value)];
  const canUpgrade = t.status === 'active' && t.expires_at && store.plans.some((p) => p.price_month > (store.plans.find((x) => x.key === t.plan)?.price_month ?? 0) && p.key !== 'utama');
  const canAddon = t.status === 'active' && t.expires_at && t.plan !== 'utama';
  const toppings = [['addon_databases', 'database'], ['addon_domains', 'alamat'], ['addon_disk_gb', 'GB disk']]
    .filter(([key]) => Number(t[key]) > 0).map(([key, unit]) => h('span', { class: 'badge ok' }, `+${t[key]} ${unit}`));
  const terminalPassword = async (e) => {
    const btn = e.currentTarget;
    const pw = await promptDialog({ title: 'Password Web Terminal', confirmText: 'Simpan password',
      message: `Password Linux untuk ${t.slug}, dipakai login Web Terminal. Ketik password pilihan Anda (min. 8 karakter, tanpa tanda titik dua), atau kosongkan agar dibuat acak dan ditampilkan sekali.`,
      input: { label: 'Password (opsional)', type: 'password', minlength: 8, optional: true, placeholder: 'kosong = dibuat acak' } });
    if (pw === null) return;
    busy(btn, async () => {
      const r = (await api('POST', `/tenants/${t.id}/reset-password`, pw ? { password: pw } : {})).data;
      if (r.password) showSecret('Password Web Terminal', [['Username', r.slug], ['Password', r.password], ['Alamat', store.links.terminal || '—']]);
      else toast('Password Web Terminal disimpan');
    });
  };
  return h('article', { class: `card svc${t.status === 'suspended' ? ' off' : ''}` },
    h('div', { class: 'svc-head' },
      h('div', {}, h('h3', {}, t.name), h('div', { class: 'mono muted' }, t.slug)), badge(t.status)),
    h('dl', { class: 'kv' },
      detail('Paket', planLabel(t.plan)),
      detail('Masa aktif', expiryText(t)),
      detail('Disk', `${fmtBytes(Number(t.disk_mb) * 1048576)}`),
      quota('Domain', t.used_domains, t.max_domains),
      quota('Database', t.used_databases, t.max_databases),
      quota('FTP', t.used_ftp, t.max_ftp)),
    toppings.length ? h('div', { class: 'svc-tags', 'aria-label': 'Topping aktif' }, h('span', { class: 'small muted' }, 'Topping:'), ...toppings) : null,
    h('div', { class: 'actions' },
      h('button', { class: 'btn primary', onclick: () => { store.tenantId = t.id; saveSession(); location.hash = 'files'; } }, 'Kelola'),
      t.plan !== 'utama' ? h('button', { class: 'btn', onclick: () => startRenew(t) }, 'Perpanjang') : null,
      canAddon ? h('button', { class: 'btn', onclick: () => startAddons(t) }, 'Topping') : null,
      moreMenu('Lainnya', [
        canUpgrade ? ['Upgrade paket', () => startUpgrade(t)] : null,
        ['Ubah nama', () => renameService(t), { disabled: t.status === 'suspended' }],
        ['Password terminal', terminalPassword, { disabled: t.status === 'suspended' }],
      ])));
}

async function renderMyServices() {
  if (!store.tenants.length) {
    return h('div', { class: 'card empty-state' },
      h('h2', {}, 'Belum ada layanan'), h('p', { class: 'muted' }, 'Pesan paket hosting pertama Anda. Aktif setelah pembayaran dikonfirmasi.'),
      h('button', { class: 'btn primary', onclick: () => { location.hash = 'order'; } }, 'Pesan layanan'));
  }
  return h('div', { class: 'stack' },
    h('div', { class: 'actions end' }, h('button', { class: 'btn primary', onclick: () => { location.hash = 'order'; } }, '+ Pesan layanan baru')),
    h('div', { class: 'svc-grid' }, store.tenants.map(serviceCard)));
}

async function renderOrder() {
  const u = store.user;
  const plans = store.plans.filter((p) => p.price_month > 0);
  const want = hashRoute().params.get('paket');
  let plan = plans.some((p) => p.key === want) ? want : plans[0]?.key;
  let months = 1;

  const error = h('div', { class: 'alert', role: 'alert', hidden: true });
  const periodSelect = h('select', { name: 'period_months', 'aria-label': 'Lama berlangganan', onchange: (e) => { months = Number(e.target.value); sync(); } });
  const summary = h('div', { class: 'order-summary' });
  const preview = h('span', { class: 'hint' });
  const slugInput = h('input', { name: 'slug', required: true, pattern: '[a-z][a-z0-9_]{2,20}', maxlength: 21, autocapitalize: 'none', spellcheck: 'false', placeholder: 'tokobudi',
    title: 'huruf kecil/angka/_, 3-21 karakter, diawali huruf',
    oninput: () => { slugInput.value = slugInput.value.toLowerCase(); sync(); } });

  function sync() {
    periodSelect.replaceChildren(...PERIODS.map((m) => h('option', { value: m, selected: m === months }, `${periodLabel(m)} — ${idr(amountFor(plan, m))}`)));
    preview.replaceChildren('Alamat website Anda: ', h('b', {}, `${slugInput.value || 'username'}.${baseDomain()}`));
    summary.replaceChildren(
      h('div', {}, h('span', { class: 'muted' }, 'Paket'), h('b', {}, planLabel(plan))),
      h('div', {}, h('span', { class: 'muted' }, 'Lama'), h('b', {}, periodLabel(months))),
      h('div', { class: 'total' }, h('span', {}, 'Total'), h('b', {}, idr(amountFor(plan, months)))));
  }

  const form = h('form', {
    class: 'card order-form',
    onsubmit: (e) => {
      e.preventDefault();
      error.hidden = true;
      busy(form.querySelector('button[type=submit]'), async () => {
        try {
          const inv = (await api('POST', '/orders', { plan, slug: slugInput.value.trim(), period_months: months, note: form.elements.note.value.trim() })).data;
          store.payInvoice = inv.id;
          toast(`Tagihan ${inv.number} dibuat`);
          location.hash = 'billing';
        } catch (err) { error.textContent = err.message; error.hidden = false; }
      });
    },
  },
  !u.email || !u.phone ? banner('warn', 'Lengkapi email dan nomor WhatsApp di menu Profil sebelum memesan.', { label: 'Buka Profil', onclick: () => { location.hash = 'profile'; } }) : null,
  h('fieldset', { class: 'plans', 'aria-label': 'Pilih paket' }, plans.map((p) => h('label', { class: 'plan' },
    h('input', { type: 'radio', name: 'plan', value: p.key, checked: p.key === plan, onchange: () => { plan = p.key; sync(); } }),
    h('span', { class: 'plan-body' }, h('b', {}, p.label), h('span', { class: 'price' }, `${idr(p.price_month)}/bulan`),
      h('span', { class: 'small muted' }, `${fmtBytes(p.disk_mb * 1048576)} · ${p.max_domains} domain · ${p.max_databases} database · ${p.max_ftp} FTP`))))),
  h('label', {}, 'Lama berlangganan', periodSelect),
  h('label', {}, 'Username hosting (juga nama subdomain)', slugInput, preview),
  h('label', {}, 'Catatan (opsional)', h('textarea', { name: 'note', maxlength: 500, rows: 2, placeholder: 'mis. untuk website toko kue' })),
  error,
  summary,
  h('button', { class: 'btn primary block', type: 'submit', disabled: !u.email || !u.phone }, 'Buat pesanan & lanjut bayar'),
  h('p', { class: 'small muted' }, 'Layanan aktif setelah pembayaran Anda dikonfirmasi admin. Tagihan berlaku 3 hari.'));
  sync();
  return h('div', { class: 'narrow-page' }, form);
}

/** Ambil gambar QRIS (butuh header Authorization) → blob URL, atau null bila belum diatur. */
async function fetchQrisUrl() {
  const res = await fetch(`${API_BASE}/billing/qris`, { headers: { Authorization: `Bearer ${store.token}` } });
  return res.ok ? URL.createObjectURL(await res.blob()) : null;
}

function openPayment(invoice, info, onDone) {
  const hasBank = info.account_no && info.bank;
  const methods = [['Transfer', 'Transfer / e-wallet'], ...(info.qris ? [['QRIS', 'QRIS']] : [])];
  let method = info.qris && invoice.payment_method === 'QRIS' ? 'QRIS' : 'Transfer';
  let qrUrl = null;
  const error = h('div', { class: 'alert', role: 'alert', hidden: true });
  const panel = h('div', { class: 'pay-panel' });
  const segs = h('div', { class: 'seg', role: 'tablist', 'aria-label': 'Metode pembayaran' });

  const showTransfer = () => (hasBank
    ? h('div', { class: 'bank' }, h('div', { class: 'small muted' }, 'Kirim ke'), h('div', { class: 'bank-name' }, `${info.bank} · a.n. ${info.account_name}`),
      h('div', { class: 'bank-no mono' }, info.account_no, h('button', { type: 'button', class: 'btn sm', onclick: () => copyText(info.account_no) }, 'Salin')),
      info.note ? h('div', { class: 'small muted' }, info.note) : null)
    : h('div', { class: 'alert' }, 'Rekening pembayaran belum diatur admin. Hubungi call center untuk instruksi pembayaran.'));
  const showQris = () => {
    const box = h('div', { class: 'qris-box' });
    if (qrUrl) {
      box.append(h('img', { src: qrUrl, alt: 'Kode QRIS pembayaran', class: 'qris-img' }),
        h('a', { class: 'btn sm', href: qrUrl, download: 'qris-catpanel.png' }, 'Simpan gambar QRIS'));
    } else {
      box.append(h('div', { class: 'small muted' }, 'Memuat QRIS…'));
      fetchQrisUrl().then((url) => {
        qrUrl = url;
        if (method === 'QRIS') draw();
        if (!url) toast('QRIS belum tersedia', 'fail');
      }).catch(() => {});
    }
    box.append(h('ol', { class: 'small muted qris-steps' },
      h('li', {}, 'Buka m-banking atau e-wallet (DANA, OVO, GoPay, ShopeePay, dll.) lalu pilih Scan / Bayar.'),
      h('li', {}, `Scan kode di atas, masukkan nominal persis ${idr(invoice.amount)}.`),
      h('li', {}, 'Screenshot bukti berhasil, lalu unggah di bawah.')));
    return box;
  };
  const draw = () => {
    segs.replaceChildren(...methods.map(([key, label]) => h('button', {
      type: 'button', role: 'tab', class: `seg-btn${key === method ? ' on' : ''}`, 'aria-selected': String(key === method),
      onclick: () => { method = key; draw(); },
    }, label)));
    panel.replaceChildren(method === 'QRIS' ? showQris() : showTransfer());
  };
  draw();

  const form = h('form', {
    class: 'stack',
    onsubmit: (e) => {
      e.preventDefault();
      error.hidden = true;
      const file = form.elements.proof.files[0];
      if (file && file.size > 2 * 1024 * 1024) { error.textContent = 'Foto bukti maksimal 2 MB'; error.hidden = false; return; }
      const fd = new FormData(form); fd.set('payment_method', method);
      busy(form.querySelector('button[type=submit]'), async () => {
        try {
          await api('POST', `/invoices/${invoice.id}/payment`, fd);
          modal.close(); toast('Bukti pembayaran terkirim. Menunggu verifikasi admin.'); onDone();
        } catch (err) { error.textContent = err.message; error.hidden = false; }
      });
    },
  },
  h('div', { class: 'pay-amount' }, h('div', { class: 'small muted' }, 'Total yang harus dibayar'),
    h('div', { class: 'big' }, idr(invoice.amount), h('button', { type: 'button', class: 'btn sm', onclick: () => copyText(String(invoice.amount)) }, 'Salin')),
    h('div', { class: 'small muted' }, invoice.description),
    invoice.due_date ? h('div', { class: 'small muted' }, `Jatuh tempo ${fmtDay(invoice.due_date)}`) : null),
  h('div', { class: 'step' }, h('span', { class: 'step-no' }, '1'), 'Bayar'),
  methods.length > 1 ? segs : null,
  panel,
  invoice.admin_note ? h('div', { class: 'alert' }, `Pembayaran sebelumnya ditolak: ${invoice.admin_note}`) : null,
  h('div', { class: 'step' }, h('span', { class: 'step-no' }, '2'), 'Kirim bukti pembayaran'),
  h('label', {}, 'Nama pengirim / pemilik akun', h('input', { name: 'payer_name', required: true, minlength: 3, maxlength: 100, value: invoice.payer_name || store.user.full_name || '' })),
  h('label', {}, 'Foto bukti (JPG/PNG/WEBP, maks 2 MB)', h('input', { name: 'proof', type: 'file', accept: 'image/jpeg,image/png,image/webp' }),
    invoice.has_proof ? h('span', { class: 'hint' }, 'Bukti sebelumnya sudah ada; unggah lagi untuk menggantinya.') : null),
  h('label', {}, 'Catatan (opsional)', h('input', { name: 'payment_note', maxlength: 300, placeholder: 'mis. transfer jam 10.15' })),
  error,
  h('button', { class: 'btn primary block', type: 'submit' }, 'Kirim bukti pembayaran'),
  h('p', { class: 'small muted' }, 'Layanan aktif setelah admin memeriksa pembayaran Anda (maks. 1×24 jam).'));
  const modal = openModal(`Pembayaran ${invoice.number}`, form, { onClose: () => { if (qrUrl) URL.revokeObjectURL(qrUrl); } });
}

/** Pengaturan QRIS (admin): unggah / ganti / hapus gambar yang ditampilkan di halaman bayar pelanggan. */
function qrisSettingsCard(hasQris) {
  const img = h('img', { class: 'qris-img sm', alt: 'QRIS saat ini', hidden: true });
  let objectUrl = null;
  if (hasQris) {
    fetchQrisUrl().then((url) => { objectUrl = url; if (url) { img.src = url; img.hidden = false; } }).catch(() => {});
  }
  const input = h('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp', hidden: true,
    onchange: async () => {
      const file = input.files[0];
      if (!file) return;
      if (file.size > 2 * 1024 * 1024) { toast('Gambar QRIS maksimal 2 MB', 'fail'); return; }
      const fd = new FormData(); fd.append('qris', file);
      try { await api('POST', '/billing/qris', fd); toast('QRIS diperbarui'); if (objectUrl) URL.revokeObjectURL(objectUrl); refresh(); } catch (e) { toast(e.message, 'fail'); }
    } });
  return h('section', { class: 'card' },
    h('div', { class: 'qris-admin' }, img,
      h('div', { class: 'stack' },
        h('h2', {}, 'QRIS pembayaran'),
        h('p', { class: 'muted small' }, hasQris
          ? 'QRIS ini tampil di halaman bayar pelanggan sebagai pilihan "QRIS".'
          : 'Belum ada QRIS. Unggah gambar QRIS Anda (dari aplikasi DANA/GoPay/m-banking, JPG/PNG/WEBP maks 2 MB) agar pelanggan bisa membayar dengan scan.'),
        h('div', { class: 'actions' },
          h('button', { class: 'btn primary', onclick: () => input.click() }, hasQris ? 'Ganti QRIS' : 'Unggah QRIS'), input,
          hasQris ? h('button', { class: 'btn danger', onclick: async (e) => {
            const btn = e.currentTarget;
            if (!await confirmDialog({ title: 'Hapus QRIS?', danger: true, confirmText: 'Hapus', message: 'Pilihan QRIS hilang dari halaman bayar pelanggan.' })) return;
            busy(btn, async () => { await api('DELETE', '/billing/qris'); toast('QRIS dihapus'); refresh(); });
          } }, 'Hapus') : null))));
}

async function renderBilling() {
  return isAdmin() ? renderBillingAdmin() : renderBillingClient();
}

async function renderBillingClient() {
  const [inv, info] = await Promise.all([api('GET', '/invoices'), api('GET', '/billing/info')]);
  const list = inv.data;
  const cancel = (i) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: `Batalkan ${i.number}?`, danger: true, confirmText: 'Batalkan tagihan', message: 'Pesanan ini ikut dibatalkan. Anda bisa memesan ulang kapan saja.' })) return;
    busy(btn, async () => { await api('POST', `/invoices/${i.id}/cancel`); toast('Tagihan dibatalkan'); refresh(); });
  };
  const node = h('div', { class: 'stack' },
    !info.data.account_no ? banner('warn', 'Rekening pembayaran belum diatur. Hubungi call center untuk instruksi pembayaran.') : null,
    h('section', { class: 'card flush' },
      table(['Tagihan', 'Jumlah', 'Jatuh tempo', 'Status', 'Aksi'], list.map((i) => [
        h('div', {}, h('b', {}, i.number), h('div', { class: 'small muted' }, i.description),
          i.status === 'unpaid' && i.admin_note ? h('div', { class: 'small danger-text' }, `Pembayaran ditolak: ${i.admin_note}`) : null),
        h('b', {}, idr(i.amount)),
        i.status === 'paid' ? `Lunas ${fmtDay(i.paid_at)}` : fmtDay(i.due_date),
        badge(i.status),
        h('div', { class: 'actions' },
          i.status === 'unpaid' ? h('button', { class: 'btn sm primary', onclick: () => openPayment(i, info.data, refresh) }, 'Bayar') : null,
          i.status === 'verifying' ? h('button', { class: 'btn sm', onclick: () => openPayment(i, info.data, refresh) }, 'Ubah bukti') : null,
          i.status === 'paid' ? h('button', { class: 'btn sm', onclick: () => openReceipt(i) }, 'Kwitansi') : null,
          i.has_proof ? h('button', { class: 'btn sm', onclick: () => viewProof(i) }, 'Lihat bukti') : null,
          i.status === 'unpaid' ? h('button', { class: 'btn sm danger', onclick: cancel(i) }, 'Batalkan') : null)]),
      'Belum ada tagihan. Tagihan dibuat saat Anda memesan atau memperpanjang layanan.'),
      h('div', { class: 'note legend' }, h('b', {}, 'Arti status: '),
        badge('unpaid'), ' belum dibayar, bayar lewat tombol Bayar · ', badge('verifying'), ' bukti diterima, menunggu admin (maks. 1×24 jam) · ',
        badge('paid'), ' lunas, layanan aktif · ', badge('cancelled'), ' dibatalkan.')));
  if (store.payInvoice) {
    const target = list.find((i) => i.id === store.payInvoice);
    store.payInvoice = null;
    if (target && ['unpaid', 'verifying'].includes(target.status)) setTimeout(() => openPayment(target, info.data, refresh), 0);
  }
  return node;
}

// ---------------------------------------------------------------- Tagihan & pelanggan (admin)

async function renderBillingAdmin() {
  const status = sessionStorage.getItem('mh_inv_status') ?? 'verifying';
  const [list, payInfo] = await Promise.all([
    api('GET', `/invoices${status ? `?status=${status}` : ''}`).then((r) => r.data),
    api('GET', '/billing/info').then((r) => r.data),
  ]);
  const filter = h('select', { 'aria-label': 'Filter status tagihan',
    onchange: (e) => { sessionStorage.setItem('mh_inv_status', e.target.value); refresh(); } },
  [['verifying', 'Perlu diverifikasi'], ['unpaid', 'Belum dibayar'], ['paid', 'Lunas'], ['cancelled', 'Dibatalkan'], ['', 'Semua']].map(([v, t]) => h('option', { value: v, selected: v === status }, t)));

  const confirmPay = (i) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: `Konfirmasi pembayaran ${i.number}?`, confirmText: 'Konfirmasi lunas',
      message: `${idr(i.amount)} dari ${i.customer_name}. ${{ new: 'Akun hosting dibuat dan subdomain diaktifkan otomatis.', upgrade: 'Paket layanan dinaikkan sesuai tagihan.', addon: 'Topping langsung aktif: batas layanan bertambah.' }[i.kind] ?? 'Masa aktif layanan diperpanjang dan layanan diaktifkan kembali.'}` })) return;
    busy(btn, async () => {
      const r = (await api('POST', `/invoices/${i.id}/confirm`, {})).data;
      const rows = [['Pelanggan', r.customer_name], ['Layanan', r.description]];
      if (r.website) rows.push(['Website', r.website]);
      openModal('Pembayaran dikonfirmasi', h('div', { class: 'stack' },
        h('dl', { class: 'secret' }, rows.map(([k, v]) => [h('dt', {}, k), h('dd', {}, v)])),
        r.website_note ? h('div', { class: 'alert' }, r.website_note) : null,
        h('p', { class: 'small muted' }, r.kind === 'new'
          ? 'Beri tahu pelanggan lewat WhatsApp bahwa layanan sudah aktif. Mereka membuat password Web Terminal sendiri di menu Layanan Saya.'
          : r.kind === 'addon' ? 'Topping sudah aktif: batas database layanan pelanggan bertambah.' : 'Layanan pelanggan sudah aktif kembali.'),
        h('div', { class: 'actions end' }, r.customer_phone ? h('a', { class: 'btn', href: waLink(r.customer_phone), target: '_blank', rel: 'noopener' }, 'Kabari via WhatsApp') : null)));
      refresh();
    });
  };
  const rejectPay = (i) => async (e) => {
    const btn = e.currentTarget;
    const note = await promptDialog({ title: `Tolak bukti ${i.number}`, confirmText: 'Tolak & minta kirim ulang',
      message: 'Pelanggan melihat alasan ini dan bisa mengirim bukti baru.', input: { label: 'Alasan penolakan', placeholder: 'mis. nominal kurang / bukti tidak terbaca' } });
    if (!note) return;
    busy(btn, async () => { await api('POST', `/invoices/${i.id}/reject`, { note }); toast('Bukti ditolak'); refresh(); });
  };
  const voidInv = (i) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: `Batalkan ${i.number}?`, danger: true, confirmText: 'Batalkan tagihan', message: 'Pesanan terkait ikut dibatalkan.' })) return;
    busy(btn, async () => { await api('POST', `/invoices/${i.id}/void`, {}); toast('Tagihan dibatalkan'); refresh(); });
  };

  return h('div', { class: 'stack' },
    qrisSettingsCard(!!payInfo.qris),
    h('section', { class: 'card' }, h('div', { class: 'topbar' },
      h('p', { class: 'muted' }, 'Periksa mutasi rekening, lalu konfirmasi. Layanan baru dibuat otomatis saat dikonfirmasi.'),
      h('div', { class: 'actions' },
        h('label', { class: 'check' }, 'Status', filter),
        h('button', { class: 'btn', onclick: (e) => busy(e.currentTarget, () => downloadWithAuth(`/invoices/export${status ? `?status=${status}` : ''}`, `tagihan-catpanel-${new Date().toISOString().slice(0, 10)}.csv`)) }, 'Ekspor CSV')))),
    h('section', { class: 'card flush' },
      table(['Tagihan', 'Pelanggan', 'Jumlah', 'Pembayaran', 'Status', 'Aksi'], list.map((i) => [
        h('div', {}, h('b', {}, i.number), h('div', { class: 'small muted' }, i.description), h('div', { class: 'small muted' }, `Dibuat ${fmtDate(i.created_at)}`)),
        h('div', {}, h('b', {}, i.customer_name || i.customer_username), h('div', { class: 'small muted' }, i.customer_email || ''),
          i.customer_phone ? h('a', { class: 'small', href: waLink(i.customer_phone), target: '_blank', rel: 'noopener' }, `WA ${i.customer_phone}`) : null),
        h('b', {}, idr(i.amount)),
        i.payer_name ? h('div', {}, h('div', {}, i.payer_name), h('div', { class: 'small muted' }, i.payment_method || ''),
          i.payment_note ? h('div', { class: 'small muted' }, i.payment_note) : null,
          i.has_proof ? h('button', { class: 'btn link', onclick: () => viewProof(i) }, 'Lihat bukti') : null) : h('span', { class: 'muted' }, '—'),
        h('div', {}, badge(i.status), i.admin_note ? h('div', { class: 'small muted' }, i.admin_note) : null),
        ['unpaid', 'verifying'].includes(i.status)
          ? h('div', { class: 'actions' },
            h('button', { class: 'btn sm primary', onclick: confirmPay(i) }, 'Konfirmasi'),
            i.status === 'verifying' ? h('button', { class: 'btn sm', onclick: rejectPay(i) }, 'Tolak') : null,
            h('button', { class: 'btn sm danger', onclick: voidInv(i) }, 'Batalkan'))
          : (i.status === 'paid' ? h('button', { class: 'btn sm', onclick: () => openReceipt(i) }, 'Kwitansi') : '—')]), 'Tidak ada tagihan dengan status ini.')));
}

async function renderCustomers() {
  const [list, resets] = await Promise.all([api('GET', '/customers').then((r) => r.data), api('GET', '/password-resets').then((r) => r.data)]);
  const reset = (c) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: `Reset password ${c.username}?`, confirmText: 'Reset password',
      message: 'Password login CatPanel diganti acak dan semua sesi login pelanggan ini dikeluarkan. Kirim password baru ke pelanggan.' })) return;
    busy(btn, async () => {
      const r = (await api('POST', `/customers/${c.id}/reset-password`)).data;
      showSecret('Password login baru', [['Username', r.username], ['Password', r.password]], 'Kirim ke pelanggan lewat WhatsApp. Mereka bisa menggantinya di menu Profil.');
      refresh();   // permintaan reset yang terkait otomatis selesai
    });
  };
  const editNote = (c) => async () => {
    const note = await promptDialog({ title: `Catatan untuk ${c.username}`, confirmText: 'Simpan catatan',
      message: 'Hanya terlihat oleh admin. Kosongkan untuk menghapus catatan.',
      input: { label: 'Catatan internal', value: c.admin_note || '', optional: true, placeholder: 'mis. teman kelompok, bayar tunai' } });
    if (note === null) return;
    try { await api('PATCH', `/customers/${c.id}`, { admin_note: note }); toast('Catatan disimpan'); refresh(); } catch (e) { toast(e.message, 'fail'); }
  };
  const remove = (c) => async (e) => {
    const btn = e.currentTarget;
    if (!await confirmDialog({ title: `Hapus pelanggan ${c.username}?`, danger: true, confirmText: 'Hapus pelanggan',
      message: `Login "${c.full_name || c.username}" dihapus, termasuk riwayat tagihan dan bukti pembayarannya`
        + `${Number(c.open_invoices) ? ` (${c.open_invoices} tagihan masih terbuka)` : ''}. Tidak bisa dibatalkan.` })) return;
    busy(btn, async () => { await api('DELETE', `/customers/${c.id}`); toast(`Pelanggan ${c.username} dihapus`); refresh(); });
  };
  const resetCard = resets.length ? h('section', { class: 'card' },
    h('h2', {}, `Permintaan reset password (${resets.length})`),
    h('p', { class: 'small muted' }, 'Pelanggan ini lupa password. Hubungi lewat WhatsApp untuk memastikan itu benar dia, lalu reset dan kirim password barunya.'),
    h('div', { class: 'stack tight' }, resets.map((r) => h('div', { class: 'row-between' },
      h('div', {}, h('b', {}, r.full_name || r.username), h('span', { class: 'mono muted' }, ` ${r.username}`), h('div', { class: 'small muted' }, `diminta ${fmtDate(r.created_at)}`)),
      h('div', { class: 'actions' },
        r.phone ? h('a', { class: 'btn sm', href: waLink(r.phone), target: '_blank', rel: 'noopener' }, 'Hubungi via WA') : null,
        h('button', { class: 'btn sm primary', onclick: reset({ id: r.user_id, username: r.username }) }, 'Reset password')))))) : null;
  return h('div', { class: 'stack' }, resetCard, h('section', { class: 'card flush' },
    table(['Pelanggan', 'Kontak', 'Layanan', 'Tagihan terbuka', 'Terdaftar', 'Aksi'], list.map((c) => [
      h('div', {}, h('b', {}, c.full_name || c.username), h('div', { class: 'mono muted' }, c.username),
        c.admin_note ? h('div', { class: 'small note-chip' }, `📝 ${c.admin_note}`) : null),
      h('div', {}, h('div', { class: 'small' }, c.email || '—'), c.phone ? h('a', { class: 'small', href: waLink(c.phone), target: '_blank', rel: 'noopener' }, `WA ${c.phone}`) : null),
      String(c.services), String(c.open_invoices), fmtDate(c.created_at),
      h('div', { class: 'actions' },
        h('button', { class: 'btn sm', onclick: async (e) => {
          const btn = e.currentTarget;
          if (!await confirmDialog({ title: `Masuk sebagai ${c.username}?`, confirmText: 'Masuk sebagai pelanggan',
            message: 'Anda akan melihat panel persis seperti yang dilihat pelanggan ini (2 jam). Aksi ini dicatat di Provisioning Logs. Profil dan password tidak bisa diubah dalam mode ini.' })) return;
          busy(btn, () => impersonate(c));
        } }, 'Masuk sebagai'),
        h('button', { class: 'btn sm', onclick: () => { store.chatWith = c.id; location.hash = 'chat'; } }, 'Chat'),
        h('button', { class: 'btn sm', onclick: editNote(c) }, c.admin_note ? 'Ubah catatan' : 'Catatan'),
        h('button', { class: 'btn sm', onclick: reset(c) }, 'Reset password'),
        Number(c.services) === 0
          ? h('button', { class: 'btn sm danger', onclick: remove(c) }, 'Hapus')
          : h('span', { class: 'small muted', title: 'Hapus akun hostingnya dulu di menu Akun Hosting' }, 'punya layanan'))]),
    'Belum ada pelanggan terdaftar.'),
    h('p', { class: 'note' }, 'Pelanggan yang akun hostingnya sudah dihapus bisa dihapus dari sini. Pelanggan yang masih punya layanan tidak bisa dihapus.')));
}

// ---------------------------------------------------------------- Bantuan

async function renderHelp() {
  const go = (hash) => () => { location.hash = hash; };
  const topic = (title, ...body) => h('details', {}, h('summary', {}, title), h('div', { class: 'help-body' }, ...body));
  const step = (n, title, text, action, label) => h('li', {}, h('span', { class: 'step-no' }, String(n)),
    h('div', {}, h('b', {}, title), h('div', { class: 'small muted' }, text)),
    action ? h('button', { class: 'btn sm', onclick: action }, label) : null);

  return h('div', { class: 'stack' },
    h('section', { class: 'card' }, h('h2', {}, 'Mulai cepat'),
      h('ol', { class: 'steps' },
        step(1, 'Pesan layanan', 'Pilih paket Starter atau Bisnis dan nama subdomain Anda.', go('order'), 'Pesan'),
        step(2, 'Bayar tagihan', 'Bayar lewat QRIS atau transfer, lalu unggah foto bukti.', go('billing'), 'Tagihan'),
        step(3, 'Tunggu konfirmasi', 'Admin memeriksa pembayaran maksimal 1×24 jam. Layanan aktif otomatis.', null, null),
        step(4, 'Unggah website', 'Buka Layanan Saya → Kelola → Files, lalu unggah index.html.', go('services'), 'Layanan Saya'))),
    h('section', { class: 'card flush' }, h('h2', {}, 'Pertanyaan yang sering diajukan'),
      h('div', { class: 'faq' },
        topic('Bagaimana cara mengunggah website saya?',
          h('p', {}, h('b', {}, 'Cara termudah: File Manager. '), 'Layanan Saya → Kelola → Files → Upload file. Letakkan ', h('span', { class: 'mono' }, 'index.html'), ' atau ', h('span', { class: 'mono' }, 'index.php'), ' langsung di folder ', h('span', { class: 'mono' }, 'public_html'), '.'),
          h('p', {}, h('b', {}, 'Banyak file / satu proyek? '), 'Jadikan satu file .zip (isinya langsung index.php dan folder-foldernya), unggah lewat Upload file, lalu klik ', h('b', {}, 'Ekstrak'), '. File dalam ZIP keluar ke folder website dan ZIP-nya otomatis masuk Tempat sampah. Batas unggahan 64 MB; ZIP berpassword tidak didukung.'),
          h('p', {}, h('b', {}, 'Mengubah isi file: '), 'di Files klik ', h('b', {}, 'Edit'), ' pada file teks (html, php, css, js, dll.) untuk mengubahnya langsung di panel, atau ', h('b', {}, 'File baru'), ' untuk membuat file kosong. Batas 1 MB per file.'),
          h('p', {}, h('b', {}, 'Web Terminal: '), 'untuk pengguna lanjutan. Buat password di Layanan Saya → Password terminal, lalu login di halaman Web Terminal.'),
          h('p', {}, h('b', {}, 'FTP: '), 'hanya dari jaringan yang sama dengan server. Dari internet gunakan File Manager.')),
        topic('Bagaimana memasang WordPress?',
          h('p', {}, 'WordPress bisa dipasang sendiri tanpa FTP. Langkahnya:'),
          h('ol', { class: 'help-steps' },
            h('li', {}, 'Buat database: Kelola → Database → Buat database. Catat nama, user, dan password (password hanya tampil sekali).'),
            h('li', {}, 'Unduh WordPress (berkas .zip) dari wordpress.org ke komputer Anda.'),
            h('li', {}, 'Kelola → Files → Upload file, pilih ZIP-nya, lalu klik Ekstrak. Folder pembungkus "wordpress" dibuang otomatis, jadi isinya langsung berada di public_html.'),
            h('li', {}, 'Buka alamat website Anda. Isi installer WordPress: nama database dan user dari langkah 1, Database Host ', h('span', { class: 'mono' }, '127.0.0.1'), ' (bukan localhost), lalu lanjutkan sampai selesai.')),
          h('p', { class: 'small muted' }, 'Catatan: ZIP WordPress sekitar 25 MB (batas unggahan 64 MB). Paket Starter punya disk 1 GB dan 2 database, jadi cukup untuk satu situs WordPress ringan.')),
        topic('Bisakah memasang Laravel atau framework PHP lain?',
          h('p', {}, 'Bisa. Server memakai PHP 8.3, jadi Laravel, CodeIgniter, dan sejenisnya dapat berjalan (Laravel sudah kami uji). Langkahnya untuk Laravel:'),
          h('ol', { class: 'help-steps' },
            h('li', {}, 'Di komputer Anda siapkan proyek: ', h('span', { class: 'mono' }, 'composer install --no-dev --optimize-autoloader'), ' dan ', h('span', { class: 'mono' }, 'php artisan key:generate'), '. Di file .env set APP_ENV=production, APP_DEBUG=false, SESSION_DRIVER=file, CACHE_STORE=file, QUEUE_CONNECTION=sync. Lalu isi DB_CONNECTION=mariadb, DB_HOST=127.0.0.1, dan DB_DATABASE, DB_USERNAME, DB_PASSWORD dari menu Database.'),
            h('li', {}, 'Kecilkan ukurannya: hapus folder tests dan docs di dalam vendor (di PowerShell: ', h('span', { class: 'mono' }, 'Get-ChildItem vendor -Recurse -Directory -Include tests,Tests,docs | Remove-Item -Recurse -Force'), '), hapus node_modules, lalu jadikan seluruh proyek (termasuk vendor dan .env) satu file .zip. Hasilnya sekitar 30 MB.'),
            h('li', {}, 'Files → Upload file → pilih ZIP → Ekstrak. Isi folder tujuan dengan ', h('span', { class: 'mono' }, 'app'), '.'),
            h('li', {}, 'Di Domain, tambahkan domain/subdomain dan isi folder dokumen ', h('span', { class: 'mono' }, 'app/public'), '. Dengan begitu .env dan vendor tidak bisa dibuka dari web.'),
            h('li', {}, 'Tabel database: buka Web Terminal, masuk ke folder proyek (', h('span', { class: 'mono' }, 'cd public_html/app'), '), lalu jalankan ', h('span', { class: 'mono' }, '/usr/local/lsws/lsphp83/bin/php artisan migrate --force'), '. (Perintah php tanpa path tidak tersedia; selalu pakai path lengkap itu.) Alternatif: migrate di komputer Anda, ekspor .sql, impor lewat phpMyAdmin.')),
          h('p', { class: 'small muted' }, 'Bila muncul error 500: buka file ', h('span', { class: 'mono' }, 'app/storage/logs/laravel.log'), ' lewat Files → Edit (pesan Laravel ada di sana; tombol Log di Domain menampilkan log web server). Penyebab tersering: APP_KEY kosong, atau SESSION_DRIVER/CACHE_STORE masih database padahal tabelnya belum diimpor.'),
          h('p', { class: 'small muted' }, 'Batasan: ZIP maksimal 64 MB dan 40.000 berkas; antrean (queue:work) dan scheduler otomatis belum tersedia; fungsi exec/proc_open dimatikan untuk website demi keamanan. Jangan menjalankan composer install di server (memori terminal dibatasi); lakukan di komputer Anda.')),
        topic('Website saya error (403, 404, 500, atau halaman putih). Apa yang dicek?',
          h('ul', { class: 'help-list' },
            h('li', {}, h('b', {}, '404 Not Found: '), 'file atau alamatnya tidak ada. Pastikan file ada di folder public_html dan namanya sama persis (huruf besar/kecil dibedakan).'),
            h('li', {}, h('b', {}, '403 Forbidden: '), 'biasanya belum ada halaman utama. Letakkan index.html atau index.php di public_html (folder tanpa index tidak ditampilkan).'),
            h('li', {}, h('b', {}, '500 atau halaman putih: '), 'ada kesalahan di kode PHP atau file .htaccess. Buka Kelola → Domain → tombol ', h('b', {}, 'Log'), ' untuk membaca pesan error terakhir. Coba juga ubah nama .htaccess sementara, atau pulihkan file lama dari Tempat sampah. Bila belum teratasi, hubungi kami lewat Chat dan sebutkan alamat serta kapan terjadinya.'),
            h('li', {}, h('b', {}, 'Tidak bisa terhubung ke database: '), 'pakai Host 127.0.0.1, dan pastikan nama, user, serta password sama dengan di menu Database (password bisa diganti di sana).'),
            h('li', {}, h('b', {}, 'Perubahan belum tampil: '), 'tekan Ctrl+F5, karena browser dan Cloudflare menyimpan salinan sementara.'),
            h('li', {}, h('b', {}, 'Semua halaman mati: '), 'cek apakah layanan ditangguhkan karena masa aktif habis (lihat banner di Ringkasan) lalu perpanjang di menu Tagihan.'))),
        topic('Bagaimana memakai phpMyAdmin dan mengimpor database?',
          h('p', {}, 'Kelola → Database → klik tombol phpMyAdmin. Masuk dengan user dan password database yang Anda buat (bukan password panel).'),
          h('p', {}, 'Untuk memasukkan data dari proyek lama: pilih database Anda di kiri, buka tab Impor, pilih berkas .sql, lalu klik Kirim. Berkas SQL yang sangat besar (di atas sekitar 60 MB) sebaiknya diunggah lewat Chat ke admin.')),
        topic('Bagaimana menjaga keamanan akun saya?',
          h('ul', { class: 'help-list' },
            h('li', {}, 'Pakai password yang kuat dan berbeda dengan akun lain. Jangan membagikannya, termasuk ke admin: kami tidak pernah memintanya lewat chat atau WhatsApp.'),
            h('li', {}, 'Bila tersedia tombol Google di halaman masuk, hubungkan akun Google di menu Profil agar bisa masuk dengan satu klik.'),
            h('li', {}, 'Gunakan password database yang berbeda untuk tiap situs, dan ganti bila ada orang lain yang pernah mengetahuinya.'),
            h('li', {}, 'Keluar (logout) bila memakai komputer bersama.'))),
        topic('Apa alamat website saya?',
          h('p', {}, 'Alamat gratis Anda: ', h('b', { class: 'mono' }, `username.${baseDomain()}`), ' (username = yang Anda pilih saat memesan). Aktif setelah pembayaran dikonfirmasi. Subdomain lain bisa ditambah di menu Domain sesuai batas paket.')),
        topic('Bisakah memakai domain sendiri (mis. tokoku.com)?',
          h('p', {}, 'Bisa. Tambahkan domain Anda di menu Alamat Website, lalu klik ', h('b', {}, 'Sambungkan'), ' dan ikuti panduannya: admin menyiapkan dua nameserver Cloudflare, Anda mengganti nameserver di tempat membeli domain, lalu klik ', h('b', {}, 'Cek DNS'), '. Prosesnya setengah manual (admin menyiapkan sisi server), biasanya selesai dalam 1 hari kerja setelah nameserver diganti.'),
          h('p', {}, 'Bila domain Anda dipakai untuk email (mis. info@tokoku.com), beri tahu admin lewat Chat agar record emailnya ikut disalin.')),
        topic('Bagaimana membuat database dan menyambungkannya?',
          h('p', {}, 'Kelola → Database → Buat database. Catat password yang tampil sekali. Lalu di PHP:'),
          h('pre', { class: 'codebox' }, "<?php\n$db = new PDO(\n  'mysql:host=127.0.0.1;dbname=USERNAME_toko;charset=utf8mb4',\n  'USERNAME_toko', 'PASSWORD'\n);"),
          h('p', {}, 'Kelola isinya lewat tombol phpMyAdmin di halaman Database.')),
        topic('Bagaimana cara membayar? Apa arti status tagihan?',
          h('p', {}, 'Buka Tagihan → Bayar, pilih Transfer atau QRIS, bayar sesuai nominal, lalu unggah foto bukti (JPG/PNG/WEBP, maks 2 MB).'),
          h('p', {}, badge('unpaid'), ' belum dibayar · ', badge('verifying'), ' menunggu pemeriksaan admin · ', badge('paid'), ' lunas · ', badge('cancelled'), ' dibatalkan. Bila bukti ditolak, alasannya tampil di tagihan dan Anda bisa mengunggah ulang.')),
        topic('Bagaimana memperpanjang? Bagaimana jika terlambat?',
          h('p', {}, 'Tagihan perpanjangan 1 bulan dibuat otomatis 7 hari sebelum masa aktif habis. Anda juga bisa memilih lama lain lewat tombol Perpanjang di Layanan Saya.'),
          h('p', {}, 'Setelah jatuh tempo ada masa tenggang 3 hari. Lewat itu layanan ', badge('suspended'), ' (website tidak bisa dibuka) tetapi ', h('b', {}, 'data tetap aman'), ' dan aktif kembali setelah pembayaran dikonfirmasi.')),
        topic('Bagaimana upgrade paket?',
          h('p', {}, 'Layanan Saya → Upgrade paket. Biaya hanya selisih harga untuk sisa masa aktif. Paket baru aktif setelah pembayaran dikonfirmasi; masa aktif tidak berubah.')),
        topic('Database atau domain penuh, bagaimana menambah tanpa pindah paket?',
          h('p', {}, 'Layanan Saya → Topping (atau tombol Tambah topping di halaman Database dan Alamat Website saat batas tercapai). Tersedia database tambahan (Rp5.000 per database per bulan), alamat tambahan, yaitu subdomain atau domain yang sudah Anda punya (Rp5.000 per alamat per bulan), dan disk tambahan (Rp3.000 per GB per bulan). Biaya dihitung untuk sisa masa aktif, lalu otomatis ikut tagihan perpanjangan. Batas bertambah setelah pembayaran dikonfirmasi. Topping bisa dikurangi kapan saja selama yang terpakai masih muat, tanpa pengembalian dana. Disk tambahan berlaku untuk kuota akun FTP yang dibuat sesudahnya.')),
        topic('File terhapus tidak sengaja, bisakah dipulihkan?',
          h('p', {}, 'Bisa. Files → Tempat sampah → Pulihkan. File disimpan di sana 30 hari sebelum dihapus permanen.')),
        topic('Saya lupa password.',
          h('p', {}, 'Di halaman masuk pilih "Lupa password?", isi username atau email, lalu masukkan kode 6 digit yang dikirim ke WhatsApp terdaftar (berlaku 10 menit) dan buat password baru. Bila kode tidak datang, nomor WhatsApp di akun mungkin salah: hubungi call center agar admin membantu mengatur ulang.')),
        topic('Bagaimana menghentikan atau menghapus layanan?',
          h('p', {}, 'Hubungi kami lewat WhatsApp. Demi keamanan, penghapusan dilakukan admin setelah identitas Anda diverifikasi dan bersifat permanen.')))),
    h('section', { class: 'card contact' },
      h('div', {}, h('h2', {}, 'Masih butuh bantuan?'), h('p', { class: 'muted' }, 'Tim kami siap membantu Senin–Sabtu, 08.00–21.00 WIB.')),
      h('a', { class: 'btn primary', href: waHelp('Halo Cat-Server, saya butuh bantuan.'), target: '_blank', rel: 'noopener' }, 'Chat WhatsApp 0812-8520-1568')));
}

// ---------------------------------------------------------------- Profil

async function renderProfile() {
  try { const me = await api('GET', '/auth/me'); store.user = { ...store.user, ...me.user }; saveSession(); } catch { /* pakai data tersimpan */ }
  const u = store.user;
  if (hashRoute().params.get('google') === 'linked') { history.replaceState(null, '', `${location.pathname}#profile`); toast('Akun Google berhasil dihubungkan'); }
  const profileForm = h('form', {
    class: 'stack',
    onsubmit: (e) => {
      e.preventDefault();
      busy(profileForm.querySelector('button'), async () => {
        const res = await api('PATCH', '/auth/me', formData(profileForm));
        store.user = { ...store.user, ...res.user }; saveSession(); toast('Profil disimpan'); refresh();
      });
    },
  },
  h('label', {}, 'Nama lengkap', h('input', { name: 'full_name', required: true, minlength: 3, maxlength: 100, value: u.full_name || '' })),
  h('div', { class: 'two' },
    h('label', {}, 'Email', h('input', { name: 'email', type: 'email', required: true, value: u.email || '' })),
    h('label', {}, 'WhatsApp', h('input', { name: 'phone', type: 'tel', required: true, value: u.phone || '', placeholder: '081234567890' }))),
  h('div', { class: 'actions' }, h('button', { class: 'btn primary', type: 'submit' }, 'Simpan profil')));

  const pwForm = h('form', {
    class: 'stack',
    onsubmit: (e) => {
      e.preventDefault();
      busy(pwForm.querySelector('button'), async () => {
        const d = formData(pwForm);
        await api('POST', '/auth/password', { current_password: d.current_password, new_password: d.new_password });
        pwForm.reset(); toast('Password diganti. Sesi lain dikeluarkan.');
      });
    },
  },
  passwordField('current_password', 'current-password', 'Password saat ini'),
  passwordField('new_password', 'new-password', 'Password baru (min 8 karakter)'),
  h('div', { class: 'actions' }, h('button', { class: 'btn primary', type: 'submit' }, 'Ganti password')));
  pwForm.elements.new_password.minLength = 8;

  return h('div', { class: 'narrow-page stack' },
    h('section', { class: 'card' }, h('h2', {}, 'Data diri'), h('p', { class: 'small muted' }, `Username: ${u.username}`), profileForm),
    isAdmin() ? null : await googleCard(),
    u.password_set === false
      ? h('section', { class: 'card' }, h('h2', {}, 'Keamanan'), h('p', { class: 'muted' }, 'Akun ini masuk lewat Google, jadi tidak memakai password panel. Keamanannya mengikuti akun Google Anda.'))
      : h('section', { class: 'card' }, h('h2', {}, 'Keamanan'), pwForm),
    isAdmin() ? await whatsappCard() : null);
}

/** Pelanggan: hubungkan akun dengan Google supaya bisa masuk tanpa mengetik password. */
async function googleCard() {
  let enabled = false;
  try { enabled = (await api('GET', '/auth/providers')).google; } catch { /* abaikan */ }
  const linked = store.user.google_linked;
  if (!enabled && !linked) return null;
  return h('section', { class: 'card' },
    h('div', { class: 'topbar' }, h('h2', {}, 'Akun Google'), h('span', { class: `badge ${linked ? 'ok' : 'off'}` }, linked ? 'Terhubung' : 'Belum terhubung')),
    h('p', { class: 'muted' }, linked ? 'Anda bisa masuk dengan tombol "Masuk dengan Google" di halaman login.'
      : 'Hubungkan akun Google agar bisa masuk dengan satu klik tanpa mengetik password.'),
    linked ? null : h('div', { class: 'actions' }, h('button', { class: 'btn google', onclick: (e) => busy(e.currentTarget, async () => {
      const res = await api('POST', '/auth/google/link'); location.href = res.data.url;
    }) }, googleMark(), 'Hubungkan dengan Google')));
}

/** Admin: status notifikasi chat ke WhatsApp + tombol pesan tes (pengaturan sendiri ada di .env server). */
async function whatsappCard() {
  let st;
  try { st = (await api('GET', '/notifications/whatsapp')).data; } catch { return null; }
  const row = (k, v) => [h('dt', {}, k), h('dd', {}, v)];
  const body = st.enabled
    ? [h('dl', { class: 'kv' },
      row('Gateway', st.provider === 'fonnte' ? 'Fonnte' : 'CallMeBot'),
      row('Nomor admin', h('span', { class: 'mono' }, st.admin_number ?? '—')),
      row('Kabari pelanggan saat dibalas', st.notify_customers ? 'Ya (tanpa isi pesan)' : 'Tidak'),
      row('Cuplikan pesan di WhatsApp', st.include_preview ? 'Ya' : 'Tidak'),
      row('Jeda antar notifikasi', `${st.cooldown_min} menit per percakapan`)),
    h('div', { class: 'actions' }, h('button', { class: 'btn', onclick: (e) => busy(e.currentTarget, async () => {
      await api('POST', '/notifications/whatsapp/test'); toast('Pesan tes terkirim. Periksa WhatsApp Anda.');
    }) }, 'Kirim pesan tes'))]
    : [h('p', { class: 'muted' }, st.requested
      ? 'Pengaturan belum lengkap. Periksa WA_PROVIDER, WA_TOKEN, dan WA_ADMIN_NUMBER di file .env server.'
      : 'Belum aktif. Saat aktif, pesan chat baru dari pelanggan otomatis dikabari ke WhatsApp admin.'),
    h('p', { class: 'small muted' }, 'Panduan: docs/notifikasi-wa.md di repositori (isi WA_NOTIFY=1, WA_PROVIDER, WA_TOKEN, WA_ADMIN_NUMBER di .env, lalu muat ulang halaman ini).')];
  return h('section', { class: 'card' },
    h('div', { class: 'topbar' }, h('h2', {}, 'Notifikasi WhatsApp'), h('span', { class: `badge ${st.enabled ? 'ok' : 'off'}` }, st.enabled ? 'Aktif' : 'Nonaktif')),
    h('div', { class: 'stack' }, ...body));
}

// ---------------------------------------------------------------- Tenant (admin)

async function renderTenants() {
  const customers = (await api('GET', '/customers')).data;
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
  h('label', {}, 'Pemilik (login pelanggan)', h('select', { name: 'owner_id' }, h('option', { value: '' }, '— tanpa pemilik —'),
    customers.map((c) => h('option', { value: c.id }, `${c.full_name || c.username} (${c.username})`)))),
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
  const toggleSuspend = (t) => async (e) => {
    const btn = e.currentTarget;
    const suspended = t.status === 'suspended';
    if (!await confirmDialog({ title: `${suspended ? 'Aktifkan' : 'Tangguhkan'} ${t.slug}?`, confirmText: suspended ? 'Aktifkan' : 'Tangguhkan', danger: !suspended,
      message: suspended ? 'Website, Web Terminal, dan FTP aktif kembali.' : 'Website tidak bisa dibuka, login terminal dan FTP ditutup. Data tetap aman.' })) return;
    busy(btn, async () => { await api('POST', `/tenants/${t.id}/${suspended ? 'unsuspend' : 'suspend'}`); toast(`${t.slug} ${suspended ? 'diaktifkan' : 'ditangguhkan'}`); refresh(); });
  };
  const toggleInternal = (t) => async (e) => {
    const btn = e.currentTarget;
    const to = !t.internal;
    if (!await confirmDialog({ title: to ? `Tandai ${t.slug} sebagai internal/demo?` : `Jadikan ${t.slug} akun pelanggan?`, confirmText: to ? 'Tandai internal' : 'Jadikan pelanggan',
      message: to ? 'Akun ini tetap berjalan normal, tetapi tidak dihitung dalam Pendapatan bulanan dan ringkasan Langganan di Dashboard.'
        : 'Akun ini akan dihitung lagi dalam Pendapatan bulanan dan ringkasan Langganan di Dashboard.' })) return;
    busy(btn, async () => { await api('PATCH', `/tenants/${t.id}`, { internal: to }); toast(to ? `${t.slug} ditandai internal` : `${t.slug} dihitung sebagai pelanggan`); refresh(); });
  };
  const resetPw = (t) => async (e) => {
    const btn = e.currentTarget;
    const pw = await promptDialog({ title: 'Password baru Web Terminal', confirmText: 'Simpan password',
      message: `Password Linux (login Web Terminal) milik ${t.slug} diganti. Password lama tidak berlaku lagi. Login CatPanel tidak berubah. Kosongkan agar dibuat acak.`,
      input: { label: 'Password (opsional)', type: 'password', minlength: 8, optional: true, placeholder: 'kosong = dibuat acak' } });
    if (pw === null) return;
    busy(btn, async () => {
      const r = (await api('POST', `/tenants/${t.id}/reset-password`, pw ? { password: pw } : {})).data;
      if (r.password) showSecret('Password Linux baru', [['Username', r.slug], ['Password', r.password]]);
      else toast('Password Linux disimpan');
    });
  };

  return h('div', { class: 'stack' },
    h('section', { class: 'card' }, h('h2', {}, 'Buat akun hosting baru'), form,
      h('p', { class: 'small muted' }, 'Akun baru otomatis mendapat folder website, login Web Terminal, dan batas sesuai paket. Password tampil sekali setelah akun dibuat.')),
    h('section', { class: 'card flush' },
      table(['Akun', 'Pemilik', 'Paket', 'Masa aktif', 'Domain', 'DB', 'FTP', 'Status', 'Aksi'], store.tenants.map((t) => [
        h('div', {}, h('b', {}, t.name), t.internal || t.plan === 'utama' ? ' ' : null, t.internal || t.plan === 'utama' ? h('span', { class: 'badge off', title: 'Tidak dihitung sebagai pendapatan atau langganan pelanggan' }, 'Internal') : null, h('div', { class: 'mono muted' }, t.slug)),
        t.owner_name || '—', planLabel(t.plan), t.expires_at ? fmtDay(t.expires_at) : 'Tanpa batas',
        `${t.used_domains}/${t.max_domains}`, `${t.used_databases}/${t.max_databases}`, `${t.used_ftp}/${t.max_ftp}`, badge(t.status),
        h('div', { class: 'actions' },
          h('button', { class: 'btn sm', onclick: () => renameService(t) }, 'Ubah nama'),
          h('button', { class: 'btn sm', onclick: changePlan(t) }, 'Ganti paket'),
          t.plan === 'utama' ? null : h('button', { class: 'btn sm', onclick: toggleInternal(t), title: 'Internal/demo tidak dihitung sebagai pendapatan' }, t.internal ? 'Jadikan pelanggan' : 'Tandai internal'),
          h('button', { class: 'btn sm', onclick: resetPw(t) }, 'Reset password'),
          h('button', { class: 'btn sm', onclick: toggleSuspend(t) }, t.status === 'suspended' ? 'Aktifkan' : 'Tangguhkan'),
          h('button', { class: 'btn sm danger', onclick: del(t) }, 'Hapus'))]), 'Belum ada akun hosting.')),
    h('section', { class: 'card' }, h('h2', {}, 'Daftar paket'),
      table(['Paket', 'Harga', 'Disk', 'Domain', 'Database', 'FTP'], store.plans.map((p) => [
        h('b', {}, p.label), rupiah(p.price_month), fmtBytes(p.disk_mb * 1048576), p.max_domains, p.max_databases, p.max_ftp]))));
}

// ---------------------------------------------------------------- Files

/** Tempat sampah: file yang dihapus dari Files bisa dipulihkan sampai masa simpan habis. */
async function renderTrash() {
  const tid = store.tenantId;
  const { entries, retention_days: days } = (await api('GET', `/tenants/${tid}/trash`)).data;
  const rows = entries.map((e) => [
    h('span', { class: 'file-name' }, icon(e.type === 'dir' ? 'folder' : 'file', e.type === 'dir' ? 'ico folder' : 'ico'), e.type === 'dir' ? `${e.name}/` : e.name),
    h('span', { class: 'mono' }, `public_html/${e.original_path}`),
    e.type === 'dir' ? 'folder' : fmtBytes(e.size), fmtDate(e.deleted_at),
    h('div', { class: 'actions' },
      h('button', { class: 'btn sm', onclick: (ev) => busy(ev.currentTarget, async () => {
        const res = await api('POST', `/tenants/${tid}/trash/${e.id}/restore`);
        toast(`Dipulihkan ke public_html/${res.data.path}`); refresh();
      }) }, 'Pulihkan'),
      h('button', { class: 'btn sm danger', onclick: async (ev) => {
        const btn = ev.currentTarget;
        if (!await confirmDialog({ title: 'Hapus permanen?', danger: true, confirmText: 'Hapus permanen',
          message: `"${e.name}" dihapus selamanya dan tidak bisa dipulihkan.` })) return;
        busy(btn, async () => { await api('DELETE', `/tenants/${tid}/trash/${e.id}`); toast(`${e.name} dihapus permanen`); refresh(); });
      } }, 'Hapus permanen')),
  ]);
  return h('section', { class: 'card flush' },
    h('div', { class: 'toolbar' },
      h('div', { class: 'topbar' }, h('h2', {}, 'Tempat sampah'),
        h('div', { class: 'actions' },
          h('button', { class: 'btn', onclick: () => { store.filesView = 'files'; refresh(); } }, '← Kembali ke Files'),
          h('button', { class: 'btn danger', disabled: !entries.length, onclick: async (ev) => {
            const btn = ev.currentTarget;
            if (!await confirmDialog({ title: 'Kosongkan tempat sampah?', danger: true, confirmText: 'Kosongkan',
              message: `${entries.length} item dihapus permanen dan tidak bisa dipulihkan.` })) return;
            busy(btn, async () => { await api('DELETE', `/tenants/${tid}/trash`); toast('Tempat sampah dikosongkan'); refresh(); });
          } }, 'Kosongkan')))),
    table(['Nama', 'Lokasi asal', 'Ukuran', 'Dihapus', 'Aksi'], rows, 'Tempat sampah kosong.'),
    h('p', { class: 'note' }, `File yang dihapus dari Files disimpan di sini ${days} hari, lalu dihapus permanen otomatis. Folder ini tidak bisa dibuka lewat website.`));
}

const FILE_KIND = { html: 'html', htm: 'html', php: 'php', css: 'css', js: 'js', json: 'js', png: 'img', jpg: 'img', jpeg: 'img', gif: 'img', webp: 'img', svg: 'img', ico: 'img', zip: 'zip', gz: 'zip', rar: 'zip', sql: 'sql', txt: 'txt', md: 'txt' };
const fileKind = (name) => FILE_KIND[(name.split('.').pop() || '').toLowerCase()] || 'other';
const escHtml = (t) => String(t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** Ekstrak file ZIP di public_html; bila ada file yang bentrok, tanya dulu sebelum menimpa. */
async function extractZip(zipPath, tid) {
  const dir = zipPath.includes('/') ? zipPath.slice(0, zipPath.lastIndexOf('/')) : '';
  const name = await promptDialog({
    title: `Ekstrak ${zipPath.split('/').pop()}`, confirmText: 'Ekstrak',
    message: 'Isi ZIP dikeluarkan ke folder website. Bila ZIP dibungkus satu folder (mis. "proyek/"), folder pembungkusnya dibuang otomatis. File ZIP dipindah ke Tempat sampah setelah selesai agar tidak bisa diunduh orang lain.',
    input: { label: 'Ekstrak ke folder (kosongkan = folder ini)', placeholder: 'mis. blog', optional: true },
  });
  if (name === null) return;
  const folder = name ? (dir ? `${dir}/${name.replace(/^\/+|\/+$/g, '')}` : name.replace(/^\/+|\/+$/g, '')) : '';
  const send = (overwrite) => api('POST', `/tenants/${tid}/files/extract`, { path: zipPath, folder, delete_zip: true, ...(overwrite ? { overwrite: true } : {}) });
  let res;
  try { res = await send(false); } catch (e) {
    if (e.code !== 'EXTRACT_CONFLICT') { toast(e.message, 'fail'); return; }
    const sample = (e.details?.examples ?? []).join(', ');
    if (!await confirmDialog({ title: 'Timpa file yang sudah ada?', confirmText: 'Timpa & ekstrak',
      message: `${e.details?.count ?? 'Beberapa'} file di tujuan sudah ada${sample ? ` (mis. ${sample})` : ''}. Isinya akan diganti dengan file dari ZIP.` })) return;
    try { res = await send(true); } catch (e2) { toast(e2.message, 'fail'); return; }
  }
  const d = res.data;
  toast(`${d.files} file diekstrak${d.overwritten ? ` (${d.overwritten} ditimpa)` : ''}.${d.stripped ? ` Folder pembungkus "${d.stripped}" dibuang.` : ''}`);
  if (d.skipped.length) toast(`Dilewati ${d.skipped.length}: ${d.skipped.slice(0, 3).join(', ')}${d.skipped.length > 3 ? ', …' : ''}`, 'fail');
  refresh();
}

/** Unggah beberapa file; bila nama sudah ada, tanya dulu sebelum menimpa. */
async function uploadFiles(files, dir, tid) {
  let done = 0;
  for (const file of files) {
    const send = (overwrite) => {
      const fd = new FormData(); fd.append('path', dir); fd.append('file', file); if (overwrite) fd.append('overwrite', '1');
      return api('POST', `/tenants/${tid}/files/upload`, fd);
    };
    try { await send(false); done++; } catch (e) {
      if (e.code !== 'FILE_EXISTS') { toast(`${file.name}: ${e.message}`, 'fail'); continue; }
      if (!await confirmDialog({ title: `Timpa ${file.name}?`, confirmText: 'Timpa',
        message: 'File dengan nama ini sudah ada. Isinya akan diganti dengan file yang baru dipilih.' })) continue;
      try { await send(true); done++; } catch (e2) { toast(`${file.name}: ${e2.message}`, 'fail'); }
    }
  }
  if (done) toast(done === 1 ? 'File diunggah' : `${done} file diunggah`);
  refresh();
  // Satu file ZIP baru diunggah: tawarkan langsung diekstrak.
  if (files.length === 1 && done === 1 && /\.zip$/i.test(files[0].name)
    && await confirmDialog({ title: 'Ekstrak ZIP sekarang?', confirmText: 'Ya, ekstrak',
      message: `${files[0].name} sudah diunggah. Ekstrak isinya ke folder website?` })) {
    await extractZip(dir ? `${dir}/${files[0].name}` : files[0].name, tid);
  }
}

/** File yang wajar diedit sebagai teks di panel (maks 1 MB). */
const EDIT_EXT = new Set(['html', 'htm', 'php', 'css', 'js', 'json', 'txt', 'md', 'xml', 'svg', 'sql', 'csv', 'ini', 'yml', 'yaml', 'env', 'log', 'htaccess', 'conf', 'py', 'ts', 'vue', 'map']);
const isEditable = (f) => f.type === 'file' && f.size <= 1048576 && (f.name.startsWith('.') || EDIT_EXT.has((f.name.split('.').pop() || '').toLowerCase()));

/** Editor teks sederhana (tanpa pustaka luar): Ctrl+S menyimpan, Tab = dua spasi, peringatan bila ada perubahan belum disimpan. */
async function openEditor({ tid, path, create = false }) {
  let version = null; let content = '';
  if (!create) {
    try { const r = (await api('GET', `/tenants/${tid}/files/content?path=${encodeURIComponent(path)}`)).data; content = r.content; version = r.version; }
    catch (e) { toast(e.message, 'fail'); return; }
  }
  const prev = document.activeElement;
  const area = h('textarea', { class: 'code-editor', spellcheck: 'false', autocapitalize: 'none', wrap: 'off', 'aria-label': `Isi ${path}` });
  area.value = content;
  let saved = content; let isNew = create;
  const status = h('span', { class: 'small muted' }, isNew ? 'File baru, belum disimpan' : 'Tersimpan');
  const size = h('span', { class: 'small muted' });
  const refreshInfo = () => {
    const dirty = area.value !== saved;
    status.textContent = dirty ? '● Belum disimpan' : (isNew ? 'File baru, belum disimpan' : 'Tersimpan');
    status.classList.toggle('dirty', dirty);
    size.textContent = `${fmtBytes(new Blob([area.value]).size)} · ${area.value.split('\n').length} baris`;
  };
  const save = async () => {
    const r = await api('PUT', `/tenants/${tid}/files/content`, { path, content: area.value, version, create: isNew });
    version = r.data.version; saved = area.value; isNew = false; refreshInfo(); toast(`${path.split('/').pop()} disimpan`);
  };
  const saveBtn = h('button', { class: 'btn primary', type: 'button', onclick: (e) => busy(e.currentTarget, save).catch?.(() => {}) }, 'Simpan');
  const close = async () => {
    if (area.value !== saved && !await confirmDialog({ title: 'Tutup tanpa menyimpan?', danger: true, confirmText: 'Tutup tanpa menyimpan', message: 'Perubahan yang belum disimpan akan hilang.' })) return;
    bg.remove(); document.removeEventListener('keydown', onKey); prev?.focus?.(); refresh();
  };
  const onKey = (e) => { if (e.key === 'Escape' && document.querySelectorAll('.modal-bg').length === 1) close(); };
  area.addEventListener('input', refreshInfo);
  area.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); saveBtn.click(); return; }
    if (e.key === 'Tab' && !e.shiftKey && !e.ctrlKey && !e.altKey) { e.preventDefault(); area.setRangeText('  ', area.selectionStart, area.selectionEnd, 'end'); refreshInfo(); }
  });
  const bg = h('div', { class: 'modal-bg' },
    h('div', { class: 'modal editor', role: 'dialog', 'aria-modal': 'true', 'aria-label': `Edit ${path}` },
      h('div', { class: 'editor-head' }, h('div', {}, h('b', { class: 'mono' }, path), h('div', {}, status, ' · ', size)),
        h('div', { class: 'actions' }, saveBtn, h('button', { class: 'btn', type: 'button', onclick: close }, 'Tutup'))),
      area,
      h('div', { class: 'small muted' }, 'Ctrl+S menyimpan · Tab menyisipkan dua spasi · maksimal 1 MB, hanya file teks.')));
  document.body.append(bg); document.addEventListener('keydown', onKey);
  refreshInfo(); area.focus();
}

async function renderFiles() {
  if (store.filesView === 'trash') return renderTrash();
  const tid = store.tenantId;
  const path = store.filePath;
  const t = currentTenant();
  let listing;
  let trashCount = null;
  let siteDomain = null;
  try {
    [listing, trashCount, siteDomain] = await Promise.all([
      api('GET', `/tenants/${tid}/files?path=${encodeURIComponent(path)}`).then((r) => r.data),
      api('GET', `/tenants/${tid}/trash`).then((r) => r.data.entries.length).catch(() => null),
      api('GET', `/tenants/${tid}/domains`).then((r) => r.data[0]?.name ?? null).catch(() => null),
    ]);
  } catch (e) {
    if (e.code === 'FILE_NOT_FOUND' && path) { store.filePath = ''; return renderFiles(); }
    throw e;
  }
  const go = (p) => () => { store.filePath = p; refresh(); };
  const parts = path ? path.split('/') : [];
  const hasIndex = listing.entries.some((f) => ['index.html', 'index.php'].includes(f.name));

  const pathbar = h('nav', { class: 'pathbar', 'aria-label': 'Lokasi folder' },
    h('button', { class: 'crumb root', onclick: go('') }, icon('files', 'ico'), 'Website', h('small', {}, 'public_html')),
    parts.map((p, i) => [h('span', { class: 'sep', 'aria-hidden': 'true' }, '›'), h('button', { class: 'crumb', onclick: go(parts.slice(0, i + 1).join('/')) }, p)]));

  const picker = h('input', { type: 'file', multiple: true, hidden: true, onchange: () => uploadFiles(Array.from(picker.files), path, tid) });
  const makeSample = async (e) => {
    const html = `<!doctype html>\n<html lang="id">\n<head>\n  <meta charset="utf-8">\n  <meta name="viewport" content="width=device-width, initial-scale=1">\n  <title>${escHtml(t?.name ?? 'Website saya')}</title>\n  <style>body{font-family:system-ui,sans-serif;max-width:640px;margin:15vh auto;padding:0 20px;text-align:center}h1{margin-bottom:.2em}p{color:#555}</style>\n</head>\n<body>\n  <h1>Halo dari ${escHtml(t?.name ?? 'website saya')}!</h1>\n  <p>Website ini berjalan di Cat-Server Hosting. Ganti isi file index.html lewat menu Files.</p>\n</body>\n</html>\n`;
    busy(e.currentTarget, () => uploadFiles([new File([html], 'index.html', { type: 'text/html' })], '', tid));
  };

  const showPerm = isAdmin();
  const rows = listing.entries.map((f) => [
    f.type === 'dir'
      ? h('button', { class: 'btn link file-name', onclick: go(f.path) }, icon('folder', 'ico folder'), f.name)
      : h('span', { class: 'file-name' }, icon('file', `ico ft-${fileKind(f.name)}`), f.name),
    f.type === 'dir' ? 'folder' : fmtBytes(f.size), fmtDate(f.modified),
    ...(showPerm ? [h('span', { class: 'mono' }, f.permissions)] : []),
    h('div', { class: 'actions' },
      f.type === 'file' && /\.zip$/i.test(f.name) ? h('button', { class: 'btn sm primary', onclick: () => extractZip(f.path, tid) }, 'Ekstrak') : null,
      isEditable(f) ? h('button', { class: 'btn sm', onclick: () => openEditor({ tid, path: f.path }) }, 'Edit') : null,
      f.type === 'file' ? h('button', { class: 'btn sm', onclick: (e) => busy(e.currentTarget, () => downloadFile(f.path)) }, 'Unduh') : null,
      h('button', { class: 'btn sm', onclick: async (e) => {
        const btn = e.currentTarget;
        const name = await promptDialog({ title: 'Ganti nama', confirmText: 'Simpan', input: { label: 'Nama baru', value: f.name } });
        if (!name || name === f.name) return;
        busy(btn, async () => { await api('POST', `/tenants/${tid}/files/rename`, { path: f.path, new_name: name }); toast('Nama diganti'); refresh(); });
      } }, 'Ganti nama'),
      h('button', { class: 'btn sm danger', onclick: async (e) => {
        const btn = e.currentTarget;
        if (!await confirmDialog({ title: `Hapus ${f.type === 'dir' ? 'folder' : 'file'}?`, danger: true, confirmText: 'Hapus',
          message: `"${f.name}"${f.type === 'dir' ? ' beserta seluruh isinya' : ''} dipindahkan ke Tempat sampah dan bisa dipulihkan.` })) return;
        busy(btn, async () => { await api('DELETE', `/tenants/${tid}/files?path=${encodeURIComponent(f.path)}`); toast(`${f.name} dipindahkan ke Tempat sampah`); refresh(); });
      } }, 'Hapus')),
  ]);
  if (path) rows.unshift([h('button', { class: 'btn link file-name', onclick: go(parts.slice(0, -1).join('/')) }, icon('back', 'ico'), 'Naik satu folder'), '', '', ...(showPerm ? [''] : []), '']);

  const card = h('section', { class: 'card flush files-card' },
    h('div', { class: 'toolbar' },
      h('div', { class: 'topbar' }, pathbar,
        h('div', { class: 'actions' },
          siteDomain ? h('a', { class: 'btn', href: `https://${siteDomain}`, target: '_blank', rel: 'noopener' }, 'Buka website ↗') : null,
          h('button', { class: 'btn', onclick: async (e) => {
            const btn = e.currentTarget;
            const name = await promptDialog({ title: 'Folder baru', confirmText: 'Buat folder', input: { label: 'Nama folder', placeholder: 'mis. gambar' } });
            if (!name) return;
            busy(btn, async () => { await api('POST', `/tenants/${tid}/files/mkdir`, { path, name }); toast('Folder dibuat'); refresh(); });
          } }, 'Folder baru'),
          h('button', { class: 'btn', onclick: async () => {
            const name = await promptDialog({ title: 'File baru', confirmText: 'Buat dan edit', input: { label: 'Nama file', placeholder: 'mis. index.php atau style.css' } });
            if (name) openEditor({ tid, path: path ? `${path}/${name}` : name, create: true });
          } }, 'File baru'),
          h('button', { class: 'btn', title: 'Unduh seluruh isi public_html sebagai satu berkas ZIP', onclick: (e) => busy(e.currentTarget, () => downloadWithAuth(`/tenants/${tid}/files/backup`, `${currentTenant()?.slug ?? 'website'}-website-${new Date().toISOString().slice(0, 10)}.zip`)) }, 'Unduh cadangan'),
          h('button', { class: 'btn', onclick: () => { store.filesView = 'trash'; refresh(); } }, trashCount ? `Tempat sampah (${trashCount})` : 'Tempat sampah'),
          h('button', { class: 'btn primary', onclick: () => picker.click() }, 'Upload file'), picker))),
    listing.entries.length === 0 && !path
      ? h('div', { class: 'drop-empty' }, icon('files', 'ico big'), h('h3', {}, 'Website Anda masih kosong'),
        h('p', {}, 'Seret file ke sini, atau klik Upload file. Punya banyak file? Unggah satu file .zip lalu klik Ekstrak. Letakkan index.html atau index.php sebagai halaman utama.'),
        h('div', { class: 'actions' }, h('button', { class: 'btn primary', onclick: () => picker.click() }, 'Upload file'), h('button', { class: 'btn', onclick: makeSample }, 'Buat halaman contoh')))
      : (rows.length ? table(['Nama', 'Ukuran', 'Diubah', ...(showPerm ? ['Izin'] : []), 'Aksi'], rows, '')
        : h('div', { class: 'drop-empty small' }, h('p', {}, 'Folder ini kosong. Seret file ke sini atau klik Upload file.'))),
    h('p', { class: 'note' }, 'Anda hanya dapat mengelola file di dalam folder website (public_html) akun ini. Tip: seret file dari komputer ke kotak ini untuk mengunggah.'));

  // seret & lepas
  let depth = 0;
  card.addEventListener('dragenter', (e) => { e.preventDefault(); depth++; card.classList.add('drag'); });
  card.addEventListener('dragover', (e) => e.preventDefault());
  card.addEventListener('dragleave', () => { depth = Math.max(0, depth - 1); if (!depth) card.classList.remove('drag'); });
  card.addEventListener('drop', (e) => {
    e.preventDefault(); depth = 0; card.classList.remove('drag');
    const files = Array.from(e.dataTransfer?.files ?? []).filter((f) => f.size > 0 || f.type);
    if (files.length) uploadFiles(files, path, tid); else toast('Folder tidak bisa diseret; unggah file satu per satu.', 'fail');
  });

  return h('div', { class: 'stack' },
    hint('Website Anda dibuka dari folder ', h('b', { class: 'mono' }, 'public_html'),
      '. Halaman utamanya ', h('span', { class: 'mono' }, 'index.php'), ' atau ', h('span', { class: 'mono' }, 'index.html'),
      ' (bila keduanya ada, index.php dibuka lebih dulu). File yang dihapus masuk Tempat sampah dan bisa dipulihkan. ',
      h('b', {}, 'Punya banyak file? '), 'Jadikan satu file .zip, unggah, lalu klik Ekstrak (maks. 64 MB per unggahan).'),
    !hasIndex && !path && listing.entries.length ? banner('warn', 'Belum ada halaman utama (index.html atau index.php), jadi website Anda belum menampilkan apa pun.', { label: 'Buat halaman contoh', onclick: makeSample }) : null,
    card);
}

// ---------------------------------------------------------------- Domain

const DNS_STATE = { internal: ['ok', 'Otomatis'], live: ['ok', 'Tersambung'], ns_ok: ['info', 'Menunggu admin'], waiting: ['pend', 'Menunggu nameserver'], not_found: ['fail', 'Domain tidak ditemukan'] };
const isOwnDomain = (name) => name !== baseDomain() && !name.endsWith(`.${baseDomain()}`);

/** Catatan (log) web server untuk satu domain: error atau access, baris terakhir. */
function showSiteLog(d, tenant) {
  const type = h('select', { 'aria-label': 'Jenis log' }, h('option', { value: 'error' }, 'Log error'), h('option', { value: 'access' }, 'Log akses'));
  const lines = h('select', { 'aria-label': 'Jumlah baris' }, [100, 200, 500].map((n) => h('option', { value: n, selected: n === 200 }, `${n} baris terakhir`)));
  const box = h('pre', { class: 'codebox site-log', tabindex: '0', 'aria-label': 'Isi log' }, 'Memuat…');
  const load = async (e) => {
    box.textContent = 'Memuat…';
    try {
      const r = (await api('GET', `/tenants/${tenant.id}/domains/${d.id}/log?type=${type.value}&lines=${lines.value}`)).data;
      box.textContent = r.content.trim() === '' ? '(kosong)' : r.content;
      box.scrollTop = box.scrollHeight;
    } catch (err) { box.textContent = err.message; }
  };
  type.addEventListener('change', load); lines.addEventListener('change', load);
  const m = openModal(`Log ${d.name}`, h('div', { class: 'stack' },
    h('p', { class: 'small muted' }, 'Log error berisi pesan kesalahan PHP dan web server (berguna saat muncul error 500). Log akses berisi daftar permintaan ke website.'),
    h('div', { class: 'toolbar-inline' }, type, lines,
      h('button', { class: 'btn sm', type: 'button', onclick: (e) => busy(e.currentTarget, load) }, 'Segarkan'),
      h('button', { class: 'btn sm', type: 'button', onclick: () => copyText(box.textContent) }, 'Salin')),
    box), { wide: true });
  load();
  return m;
}

/** Panduan menyambungkan domain milik sendiri + pemeriksa DNS. */
function showDomainGuide(d, tenant) {
  const close = () => bg.remove();
  const result = h('div', { class: 'dns-result', role: 'status', 'aria-live': 'polite' }, h('span', { class: 'muted small' }, 'Klik "Cek DNS" untuk melihat status terbaru.'));
  const check = async (e) => {
    try {
      const r = (await api('GET', `/tenants/${tenant.id}/domains/${d.id}/check`)).data;
      const [kind, label] = DNS_STATE[r.state] || ['off', r.state];
      result.replaceChildren(...[h('div', {}, h('span', { class: `badge ${kind}` }, label)),
        h('p', {}, r.message),
        r.nameservers.length ? h('p', { class: 'small muted' }, 'Nameserver terdeteksi: ', h('span', { class: 'mono' }, r.nameservers.join(', '))) : null,
        r.addresses.length ? h('p', { class: 'small muted' }, 'Mengarah ke: ', h('span', { class: 'mono' }, r.addresses.slice(0, 3).join(', '))) : null,
        h('p', { class: 'small muted' }, `Dicek ${fmtDate(r.checked_at)}`)].filter(Boolean));
    } catch (err) { result.replaceChildren(h('div', { class: 'alert' }, err.message)); }
  };
  const ask = async (e) => {
    const text = `Halo admin, mohon bantu sambungkan domain ${d.name} ke layanan ${tenant.slug}. Domainnya sudah saya tambahkan di menu Domain. Mohon kirimkan nameserver Cloudflare-nya.`;
    try { await api('POST', '/chat/messages', { body: text }); toast('Permintaan terkirim ke admin lewat Chat'); close(); location.hash = 'chat'; }
    catch (err) { toast(err.message, 'fail'); }
  };
  const step = (n, title, ...body) => h('li', {}, h('span', { class: 'step-no' }, String(n)), h('div', {}, h('b', {}, title), ...body));
  const bg = h('div', { class: 'modal-bg', onclick: (e) => { if (e.target === bg) close(); } },
    h('div', { class: 'modal wide', role: 'dialog', 'aria-modal': 'true', 'aria-label': `Sambungkan ${d.name}` },
      h('h2', {}, `Sambungkan ${d.name}`),
      h('p', { class: 'dialog-msg' }, 'Domain milik sendiri tersambung lewat Cloudflare Cat-Server. Domain tetap milik Anda dan nameserver bisa dikembalikan kapan saja.'),
      h('ol', { class: 'steps guide' },
        step(1, 'Minta admin menyiapkan', h('span', { class: 'small muted' }, 'Admin menambahkan domain Anda di Cloudflare dan mengirim dua nameserver lewat Chat. Ingin tokoku.com dan www.tokoku.com sama-sama aktif? Tambahkan keduanya sebagai dua entri domain.'),
          isAdmin() ? null : h('div', {}, h('button', { class: 'btn sm primary', type: 'button', onclick: (e) => busy(e.currentTarget, () => ask(e)) }, 'Kirim permintaan ke admin'))),
        step(2, 'Ganti nameserver', h('span', { class: 'small muted' }, 'Masuk ke tempat Anda membeli domain (registrar), buka pengaturan Nameserver/DNS, ganti dengan dua nameserver dari admin, lalu simpan.')),
        step(3, 'Tunggu, lalu cek', h('span', { class: 'small muted' }, 'Perubahan nameserver butuh beberapa menit sampai beberapa jam. Klik Cek DNS di bawah untuk melihat statusnya.')),
        step(4, 'Website aktif', h('span', { class: 'small muted' }, 'Setelah status "Tersambung", website dibuka lewat HTTPS di domain Anda.'))),
      h('div', { class: 'alert-soft' }, 'Punya email di domain ini (mis. info@' + d.name.replace(/^www\./, '') + ')? Beri tahu admin lewat Chat sebelum mengganti nameserver agar record emailnya ikut disalin.'),
      h('div', { class: 'dns-box' }, result),
      h('div', { class: 'actions end' },
        h('button', { class: 'btn', type: 'button', onclick: close }, 'Tutup'),
        h('button', { class: 'btn primary', type: 'button', onclick: (e) => busy(e.currentTarget, () => check(e)) }, 'Cek DNS'))));
  document.body.append(bg);
}

async function renderDomains() {
  const tid = store.tenantId;
  const list = (await api('GET', `/tenants/${tid}/domains`)).data;
  const form = h('form', {
    class: 'inline',
    onsubmit: async (e) => {
      e.preventDefault();
      const dom = String(form.elements.domain.value).trim().toLowerCase(); const base = baseDomain();
      if (dom !== base && !dom.endsWith(`.${base}`)
        && !await confirmDialog({ title: 'Domain di luar cat-server.my.id', confirmText: 'Tetap tambahkan',
          message: `Domain ${dom} memakai DNS di luar Cat-Server, jadi belum langsung bisa dibuka. Website tetap disiapkan di server. Setelah ditambahkan, ikuti panduan Sambungkan (ganti nameserver ke Cloudflare Cat-Server) agar domain bisa dibuka.` })) return;
      busy(form.querySelector('button'), async () => {
        const res = await api('POST', `/tenants/${tid}/domains`, formData(form));
        toast(`Domain ${res.data.name} aktif. DNS: ${res.dns.message}`, res.dns.status === 'created' ? 'ok' : undefined);
        refresh();
        if (isOwnDomain(res.data.name)) showDomainGuide(res.data, currentTenant());
      });
    },
  },
  h('label', {}, 'Nama domain', h('input', { name: 'domain', required: true, placeholder: 'budi.domainanda.my.id' })),
  h('label', {}, 'Folder di public_html (opsional)', h('input', { name: 'document_root', placeholder: 'kosong = public_html, atau mis. blog' })),
  h('button', { class: 'btn primary', type: 'submit' }, 'Tambah domain'));

  const tn = currentTenant();
  const full = !isAdmin() && tn && tn.status === 'active' && tn.plan !== 'utama' && tn.expires_at && list.length >= (tn.max_domains ?? Infinity);
  return h('div', { class: 'stack' },
    full ? banner('info', `Batas alamat website tercapai (${list.length} dari ${tn.max_domains}). Butuh lebih banyak? Tambah topping alamat, ${idr(5000)} per domain per bulan.`,
      { label: 'Tambah topping', onclick: () => startAddons(tn, 'domain') }) : null,
    hint('Setiap layanan mendapat alamat gratis ', h('b', { class: 'mono' }, `${currentTenant()?.slug ?? 'namaanda'}.${baseDomain()}`),
      ' (aktif otomatis setelah pembayaran dikonfirmasi). Gunakan menu ini untuk menambah ', h('b', {}, 'subdomain lain'),
      ` seperti toko.${baseDomain()} sesuai batas paket. Kami `, h('b', {}, 'tidak menjual domain'), '. Bila Anda sudah punya domain (dibeli di tempat lain, mis. tokoku.com), tambahkan di sini lalu klik ', h('b', {}, 'Sambungkan'), ' untuk panduan lengkapnya.'),
    h('section', { class: 'card' }, form),
    phpVersionCard(currentTenant()),
    h('section', { class: 'card flush' },
      table(['Domain', 'Document root', 'DNS otomatis', 'Ditambahkan', 'Aksi'], list.map((d) => [
        h('div', {}, h('a', { href: `http://${d.name}`, target: '_blank', rel: 'noopener', class: 'mono' }, d.name),
          isOwnDomain(d.name) ? h('div', {}, h('span', { class: 'badge info' }, 'Domain sendiri')) : null),
        h('span', { class: 'mono' }, `public_html${d.document_root ? `/${d.document_root}` : ''}`),
        d.dns_auto ? badge('auto') : h('span', { class: 'badge off' }, 'manual'), fmtDate(d.created_at),
        h('div', { class: 'actions' },
        isOwnDomain(d.name) ? h('button', { class: 'btn sm primary', onclick: () => showDomainGuide(d, currentTenant()) }, 'Sambungkan') : null,
        h('button', { class: 'btn sm', onclick: () => showSiteLog(d, currentTenant()) }, 'Log'),
        h('button', { class: 'btn sm danger', onclick: async (e) => {
          const btn = e.currentTarget;
          if (!await confirmDialog({ title: `Hapus domain ${d.name}?`, danger: true, confirmText: 'Hapus domain',
            message: 'Website di alamat ini berhenti bisa diakses. File di folder website tidak ikut terhapus.' })) return;
          busy(btn, async () => { await api('DELETE', `/tenants/${tid}/domains/${d.id}`); toast('Domain dihapus'); refresh(); });
        } }, 'Hapus'))]), 'Belum ada domain.'),
      h('p', { class: 'note' }, 'Domain baru langsung aktif lewat HTTPS. Bila ada yang gagal, perubahan dibatalkan otomatis.')));
}

// ---------------------------------------------------------------- Laporan (grafik SVG murni, tanpa pustaka)

const SVG_NS = 'http://www.w3.org/2000/svg';
function sv(tag, attrs = {}, ...children) {
  const el = document.createElementNS(SVG_NS, tag);
  for (const [k, v] of Object.entries(attrs)) if (v !== null && v !== undefined && v !== false) el.setAttribute(k, String(v));
  for (const c of children.flat(Infinity)) if (c !== null && c !== undefined && c !== false) el.append(c instanceof Node ? c : document.createTextNode(String(c)));
  return el;
}
const niceMax = (v) => { if (v <= 0) return 1; const p = 10 ** Math.floor(Math.log10(v)); const n = v / p; return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * p; };
const shortIdr = (n) => (n >= 1e6 ? `${+(n / 1e6).toFixed(1)} jt` : n >= 1e3 ? `${Math.round(n / 1e3)} rb` : String(Math.round(n)));
const monthShort = (key) => new Date(`${key}-01T00:00:00`).toLocaleDateString('id-ID', { month: 'short', year: '2-digit' });
const dayShort = (key) => new Date(`${key}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' });

/** Kerangka sumbu: garis kisi + angka sumbu-Y. */
function chartFrame(maxVal, fmtTick, { width = 640, height = 250, left = 50, right = 10, top = 10, bottom = 28 } = {}) {
  const w = width - left - right; const ph = height - top - bottom;
  const svg = sv('svg', { viewBox: `0 0 ${width} ${height}`, class: 'chart', role: 'img', preserveAspectRatio: 'xMidYMid meet' });
  const y = (v) => top + ph - (v / maxVal) * ph;
  for (let i = 0; i <= 4; i++) {
    const v = (maxVal * i) / 4;
    svg.append(sv('line', { x1: left, x2: width - right, y1: y(v), y2: y(v), class: i === 0 ? 'axis' : 'grid-line' }),
      sv('text', { x: left - 8, y: y(v) + 4, 'text-anchor': 'end' }, fmtTick(v)));
  }
  return { svg, y, left, top, w, ph, width, height };
}

/** Batang bertumpuk (mis. pendapatan per jenis tagihan). rows: [{label, values:{kunci: angka}, total}] */
function stackedBars(rows, keys, onHover, fmtTick, size) {
  const f = chartFrame(niceMax(Math.max(1, ...rows.map((r) => r.total))), fmtTick, size);
  const step = f.w / rows.length; const bw = Math.min(36, step * 0.62); const every = Math.ceil(rows.length / ((size?.width ?? 640) >= 900 ? 16 : 8));
  rows.forEach((r, i) => {
    const x = f.left + step * i + (step - bw) / 2; let acc = 0;
    const g = sv('g', { class: 'bar-group', tabindex: 0, 'aria-label': r.aria });
    for (const k of keys) {
      const v = r.values[k] || 0; if (!v) continue;
      const y0 = f.y(acc + v); const y1 = f.y(acc);
      g.append(sv('rect', { x, y: y0, width: bw, height: Math.max(0, y1 - y0), class: `s-${k}`, rx: 2 })); acc += v;
    }
    g.append(sv('rect', { x: f.left + step * i, y: f.top, width: step, height: f.ph, class: 'hit' }));
    g.addEventListener('mouseenter', () => onHover(r)); g.addEventListener('focus', () => onHover(r));
    f.svg.append(g, (rows.length - 1 - i) % every === 0 ? sv('text', { x: x + bw / 2, y: f.height - 8, 'text-anchor': 'middle' }, r.label) : null);
  });
  return f.svg;
}

/** Garis banyak seri. rows: [{label, values:{kunci: angka}}] */
function lineChart(rows, series, onHover, size) {
  const max = Math.max(4, niceMax(Math.max(1, ...rows.flatMap((r) => series.map((s) => r.values[s.key] || 0)))));
  const f = chartFrame(max, (v) => String(Math.round(v)), size);
  const step = f.w / rows.length; const xs = (i) => f.left + step * (i + 0.5); const y = f.y; const every = Math.ceil(rows.length / 8);
  for (const s of series) {
    f.svg.append(sv('polyline', { points: rows.map((r, i) => `${xs(i)},${y(r.values[s.key] || 0)}`).join(' '), class: `line ${s.cls}`, fill: 'none' }));
    rows.forEach((r, i) => f.svg.append(sv('circle', { cx: xs(i), cy: y(r.values[s.key] || 0), r: 3.5, class: `dot ${s.cls}` })));
  }
  rows.forEach((r, i) => {
    const g = sv('g', { class: 'bar-group', tabindex: 0, 'aria-label': r.aria });
    g.append(sv('rect', { x: f.left + step * i, y: f.top, width: step, height: f.ph, class: 'hit' }));
    g.addEventListener('mouseenter', () => onHover(r)); g.addEventListener('focus', () => onHover(r));
    f.svg.append(g, (rows.length - 1 - i) % every === 0 ? sv('text', { x: xs(i), y: f.height - 8, 'text-anchor': 'middle' }, r.label) : null);
  });
  return f.svg;
}

/** Donat: items [{label, value, cls}] */
function donut(items, centerText) {
  const R = 54; const C = 2 * Math.PI * R; const total = items.reduce((a, i) => a + i.value, 0);
  const svg = sv('svg', { viewBox: '0 0 160 160', class: 'chart donut', role: 'img' });
  svg.append(sv('circle', { cx: 80, cy: 80, r: R, class: 'donut-bg', fill: 'none' }));
  let acc = 0;
  if (total > 0) {
    for (const it of items) {
      if (!it.value) continue;
      const len = (it.value / total) * C;
      svg.append(sv('circle', { cx: 80, cy: 80, r: R, fill: 'none', class: `donut-seg ${it.cls}`, 'stroke-dasharray': `${len} ${C - len}`, 'stroke-dashoffset': -acc, transform: 'rotate(-90 80 80)' })); acc += len;
    }
  }
  svg.append(sv('text', { x: 80, y: 82, 'text-anchor': 'middle', class: 'donut-num' }, total > 0 ? String(total) : '—'),
    sv('text', { x: 80, y: 100, 'text-anchor': 'middle', class: 'donut-sub' }, centerText));
  return svg;
}

const legend = (items) => h('ul', { class: 'legend' }, items.map((i) => h('li', {}, h('i', { class: `sw ${i.cls}` }), h('span', {}, i.label), i.right ? h('b', {}, i.right) : null)));

async function renderReports() {
  const months = [6, 12, 24].includes(store.reportMonths) ? store.reportMonths : 12;
  const [rev, ov, subs] = await Promise.all([
    api('GET', `/reports/revenue?months=${months}`).then((r) => r.data),
    api('GET', `/reports/overview?months=${months}`).then((r) => r.data),
    api('GET', '/subscriptions').then((r) => r.data),
  ]);
  const KIND = { new: 'Pesanan baru', renewal: 'Perpanjangan', upgrade: 'Upgrade', addon: 'Topping' };
  const kinds = Object.keys(KIND);
  const info1 = h('p', { class: 'chart-info small muted' }, 'Arahkan kursor (atau tekan Tab) ke batang untuk melihat rinciannya.');
  const info2 = h('p', { class: 'chart-info small muted' }, 'Arahkan kursor ke bulan untuk melihat angkanya.');
  const diff = rev.summary.this_month - rev.summary.last_month;

  const revenueRows = rev.months.map((m) => ({ label: monthShort(m.month), total: m.total, values: m,
    aria: `${monthShort(m.month)}: ${idr(m.total)}`, month: m.month }));
  const growthRows = ov.growth.map((g) => ({ label: monthShort(g.month), values: g, aria: `${monthShort(g.month)}: ${g.customers} pelanggan baru, ${g.tenants} layanan baru`, month: g.month }));
  const actRows = ov.activity.map((a) => ({ label: dayShort(a.date).replace(/ .*/, ''), total: a.success + a.failed, values: a, aria: `${dayShort(a.date)}: ${a.success} berhasil, ${a.failed} gagal`, date: a.date }));
  const info3 = h('p', { class: 'chart-info small muted' }, 'Aksi provisioning 14 hari terakhir (berhasil dan gagal).');

  const period = h('div', { class: 'seg-btns', role: 'group', 'aria-label': 'Rentang laporan' }, [6, 12, 24].map((n) =>
    h('button', { class: `btn sm${n === months ? ' primary' : ''}`, 'aria-pressed': String(n === months), onclick: () => { store.reportMonths = n; refresh(); } }, `${n} bulan`)));

  const planItems = ov.plans.map((p, i) => ({ label: p.label, value: p.count, cls: `d-${p.plan}`, right: String(p.count) }));
  const statusLabel = { paid: 'Lunas', unpaid: 'Belum dibayar', verifying: 'Menunggu verifikasi', cancelled: 'Dibatalkan' };
  const invTotal = ov.invoice_status.reduce((a, i) => a + i.count, 0);
  const invBar = sv('svg', { viewBox: '0 0 400 22', class: 'chart stackbar', role: 'img', 'aria-label': 'Komposisi status tagihan', preserveAspectRatio: 'none' });
  let xacc = 0;
  for (const i of ov.invoice_status) {
    if (!i.count) continue; const w = (i.count / invTotal) * 400;
    invBar.append(sv('rect', { x: xacc, y: 0, width: w, height: 22, class: `i-${i.status}` })); xacc += w;
  }
  if (!invTotal) invBar.append(sv('rect', { x: 0, y: 0, width: 400, height: 22, class: 'donut-bg-fill' }));

  return h('div', { class: 'stack reports' },
    h('div', { class: 'topbar' }, period,
      h('button', { class: 'btn sm', onclick: (e) => busy(e.currentTarget, () => downloadWithAuth('/invoices/export?status=paid', `pendapatan-catpanel-${new Date().toISOString().slice(0, 10)}.csv`)) }, 'Ekspor tagihan lunas (CSV)'),
      h('button', { class: 'btn sm', onclick: () => window.print() }, 'Cetak laporan')),
    h('div', { class: 'grid stats' },
      statCard('Pendapatan bulan ini', idr(rev.summary.this_month), rev.summary.last_month ? `${diff >= 0 ? '▲' : '▼'} ${idr(Math.abs(diff))} dari bulan lalu` : 'belum ada pembanding', null, 'billing'),
      statCard(`Pendapatan ${months} bulan`, idr(rev.summary.period_total), `total semua waktu ${idr(rev.summary.all_time_total)}`, null, 'reports'),
      statCard('Pendapatan bulanan berulang', idr(subs.summary.monthly_revenue), `${subs.summary.active + subs.summary.expiring} langganan berjalan`, null, 'services'),
      statCard('Pelanggan', String(ov.totals.customers), `${ov.totals.tenants_active} layanan aktif`, null, 'customers'),
      statCard('Tagihan terbuka', String(ov.totals.open_invoices), 'belum dibayar atau menunggu verifikasi', () => { location.hash = 'billing'; }, 'billing')),
    h('section', { class: 'card chart-card' }, h('h2', {}, 'Pendapatan per bulan'),
      h('p', { class: 'small muted' }, 'Tagihan lunas, dipisah menurut jenisnya.'),
      stackedBars(revenueRows, kinds, (r) => { info1.textContent = `${monthShort(r.month)} · total ${idr(r.total)}${kinds.filter((k) => r.values[k]).map((k) => ` · ${KIND[k]} ${idr(r.values[k])}`).join('')}`; }, shortIdr, { width: 1000, height: 280 }),
      info1, legend(kinds.map((k) => ({ label: KIND[k], cls: `s-${k}` })))),
    h('div', { class: 'grid reports-2' },
      h('section', { class: 'card chart-card' }, h('h2', {}, 'Pelanggan dan layanan baru'),
        h('p', { class: 'small muted' }, 'Per bulan; akun internal/demo tidak dihitung.'),
        lineChart(growthRows, [{ key: 'customers', cls: 'l-customers' }, { key: 'tenants', cls: 'l-tenants' }],
          (r) => { info2.textContent = `${monthShort(r.month)} · ${r.values.customers} pelanggan baru · ${r.values.tenants} layanan baru`; }, { width: 520, height: 250 }),
        info2, legend([{ label: 'Pelanggan baru', cls: 'l-customers' }, { label: 'Layanan baru', cls: 'l-tenants' }])),
      h('section', { class: 'card chart-card' }, h('h2', {}, 'Komposisi paket'),
        h('p', { class: 'small muted' }, 'Layanan pelanggan yang aktif atau ditangguhkan.'),
        h('div', { class: 'donut-wrap' }, donut(planItems, 'layanan'), legend(planItems)),
        h('p', { class: 'small muted' }, `Aktif ${ov.tenant_status.active} · ditangguhkan ${ov.tenant_status.suspended}${ov.tenant_status.failed ? ` · gagal ${ov.tenant_status.failed}` : ''}${ov.totals.tenants_internal ? ` · internal ${ov.totals.tenants_internal} (tidak dihitung)` : ''}`))),
    h('div', { class: 'grid reports-2' },
      h('section', { class: 'card chart-card' }, h('h2', {}, 'Status tagihan'),
        h('p', { class: 'small muted' }, `${invTotal} tagihan sejak awal.`), invBar,
        legend(ov.invoice_status.map((i) => ({ label: statusLabel[i.status], cls: `i-${i.status}`, right: `${i.count} · ${idr(i.amount)}` })))),
      h('section', { class: 'card chart-card' }, h('h2', {}, 'Aktivitas sistem'),
        h('p', { class: 'small muted' }, 'Aksi provisioning per hari.'),
        stackedBars(actRows, ['success', 'failed'], (r) => { info3.textContent = `${dayShort(r.date)} · ${r.values.success} berhasil · ${r.values.failed} gagal`; }, (v) => String(Math.round(v)), { width: 520, height: 250 }),
        info3, legend([{ label: 'Berhasil', cls: 's-success' }, { label: 'Gagal', cls: 's-failed' }]))));
}

// ---------------------------------------------------------------- Versi PHP

const PHP_OPTIONS = [
  { v: '7.4', note: 'Untuk aplikasi lama. Tidak lagi menerima pembaruan keamanan.', eol: true },
  { v: '8.1', note: 'Untuk aplikasi yang belum siap ke 8.3. Pembaruan keamanannya sudah berakhir.', eol: true },
  { v: '8.3', note: 'Bawaan, direkomendasikan (Laravel terbaru, WordPress).' },
  { v: '8.4', note: 'Lebih baru dari bawaan; pastikan aplikasimu mendukungnya.' },
  { v: '8.5', note: 'Versi stabil terbaru sebelum 8.6.' },
  { v: '8.6', note: 'Rilis terbaru (8.6.1). Cocok untuk kode baru; plugin lama bisa belum kompatibel.' },
];

function phpVersionCard(t) {
  if (!t) return null;
  const current = t.php_version || '8.3';
  const select = h('select', { name: 'php_version', 'aria-label': 'Versi PHP', disabled: t.status !== 'active' },
    PHP_OPTIONS.map((o) => h('option', { value: o.v, selected: o.v === current }, `PHP ${o.v}`)));
  const note = h('p', { class: 'small muted' }, PHP_OPTIONS.find((o) => o.v === current)?.note ?? '');
  select.addEventListener('change', () => { note.textContent = PHP_OPTIONS.find((o) => o.v === select.value)?.note ?? ''; });
  const save = h('button', { class: 'btn primary', type: 'button', disabled: t.status !== 'active', onclick: async (e) => {
    const v = select.value;
    if (v === current) { toast('Versi PHP tidak berubah'); return; }
    const opt = PHP_OPTIONS.find((o) => o.v === v);
    if (!await confirmDialog({ title: `Ganti ke PHP ${v}?`, confirmText: `Pakai PHP ${v}`, danger: Boolean(opt?.eol),
      message: `Semua website di layanan ${t.slug} akan memakai PHP ${v}. Bila kode website tidak cocok dengan versi ini, halaman bisa menampilkan error; kamu bisa kembali ke versi sebelumnya kapan saja.${opt?.eol ? ' Versi ini sudah tidak menerima pembaruan keamanan, pakai hanya bila aplikasimu membutuhkannya.' : ''}` })) return;
    busy(e.currentTarget, async () => { await api('PATCH', `/tenants/${t.id}`, { php_version: v }); toast(`Layanan ${t.slug} kini memakai PHP ${v}`, 'ok'); await loadTenants(); refresh(); });
  } }, 'Terapkan');
  return h('section', { class: 'card' },
    h('div', { class: 'php-row' }, h('label', {}, 'Versi PHP layanan ini', select), save),
    note,
    t.status !== 'active' ? h('p', { class: 'small muted' }, 'Versi PHP hanya bisa diganti saat layanan aktif.') : null);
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
    isAdmin() ? h('div', { class: 'info' },
      `Mode: ${m.mode} · Zona: ${m.zone ?? '(tidak dibatasi)'} · Cloudflare: ${m.configured ? 'terhubung' : 'belum dikonfigurasi'} · Target tunnel: `,
      h('span', { class: 'mono' }, m.tunnel_target))
      : hint(h('b', {}, 'Halaman lanjutan.'), ' Anda biasanya tidak perlu membukanya: DNS untuk alamat gratis dan subdomain dibuat otomatis saat menambah domain. Ubah hanya bila Anda memahami DNS; salah mengisi bisa membuat website tidak bisa dibuka.'),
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
        showSecret('Database dibuat', [['Host', res.host], ['Database', res.db_name], ['User', res.db_user], ['Password', res.password ?? '(password pilihan Anda)']],
          res.password ? 'Catat password ini sekarang; tidak bisa dilihat lagi. Lupa? Gunakan Reset password.' : 'Password sesuai yang Anda ketik. Lupa? Gunakan Reset password.');
        refresh();
      });
    },
  },
  h('label', {}, 'Nama database', h('div', { class: 'prefix' }, h('span', {}, `${t.slug}_`),
    h('input', { name: 'name', required: true, pattern: '[a-z0-9][a-z0-9_]{0,15}', placeholder: 'toko', title: 'huruf kecil/angka/_, maks 16' }))),
  h('label', {}, 'Password (opsional)', h('input', { name: 'password', type: 'password', minlength: 8, maxlength: 72, autocomplete: 'new-password', placeholder: 'kosong = dibuat acak' })),
  h('button', { class: 'btn primary', type: 'submit' }, 'Buat database'));

  const full = !isAdmin() && t && t.status === 'active' && t.plan !== 'utama' && t.expires_at && list.length >= (t.max_databases ?? Infinity);
  return h('div', { class: 'stack' },
    full ? banner('info', `Batas database tercapai (${list.length} dari ${t.max_databases}). Butuh lebih banyak? Tambah topping database, mulai ${idr(5000)} per database per bulan.`,
      { label: 'Tambah topping', onclick: () => startAddons(t, 'database') }) : null,
    h('section', { class: 'card' }, form,
      h('p', { class: 'small muted' }, `User DB bernama sama (${t.slug}_<nama>), host 127.0.0.1. Password boleh Anda pilih sendiri (min. 8 karakter) atau dibuat acak; password tidak bisa dilihat lagi setelah dibuat, tapi bisa diganti kapan saja lewat Reset password. Dibatasi 15 koneksi & 5000 query/jam.`),
      h('details', { class: 'inline-help' }, h('summary', {}, 'Contoh menyambungkan dari PHP'),
        h('pre', { class: 'codebox' }, `<?php\n$db = new PDO(\n  'mysql:host=127.0.0.1;dbname=${t.slug}_toko;charset=utf8mb4',\n  '${t.slug}_toko',      // user = nama database\n  'PASSWORD_DARI_SAAT_DIBUAT'\n);`)),
      h('div', { class: 'actions' }, linkButton('phpmyadmin', 'Buka phpMyAdmin'))),
    h('section', { class: 'card flush' },
      table(['Database', 'User', 'Ukuran', 'Dibuat', 'Aksi'], list.map((d) => [
        h('span', { class: 'mono' }, d.db_name), h('span', { class: 'mono' }, d.db_user), fmtBytes(d.size_bytes), fmtDate(d.created_at),
        h('div', { class: 'actions' },
          h('button', { class: 'btn sm', onclick: async (e) => {
            const btn = e.currentTarget;
            const pw = await promptDialog({ title: `Ganti password ${d.db_user}`, confirmText: 'Simpan password',
              message: `Website yang memakai user ${d.db_user} harus diperbarui dengan password baru (file config).`,
              input: { label: 'Password baru (min. 8 karakter)', type: 'password', minlength: 8, optional: true, placeholder: 'kosong = dibuat acak' } });
            if (pw === null) return;
            busy(btn, async () => {
              const r = (await api('POST', `/tenants/${tid}/databases/${d.id}/reset-password`, pw ? { password: pw } : {})).data;
              if (r.password) showSecret('Password database baru', [['User', r.db_user], ['Password', r.password]]); else toast('Password database diganti');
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
        isAdmin() ? h('div', {}, 'Host: ', h('span', { class: 'mono' }, 'IP LAN Ubuntu Host'), ' (proxy LXD port 21; FTP tidak lewat Cloudflare Tunnel)')
          : hint(h('b', {}, 'FTP hanya bisa dipakai dari jaringan yang sama dengan server.'), ' Dari internet, unggah file lewat menu ', h('b', {}, 'Files'),
            ' atau Web Terminal. Butuh akses FTP dari luar? Hubungi kami lewat menu Bantuan.'),
        h('div', {}, 'Host: ', h('span', { class: 'mono' }, 'alamat server di jaringan lokal (tanya admin)')),
        h('div', {}, 'Port: ', h('span', { class: 'mono' }, '21'), ' · Enkripsi: ', h('span', { class: 'mono' }, 'Use explicit FTP over TLS if available')),
        h('div', {}, 'Mode pasif: port ', h('span', { class: 'mono' }, '30000–30050')),
        h('div', {}, 'Kuota: ', h('span', { class: 'mono' }, fmtBytes(t.disk_mb * 1048576)), ' · Kecepatan maks ', h('span', { class: 'mono' }, '5 MB/s')),
        h('details', { class: 'inline-help' }, h('summary', {}, 'Cara memakai FileZilla'),
          h('ol', { class: 'help-steps' },
            h('li', {}, 'Buat akun FTP di formulir sebelah, lalu catat username dan password-nya.'),
            h('li', {}, 'Pasang FileZilla Client (gratis, filezilla-project.org) di komputer yang satu jaringan dengan server. Di halaman unduhnya pilih "Show additional download options" dan ambil installer tanpa kata "sponsored" (atau versi ZIP), karena installer bawaan menyertakan program tambahan. Alternatif: WinSCP, atau ketik ftp://alamat-server di Windows Explorer.'),
            h('li', {}, 'File → Site Manager → New site. Protocol: FTP. Host: alamat server lokal. Port: 21. Encryption: "Use explicit FTP over TLS if available". Logon Type: Normal, isi username dan password.'),
            h('li', {}, 'Klik Connect. Panel kanan adalah folder website Anda: seret file dari panel kiri (komputer) ke kanan.'),
            h('li', {}, 'Dari luar jaringan server, FTP tidak bisa tersambung. Pakai menu Files (unggah dan seret file di browser).')))),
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
      'service.restart', 'tenant.internal', 'chat.notify', 'notify.test', 'file.upload', 'file.extract', 'file.mkdir', 'file.rename', 'file.delete'].map((a) => h('option', { value: a })))),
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
  store.section = hashRoute().route;
  store.logPage = 1;
  store.filesView = 'files';
  render();
});
render();
handleGoogleReturn();
