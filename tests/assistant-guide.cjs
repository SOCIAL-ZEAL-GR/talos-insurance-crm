'use strict';
const assert=require('node:assert/strict');
const {advice,topicFor,idleOffer,blink}=require('../public/assets/assistant-guide.js');
let checks=0;
function check(label,fn){fn();checks++;console.log('PASS '+label);}
const menu=routes=>Object.fromEntries(routes.map(page=>[page,{href:'index.php?page='+page,label:page}]));
check('platform renewals refer to offices, never office-only renewal route',()=>{const r=advice({role:'platform',available:menu(['offices'])},'Πού βλέπω τις λήξεις;');assert.equal(r.link.href,'index.php?page=offices');assert.match(r.text,/χώρο κάθε γραφείου/);});
check('platform email guides to platform settings and staging recipients',()=>{const r=advice({role:'platform',available:menu(['settings'])},'Πώς ρυθμίζω SMTP;');assert.match(r.text,/Ρυθμίσεις πλατφόρμας/);assert.match(r.text,/staging/);});
check('office guidance has a usable renewal route',()=>assert.equal(advice({role:'office',available:menu(['renewals'])},'Λήξεις').link.href,'index.php?page=renewals'));
check('insured guidance only uses personal policies',()=>{const r=advice({role:'insured',available:menu(['policies'])},'λήξεις');assert.match(r.text,/Τα συμβόλαιά μου/);assert.equal(r.link.href,'index.php?page=policies');});
check('missing permission never links or recommends an unavailable route',()=>{const r=advice({role:'office',available:{}},'Πώς προσθέτω πελάτη;');assert.equal(r.link,null);assert.match(r.text,/δεν είναι διαθέσιμη/);});
check('Greek accents and topic inference',()=>{assert.equal(topicFor('ΣΥΓΧΡΟΝΙΣΜΟΣ'),'imports');assert.equal(topicFor('Πώς στέλνω EMAIL;'),'email');assert.equal(topicFor('ΠΕΛΑΤΕΣ'),'customers');});
function clock(){let time=0,id=0;const tasks=new Map();let count=0,hidden=false;const idle=idleOffer({schedule:(fn,ms)=>{tasks.set(++id,{fn,at:time+ms});return id;},cancel:i=>tasks.delete(i),canOffer:()=>!hidden,onOffer:()=>count++,onHide:()=>{},delay:25000,now:()=>time});return {idle,get count(){return count;},hide:v=>hidden=v,tick(ms){time+=ms;for(const [i,t]of [...tasks])if(t.at<=time){tasks.delete(i);t.fn();}}};}
check('offer waits exactly 25 seconds',()=>{const c=clock();c.idle.activity();c.tick(24999);assert.equal(c.count,0);c.tick(1);assert.equal(c.count,1);});
check('activity resets the 25-second delay',()=>{const c=clock();c.idle.activity();c.tick(20000);c.idle.activity();c.tick(5000);assert.equal(c.count,0);c.tick(20000);assert.equal(c.count,1);});
check('expired offer returns after two minutes without page reload',()=>{const c=clock();c.idle.activity();c.tick(25000);c.idle.offerExpired();c.tick(119999);assert.equal(c.count,1);c.tick(1);assert.equal(c.count,2);});
check('open panel suppresses offers; closing rearms after cooldown',()=>{const c=clock();c.idle.activity();c.idle.setOpen(true);c.tick(25000);c.idle.setOpen(false);c.tick(119999);assert.equal(c.count,0);c.tick(1);assert.equal(c.count,1);});
check('dismissed offer respects two-minute cooldown then returns',()=>{const c=clock();c.idle.activity();c.idle.dismiss();c.tick(119999);assert.equal(c.count,0);c.tick(1);assert.equal(c.count,1);});
check('hidden page cannot show a prompt; return restarts delay',()=>{const c=clock();c.idle.activity();c.hide(true);c.idle.pause();c.tick(50000);assert.equal(c.count,0);c.hide(false);c.idle.activity();c.tick(25000);assert.equal(c.count,1);});
check('pagehide cancels delayed offers',()=>{const c=clock();c.idle.activity();c.idle.destroy();c.tick(25000);assert.equal(c.count,0);});
function blinkClock(){let time=0,id=0,allowed=true,closed=false;const tasks=new Map();const eyes=blink({schedule:(fn,ms)=>{tasks.set(++id,{fn,at:time+ms});return id;},cancel:i=>tasks.delete(i),onClose:()=>closed=true,onOpen:()=>closed=false,canAnimate:()=>allowed});return {eyes,get closed(){return closed;},allow:v=>allowed=v,tick(ms){time+=ms;for(const [i,t] of [...tasks])if(t.at<=time){tasks.delete(i);t.fn();}}};}
check('eyes visibly close then open on the first blink',()=>{const c=blinkClock();c.eyes.resume();c.tick(899);assert.equal(c.closed,false);c.tick(1);assert.equal(c.closed,true);c.tick(220);assert.equal(c.closed,false);});
check('natural double blink repeats after the pause',()=>{const c=blinkClock();c.eyes.resume();c.tick(900);c.tick(220);c.tick(180);assert.equal(c.closed,true);c.tick(220);assert.equal(c.closed,false);c.tick(4000);assert.equal(c.closed,true);});
check('paused eyes reopen and cancel delayed movement',()=>{const c=blinkClock();c.eyes.resume();c.tick(900);c.eyes.pause();assert.equal(c.closed,false);c.tick(10000);assert.equal(c.closed,false);});
check('reduced motion or hidden tab prevents blinking',()=>{const c=blinkClock();c.allow(false);c.eyes.resume();c.tick(10000);assert.equal(c.closed,false);});

check('unknown help on settings page stays with settings',()=>{const r=advice({role:'office',page:'settings',available:menu(['settings','policies'])},'Μπορείς να με βοηθήσεις;');assert.equal(r.link.href,'index.php?page=settings');assert.match(r.text,/Ρυθμίσεις γραφείου/);});
check('SMTP help opens the exact settings tab',()=>{const r=advice({role:'office',page:'settings',available:menu(['settings'])},'Πού είναι ο mail server;');assert.equal(r.link.href,'index.php?page=settings&tab=email');});
check('timezone help opens general settings',()=>assert.equal(advice({role:'office',available:menu(['settings'])},'ζώνη ώρας').link.href,'index.php?page=settings&tab=general'));
check('portfolio comparison stays explicitly central and future',()=>{const r=advice({role:'office',available:menu(['products'])},'σύγκριση όρων');assert.match(r.text,/κεντρικά/);assert.equal(r.link.href,'index.php?page=products&tab=portfolio');});
check('office API help identifies per-office credentials',()=>assert.match(advice({role:'office',available:menu(['integrations'])},'WordPress API').text,/δικό του HTTPS/));
check('permission denied contextual help never returns a route',()=>assert.equal(advice({role:'office',page:'analytics',available:{}},'Βοήθησέ με').link,null));

check('platform demo help links to real test chooser',()=>{const r=advice({role:'platform',page:'workspaces',available:menu(['workspaces'])},'Βοήθησέ με');assert.equal(r.link.href,'index.php?page=workspaces');assert.match(r.text,/Demo πελάτης/);});
check('demo help never grants a missing route',()=>assert.equal(advice({role:'platform',page:'workspaces',available:{}},'demo').link,null));
check('insured payment page help explains review',()=>{const r=advice({role:'insured',page:'payments',available:menu(['payments'])},'Πώς λειτουργεί;');assert.equal(r.link.href,'index.php?page=payments');assert.match(r.text,/επιβεβαίωση από το γραφείο/);});
check('insured bank help stays in personal payment methods',()=>assert.equal(advice({role:'insured',page:'methods',available:menu(['methods'])},'τράπεζες').link.href,'index.php?page=methods'));
console.log('PASS total '+checks);
