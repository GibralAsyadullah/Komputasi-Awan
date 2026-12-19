/*
 * Animasi halaman company profile (peningkatan bertahap: tanpa JavaScript, semua konten tetap terlihat).
 *  - bagian di bawah layar muncul halus saat digulir (hanya yang belum terlihat di layar pertama)
 *  - bayangan menu saat halaman digulir
 * Dimatikan bila pengguna memilih "kurangi gerakan". Tanpa pustaka luar.
 */
(() => {
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  const nav = document.querySelector('.nav');
  const onScroll = () => nav && nav.classList.toggle('scrolled', window.scrollY > 8);
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  if (reduce || !('IntersectionObserver' in window)) return;

  const targets = document.querySelectorAll(
    '.sec .eyebrow, .sec h2, .sec .sub, .grid.g3 > *, .grid.g2 > *, .layers > li, .stack > span, details, .trust-in > div, .note, .contact .wrap > *',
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
