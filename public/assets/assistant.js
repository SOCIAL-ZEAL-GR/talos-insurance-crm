'use strict';
(() => {
 const host=document.querySelector('.talos-assistant');
 if(!host||!window.TalosGuide)return;
 const launch=host.querySelector('#assistant-launch'),panel=host.querySelector('#assistant-panel'),messages=host.querySelector('#assistant-messages'),question=host.querySelector('#assistant-question'),nudge=host.querySelector('#assistant-nudge');
 const available={};
 for(const anchor of document.querySelectorAll('.tl-sidebar a.tl-navitem')) {
   const url=new URL(anchor.href,location.href);
   if(url.origin===location.origin)available[url.searchParams.get('page')]={href:anchor.href,label:anchor.textContent.trim()};
 }
 const context={role:host.dataset.assistantRole,page:host.dataset.assistantPage,available};
 let hideTimer=null;
 const hideNudge=()=>{nudge.hidden=true;host.classList.remove('assistant-attention');if(hideTimer!==null)clearTimeout(hideTimer);hideTimer=null;};
 const idle=window.TalosGuide.idleOffer({schedule:setTimeout,cancel:clearTimeout,canOffer:()=>!document.hidden&&!document.activeElement?.matches('input,textarea,select,[contenteditable="true"]'),onHide:hideNudge,onOffer:()=>{nudge.hidden=false;host.classList.add('assistant-attention');hideTimer=setTimeout(hideNudge,12000);}});
 function setOpen(open,restoreFocus=true){panel.hidden=!open;launch.setAttribute('aria-expanded',String(open));idle.setOpen(open);if(open)question.focus();else if(restoreFocus)launch.focus();}
 launch.addEventListener('click',()=>setOpen(panel.hidden));
 host.querySelector('#assistant-close').addEventListener('click',()=>setOpen(false));
 host.querySelector('#assistant-nudge-open').addEventListener('click',()=>setOpen(true));
 host.querySelector('#assistant-nudge-close').addEventListener('click',()=>idle.dismiss());
 document.addEventListener('keydown',event=>{if(event.key==='Escape'){idle.dismiss();if(!panel.hidden)setOpen(false);}});
 function reply(text,topic='') {
   const result=window.TalosGuide.advice(context,text,topic),user=document.createElement('p'),answer=document.createElement('p');
   user.className='assistant-user';user.textContent=text;answer.textContent=result.text;
   if(result.link){const link=document.createElement('a');link.href=result.link.href;link.textContent='Άνοιγμα: '+result.link.label;link.className='assistant-route';answer.append(document.createElement('br'),link);}
   messages.append(user,answer);while(messages.children.length>12)messages.firstElementChild.remove();messages.scrollTop=messages.scrollHeight;
 }
 for(const button of host.querySelectorAll('[data-help-topic]'))button.addEventListener('click',()=>reply(button.textContent,button.dataset.helpTopic));
 host.querySelector('#assistant-form').addEventListener('submit',event=>{event.preventDefault();const text=question.value.trim();if(text){reply(text);question.value='';}});
 for(const type of ['pointerdown','keydown','input','scroll','focusout'])document.addEventListener(type,event=>{if(!host.contains(event.target))idle.activity();},{passive:true});
 document.addEventListener('visibilitychange',()=>{if(document.hidden){idle.pause();hideNudge();}else idle.activity();});
 window.addEventListener('pagehide',()=>{idle.destroy();hideNudge();});
 idle.activity();
})();
