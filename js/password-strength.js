// Live password help (faculty phase 3). Mirrors backend/password-rules.php.
// <input type="password" data-password-rules data-min="8">  -> strength meter, rules tooltip, live checklist
// <input type="password" data-password-match="#otherId">     -> live red "do not match" / green "match"
(() => {
  const MAX = 72;
  const RULES = [
    ['length', min => `At least ${min} characters`, (v, min) => v.length >= min],
    ['upper', () => 'An uppercase letter (A–Z)', v => /[A-Z]/.test(v)],
    ['lower', () => 'A lowercase letter (a–z)', v => /[a-z]/.test(v)],
    ['number', () => 'A number (0–9)', v => /[0-9]/.test(v)],
    ['special', () => 'A special character (e.g. ! @ # ?)', v => /[^A-Za-z0-9]/.test(v)],
  ];
  const LEVELS = ['Too weak', 'Weak', 'Fair', 'Good', 'Strong'];
  let uid = 0;

  // 0–4. Rules give up to "Good"; extra length and variety earn "Strong".
  function score(v, min) {
    if (!v) return 0;
    const met = RULES.filter(([, , ok]) => ok(v, min)).length;
    if (met < 3) return 1;
    if (met < 5) return 2;
    const long = v.length >= min + 4, varied = new Set(v).size >= Math.min(10, v.length * 0.7);
    return long && varied ? 4 : 3;
  }

  function anchorOf(input) { return input.closest('.password-eye-wrap') || input; }

  function setupRules(input) {
    const min = parseInt(input.dataset.min || '8', 10), id = 'pw' + (++uid);
    const box = document.createElement('div');
    box.className = 'pw-help';
    box.innerHTML =
      `<div class="pw-meter">` +
        `<div class="pw-meter-head"><span class="pw-meter-title">Password strength` +
          `<span class="pw-tip-wrap"><button type="button" class="pw-tip-btn" aria-label="Password rules" aria-describedby="${id}-tip" aria-expanded="false">?</button>` +
          `<span role="tooltip" class="pw-tooltip" id="${id}-tip">Use ${min}–${MAX} characters with an uppercase letter, a lowercase letter, a number and a special character.</span></span>` +
        `</span><span class="pw-level" id="${id}-level" aria-live="polite">Not set</span></div>` +
        `<div class="pw-bar" aria-hidden="true"><i></i><i></i><i></i><i></i></div>` +
      `</div>` +
      `<ul class="pw-rules" id="${id}-rules">` + RULES.map(([k, label]) => `<li data-rule="${k}"><span class="pw-mark" aria-hidden="true"></span>${label(min)}</li>`).join('') + `</ul>`;
    anchorOf(input).insertAdjacentElement('afterend', box);
    input.setAttribute('aria-describedby', [input.getAttribute('aria-describedby'), `${id}-rules`, `${id}-level`].filter(Boolean).join(' '));
    input.maxLength = MAX;

    const level = box.querySelector('.pw-level');
    const btn = box.querySelector('.pw-tip-btn'), tipWrap = box.querySelector('.pw-tip-wrap');
    const update = () => {
      const v = input.value, s = score(v, min);
      box.dataset.score = String(s);
      level.textContent = v ? LEVELS[s] : 'Not set';
      RULES.forEach(([k, , ok]) => {
        const li = box.querySelector(`[data-rule="${k}"]`), pass = ok(v, min);
        li.classList.toggle('ok', pass);
        li.querySelector('.pw-mark').textContent = pass ? '✓' : '•';
        li.setAttribute('aria-label', (pass ? 'Met: ' : 'Not met: ') + li.textContent.slice(1));
      });
    };
    const toggleTip = open => { tipWrap.classList.toggle('open', open); btn.setAttribute('aria-expanded', String(open)); };
    btn.addEventListener('click', () => toggleTip(!tipWrap.classList.contains('open')));
    btn.addEventListener('blur', () => toggleTip(false));
    btn.addEventListener('keydown', e => { if (e.key === 'Escape') toggleTip(false); });
    input.addEventListener('input', () => { update(); input.dispatchEvent(new Event('pw-change')); });
    update();
  }

  function setupMatch(confirm) {
    const other = document.querySelector(confirm.dataset.passwordMatch);
    if (!other) return;
    const id = 'pwm' + (++uid);
    const msg = document.createElement('p');
    msg.className = 'pw-match'; msg.id = id; msg.setAttribute('aria-live', 'polite');
    anchorOf(confirm).insertAdjacentElement('afterend', msg);
    confirm.setAttribute('aria-describedby', [confirm.getAttribute('aria-describedby'), id].filter(Boolean).join(' '));
    // While the confirmation is still a correct prefix, stay quiet; on leaving the field, flag it.
    const update = (final = false) => {
      const a = other.value, b = confirm.value;
      const state = !b ? '' : a === b ? 'ok' : (a.startsWith(b) && !final ? 'typing' : 'bad');
      msg.dataset.state = state;
      msg.textContent = state === 'ok' ? '✓ Passwords match' : state === 'bad' ? '✕ Passwords do not match' : '';
      confirm.classList.toggle('pw-mismatch', state === 'bad');
      confirm.setAttribute('aria-invalid', state === 'bad' ? 'true' : 'false');
    };
    confirm.addEventListener('input', () => update());
    confirm.addEventListener('blur', () => update(true));
    other.addEventListener('input', () => update(confirm !== document.activeElement && !!confirm.value));
    update();
  }

  const init = () => {
    document.querySelectorAll('input[data-password-rules]').forEach(setupRules);
    document.querySelectorAll('input[data-password-match]').forEach(setupMatch);
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
