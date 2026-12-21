/* Tema terang/gelap: dimuat di <head> tanpa defer supaya tidak berkedip. Pilihan tersimpan di browser. */
(() => {
  let saved = null;
  try { saved = localStorage.getItem('cs_theme'); } catch { /* penyimpanan dimatikan */ }
  const dark = saved ? saved === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
})();
