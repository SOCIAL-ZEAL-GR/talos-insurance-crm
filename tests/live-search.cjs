'use strict';
const assert=require('node:assert/strict');
const {createDriver}=require('../public/assets/live-search.js');
let count=0;
const tick=()=>new Promise(resolve=>setImmediate(resolve));
function fixture(){let next=0;const timers=new Map(),requests=[],results=[],errors=[],busy=[];const driver=createDriver({schedule:fn=>{timers.set(++next,fn);return next;},cancel:id=>timers.delete(id),abort:()=>new AbortController(),onBusy:v=>busy.push(v),onResult:(r,u)=>results.push({r,u}),onError:e=>errors.push(e),request:(u,signal)=>new Promise((resolve,reject)=>requests.push({u,signal,resolve,reject}))});return {driver,timers,requests,results,errors,busy,flush(){for(const fn of timers.values())fn();timers.clear();}};}
async function check(label,fn){await fn();count++;console.log('PASS '+label);}
(async()=>{
 await check('rapid typing produces only one delayed request',async()=>{const f=fixture();f.driver.update('a');f.driver.update('ab');f.driver.update('abc');assert.equal(f.requests.length,0);assert.equal(f.timers.size,1);f.flush();assert.equal(f.requests.length,1);assert.equal(f.requests[0].u,'abc');});
 await check('new typing aborts request immediately before next debounce',async()=>{const f=fixture();f.driver.update('old',true);f.driver.update('new');assert.equal(f.requests[0].signal.aborted,true);assert.equal(f.requests.length,1);});
 await check('late response cannot overwrite latest search',async()=>{const f=fixture();f.driver.update('old',true);f.driver.update('new',true);f.requests[1].resolve('new rows');await tick();f.requests[0].resolve('old rows');await tick();assert.deepEqual(f.results,[{r:'new rows',u:'new'}]);});
 await check('clear search sends empty query as latest request',async()=>{const f=fixture();f.driver.update('?q=name',true);f.driver.update('?q=',true);f.requests[1].resolve('all rows');await tick();assert.equal(f.results[0].u,'?q=');});
 await check('failed request preserves prior results and reports fallback',async()=>{const f=fixture();f.driver.update('first',true);f.requests[0].resolve('rows');await tick();f.driver.update('second',true);f.requests[1].reject(new Error('network'));await tick();assert.equal(f.results.length,1);assert.equal(f.errors.length,1);assert.equal(f.busy.at(-1),false);});
 await check('submit and select changes may run immediately',async()=>{const f=fixture();f.driver.update('typed');f.driver.update('sort-and-size',true);assert.equal(f.timers.size,0);assert.equal(f.requests[0].u,'sort-and-size');});
 await check('dispose cancels delayed and pending work',async()=>{const f=fixture();f.driver.update('pending',true);f.driver.dispose();f.requests[0].resolve('stale');await tick();assert.equal(f.requests[0].signal.aborted,true);assert.equal(f.results.length,0);});
 console.log('PASS total '+count);
})().catch(e=>{console.error(e);process.exitCode=1;});
