/*
 * Animasi halaman company profile (peningkatan bertahap: tanpa JavaScript, semua konten tetap terlihat).
 *  - bagian di bawah layar muncul halus saat digulir (hanya yang belum terlihat di layar pertama)
 *  - bayangan menu saat halaman digulir
 * Dimatikan bila pengguna memilih "kurangi gerakan". Tanpa pustaka luar.
 */
(() => {
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  const nav = document.querySelector('.nav');
  const bar = document.querySelector('.progress');
  const onScroll = () => {
    if (nav) nav.classList.toggle('scrolled', window.scrollY > 8);
    if (window.scrollY < 240) document.querySelectorAll('.nav nav a.active').forEach((a) => a.classList.remove('active'));
    if (bar) {
      const max = document.documentElement.scrollHeight - window.innerHeight;
      bar.style.transform = `scaleX(${max > 0 ? Math.min(1, window.scrollY / max) : 0})`;
    }
  };
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  // Maskot 3D (Three.js ±600 KB + model ±1 MB) dimuat belakangan dan hanya di layar lebar, perangkat kuat, dan koneksi baik.
  // Selain itu tetap tampil gambar statis ringan (mascot.webp), jadi halaman cepat terbuka di HP dan koneksi lambat.
  const mascot = document.querySelector('[data-mascot]');
  if (mascot && mascot.dataset.src) {
    const net = navigator.connection || {};
    const weak = net.saveData || /(^|-)2g$/.test(net.effectiveType || '') || (navigator.hardwareConcurrency || 4) <= 2 || (navigator.deviceMemory || 4) <= 2
      || window.matchMedia('(max-width: 860px)').matches;   // HP: cukup gambar statis, hemat kuota ±1,6 MB
    const loadMascot = () => { const s = document.createElement('script'); s.src = mascot.dataset.src; document.head.append(s); };
    if (!weak) {
      const start = () => ('requestIdleCallback' in window ? requestIdleCallback(loadMascot, { timeout: 2500 }) : setTimeout(loadMascot, 1200));
      document.readyState === 'complete' ? start() : window.addEventListener('load', start, { once: true });
    }
  }

  // tema terang/gelap
  const themeBtn = document.querySelector('.theme-btn');
  if (themeBtn) themeBtn.addEventListener('click', () => {
    const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = next;
    try { localStorage.setItem('cs_theme', next); } catch { /* penyimpanan dimatikan */ }
  });

  // menu di HP
  const menuBtn = document.querySelector('.menu-btn');
  const setMenu = (open) => { if (!nav || !menuBtn) return; nav.classList.toggle('open', open); menuBtn.setAttribute('aria-expanded', String(open)); };
  if (menuBtn) {
    menuBtn.addEventListener('click', () => setMenu(!nav.classList.contains('open')));
    nav.querySelectorAll('nav a').forEach((a) => a.addEventListener('click', () => setMenu(false)));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') setMenu(false); });
  }

  // tautan menu aktif sesuai bagian yang sedang dibaca
  const links = Array.from(document.querySelectorAll('.nav nav a[href^="#"]'));
  if ('IntersectionObserver' in window && links.length) {
    const spy = new IntersectionObserver((entries) => {
      for (const e of entries) {
        if (!e.isIntersecting) continue;
        links.forEach((a) => a.classList.toggle('active', a.getAttribute('href') === `#${e.target.id}`));
      }
    }, { rootMargin: '-45% 0px -50% 0px' });
    links.forEach((a) => { const t = document.querySelector(a.getAttribute('href')); if (t) spy.observe(t); });
  }

  // pratinjau panel (tab + keterangan)
  const tabs = Array.from(document.querySelectorAll('.tab'));
  const shots = Array.from(document.querySelectorAll('.browser .shot'));
  const cap = document.querySelector('.shot-cap');
  const caps = cap ? (cap.dataset.caps || '').split('|') : [];
  const show = (i) => {
    tabs.forEach((t, n) => t.setAttribute('aria-selected', String(n === i)));
    shots.forEach((im, n) => im.classList.toggle('on', n === i));
    if (cap) cap.textContent = caps[i] || '';
  };
  tabs.forEach((t, i) => t.addEventListener('click', () => show(i)));
  if (tabs.length) show(0);

  // harga sesuai lama berlangganan (12 bulan cukup membayar 10 bulan, sama dengan panel)
  const idr = (n) => `Rp${n.toLocaleString('id-ID')}`;
  const periodBtns = Array.from(document.querySelectorAll('.seg button'));
  const setPeriod = (months) => {
    periodBtns.forEach((b) => b.setAttribute('aria-pressed', String(Number(b.dataset.months) === months)));
    const billed = months === 12 ? 10 : months;
    document.querySelectorAll('.amount[data-price]').forEach((el) => {
      const price = Number(el.dataset.price);
      const total = price * billed;
      el.replaceChildren(document.createTextNode(idr(total)));
      const unit = document.createElement('small');
      unit.textContent = months === 1 ? '/bulan' : `/${months} bulan`;
      el.append(unit);
      const note = el.nextElementSibling;
      if (note) note.textContent = months === 1 ? '' : months === 12 ? `Setara ${idr(Math.round(total / 12))}/bulan, hemat ${idr(price * 2)}` : `Setara ${idr(Math.round(total / months))}/bulan`;
    });
  };
  periodBtns.forEach((b) => b.addEventListener('click', () => setPeriod(Number(b.dataset.months))));

  // Klik ikon -> terbang lalu muncul lagi; klik logo -> berputar; klik maskot diam -> terbang dan kembali
  const play = (el, cls) => {
    if (reduce) return;
    el.classList.remove(cls); el.getBoundingClientRect();   // paksa hitung ulang agar animasi bisa diulang
    el.classList.add(cls);
    el.addEventListener('animationend', () => el.classList.remove(cls), { once: true });
  };
  document.addEventListener('click', (e) => {
    const t = e.target.closest ? e.target.closest('.feature .ico, .who .ico, .t-ico, .menu .ico, .brand img, .mascot-still') : null;
    if (!t) return;
    play(t, t.matches('.brand img') ? 'spin-once' : t.matches('.mascot-still') ? 'fly-mascot' : 'fly-up');
  });

  // Widget WhatsApp: panel pilihan topik + status jam layanan (Senin-Sabtu 08.00-21.00 WIB)
  const wa = document.getElementById('wa');
  if (wa) {
    const fab = wa.querySelector('.wa-fab');
    const panel = wa.querySelector('.wa-panel');
    const statusText = wa.querySelector('#wa-status span');
    const jakarta = () => {
      const parts = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', weekday: 'short', hour: 'numeric', hour12: false }).formatToParts(new Date());
      const get = (t) => parts.find((x) => x.type === t)?.value || '';
      return { day: get('weekday'), hour: Number(get('hour')) % 24 };
    };
    const refreshStatus = () => {
      const { day, hour } = jakarta();
      const open = day !== 'Sun' && hour >= 8 && hour < 21;
      wa.classList.toggle('is-open-hours', open);
      if (statusText) statusText.textContent = open ? 'Sedang melayani · 08.00–21.00 WIB'
        : 'Di luar jam layanan · dibalas mulai 08.00 WIB';
    };
    refreshStatus();
    const setOpen = (open) => {
      panel.hidden = !open; wa.classList.toggle('open', open); fab.setAttribute('aria-expanded', String(open)); fab.classList.remove('attn');
      if (open) { refreshStatus(); panel.querySelector('.wa-opt')?.focus({ preventScroll: true }); } else fab.focus({ preventScroll: true });
    };
    fab.addEventListener('click', () => setOpen(panel.hidden));
    wa.querySelector('.wa-close').addEventListener('click', () => setOpen(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !panel.hidden) setOpen(false); });
    document.addEventListener('click', (e) => { if (!panel.hidden && !wa.contains(e.target)) setOpen(false); });
    if (!reduce) setTimeout(() => { if (panel.hidden) fab.classList.add('attn'); }, 6000);   // sapaan halus sekali, bukan terus-menerus
  }

  // Angka statistik di hero menghitung naik sekali saat halaman dibuka
  if (!reduce) {
    document.querySelectorAll('.stat b').forEach((el) => {
      const m = el.textContent.trim().match(/^(\D*)([\d.]+)(\D*)$/);
      if (!m) return;
      const target = Number(m[2].replace(/\./g, ''));
      if (!Number.isFinite(target) || target <= 0) return;
      const t0 = performance.now(); const dur = 1100;
      const tick = (now) => {
        const k = Math.min(1, (now - t0) / dur); const eased = 1 - Math.pow(1 - k, 3);
        el.textContent = `${m[1]}${Math.round(target * eased).toLocaleString('id-ID')}${m[3]}`;
        if (k < 1) requestAnimationFrame(tick); else el.textContent = `${m[1]}${target.toLocaleString('id-ID')}${m[3]}`;
      };
      el.textContent = `${m[1]}0${m[3]}`; requestAnimationFrame(tick);
    });
  }

  if (reduce || !('IntersectionObserver' in window)) return;

  const targets = document.querySelectorAll(
    '.sec .eyebrow, .sec h2, .sec .sub, .grid.g3 > *, .grid.g4 > *, .grid.g2 > *, .layers > li, .tech > li, .who > li, .menu > li, details, .note, .contact .wrap > *, .stat, .tab, .browser',
  );
  const io = new IntersectionObserver((entries) => {
    for (const e of entries) {
      if (!e.isIntersecting) continue;
      e.target.classList.add('in');
      io.unobserve(e.target);
      // setelah selesai, lepas kelas supaya transisi hover bawaan kartu tidak ikut tertunda
      setTimeout(() => { e.target.classList.remove('reveal', 'in'); e.target.style.removeProperty('--d'); }, 1200);
    }
  }, { threshold: 0.12, rootMargin: '0px 0px -6% 0px' });

  targets.forEach((el) => {
    if (el.getBoundingClientRect().top < window.innerHeight * 0.92) return;   // sudah terlihat di layar pertama
    const siblings = el.parentElement ? Array.from(el.parentElement.children) : [];
    el.style.setProperty('--d', `${Math.min(siblings.indexOf(el), 5) * 80}ms`);
    el.classList.add('reveal');
    io.observe(el);
  });
})();
