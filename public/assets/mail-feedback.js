'use strict';
// SMTP feedback stays next to the action. Native POST remains available without JS.
for (const form of document.querySelectorAll('form[data-mail-feedback]')) {
 const kind=form.dataset.mailFeedback,box=document.getElementById(kind==='test'?'mail-test-result':'mail-save-result'),button=form.querySelector('button[type=submit],button:not([type])');
 if(!box||!button)continue;
 const original=button.textContent;
 const titles={submitted:'Ο mail server αποδέχθηκε το email',saved:'Οι ρυθμίσεις αποθηκεύτηκαν',blocked:'Η δοκιμή μπλοκαρίστηκε',failed:'Η αποστολή απέτυχε',unknown:'Το αποτέλεσμα είναι αβέβαιο',sending:'Η δοκιμή εκκρεμεί',queued:'Η δοκιμή δεν έχει σταλεί',error:'Η ενέργεια δεν ολοκληρώθηκε',waiting:'Γίνεται έλεγχος αποστολής…'};
 const show=result=>{box.replaceChildren();box.dataset.state=result.status||'error';const title=document.createElement('h3'),message=document.createElement('p');title.textContent=result.status==='waiting'&&kind==='save'?'Αποθηκεύονται οι ρυθμίσεις…':titles[result.status]||'Αποτέλεσμα ενέργειας';message.textContent=result.message||'Δεν επιστράφηκε αποτέλεσμα.';box.append(title,message);if(result.recipient){const p=document.createElement('p');p.textContent='Παραλήπτης: '+result.recipient;box.append(p);}if(result.reference){const small=document.createElement('small');small.textContent='Αναφορά δοκιμής: '+result.reference+(result.created_at?' · Καταχώριση: '+result.created_at+' UTC':'');box.append(small);}};
 let busy=false;
 form.addEventListener('submit',async event=>{
  event.preventDefault();if(busy)return;busy=true;
  const body=new FormData(form);button.disabled=true;button.textContent=kind==='test'?'Γίνεται αποστολή…':'Αποθήκευση…';form.setAttribute('aria-busy','true');
  show({status:'waiting',message:kind==='test'?'Η δοκιμή εκτελείται. Περιμένετε το αποτέλεσμα· δεν χρειάζεται δεύτερο πάτημα.':'Αποθηκεύονται οι ρυθμίσεις του mail server…'});
  box.scrollIntoView({block:'nearest'});box.focus({preventScroll:true});
  const abort=new AbortController(),timer=setTimeout(()=>abort.abort(),35000);
  try{
   const response=await fetch(form.getAttribute('action')||location.href,{method:'POST',body,headers:{Accept:'application/json'},credentials:'same-origin',signal:abort.signal});
   if(response.redirected||!response.headers.get('content-type')?.includes('application/json'))throw Error('unexpected-response');
   const result=await response.json();if(typeof result.status!=='string'||typeof result.message!=='string')throw Error('invalid-response');
   show(result);
   if(kind==='save'&&typeof result.transport==='string')for(const label of document.querySelectorAll('[data-mail-transport]'))label.textContent=result.transport;
   const nonce=form.querySelector('[name=submission_id]');if(nonce&&result.next_submission_id)nonce.value=result.next_submission_id;
  }catch{
   show({status:'unknown',message:kind==='test'?'Δεν λάβαμε τελικό αποτέλεσμα από την εφαρμογή. Μην επαναλάβετε αμέσως την αποστολή. Πατήστε «Έλεγχος τελευταίου καταγεγραμμένου αποτελέσματος» για να δείτε τι καταγράφηκε.':'Δεν λάβαμε επιβεβαίωση αποθήκευσης. Ανανεώστε τη σελίδα για να ελέγξετε ποια στοιχεία έχουν καταγραφεί.'});
  }finally{clearTimeout(timer);busy=false;button.disabled=false;button.textContent=original;form.removeAttribute('aria-busy');box.focus({preventScroll:true});}
 });
}
// Native POST/redirect and validation failures focus the matching result, even below the fold.
const feedbackTarget=['#mail-test-result','#mail-save-result','#source-result'].includes(location.hash)?document.getElementById(location.hash.slice(1)):null;
if(feedbackTarget){feedbackTarget.scrollIntoView({block:'center'});feedbackTarget.focus({preventScroll:true});}
