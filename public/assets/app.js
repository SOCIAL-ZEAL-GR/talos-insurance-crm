'use strict';
// No customer records or tokens are kept in browser storage.
const root=document.documentElement,panel=document.querySelector('#talos-panel-preview');
const preference='talos-theme';
const themeButton=document.querySelector('#theme-toggle');
function applyTheme(theme){root.dataset.theme=theme;if(panel)panel.dataset.theme=theme;if(themeButton){themeButton.innerHTML='<i data-lucide="'+(theme==='dark'?'sun':'moon')+'" aria-hidden="true"></i><span>'+(theme==='dark'?'Light':'Dark')+'</span>';themeButton.setAttribute('aria-pressed',String(theme==='dark'));}window.lucide?.createIcons();}
let theme='light';try{if(localStorage.getItem(preference)==='dark')theme='dark';}catch{}applyTheme(theme);
themeButton?.addEventListener('click',()=>{const theme=root.dataset.theme==='dark'?'light':'dark';applyTheme(theme);try{localStorage.setItem(preference,theme);}catch{}});
document.querySelector('#menu-toggle')?.addEventListener('click',e=>{const side=document.querySelector('.tl-sidebar');side?.classList.toggle('tl-menuopen');e.currentTarget.setAttribute('aria-expanded',String(side?.classList.contains('tl-menuopen')));});
for(const host of document.querySelectorAll('[data-chart]')) {
 const data=JSON.parse(host.dataset.chart),entries=Object.entries(data),max=Math.max(1,...entries.flatMap(([,v])=>[v.sales,v.received]));
 const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg');svg.setAttribute('viewBox','0 0 1000 250');svg.setAttribute('role','img');svg.setAttribute('aria-label','Ημερήσια ποσά σε ευρώ. Αναλυτικές τιμές στον πίνακα.');
 for(let i=0;i<=4;i++){const line=document.createElementNS(ns,'line');line.setAttribute('x1','75');line.setAttribute('x2','975');line.setAttribute('y1',String(20+i*48));line.setAttribute('y2',String(20+i*48));line.classList.add('gridline');svg.append(line);const t=document.createElementNS(ns,'text');t.setAttribute('x','0');t.setAttribute('y',String(25+i*48));t.textContent=new Intl.NumberFormat('el-GR',{minimumFractionDigits:2,maximumFractionDigits:2}).format(max*(1-i/4)/100)+' €';svg.append(t);}
 for(const [key,cls] of [['sales','sales-line'],['received','received-line']]) {const line=document.createElementNS(ns,'polyline');line.setAttribute('points',entries.map(([,d],i)=>`${75+i*900/Math.max(1,entries.length-1)},${212-d[key]/max*192}`).join(' '));line.classList.add(cls);svg.append(line);}
 for(const i of [...new Set([0,Math.floor((entries.length-1)/2),entries.length-1])]) {const t=document.createElementNS(ns,'text');t.setAttribute('x',String(75+i*900/Math.max(1,entries.length-1)));t.setAttribute('y','245');t.setAttribute('text-anchor',i===0?'start':i===entries.length-1?'end':'middle');t.textContent=entries[i][0];svg.append(t);}host.append(svg);
}
// Display preferences affect presentation only, never server authorization.
for(const [index,table] of [...document.querySelectorAll('main table')].entries()) {
 if(!table.tHead||table.tHead.rows[0].cells.length<4)continue;
 const headers=[...table.tHead.rows[0].cells],box=document.createElement('details'),summary=document.createElement('summary');
 summary.textContent='Εμφάνιση / απόκρυψη στηλών';box.append(summary);box.className='column-settings';
 const key='talos-columns:'+document.body.dataset.user+':'+new URLSearchParams(location.search).get('page')+':'+index;
 let hidden=[];try{hidden=JSON.parse(localStorage.getItem(key)||'[]');}catch{}
 const apply=()=>{for(const row of table.rows)for(const [i,cell]of [...row.cells].entries())cell.hidden=hidden.includes(i);};
 for(const [i,head]of headers.entries()){const label=document.createElement('label');label.className='tick';const input=document.createElement('input');input.type='checkbox';input.checked=!hidden.includes(i);input.addEventListener('change',()=>{hidden=input.checked?hidden.filter(x=>x!==i):[...new Set([...hidden,i])];apply();try{localStorage.setItem(key,JSON.stringify(hidden));}catch{}});label.append(input,document.createTextNode(head.textContent));box.append(label);}
 (table.closest('.tl-box')||table.parentElement).before(box);apply();
}
// Customer card sections retain real server-rendered data and permissions.
const clientTabs=[...document.querySelectorAll('[data-client-tab]')];
if(clientTabs.length){const chooseClientTab=()=>{const requested=location.hash.replace('#customer-','');const active=clientTabs.find(t=>t.dataset.clientTab===requested)?.dataset.clientTab||clientTabs[0].dataset.clientTab;for(const tab of clientTabs){tab.setAttribute('aria-pressed',String(tab.dataset.clientTab===active));if(tab.dataset.clientTab===active)tab.setAttribute('aria-current','page');else tab.removeAttribute('aria-current');}for(const section of document.querySelectorAll('[data-client-panel]'))section.hidden=section.dataset.clientPanel!==active;};chooseClientTab();window.addEventListener('hashchange',chooseClientTab);}

// A changed list select applies its GET state immediately; typing still uses Enter/Search.
for (const form of document.querySelectorAll('[data-auto-filter]')) {
  form.addEventListener('change', event => {
    if (event.target.matches('select')) form.requestSubmit();
  });
}
