/*
 * Halaman pemesanan publik (tanpa login). Data dikirim ke POST /api/v1/orders.
 * Keamanan: teks dari server/pengguna hanya lewat textContent, tidak pernah innerHTML.
 */
'use strict';

const API = location.port === '5500' ? `${location.protocol}//${location.hostname}:8000/api/v1` : '/api/v1';
const BASE = 'cat-server.my.id';
const ORDERABLE = ['starter', 'bisnis'];

const form = document.getElementById('order');
const errorBox = document.getElementById('error');
const preview = document.getElementById('preview');

function el(tag, attrs = {}, ...children) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v === null || v === undefined) continue;
    if (v === true) node.setAttribute(k, ''); else node.setAttribute(k, String(v));
  }
  for (const c of children) node.append(c instanceof Node ? c : document.createTextNode(String(c)));
  return node;
}

const rupiah = (n) => `Rp${Number(n).toLocaleString('id-ID')}`;
const fmtDisk = (mb) => (mb >= 1024 ? `${mb / 1024} GB` : `${mb} MB`);

async function loadPlans() {
  const box = document.getElementById('plans');
  const wanted = new URLSearchParams(location.search).get('paket');
  try {
    const res = await fetch(`${API}/plans`);
    const plans = (await res.json()).data.filter((p) => ORDERABLE.includes(p.key));
    const selected = plans.some((p) => p.key === wanted) ? wanted : plans[0]?.key;
    box.replaceChildren(...plans.map((p) => el('label', { class: 'plan' },
      el('input', { type: 'radio', name: 'plan', value: p.key, checked: p.key === selected, required: true }),
      el('span', { class: 'plan-body' },
        el('b', {}, p.label),
        el('span', { class: 'price' }, `${rupiah(p.price_month)}/bulan`),
        el('span', { class: 'small muted' }, `${fmtDisk(p.disk_mb)} · ${p.max_domains} domain · ${p.max_databases} database · ${p.max_ftp} FTP`)))));
  } catch {
    box.replaceChildren(el('p', { class: 'alert' }, 'Gagal memuat paket. Muat ulang halaman atau hubungi call center.'));
  }
}

form.slug.addEventListener('input', () => {
  form.slug.value = form.slug.value.toLowerCase();
  const name = form.slug.value || 'username';
  preview.replaceChildren('Website Anda: ', el('b', {}, `${name}.${BASE}`));
});

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  errorBox.hidden = true;
  if (!form.reportValidity()) return;
  const button = form.querySelector('button');
  button.disabled = true;
  const data = Object.fromEntries(new FormData(form).entries());
  try {
    const res = await fetch(`${API}/orders`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data),
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(body?.error?.message || `Gagal (HTTP ${res.status})`);
    form.hidden = true;
    document.getElementById('done-text').textContent =
      `Nomor pesanan #${body.data.id ?? '-'} untuk username "${data.slug}". Calon alamat website: ${data.slug}.${BASE}`;
    document.getElementById('done').hidden = false;
    window.scrollTo(0, 0);
  } catch (err) {
    errorBox.textContent = err.message;
    errorBox.hidden = false;
  } finally {
    button.disabled = false;
  }
});

loadPlans();
