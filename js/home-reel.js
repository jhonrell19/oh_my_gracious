// "Recent work" slideshow: slides by itself every 4 s in an endless loop.
// Hover, touch or keyboard pause it briefly; it always starts again on its own.
(function () {
  const track = document.getElementById('reelTrack');
  if (!track) return;
  const originals = [...track.children], count = originals.length;
  const now = document.getElementById('reelNow'), bar = document.getElementById('reelBar');
  const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
  // A second copy of the photos after the first lets the loop continue without rewinding.
  originals.forEach(li => { const c = li.cloneNode(true); c.setAttribute('aria-hidden', 'true'); c.querySelectorAll('img').forEach(i => { i.alt = ''; i.loading = 'lazy'; }); track.appendChild(c); });
  const step = () => track.children[1].offsetLeft - track.children[0].offsetLeft;
  let pos = 0, timer = null, resumeAt = 0;
  function go(i, smooth) {
    if (i < 0) { track.scrollTo({ left: count * step(), behavior: 'auto' }); i = count - 1; }
    pos = i;
    track.scrollTo({ left: pos * step(), behavior: smooth && !still ? 'smooth' : 'auto' });
  }
  function mark() {
    let i = Math.round(track.scrollLeft / step());
    if (i >= count) { track.scrollTo({ left: (i - count) * step(), behavior: 'auto' }); i -= count; } // jump back invisibly
    pos = i;
    now.textContent = String(i + 1).padStart(2, '0');
    bar.style.transform = 'translateX(' + (i * 100) + '%)';
  }
  let t; track.addEventListener('scroll', () => { clearTimeout(t); t = setTimeout(mark, 120); }, { passive: true });
  const hold = ms => { resumeAt = Date.now() + ms; };
  document.querySelectorAll('[data-reel]').forEach(b => b.addEventListener('click', () => { hold(6000); go(pos + (b.dataset.reel === 'next' ? 1 : -1), true); }));
  track.addEventListener('keydown', e => { if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); hold(6000); go(pos + (e.key === 'ArrowRight' ? 1 : -1), true); } });
  const section = track.closest('section');
  let hovering = false;
  section.addEventListener('mouseenter', () => { hovering = true; });
  section.addEventListener('mouseleave', () => { hovering = false; });
  ['touchstart', 'pointerdown', 'wheel'].forEach(ev => track.addEventListener(ev, () => hold(5000), { passive: true }));
  timer = setInterval(() => { if (!hovering && !document.hidden && Date.now() > resumeAt) go(pos + 1, true); }, 4000);
  mark();
})();
