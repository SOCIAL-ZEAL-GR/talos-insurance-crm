"""Reviewed BlueByte schema adapter. Full history is streamed to a private sidecar.

Only explicit source columns are read. Current base contracts are separate from
transactions; stored admission rules and retained IDs are evaluated each run.
No fixed customer allowlist or password field is imported.
"""
from __future__ import annotations
import collections, datetime as dt, decimal, hashlib, json, os, pathlib, re
from zoneinfo import ZoneInfo

SCHEMA_HASH = '37f4fad508bcf1d51361fd3f910430fd4a3d9cff20d3be9c4a52b3b14fa44619'
ENGINE = 'bluebyte.native.v1'
MAX_MONEY = decimal.Decimal('92233720368547758.07')  # signed BIGINT cents
FIELDS = {
 'FCUSTOMR': 'Code Description FirstName Email Email2 RegDate BirthDate TaxationNo Notes Category Group1 Group2'.split(),
 'FCUSADDR': 'Customer Code AddressType PrimaryAddress Address ZipCode City PhoneNo PhoneNo2 Mobile Notes'.split(),
 'Fpolicy': 'PolicyCode Customer Beneficiary MasterPolicy Policy Category EffectiveDate ExpDate IssueDate RegDate FullExpDate FirstStart CancelDate Erase IsValid PrPolicy NextPolicy GrossPremium NetPremium InsCo Branch Characteristic RiskBrief RenewIt RenewDate ToCancelDate SendToCancellationDate'.split(),
 'FPOTYPE': 'Code Description Group Cancel'.split(),
 'FINSCOMP': 'Code Description'.split(), 'FBRANCH': 'BranchCode Description'.split(),
 'FBRCOVER': 'Branch Cover Description'.split(),
 'FPOCOVER': 'Policy Object Cover Branch CoveredAmount InsPremium NetPremium FreeCovAmount'.split(),
 'FPOOBJ': 'PolicyCode ObjInstCode Object Characteristic'.split(),
 'FCHANGE': 'PolicyCode Code ChangeCode Customer InsCo Branch Policy MasterPolicy Category ChCategory ChIssueDate ChEffectiveDate ChExpDate EffectiveDate ExpDate IssueDate RegDate GrossPremium NetPremium PGrossPremium PNetPremium ChGrossPremium ChNetPremium ChNewPolicy ChFather Characteristic PCharacteristic RiskBrief Notes ChNotes Erase CancelDate'.split(),
 'FCHCOVER': 'Policy Change Object Cover Branch CoveredAmount PCoveredAmount InsPremium NetPremium ChInsPremium ChNetPremium PInsPremium PNetPremium FreeCovAmount'.split(),
}

def s(v): return '' if v is None else str(v).strip()
def iso(v):
 if v is None or v=='': return None
 if isinstance(v,(dt.date,dt.datetime)): return v.strftime('%Y-%m-%d')
 try: return dt.date.fromisoformat(str(v)[:10]).isoformat()
 except ValueError: return None
def sensible(v): return bool(v and '1900-01-01' <= v <= '2100-12-31')
def dec(v):
 if v is None or v=='': return None
 n=decimal.Decimal(str(v))
 if not n.is_finite() or n!=n.quantize(decimal.Decimal('.01')): raise ValueError('Non-exact source money')
 return n
def amount(v):
 n=dec(v); return None if n is None else format(n.copy_abs() if n==0 else n,'.2f')
def clean(row):
 return {k:(v.isoformat() if isinstance(v,(dt.datetime,dt.date)) else format(v,'f') if isinstance(v,decimal.Decimal) else v) for k,v in row.items()}
def truth(v): return v is True or v==1 or s(v).lower() in ('true','1')
def email(v):
 for candidate in re.findall(r'[A-Za-z0-9.!#$%&\x27*+/=?^_`{|}~-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}',s(v)):
  if len(candidate)<=254: return candidate
 return ''
def phone(v):
 n=re.sub(r'\D','',s(v))
 if n.startswith('0030'): n=n[4:]
 elif n.startswith('30') and len(n)==12:n=n[2:]
 return n if 10<=len(n)<=15 and len(set(n))>2 else ''

def eligible_customers(policies, types, as_of, include_future=True):
 """Admission of new contacts; expiry never deletes an already retained contact."""
 result=set();links=collections.defaultdict(set)
 for pid,p in policies.items():
  for k in ['PrPolicy','NextPolicy']:
   other=s(p.get(k))
   if other in policies and all(s(p.get(c))==s(policies[other].get(c)) for c in ['Customer','InsCo','Branch']):links[pid].add(other);links[other].add(pid)
 for pid,p in policies.items():
  typ=types.get(s(p['Category']),{});start=iso(p['EffectiveDate']);end=iso(p['ExpDate'])
  if s(typ.get('Group')) not in ('NEW','REN') or not sensible(start) or not sensible(end) or start>end:continue
  if end<as_of or (start>as_of and not include_future) or truth(typ.get('Cancel')) or p.get('Erase') or p.get('IsValid') is False or s(p.get('IsValid')).lower() in ('false','0') or (iso(p.get('CancelDate')) or '9999')<=as_of:continue
  seen={pid};todo=[pid];cancelled=False
  while todo:
   k=todo.pop();q=policies[k];qt=types.get(s(q['Category']),{});when=iso(q.get('CancelDate')) or iso(q.get('EffectiveDate')) or iso(q.get('IssueDate'))
   if (truth(qt.get('Cancel')) or s(qt.get('Group'))=='CRA') and when and start<=when<=as_of:cancelled=True
   for other in links[k]:
    if other not in seen:seen.add(other);todo.append(other)
  if not cancelled:result.add(s(p['Customer']))
 return result

def read_tables(cur, meta, emit):
 available={}
 for c in meta['columns']: available.setdefault(c['table_name'],set()).add(c['column_name'])
 tables={}
 for table, wanted in FIELDS.items():
  if table not in available or not set(wanted)<=available[table]: raise ValueError('BlueByte schema does not match reviewed fields: '+table)
  cur.execute('SELECT COUNT_BIG(*) AS n FROM [dbo].['+table+']');total=int(cur.fetchone()['n'])
  if total>1000000: raise ValueError('Source table exceeds the explicit one-million-row processing budget: '+table)
  keys=[r['column_name'] for r in meta.get('primary_keys',[]) if r['schema_name']=='dbo' and r['table_name']==table]
  cur.execute('SELECT '+','.join('['+c+']' for c in wanted)+' FROM [dbo].['+table+']'+(' ORDER BY '+','.join('['+c+']' for c in keys) if keys else ''))
  data=[]
  while True:
   batch=cur.fetchmany(1000)
   if not batch: break
   data.extend(batch);emit('reading',len(data),total,'εγγραφές · '+table)
  if len(data)!=total: raise ValueError('Row count changed in isolated read-only database')
  tables[table]=data
 return tables

def build_export(t, source, generated, history_path, as_of=None, emit=lambda *a:None, contact_filter=None, retain_ids=()):
 as_of=as_of or dt.datetime.now(ZoneInfo('Europe/Athens')).date().isoformat()
 types={s(r['Code']):r for r in t['FPOTYPE']};insurers={s(r['Code']):s(r['Description']) for r in t['FINSCOMP']};branches={s(r['BranchCode']):s(r['Description']) for r in t['FBRANCH']}
 labels={(s(r['Branch']),s(r['Cover'])):s(r['Description']) for r in t['FBRCOVER']}
 all_customers={s(r['Code']):r for r in t['FCUSTOMR']};all_policies={s(r['PolicyCode']):r for r in t['Fpolicy']}
 if len(all_customers)!=len(t['FCUSTOMR']) or len(all_policies)!=len(t['Fpolicy']):raise ValueError('Duplicate source identities')
 contact_filter=contact_filter or dict(mode='bootstrap',field='Group2',value='TALOS',period_from=as_of[:4]+'-01-01',period_to=as_of[:4]+'-12-31')
 if contact_filter.get('field') not in ('Group1','Group2','Category') or contact_filter.get('mode') not in ('bootstrap','source_tag','active_policy'):raise ValueError('Invalid stored contact filter')
 chosen_customers={cid for cid,c in all_customers.items() if s(contact_filter['value']) and s(c.get(contact_filter['field'])).casefold()==s(contact_filter['value']).casefold()}
 tagged=len(chosen_customers)
 if contact_filter['mode']=='bootstrap':
  lo=contact_filter['period_from'];hi=contact_filter['period_to']
  for p in all_policies.values():
   if any(lo<=(iso(p.get(k)) or '')<=hi for k in ['EffectiveDate','IssueDate','RegDate']) or (iso(p.get('ExpDate')) or '')>=lo:chosen_customers.add(s(p['Customer']))
 elif contact_filter['mode']=='active_policy':chosen_customers.update(eligible_customers(all_policies,types,as_of,contact_filter.get('include_future',True)))
 chosen_customers.update(s(x) for x in retain_ids)
 customers={cid:c for cid,c in all_customers.items() if cid in chosen_customers}
 policies={pid:p for pid,p in all_policies.items() if s(p['Customer']) in customers}
 selected_t=dict(t)
 selected_t['FCUSTOMR']=list(customers.values());selected_t['Fpolicy']=list(policies.values())
 selected_t['FCUSADDR']=[r for r in t['FCUSADDR'] if s(r['Customer']) in customers]
 selected_t['FCHANGE']=[r for r in t['FCHANGE'] if s(r.get('Customer')) in customers or s(r['PolicyCode']) in policies]
 for table in ['FPOCOVER','FCHCOVER','FPOOBJ']:
  selected_t[table]=[r for r in t[table] if s(r.get('Policy',r.get('PolicyCode'))) in policies]
 t=selected_t
 addresses=collections.defaultdict(list);changes=collections.defaultdict(list);coverage=collections.defaultdict(list);change_cover=collections.defaultdict(list)
 for r in t['FCUSADDR']:addresses[s(r['Customer'])].append(r)
 for r in t['FCHANGE']:changes[s(r['PolicyCode'])].append(r)
 for r in t['FPOCOVER']:coverage[s(r['Policy'])].append(r)
 for r in t['FCHCOVER']:change_cover[(s(r['Policy']),s(r['Change']))].append(r)
 issues=collections.Counter();out_c=[]
 for cid,c in customers.items():
  contact=sorted(addresses[cid],key=lambda a:(not truth(a['PrimaryAddress']),s(a['Code'])))
  mail=next((email(c.get(k)) for k in ['Email','Email2'] if email(c.get(k))), '')
  mobile=next((phone(a.get('Mobile')) for a in contact if phone(a.get('Mobile'))),'')
  tel=next((phone(a.get(k)) for a in contact for k in ['PhoneNo','PhoneNo2'] if phone(a.get(k))),'')
  name=s(c['Description']) or '[Χωρίς όνομα · κωδικός '+cid+']'
  if len(name)>180:raise ValueError('Customer name exceeds application capacity; no truncation allowed')
  if not mail:issues['customers_without_valid_email']+=1
  if not(tel or mobile):issues['customers_without_valid_phone']+=1
  if not s(c['Description']):issues['customers_without_name']+=1
  a=contact[0] if contact else {}
  out_c.append(dict(external_id=cid,full_name=name,email=mail,phone=tel,mobile=mobile,address=s(a.get('Address')),city=s(a.get('City'))))
 # Group explicit policy links, retaining customer/company/branch boundaries.
 parent={pid:pid for pid in policies}
 def find(k):
  while parent[k]!=k:parent[k]=parent[parent[k]];k=parent[k]
  return k
 for pid,p in policies.items():
  for key in ['PrPolicy','NextPolicy']:
   other=s(p.get(key))
   if other in policies:
    q=policies[other]
    if all(s(p.get(k))==s(q.get(k)) for k in ['Customer','InsCo','Branch']):parent[find(pid)]=find(other)
    else:issues['cross_customer_or_branch_link']+=1
 groups=collections.defaultdict(list)
 for pid in policies:groups[find(pid)].append(pid)
 out_p=[];out_cover=[];chosen=set();lifecycles={};effective_changes={}
 for members in groups.values():
  bases=[]
  for pid in members:
   p=policies[pid];typ=types.get(s(p['Category']),{});start=iso(p['EffectiveDate']);end=iso(p['ExpDate'])
   if s(typ.get('Group')) not in ('NEW','REN'):continue
   if s(p['Customer']) not in customers:issues['policy_without_customer']+=1;continue
   if not sensible(start) or not sensible(end) or start>end:issues['base_policy_invalid_dates']+=1;continue
   bases.append(pid)
  if not bases:continue
  started=[pid for pid in bases if iso(policies[pid]['EffectiveDate'])<=as_of]
  future=[pid for pid in bases if iso(policies[pid]['EffectiveDate'])>as_of]
  selected=[]
  # The most recent started base is the current source edition. All earlier
  # bases remain in the complete history, and previously imported rows stay.
  if started:selected.append(max(started,key=lambda pid:(iso(policies[pid]['EffectiveDate']),iso(policies[pid]['IssueDate']) or '',int(pid))))
  selected.extend(future)
  for pid in selected:
   p=policies[pid];start=iso(p['EffectiveDate']);end=iso(p['ExpDate']);typ=types.get(s(p['Category']),{});flags=[]
   state='future' if start>as_of else 'expired' if end<as_of else 'source_current'
   for other in members:
    q=policies[other];qt=types.get(s(q['Category']),{});when=iso(q.get('CancelDate')) or iso(q.get('EffectiveDate')) or iso(q.get('IssueDate'))
    if (truth(qt.get('Cancel')) or s(qt.get('Group'))=='CRA') and when and start<=when<=as_of:state='cancelled'
   if p.get('IsValid') is False or s(p.get('IsValid')).lower() in ('false','0') or p.get('Erase') or (iso(p.get('CancelDate')) or '9999')<=as_of:state='cancelled'
   gross=dec(p['GrossPremium']);net=dec(p['NetPremium']);object_text=' · '.join(dict.fromkeys(x for x in [s(p.get('Characteristic')),s(p.get('RiskBrief'))] if x))
   # FCHANGE supplies before/delta/after snapshots. Apply only mathematically
   # verified, continuous snapshots; never guess signs from a Greek label.
   verified=[]
   for ch in changes[pid]:
    if any(s(ch.get(k)) and s(ch.get(k))!=s(p.get(k)) for k in ['Customer','InsCo','Branch']):flags.append('endorsement_relationship_requires_review');continue
    before=dec(ch.get('PGrossPremium'));delta=dec(ch.get('ChGrossPremium'));after=dec(ch.get('GrossPremium'));nb=dec(ch.get('PNetPremium'));nd=dec(ch.get('ChNetPremium'));na=dec(ch.get('NetPremium'));when=iso(ch.get('ChEffectiveDate'))
    if before is not None and delta is not None and after is not None and before+delta==after and sensible(when) and not ch.get('Erase'):
     verified.append((when,s(ch['Code']),before,after,nb,na,nb is not None and nd is not None and na is not None and nb+nd==na,ch))
    else:flags.append('endorsement_requires_review')
   verified.sort(key=lambda c:(c[0],c[1]))
   if verified:
    continuous=all(a[3]==b[2] for a,b in zip(verified,verified[1:]))
    if continuous and gross in ({verified[0][2]}|{v[3] for v in verified}):
     gross=verified[0][2]
     if all(v[6] for v in verified):net=verified[0][4]
     for v in verified:
      if v[0]<=as_of:
       gross=v[3]
       if v[6]:net=v[5]
       ch=v[7]
       if sensible(iso(ch.get('ChExpDate'))) and iso(ch['ChExpDate'])>=start:end=iso(ch['ChExpDate'])
       if s(ch.get('Characteristic')):object_text=s(ch['Characteristic'])
       effective_changes[pid]=s(ch['Code'])
    else:flags.append('endorsement_snapshot_conflict')
   if gross is not None and gross<0:flags.append('negative_base_premium');gross=None
   if net is not None and net<0:flags.append('negative_base_net');net=None
   if gross is not None and gross>MAX_MONEY:flags.append('gross_premium_exceeds_storage');gross=None
   if net is not None and net>MAX_MONEY:flags.append('net_premium_exceeds_storage');net=None
   if gross is None:flags.append('missing_gross_premium')
   if flags:issues.update(set(flags))
   lifecycles[pid]=dict(state=state,flags=sorted(set(flags)),related_transaction_ids=members,applied_change_code=effective_changes.get(pid))
   number=next((s(p[k]) for k in ['Policy','MasterPolicy'] if s(p.get(k)) not in ('','0')),'')
   if not number:issues['missing_policy_number']+=1
   row=dict(external_id=pid,customer_external_id=s(p['Customer']),number=number or '[Χωρίς αριθμό · '+pid+']',insurer=insurers.get(s(p['InsCo']),s(p['InsCo'])),branch=branches.get(s(p['Branch']),s(p['Branch'])),insured_object=object_text,starts_on=start,expires_on=end,gross_premium=amount(gross),net_premium=amount(net))
   out_p.append(row);chosen.add(pid)
   effective_cover={(s(c['Object']),s(c['Cover'])):c for c in coverage[pid]}
   if pid in effective_changes:
    for ch in change_cover[(pid,effective_changes[pid])]:effective_cover[(s(ch['Object']),s(ch['Cover']))]=ch
   for c in effective_cover.values():
    val=dec(c.get('CoveredAmount'))
    if val is not None and val<0:val=None;issues['negative_coverage_amount']+=1
    if val is not None and val>MAX_MONEY:val=None;issues['coverage_amount_exceeds_storage']+=1
    out_cover.append(dict(policy_external_id=pid,label=labels.get((s(c['Branch']),s(c['Cover'])),s(c['Cover'])) or '[Χωρίς περιγραφή κάλυψης]',sum_insured=amount(val),terms='BlueByte · αντικείμενο '+s(c['Object'])))
 # Every row, including invalid/historical/endorsement-only rows, is retained.
 history_path=pathlib.Path(history_path);count=0;written=0;counts=collections.Counter()
 with history_path.open('w',encoding='utf-8') as f:
  os.chmod(history_path,0o600)
  def record(kind,key,cid,pid,row,effective=None,expires=None,issued=None,registered=None):
   nonlocal count,written
   data=dict(kind=kind,external_id=s(key),customer_external_id=s(cid),policy_code=s(pid),effective_on=effective,expires_on=expires,issued_on=issued,registered_on=registered,data=clean(row))
   line=json.dumps(data,ensure_ascii=False,separators=(',',':'),default=str)
   if len(line.encode())>256*1024:raise ValueError('Source record exceeds private history line limit')
   written+=len((line+'\n').encode())
   if written>512*1024**2:raise ValueError('History exceeds explicit 512 MB processing budget')
   f.write(line+'\n');count+=1;counts[kind]+=1
   if count%1000==0:emit('mapping',count,None,'ιστορικές εγγραφές')
  for cid,c in customers.items():record('customer',cid,cid,'',c)
  for cid,aa in addresses.items():
   for a in aa:record('address',cid+':'+s(a['Code']),cid,'',a)
  for pid,p in policies.items():
   row=dict(p);typ=types.get(s(p['Category']),{});row.update(PolicyTypeGroup=s(typ.get('Group')),PolicyTypeDescription=s(typ.get('Description')),PolicyTypeCancel=truth(typ.get('Cancel')),InsurerDescription=insurers.get(s(p['InsCo']),''),BranchDescription=branches.get(s(p['Branch']),''),Lifecycle=lifecycles.get(pid,{}))
   record('policy',pid,p['Customer'],pid,row,iso(p['EffectiveDate']),iso(p['ExpDate']),iso(p['IssueDate']),iso(p['RegDate']))
  for pid,cc in changes.items():
   for c in cc:record('endorsement',pid+':'+s(c['Code']),policies.get(pid,{}).get('Customer',c.get('Customer')),pid,c,iso(c.get('ChEffectiveDate')),iso(c.get('ChExpDate')),iso(c.get('ChIssueDate')),iso(c.get('RegDate')))
  for table,kind in [('FPOCOVER','coverage'),('FCHCOVER','endorsement_coverage'),('FPOOBJ','object')]:
   for c in t[table]:
    pid=s(c.get('Policy',c.get('PolicyCode')));p=policies.get(pid,{});key=':'.join(s(c.get(k)) for k in (['PolicyCode','ObjInstCode'] if kind=='object' else ['Policy','Change','Object','Cover'] if kind=='endorsement_coverage' else ['Policy','Object','Cover']))
    row=dict(c)
    if kind!='object':row['CoverageDescription']=labels.get((s(c['Branch']),s(c['Cover'])),s(c['Cover']))
    record(kind,key,p.get('Customer'),pid,row)
 size=history_path.stat().st_size
 if size>512*1024**2:raise ValueError('History exceeds explicit 512 MB processing budget')
 sha=hashlib.sha256(history_path.read_bytes()).hexdigest()
 return dict(schema_version='talos.export.v1',source_id=source,generated_at=generated,customers=out_c,policies=out_p,coverages=out_cover,bluebyte=dict(engine=ENGINE,schema_sha256=SCHEMA_HASH,source_totals=dict(customers=len(all_customers),policies=len(all_policies)),selection=dict(mode=contact_filter['mode'],field=contact_filter['field'],value=contact_filter['value'],tagged=tagged,selected=len(customers),retained=len(set(map(s,retain_ids)) & set(customers))),history=dict(sha256=sha,bytes=size,records=count,counts=dict(counts)),quality=dict(issues),policy_states=lifecycles,as_of=as_of))
