/* Mobile number fields (<input data-ph-mobile>): digits only, accepts pasted +63 numbers, and says what is wrong while typing.
   The same rules run again on the server (backend/person-rules.php). */
(() => {
  const local = v => { let d = v.replace(/\D/g, ''); if (d.startsWith('63')) d = '0' + d.slice(2); else if (d.startsWith('9')) d = '0' + d; return d.slice(0, 11); };
  function problem(d) {
    if (!d) return 'Enter your mobile number.';
    if (!'09'.startsWith(d.slice(0, 2)) || (d.length >= 2 && !d.startsWith('09'))) return 'Start with 09, like 09171234567.';
    if (d.length < 11) return 'Enter all 11 digits. You have ' + d.length + '.';
    const r = d.slice(2);
    if (/^(\d)\1{8}$/.test(r) || /(\d)\1{6}$/.test(r) || ['123456789', '876543210', '987654321'].includes(r)) return 'That does not look like a real mobile number.';
    return '';
  }
  window.omgPhoneProblem = v => problem(local(v));
  document.querySelectorAll('[data-ph-mobile]').forEach(input => {
    const note = document.createElement('p');
    note.className = 'field-help phone-note'; note.id = input.id + 'Note'; note.setAttribute('aria-live', 'polite');
    input.after(note);
    input.setAttribute('aria-describedby', ((input.getAttribute('aria-describedby') || '') + ' ' + note.id).trim());
    let left = false;
    const check = () => {
      const d = local(input.value); if (d !== input.value) input.value = d;
      const bad = problem(d), early = d.length < 11 && !(d.length >= 2 && !d.startsWith('09'));
      input.setCustomValidity(bad);
      const show = bad && (left || !early);
      note.textContent = show ? bad : (bad ? (d ? d.length + ' of 11 digits' : '') : 'Looks good.');
      note.classList.toggle('is-bad', !!show); note.classList.toggle('is-ok', !bad);
      input.setAttribute('aria-invalid', show ? 'true' : 'false');
    };
    input.addEventListener('input', check);
    input.addEventListener('blur', () => { left = true; check(); });
    if (input.value) check(); else input.setCustomValidity(input.required ? problem('') : '');
  });
})();
