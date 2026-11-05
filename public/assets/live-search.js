'use strict';
(function (scope) {
  // Abort eagerly while typing, and discard late responses even if abort is ignored.
  function createDriver({request,onResult,onError,onBusy,schedule=setTimeout,cancel=clearTimeout,abort=()=>new AbortController(),delay=300}) {
    let timer=null,controller=null,generation=0;
    function invalidate(){generation++;if(timer!==null)cancel(timer);timer=null;controller?.abort();controller=null;}
    async function execute(url,current){
      if(current!==generation)return;
      controller=abort();
      try {const result=await request(url,controller.signal);if(current===generation)onResult(result,url);}
      catch(error){if(current===generation&&error.name!=='AbortError')onError(error);}
      finally{if(current===generation){controller=null;onBusy(false);}}
    }
    return {update(url,immediate=false){invalidate();onBusy(true);const current=generation;if(immediate)execute(url,current);else timer=schedule(()=>{timer=null;execute(url,current);},delay);},dispose(){invalidate();onBusy(false);}};
  }
  scope.TalosLiveSearch={createDriver};
  if(typeof module!=='undefined'&&module.exports)module.exports={createDriver};
  if(typeof document==='undefined')return;
  const form=document.querySelector('form[data-live-search]');
  if(!form)return;
  const input=form.querySelector('[name="q"]'),status=document.querySelector('#customer-search-status');
  let composing=false;
  const regionId=form.dataset.results||'customer-results';
  const target=()=>document.getElementById(regionId);
  const makeUrl=()=>{const url=new URL(form.action||location.href,location.href);url.search=new URLSearchParams(new FormData(form)).toString();url.searchParams.delete('p');for(const key of ['hide_before','hide_ytd','hide_month','hide_quarter']){const values=url.searchParams.getAll(key);if(values.length>1)url.searchParams.set(key,values.at(-1));}return url;};
  const driver=createDriver({
    request:async(url,signal)=>{
      const response=await fetch(url,{signal,credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'}});
      if(!response.ok)throw new Error('Search unavailable');
      const html=new DOMParser().parseFromString(await response.text(),'text/html');
      const region=html.getElementById(regionId);
      if(!region)throw new Error('Search results unavailable');
      return {region,tabs:html.querySelector('.period-tabs'),summary:region.querySelector('.workspace-pagination [role="status"]')?.textContent||'Η λίστα ενημερώθηκε.'};
    },
    onResult:({region,tabs,summary},url)=>{
      const periodsOpen=target()?.querySelector('.policy-hide-menu')?.open;
      const focusName=document.activeElement?.name?.startsWith('hide_')?document.activeElement.name:null;
      target().replaceWith(document.importNode(region,true));
      if(periodsOpen)target().querySelector('.policy-hide-menu').open=true;
      if(focusName)target().querySelector('input[type=checkbox][name="'+focusName+'"]')?.focus();
      scope.TalosColumns?.init(target());
      scope.TalosDates?.init(target());
      scope.lucide?.createIcons?.();
      if(tabs&&regionId==='policy-results')document.querySelector('.period-tabs')?.replaceWith(document.importNode(tabs,true));
      history.replaceState(null,'',url);
      status.textContent=summary;delete form.dataset.liveFallback;
    },
    onError:()=>{form.dataset.liveFallback='1';status.textContent='Η λίστα δεν ενημερώθηκε. Πάτησε Enter ή «Αναζήτηση» για κανονική αναζήτηση.';},
    onBusy:busy=>{target()?.setAttribute('aria-busy',String(busy));if(busy)status.textContent='Αναζήτηση…';}
  });
  const search=(immediate=false)=>{delete form.dataset.liveFallback;driver.update(makeUrl(),immediate);};
  input.addEventListener('compositionstart',()=>{composing=true;driver.dispose();});
  input.addEventListener('compositionend',()=>{composing=false;search();});
  input.addEventListener('input',()=>{if(!composing)search();});
  form.addEventListener('change',event=>{if(event.target.matches('select'))search(true);});
  // The size control lives below the results and remains associated with this form.
  document.addEventListener('change',event=>{
    if(event.target.form!==form||form.contains(event.target))return;
    if(event.target.matches('.policy-hide-menu input[type=checkbox]')){
      const period=form.querySelector('[name="period"]');
      if(event.target.name==='hide_before'&&event.target.checked&&period?.value==='past')period.value='';
      search(true);
    }else if(event.target.matches('select[name="size"][form]'))search(true);
  });
  form.addEventListener('submit',event=>{
    const choice=event.submitter;
    if(choice?.hasAttribute('data-branch-value')){
      form.querySelector('input[name="branch"]').value=choice.dataset.branchValue;
      const picker=choice.closest('.branch-picker');
      picker.querySelector('.branch-selection').replaceChildren(...[...choice.childNodes].map(node=>node.cloneNode(true)));
      picker.querySelectorAll('[data-branch-value]').forEach(button=>{if(button===choice)button.setAttribute('aria-current','true');else button.removeAttribute('aria-current');});
      picker.open=false;picker.querySelector('summary').setAttribute('aria-label','Κλάδος: '+choice.textContent.trim());picker.querySelector('summary').focus();
    }
    if(form.dataset.liveFallback==='1')return;
    event.preventDefault();search(true);
  });
  window.addEventListener('pagehide',()=>driver.dispose());
})(typeof window!=='undefined'?window:globalThis);
