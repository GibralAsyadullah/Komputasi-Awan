/*
 * Maskot 3D Cat-Server (Three.js) untuk company profile.
 *
 * - Bawaan: kucing hitam berbulu lebat dengan "topeng" putih di separuh wajah, mata bulat besar kuning-hijau,
 *   kalung merah + lonceng emas. Dibuat dari bentuk dasar (tanpa file model), gaya toon + garis tepi.
 * - Opsional: bila ada assets/mascot.glb (mis. hasil ekspor Tripo), model itu yang dipakai.
 * - Animasi: napas, kedip, ekor & anting bergoyang, kepala mengikuti kursor/jari, klik = melompat.
 * - Hemat: berhenti saat tidak terlihat / tab disembunyikan; satu frame statis bila "kurangi gerakan".
 *
 * Dibangun menjadi satu file dengan build-mascot.sh → assets/mascot.js (tanpa CDN, patuh CSP script-src 'self').
 */
import {
  AmbientLight, BackSide, CanvasTexture, CapsuleGeometry, CatmullRomCurve3, CircleGeometry, Clock, Color, ConeGeometry,
  DirectionalLight, DoubleSide, Group, Mesh, MeshBasicMaterial, MeshToonMaterial, NearestFilter, OctahedronGeometry,
  PerspectiveCamera, Scene, SphereGeometry, TorusGeometry, TubeGeometry, Vector3, WebGLRenderer, MathUtils, Box3, AnimationMixer,
} from 'three';
import { GLTFLoader } from 'three/examples/jsm/loaders/GLTFLoader.js';

const C = {
  fur: 0x2a2531, belly: 0x332d3b, paw: 0x2f2937, innerEar: 0x94596f, outline: 0x08060b,
  patch: 0xf7f3f8, patchShade: 0xc9c2cf, eye: 0xd2dc4c, pupil: 0x120d17, gold: 0xe0aa45, collar: 0xc2343f, nose: 0x7a4a5c, whisker: 0xece6f0,
};

/** Gradien 4 tingkat agar bayangan terlihat seperti kartun. */
function toonGradient() {
  const data = new Uint8Array([90, 150, 215, 255]);
  const canvas = document.createElement('canvas');
  canvas.width = data.length; canvas.height = 1;
  const ctx = canvas.getContext('2d');
  data.forEach((v, i) => { ctx.fillStyle = `rgb(${v},${v},${v})`; ctx.fillRect(i, 0, 1, 1); });
  const tex = new CanvasTexture(canvas);
  tex.minFilter = tex.magFilter = NearestFilter;
  tex.generateMipmaps = false;
  return tex;
}

function buildCat() {
  const gradientMap = toonGradient();
  const toon = (color, extra = {}) => new MeshToonMaterial({ color, gradientMap, ...extra });
  const outlineMat = new MeshBasicMaterial({ color: C.outline, side: BackSide });

  /** Mesh + garis tepi (cangkang terbalik sedikit lebih besar). */
  const part = (geometry, material, { outline = 0.045, pos = [0, 0, 0], scale = [1, 1, 1], rot = [0, 0, 0] } = {}) => {
    const mesh = new Mesh(geometry, material);
    mesh.position.set(...pos); mesh.scale.set(...scale); mesh.rotation.set(...rot);
    if (outline) {
      const shell = new Mesh(geometry, outlineMat);
      shell.scale.setScalar(1 + outline);
      mesh.add(shell);
    }
    return mesh;
  };

  const fur = toon(C.fur);
  const root = new Group();
  const bob = new Group(); root.add(bob);

  // ---- badan
  const body = part(new SphereGeometry(0.82, 40, 28), fur, { pos: [0, -1.18, 0], scale: [1, 1.08, 0.9] });
  const belly = part(new SphereGeometry(0.5, 32, 24), toon(C.belly), { outline: 0, pos: [0, -1.12, 0.52], scale: [1, 1.05, 0.5] });
  bob.add(body, belly);

  // ---- kaki
  for (const s of [-1, 1]) bob.add(part(new SphereGeometry(0.3, 24, 18), toon(C.paw), { pos: [s * 0.4, -1.95, 0.3], scale: [1.1, 0.7, 1.35] }));

  // ---- lengan + gelang emas
  const arms = [];
  for (const s of [-1, 1]) {
    const arm = new Group(); arm.position.set(s * 0.72, -0.78, 0.28); arm.rotation.z = s * 0.28;
    arm.add(part(new CapsuleGeometry(0.17, 0.5, 8, 16), fur, { pos: [0, -0.3, 0] }));
    arm.add(part(new SphereGeometry(0.2, 20, 16), toon(C.paw), { pos: [0, -0.72, 0.03], scale: [1, 0.85, 1] }));
    bob.add(arm); arms.push(arm);
  }

  // ---- ekor (digoyang dari pangkalnya)
  const tail = new Group(); tail.position.set(0.55, -1.55, -0.45);
  const tailCurve = new CatmullRomCurve3([new Vector3(0, 0, 0), new Vector3(0.55, -0.1, -0.15), new Vector3(0.95, 0.45, -0.1), new Vector3(0.85, 1.15, 0.05)]);
  tail.add(part(new TubeGeometry(tailCurve, 28, 0.2, 14, false), fur, { outline: 0.06 }));
  tail.add(part(new SphereGeometry(0.22, 16, 12), fur, { outline: 0.06, pos: [0.85, 1.15, 0.05] }));
  bob.add(tail);

  // ---- kepala
  const head = new Group(); head.position.set(0, 0.32, 0); bob.add(head);
  head.add(part(new SphereGeometry(1, 48, 36), fur, { outline: 0.035, scale: [1.14, 0.96, 1.02] }));

  // telinga + dalam telinga
  const ears = [];
  for (const s of [-1, 1]) {
    const ear = new Group(); ear.position.set(s * 0.66, 0.78, -0.02); ear.rotation.z = -s * 0.32;
    ear.add(part(new ConeGeometry(0.4, 0.78, 3, 1), fur, { outline: 0.07, rot: [0, Math.PI / 2 * 0 + 0, 0], pos: [0, 0.3, 0], scale: [1, 1, 0.55] }));
    ear.add(part(new ConeGeometry(0.25, 0.52, 3, 1), toon(C.innerEar), { outline: 0, pos: [0, 0.24, 0.07], scale: [1, 1, 0.4] }));
    head.add(ear); ears.push(ear);
  }

  // mata: kelopak setengah turun (ekspresi "ngantuk") + bola mata beda warna
  const eyes = [];
  for (const s of [-1, 1]) {
    const eye = new Group(); eye.position.set(s * 0.4, 0.02, 0.9); eye.rotation.y = s * 0.26;
    eye.add(part(new SphereGeometry(0.29, 28, 20), toon(C.eye), { outline: 0.06, scale: [1, 1.1, 0.42] }));
    eye.add(part(new SphereGeometry(0.15, 20, 16), toon(C.pupil), { outline: 0, pos: [0, 0, 0.1], scale: [0.85, 1.2, 0.4] }));
    eye.add(part(new SphereGeometry(0.055, 12, 10), new MeshBasicMaterial({ color: 0xffffff }), { outline: 0, pos: [s * -0.07, 0.1, 0.18] }));
    head.add(eye); eyes.push(eye);
  }

  // "topeng" putih di separuh wajah (sisi kanan penonton): menutupi mata, pangkal hidung, dan moncong
  const patch = new Group(); patch.position.set(0.3, -0.1, 0.72); patch.rotation.set(0.05, 0.28, -0.12);
  patch.add(part(new SphereGeometry(0.62, 32, 24), toon(C.patch), { outline: 0, scale: [0.82, 1.08, 0.5] }));
  patch.add(part(new SphereGeometry(0.34, 24, 18), toon(C.patch), { outline: 0, pos: [-0.28, -0.42, 0.06], scale: [0.9, 0.8, 0.45] }));   // moncong
  for (const [x, y, r] of [[0.34, 0.5, 0.07], [0.2, 0.58, 0.05], [0.46, 0.34, 0.05]]) {
    patch.add(part(new SphereGeometry(r, 10, 8), toon(C.patchShade), { outline: 0, pos: [x, y, 0.26], scale: [1, 1.9, 0.3] }));   // bercak abu tipis
  }
  head.add(patch);

  // hidung + mulut "ω"
  head.add(part(new SphereGeometry(0.055, 14, 10), toon(C.nose), { outline: 0.1, pos: [0, -0.2, 1.02], scale: [1.3, 0.85, 0.8] }));
  for (const s of [-1, 1]) {
    const m = new Mesh(new TorusGeometry(0.075, 0.014, 6, 16, Math.PI), new MeshBasicMaterial({ color: 0x1c1423 }));
    m.position.set(s * 0.075, -0.3, 1.0); m.rotation.z = Math.PI;
    head.add(m);
  }

  // kumis
  for (const s of [-1, 1]) for (let i = 0; i < 3; i++) {
    const w = new Mesh(new CapsuleGeometry(0.012, 0.5, 2, 6), new MeshBasicMaterial({ color: C.whisker }));
    w.position.set(s * 1.0, -0.24 - (i - 1) * 0.07, 0.62); w.rotation.set(0, s * 0.55, Math.PI / 2 + s * (i - 1) * 0.16);
    head.add(w);
  }

  // bulu pipi yang lebat (menggantikan anting; tetap bergoyang pelan lewat array "earrings")
  const earrings = [];
  for (const s of [-1, 1]) {
    const tuft = new Group(); tuft.position.set(s * 1.05, -0.35, 0.3);
    for (const [dx, dy, len, tilt] of [[0, 0, 0.5, 0.5], [0.08, -0.12, 0.42, 0.75], [-0.05, 0.1, 0.4, 0.25]]) {
      tuft.add(part(new ConeGeometry(0.16, len, 8), fur, { outline: 0.07, pos: [s * dx, dy - len / 2, 0], rot: [0, 0, s * (Math.PI + tilt)], scale: [1, 1, 0.7] }));
    }
    head.add(tuft); earrings.push(tuft);
  }

  // kalung + lonceng
  const collar = part(new TorusGeometry(0.66, 0.07, 12, 40), toon(C.collar), { outline: 0.08, pos: [0, -0.58, 0.02], rot: [Math.PI / 2 + 0.12, 0, 0], scale: [1.1, 1, 1] });
  bob.add(collar);
  bob.add(part(new SphereGeometry(0.09, 16, 12), toon(C.gold), { outline: 0.1, pos: [0, -0.7, 0.72] }));

  return { root, bob, head, ears, eyes, arms, tail, earrings };
}

/** Pasang model .glb (mis. dari Tripo): dipusatkan dan diskalakan agar muat. */
function fitModel(model) {
  const box = new Box3().setFromObject(model);
  const size = box.getSize(new Vector3()); const center = box.getCenter(new Vector3());
  const k = 3.7 / Math.max(size.y, size.x * 1.2, 0.001);
  model.scale.multiplyScalar(k);
  model.position.sub(center.multiplyScalar(k)); model.position.y -= 0.5;
}

export async function startMascot(container) {
  const canvas = container.querySelector('canvas');
  let renderer;
  try {
    renderer = new WebGLRenderer({ canvas, antialias: true, alpha: true, powerPreference: 'low-power' });
  } catch {
    return false;   // tanpa WebGL: biarkan tampilan statis
  }
  renderer.setClearColor(0x000000, 0);
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));

  const scene = new Scene();
  const camera = new PerspectiveCamera(26, 1, 0.1, 50);
  camera.position.set(0, 0.1, 10.5); camera.lookAt(0, -0.45, 0);
  scene.add(new AmbientLight(0xffffff, 1.6));
  const key = new DirectionalLight(0xfff3e6, 2.1); key.position.set(3, 5, 6); scene.add(key);
  const rim = new DirectionalLight(0xc9b8ff, 1.8); rim.position.set(-5, 2, -3); scene.add(rim);

  const cat = buildCat();
  let actor = cat.root;
  let mixer = null;
  let glb = false;
  scene.add(actor);

  // model sendiri (opsional): assets/mascot.glb
  try {
    const url = container.dataset.model || 'assets/mascot.glb';
    const head = await fetch(url, { method: 'HEAD' });
    if (head.ok) {
      const gltf = await new GLTFLoader().loadAsync(url);
      scene.remove(cat.root);
      actor = new Group(); actor.add(gltf.scene); fitModel(gltf.scene); scene.add(actor);
      if (gltf.animations?.length) { mixer = new AnimationMixer(gltf.scene); mixer.clipAction(gltf.animations[0]).play(); }
      glb = true;
    }
  } catch { /* pakai kucing bawaan */ }

  // Tahan terhadap CSS usang (cache): kanvas tidak boleh memengaruhi ukuran kontainernya, kalau tidak
  // setSize -> kontainer membesar -> ResizeObserver -> setSize ... tanpa henti dan halaman memanjang.
  if (getComputedStyle(container).position === 'static') container.style.position = 'relative';
  canvas.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;display:block';
  if (container.clientHeight < 80) container.style.height = '300px';
  let lastW = 0; let lastH = 0;
  const size = () => {
    const w = Math.min(Math.round(container.clientWidth) || 300, 800); const h = Math.min(Math.round(container.clientHeight) || 300, 800);
    if (Math.abs(w - lastW) < 2 && Math.abs(h - lastH) < 2) return;
    lastW = w; lastH = h;
    renderer.setSize(w, h, false); camera.aspect = w / h; camera.updateProjectionMatrix();
  };
  size();
  new ResizeObserver(size).observe(container);

  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // pointer: kepala mengikuti kursor / jari
  const look = { x: 0, y: 0, tx: 0, ty: 0 };
  window.addEventListener('pointermove', (e) => {
    const r = container.getBoundingClientRect();
    look.tx = MathUtils.clamp(((e.clientX - (r.left + r.width / 2)) / window.innerWidth) * 2.4, -1, 1);
    look.ty = MathUtils.clamp(((e.clientY - (r.top + r.height / 3)) / window.innerHeight) * 2.4, -1, 1);
  }, { passive: true });

  // aksi: klik/ketuk memutar urutan lompat → goyang → putar → mengangguk; sesekali beraksi sendiri; salam saat muncul
  const ACTIONS = ['hop', 'wiggle', 'spin', 'nod'];
  const DUR = { hop: 0.7, intro: 1.0, wiggle: 0.8, spin: 1.1, nod: 0.9 };
  let act = null; let actIdx = 0; let nextIdle = 7;
  const startAct = (name) => { if (!act) act = { name, k: 0 }; };
  container.addEventListener('click', () => { if (!reduce) startAct(ACTIONS[actIdx++ % ACTIONS.length]); });

  const clock = new Clock();
  let nextBlink = 2.5; let blinkT = -1; let nextTwitch = 4; let twitchT = -1;

  const frame = () => {
    const dt = Math.min(clock.getDelta(), 0.05); const t = clock.elapsedTime;
    look.x += (look.tx - look.x) * Math.min(1, dt * 5); look.y += (look.ty - look.y) * Math.min(1, dt * 5);

    // gerak aksi (lompat, goyang, putar, angguk) dihitung sekali lalu dipakai kucing bawaan maupun model .glb
    const fx = { jump: 0, sx: 1, sy: 1, ry: 0, rz: 0, rx: 0 };
    if (!act && !reduce) { nextIdle -= dt; if (nextIdle <= 0) { startAct(Math.random() < 0.5 ? 'nod' : 'wiggle'); nextIdle = 8 + Math.random() * 6; } }
    if (act) {
      act.k += dt / DUR[act.name]; const k = Math.min(act.k, 1); const bell = Math.sin(k * Math.PI);
      if (act.name === 'hop' || act.name === 'intro') {
        const squash = Math.abs(Math.cos(k * Math.PI)) ** 8;
        fx.jump = bell * (act.name === 'intro' ? 0.7 : 0.9);
        fx.sy = 1 + bell * 0.05 - squash * 0.08; fx.sx = 1 - bell * 0.03 + squash * 0.05;
      } else if (act.name === 'wiggle') fx.rz = Math.sin(k * Math.PI * 6) * 0.15 * (1 - k);
      else if (act.name === 'spin') { fx.ry = (k < 0.5 ? 2 * k * k : 1 - ((-2 * k + 2) ** 2) / 2) * Math.PI * 2; fx.jump = bell * 0.35; }
      else if (act.name === 'nod') fx.rx = Math.abs(Math.sin(k * Math.PI * 2)) * 0.15;
      if (act.k >= 1) act = null;
    }
    const jump = fx.jump;

    if (glb) {
      actor.rotation.set(fx.rx, look.x * 0.6 + (reduce ? 0 : Math.sin(t * 0.6) * 0.08) + fx.ry, fx.rz);
      actor.scale.set(fx.sx, fx.sy * (reduce ? 1 : 1 + Math.sin(t * 2.1) * 0.006), fx.sx);
      actor.position.y = jump + (reduce ? 0 : Math.sin(t * 1.8) * 0.04);
      mixer?.update(dt);
    } else {
      const { bob, head, ears, eyes, arms, tail, earrings } = cat;
      const breathe = reduce ? 0 : Math.sin(t * 2.1);
      bob.position.y = jump + breathe * 0.035;
      bob.scale.set((1 + breathe * 0.008) * fx.sx, (1 - breathe * 0.01) * fx.sy, fx.sx);
      cat.root.rotation.set(0, fx.ry, fx.rz);
      head.rotation.y = look.x * 0.55; head.rotation.x = look.y * 0.3 + fx.rx * 1.6; head.rotation.z = (reduce ? 0 : Math.sin(t * 0.9) * 0.035) - look.x * 0.06;
      tail.rotation.z = reduce ? 0 : Math.sin(t * 2.2) * 0.22; tail.rotation.y = reduce ? 0 : Math.sin(t * 1.3) * 0.15;
      arms.forEach((a, i) => { a.rotation.x = reduce ? 0 : Math.sin(t * 2.1 + i) * 0.04 - Math.min(1, jump / 0.9) * 0.5; });
      earrings.forEach((e, i) => { e.rotation.z = reduce ? 0 : Math.sin(t * 2.6 + i * 1.7) * 0.18 - look.x * 0.12; });

      // kedip
      nextBlink -= dt;
      if (nextBlink <= 0 && blinkT < 0 && !reduce) { blinkT = 0; nextBlink = 2.5 + Math.random() * 3; }
      let eyeY = 1;
      if (blinkT >= 0) { blinkT += dt / 0.16; eyeY = 1 - Math.sin(Math.min(blinkT, 1) * Math.PI) * 0.92; if (blinkT >= 1) blinkT = -1; }
      eyes.forEach((e) => { e.scale.y = eyeY; });

      // kuping bergerak sesekali
      nextTwitch -= dt;
      if (nextTwitch <= 0 && twitchT < 0 && !reduce) { twitchT = 0; nextTwitch = 3 + Math.random() * 4; }
      let tw = 0;
      if (twitchT >= 0) { twitchT += dt / 0.35; tw = Math.sin(Math.min(twitchT, 1) * Math.PI * 2) * 0.14; if (twitchT >= 1) twitchT = -1; }
      ears[0].rotation.z = 0.32 + tw; ears[1].rotation.z = -0.32;
    }
    renderer.render(scene, camera);
  };

  // jalan hanya saat terlihat
  let visible = true; let raf = 0;
  const loop = () => { frame(); raf = visible && !document.hidden && !reduce ? requestAnimationFrame(loop) : 0; };
  const kick = () => { if (!raf && visible && !document.hidden && !reduce) raf = requestAnimationFrame(loop); };
  new IntersectionObserver(([e]) => { visible = e.isIntersecting; kick(); }).observe(container);
  document.addEventListener('visibilitychange', kick);
  frame();   // satu frame (juga untuk "kurangi gerakan")
    kick();

  container.classList.add('ready');
  if (!reduce) setTimeout(() => startAct('intro'), 700);
  return true;
}

const box = document.querySelector('[data-mascot]');
if (box) startMascot(box);
