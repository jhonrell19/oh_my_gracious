// Wave-style area chart (single series) for the owner dashboard.
// Markup: <figure class="wave-chart" data-format="count|peso" data-label="Bookings">
//           <div class="wave-plot"></div><script type="application/json">{"2026-12-01":3,...}</script></figure>
// Smooth monotone curve (never overshoots below zero), 2px line, 10% area wash, hairline grid,
// crosshair + tooltip on hover, arrow-key navigation when focused. Text uses text tokens.
(() => {
  const NS = 'http://www.w3.org/2000/svg';
  const SERIES = '#b04a63';      // validated: lightness, chroma floor, contrast >= 3:1 on white
  const INK = '#241f20', MUTED = '#756b6d', GRID = '#eadfe1';

  const el = (tag, attrs = {}) => { const n = document.createElementNS(NS, tag); for (const k in attrs) n.setAttribute(k, attrs[k]); return n; };
  const peso = v => '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
  const fmt = (v, kind) => kind === 'peso' ? peso(v) : Number(v).toLocaleString('en-PH');
  const fullFmt = (v, kind) => kind === 'peso' ? '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : Number(v).toLocaleString('en-PH');
  const dayLabel = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' });
  const longDay = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' });

  // Round the axis max up to a "nice" number so gridlines land on readable values.
  function niceMax(v) {
    if (v <= 0) return 1;
    const p = Math.pow(10, Math.floor(Math.log10(v))), f = v / p;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * p;
  }

  // Fritsch–Carlson monotone cubic: smooth like a wave, but never overshoots the data.
  function monotonePath(pts) {
    const n = pts.length;
    if (n === 1) return `M${pts[0][0]},${pts[0][1]}`;
    const dx = [], dy = [], m = [], t = [];
    for (let i = 0; i < n - 1; i++) { dx[i] = pts[i + 1][0] - pts[i][0]; dy[i] = pts[i + 1][1] - pts[i][1]; m[i] = dy[i] / dx[i]; }
    t[0] = m[0]; t[n - 1] = m[n - 2];
    for (let i = 1; i < n - 1; i++) t[i] = m[i - 1] * m[i] <= 0 ? 0 : (m[i - 1] + m[i]) / 2;
    for (let i = 0; i < n - 1; i++) {
      if (m[i] === 0) { t[i] = 0; t[i + 1] = 0; continue; }
      const a = t[i] / m[i], b = t[i + 1] / m[i], s = a * a + b * b;
      if (s > 9) { const k = 3 / Math.sqrt(s); t[i] = k * a * m[i]; t[i + 1] = k * b * m[i]; }
    }
    let d = `M${pts[0][0]},${pts[0][1]}`;
    for (let i = 0; i < n - 1; i++) {
      const h = dx[i] / 3;
      d += ` C${pts[i][0] + h},${pts[i][1] + t[i] * h} ${pts[i + 1][0] - h},${pts[i + 1][1] - t[i + 1] * h} ${pts[i + 1][0]},${pts[i + 1][1]}`;
    }
    return d;
  }

  function render(fig) {
    const plot = fig.querySelector('.wave-plot');
    const data = Object.entries(JSON.parse(fig.querySelector('script[type="application/json"]').textContent));
    const kind = fig.dataset.format || 'count', label = fig.dataset.label || '';
    plot.textContent = '';
    if (!data.length) { plot.textContent = 'No data yet.'; return; }

    const W = Math.max(280, plot.clientWidth || 600), H = 190;
    const pad = { l: kind === 'peso' ? 58 : 34, r: 14, t: 12, b: 26 };
    const iw = W - pad.l - pad.r, ih = H - pad.t - pad.b;
    const values = data.map(d => Number(d[1]));
    // An all-zero peso series would round to ₱1 and label the half line "₱1" too.
    const top = Math.max(niceMax(Math.max(...values)), kind === 'peso' ? 100 : 2);
    const x = i => pad.l + (data.length === 1 ? iw / 2 : i * iw / (data.length - 1));
    const y = v => pad.t + ih - (v / top) * ih;

    const svg = el('svg', { viewBox: `0 0 ${W} ${H}`, width: '100%', height: H, role: 'img', 'aria-label': fig.dataset.summary || label });
    // Recessive hairline grid + y labels (0, half, max), text in text tokens.
    [0, top / 2, top].forEach(v => {
      svg.appendChild(el('line', { x1: pad.l, x2: W - pad.r, y1: y(v), y2: y(v), stroke: GRID, 'stroke-width': 1 }));
      const tx = el('text', { x: pad.l - 6, y: y(v) + 4, 'text-anchor': 'end', 'font-size': 11, fill: MUTED });
      tx.textContent = fmt(v, kind); svg.appendChild(tx);
    });
    // X labels: first, middle, last day.
    [0, Math.floor((data.length - 1) / 2), data.length - 1].filter((v, i, a) => a.indexOf(v) === i).forEach(i => {
      const tx = el('text', { x: x(i), y: H - 6, 'text-anchor': i === 0 ? 'start' : i === data.length - 1 ? 'end' : 'middle', 'font-size': 11, fill: MUTED });
      tx.textContent = dayLabel(data[i][0]); svg.appendChild(tx);
    });

    const pts = data.map((d, i) => [x(i), y(Number(d[1]))]);
    const line = monotonePath(pts);
    const base = pad.t + ih;
    svg.appendChild(el('path', { d: `${line} L${pts.at(-1)[0]},${base} L${pts[0][0]},${base} Z`, fill: SERIES, 'fill-opacity': 0.1, stroke: 'none' }));
    svg.appendChild(el('path', { d: line, fill: 'none', stroke: SERIES, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }));
    // End dot marks "today" (latest value).
    svg.appendChild(el('circle', { cx: pts.at(-1)[0], cy: pts.at(-1)[1], r: 4, fill: SERIES, stroke: '#fff', 'stroke-width': 2 }));

    // Hover layer: crosshair + focus dot + tooltip.
    const cross = el('line', { y1: pad.t, y2: base, stroke: MUTED, 'stroke-width': 1, visibility: 'hidden' });
    const dot = el('circle', { r: 5, fill: SERIES, stroke: '#fff', 'stroke-width': 2, visibility: 'hidden' });
    const hit = el('rect', { x: pad.l, y: pad.t, width: iw, height: ih, fill: 'transparent' });
    svg.append(cross, dot, hit);
    plot.appendChild(svg);

    const tip = document.createElement('div');
    tip.className = 'wave-tip'; tip.hidden = true; tip.setAttribute('role', 'status');
    plot.appendChild(tip);

    let active = -1;
    function show(i) {
      active = Math.max(0, Math.min(data.length - 1, i));
      const [d, v] = data[active], px = pts[active][0], py = pts[active][1];
      cross.setAttribute('x1', px); cross.setAttribute('x2', px); cross.setAttribute('visibility', 'visible');
      dot.setAttribute('cx', px); dot.setAttribute('cy', py); dot.setAttribute('visibility', 'visible');
      tip.innerHTML = '';
      const strong = document.createElement('strong'); strong.textContent = fullFmt(v, kind);
      const small = document.createElement('span'); small.textContent = longDay(d);
      tip.append(strong, small); tip.hidden = false;
      const scale = plot.clientWidth / W;
      tip.style.left = Math.min(plot.clientWidth - tip.offsetWidth - 4, Math.max(4, px * scale - tip.offsetWidth / 2)) + 'px';
      tip.style.top = Math.max(0, py * scale - tip.offsetHeight - 12) + 'px';
    }
    function hide() { active = -1; cross.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); tip.hidden = true; }
    function nearest(evt) {
      const r = svg.getBoundingClientRect(), sx = (evt.clientX - r.left) * W / r.width;
      return Math.round((sx - pad.l) / (data.length === 1 ? 1 : iw / (data.length - 1)));
    }
    hit.addEventListener('pointermove', e => show(nearest(e)));
    hit.addEventListener('pointerleave', hide);
    fig.onkeydown = e => {
      if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { e.preventDefault(); show((active < 0 ? data.length - 1 : active) + (e.key === 'ArrowRight' ? 1 : -1)); }
      else if (e.key === 'Escape') hide();
    };
    fig.onblur = hide;
  }

  const figs = [...document.querySelectorAll('figure.wave-chart')];
  figs.forEach(f => { f.tabIndex = 0; render(f); });
  let raf = 0;
  window.addEventListener('resize', () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(() => figs.forEach(render)); });
})();
