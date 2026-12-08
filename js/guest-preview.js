'use strict';
(() => {
  let opening;
  const done=new Set();
  const section=document.getElementById('try-on');
  function script(url){
    if(done.has(url))return Promise.resolve();
    return new Promise((resolve,reject)=>{const el=document.createElement('script');el.src=url;
      el.onload=()=>{done.add(url);resolve();};el.onerror=()=>{el.remove();reject(new Error('Download failed'));};document.head.appendChild(el);});
  }
  function open(){
    section.hidden=false;document.getElementById('trialTitle').focus();
    if(opening)return;
    opening=(async()=>{
      await Promise.all([script('https://cdn.jsdelivr.net/npm/onnxruntime-web@1.20.1/dist/ort.all.min.js'),script('https://cdn.jsdelivr.net/npm/@mediapipe/hands@0.4.1675469240/hands.js')]);
      await script('js/ar-3d-nails.js?v=mobile3');
      document.getElementById('startBtn').disabled=false;document.getElementById('photoBtn').disabled=false;
    })().catch(()=>{opening=null;document.getElementById('aiStatus').textContent='Preview could not load. Check your connection, then click the try-on link again.';});
  }
  document.getElementById('openTrial').addEventListener('click',open);
  document.querySelectorAll('.js-open-trial').forEach(a=>a.addEventListener('click',open));
  // Shade tips in the hero open the try-on with that polish already chosen.
  document.querySelectorAll('[data-hero-shade]').forEach(a=>a.addEventListener('click',()=>{
    const color=a.dataset.heroShade;open();
    (opening||Promise.resolve()).then(()=>{const b=[...document.querySelectorAll('.trial-swatch')].find(x=>x.dataset.color===color);if(b)b.click();});
  }));
  if(location.hash==='#try-on')open();
})();
