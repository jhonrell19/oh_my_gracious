'use strict';
// Opens a record's details in a pop-up (<dialog>) instead of a separate page.
// Rows and buttons carry data-open-dialog="<dialog id>"; anything with data-close-dialog closes it.
(() => {
  const open = id => { const d = document.getElementById(id); if (d && typeof d.showModal === 'function' && !d.open) d.showModal(); };
  document.addEventListener('click', e => {
    const closer = e.target.closest('[data-close-dialog]');
    if (closer) { closer.closest('dialog')?.close(); return; }
    if (e.target instanceof HTMLDialogElement && e.target.classList.contains('record-dialog')) { e.target.close(); return; }
    const opener = e.target.closest('[data-open-dialog]');
    if (!opener) return;
    // A click on a link or control inside a row keeps its own behaviour.
    if (opener.tagName !== 'BUTTON' && opener.tagName !== 'A' && e.target.closest('a,button,input,select,textarea,label')) return;
    open(opener.dataset.openDialog);
  });
  document.addEventListener('keydown', e => {
    const row = e.target.closest?.('tr[data-open-dialog],li[data-open-dialog]');
    if (row && (e.key === 'Enter' || e.key === ' ') && e.target === row) { e.preventDefault(); open(row.dataset.openDialog); }
  });
  document.querySelectorAll('tr[data-open-dialog],li[data-open-dialog]').forEach(r => { r.tabIndex = 0; if (r.tagName === 'LI') r.setAttribute('role', 'button'); });
  if (document.body.dataset.reopen) open(document.body.dataset.reopen);
})();
