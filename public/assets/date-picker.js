(function () {
 'use strict';
 const pad = n => String(n).padStart(2, '0');
 function makeDate(year, month, day) {
  const date = new Date(0); date.setUTCHours(0, 0, 0, 0); date.setUTCFullYear(year, month - 1, day); return date;
 }
 function parse(value) {
  const parts = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(value);
  if (!parts) return null;
  const [, day, month, year] = parts.map(Number), date = makeDate(year, month, day);
  return year >= 1 && date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day ? date : null;
 }
 const iso = date => String(date.getUTCFullYear()).padStart(4, '0') + '-' + pad(date.getUTCMonth() + 1) + '-' + pad(date.getUTCDate());
 const display = date => pad(date.getUTCDate()) + '/' + pad(date.getUTCMonth() + 1) + '/' + String(date.getUTCFullYear()).padStart(4, '0');
 function monthDays(year, month) {
  const first = makeDate(year, month, 1), offset = (first.getUTCDay() + 6) % 7;
  return Array.from({ length: 42 }, (_, index) => makeDate(year, month, 1 - offset + index));
 }
 if (typeof module !== 'undefined') module.exports = { parse, display, iso, monthDays };
 if (typeof document === 'undefined') return;
 const months = ['Ιανουάριος','Φεβρουάριος','Μάρτιος','Απρίλιος','Μάιος','Ιούνιος','Ιούλιος','Αύγουστος','Σεπτέμβριος','Οκτώβριος','Νοέμβριος','Δεκέμβριος'];
 const weekdays = ['Δε','Τρ','Τε','Πε','Πα','Σά','Κυ'];
 const fullDay = new Intl.DateTimeFormat('el-GR', { dateStyle: 'full', timeZone: 'UTC' });
 let active = null;
 let calendarSequence = 0;
 function initCalendars(root = document) {
 if (active && !active.control.isConnected) active.close(false);
 for (const input of root.querySelectorAll('[data-european-date]:not([data-calendar-ready])')) {
  input.dataset.calendarReady = '1';
  const index = calendarSequence++;
  const control = input.parentElement, today = makeDate(...input.dataset.today.split('-').map(Number));
  const toggle = document.createElement('button'); toggle.type = 'button'; toggle.className = 'date-toggle';
  toggle.setAttribute('aria-label', 'Άνοιγμα ημερολογίου: ' + (document.querySelector('label[for="' + input.id + '"]')?.textContent || 'Ημερομηνία'));
  toggle.setAttribute('aria-haspopup', 'dialog'); toggle.setAttribute('aria-expanded', 'false');
  toggle.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/></svg>';
  const popup = document.createElement('div'); popup.className = 'date-calendar'; popup.hidden = true;
  popup.id = 'talos-calendar-' + index; popup.setAttribute('role', 'dialog'); popup.setAttribute('aria-label', 'Επιλογή ημερομηνίας');
  if (typeof popup.showPopover === 'function') popup.setAttribute('popover', 'manual');
  toggle.setAttribute('aria-controls', popup.id);
  const header = document.createElement('div'); header.className = 'date-calendar-head';
  const previous = document.createElement('button'), next = document.createElement('button');
  for (const [button, label, text] of [[previous,'Προηγούμενος μήνας','‹'],[next,'Επόμενος μήνας','›']]) { button.type = 'button'; button.setAttribute('aria-label', label); button.textContent = text; }
  const month = document.createElement('select'); month.setAttribute('aria-label', 'Μήνας');
  months.forEach((name, i) => month.add(new Option(name, String(i + 1)))) ;
  const year = document.createElement('input'); year.type = 'number'; year.min = '1'; year.max = '9999'; year.setAttribute('aria-label', 'Έτος');
  header.append(previous, month, year, next);
  const table = document.createElement('table'); table.className = 'date-calendar-grid';
  const head = table.createTHead().insertRow(); weekdays.forEach(day => { const cell = document.createElement('th'); cell.scope = 'col'; cell.textContent = day; head.append(cell); });
  const body = table.createTBody();
  const footer = document.createElement('div'); footer.className = 'date-calendar-footer';
  const chooseToday = document.createElement('button'), clear = document.createElement('button');
  chooseToday.type = clear.type = 'button'; chooseToday.textContent = 'Σήμερα'; clear.textContent = 'Καθαρισμός'; footer.append(chooseToday, clear);
  popup.append(header, table, footer); control.append(toggle, popup);
  let view = parse(input.value) || today;
  const validate = () => input.setCustomValidity(input.value && !parse(input.value) ? 'Συμπλήρωσε έγκυρη ημερομηνία ως ηη/μμ/εεεε.' : '');
  const close = restore => { if (popup.hasAttribute('popover') && popup.matches(':popover-open')) popup.hidePopover(); popup.hidden = true; toggle.setAttribute('aria-expanded', 'false'); if (active?.popup === popup) active = null; if (restore) toggle.focus(); };
  const pick = date => { input.value = date ? display(date) : ''; validate(); input.dispatchEvent(new Event('input', { bubbles: true })); input.dispatchEvent(new Event('change', { bubbles: true })); close(false); input.focus(); };
  function render(focusDate) {
   const selected = parse(input.value), selectedIso = selected ? iso(selected) : '';
   month.value = String(view.getUTCMonth() + 1); year.value = String(view.getUTCFullYear());
   table.setAttribute('aria-label', months[view.getUTCMonth()] + ' ' + view.getUTCFullYear()); body.replaceChildren();
   const days = monthDays(view.getUTCFullYear(), view.getUTCMonth() + 1);
   for (let rowIndex = 0; rowIndex < 6; rowIndex++) {
    const row = body.insertRow();
    for (const date of days.slice(rowIndex * 7, rowIndex * 7 + 7)) {
     const cell = row.insertCell(), button = document.createElement('button'), key = iso(date);
     button.type = 'button'; button.textContent = String(date.getUTCDate()); button.dataset.date = key;
     button.setAttribute('aria-label', fullDay.format(date)); button.setAttribute('aria-pressed', String(key === selectedIso));
     if (key === iso(today)) button.setAttribute('aria-current', 'date');
     if (date.getUTCMonth() !== view.getUTCMonth()) button.className = 'outside-month';
     button.disabled = date.getUTCFullYear() < 1 || date.getUTCFullYear() > 9999;
     button.tabIndex = key === (focusDate || selectedIso || iso(today)) ? 0 : -1;
     button.addEventListener('click', () => pick(date)); cell.append(button);
    }
   }
   const focus = body.querySelector('[data-date="' + (focusDate || selectedIso || iso(today)) + '"]') || body.querySelector('button:not(.outside-month):not(:disabled)');
   if (focus) { focus.tabIndex = 0; if (focusDate) focus.focus(); }
  }
  function moveMonth(delta) {
   const candidate = makeDate(view.getUTCFullYear(), view.getUTCMonth() + 1 + delta, 1);
   if (candidate.getUTCFullYear() >= 1 && candidate.getUTCFullYear() <= 9999) { view = candidate; render(); }
  }
  toggle.addEventListener('click', () => {
   if (!popup.hidden) { close(true); return; }
   active?.close(false); view = parse(input.value) || today; popup.hidden = false; if (popup.hasAttribute('popover')) popup.showPopover();
   render();
   const rect = control.getBoundingClientRect(), height = popup.getBoundingClientRect().height;
   popup.style.left = Math.max(12, Math.min(rect.left, window.innerWidth - popup.offsetWidth - 12)) + 'px';
   popup.style.top = Math.max(12, rect.bottom + height + 6 < window.innerHeight ? rect.bottom + 6 : rect.top - height - 6) + 'px';
   toggle.setAttribute('aria-expanded', 'true'); active = { popup, control, close }; render(iso(view));
  });
  previous.addEventListener('click', () => moveMonth(-1)); next.addEventListener('click', () => moveMonth(1));
  month.addEventListener('change', event => { event.stopPropagation(); view = makeDate(view.getUTCFullYear(), Number(month.value), 1); render(); });
  year.addEventListener('change', event => { event.stopPropagation(); const value = Number(year.value); if (Number.isInteger(value) && value >= 1 && value <= 9999) view = makeDate(value, view.getUTCMonth() + 1, 1); render(); });
  year.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); year.dispatchEvent(new Event('change')); } });
  chooseToday.addEventListener('click', () => pick(today)); clear.addEventListener('click', () => pick(null));
  input.addEventListener('input', validate); input.addEventListener('change', validate); validate();
  popup.addEventListener('keydown', event => {
   if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(true); return; }
   const target = event.target.closest('[data-date]'); if (!target) return;
   const date = makeDate(...target.dataset.date.split('-').map(Number)), offsets = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
   if (event.key in offsets) date.setUTCDate(date.getUTCDate() + offsets[event.key]);
   else if (event.key === 'Home') date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);
   else if (event.key === 'End') date.setUTCDate(date.getUTCDate() + 6 - (date.getUTCDay() + 6) % 7);
   else return;
   event.preventDefault(); if (date.getUTCFullYear() < 1 || date.getUTCFullYear() > 9999) return; view = date; render(iso(date));
  });
  control.addEventListener('focusout', event => { if (event.relatedTarget && !control.contains(event.relatedTarget)) close(false); });
 }
 }
 window.TalosDates = { init: initCalendars };
 initCalendars();
 document.addEventListener('pointerdown', event => { if (active && !active.control.contains(event.target)) active.close(false); });
 window.addEventListener('resize', () => active?.close(false));
 window.addEventListener('scroll', event => { if (active && !active.popup.contains(event.target)) active.close(false); }, true);
})();
