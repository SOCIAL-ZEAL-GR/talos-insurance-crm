'use strict';
// No customer records or tokens are kept in browser storage.
const root=document.documentElement,panel=document.querySelector('#talos-panel-preview');
const preference='talos-theme';
const themeButton=document.querySelector('#theme-toggle');
function applyTheme(theme){root.dataset.theme=theme;if(panel)panel.dataset.theme=theme;if(themeButton){themeButton.innerHTML='<i data-lucide="'+(theme==='dark'?'sun':'moon')+'" aria-hidden="true"></i><span>'+(theme==='dark'?'Light':'Dark')+'</span>';themeButton.setAttribute('aria-pressed',String(theme==='dark'));}window.lucide?.createIcons();}
let theme='light';try{if(localStorage.getItem(preference)==='dark')theme='dark';}catch{}applyTheme(theme);
themeButton?.addEventListener('click',()=>{const theme=root.dataset.theme==='dark'?'light':'dark';applyTheme(theme);try{localStorage.setItem(preference,theme);}catch{}});
// Desktop compact rail and mobile drawer use independent state.
(() => {
 const toggle=document.querySelector('#menu-toggle'),side=document.querySelector('#tl-sidebar'),backdrop=document.querySelector('#sidebar-backdrop');
 if(!toggle||!side||!panel)return;
 const mobile=window.matchMedia('(max-width:650px)'),key='talos-sidebar-collapsed:'+document.body.dataset.user;
 let collapsed=false,open=false;
 try{collapsed=localStorage.getItem(key)==='1';}catch{}
 const railIcon='<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M9 3v18"/></svg>';
 const menuIcon='<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';
 function render(){
  panel.dataset.sidebarCollapsed=String(collapsed);
  side.classList.toggle('tl-menuopen',mobile.matches&&open);
  side.inert=mobile.matches&&!open;
  backdrop.hidden=!(mobile.matches&&open);
  const expanded=mobile.matches?open:!collapsed;
  const label=mobile.matches?(open?'Κλείσιμο μενού':'Άνοιγμα μενού'):(collapsed?'Ανάπτυξη πλαϊνής μπάρας':'Σύμπτυξη πλαϊνής μπάρας');
  toggle.setAttribute('aria-expanded',String(expanded));toggle.setAttribute('aria-label',label);toggle.title=label;
  toggle.innerHTML=mobile.matches?menuIcon:railIcon;
 }
 function close(restoreFocus=true){open=false;render();if(restoreFocus)toggle.focus();}
 toggle.addEventListener('click',()=>{if(mobile.matches){open=!open;render();if(open)side.querySelector('#sidebar-close').focus();}else{collapsed=!collapsed;try{localStorage.setItem(key,collapsed?'1':'0');}catch{}render();}});
 document.querySelector('#sidebar-close')?.addEventListener('click',()=>close());
 backdrop?.addEventListener('click',()=>close());
 side.addEventListener('click',event=>{if(mobile.matches&&event.target.closest('a'))close(false);});
 document.addEventListener('keydown',event=>{if(event.key==='Escape'&&mobile.matches&&open)close();});
 mobile.addEventListener('change',()=>{open=false;render();});
 render();
})();
for(const host of document.querySelectorAll('[data-chart]')) {
 const data=JSON.parse(host.dataset.chart),entries=Object.entries(data),max=Math.max(1,...entries.flatMap(([,v])=>[v.sales,v.received]));
 const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg');svg.setAttribute('viewBox','0 0 1000 250');svg.setAttribute('role','img');svg.setAttribute('aria-label','Ημερήσια ποσά σε ευρώ. Αναλυτικές τιμές στον πίνακα.');
 for(let i=0;i<=4;i++){const line=document.createElementNS(ns,'line');line.setAttribute('x1','75');line.setAttribute('x2','975');line.setAttribute('y1',String(20+i*48));line.setAttribute('y2',String(20+i*48));line.classList.add('gridline');svg.append(line);const t=document.createElementNS(ns,'text');t.setAttribute('x','0');t.setAttribute('y',String(25+i*48));t.textContent=new Intl.NumberFormat('el-GR',{minimumFractionDigits:2,maximumFractionDigits:2}).format(max*(1-i/4)/100)+' €';svg.append(t);}
 for(const [key,cls] of [['sales','sales-line'],['received','received-line']]) {const line=document.createElementNS(ns,'polyline');line.setAttribute('points',entries.map(([,d],i)=>`${75+i*900/Math.max(1,entries.length-1)},${212-d[key]/max*192}`).join(' '));line.classList.add(cls);svg.append(line);}
 for(const i of [...new Set([0,Math.floor((entries.length-1)/2),entries.length-1])]) {const t=document.createElementNS(ns,'text');t.setAttribute('x',String(75+i*900/Math.max(1,entries.length-1)));t.setAttribute('y','245');t.setAttribute('text-anchor',i===0?'start':i===entries.length-1?'end':'middle');t.textContent=entries[i][0].split('-').reverse().join('/');svg.append(t);}host.append(svg);
}
// Column identities survive partial list refreshes; changed layouts get a separate key.
function setupColumnSettings(scope=document) {
 for(const [index,table] of [...scope.querySelectorAll(scope===document?'main table':'table')].entries()) {
  if(table.dataset.columnsReady||!table.tHead||table.tHead.rows[0].cells.length<4)continue;
  table.dataset.columnsReady='1';
  const headers=[...table.tHead.rows[0].cells],box=document.createElement('details'),summary=document.createElement('summary');
  const names=headers.map(h=>h.dataset.columnLabel||h.textContent.trim());
  summary.textContent='Εμφάνιση / απόκρυψη στηλών';box.append(summary);box.className='column-settings list-tool-menu';
  const key='talos-columns-v2:'+document.body.dataset.user+':'+new URLSearchParams(location.search).get('page')+':'+index+':'+names.join('|');
  let hidden=[];try{const saved=JSON.parse(localStorage.getItem(key)||'[]');if(Array.isArray(saved))hidden=saved.filter(n=>names.includes(n));}catch{}
  const apply=()=>{for(const row of table.rows){if(row.cells.length===1&&row.cells[0].colSpan>1){row.cells[0].colSpan=Math.max(1,names.filter(n=>!hidden.includes(n)).length);row.cells[0].hidden=false;continue;}for(const [i,cell]of [...row.cells].entries())cell.hidden=hidden.includes(names[i]);}};
  for(const [i,head]of headers.entries()){const label=document.createElement('label');label.className='tick';const input=document.createElement('input');input.type='checkbox';input.checked=!hidden.includes(names[i]);input.addEventListener('change',()=>{hidden=input.checked?hidden.filter(x=>x!==names[i]):[...new Set([...hidden,names[i]])];apply();try{localStorage.setItem(key,JSON.stringify(hidden));}catch{}});label.append(input,document.createTextNode(names[i]));box.append(label);}
  const tools=table.closest('#policy-results')?.querySelector('.policy-list-tools');
  if(tools)tools.prepend(box);else (table.closest('.tl-box')||table.parentElement).before(box);apply();
 }
}
window.TalosColumns={init:setupColumnSettings};setupColumnSettings();
// Customer card sections retain real server-rendered data and permissions.
const clientTabs=[...document.querySelectorAll('[data-client-tab]')];
if(clientTabs.length){const chooseClientTab=()=>{const requested=location.hash.replace('#customer-','');const active=clientTabs.find(t=>t.dataset.clientTab===requested)?.dataset.clientTab||clientTabs[0].dataset.clientTab;for(const tab of clientTabs){tab.setAttribute('aria-pressed',String(tab.dataset.clientTab===active));if(tab.dataset.clientTab===active)tab.setAttribute('aria-current','page');else tab.removeAttribute('aria-current');}for(const section of document.querySelectorAll('[data-client-panel]'))section.hidden=section.dataset.clientPanel!==active;};chooseClientTab();window.addEventListener('hashchange',chooseClientTab);}

// A changed list select applies its GET state immediately; typing still uses Enter/Search.
for (const form of document.querySelectorAll('[data-auto-filter]')) {
  form.addEventListener('change', event => {
    if (!form.hasAttribute('data-live-search') && event.target.matches('select, input[type=radio][name=chart]')) form.requestSubmit();
  });
}

// Native details-based branch picker: identical server-rendered SVGs, no emoji fallbacks.
document.addEventListener('pointerdown',event=>{for(const picker of document.querySelectorAll('.branch-picker[open]'))if(!picker.contains(event.target))picker.open=false;});
document.addEventListener('keydown',event=>{if(event.key==='Escape'){const picker=event.target.closest?.('.branch-picker[open]');if(picker){picker.open=false;picker.querySelector('summary').focus();}}});

// Client-side filtering leaves hidden checkbox selections intact for the server.
for(const search of document.querySelectorAll('[data-folder-search]')){
 const list=search.closest('form').querySelector('[data-folder-options]');
 const normalize=value=>value.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase('el-GR');
 search.addEventListener('input',()=>{for(const label of list.querySelectorAll('label'))label.hidden=!normalize(label.textContent).includes(normalize(search.value));});
}
