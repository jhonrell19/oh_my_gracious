'use strict';
/*
 * Oh My Gracious — AR Nail Try-On v4
 *  - MediaPipe Hands (tracking) + YOLOv8-seg ONNX (nail pixels)
 *  - Per-nail rendering: each mask is dilated/feathered once, painted once (cached),
 *    then warped to the tracked finger every frame (no full-frame compositing).
 *  - Frames are rendered together with the landmarks that belong to them (no swim/lag).
 *  - One-Euro landmark smoothing, per-finger styles, finishes, nail art, photo mode.
 */
(() => {
const $ = id => document.getElementById(id);
const guest = document.body.dataset.arGuest === 'yes';
const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
const lerp = (a, b, t) => a + (b - a) * t;
const dist = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);
const normAngle = a => { while (a > Math.PI) a -= 2 * Math.PI; while (a < -Math.PI) a += 2 * Math.PI; return a; };
const mk = (w = 1, h = 1) => { const c = document.createElement('canvas'); c.width = w; c.height = h; return c; };

/* ------------------------------------------------------------------ config */
const AR_BUILD = 'mobile3';
const MOBILE = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.maxTouchPoints > 1 && /Macintosh/.test(navigator.userAgent));
const FRAME_INTERVAL = 1000 / (MOBILE ? 24 : 30);
function processingSize(w,h,limit) {
  const k=Math.min(1,limit/Math.max(w,h));
  return [Math.max(1,Math.round(w*k)),Math.max(1,Math.round(h*k))];
}
function inferenceRest(elapsed) { return clamp(elapsed*(MOBILE ? .75 : .30),120,MOBILE ? 1000 : 500); }
const MODEL_SIZE = 768;
const MODEL_PATH = 'models/nail-seg.onnx';
const AI_INTERVAL_MS = 350;
const MASK_HOLD_MS = 1600;
const MAX_DETECTIONS = 10;
const NMS_THRESHOLD = 0.45;
const MASK_PAD = 14;                       // px around each mask crop (room for dilation + blur)
const MEDIAPIPE_BASE = 'https://cdn.jsdelivr.net/npm/@mediapipe/hands@0.4.1675469240/';
const ORT_BASE = 'https://cdn.jsdelivr.net/npm/onnxruntime-web@1.20.1/dist/';
const QUALITY = { fast: [640, 480], balanced: [960, 720], sharp: [1280, 960] };
const FINISHES = ['natural', 'glossy', 'matte', 'chrome', 'pearl', 'cateye', 'glitter', 'holo'];
const ARTS = ['solid', 'french', 'ombre', 'design'];
/* Salon designs (assets/nail-designs): painted onto the nail with the design's tip at the fingertip. */
const DESIGNS = [
  { id: 'rose-gold-flake', name: 'Rose Gold Flake', set: 'Botanical & Wild Earth' },
  { id: 'pearl-nude', name: 'Pearl & Nude', set: 'Botanical & Wild Earth' },
  { id: 'twilight-ombre', name: 'Twilight Ombré', set: 'Botanical & Wild Earth' },
  { id: 'pressed-floral', name: 'Pressed Floral', set: 'Botanical & Wild Earth' },
  { id: 'seafoam-wave', name: 'Seafoam Wave', set: 'Oceanic & Mermaid' },
  { id: 'marble-ripple', name: 'Marble Ripple', set: 'Oceanic & Mermaid' },
  { id: 'gilded-wing', name: 'Gilded Wing', set: 'Gilded Chrome & Floral' },
  { id: 'silver-french', name: 'Silver French', set: 'Gilded Chrome & Floral' },
  { id: 'amber-blossom', name: 'Amber Blossom', set: 'Gilded Chrome & Floral' },
  { id: 'flora-gem', name: 'Flora Gem', set: 'Gilded Chrome & Floral' },
  { id: 'gold-marble', name: 'Gold Marble', set: 'Gilded Chrome & Floral' }
];
const designImages = {};
function designImage(id) {
  if (!DESIGNS.some(d => d.id === id)) return null;
  if (!designImages[id]) {
    const img = new Image(); img.decoding = 'async';
    img.onload = () => { requestRender(); };
    img.src = `assets/nail-designs/${id}.jpg`; designImages[id] = img;
  }
  const img = designImages[id]; return img.complete && img.naturalWidth ? img : null;
}
/* Nail length: how far the free edge reaches past the real fingertip. */
const LENGTHS = { short: .45, medium: 1, long: 1.85 };
const NATURAL_EXTEND = { short: 0, medium: .12, long: .42 };
function currentLength() { const v = el.nailLength?.value; return LENGTHS[v] ? v : 'medium'; }
const SHINY = new Set(['glossy', 'chrome', 'pearl', 'cateye', 'glitter', 'holo']);

const FINGERS = [
  { name: 'Thumb',  tip: 4,  dip: 3,  pip: 2,  thumb: true,  wBoost: 1.45, hBoost: 1.10, shift: 0.22 },
  { name: 'Index',  tip: 8,  dip: 7,  pip: 6,  wBoost: 1.25, hBoost: 1.15, shift: 0.25 },
  { name: 'Middle', tip: 12, dip: 11, pip: 10, wBoost: 1.30, hBoost: 1.20, shift: 0.25 },
  { name: 'Ring',   tip: 16, dip: 15, pip: 14, wBoost: 1.20, hBoost: 1.15, shift: 0.25 },
  { name: 'Pinky',  tip: 20, dip: 19, pip: 18, wBoost: 1.05, hBoost: 1.00, shift: 0.25 }
];

/* Shade library (original names). f = default finish. */
const FAMILIES = [['all', 'All'], ['nude', 'Nudes'], ['pink', 'Pinks'], ['red', 'Reds'], ['berry', 'Berries'],
  ['deep', 'Deep'], ['cool', 'Blues & Greens'], ['metal', 'Metallics'], ['fx', 'Effects']];
const SHADES = [
  ['Cashmere', '#e7c3b0', 'natural', 'nude'], ['Oat Milk', '#ead3c1', 'natural', 'nude'], ['Warm Sand', '#d9ab8f', 'glossy', 'nude'],
  ['Toffee Cream', '#c68f6f', 'glossy', 'nude'], ['Mocha Silk', '#a8715a', 'glossy', 'nude'],
  ['Ballet Slipper', '#f4cfd6', 'natural', 'pink'], ['Soft Petal', '#eab5bf', 'glossy', 'pink'], ['Rose Quartz', '#d98a9b', 'glossy', 'pink'],
  ['Peony', '#e56b8f', 'glossy', 'pink'], ['Hot Orchid', '#d63b8a', 'glossy', 'pink'], ['Bubblegum', '#f58fb8', 'glossy', 'pink'],
  ['Classic Cherry', '#c8102e', 'glossy', 'red'], ['Poppy', '#e8452c', 'glossy', 'red'], ['Brick Rose', '#b0524f', 'glossy', 'red'], ['Garnet', '#8b1a2b', 'glossy', 'red'],
  ['Raspberry', '#b0245a', 'glossy', 'berry'], ['Mulberry', '#7a2e4e', 'glossy', 'berry'], ['Plum Velvet', '#5d2a4a', 'matte', 'berry'], ['Wine Noir', '#4a1423', 'glossy', 'berry'],
  ['Ink', '#1b1b22', 'glossy', 'deep'], ['Charcoal Matte', '#3a3a40', 'matte', 'deep'], ['Espresso', '#3b2620', 'glossy', 'deep'],
  ['Sky Mist', '#a9c8e8', 'glossy', 'cool'], ['Sage', '#9bb09a', 'matte', 'cool'], ['Lilac', '#c3aedb', 'glossy', 'cool'], ['Deep Teal', '#1f5c63', 'glossy', 'cool'], ['Cobalt', '#2b4fb8', 'glossy', 'cool'],
  ['Rose Gold Chrome', '#d9a39a', 'chrome', 'metal'], ['Champagne Chrome', '#e3cfa6', 'chrome', 'metal'], ['Silver Mirror', '#c9ccd2', 'chrome', 'metal'], ['Gold Leaf', '#cfa23a', 'chrome', 'metal'],
  ['Moonstone Pearl', '#e9e1ea', 'pearl', 'fx'], ['Opal Shell', '#f1d9d4', 'pearl', 'fx'], ['Midnight Cat-Eye', '#2b2f6b', 'cateye', 'fx'],
  ['Emerald Cat-Eye', '#1c6b4f', 'cateye', 'fx'], ['Stardust', '#e6b8c7', 'glitter', 'fx'], ['Holo Rose', '#d79ab4', 'holo', 'fx']
].map(([name, color, finish, family]) => ({ name, color, finish, family }));

/* ------------------------------------------------------------------ DOM */
const video = $('inputVideo'), canvas = $('arCanvas'), ctx = canvas.getContext('2d', { alpha: false });
const stage = $('arStage'), emptyEl = $('arEmpty'), guideEl = $('arGuide');
const el = {};
['startBtn', 'flipBtn', 'photoBtn', 'photoInput', 'captureBtn', 'saveBtn', 'resetBtn', 'downloadBtn', 'shareBtn', 'capturedWrap', 'capturedImage',
 'designName', 'shadeFilters', 'shadeGrid', 'shadeName', 'fingerTargets', 'nailColor', 'nailColor2', 'color2Wrap', 'nailFinish', 'nailArt',
 'polishStrength', 'strengthValue', 'detectionConfidence', 'confidenceValue', 'maskThreshold', 'thresholdValue', 'coverageBoost', 'boostValue',
 'edgeSoftness', 'softnessValue', 'showMask', 'cameraQuality', 'showDebug', 'compareToggle', 'compareWrap', 'compareSlider',
 'nailShape', 'nailLength', 'designGrid', 'designName2', 'nailSize', 'verticalOffset', 'useFallback', 'arMessage', 'bookLink', 'aiStatus', 'aiMetrics', 'aiStatusDot',
 'modelProgressWrap', 'modelProgressBar', 'trackingStatus', 'nailCount', 'inferenceTime', 'fpsValue'
].forEach(id => { el[id] = $(id); });

/* offscreen canvases */
const frameCanvas = mk(), fctx = frameCanvas.getContext('2d');
const inferCanvas = mk(), ictx = inferCanvas.getContext('2d', { willReadFrequently: true });
const modelCanvas = mk(MODEL_SIZE, MODEL_SIZE), mctx = modelCanvas.getContext('2d', { willReadFrequently: true });
const smallCanvas = mk(), sctx = smallCanvas.getContext('2d');
const tmpCanvas = mk(), tctx = tmpCanvas.getContext('2d');
const lumCanvas = mk(32, 24), lctx = lumCanvas.getContext('2d', { willReadFrequently: true });
const photoCanvas = mk(), pctx = photoCanvas.getContext('2d');
const SUPPORTS_FILTER = 'filter' in tctx;   // Safari lacks canvas filter -> fallback softening

/* ------------------------------------------------------------------ state */
const defaultBase = () => ({ color: '#d98a9b', finish: 'glossy', art: 'solid', color2: '#ffffff' });
const state = {
  mode: 'idle',            // idle | live | photo
  mirror: true,
  base: defaultBase(),
  opacity: 0.92,
  overrides: [null, null, null, null, null],
  target: 'all',           // 'all' | 0..4
  compare: false,
  split: 50,
  family: 'all',
  hasFrame: false
};
const ai = { confidence: .20, threshold: .42, boost: 1, soft: 1.2, showMask: false };
const live = { running: false, busy: false, stream: null, hands: null, facing: 'user', hasHand: false, lastSeen: -Infinity, missing: 0, lastLm: null };
const photo = { hands: [] };

let ort_ = null, session = null, modelBuffer = null, aiReady = false, aiBusy = false, usingGpu = false, aiPromise = null;
let components = [], epoch = 0, lastAiRunAt = 0, nextAiDelay = AI_INTERVAL_MS, maskHold = MASK_HOLD_MS;
let nextAiAllowedAt=0, lastFrameStarted=0, aiPhase='idle', downloadDetail='', liveFps=0;
let modeId = 0, photoJob = 0, photoTimer, trackerQueue = Promise.resolve(), staticHands;
let runQueue = Promise.resolve(), worker, workerReply, savedKey = null;
function inMode(id,mode){return id===modeId && state.mode===mode;}
function designKey(){return JSON.stringify([serializeDesign(),el.designName.value.trim(),el.nailShape.value,currentLength(),el.nailSize.value,el.verticalOffset.value]);}
function refreshBookLink(){
  const valid = !!savedDesignId && savedKey === designKey();
  el.bookLink.classList.toggle('hidden', !valid);
  if(valid)el.bookLink.href='booking.php?design_id='+encodeURIComponent(savedDesignId);
  else el.bookLink.removeAttribute('href');
}
function workerCall(payload,transfer=[]){
  if(workerReply)return Promise.reject(new Error('Inference worker is busy'));
  return new Promise((resolve,reject)=>{
    const timer=setTimeout(()=>{
      worker?.terminate();worker=null;workerReply=null;
      reject(new Error(payload.kind==='init'?'AI preparation timed out.':'AI processing timed out.'));
    },payload.kind==='init'?90000:30000);
    workerReply={resolve:v=>{clearTimeout(timer);resolve(v);},reject:e=>{clearTimeout(timer);reject(e);}};
    try{worker.postMessage(payload,transfer);}catch(e){clearTimeout(timer);workerReply=null;reject(e);}
  });
}
async function startCpu(){
  const w=new Worker('js/ar-inference-worker.js?v=mobile3');worker=w;
  w.onmessage=({data})=>{const reply=workerReply;workerReply=null;if(reply){if(data.error)reply.reject(new Error(data.error));else reply.resolve(data);}};
  w.onerror=e=>{const reply=workerReply;workerReply=null;aiReady=false;reply?.reject(new Error(e.message||'CPU worker unavailable'));setAiState('error','CPU tracking unavailable','Enable landmark fallback or reload.');};
  try{await workerCall({kind:'init',model:modelBuffer});}catch(e){w.terminate();worker=null;throw e;}
}
let lastLight = 0, lightState = 'ok', lastGuide = '', renderQueued = false, latestImage = null, savedDesignId = null;
let fpsCount = 0, fpsT = performance.now();
const smoothNails = FINGERS.map(() => ({ x: 0, y: 0, w: 0, h: 0, a: 0, ready: false }));

/* ------------------------------------------------------------------ colors */
const hexToRgb = h => { const n = parseInt(h.slice(1), 16); return [(n >> 16) & 255, (n >> 8) & 255, n & 255]; };
const rgbToHex = (r, g, b) => '#' + [r, g, b].map(v => clamp(Math.round(v), 0, 255).toString(16).padStart(2, '0')).join('');
function mix(h, t, k) { const a = hexToRgb(h), b = hexToRgb(t); return rgbToHex(lerp(a[0], b[0], k), lerp(a[1], b[1], k), lerp(a[2], b[2], k)); }
const lighten = (h, k) => mix(h, '#ffffff', k);
const darken = (h, k) => mix(h, '#000000', k);
function rgba(h, a) { const [r, g, b] = hexToRgb(h); return `rgba(${r},${g},${b},${a})`; }
function hueShift(hex, deg) {
  let [r, g, b] = hexToRgb(hex).map(v => v / 255);
  const mx = Math.max(r, g, b), mn = Math.min(r, g, b), d = mx - mn;
  let h = 0, s = 0; const l = (mx + mn) / 2;
  if (d) {
    s = d / (1 - Math.abs(2 * l - 1));
    h = mx === r ? ((g - b) / d) % 6 : mx === g ? (b - r) / d + 2 : (r - g) / d + 4;
    h *= 60;
  }
  h = (h + deg + 360) % 360;
  const c = (1 - Math.abs(2 * l - 1)) * s, x = c * (1 - Math.abs((h / 60) % 2 - 1)), m = l - c / 2;
  const [rr, gg, bb] = h < 60 ? [c, x, 0] : h < 120 ? [x, c, 0] : h < 180 ? [0, c, x] : h < 240 ? [0, x, c] : h < 300 ? [x, 0, c] : [c, 0, x];
  return rgbToHex((rr + m) * 255, (gg + m) * 255, (bb + m) * 255);
}
const rng = seed => () => { seed |= 0; seed = (seed + 0x6D2B79F5) | 0; let t = Math.imul(seed ^ (seed >>> 15), 1 | seed); t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t; return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };

/* ------------------------------------------------------------------ One-Euro filter */
class OneEuro {
  constructor(minCutoff = 1.5, beta = 25, dCutoff = 1) { this.min = minCutoff; this.beta = beta; this.d = dCutoff; this.x = null; this.dx = 0; this.t = 0; }
  static a(cutoff, dt) { const tau = 1 / (2 * Math.PI * cutoff); return 1 / (1 + tau / dt); }
  f(x, t) {
    if (this.x === null || t-this.t>250) { this.raw=this.x=x; this.dx=0; this.t=t; return x; }
    const dt = Math.max(1e-3, (t - this.t) / 1000); this.t = t;
    this.dx += OneEuro.a(this.d, dt) * ((x - this.raw) / dt - this.dx);
    this.raw=x;
    this.x += OneEuro.a(this.min + this.beta * Math.abs(this.dx), dt) * (x - this.x);
    return this.x;
  }
}
const lmFilters = Array.from({ length: 21 }, () => ({ x: new OneEuro(), y: new OneEuro(), z: new OneEuro() }));
const resetFilters = () => lmFilters.forEach(f => { f.x.x = f.y.x = f.z.x = null; });
const smoothLandmarks = (lm, t) => lm.map((p, i) => ({ x: lmFilters[i].x.f(p.x, t), y: lmFilters[i].y.f(p.y, t), z: lmFilters[i].z.f(p.z || 0, t) }));
const cloneLandmarks = lm => lm.map(p => ({ x: p.x, y: p.y, z: p.z || 0 }));
const toPx = (p, W, H) => ({ x: p.x * W, y: p.y * H });

/* ------------------------------------------------------------------ design helpers */
const styleFor = fi => ({ ...state.base, ...(state.overrides[fi] || {}), opacity: state.opacity });
const targetStyle = () => (state.target === 'all' ? {...state.base,opacity:state.opacity} : styleFor(state.target));
const okColor = c => typeof c === 'string' && /^#[0-9a-fA-F]{6}$/.test(c);

function setStyle(patch) {
  if (state.target === 'all') {
    Object.assign(state.base, patch);
    state.overrides = state.overrides.map(o => { if (!o) return null; const n = { ...o }; Object.keys(patch).forEach(k => delete n[k]); return Object.keys(n).length ? n : null; });
  } else {
    state.overrides[state.target] = { ...(state.overrides[state.target] || {}), ...patch };
  }
  designChanged();
}
function designChanged() { syncUI(); refreshBookLink(); requestRender(); }

function serializeDesign() {
  return {
    v: 2,
    length: currentLength(),
    base: { ...state.base },
    opacity: Number(state.opacity.toFixed(2)),
    overrides: state.overrides.map(o => (o ? { ...o } : null)),
    ai: { confidence: ai.confidence, threshold: ai.threshold, boost: ai.boost, soft: ai.soft }
  };
}
function applyDesign(d) {
  if (!d || typeof d !== 'object') return;
  const cleanStyle = s => {
    const o = {};
    if (s && okColor(s.color)) o.color = s.color.toLowerCase();
    if (s && okColor(s.color2)) o.color2 = s.color2.toLowerCase();
    if (s && FINISHES.includes(s.finish)) o.finish = s.finish;
    if (s && ARTS.includes(s.art)) o.art = s.art;
    if (s && DESIGNS.some(x => x.id === s.pattern)) o.pattern = s.pattern;
    if (o.art === 'design' && !o.pattern) o.art = 'solid';
    return o;
  };
  state.base = { ...defaultBase(), ...cleanStyle(d.base || d) };
  if (el.nailLength && LENGTHS[d.length]) el.nailLength.value = d.length;
  if (typeof d.opacity === 'number') state.opacity = clamp(d.opacity, .35, 1);
  state.overrides = [0, 1, 2, 3, 4].map(i => { const o = d.overrides && d.overrides[i] ? cleanStyle(d.overrides[i]) : null; return o && Object.keys(o).length ? o : null; });
  if (d.ai) {
    if (typeof d.ai.confidence === 'number') el.detectionConfidence.value = Math.round(clamp(d.ai.confidence, .1, .6) * 100);
    if (typeof d.ai.threshold === 'number') el.maskThreshold.value = Math.round(clamp(d.ai.threshold, .28, .7) * 100);
    if (typeof d.ai.boost === 'number') el.coverageBoost.value = clamp(Math.round(d.ai.boost), 0, 4);
    if (typeof d.ai.soft === 'number') el.edgeSoftness.value = clamp(d.ai.soft, 0, 3);
  }
  state.target = 'all';
}

/* ------------------------------------------------------------------ UI */
function buildShadeUI() {
  el.shadeFilters.innerHTML = '';
  FAMILIES.forEach(([key, label]) => {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'fchip'; b.textContent = label; b.dataset.family = key;
    b.setAttribute('aria-pressed', String(key === state.family));
    b.addEventListener('click', () => { state.family = key; renderShades(); syncUI(); });
    el.shadeFilters.appendChild(b);
  });
  renderShades();

  el.fingerTargets.innerHTML = '';
  [['all', 'All'], ...FINGERS.map((f, i) => [i, f.name])].forEach(([key, label]) => {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'ftarget'; b.dataset.target = String(key);
    b.innerHTML = `<i></i><span>${label}</span>`;
    b.addEventListener('click', () => { state.target = key; syncUI(); });
    el.fingerTargets.appendChild(b);
  });
}
function renderShades() {
  el.shadeGrid.innerHTML = '';
  SHADES.filter(s => state.family === 'all' || s.family === state.family).forEach(s => {
    const b = document.createElement('button');
    b.type = 'button'; b.className = `shade f-${s.finish}`; b.style.setProperty('--c', s.color);
    b.title = `${s.name} (${s.finish})`; b.setAttribute('aria-label', b.title);
    b.dataset.color = s.color; b.dataset.finish = s.finish;
    b.addEventListener('click', () => { el.shadeName.textContent = s.name; setStyle({ color: s.color, finish: s.finish }); });
    b.addEventListener('mouseenter', () => { el.shadeName.textContent = s.name; });
    el.shadeGrid.appendChild(b);
  });
}
function syncUI() {
  const st = targetStyle();
  el.nailColor.value = st.color; el.nailColor2.value = st.color2;
  el.nailFinish.value = st.finish; el.nailArt.value = st.art;
  el.color2Wrap.classList.toggle('hidden', st.art === 'solid' || st.art === 'design');
  if (el.designGrid) el.designGrid.querySelectorAll('.design-tile').forEach(b => b.setAttribute('aria-pressed', String(st.art === 'design' ? b.dataset.design === st.pattern : b.dataset.design === '')));
  document.getElementById('lengthSeg')?.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.len === currentLength())));
  if (el.designName2) { const d = st.art === 'design' && DESIGNS.find(x => x.id === st.pattern); el.designName2.textContent = d ? d.name : "None"; }
  el.polishStrength.value = Math.round(state.opacity * 100);
  el.strengthValue.textContent = `${Math.round(state.opacity * 100)}%`;
  el.confidenceValue.textContent = `${el.detectionConfidence.value}%`;
  el.thresholdValue.textContent = `${el.maskThreshold.value}%`;
  el.boostValue.textContent = `${el.coverageBoost.value} px`;
  el.softnessValue.textContent = `${Number(el.edgeSoftness.value).toFixed(1)} px`;
  el.shadeFilters.querySelectorAll('.fchip').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.family === state.family)));
  el.shadeGrid.querySelectorAll('.shade').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.color === st.color && b.dataset.finish === st.finish)));
  el.fingerTargets.querySelectorAll('.ftarget').forEach(b => {
    const k = b.dataset.target, sel = String(state.target) === k;
    b.setAttribute('aria-pressed', String(sel));
    b.querySelector('i').style.setProperty('--c', k === 'all' ? state.base.color : styleFor(Number(k)).color);
  });
  el.compareWrap.classList.toggle('hidden', !state.compare);
}
function syncAi() {
  const oldConfidence=ai.confidence, oldThreshold=ai.threshold;
  ai.confidence = Number(el.detectionConfidence.value) / 100;
  ai.threshold = Number(el.maskThreshold.value) / 100;
  ai.boost = Number(el.coverageBoost.value);
  ai.soft = Number(el.edgeSoftness.value);
  ai.showMask = el.showMask.value === 'yes';
  syncUI(); refreshBookLink(); requestRender();
  if(state.mode==='photo' && (oldConfidence!==ai.confidence || oldThreshold!==ai.threshold))queuePhotoMasks();
}
function setAiState(kind, title, detail = '') {
  if(kind==='error')aiPhase='error';
  el.aiStatus.textContent=title;el.aiMetrics.textContent=detail;el.aiStatusDot.className=`ar-status-dot ${kind}`;
  updateRuntimeStatus();
}
let runtimeStatus, retryModel;
function updateRuntimeStatus(){
  if(!runtimeStatus)return;
  const status=aiReady ? `${usingGpu?'GPU':'CPU worker'} · ${liveFps} fps · ${el.inferenceTime.textContent}` :
      aiPhase==='error' ? 'AI unavailable — retry loading or use a photo after retrying.' :
      aiPhase==='starting' ? 'Preparing AI on this device…' : (downloadDetail || 'Loading AI…');
  runtimeStatus.textContent=`AR ${AR_BUILD} · ${MOBILE?'Mobile':'Desktop'} · ${status}`;
  retryModel.hidden=aiPhase!=='error';retryModel.disabled=aiBusy;
}
function setupRuntimeStatus(){
  runtimeStatus=document.createElement('p');runtimeStatus.id='arRuntimeStatus';runtimeStatus.hidden=true; // build/GPU/fps line is developer-only
  runtimeStatus.style.cssText='font-size:13px;line-height:1.5;margin:10px 0;overflow-wrap:anywhere';
  retryModel=document.createElement('button');retryModel.type='button';retryModel.textContent='Retry AI loading';retryModel.hidden=true;
  el.startBtn.parentNode.appendChild(runtimeStatus);el.startBtn.parentNode.appendChild(retryModel);
  retryModel.onclick=async()=>{
    if(aiBusy||aiPhase!=='error')return;
    worker?.terminate();worker=null;workerReply=null;
    const old=session;session=null;await old?.release?.();
    aiReady=false;aiPromise=null;modelBuffer=null;components=[];epoch++;
    await loadAiModel();
    if(aiReady&&state.mode==='photo')queuePhotoMasks();
  };
  updateRuntimeStatus();
}
const MODEL_CACHE='omg-nail-model-seg768-v1';
async function downloadModel(){
  const key=new URL(MODEL_PATH,location.href).href;
  let cache;
  try{cache=await caches.open(MODEL_CACHE);const hit=await cache.match(key);if(hit){downloadDetail='Loading saved AI model…';updateRuntimeStatus();return {buffer:await hit.arrayBuffer(),cache,key};}}catch(_){}
  const abort=new AbortController();let timer;
  const touch=()=>{clearTimeout(timer);timer=setTimeout(()=>abort.abort(),45000);};
  const deadline=setTimeout(()=>abort.abort(),600000);touch();
  try{
    const res=await fetch(MODEL_PATH,{cache:'force-cache',signal:abort.signal});
    if(!res.ok)throw new Error(`Model download returned HTTP ${res.status}`);
    const total=Number(res.headers.get('content-length'))||0;
    if(total>128*1048576)throw new Error('Unexpected model size');
    if(!res.body)return {buffer:await res.arrayBuffer(),cache,key};
    const reader=res.body.getReader(),chunks=[];let got=0,lastUpdate=0;
    for(;;){
      const {done,value}=await reader.read();if(done)break;
      touch();chunks.push(value);got+=value.length;
      if(got>128*1048576){abort.abort();throw new Error('Unexpected model size');}
      const now=performance.now();
      if(now-lastUpdate>200){
        lastUpdate=now;downloadDetail=`Downloading AI: ${(got/1048576).toFixed(1)}${total?' / '+(total/1048576).toFixed(1):''} MB`;
        el.aiMetrics.textContent=downloadDetail;updateRuntimeStatus();
        el.modelProgressBar.style.width=`${total?clamp(Math.round(got/total*82),3,82):10}%`;
      }
    }
    if(!got)throw new Error('Empty model download');
    const joined=new Uint8Array(got);let off=0;
    for(const c of chunks){joined.set(c,off);off+=c.length;}
    return {buffer:joined.buffer,cache,key};
  }finally{clearTimeout(timer);clearTimeout(deadline);}
}
function setGuide(text) { if (text !== lastGuide) { lastGuide = text; guideEl.textContent = text; } }
function flash(kind, text) { el.arMessage.className = `alert ${kind}`; el.arMessage.textContent = text; }

/* ------------------------------------------------------------------ AI model */
function loadAiModel() {
  if(aiPromise && aiPhase!=='error')return aiPromise;
  aiPhase='loading';downloadDetail='Downloading AI model…';
  el.modelProgressWrap.classList.remove('hidden');updateRuntimeStatus();
  aiPromise = (async () => {
    ort_ = window.ort;
    if (!ort_) { setAiState('error', 'AI runtime failed to load', 'Check your connection and refresh. Landmark fallback is available.'); return; }
    try {
      setAiState('loading', 'Loading AI nail model…', 'Downloading the segmentation model.');
      el.modelProgressBar.style.width = '3%';
      ort_.env.wasm.wasmPaths = ORT_BASE;
      ort_.env.wasm.numThreads = self.crossOriginIsolated ? Math.max(1, Math.min(2, navigator.hardwareConcurrency || 2)) : 1;
      ort_.env.wasm.proxy = false;     // keep WASM inference off the UI thread

      const downloaded=await downloadModel();
      modelBuffer=downloaded.buffer;
      aiPhase='starting';updateRuntimeStatus();
      el.modelProgressBar.style.width='85%';

      const create = providers => ort_.InferenceSession.create(modelBuffer, { executionProviders: providers, graphOptimizationLevel: 'all' });
      try {
        if (navigator.gpu) { session = await create(['webgpu']); usingGpu = true; }
        else await startCpu();
      } catch (gpuErr) {
        console.warn('WebGPU load failed; using WASM.', gpuErr);
        if(!navigator.gpu)throw gpuErr; usingGpu = false; await startCpu();
      }
      el.modelProgressBar.style.width = '100%'; aiReady = true;aiPhase='ready';
      // Cache only a model which successfully initialized. Cache failure must not disable AR.
      if(downloaded.cache)downloaded.cache.put(downloaded.key,new Response(modelBuffer,{headers:{'Content-Type':'application/octet-stream'}})).catch(()=>{});
      if(!usingGpu)modelBuffer=null;
      nextAiAllowedAt=0;lastAiRunAt=0;
      setTimeout(() => el.modelProgressWrap.classList.add('hidden'), 450);
      setAiState('ready', 'AI nail mask ready', usingGpu ? 'GPU acceleration enabled.' : 'Running in the browser on CPU (WASM).');
    } catch (err) {
      console.error('AI model load error:', err);aiReady=false;
      try{caches.open(MODEL_CACHE).then(c=>c.delete(new URL(MODEL_PATH,location.href).href)).catch(()=>{});}catch(_){}
      el.modelProgressWrap.classList.add('hidden');
      setAiState('error', 'AI nail model unavailable', 'Tap Retry AI loading. '+(err.name==='AbortError'?'The download stalled or timed out.':String(err.message||err)));
    }
  })();
  return aiPromise;
}
async function switchToWasm() {
  if (!usingGpu || !modelBuffer) return;
  usingGpu = false;
  try { const old=session;session=null;await old?.release?.();await startCpu();setAiState('ready','AI nail mask ready','CPU tracking runs in a background worker.'); }
  catch (e) { aiReady = false; setAiState('error', 'AI inference error', 'Refresh the page.'); }
}

/* ------------------------------------------------------------------ segmentation */
// Some phone GPUs run the model through WebGPU without an error but return empty or
// wrong output, so no nail is ever found. If WebGPU keeps finding nothing while a hand
// is visible, move to the CPU worker, which gives the same result on every device.
let gpuEmptyRuns=0;
function runAiSegmentation(source,handsLm,confidence,threshold,valid=()=>true,emptyLimit=3){
  const work=runQueue.then(async()=>{
    if(!valid())return [];
    let found;
    try{found=await segmentOnce(source,handsLm,confidence,threshold);}
    catch(e){if(!usingGpu)throw e;await switchToWasm();if(!worker||!valid())return [];return segmentOnce(source,handsLm,confidence,threshold);}
    if(usingGpu&&handsLm.length){
      if(found.length)gpuEmptyRuns=0;
      else if(++gpuEmptyRuns>=emptyLimit){
        gpuEmptyRuns=0;console.warn('WebGPU found no nails with a hand in view; using the CPU worker.');
        await switchToWasm();
        if(worker&&valid())found=await segmentOnce(source,handsLm,confidence,threshold);
      }
    }
    return found;
  });runQueue=work.catch(()=>{});return work;
}
async function segmentOnce(source, handsLm, confidence, threshold) {
  if (!session && !worker) return [];
  const { tensor, rgba, geometry } = preprocess(source);
  let out;
  try {
    const outs = worker ? (await workerCall({kind:'run',rgba},[rgba.buffer])).values : Object.values(out = await session.run({ [session.inputNames[0]]: tensor }));
    const pred = outs.find(t => t.dims.length === 3), protos = outs.find(t => t.dims.length === 4);
    if (!pred || !protos) throw new Error('Unexpected nail model outputs.');
    const kept = nms(decodeDetections(pred, confidence), NMS_THRESHOLD, MAX_DETECTIONS);
    const comps = [];
    for (const det of kept) { const c = buildMask(det, protos, geometry, source.width, source.height, threshold); if (c) comps.push(c); }
    return assignAll(comps, handsLm, source.width, source.height);
  } finally {
    tensor?.dispose?.();
    if (out) for (const o of Object.values(out)) o.dispose?.();
  }
}
let gpuInput;
function preprocess(src) {
  const W = src.width, H = src.height, scale = Math.min(MODEL_SIZE / W, MODEL_SIZE / H);
  const nw = Math.round(W * scale), nh = Math.round(H * scale);
  const left = Math.floor((MODEL_SIZE - nw) / 2), top = Math.floor((MODEL_SIZE - nh) / 2);
  mctx.setTransform(1, 0, 0, 1, 0, 0);
  mctx.fillStyle = 'rgb(114,114,114)'; mctx.fillRect(0, 0, MODEL_SIZE, MODEL_SIZE);
  mctx.drawImage(src, 0, 0, W, H, left, top, nw, nh);
  const rgba_ = mctx.getImageData(0, 0, MODEL_SIZE, MODEL_SIZE).data, plane = MODEL_SIZE * MODEL_SIZE;
  const geometry={left,top,nw,nh};
  if(worker)return {rgba:rgba_,geometry};
  const input=gpuInput??=new Float32Array(plane*3);
  for (let p = 0, i = 0; p < plane; p++, i += 4) { input[p] = rgba_[i] / 255; input[plane + p] = rgba_[i + 1] / 255; input[plane * 2 + p] = rgba_[i + 2] / 255; }
  return { tensor: new ort_.Tensor('float32', input, [1, 3, MODEL_SIZE, MODEL_SIZE]), geometry: { left, top, nw, nh } };
}
function decodeDetections(pred, confidence) {
  const d = pred.dims, data = pred.data; let cf, anchors;
  if (d[1] === 37) { cf = true; anchors = d[2]; } else if (d[2] === 37) { cf = false; anchors = d[1]; }
  else throw new Error(`Unexpected prediction shape: ${d.join('×')} (expects a 1-class YOLOv8-seg model).`);
  const read = (a, c) => (cf ? data[c * anchors + a] : data[a * 37 + c]);
  const cand = [];
  for (let a = 0; a < anchors; a++) {
    const score = read(a, 4);
    if (!(score >= confidence)) continue;
    const cx = read(a, 0), cy = read(a, 1), w = read(a, 2), h = read(a, 3);
    if (![cx, cy, w, h].every(Number.isFinite) || w <= 1 || h <= 1) continue;
    const coeffs = new Float32Array(32);
    for (let c = 0; c < 32; c++) coeffs[c] = read(a, 5 + c);
    cand.push({ score, x1: cx - w / 2, y1: cy - h / 2, x2: cx + w / 2, y2: cy + h / 2, coeffs });
  }
  cand.sort((a, b) => b.score - a.score);
  return cand.slice(0, 300);
}
function boxIou(a, b) {
  const iw = Math.max(0, Math.min(a.x2, b.x2) - Math.max(a.x1, b.x1)), ih = Math.max(0, Math.min(a.y2, b.y2) - Math.max(a.y1, b.y1)), inter = iw * ih;
  return inter / Math.max((a.x2 - a.x1) * (a.y2 - a.y1) + (b.x2 - b.x1) * (b.y2 - b.y1) - inter, 1e-8);
}
function nms(c, thr, max) { const k = []; for (const x of c) { if (k.some(e => boxIou(x, e) > thr)) continue; k.push(x); if (k.length >= max) break; } return k; }

/* Builds a soft-alpha mask crop (frame coordinates) for one detection. */
function buildMask(det, protos, geom, W, H, threshold) {
  const d = protos.dims, data = protos.data; let protoH, protoW, cf = true;
  if (d[1] === 32) { protoH = d[2]; protoW = d[3]; } else if (d[3] === 32) { protoH = d[1]; protoW = d[2]; cf = false; }
  else throw new Error(`Unexpected prototype shape: ${d.join('×')}`);
  const sx = MODEL_SIZE / protoW, sy = MODEL_SIZE / protoH, plane = protoW * protoH;
  const px1 = clamp(Math.floor(det.x1 / sx), 0, protoW), px2 = clamp(Math.ceil(det.x2 / sx), 0, protoW);
  const py1 = clamp(Math.floor(det.y1 / sy), 0, protoH), py2 = clamp(Math.ceil(det.y2 / sy), 0, protoH);
  const rw = px2 - px1, rh = py2 - py1;
  if (rw < 2 || rh < 2) return null;

  const t = clamp(threshold, .05, .95), L0 = Math.log(t / (1 - t)), RAMP = 1.6;
  smallCanvas.width = rw; smallCanvas.height = rh;
  const img = sctx.createImageData(rw, rh), px = img.data, co = det.coeffs; let solid = 0;
  for (let y = 0; y < rh; y++) for (let x = 0; x < rw; x++) {
    const p = (py1 + y) * protoW + (px1 + x); let logit = 0;
    if (cf) for (let c = 0; c < 32; c++) logit += co[c] * data[c * plane + p];
    else for (let c = 0; c < 32; c++) logit += co[c] * data[p * 32 + c];
    const a = clamp((logit - L0) / (2 * RAMP) + 0.5, 0, 1);     // soft edge instead of a hard threshold
    if (a > .5) solid++;
    const i = (y * rw + x) * 4; px[i] = px[i + 1] = px[i + 2] = 255; px[i + 3] = a * 255;
  }
  if (solid < 8) return null;
  sctx.putImageData(img, 0, 0);

  const fx = p => ((p * sx - geom.left) / geom.nw) * W, fy = p => ((p * sy - geom.top) / geom.nh) * H;
  const rx1 = fx(px1), rx2 = fx(px2), ry1 = fy(py1), ry2 = fy(py2);
  const x0 = Math.floor(rx1) - MASK_PAD, y0 = Math.floor(ry1) - MASK_PAD;
  const cw = Math.ceil(rx2) - Math.floor(rx1) + 2 * MASK_PAD, ch = Math.ceil(ry2) - Math.floor(ry1) + 2 * MASK_PAD;
  const raw = mk(cw, ch), rc = raw.getContext('2d');
  rc.imageSmoothingEnabled = true; rc.imageSmoothingQuality = 'high';
  rc.drawImage(smallCanvas, 0, 0, rw, rh, rx1 - x0, ry1 - y0, rx2 - rx1, ry2 - ry1);
  return { raw, x: x0, y: y0, w: cw, h: ch, cx: (rx1 + rx2) / 2, cy: (ry1 + ry2) / 2, score: det.score };
}

/* Global (not greedy-by-score) matching of masks to fingers. */
function palmRoll(lm,W,H){
  const a=lm[5], b=lm[17];
  return Math.atan2(((b.z||0)-(a.z||0))*W, Math.max(1, Math.hypot((b.x-a.x)*W,(b.y-a.y)*H)));
}
function assignAll(comps, handsLm, W, H) {
  const pairs = [];
  comps.forEach((c, ci) => handsLm.forEach((lm, hi) => FINGERS.forEach((f, fi) => {
    const tip = toPx(lm[f.tip], W, H), dip = toPx(lm[f.dip], W, H), upper = dist(tip, dip);
    if(upper<4)return;
    const dx=c.cx-tip.x,dy=c.cy-tip.y,ux=(tip.x-dip.x)/upper,uy=(tip.y-dip.y)/upper;
    const along=dx*ux+dy*uy, across=Math.abs(dx*uy-dy*ux);
    // Gate across the finger more tightly than along it. Allow extensions beyond the tip.
    if(across>Math.max(9,upper*(f.thumb ? .95 : .78)) || along < -1.25*upper || along>1.5*upper)return;
    const cost=Math.hypot(along+.22*upper,1.6*across)/upper+.08*(1-c.score);
    pairs.push({ci,hi,fi,n:cost,tip,dip});
  })));
  pairs.sort((a, b) => a.n - b.n);
  const usedC = new Set(), usedF = new Set(), out = [];
  for (const p of pairs) {
    const key = `${p.hi}:${p.fi}`;
    if (usedC.has(p.ci) || usedF.has(key)) continue;
    usedC.add(p.ci); usedF.add(key);
    const c = comps[p.ci];
    Object.assign(c, { id: p.hi*5+p.fi+1, handIndex: p.hi, fingerIndex: p.fi, tip: p.tip, dip: p.dip, roll:palmRoll(handsLm[p.hi],W,H), axisAngle: Math.atan2(p.tip.y - p.dip.y, p.tip.x - p.dip.x) });
    out.push(c);
  }
  return out;
}

// Map a previous mask center into this fingertip's new pose. Only smooth small
// segmentation changes; never drag an old center through a large hand movement.
function steadyCenter(c, prev){
  if(!prev)return c;
  const oldLength=dist(prev.tip,prev.dip),len=dist(c.tip,c.dip);
  if(oldLength<4||len<4)return c;
  const k=len/oldLength,angle=normAngle(c.axisAngle-prev.axisAngle);
  if(k<.75||k>1.33||Math.abs(angle)>.55)return c;
  const dx=prev.cx-prev.tip.x,dy=prev.cy-prev.tip.y;
  const ex=c.tip.x+k*(dx*Math.cos(angle)-dy*Math.sin(angle))-c.cx;
  const ey=c.tip.y+k*(dx*Math.sin(angle)+dy*Math.cos(angle))-c.cy;
  if(Math.hypot(ex,ey)>Math.min(8,.25*len))return c;
  c.x+=ex*.4;c.y+=ey*.4;c.cx+=ex*.4;c.cy+=ey*.4;return c;
}
// Sample camera pixels BEFORE painting. The detector supplies the contour;
// landmarks place it on each new frame. Texture can refine placement only
// within a small neighborhood of that same finger, never elsewhere on the hand.
const probe=mk(), probeCtx=probe.getContext('2d',{willReadFrequently:true});
let clean=null, recoveryRequested=false;
function readProbe(src){
  const k=Math.min(1,256/Math.max(src.width,src.height)), w=Math.max(1,Math.round(src.width*k)),h=Math.max(1,Math.round(src.height*k));
  if(probe.width!==w)probe.width=w;if(probe.height!==h)probe.height=h;
  probeCtx.drawImage(src,0,0,w,h);
  return {data:probeCtx.getImageData(0,0,w,h).data,w,h,kx:w/src.width,ky:h/src.height};
}
function gray(p,x,y){
  const u=Math.round(x*p.kx),v=Math.round(y*p.ky);
  if(u<0||v<0||u>=p.w||v>=p.h)return NaN;
  const i=4*(u+v*p.w);return (p.data[i]+2*p.data[i+1]+p.data[i+2])*.25;
}
function makeTemplate(c,p){
  if(!p)return null;
  const step=clamp(Math.min(c.w-2*MASK_PAD,c.h-2*MASK_PAD)/4,2,9);
  const vals=[];let sum=0,sq=0;
  for(let y=-2;y<=2;y++)for(let x=-2;x<=2;x++){
    const v=gray(p,c.cx+x*step,c.cy+y*step);if(!Number.isFinite(v))return null;
    vals.push(v);sum+=v;sq+=v*v;
  }
  const energy=sq-sum*sum/25;if(energy<25*16)return null;
  return {step,vals:vals.map(v=>v-sum/25),energy};
}
function textureLock(c,p,pose){
  if(!p||!c.ref)return null;
  const {step,vals,energy}=c.ref,co=Math.cos(pose.rot)*pose.s,si=Math.sin(pose.rot)*pose.s;
  const cx=pose.tip.x+co*(c.cx-c.tip.x)-si*(c.cy-c.tip.y),cy=pose.tip.y+si*(c.cx-c.tip.x)+co*(c.cy-c.tip.y);
  const r=Math.min(6, Math.max(2,.18*dist(c.tip,c.dip)*pose.s));
  let best=-2,runner=-2,bx=0,by=0;
  for(const dx of [0,-r,r])for(const dy of [0,-r,r]){
    let n=0,sum=0,sq=0,dot=0;
    for(let y=-2;y<=2;y++)for(let x=-2;x<=2;x++){
      const v=gray(p,cx+dx+(co*x-si*y)*step,cy+dy+(si*x+co*y)*step);
      sum+=v;sq+=v*v;dot+=vals[n++]*v;
    }
    const e=sq-sum*sum/25, score=e>25*12?dot/Math.sqrt(e*energy):-2;
    if(score>best){runner=best;best=score;bx=dx;by=dy;}else if(score>runner)runner=score;
  }
  if(best<.73)return null;
  const distinct=best-runner>.045;
  return {x:distinct?bx*.65:0,y:distinct?by*.65:0,strong:best>.86&&(distinct||(!bx&&!by))};
}
// Prefer the current measured landmark on motion. Low-pass smoothing is useful
// only inside the deadband; cap the amount of on-screen trailing in pixels.
function followMeasured(raw,now,W,H){
  const low=smoothLandmarks(raw,now);
  return low.map((p,i)=>{
    const z=raw[i],dx=(p.x-z.x)*W,dy=(p.y-z.y)*H;
    const k=Math.min(1,Math.max(.7,.0016*Math.min(W,H))/Math.max(.001,Math.hypot(dx,dy)));
    return {x:z.x+k*(p.x-z.x),y:z.y+k*(p.y-z.y),z:p.z};
  });
}
function continuity(c,now,e,match){
  if(c.missedAt==null)return 1;
  const elapsed=now-c.missedAt;
  const bridge=match?.strong?1500:e>=.60?Math.max(550,Math.min(950,nextAiDelay*1.55)):280;
  return clamp((bridge+180-elapsed)/180,0,1);
}
function usableObservation(c, lm, W, H, elapsed) {
  if (!lm || elapsed > 8000) return false;
  const pose = poseFor(c,lm,W,H);
  if (!pose) return false;
  const palm = Math.max(16,dist(toPx(lm[0],W,H),toPx(lm[9],W,H)));
  return dist(c.tip,pose.tip) < palm*.65 && Math.abs(pose.rot) < .7;
}
function scheduleAi(handsLm, W, H, persistent = false) {
  aiBusy = true;
  el.inferenceTime.textContent = 'AI: processing…';
  updateRuntimeStatus();
  if (inferCanvas.width !== W) inferCanvas.width = W;
  if (inferCanvas.height !== H) inferCanvas.height = H;
  ictx.drawImage(frameCanvas, 0, 0, W, H);          // frame *before* any polish is painted
  const observed=clean;
  const snap = handsLm.map(cloneLandmarks), started = performance.now(), myEpoch = epoch;
  runAiSegmentation(inferCanvas, snap, ai.confidence, ai.threshold,()=>myEpoch===epoch && state.mode==='live').then(found => {
    const now = performance.now(), elapsed = now - started;
    nextAiAllowedAt=now+inferenceRest(elapsed);
    nextAiDelay = clamp(elapsed + 80, AI_INTERVAL_MS, 1400);
    maskHold = clamp(nextAiDelay * 2.5 + 350, MASK_HOLD_MS, 2600);
    el.inferenceTime.textContent = `AI: ${Math.round(elapsed)} ms`;
    if (myEpoch !== epoch || state.mode !== 'live') return;
    // Reject old observations after a large pose change, not merely because the device was slow.
    found = found.filter(c => usableObservation(c, live.lastLm, W, H, elapsed));
    const keys = new Set(found.map(c => `${c.handIndex}:${c.fingerIndex}`));
    found.forEach(c=>{c.ref=makeTemplate(c,observed);});
    const kept = components.filter(c => !keys.has(`${c.handIndex}:${c.fingerIndex}`) && now - (c.receivedAt ?? c.detectedAt) < maskHold).map(c=>{c.missedAt??=now;return c;});
    components = found.map(c => ({ ...steadyCenter(c,components.find(p=>p.id===c.id && started-p.detectedAt<maskHold)), detectedAt: started, receivedAt: now })).concat(kept);
    el.inferenceTime.textContent = `AI: ${Math.round(elapsed)} ms`;
    if (found.length) setAiState('ready', 'AI nail mask active', `${found.length} nail region${found.length === 1 ? '' : 's'} matched to your fingers.`);
    else if (kept.length) setAiState('ready', 'Tracking previous nail masks', 'Keep your nails facing the camera.');
    else setAiState('warning', 'No nail mask found', 'Move closer, use front lighting, or lower Detection Confidence slightly.');
  }).catch(err => {
    console.error('AI inference error:', err);
    nextAiAllowedAt=performance.now()+2000;
    if(myEpoch!==epoch)return;aiReady=false; setAiState('error', 'AI inference error', 'Refresh the page if the model stops responding.');
  }).finally(() => { aiBusy = false; });
}

/* ------------------------------------------------------------------ per-nail pipeline */
function ensureMask(c) {
  const shape = currentShape();
  const len = currentLength(), key = `${ai.boost}|${ai.soft}|${shape}|${len}`;
  if (c.maskKey === key && c.mask) return;
  const w = c.raw.width, h = c.raw.height;
  tmpCanvas.width = w; tmpCanvas.height = h;
  tctx.setTransform(1, 0, 0, 1, 0, 0); tctx.globalCompositeOperation = 'source-over'; tctx.clearRect(0, 0, w, h);
  if (ai.boost <= 0) tctx.drawImage(c.raw, 0, 0);
  else for (let y = -ai.boost; y <= ai.boost; y++) for (let x = -ai.boost; x <= ai.boost; x++)
    if (x * x + y * y <= ai.boost * ai.boost + 0.5) tctx.drawImage(c.raw, x, y);   // dilation, once per mask

  if (!c.mask || c.maskPad) { c.mask = mk(w, h); c.maskCtx = c.mask.getContext('2d', { willReadFrequently: true }); c.maskPad = 0; }
  const m = c.maskCtx; m.setTransform(1, 0, 0, 1, 0, 0); m.clearRect(0, 0, w, h);
  if (ai.soft > 0 && SUPPORTS_FILTER) { m.filter = `blur(${ai.soft}px)`; m.drawImage(tmpCanvas, 0, 0); m.filter = 'none'; }
  else if (ai.soft > 0) {                                                          // Safari fallback: down/up-sample blur
    const k = Math.max(.3, 1 / (1 + ai.soft * .6)), sw = Math.max(2, Math.round(w * k)), sh = Math.max(2, Math.round(h * k));
    smallCanvas.width = sw; smallCanvas.height = sh; sctx.imageSmoothingEnabled = true; sctx.drawImage(tmpCanvas, 0, 0, sw, sh);
    m.imageSmoothingEnabled = true; m.drawImage(smallCanvas, 0, 0, sw, sh, 0, 0, w, h);
  } else m.drawImage(tmpCanvas, 0, 0);

  // extent of the nail along (u) and across (v) the finger axis — drives french tips, ombré, shine
  const data = m.getImageData(0, 0, w, h).data, cx = w / 2, cy = h / 2, ca = Math.cos(c.axisAngle), sa = Math.sin(c.axisAngle);
  let umin = 1e9, umax = -1e9, vmin = 1e9, vmax = -1e9;
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    if (data[(y * w + x) * 4 + 3] < 128) continue;
    const dx = x - cx, dy = y - cy, u = dx * ca + dy * sa, v = -dx * sa + dy * ca;
    if (u < umin) umin = u; if (u > umax) umax = u; if (v < vmin) vmin = v; if (v > vmax) vmax = v;
  }
  if (umax < umin) { umin = -6; umax = 6; vmin = -6; vmax = 6; }
  c.ext = { umin, umax, vmin, vmax, cx, cy };
  if (shape !== 'natural' || NATURAL_EXTEND[len] > 0) shapeMask(c, shape, len);
  c.maskKey = key; c.baseKey = null;
  ({ umin, umax, vmin, vmax } = c.ext);
  const r = rng(c.id * 7919 + 13), L = umax - umin, Wd = vmax - vmin, n = clamp(Math.round(L * Wd / 22), 14, 60);
  c.sparkles = Array.from({ length: n }, () => ({ u: lerp(umin, umax, r()), v: lerp(vmin, vmax, r()), r: .7 + r() * .9, ph: r() * 6.28, hue: Math.floor(r() * 3) }));
}

/* Nail shapes: keep the real cuticle half of the AI mask and give the free edge the chosen shape.
   Longer shapes (almond, stiletto, ballerina) extend past the real tip like a nail extension. */
const SHAPE_EXTEND = { square: .12, round: .14, oval: .2, almond: .34, coffin: .42, stiletto: .55 };
function currentShape() { return el.nailShape?.value || 'natural'; }
function shapeMask(c, shape, len = 'medium') {
  const e = c.ext, L = e.umax - e.umin, Wd = e.vmax - e.vmin;
  if (L < 4 || Wd < 4) return;
  const ext = L * (shape === 'natural' ? NATURAL_EXTEND[len] : (SHAPE_EXTEND[shape] ?? .2) * LENGTHS[len]), pad = Math.ceil(ext + 6);
  if (shape === 'natural') shape = 'oval';                                         // natural nail grown out: soft oval free edge
  const w = c.mask.width + pad * 2, h = c.mask.height + pad * 2, out = mk(w, h), o = out.getContext('2d', { willReadFrequently: true });
  const keepTo = e.umin + L * .55, from = e.umin + L * .45, to = e.umax + ext, vm = (e.vmin + e.vmax) / 2, hw = Wd / 2;
  o.save(); o.translate(e.cx + pad, e.cy + pad); o.rotate(c.axisAngle);            // +u = toward the fingertip
  o.beginPath(); o.rect(e.umin - 8, e.vmin - 8, keepTo - e.umin + 8, Wd + 16); o.clip();
  o.rotate(-c.axisAngle); o.translate(-(e.cx + pad), -(e.cy + pad)); o.drawImage(c.mask, pad, pad);
  o.restore();
  o.save(); o.translate(e.cx + pad, e.cy + pad); o.rotate(c.axisAngle); o.fillStyle = '#000';
  freeEdgePath(o, shape, from, to, vm, hw); o.fill(); o.restore();
  c.mask = out; c.maskCtx = o; c.maskPad = pad;
  c.ext = { umin: e.umin, umax: to, vmin: e.vmin, vmax: e.vmax, cx: e.cx + pad, cy: e.cy + pad };
}
/* Outline in finger coordinates: u runs from the middle of the nail (from) to the new tip (to). */
function freeEdgePath(o, shape, from, to, vm, hw) {
  const len = to - from, top = vm - hw, bot = vm + hw;
  o.beginPath(); o.moveTo(from, top);
  if (shape === 'square') { o.lineTo(to - len * .06, top); o.quadraticCurveTo(to, top, to, top + hw * .25); o.lineTo(to, bot - hw * .25); o.quadraticCurveTo(to, bot, to - len * .06, bot); }
  else if (shape === 'round') { o.lineTo(to - hw * .9, top); o.bezierCurveTo(to - hw * .2, top, to, vm - hw * .45, to, vm); o.bezierCurveTo(to, vm + hw * .45, to - hw * .2, bot, to - hw * .9, bot); }
  else if (shape === 'oval') { o.lineTo(from + len * .35, top); o.bezierCurveTo(from + len * .8, top + hw * .05, to, vm - hw * .55, to, vm); o.bezierCurveTo(to, vm + hw * .55, from + len * .8, bot - hw * .05, from + len * .35, bot); }
  else if (shape === 'almond') { o.lineTo(from + len * .3, top); o.bezierCurveTo(from + len * .72, top + hw * .12, to - len * .06, vm - hw * .22, to, vm); o.bezierCurveTo(to - len * .06, vm + hw * .22, from + len * .72, bot - hw * .12, from + len * .3, bot); }
  else if (shape === 'stiletto') { o.lineTo(from + len * .22, top); o.bezierCurveTo(from + len * .55, top + hw * .2, to - len * .15, vm - hw * .1, to, vm); o.bezierCurveTo(to - len * .15, vm + hw * .1, from + len * .55, bot - hw * .2, from + len * .22, bot); }
  else if (shape === 'coffin') { o.lineTo(from + len * .3, top); o.lineTo(to, vm - hw * .42); o.lineTo(to, vm + hw * .42); o.lineTo(from + len * .3, bot); }
  else { o.lineTo(to, top); o.lineTo(to, bot); }
  o.lineTo(from, bot); o.closePath();
}

function ensureBase(c, st) {
  const img = st.art === 'design' ? designImage(st.pattern) : null;
  const key = [st.color, st.color2, st.finish, st.art, st.pattern, !!img, c.maskKey].join('|');
  if (c.baseKey === key && c.base) return;
  const w = c.mask.width, h = c.mask.height, e = c.ext;
  if (!c.base || c.base.width !== w || c.base.height !== h) { c.base = mk(w, h); c.baseCtx = c.base.getContext('2d'); }
  const b = c.baseCtx; b.setTransform(1, 0, 0, 1, 0, 0); b.globalCompositeOperation = 'source-over'; b.globalAlpha = 1; b.clearRect(0, 0, w, h);
  b.save(); b.translate(e.cx, e.cy); b.rotate(c.axisAngle);          // +u = toward the fingertip
  const u0 = e.umin - 4, u1 = e.umax + 4, v0 = e.vmin - 4, v1 = e.vmax + 4, L = e.umax - e.umin, Wd = e.vmax - e.vmin, col = st.color;
  const rect = () => b.fillRect(u0, v0, u1 - u0, v1 - v0);

  if (st.finish === 'chrome') {
    const g = b.createLinearGradient(u0, 0, u1, 0);
    [[0, lighten(col, .55)], [.2, col], [.42, darken(col, .5)], [.62, lighten(col, .4)], [.82, col], [1, lighten(col, .65)]].forEach(([o, cc]) => g.addColorStop(o, cc));
    b.fillStyle = g;
  } else if (st.art === 'ombre') {
    const g = b.createLinearGradient(u0, 0, u1, 0); g.addColorStop(0, col); g.addColorStop(1, st.color2); b.fillStyle = g;
  } else b.fillStyle = st.finish === 'cateye' ? darken(col, .18) : col;
  rect();
  if (img) {                                                         // salon design photo: image top -> fingertip (+u)
    b.save(); b.translate((u0 + u1) / 2, (v0 + v1) / 2); b.rotate(Math.PI / 2);
    b.drawImage(img, -(v1 - v0) / 2, -(u1 - u0) / 2, v1 - v0, u1 - u0); b.restore();
  }

  if (st.art === 'french' && !img) {                                 // smile-line tip
    const xb = e.umax - L * .27, k = Wd * .12;
    b.fillStyle = st.color2; b.beginPath(); b.moveTo(xb, v0); b.quadraticCurveTo(xb - 2 * k, (v0 + v1) / 2, xb, v1); b.lineTo(u1, v1); b.lineTo(u1, v0); b.closePath(); b.fill();
  }
  if (st.finish === 'pearl') {
    const g = b.createLinearGradient(u0, v0, u1, v1);
    g.addColorStop(0, rgba(hueShift(col, -30), .38)); g.addColorStop(.5, 'rgba(255,255,255,.22)'); g.addColorStop(1, rgba(hueShift(col, 30), .38)); b.fillStyle = g; rect();
  } else if (st.finish === 'holo') {
    const g = b.createLinearGradient(u0, v0, u1, v1); for (let i = 0; i <= 6; i++) g.addColorStop(i / 6, `hsla(${i * 60},90%,72%,.22)`); b.fillStyle = g; rect();
  } else if (st.finish === 'glitter') {
    const pal = ['#ffffff', lighten(col, .7), '#ffe7a8'];
    for (const s of c.sparkles) { b.fillStyle = rgba(pal[s.hue], .85); b.beginPath(); b.arc(s.u, s.v, s.r, 0, 6.283); b.fill(); }
  }
  // curvature (across) + cuticle shading (along)
  const cg = b.createLinearGradient(0, v0, 0, v1);
  cg.addColorStop(0, 'rgba(0,0,0,.20)'); cg.addColorStop(.2, 'rgba(0,0,0,.04)'); cg.addColorStop(.5, 'rgba(255,255,255,.07)'); cg.addColorStop(.8, 'rgba(0,0,0,.05)'); cg.addColorStop(1, 'rgba(0,0,0,.22)');
  b.fillStyle = cg; rect();
  const ag = b.createLinearGradient(u0, 0, u1, 0); ag.addColorStop(0, 'rgba(0,0,0,.12)'); ag.addColorStop(.25, 'rgba(0,0,0,0)'); b.fillStyle = ag; rect();
  b.restore();
  b.globalCompositeOperation = 'destination-in'; b.drawImage(c.mask, 0, 0); b.globalCompositeOperation = 'source-over';
  c.baseKey = key;
}

function streak(s, e, center, half, alpha) {
  const g = s.createLinearGradient(0, e.vmin, 0, e.vmax), lo = clamp(center - half, 0, 1), hi = clamp(center + half, 0, 1), mid = clamp(center, lo, hi);
  g.addColorStop(0, 'rgba(255,255,255,0)'); g.addColorStop(lo, 'rgba(255,255,255,0)'); g.addColorStop(mid, `rgba(255,255,255,${alpha})`); g.addColorStop(hi, 'rgba(255,255,255,0)'); g.addColorStop(1, 'rgba(255,255,255,0)');
  s.fillStyle = g; s.fillRect(e.umin - 5, e.vmin - 5, e.umax - e.umin + 10, e.vmax - e.vmin + 10);
}
function bandU(s, e, center, half, color, alpha) {
  const g = s.createLinearGradient(e.umin, 0, e.umax, 0), lo = clamp(center - half, 0, 1), hi = clamp(center + half, 0, 1), mid = clamp(center, lo, hi);
  g.addColorStop(0, rgba(color, 0)); g.addColorStop(lo, rgba(color, 0)); g.addColorStop(mid, rgba(color, alpha)); g.addColorStop(hi, rgba(color, 0)); g.addColorStop(1, rgba(color, 0));
  s.fillStyle = g; s.fillRect(e.umin - 5, e.vmin - 5, e.umax - e.umin + 10, e.vmax - e.vmin + 10);
}

/* Cached base + a cheap per-frame highlight pass (moves with finger rotation / tilt). */
function composeNail(c, st, pose, now) {
  if (!SHINY.has(st.finish)) return c.base;
  const w = c.base.width, h = c.base.height, e = c.ext, Wd = e.vmax - e.vmin, L = e.umax - e.umin;
  if (!c.scratch || c.scratch.width !== w || c.scratch.height !== h) { c.scratch = mk(w, h); c.scratchCtx = c.scratch.getContext('2d'); }
  const s = c.scratchCtx; s.setTransform(1, 0, 0, 1, 0, 0); s.globalCompositeOperation = 'source-over'; s.globalAlpha = 1; s.clearRect(0, 0, w, h); s.drawImage(c.base, 0, 0);
  s.globalCompositeOperation = 'source-atop'; s.globalAlpha=pose.shine; s.translate(e.cx, e.cy); s.rotate(c.axisAngle);
  const shift = .18 * Math.sin(pose.rot) + .12 * pose.tilt + .23 * Math.sin(pose.roll) - .14, center = clamp(.5 + shift, .2, .8);

  switch (st.finish) {
    case 'glossy': {
      streak(s, e, center, .23, .26);
      const rx = e.umax - L * .24, ry = lerp(e.vmin, e.vmax, clamp(center - .16, .12, .5)), rad = Math.max(2, Wd * .17);
      const g = s.createRadialGradient(rx, ry, 0, rx, ry, rad); g.addColorStop(0, 'rgba(255,255,255,.55)'); g.addColorStop(1, 'rgba(255,255,255,0)'); s.fillStyle = g; s.fillRect(rx - rad, ry - rad, rad * 2, rad * 2);
      break;
    }
    case 'chrome': streak(s, e, center, .24, .5); streak(s, e, clamp(center + .3, .1, .95), .09, .3); break;
    case 'pearl': streak(s, e, center, .4, .17); break;
    case 'cateye': {
      const pu = clamp(.5 + shift * 1.6, .22, .78);
      bandU(s, e, pu, .3, lighten(st.color, .5), .22); bandU(s, e, pu, .075, lighten(st.color, .8), .9);
      break;
    }
    case 'glitter':
      streak(s, e, center, .25, .12);
      s.fillStyle = '#fff';
      for (const sp of c.sparkles) {
        let tw = Math.max(0, Math.sin(now / 260 + sp.ph)); tw = tw * tw * tw; if (tw < .06) continue;
        s.globalAlpha = tw*pose.shine; s.fillRect(sp.u - sp.r * 2.4, sp.v - .4, sp.r * 4.8, .8); s.fillRect(sp.u - .4, sp.v - sp.r * 2.4, .8, sp.r * 4.8);
      }
      s.globalAlpha = 1; break;
    case 'holo': {
      const ph = pose.rot * 1.5 + pose.tilt, g = s.createLinearGradient(e.umin, e.vmin, e.umax, e.vmax);
      for (let i = 0; i <= 6; i++) g.addColorStop(i / 6, `hsla(${(i * 60 + ph * 120 + 720) % 360},95%,70%,.34)`);
      s.fillStyle = g; s.fillRect(e.umin - 5, e.vmin - 5, L + 10, Wd + 10); streak(s, e, center, .2, .18); break;
    }
  }
  s.setTransform(1, 0, 0, 1, 0, 0); s.globalCompositeOperation = 'source-over';
  return c.scratch;
}

function poseFor(c, lm, W, H) {
  const f = FINGERS[c.fingerIndex], nt = toPx(lm[f.tip], W, H), nd = toPx(lm[f.dip], W, H);
  const ol = dist(c.tip, c.dip), nl = dist(nt, nd);
  if (ol < 4 || nl < 4) return null;
  const rot = normAngle(Math.atan2(nt.y - nd.y, nt.x - nd.x) - c.axisAngle);
  if (Math.abs(rot) > Math.PI * .55) return null;
  const tilt = clamp(((lm[f.tip].z || 0) - (lm[f.dip].z || 0)) / Math.max(.015, Math.hypot(lm[f.tip].x - lm[f.dip].x, lm[f.tip].y - lm[f.dip].y)), -1, 1);
  const roll=palmRoll(lm,W,H);
  const width=clamp(Math.cos(roll)/Math.max(.35,Math.cos(c.roll)),.65,1.25);
  return { tip: nt, width, roll, s: clamp(nl / ol, .68, 1.45), rot, tilt };
}

// Per-finger evidence, not just "hand present". No handedness or mirroring assumption.
const hiddenSince=Array(5).fill(-Infinity);
let pictureBounds=null;
function fingerExposure(lm,i,W,H){
  const f=FINGERS[i],tip=lm[f.tip],dip=lm[f.dip],pip=lm[f.pip],root=lm[f.thumb?1:f.tip-3];
  const vx=(tip.x-dip.x)*W,vy=(tip.y-dip.y)*H,distal=Math.hypot(vx,vy);
  const bx=(pip.x-root.x)*W,by=(pip.y-root.y)*H;
  // Thumb has a different joint layout: use the preceding thumb segment.
  const px=f.thumb?(dip.x-pip.x)*W:bx,py=f.thumb?(dip.y-pip.y)*H:by;
  const base=Math.hypot(px,py);
  const dz=((tip.z||0)-(dip.z||0))*W;
  const projection=distal/Math.max(1,Math.hypot(distal,dz));
  const turn=(vx*px+vy*py)/Math.max(1,distal*base);
  const palm=Math.hypot((lm[9].x-lm[0].x)*W,(lm[9].y-lm[0].y)*H);
  if(distal<3 || tip.x<0 || tip.x>1 || tip.y<0 || tip.y>1)return 0;
  // A reversed distal segment alone can still show a real nail.
  // Suppress it when the fingertip has also folded back toward the palm.
  const inward=palm>8 && Math.hypot((tip.x-lm[0].x)*W,(tip.y-lm[0].y)*H) <
      Math.hypot((root.x-lm[0].x)*W,(root.y-lm[0].y)*H)+palm*.12;
  const bend=inward && base>3 ? clamp((turn+.70)/.65,0,1):1;
  return Math.min(bend,clamp((projection-.18)/.55,0,1));
}
// Detect baked-in letterboxing in the clean frame, not in the painted preview.
// Require flat, paired black strips and a brighter interior; a dim frame alone is insufficient.
function blackBars(data,nx,ny,W,H){
  function edge(horizontal){
    const depth=horizontal?ny:nx,span=horizontal?nx:ny;
    function dark(row,outer){let hits=0;for(let j=0;j<span;j++){
      const k=4*(horizontal?row*nx+j:j*nx+row);
      if(Math.max(data[k],data[k+1],data[k+2])<=12)hits++;
    }return hits/span>=(outer ? .75 : .94);}
    let a=0,b=0;while(a<depth && dark(a,a===0))a++;while(b<depth&&dark(depth-1-b,b===0))b++;
    if(!a||!b||a+b>depth*.48||Math.abs(a-b)>2)return [0,0];
    return [a/depth,b/depth];
  }
  const [top,bottom]=edge(true),[left,right]=edge(false);
  return {x:left*W,y:top*H,w:(1-left-right)*W,h:(1-top-bottom)*H};
}
function drawNails(handsLm, now, W, H) {
  if (!handsLm.length) return 0;
  let drawn = 0; const visible=handsLm.map(()=>new Set());
  const exposure=handsLm.map(lm=>FINGERS.map((_,i)=>fingerExposure(lm,i,W,H)));
  const liveFrame=state.mode==='live';
  if(liveFrame)exposure[0].forEach((v,i)=>{if(v<.10)hiddenSince[i]=now;});
  const bounds=liveFrame&&pictureBounds?pictureBounds:{x:0,y:0,w:W,h:H};
  fctx.save();fctx.beginPath();fctx.rect(bounds.x,bounds.y,bounds.w,bounds.h);fctx.clip();
  if (state.compare) {                                    // only the "after" side gets polish
    const s = state.split / 100 * W; fctx.beginPath();
    if (state.mirror) fctx.rect(0, 0, W - s, H); else fctx.rect(s, 0, W - s, H);
    fctx.clip();
  }
  for (const c of components) {
    const lm = handsLm[c.handIndex]; if (!lm) continue;
    let fade = 1;
    if (!c.persistent) { const age = now - (c.receivedAt ?? c.detectedAt); if (age > maskHold) continue; fade = clamp((maskHold - age) / 350, 0, 1); }
    let e=exposure[c.handIndex][c.fingerIndex];
    if(e<.10)continue;
    const occluded=liveFrame && c.detectedAt<=hiddenSince[c.fingerIndex];
    
    fade*=e;if(fade<.08)continue;
    const pose = poseFor(c, lm, W, H); if (!pose) continue;
    const match=liveFrame && !live.missing ? textureLock(c,clean,pose) : null;
    if(occluded){
      // Reappearance must have fresh pixel evidence; never paint from landmarks alone.
      if(!(match?.strong && e>.78 && now-hiddenSince[c.fingerIndex]>65)){recoveryRequested=true;continue;}
    }
    if(liveFrame)fade*=continuity(c,now,e,match);
    if(fade<.08)continue;
    if(match){pose.tip={x:pose.tip.x+match.x,y:pose.tip.y+match.y};}
    const tip=pose.tip;
    if(tip.x<bounds.x||tip.y<bounds.y||tip.x>bounds.x+bounds.w||tip.y>bounds.y+bounds.h)continue;
    const edge=Math.max(.22,Math.cos(pose.roll))*e;
    pose.shine=.18+.82*edge;
    pose.width*=.72+.28*edge;
    ensureMask(c);
    let src, alpha;
    if (ai.showMask) {
      if (!c.diag || c.diag.width !== c.mask.width || c.diag.height !== c.mask.height) { c.diag = mk(c.mask.width, c.mask.height); }
      const d = c.diag.getContext('2d'); d.globalCompositeOperation = 'source-over'; d.clearRect(0, 0, c.diag.width, c.diag.height);
      d.fillStyle = 'rgb(20,255,90)'; d.fillRect(0, 0, c.diag.width, c.diag.height); d.globalCompositeOperation = 'destination-in'; d.drawImage(c.mask, 0, 0);
      src = c.diag; alpha = .92 * fade;
    } else {
      const st = styleFor(c.fingerIndex); ensureBase(c, st);
      src = composeNail(c, st, pose, now);
      alpha = fade * (st.finish === 'natural' ? st.opacity * .78 : st.opacity);
    }
    fctx.save(); fctx.globalAlpha = alpha;
    fctx.translate(pose.tip.x, pose.tip.y); fctx.rotate(pose.rot); fctx.scale(pose.s, pose.s); fctx.rotate(c.axisAngle); fctx.scale(1,pose.width); fctx.rotate(-c.axisAngle); fctx.translate(-c.tip.x, -c.tip.y);
    fctx.drawImage(src, c.x - (c.maskPad || 0), c.y - (c.maskPad || 0)); fctx.restore();
    drawn++; visible[c.handIndex].add(c.fingerIndex);
  }
  if((!guest && el.useFallback?.checked) && !ai.showMask)handsLm.forEach((lm,i)=>drawFallback(lm,W,H,visible[i],i,exposure[i],bounds));
  fctx.restore();
  return drawn;
}

/* ------------------------------------------------------------------ landmark fallback */
function drawFallback(lm, W, H, visible, handIndex, exposure,bounds) {
  const picked = el.nailShape?.value || 'almond', shape = picked === 'natural' ? 'almond' : picked, size = Number(el.nailSize?.value || 1), vOff = Number(el.verticalOffset?.value || 0);
  FINGERS.forEach((f, i) => {
    if(visible.has(i)||exposure[i]<.25)return;
    const tip = toPx(lm[f.tip], W, H), dip = toPx(lm[f.dip], W, H), pip = toPx(lm[f.pip], W, H);
    if(tip.x<bounds.x||tip.y<bounds.y||tip.x>bounds.x+bounds.w||tip.y>bounds.y+bounds.h)return;
    const dx = tip.x - dip.x, dy = tip.y - dip.y, up = Math.hypot(dx, dy); if (up < 5) return;
    const ux = dx / up, uy = dy / up;
    let w = dist(dip, pip) * .55 * size * f.wBoost, h = up * .95 * size * f.hBoost * ({ short: .85, medium: 1, long: 1.3 })[currentLength()];
    if (f.thumb) { w *= 1.15; h *= .9; }
    const tx = tip.x - ux * up * f.shift, ty = tip.y - uy * up * f.shift + vOff, ta = Math.atan2(dy, dx) + Math.PI / 2, sm = (state.mode==='photo'?{}:smoothNails[i]);
    if (!sm.ready) Object.assign(sm, { x: tx, y: ty, w, h, a: ta, ready: true });
    else { sm.x = lerp(sm.x, tx, .45); sm.y = lerp(sm.y, ty, .45); sm.w = lerp(sm.w, w, .35); sm.h = lerp(sm.h, h, .35); sm.a += normAngle(ta - sm.a) * .25; }
    const st = styleFor(i);
    fctx.save(); fctx.translate(sm.x, sm.y); fctx.rotate(sm.a); if (f.thumb) fctx.rotate(-.25);
    const g = fctx.createLinearGradient(0, -sm.h / 2, 0, sm.h / 2);
    g.addColorStop(0, lighten(st.color, st.finish === 'matte' ? .06 : .17)); g.addColorStop(.5, st.color); g.addColorStop(1, darken(st.color, .11));
    fctx.globalAlpha = st.opacity*exposure[i]; fctx.fillStyle = g; nailPath(fctx, sm.w, sm.h, shape); fctx.fill(); fctx.restore();
  });
}
function nailPath(c, w, h, shape) {
  c.beginPath();
  if (shape === 'square') { const r = w * .12; c.roundRect ? c.roundRect(-w / 2, -h / 2, w, h, r) : c.rect(-w / 2, -h / 2, w, h); return; }
  if (shape === 'coffin') { c.moveTo(-w * .32, -h / 2); c.lineTo(w * .32, -h / 2); c.lineTo(w * .5, h / 2); c.lineTo(-w * .5, h / 2); c.closePath(); return; }
  if (shape === 'stiletto') { c.moveTo(0, -h / 2); c.lineTo(w * .48, h / 2); c.lineTo(-w * .48, h / 2); c.closePath(); return; }
  if (shape === 'round') { c.ellipse(0, 0, w / 2, h / 2, 0, 0, 6.283); return; }
  if (shape === 'oval') { c.ellipse(0, 0, w * .44, h / 2, 0, 0, 6.283); return; }
  c.moveTo(0, -h / 2); c.bezierCurveTo(w * .46, -h * .3, w * .42, h * .28, w * .25, h * .45); c.bezierCurveTo(w * .1, h * .55, -w * .1, h * .55, -w * .25, h * .45);
  c.bezierCurveTo(-w * .42, h * .28, -w * .46, -h * .3, 0, -h / 2); c.closePath();
}
function drawDebug(lm, W, H) {
  fctx.save(); fctx.fillStyle = '#00f59b';
  for (const f of FINGERS) for (const i of [f.tip, f.dip, f.pip]) { const p = toPx(lm[i], W, H); fctx.beginPath(); fctx.arc(p.x, p.y, 4, 0, 6.283); fctx.fill(); }
  fctx.restore();
}

/* ------------------------------------------------------------------ frame plumbing */
function ensureSize(W, H) {
  if (frameCanvas.width === W && frameCanvas.height === H) return;
  frameCanvas.width = canvas.width = W; frameCanvas.height = canvas.height = H;
  stage.style.aspectRatio = `${W} / ${H}`;
}
function present() {
  const W = frameCanvas.width, H = frameCanvas.height;
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  if (state.mirror) ctx.setTransform(-1, 0, 0, 1, W, 0);
  ctx.drawImage(frameCanvas, 0, 0);
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  if (state.compare) {
    const x = state.split / 100 * W;
    ctx.fillStyle = 'rgba(255,255,255,.9)'; ctx.fillRect(x - 1, 0, 2, H);
    ctx.beginPath(); ctx.arc(x, H / 2, 14, 0, 6.283); ctx.fill();
    ctx.fillStyle = '#925861'; ctx.font = 'bold 14px sans-serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle'; ctx.fillText('↔', x, H / 2 + 1);
  }
  if (!state.hasFrame) { state.hasFrame = true; emptyEl.classList.add('hidden'); if(el.captureBtn)el.captureBtn.disabled = false; }
}
function sampleLight(now) {
  if (pictureBounds && now - lastLight < 450) return lightState;
  lastLight = now; lctx.drawImage(frameCanvas, 0, 0, 32, 24);
  const d = lctx.getImageData(0, 0, 32, 24).data; let sum = 0;
  pictureBounds=blackBars(d,32,24,frameCanvas.width,frameCanvas.height);
  for (let i = 0; i < d.length; i += 4) sum += .2126 * d[i] + .7152 * d[i + 1] + .0722 * d[i + 2];
  const avg = sum / (d.length / 4); lightState = avg < 45 ? 'dark' : avg > 225 ? 'bright' : 'ok';
  return lightState;
}
function tickFps(now) { fpsCount++; if (now-fpsT>=1000) { liveFps=Math.round(fpsCount*1000/(now-fpsT));el.fpsValue.textContent=`${liveFps} fps`;fpsCount=0;fpsT=now;updateRuntimeStatus(); } }
function requestRender() {
  if (state.mode !== 'photo' || renderQueued) return;
  renderQueued = true; requestAnimationFrame(() => { renderQueued = false; renderPhoto(); });
}

/* ------------------------------------------------------------------ live camera */
function makeHands(opts) {
  const h = new window.Hands({ locateFile: f => `${MEDIAPIPE_BASE}${f}` });
  h.setOptions(opts); return h;
}
async function startCamera() {
  if (live.running) { stopCamera(); return; }
  if (!navigator.mediaDevices?.getUserMedia) { flash('error', 'Camera access is not supported in this browser.'); return; }
  if (!window.Hands) { flash('error', 'Hand tracking failed to load. Check your connection and refresh.'); return; }
  el.startBtn.disabled = true; el.startBtn.textContent = 'Starting…'; el.trackingStatus.textContent = 'Starting camera…';
  const id=++modeId;
  try {
    leavePhoto();
    const [qw, qh] = MOBILE ? QUALITY.fast : (QUALITY[el.cameraQuality?.value || 'fast'] || QUALITY.fast);
    const stream = await navigator.mediaDevices.getUserMedia({ audio: false, video: { frameRate:{ideal:MOBILE?24:30,max:30}, facingMode: live.facing, width: { ideal: qw }, height: { ideal: qh } } });
    if(id!==modeId){stream.getTracks().forEach(t=>t.stop());return;} live.stream=stream;
    const track = live.stream.getVideoTracks()[0], fm = track.getSettings?.().facingMode;
    state.mirror = fm !== 'environment';
    video.srcObject = live.stream; await video.play();

    if(id!==modeId)return;
    el.trackingStatus.textContent = 'Loading hand tracker…';
    live.hands = makeHands({ maxNumHands: 1, modelComplexity: MOBILE || (el.cameraQuality?.value || 'fast') === 'fast' ? 0 : 1, minDetectionConfidence: .6, minTrackingConfidence: .6 });
    live.hands.onResults(r=>{if(id===modeId)onLiveResults(r);});
    await live.hands.initialize();

    if(id!==modeId)return;
    fpsT=performance.now();fpsCount=0;liveFps=0;lastFrameStarted=0;nextAiAllowedAt=0;
    state.mode = 'live'; live.running = true; live.hasHand = false; components = []; resetFilters();
    el.startBtn.textContent = 'Stop Camera'; el.startBtn.disabled = false; el.flipBtn.disabled = false;
    el.trackingStatus.textContent = 'Camera live';
    el.arMessage.textContent='';el.arMessage.className='alert hidden';
    pump();
  } catch (err) {
    if(id!==modeId)return;
    console.error('Camera error:', err);
    stopCamera();
    flash('error', err && err.name === 'NotAllowedError' ? 'Camera permission was denied. Allow camera access and try again.' : `Camera failed: ${err.message || err}`);
  }
}
function stopCamera() {
  clean=null;recoveryRequested=false;pictureBounds=null;hiddenSince.fill(-Infinity); ++modeId; ++photoJob; clearTimeout(photoTimer);
  live.running = false; live.busy = false;
  try { live.stream?.getTracks().forEach(t => t.stop()); } catch (_) {}
  live.stream = null; video.srcObject = null;
  try { live.hands?.close()?.catch(()=>{}); } catch (_) {}
  live.hands = null; live.hasHand = false; live.lastLm = null; components = []; epoch++;
  if (state.mode === 'live') state.mode = 'idle';
  el.startBtn.disabled = false; el.startBtn.textContent = 'Start Camera'; el.flipBtn.disabled = true;
  el.trackingStatus.textContent = 'Camera off'; el.nailCount.textContent = '0 nails'; el.fpsValue.textContent = '— fps';
  if (state.mode === 'idle' && !state.hasFrame) emptyEl.classList.remove('hidden');
}
const trackerFrame=mk(), trackerCtx=trackerFrame.getContext('2d');
function schedulePump() {
  if (!live.running) return;
  const id=modeId, next=()=>{if(id===modeId)pump();};
  if ('requestVideoFrameCallback' in video) video.requestVideoFrameCallback(next); else requestAnimationFrame(next);
}
async function pump() {
  if (!live.running) return;
  const id=modeId;
  if (!document.hidden && performance.now()-lastFrameStarted>=FRAME_INTERVAL && !live.busy && video.readyState >= 2 && live.hands) {
    live.busy = true;lastFrameStarted=performance.now();
    try { const limit=MOBILE?480:Math.max(...(QUALITY[el.cameraQuality?.value||'fast']||QUALITY.fast));const [w,h]=processingSize(video.videoWidth,video.videoHeight,limit);if(w&&h){if(trackerFrame.width!==w)trackerFrame.width=w;if(trackerFrame.height!==h)trackerFrame.height=h;trackerCtx.drawImage(video,0,0,w,h);await live.hands.send({image:trackerFrame});} } catch (e) { console.error('Tracking error:', e); } finally { if(id===modeId)live.busy = false; }
  }
  if(id===modeId)schedulePump();
}
async function flipCamera() {
  if (!live.running) return;
  live.facing = live.facing === 'user' ? 'environment' : 'user';
  stopCamera(); await startCamera();
}

function onLiveResults(results) {
  if (!live.running || state.mode !== 'live') return;
  const now = performance.now(), W = trackerFrame.width, H = trackerFrame.height;
  ensureSize(W, H);
  fctx.setTransform(1, 0, 0, 1, 0, 0); fctx.globalAlpha = 1; fctx.globalCompositeOperation = 'source-over';
  fctx.drawImage(trackerFrame, 0, 0, W, H);
  const light = sampleLight(now);

  const raw = results.multiHandLandmarks && results.multiHandLandmarks[0];
  let lm = null;
  if (raw) {
    const gap=now-live.lastSeen, prior=live.lastLm;
    const palm=Math.max(16,dist(toPx(raw[0],W,H),toPx(raw[9],W,H)));
    const changed=live.missing>0 && prior && dist(toPx(prior[0],W,H),toPx(raw[0],W,H))>palm*.85;
    if (!live.hasHand || changed) { resetFilters(); smoothNails.forEach(v=>v.ready=false); hiddenSince.fill(-Infinity);recoveryRequested=true;epoch++; components = []; live.hasHand = true; }
    live.missing = 0; live.lastSeen = now;
    clean=aiReady ? readProbe(frameCanvas) : null;
    lm = followMeasured(raw, now,W,H); live.lastLm = lm;
    if (aiReady && !aiBusy && now>=nextAiAllowedAt && now - lastAiRunAt >= (recoveryRequested?Math.min(220,nextAiDelay):nextAiDelay)) { recoveryRequested=false;lastAiRunAt = now; scheduleAi([raw], W, H); }
  } else {
    live.missing++;
    if (live.lastLm && now - live.lastSeen < 90) lm = live.lastLm;            // bridge 1–2 dropped frames
    else if (now-live.lastSeen>320 && live.hasHand) { live.hasHand = false; components = []; epoch++; }
  }

  let drawn = 0;
  if (lm) {
    components = components.filter(c => c.persistent || now - (c.receivedAt ?? c.detectedAt) < maskHold);
    drawn = drawNails([lm], now, W, H);

    if (el.showDebug?.value === 'yes') drawDebug(lm, W, H);
  }
  el.nailCount.textContent = `${drawn} detected nail${drawn === 1 ? '' : 's'}`;

  let msg;
  if (light === 'dark') msg = 'Too dark — face a window or a lamp';
  else if (light === 'bright') msg = 'Very bright — reduce glare behind your hand';
  else if (!lm) { msg = 'Show the back of one hand'; el.trackingStatus.textContent = 'Looking for a hand…'; }
  else {
    el.trackingStatus.textContent = 'Hand tracked';
    const size = dist(toPx(lm[0], W, H), toPx(lm[9], W, H)) / Math.min(W, H);
    if (size < .14) msg = 'Move your hand closer'; else if (size > .6) msg = 'Move your hand back a little';
    else if (drawn) msg = `${drawn} nail${drawn === 1 ? '' : 's'} tracked`;
    else msg = aiReady ? 'Looking for nails… spread your fingers slightly' : (aiPhase==='error'?'AI unavailable — tap Retry AI loading':aiPhase==='starting'?'Preparing AI… nail effects will appear when ready':'Downloading AI… nail effects will appear when ready');
  }
  setGuide(msg);
  present(); tickFps(now);
}

/* ------------------------------------------------------------------ photo mode */
function leavePhoto() { if (state.mode === 'photo') state.mode = 'idle'; components = []; photo.hands = []; }
function readPhotoHands(src,id){
  const work=trackerQueue.then(async()=>{
    if(!inMode(id,'photo'))return [];
    if(!staticHands){const h=makeHands({staticImageMode:true,maxNumHands:2,modelComplexity:1,minDetectionConfidence:.5});await h.initialize();staticHands=h;}
    let points=[];staticHands.onResults(r=>{points=(r.multiHandLandmarks||[]).map(cloneLandmarks);});
    await staticHands.send({image:src});return points;
  });trackerQueue=work.catch(()=>{});return work;
}
function queuePhotoMasks(){
  const id=modeId,job=++photoJob;clearTimeout(photoTimer);
  if(!photo.hands.length)return;
  photoTimer=setTimeout(()=>detectPhoto(id,job),150);
}
async function detectPhoto(id,job){
  const valid=()=>inMode(id,'photo')&&job===photoJob;
  try{
    await aiPromise;if(!valid())return;
    const found=aiReady ? await runAiSegmentation(photoCanvas,photo.hands,ai.confidence,ai.threshold,valid,1) : [];
    if(!valid())return;
    components=found.map(c=>({...c,detectedAt:performance.now(),persistent:true}));
    el.trackingStatus.textContent='Photo ready';renderPhoto();
  }catch(e){if(valid()){components=[];renderPhoto();flash('error','Could not detect nails in this photo.');}}
}
async function loadPhoto(file) {
  if(!file)return;
  if(!file.type.startsWith('image/')||file.size>15*1024*1024){flash('error','Choose an image smaller than 15 MB.');return;}
  if(!window.Hands){flash('error','Hand tracking could not load.');return;}
  stopCamera();const id=modeId;state.mode='photo';state.mirror=false;components=[];photo.hands=[];
  state.hasFrame=false;if(el.captureBtn)el.captureBtn.disabled=true;
  setGuide('Reading photo…');el.trackingStatus.textContent='Analyzing photo…';
  try{
    let bmp;
    try{bmp=await createImageBitmap(file,{imageOrientation:'from-image'});}
    catch(_){const url=URL.createObjectURL(file);try{bmp=await new Promise((resolve,reject)=>{const img=new Image();img.onload=()=>resolve(img);img.onerror=reject;img.src=url;});}finally{URL.revokeObjectURL(url);}}
    if(!inMode(id,'photo')){bmp.close?.();return;}
    const k=Math.min(1,1600/Math.max(bmp.width,bmp.height)), W=Math.max(1,Math.round(bmp.width*k)), H=Math.max(1,Math.round(bmp.height*k));
    const snapshot=mk(W,H);snapshot.getContext('2d').drawImage(bmp,0,0,W,H);bmp.close?.();
    photoCanvas.width=W;photoCanvas.height=H;pctx.drawImage(snapshot,0,0);ensureSize(W,H);fctx.drawImage(snapshot,0,0);present();
    const points=await readPhotoHands(snapshot,id);if(!inMode(id,'photo'))return;photo.hands=points;
    if(!points.length){setGuide('No hand found — try a clearer photo');el.trackingStatus.textContent='No hand in photo';return;}
    await detectPhoto(id,++photoJob);
  }catch(e){if(inMode(id,'photo'))flash('error','Could not process the photo: '+(e.message||e));}
}
function renderPhoto() {
  if (state.mode !== 'photo' || !state.hasFrame || !photoCanvas.width) return;
  const W = photoCanvas.width, H = photoCanvas.height, now = performance.now();
  fctx.setTransform(1, 0, 0, 1, 0, 0); fctx.globalAlpha = 1; fctx.drawImage(photoCanvas, 0, 0);
  const drawn = photo.hands.length ? drawNails(photo.hands, now, W, H) : 0;

  if (photo.hands.length && el.showDebug?.value === 'yes') photo.hands.forEach(h => drawDebug(h, W, H));
  el.nailCount.textContent = `${drawn} detected nail${drawn === 1 ? '' : 's'}`;
  setGuide(drawn ? `${drawn} nail${drawn === 1 ? '' : 's'} found — try shades, then Save` : (aiReady ? 'No nails detected — lower Detection Confidence in AI mask tuning' : 'AI model unavailable'));
  present();
}

/* ------------------------------------------------------------------ capture / save */
function exportCanvas(maxW = 0) {
  const W = frameCanvas.width, H = frameCanvas.height, k = maxW ? Math.min(1, maxW / W) : 1;
  const c = mk(Math.round(W * k), Math.round(H * k)), x = c.getContext('2d');
  if (state.mirror) { x.translate(c.width, 0); x.scale(-1, 1); }
  x.drawImage(frameCanvas, 0, 0, c.width, c.height); return c;
}
function capture() {
  if(guest)return;
  if (!state.hasFrame) { flash('info', 'Start the camera or upload a photo first.'); return; }
  latestImage = exportCanvas().toDataURL('image/png');
  el.capturedImage.src = latestImage; el.capturedWrap.classList.remove('hidden');
  el.downloadBtn.href = latestImage;
  el.downloadBtn.download = `nail-tryon-${new Date().toISOString().slice(0, 10)}.png`;
}
async function share() {
  if(guest)return;
  try {
    if(!latestImage)return;
    const blob = await (await fetch(latestImage)).blob(), file = new File([blob], 'nail-tryon.png', { type: 'image/png' });
    if (navigator.canShare?.({ files: [file] })) await navigator.share({ files: [file], title: el.designName.value || 'My nail design' });
  } catch (e) { if (e.name !== 'AbortError') console.warn(e); }
}
async function saveDesign() {
  if(guest)return;
  const key=designKey();
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const form = new FormData();
  form.append('csrf_token', csrf);
  form.append('design_name', el.designName.value.trim() || 'Saved AR Design');
  form.append('nail_color', state.base.color);
  form.append('nail_finish', state.base.finish);
  form.append('nail_shape', el.nailShape.value);
  form.append('nail_size', el.nailSize.value);
  form.append('vertical_offset', el.verticalOffset.value);
  form.append('depth_value', '0');
  form.append('design_json', JSON.stringify(serializeDesign()));
  if (state.hasFrame) form.append('preview_image', exportCanvas(960).toDataURL('image/png'));
  el.saveBtn.disabled = true;
  try {
    const res = await fetch('backend/save-design.php', { method: 'POST', body: form, headers: { Accept: 'application/json' } });
    const result = await res.json();
    flash(result.status === 'success' ? 'success' : 'error', result.message || 'Done.');
    const id = result.design_id ?? result.data?.design_id;
    if (result.status === 'success' && id) { savedDesignId=id;savedKey=key;refreshBookLink(); }
  } catch (_) { flash('error', 'Design could not be saved.'); }
  finally { el.saveBtn.disabled = false; }
}
function resetAll() {
  state.base = defaultBase(); state.overrides = [null, null, null, null, null]; state.opacity = .92; state.target = 'all';
  el.detectionConfidence.value = 20; el.maskThreshold.value = 42; el.coverageBoost.value = 1; el.edgeSoftness.value = 1.2;
  syncAi(); designChanged();
}

function buildDesignUI() {
  if (!el.designGrid) return;
  const tile = (id, label, img) => `<button type="button" class="design-tile" data-design="${id}" aria-pressed="false" title="${label}">${img ? `<img src="assets/nail-designs/${id}-thumb.jpg" alt="" loading="lazy">` : '<span class="design-none">None</span>'}<small>${label}</small></button>`;
  el.designGrid.innerHTML = tile('', 'Plain', false) + DESIGNS.map(d => tile(d.id, d.name, true)).join('');
  el.designGrid.addEventListener('click', e => {
    const b = e.target.closest('.design-tile'); if (!b) return;
    const id = b.dataset.design;
    if (id) { designImage(id); setStyle({ art: 'design', pattern: id }); } else setStyle({ art: 'solid' });
  });
  syncUI();
}

/* ------------------------------------------------------------------ wiring */
function wire() {
  el.startBtn.addEventListener('click', startCamera);
  el.flipBtn.addEventListener('click', flipCamera);
  el.captureBtn.addEventListener('click', capture);
  el.shareBtn.addEventListener('click', share);
  el.saveBtn.addEventListener('click', saveDesign);
  el.resetBtn.addEventListener('click', resetAll);
  for(const input of [el.designName,el.nailShape,el.nailSize,el.verticalOffset])input.addEventListener('input',refreshBookLink);
  el.photoBtn.addEventListener('click', () => el.photoInput.click());
  el.photoInput.addEventListener('change', () => { const f = el.photoInput.files[0]; el.photoInput.value = ''; loadPhoto(f); });

  el.nailColor.addEventListener('input', () => setStyle({ color: el.nailColor.value }));
  el.nailColor2.addEventListener('input', () => setStyle({ color2: el.nailColor2.value }));
  el.nailFinish.addEventListener('change', () => setStyle({ finish: el.nailFinish.value }));
  el.nailArt.addEventListener('change', () => setStyle(el.nailArt.value === 'design' ? { art: 'design', pattern: targetStyle().pattern || DESIGNS[0].id } : { art: el.nailArt.value }));
  if (el.nailLength) {
    const seg = document.getElementById('lengthSeg');
    const syncLen = () => seg?.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.len === el.nailLength.value)));
    seg?.addEventListener('click', e => { const b = e.target.closest('button[data-len]'); if (!b) return; el.nailLength.value = b.dataset.len; el.nailLength.dispatchEvent(new Event('change')); });
    el.nailLength.addEventListener('change', () => { syncLen(); refreshBookLink(); requestRender(); });
    syncLen();
  }
  buildDesignUI();
  el.polishStrength.addEventListener('input', () => { state.opacity = Number(el.polishStrength.value) / 100; designChanged(); });
  for (const id of ['detectionConfidence', 'maskThreshold', 'coverageBoost', 'edgeSoftness', 'showMask']) { el[id].addEventListener('input', syncAi); el[id].addEventListener('change', syncAi); }
  for (const id of ['nailShape', 'nailSize', 'verticalOffset', 'useFallback', 'showDebug']) el[id].addEventListener('input', requestRender);
  el.compareToggle.addEventListener('change', () => { state.compare = el.compareToggle.checked; designChanged(); });
  el.compareSlider.addEventListener('input', () => { state.split = Number(el.compareSlider.value); requestRender(); });

  window.addEventListener('pagehide', stopCamera);
  window.addEventListener('pageshow', e => { if (e.persisted) { stopCamera(); state.hasFrame = false; emptyEl.classList.remove('hidden'); } });
  if (navigator.canShare) el.shareBtn.classList.remove('hidden');
}

const trialKey='omg.guest-polish.v1';
const picks=SHADES.filter(s=>['Rose Quartz','Classic Cherry','Mocha Silk','Sage','Lilac','Ink'].includes(s.name));
function initGuest(){
  function paint(){
    for(const b of el.shadeGrid.children)b.setAttribute('aria-pressed',String(b.dataset.color===state.base.color));
    el.shadeName.textContent=picks.find(s=>s.color===state.base.color)?.name || '';
    requestRender();
  }
  for(const s of picks){
    const b=document.createElement('button');b.type='button';b.className='trial-swatch';b.dataset.color=s.color;
    b.style.setProperty('--shade',s.color);b.textContent=s.name;
    b.onclick=()=>{state.base.color=s.color;paint();};el.shadeGrid.appendChild(b);
  }
  el.nailFinish.onchange=()=>{state.base.finish=el.nailFinish.value;paint();};
  el.startBtn.onclick=startCamera;el.flipBtn.onclick=flipCamera;
  el.photoBtn.onclick=()=>el.photoInput.click();
  el.photoInput.onchange=()=>{const f=el.photoInput.files[0];el.photoInput.value='';loadPhoto(f);};
  document.querySelectorAll('[data-trial-continue]').forEach(a=>a.addEventListener('click',()=>{
    try{sessionStorage.setItem(trialKey,JSON.stringify({color:state.base.color,finish:state.base.finish}));}catch(_){}
  }));
  window.addEventListener('pagehide',()=>{stopCamera();state.mode='idle';state.hasFrame=false;canvas.getContext('2d').clearRect(0,0,canvas.width,canvas.height);emptyEl.classList.remove('hidden');});
  paint();loadAiModel();
}
function init() {
  setupRuntimeStatus();
  if(guest){initGuest();return;}
  buildShadeUI(); wire();
  const node = $('initialDesign');
  if (node) {
    try {
      const d = JSON.parse(node.textContent);
      el.designName.value = d.design_name || el.designName.value;
      if (d.design_json) { try { applyDesign(JSON.parse(d.design_json)); } catch (_) { applyDesign({ base: { color: d.nail_color, finish: d.nail_finish } }); } }
      else applyDesign({ base: { color: d.nail_color, finish: d.nail_finish } });
      if (['natural', 'oval', 'almond', 'round', 'square', 'coffin', 'stiletto'].includes(d.nail_shape)) el.nailShape.value = d.nail_shape;
      if (d.nail_size) el.nailSize.value = clamp(Number(d.nail_size) || 1, .65, 1.7);
      el.verticalOffset.value = clamp(Number(d.vertical_offset) || 0, -60, 60);
    } catch (e) { console.warn('Could not load saved design', e); }
  }
  if(!node){try{
    const pick=JSON.parse(sessionStorage.getItem(trialKey));
    if(pick && picks.some(s=>s.color===pick.color) && ['glossy','matte'].includes(pick.finish)){
      state.base.color=pick.color;state.base.finish=pick.finish;
      flash('info','Your preview shade is ready. Start your camera or choose a photo to continue.');
    }
    sessionStorage.removeItem(trialKey);
  }catch(_){}}
  syncAi();
  loadAiModel();
}
init();
})();
