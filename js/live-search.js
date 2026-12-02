// Server-rendered results keep authorization, complete-dataset filtering and pagination together.
(() => {
  const form=document.querySelector('[data-live-search]');if(!form)return;
  const input=form.querySelector('input[name="q"]');const results=document.querySelector('[data-search-results]');
  if(!input||!results)return;
  let timer,controller,serial=0;
  input.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(async()=>{
    const ticket=++serial;controller?.abort();controller=new AbortController();
    const url=new URL(form.action||location.href);url.search=new URLSearchParams(new FormData(form));url.searchParams.delete('page');
    results.setAttribute('aria-busy','true');
    try {const response=await fetch(url,{signal:controller.signal});if(!response.ok)throw Error();
      const html=new DOMParser().parseFromString(await response.text(),'text/html');const next=html.querySelector('[data-search-results]');
      if(ticket!==serial)return;if(!next){location.assign(response.url);return;}
      results.replaceChildren(...next.childNodes);history.replaceState(null,'',url);
    } catch(error){if(error.name!=='AbortError')results.setAttribute('aria-label','Search unavailable. Use the Search button to retry.');}
    finally{if(ticket===serial)results.removeAttribute('aria-busy');}
  },300);});
})();
