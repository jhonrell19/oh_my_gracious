/* Global salon UI enhancements: sign-out stays on current page until confirmed. */
(()=>{
 let dialog;
 function createDialog(){
  if(dialog)return dialog;
  dialog=document.createElement('dialog');dialog.className='salon-signout-dialog';
  dialog.innerHTML='<div class="signout-content"><div class="signout-icon">↗</div><h2>Sign out of Oh My Gracious?</h2><p>Your account stays signed in unless you confirm. You can return to your dashboard now.</p><p class="signout-error" role="alert" hidden></p><div class="button-row"><button type="button" class="btn ghost" data-cancel-signout>Cancel</button><form method="post" action="logout.php"><input type="hidden" name="csrf_token" value=""><button type="submit" class="btn primary">Yes, sign out</button></form></div></div>';
  document.body.append(dialog);
  dialog.querySelector('[data-cancel-signout]').addEventListener('click',()=>dialog.close());
  dialog.addEventListener('click',(event)=>{if(event.target===dialog)dialog.close()});
  return dialog;
 }
 document.addEventListener('click',async event=>{
  const link=event.target.closest('a[href]');if(!link)return;
  const path=new URL(link.href,location.href).pathname;
  if(!path.endsWith('/logout.php'))return;
  event.preventDefault();const d=createDialog(),error=d.querySelector('.signout-error'),submit=d.querySelector('[type="submit"]');
  error.hidden=true;submit.disabled=true;
  if(typeof d.showModal==='function')d.showModal();else{location.href=link.href;return;}
  try{
   const resp=await fetch('backend/public-config.php',{credentials:'same-origin',headers:{Accept:'application/json'}});
   if(!resp.ok)throw Error('Could not confirm session.');
   const result=await resp.json();if(!result.csrf_token)throw Error('Missing session token.');
   d.querySelector('[name="csrf_token"]').value=result.csrf_token;submit.disabled=false;
  }catch(e){error.textContent='Sign-out confirmation could not load. Try again or refresh the page.';error.hidden=false;}
 });
})();

/* OMG-RESPONSIVE-MENU-20261121: shared customer / front desk / owner navigation */
(() => {
  'use strict';
  const breakpoint = '(min-width: 0px)'; // burger menu on every screen size

  function installMenus() {
    document.querySelectorAll('header.navbar').forEach((header, index) => {
      const nav = Array.from(header.children).find(el => el.tagName === 'NAV');
      if (!nav || header.querySelector('.salon-menu-toggle')) return;

      if (!nav.id) nav.id = `salon-account-nav-${index + 1}`;
      if (!nav.hasAttribute('aria-label')) nav.setAttribute('aria-label', 'Account navigation');

      const toggle = document.createElement('button');
      toggle.type = 'button';
      toggle.className = 'salon-menu-toggle';
      toggle.setAttribute('aria-controls', nav.id);
      toggle.setAttribute('aria-expanded', 'false');
      toggle.setAttribute('aria-label', 'Open navigation menu');
      toggle.innerHTML = `<span class="salon-menu-lines" aria-hidden="true"><span></span><span></span><span></span></span>`;

      header.insertBefore(toggle, nav);
      header.classList.add('salon-nav-enhanced');

      const close = (returnFocus = false) => {
        if (!header.classList.contains('salon-nav-open')) return;
        header.classList.remove('salon-nav-open');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', 'Open navigation menu');
        if (returnFocus) toggle.focus();
      };
      const open = () => {
        header.classList.add('salon-nav-open');
        toggle.setAttribute('aria-expanded', 'true');
        toggle.setAttribute('aria-label', 'Close navigation menu');
      };

      toggle.addEventListener('click', () => {
        header.classList.contains('salon-nav-open') ? close() : open();
      });
      // Existing links (and their sign-out confirmation) keep their normal behavior.
      nav.addEventListener('click', event => {
        if (event.target.closest('a[href]')) close();
      });
      document.addEventListener('pointerdown', event => {
        if (!header.contains(event.target)) close();
      });
      document.addEventListener('keydown', event => {
        if (event.key === 'Escape') close(true);
      });

      const query = window.matchMedia(breakpoint);
      const onResize = event => { if (!event.matches) close(); };
      if (query.addEventListener) query.addEventListener('change', onResize);
      else if (query.addListener) query.addListener(onResize);
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', installMenus, { once: true });
  } else {
    installMenus();
  }
})();

/* Notifications on every signed-in page (pages with a Sign out link), not just dashboards. */
(() => {
  const start = () => {
    if (window.__omgNotifications || document.querySelector('script[src*="booking-notifications.js"]')) return;
    if (!document.querySelector('header.navbar a[href$="logout.php"]')) return;
    const s = document.createElement('script'); s.src = 'js/booking-notifications.js?v=2'; s.defer = true; document.body.append(s);
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true }); else start();
})();

/* Only one row-action dropdown open at a time. */
document.addEventListener('toggle',event=>{
  const d=event.target;if(!(d instanceof HTMLDetailsElement)||!d.classList.contains('action-menu')||!d.open)return;
  document.querySelectorAll('details.action-menu[open]').forEach(o=>{if(o!==d)o.open=false;});
},true);

/* ---------------------------------------------------------------
   Tables: on phones every list becomes stacked cards.
   Each cell gets its column name as a label.
   --------------------------------------------------------------- */
(() => {
  const label = () => {
    document.querySelectorAll('.table-scroll table, .table-card table').forEach(t => {
      if (t.hasAttribute('data-no-stack')) return;
      t.classList.add('stack-on-phone');
      const heads = [...(t.tHead?.rows[0]?.cells || [])].map(th => th.textContent.trim());
      [...t.tBodies].forEach(tb => [...tb.rows].forEach(tr => {
        let col = 0;
        [...tr.cells].forEach(td => {
          if (td.tagName === 'TD' && !td.hasAttribute('data-label') && heads[col]) td.setAttribute('data-label', heads[col]);
          col += td.colSpan || 1;
        });
      }));
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', label, { once: true }); else label();
})();

/* ---------------------------------------------------------------
   One Save button per section.
   <table data-bulk-save="services"> whose rows each have their own
   <form id> + controls with form="id" get a single "Save changes"
   bar. Only edited rows are sent, one by one, to the same endpoint
   the old row buttons used, so server rules are unchanged.
   --------------------------------------------------------------- */
(() => {
  const errorFrom = (res, html) => {
    if (!res.ok) return `The server answered ${res.status}.`;
    if (/[?&](error|slot_error)=/.test(res.url)) {
      const u = new URL(res.url); return u.searchParams.get('error') || 'This change could not be saved.';
    }
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const bad = doc.querySelector('.alert.error');
    return bad ? bad.textContent.trim() : '';
  };
  const setup = table => {
    const rows = [...table.querySelectorAll('tbody tr')].map(tr => {
      const form = tr.querySelector('form[id]');
      if (!form) return null;
      const controls = [...document.querySelectorAll('[form="' + CSS.escape(form.id) + '"]')]
        .filter(c => c.type !== 'hidden' && c.type !== 'submit');
      const snap = () => controls.map(c => (c.type === 'checkbox' ? c.checked : c.value)).join('\u0001');
      const cell = form.closest('td');
      if (cell) {
        cell.classList.add('bulk-row-save');
        const idx = [...cell.parentNode.cells].indexOf(cell);
        const th = table.tHead?.rows[0]?.cells[idx]; if (th) th.classList.add('bulk-row-save');
      }
      return { tr, form, controls, snap, orig: snap() };
    }).filter(Boolean);
    if (!rows.length) return;

    const bar = document.createElement('div');
    bar.className = 'save-bar';
    bar.innerHTML = '<p class="save-status" role="status" aria-live="polite">No unsaved changes</p>' +
      '<div class="save-bar-actions"><button type="button" class="btn ghost" data-discard hidden>Discard</button>' +
      '<button type="button" class="btn primary" data-save disabled>Save changes</button></div>';
    (table.closest('.table-scroll') || table).insertAdjacentElement('afterend', bar);
    const status = bar.querySelector('.save-status'), save = bar.querySelector('[data-save]'), discard = bar.querySelector('[data-discard]');
    let busy = false;

    const dirtyRows = () => rows.filter(r => r.snap() !== r.orig);
    const refresh = () => {
      const dirty = dirtyRows();
      rows.forEach(r => r.tr.classList.toggle('is-dirty', dirty.includes(r)));
      if (busy) return;
      save.disabled = !dirty.length; discard.hidden = !dirty.length;
      if (dirty.length) { status.dataset.state = 'dirty'; status.textContent = dirty.length + ' unsaved change' + (dirty.length === 1 ? '' : 's'); }
      else if (status.dataset.state === 'dirty') { status.dataset.state = ''; status.textContent = 'No unsaved changes'; }
    };
    table.addEventListener('input', refresh);
    table.addEventListener('change', refresh);
    // Enter in a row field saves the whole section instead of one row.
    table.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.matches('input') && !save.disabled) { e.preventDefault(); save.click(); } });
    rows.forEach(r => r.form.addEventListener('submit', e => { e.preventDefault(); if (!save.disabled) save.click(); }));

    discard.addEventListener('click', () => { location.reload(); });
    save.addEventListener('click', async () => {
      const dirty = dirtyRows();
      for (const r of dirty) for (const c of r.controls) if (!c.checkValidity()) { c.reportValidity(); return; }
      busy = true; save.disabled = true; discard.hidden = true; save.textContent = 'Saving…'; save.setAttribute('aria-busy', 'true');
      status.dataset.state = 'busy'; status.textContent = 'Saving ' + dirty.length + ' change' + (dirty.length === 1 ? '' : 's') + '…';
      const failed = [];
      for (const r of dirty) {
        r.tr.classList.remove('has-error'); r.tr.removeAttribute('title');
        try {
          const res = await fetch(r.form.getAttribute('action') || location.pathname + location.search, { method: 'POST', body: new FormData(r.form), credentials: 'same-origin' });
          const err = errorFrom(res, await res.text());
          if (err) { failed.push(err); r.tr.classList.add('has-error'); r.tr.title = err; } else { r.orig = r.snap(); }
        } catch (e) { failed.push('Network error. Check your connection.'); r.tr.classList.add('has-error'); }
      }
      busy = false; save.textContent = 'Save changes'; save.removeAttribute('aria-busy');
      if (failed.length) {
        status.dataset.state = 'error';
        status.textContent = (dirty.length - failed.length) + ' saved, ' + failed.length + ' not saved: ' + failed[0];
      } else {
        status.dataset.state = 'ok';
        status.textContent = '✓ ' + dirty.length + ' change' + (dirty.length === 1 ? '' : 's') + ' saved';
      }
      refresh();
    });
    window.addEventListener('beforeunload', e => { if (dirtyRows().length && !busy) { e.preventDefault(); e.returnValue = ''; } });
    refresh();
  };
  const init = () => document.querySelectorAll('table[data-bulk-save]').forEach(setup);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true }); else init();
})();

/* ---------------------------------------------------------------
   Buttons react the same way everywhere: a submitted form shows
   "Saving…" on its button and blocks double clicks.
   --------------------------------------------------------------- */
document.addEventListener('submit', e => {
  const form = e.target;
  if (e.defaultPrevented || !(form instanceof HTMLFormElement) || (form.method || 'get').toLowerCase() !== 'post') return;
  const btn = e.submitter && e.submitter.matches('button, input[type=submit]') ? e.submitter : form.querySelector('button[type=submit], button:not([type])');
  if (!btn || btn.hasAttribute('data-no-busy')) return;
  if (form.dataset.submitting === '1') { e.preventDefault(); return; }
  form.dataset.submitting = '1';
  // Disable after the browser has read the clicked button's name/value.
  setTimeout(() => { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); btn.classList.add('is-busy'); }, 0);
  // Safety net for downloads or a slow server: allow another try after 15 seconds.
  setTimeout(() => { delete form.dataset.submitting; btn.disabled = false; btn.removeAttribute('aria-busy'); btn.classList.remove('is-busy'); }, 15000);
});
window.addEventListener('pageshow', () => document.querySelectorAll('form[data-submitting]').forEach(f => {
  delete f.dataset.submitting;
  f.querySelectorAll('[aria-busy="true"]').forEach(b => { b.disabled = false; b.removeAttribute('aria-busy'); b.classList.remove('is-busy'); });
}));

/* ---------------------------------------------------------------
   Live list search: <input data-filter-table="#id" data-filter-count="#id" data-filter-noun="service">
   Matches row text and the values typed in row fields.
   --------------------------------------------------------------- */
(() => {
  const init = () => document.querySelectorAll('input[data-filter-table]').forEach(input => {
    const table = document.querySelector(input.dataset.filterTable); if (!table) return;
    const count = input.dataset.filterCount ? document.querySelector(input.dataset.filterCount) : null;
    const noun = input.dataset.filterNoun || 'item';
    const rows = [...table.querySelectorAll('tbody tr')].filter(r => !r.classList.contains('day-row'));
    const text = r => (r.textContent + ' ' + [...r.querySelectorAll('input:not([type=hidden]),select,textarea')].map(c => c.tagName === 'SELECT' ? c.options[c.selectedIndex]?.text || '' : c.value).join(' ')).toLowerCase();
    const run = () => {
      const q = input.value.trim().toLowerCase(); let n = 0;
      rows.forEach(r => { const ok = !q || text(r).includes(q); r.hidden = !ok; if (ok) n++; });
      if (count) count.textContent = q ? `${n} of ${rows.length} ${noun}${rows.length === 1 ? '' : 's'}` : `${rows.length} ${noun}${rows.length === 1 ? '' : 's'}`;
    };
    input.addEventListener('input', run);
    // Live filter replaces the server search round trip.
    input.form?.addEventListener('submit', e => { e.preventDefault(); run(); });
    run();
  });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true }); else init();
})();

/* Yes / No confirmation in the same style as the sign-out window.
   Use on a submit button: data-confirm="Question?" data-confirm-detail="Extra line" data-confirm-yes="Yes, remove" */
(() => {
  let d, pending = null;
  function dialog() {
    if (d) return d;
    d = document.createElement('dialog'); d.className = 'salon-signout-dialog salon-confirm-dialog';
    d.innerHTML = '<div class="signout-content"><div class="signout-icon">!</div><h2 data-q></h2><p data-detail></p><div class="button-row"><button type="button" class="btn ghost" data-no>No</button><button type="button" class="btn danger" data-yes>Yes</button></div></div>';
    document.body.append(d);
    d.querySelector('[data-no]').addEventListener('click', () => { pending = null; d.close(); });
    d.addEventListener('click', e => { if (e.target === d) { pending = null; d.close(); } });
    d.querySelector('[data-yes]').addEventListener('click', () => {
      const btn = pending; pending = null; d.close();
      if (btn && btn.form) { btn.dataset.confirmed = '1'; btn.form.requestSubmit(btn); }
    });
    return d;
  }
  document.addEventListener('click', e => {
    const btn = e.target.closest('button[data-confirm]');
    if (!btn || btn.dataset.confirmed === '1') return;
    if (typeof HTMLDialogElement === 'undefined') { if (!confirm(btn.dataset.confirm)) e.preventDefault(); return; }
    e.preventDefault();
    const x = dialog();
    x.querySelector('[data-q]').textContent = btn.dataset.confirm;
    const det = x.querySelector('[data-detail]'); det.textContent = btn.dataset.confirmDetail || ''; det.hidden = !btn.dataset.confirmDetail;
    x.querySelector('[data-yes]').textContent = btn.dataset.confirmYes || 'Yes';
    pending = btn; x.showModal(); x.querySelector('[data-no]').focus();
  });
})();

/* Filters that apply as soon as a choice is made (no Apply button). Text search still uses Enter / Search. */
(() => {
  document.addEventListener('change', e => {
    const f = e.target.closest('form[data-auto-apply]');
    if (!f || !e.target.matches('select, input[type="date"], input[type="month"], input[type="radio"], input[type="checkbox"]')) return;
    if (e.target.type === 'date' && e.target.value && !/^\d{4}-\d{2}-\d{2}$/.test(e.target.value)) return;
    f.requestSubmit();
  });
})();

/* Customer cancel window: live countdown; the Cancel button disappears when the window closes. */
(() => {
  const forms = [...document.querySelectorAll('form.cancel-window[data-cancel-until]')];
  if (!forms.length) return;
  const skew = Date.now() / 1000 - (Number(document.documentElement.dataset.serverNow) || Date.now() / 1000);
  const tick = () => {
    const now = Date.now() / 1000 - skew;
    forms.forEach(f => {
      if (!f.isConnected) return;
      const left = Math.floor(Number(f.dataset.cancelUntil) - now);
      if (left <= 0) { const n = document.createElement('span'); n.className = 'field-help'; n.textContent = 'Cancellation closed.'; f.replaceWith(n); return; }
      const m = Math.floor(left / 60), s = left % 60;
      f.querySelector('.cancel-timer').textContent = left > 3600 ? '' : `Cancel within ${m}:${String(s).padStart(2, '0')}`;
    });
  };
  tick(); setInterval(tick, 1000);
})();

/* Actions menus: open as a floating panel next to the button (fixed position, so table scroll boxes don't clip it and
   the row keeps its height). Only one open at a time; closes on outside click, Escape, scroll or resize. */
(() => {
  const panelOf = d => d.querySelector(':scope > .action-stack, :scope > form.stack');
  function place(d) {
    const p = panelOf(d); if (!p) return;
    const r = d.querySelector('summary').getBoundingClientRect();
    p.style.top = '0px'; p.style.left = '0px';
    const pw = p.offsetWidth, ph = p.offsetHeight, gap = 6, vw = innerWidth, vh = innerHeight;
    let left = Math.min(Math.max(8, r.right - pw), vw - pw - 8);
    let top = r.bottom + gap;
    if (top + ph > vh - 8 && r.top - gap - ph > 8) top = r.top - gap - ph;   // flip up near the bottom
    p.style.left = left + 'px'; p.style.top = Math.max(8, Math.min(top, vh - ph - 8)) + 'px';
  }
  document.addEventListener('toggle', e => {
    const d = e.target; if (!(d instanceof HTMLDetailsElement) || !d.classList.contains('action-menu')) return;
    if (d.open) {
      document.querySelectorAll('details.action-menu[open]').forEach(o => { if (o !== d) o.open = false; });
      requestAnimationFrame(() => place(d));
    } else { const p = panelOf(d); if (p) { p.style.top = ''; p.style.left = ''; } }
  }, true);
  const closeAll = () => document.querySelectorAll('details.action-menu[open]').forEach(o => { o.open = false; });
  document.addEventListener('click', e => { if (!e.target.closest('details.action-menu')) closeAll(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') closeAll(); });
  addEventListener('resize', closeAll);
  document.addEventListener('scroll', e => { if (!(e.target instanceof Element && e.target.closest('.action-stack, form.stack'))) closeAll(); }, true);
})();
