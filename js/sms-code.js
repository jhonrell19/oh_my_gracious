/* SMS code page: fills the code from the text where the phone allows it, submits on the 6th digit, counts down to "send again". */
(() => {
  const input = document.getElementById('smsCode');
  if (input) {
    const form = input.form; let sent = false;
    const go = () => { input.value = input.value.replace(/\D/g, '').slice(0, 6); if (input.value.length === 6 && !sent) { sent = true; form.requestSubmit(); } };
    input.addEventListener('input', go);
    if ('OTPCredential' in window) {
      const stop = new AbortController(); form.addEventListener('submit', () => stop.abort());
      navigator.credentials.get({ otp: { transport: ['sms'] }, signal: stop.signal }).then(c => { if (c && c.code) { input.value = c.code; go(); } }).catch(() => {});
    }
  }
  document.querySelectorAll('form[data-sms-send]').forEach(f => f.addEventListener('submit', () => { const b = f.querySelector('button'); setTimeout(() => { b.disabled = true; b.textContent = 'Sending…'; }); }));
  const resend = document.querySelector('[data-resend-in]');
  if (resend) {
    const button = resend.querySelector('button'), wait = resend.querySelector('[data-wait]'), end = Date.now() + Number(resend.dataset.resendIn) * 1000;
    const tick = () => { const s = Math.ceil((end - Date.now()) / 1000); button.hidden = s > 0; wait.hidden = s <= 0; wait.textContent = 'You can ask for a new code in ' + s + ' s.'; if (s > 0) setTimeout(tick, 500); };
    tick();
  }
})();
