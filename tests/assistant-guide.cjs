'use strict';
const assert=require('node:assert/strict');
const {advice,topicFor,idleOffer}=require('../public/assets/assistant-guide.js');
let checks=0;
function check(label,fn){fn();checks++;console.log('PASS '+label);}
const menu=routes=>Object.fromEntries(routes.map(page=>[page,{href:'index.php?page='+page,label:page}]));
check('platform renewals refer to offices, never office-only renewal route',()=>{const r=advice({role:'platform',available:menu(['offices'])},'Πού βλέπω τις λήξεις;');assert.equal(r.link.href,'index.php?page=offices');assert.match(r.text,/χώρο κάθε γραφείου/);});
check('platform email guides to platform settings and staging recipients',()=>{const r=advice({role:'platform',available:menu(['settings'])},'Πώς ρυθμίζω SMTP;');assert.match(r.text,/Ρυθμίσεις πλατφόρμας/);assert.match(r.text,/staging/);});
check('office guidance has a usable renewal route',()=>assert.equal(advice({role:'office',available:menu(['renewals'])},'Λήξεις').link.href,'index.php?page=renewals'));
check('insured guidance only uses personal policies',()=>{const r=advice({role:'insured',available:menu(['policies'])},'λήξεις');assert.match(r.text,/Τα συμβόλαιά μου/);assert.equal(r.link.href,'index.php?page=policies');});
check('missing permission never links or recommends an unavailable route',()=>{const r=advice({role:'office',available:{}},'Πώς προσθέτω πελάτη;');assert.equal(r.link,null);assert.match(r.text,/δεν είναι διαθέσιμη/);});
check('Greek accents and topic inference',()=>{assert.equal(topicFor('ΣΥΓΧΡΟΝΙΣΜΟΣ'),'imports');assert.equal(topicFor('Πώς στέλνω EMAIL;'),'email');assert.equal(topicFor('ΠΕΛΑΤΕΣ'),'customers');});
function clock(){let time=0,id=0;const tasks=new Map();let count=0,hidden=false;const idle=idleOffer({schedule:(fn,ms)=>{tasks.set(++id,{fn,at:time+ms});return id;},cancel:i=>tasks.delete(i),canOffer:()=>!hidden,onOffer:()=>count++,onHide:()=>{},delay:25000});return {idle,get count(){return count;},hide:v=>hidden=v,tick(ms){time+=ms;for(const [i,t]of [...tasks])if(t.at<=time){tasks.delete(i);t.fn();}}};}
check('offer waits exactly 25 seconds',()=>{const c=clock();c.idle.activity();c.tick(24999);assert.equal(c.count,0);c.tick(1);assert.equal(c.count,1);});
check('activity resets the 25-second delay',()=>{const c=clock();c.idle.activity();c.tick(20000);c.idle.activity();c.tick(5000);assert.equal(c.count,0);c.tick(20000);assert.equal(c.count,1);});
check('offer appears only once per page view',()=>{const c=clock();c.idle.activity();c.tick(25000);c.idle.activity();c.tick(100000);assert.equal(c.count,1);});
check('open panel suppresses idle offer after closing too',()=>{const c=clock();c.idle.activity();c.idle.setOpen(true);c.tick(25000);c.idle.setOpen(false);c.tick(25000);assert.equal(c.count,0);});
check('dismissed offer never reappears on the same view',()=>{const c=clock();c.idle.activity();c.idle.dismiss();c.tick(50000);c.idle.activity();c.tick(50000);assert.equal(c.count,0);});
check('hidden page cannot show a prompt; return restarts delay',()=>{const c=clock();c.idle.activity();c.hide(true);c.idle.pause();c.tick(50000);assert.equal(c.count,0);c.hide(false);c.idle.activity();c.tick(25000);assert.equal(c.count,1);});
console.log('PASS total '+checks);
