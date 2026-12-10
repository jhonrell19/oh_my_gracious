// "Recent work" reel: arrows, swipe/scroll, slow auto-advance that pauses on hover, focus, or when hidden.
(function () {
  const track = document.getElementById('reelTrack');
  if (!track) return;
  const slides = [...track.children], now = document.getElementById('reelNow'), bar = document.getElementById('reelBar');
  const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
  let index = 0, timer = null, paused = false;
  const step = () => slides[1] ? slides[1].offsetLeft - slides[0].offsetLeft : track.clientWidth;
  const lastStart = () => Math.max(0, Math.round((track.scrollWidth - track.clientWidth) / step()));
  function show(i) {
    const max = lastStart();
    index = i > max ? 0 : i < 0 ? max : i;
    track.scrollTo({ left: index * step(), behavior: still ? 'auto' : 'smooth' });
  }
  function mark() {
    const i = Math.min(slides.length - 1, Math.round(track.scrollLeft / step()));
    index = i;
    now.textContent = String(i + 1).padStart(2, '0');
    bar.style.transform = 'translateX(' + (i * 100) + '%)';
  }
  let t; track.addEventListener('scroll', () => { clearTimeout(t); t = setTimeout(mark, 80); }, { passive: true });
  document.querySelectorAll('[data-reel]').forEach(b => b.addEventListener('click', () => { show(index + (b.dataset.reel === 'next' ? 1 : -1)); restart(); }));
  track.addEventListener('keydown', e => { if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); show(index + (e.key === 'ArrowRight' ? 1 : -1)); restart(); } });
  function restart() { clearInterval(timer); if (!still) timer = setInterval(() => { if (!paused && !document.hidden) show(index + 1); }, 5000); }
  const section = track.closest('section');
  ['mouseenter', 'focusin', 'touchstart'].forEach(ev => section.addEventListener(ev, () => { paused = true; }, { passive: true }));
  ['mouseleave', 'focusout'].forEach(ev => section.addEventListener(ev, () => { paused = false; }));
  mark(); restart();
})();
