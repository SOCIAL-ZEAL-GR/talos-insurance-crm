'use strict';
(() => {
 const host=document.querySelector('.talos-assistant');
 if(!host||!window.TalosGuide)return;
 const launch=host.querySelector('#assistant-launch'),panel=host.querySelector('#assistant-panel'),messages=host.querySelector('#assistant-messages'),question=host.querySelector('#assistant-question'),nudge=host.querySelector('#assistant-nudge');
 let available={};
 try{available=JSON.parse(host.dataset.assistantRoutes||'{}');}catch{}
 for(const anchor of document.querySelectorAll('.tl-sidebar a.tl-navitem')) {
   const url=new URL(anchor.href,location.href);
   if(url.origin===location.origin)available[url.searchParams.get('page')]={href:anchor.href,label:anchor.textContent.trim()};
 }
 const context={role:host.dataset.assistantRole,page:host.dataset.assistantPage,available};
 const pageHints={settings:'Μπορώ να βοηθήσω με τις ρυθμίσεις;',imports:'Χρειάζεσαι βοήθεια με τον συγχρονισμό;',analytics:'Να σε βοηθήσω με την ανάλυση;',integrations:'Να δούμε τις συνδέσεις του γραφείου;'};
 host.querySelector('#assistant-nudge-open').textContent=pageHints[context.page]||'Μπορώ να βοηθήσω;';
 const reducedMotion=window.matchMedia('(prefers-reduced-motion: reduce)');
 const eyes=window.TalosGuide.blink({schedule:setTimeout,cancel:clearTimeout,onClose:()=>host.classList.add('assistant-blinking'),onOpen:()=>host.classList.remove('assistant-blinking'),canAnimate:()=>!document.hidden&&!reducedMotion.matches});
 reducedMotion.addEventListener('change',()=>eyes.resume());
 let hideTimer=null;
 const hideNudge=()=>{nudge.hidden=true;host.classList.remove('assistant-attention');if(hideTimer!==null)clearTimeout(hideTimer);hideTimer=null;};
 const idle=window.TalosGuide.idleOffer({schedule:setTimeout,cancel:clearTimeout,canOffer:()=>!document.hidden,onHide:hideNudge,onOffer:()=>{nudge.hidden=false;host.classList.add('assistant-attention');hideTimer=setTimeout(()=>idle.offerExpired(),15000);}});
 function setOpen(open,restoreFocus=true){panel.hidden=!open;launch.setAttribute('aria-expanded',String(open));idle.setOpen(open);if(open)question.focus();else if(restoreFocus)launch.focus();}
 launch.addEventListener('click',()=>setOpen(panel.hidden));
 host.querySelector('#assistant-close').addEventListener('click',()=>setOpen(false));
 host.querySelector('#assistant-nudge-open').addEventListener('click',()=>setOpen(true));
 host.querySelector('#assistant-nudge-close').addEventListener('click',()=>idle.dismiss());
 document.addEventListener('keydown',event=>{if(event.key==='Escape'){if(!panel.hidden)setOpen(false);else if(!nudge.hidden)idle.dismiss();}});
 let answering=false,previous='';
 async function reply(text,topic='') {
   if(answering)return;
   answering=true;
   const user=document.createElement('p'),answer=document.createElement('p');
   user.className='assistant-user';user.textContent=text;answer.textContent='Ελέγχω…';messages.append(user,answer);
   const form=host.querySelector('#assistant-form'),buttons=[...host.querySelectorAll('[data-help-topic], #assistant-form button')];
   buttons.forEach(b=>b.disabled=true);form.setAttribute('aria-busy','true');
   let timer;
   try{
     const controller=new AbortController();timer=setTimeout(()=>controller.abort(),15000);
     const body=new URLSearchParams({action:'assistant-ask',csrf:form.querySelector('[name="csrf"]').value,question:text,previous});
     const response=await fetch(form.dataset.endpoint,{method:'POST',body,credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json'}});
     const data=await response.json();
     if(!response.ok&&!data.text)throw new Error('Assistant unavailable');
     const fallback=data.handled?null:window.TalosGuide.advice(context,text,topic);
     const result=fallback?{text:fallback.text,links:fallback.link?[fallback.link]:[]}:data;
     answer.textContent=result.text;
     if(data.handled&&response.ok)previous=data.context||text;
     for(const route of result.links||[]){
       const target=new URL(route.href,location.href);if(target.origin!==location.origin||!['http:','https:'].includes(target.protocol))continue;
       const link=document.createElement('a');link.href=target.href;link.textContent=route.label;link.className='assistant-route';answer.append(document.createElement('br'),link);
     }
   }catch(error){
     const local=window.TalosGuide.advice(context,text,topic);
     answer.textContent='Δεν μπόρεσα να ανακτήσω στοιχεία από τη βάση. Δοκίμασε ξανά. '+local.text;
     if(local.link){const link=document.createElement('a');link.href=local.link.href;link.textContent='Άνοιγμα: '+local.link.label;link.className='assistant-route';answer.append(document.createElement('br'),link);}
   }finally{
     clearTimeout(timer);answering=false;buttons.forEach(b=>b.disabled=false);form.removeAttribute('aria-busy');
     while(messages.children.length>12)messages.firstElementChild.remove();messages.scrollTop=messages.scrollHeight;
   }
 }
 for(const button of host.querySelectorAll('[data-help-topic]'))button.addEventListener('click',()=>reply(button.textContent,button.dataset.helpTopic));
 host.querySelector('#assistant-form').addEventListener('submit',event=>{event.preventDefault();if(answering)return;const text=question.value.trim();if(text){reply(text);question.value='';}});
 for(const type of ['pointerdown','keydown','input','scroll','focusout'])document.addEventListener(type,event=>{if(!host.contains(event.target))idle.activity();},{passive:true});
 document.addEventListener('visibilitychange',()=>{if(document.hidden){idle.pause();hideNudge();eyes.pause();}else{idle.activity();eyes.resume();}});
 window.addEventListener('pagehide',()=>{idle.destroy();hideNudge();eyes.pause();});
 window.addEventListener('pageshow',()=>{idle.activity();eyes.resume();});
 idle.activity();
 eyes.resume();
})();
