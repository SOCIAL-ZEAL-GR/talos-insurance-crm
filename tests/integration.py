"""Disposable MariaDB + PHP HTTP acceptance suite. Never targets an existing DB."""
import os, pathlib, subprocess, tempfile, time, shutil, json, re, socket, secrets, sys
import requests
import datetime
from smtp_sink import TestSMTPServer
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=os.environ.get('PHP_BIN','php'); MYSQLD=os.environ.get('MYSQLD_BIN','mariadbd'); MYSQL=os.environ.get('MYSQL_BIN','mariadb')
TMP=pathlib.Path(tempfile.mkdtemp(prefix='talos-acceptance-'));APP=TMP/'app'
SOURCE=pathlib.Path(os.environ.get("TALOS_LEGACY_SOURCE",str(ROOT)))
shutil.copytree(SOURCE,APP,ignore=shutil.ignore_patterns('local.php','*.token','*.lock','*.mutex','runtime','*.zip','MANIFEST.sha256'))
(APP/'storage').mkdir(exist_ok=True)
sink=None;children=[];checks=[];env=dict(os.environ);password=secrets.token_urlsafe(22)
def port():
 s=socket.socket();s.bind(('127.0.0.1',0));p=s.getsockname()[1];s.close();return p
def run(args,**kwargs):
 r=subprocess.run(args,env=env,capture_output=True,text=True,**kwargs)
 if r.returncode:
  print(r.stdout[-3000:],r.stderr[-3000:],flush=True)
  r.check_returncode()
 return r
TODAY=run([PHP,'-r','date_default_timezone_set("Europe/Athens"); echo date("Y-m-d");']).stdout
def check(label,condition=True):
 if not condition:print('FAIL '+label,flush=True)
 assert condition,label;checks.append(label);print('PASS '+label,flush=True)
def csrf(text):
 m=re.search(r'name="csrf" value="([^"]+)"',text);assert m,text[:500];return m.group(1)
def session():
 s=requests.Session();s.trust_env=False;return s
def login(email):
 s=session();g=s.get(BASE+'?page=login');p=s.post(BASE,data={'action':'login','csrf':csrf(g.text),'email':email,'password':password});assert 'name="action" value="logout"' in p.text,p.text[:1200];return s
def post(s,action,data={},page='overview',files=None):
 g=s.get(BASE+'?page='+page)
 if action=='mail-test' and 'submission_id' not in data:data={**data,'submission_id':re.search(r'name="submission_id" value="([^"]+)"',g.text).group(1)}
 r=s.post(BASE,data={'csrf':csrf(g.text),'action':action,**data},files=files);assert r.status_code==200,(action,r.status_code,r.text[:1000]);return r
try:
 dbport=port();httpport=port();DB=TMP/'db';DB.mkdir();log=open(TMP/'db.log','w')
 cmd=[MYSQLD,'--no-defaults','--datadir='+str(DB),'--skip-grant-tables','--bind-address=127.0.0.1','--port='+str(dbport),'--socket=','--pid-file='+str(TMP/'db.pid'),'--innodb-use-native-aio=0','--event-scheduler=OFF']
 if os.geteuid()==0:cmd+=['--user=root']
 if os.environ.get('MYSQL_BASEDIR'):cmd+=['--basedir='+os.environ['MYSQL_BASEDIR']]
 db=subprocess.Popen(cmd,env=env,stdout=log,stderr=log);children.append(db)
 mysql=[MYSQL,'--no-defaults','--protocol=TCP','--host=127.0.0.1','--port='+str(dbport),'-uroot','--batch','--skip-column-names']
 for i in range(100):
  if db.poll() is not None:raise RuntimeError((TMP/'db.log').read_text()[-4000:])
  r=subprocess.run(mysql+['-e','SELECT 1'],env=env,capture_output=True)
  if r.returncode==0:break
  time.sleep(.15)
 else:raise RuntimeError('MariaDB timeout')
 run(mysql+['-e','CREATE DATABASE talos_test CHARACTER SET utf8mb4;'])
 def sql(query):return run(mysql+['talos_test','-e',query]).stdout.strip()
 cfg={'environment':'development','app_url':f'http://127.0.0.1:{httpport}','db_host':'127.0.0.1','db_port':dbport,'db_name':'talos_test','db_user':'root','db_password':'','admin_email':'owner@example.test','admin_name':'Test Owner','admin_password':password}
 private=TMP/'install.json';private.write_text(json.dumps(cfg));os.chmod(private,0o600)
 check('PHP preflight',run([PHP,str(APP/'bin/console.php'),'preflight']).returncode==0)
 check('fresh SQL installation and installer lock','Installed' in run([PHP,str(APP/'bin/console.php'),'install',str(private)]).stdout)
 second=subprocess.run([PHP,str(APP/'bin/console.php'),'install',str(private)],env=env,capture_output=True);check('reinstallation rejected',second.returncode!=0)
 env['TALOS_ALLOW_TESTS']='1';env['TALOS_TEST_PASSWORD']=password
 ids=json.loads(run([PHP,str(APP/'tests/fixtures.php')]).stdout)
 if SOURCE!=ROOT:
  original_config=(APP/'config/local.php').read_bytes();before_count=sql('SELECT COUNT(*) FROM offices')
  for folder in ['app','public','bin','vendor','tests']:
   if (ROOT/folder).exists():shutil.copytree(ROOT/folder,APP/folder,dirs_exist_ok=True)
  check('rc1 upgrade keeps private config and existing offices',(APP/'config/local.php').read_bytes()==original_config and sql('SELECT COUNT(*) FROM offices')==before_count)

 logweb=open(TMP/'web.log','w');web=subprocess.Popen([PHP,'-S',f'127.0.0.1:{httpport}','-t',str(APP/'public')],env=env,stdout=logweb,stderr=logweb);children.append(web);BASE=f'http://127.0.0.1:{httpport}/index.php'
 for i in range(50):
  try:
   if session().get(BASE+'?page=login').status_code==200:break
  except requests.ConnectionError:pass
  time.sleep(.1)
 owner=login('owner@example.test');a=login('officea@example.test');b=login('officeb@example.test');reader=login('reader@example.test')
 check('real cookie sessions authenticate platform and offices')
 def ask(client,question,previous=''):
  token=csrf(client.get(BASE+'?page=overview').text)
  response=client.post(BASE,data={'action':'assistant-ask','csrf':token,'question':question,'previous':previous})
  assert 'application/json' in response.headers.get('Content-Type',''),response.text[:1500]
  return response,response.json()
 _,assistant10=ask(a,'Πόσα συμβόλαια λήγουν σε 10 μέρες;')
 _,assistant15=ask(a,'Πόσα συμβόλαια λήγουν σε 15 μέρες;')
 check('assistant expiry counts use real scoped SQL and chosen days',assistant10['text'].startswith('0 συμβόλαια') and assistant15['text'].startswith('1 συμβόλαιο'))
 _,assistant_money=ask(a,'Πόσα χρήματα είναι να εισπράξω σε 15 μέρες;')
 check('assistant distinguishes premiums from actual received money','240,00' in assistant_money['text'] and 'όχι βεβαιωμένη' in assistant_money['text'] and 'Επιβεβαιωμένες εισπράξεις' in assistant_money['text'])
 _,assistant_receipts=ask(a,'Πόσα εισέπραξα μέσα στον μήνα;')
 check('assistant receipts use confirmed entries rather than premiums','0,00' in assistant_receipts['text'] and 'Επιβεβαιωμένες εισπράξεις' in assistant_receipts['text'])
 _,assistant_follow=ask(a,'και σε 15 μέρες;',assistant10['context'])
 check('assistant supports bounded follow-up context',assistant_follow['text'].startswith('1 συμβόλαιο') and assistant_follow['context']==assistant10['context'])
 _,assistant_reader=ask(reader,'Πόσα χρήματα είναι να εισπράξω σε 15 μέρες;')
 check('assistant does not reveal payment metrics without payment permission','Επιβεβαιωμένες εισπράξεις' not in assistant_reader['text'] and 'δεν είναι διαθέσιμες' in assistant_reader['text'])
 _,assistant_platform=ask(owner,'Πόσα συμβόλαια λήγουν σε 15 μέρες;')
 check('platform assistant does not aggregate customer data across offices','συνδέσου' in assistant_platform['text'].lower() and all('offices' in l['href'] for l in assistant_platform['links']))
 _,assistant_nav=ask(a,'Πού βρίσκω τους πελάτες;')
 check('assistant retains local clickable navigation fallback',assistant_nav=={'handled':False})
 response,assistant_invalid=ask(a,'Πόσα συμβόλαια λήγουν σε 9999 μέρες;')
 check('assistant rejects unsupported oversized date intervals',response.status_code==400 and '366' in assistant_invalid['text'])
 bad_assistant=a.post(BASE,data={'action':'assistant-ask','csrf':'invalid','question':'Πόσα συμβόλαια λήγουν σε 15 μέρες;'})
 check('assistant endpoint requires CSRF',bad_assistant.status_code!=200)
 forecast10=a.get(BASE+'?page=overview&horizon=10d').text
 forecast15=a.get(BASE+'?page=overview&horizon=15d').text
 check('forecast dropdown exposes requested periods',all('value="'+k+'"' in forecast15 for k in ['10d','15d','20d','1m','3m','6m','ytd','custom']))
 check('forecast totals change with the date range','data-forecast-total="0"' in forecast10 and 'data-forecast-total="24000"' in forecast15)
 line15=a.get(BASE+'?page=overview&horizon=15d&chart=line').text
 check('line selector preserves range and daily amount', 'data-forecast-total="24000"' in line15 and len(re.findall('class="forecast-point"',line15))==15 and 'class="forecast-line"' in line15)
 check('Greek range and chart labels are available',all(label in line15 for label in ['10 μέρες','15 μέρες','20 μέρες','1 μήνας','3 μήνες','6 μήνες','Year to date','Προσαρμοσμένο','Προβολή με στήλες','Προβολή με γραμμή']))
 check('invalid chart option falls back to bars', 'class="forecast-bar"' in a.get(BASE+'?page=overview&horizon=15d&chart=invalid').text)
 check('forecast fills days without renewals',len(re.findall('class="forecast-bar"',forecast10))==10 and len(re.findall('class="forecast-bar"',forecast15))==15)
 custom_bad=a.get(BASE+'?page=overview&horizon=custom&from=2026-12-01&to=2026-01-01').text
 check('forecast invalid custom dates show actionable error','role="alert"' in custom_bad and 'class="forecast-bar"' not in custom_bad)
 check('forecast restricted user cannot include foreign office amounts','data-forecast-total="24000"' in reader.get(BASE+'?page=overview&horizon=15d').text)
 check('platform assistant uses platform scope and suggestions','data-assistant-role="platform"' in owner.get(BASE).text and 'data-help-topic="offices"' in owner.get(BASE).text and 'data-help-topic="renewals"' not in owner.get(BASE).text)
 check('office assistant uses office scope','data-assistant-role="office"' in a.get(BASE).text)
 check('assistant includes SVG eyelids and idle nudge','assistant-eyelids' in a.get(BASE).text and 'id="assistant-nudge"' in a.get(BASE).text)
 check('sidebar collapse control is present in platform and office workspaces',all('id="menu-toggle"' in client.get(BASE).text and 'aria-controls="tl-sidebar"' in client.get(BASE).text for client in [owner,a]))
 check('compact sidebar links retain accessible names and titles','aria-label="Πελατολόγιο" title="Πελατολόγιο"' in a.get(BASE).text and 'id="sidebar-backdrop"' in a.get(BASE).text)
 from portfolio_transfer_checks import run_checks as transfer_checks
 transfer_checks(PHP, APP, TMP, env, sql, run, mysql, ids, check)
 for page in ['overview','analytics','offices','users','roles','subscriptions','plans','usage','integrations','jobs','audit','backups','announcements','releases','settings']:
  r=owner.get(BASE+'?page='+page);check('platform page '+page,r.status_code==200 and '<main id="tl-main">' in r.text and 'Κωδικός ελέγχου:' not in r.text)
 for page in ['overview','customers','policies','renewals','payments','coverage','products','needs','analytics','imports','files','portal','users','roles','requests','mail','integrations','purchases','audit','settings']:
  r=a.get(BASE+'?page='+page);check('office page '+page,r.status_code==200 and '<main id="tl-main">' in r.text and 'Κωδικός ελέγχου:' not in r.text)
 check('locked web installer',owner.get(BASE.replace('index.php','install.php')).status_code==403)
 check('cross-office customer read denied',a.get(BASE+'?page=customer&id='+ids['B']['customer']).status_code==403)
 check('reader cannot open roles',reader.get(BASE+'?page=roles').status_code==403)
 before=sql('SELECT COUNT(*) FROM customers')
 r=reader.post(BASE,data={'action':'customer-save','csrf':csrf(reader.get(BASE).text),'name':'NO WRITE'});check('reader POST write rejected',sql('SELECT COUNT(*) FROM customers')==before)
 r=a.post(BASE,data={'action':'customer-save','csrf':'wrong','name':'CSRF'});check('CSRF write rejected',sql('SELECT COUNT(*) FROM customers')==before)
 post(a,'customer-save',{'id':ids['B']['customer'],'name':'Cross tenant','email':'bad@example.test'});check('cross-office customer write denied',sql("SELECT name FROM customers WHERE id='"+ids['B']['customer']+"'")=='Συνθετικός πελάτης B')
 post(a,'note-save',{'id':ids['A']['customer'],'body':'<script>alert(1)</script>'});r=a.get(BASE+'?page=customer&id='+ids['A']['customer']+'&tab=notes');check('notes store author and escape XSS','&lt;script&gt;' in r.text and '<script>alert(1)</script>' not in r.text)
 # Real file upload stays private. Customer B cannot read it.
 pdf=b'%PDF-1.4\n1 0 obj <</Type /Catalog>> endobj\n%%EOF'
 post(a,'document-upload',{'customer_id':ids['A']['customer']},files={'file':('test.pdf',pdf,'application/pdf')});doc=sql('SELECT id FROM documents LIMIT 1');check('private upload stored',len(doc)==32)
 check('foreign-office file denied',b.get(BASE+'?page=download&id='+doc).status_code==403)
 check('own file download matches',a.get(BASE+'?page=download&id='+doc).content==pdf)
 n=sql('SELECT COUNT(*) FROM documents');post(a,'document-upload',{'customer_id':ids['A']['customer']},files={'file':('bad.php',b'<?php echo 1;','application/x-php')});check('executable file rejected',sql('SELECT COUNT(*) FROM documents')==n)
 # Invite activation is real, token replay/revocation are denied.
 post(a,'portal-invite',{'id':ids['A']['customer']});body=sql("SELECT body FROM outbox ORDER BY created_at DESC LIMIT 1");token=re.search(r'token=([a-f0-9]{64})',body).group(1);guest=session();g=guest.get(BASE+'?page=activate&token='+token);r=guest.post(BASE,data={'action':'activate','csrf':csrf(g.text),'token':token,'password':password});insured=login('insureda@example.test');check('invite activates existing customer',sql('SELECT COUNT(*) FROM customers')==before)
 check('unshared file hidden from insured',insured.get(BASE+'?page=download&id='+doc).status_code==403);post(a,'document-share',{'id':doc});check('shared file available to insured',insured.get(BASE+'?page=download&id='+doc).content==pdf)
 for page in ['overview','policies','files','payments','methods','requests','profile','acceptances']:check('insured page '+page,insured.get(BASE+'?page='+page).status_code==200)
 # Partial payments, duplicate confirmation and analytics use actual receipt dates.
 post(a,'payment-create',{'customer_id':ids['A']['customer'],'policy_id':ids['A']['policy'],'amount':'240.00','due_on':TODAY});pid=sql('SELECT id FROM payments LIMIT 1')
 post(a,'payment-review',{'id':pid,'received':'100.00','received_on':TODAY,'reference':'BANK-1','decision':'confirm'});check('partial payment recorded',sql('SELECT status FROM payments')=='partial')
 post(a,'payment-review',{'id':pid,'received':'100.00','received_on':TODAY,'reference':'BANK-1','decision':'confirm'});check('duplicate receipt does not double credit',sql('SELECT received_cents FROM payments')=='10000')
 post(a,'payment-review',{'id':pid,'received':'140.00','received_on':TODAY,'reference':'BANK-2','decision':'confirm'});check('final receipt settles request',sql('SELECT status FROM payments')=='paid' and sql('SELECT SUM(amount_cents) FROM payment_entries')=='24000')
 _,assistant_confirmed=ask(a,'Πόσα εισέπραξα μέσα στον μήνα;')
 check('assistant actual receipts reflect confirmed payment entries','240,00' in assistant_confirmed['text'])

 r=a.get(BASE+'?page=analytics');check('dated receipt analytics','240,00 €' in r.text)
 # Import replay, transaction checkpoint, no duplicate rows on identical replay.
 stamp=run([PHP,'-r','echo gmdate("Y-m-d\\TH:i:s\\Z");']).stdout;payload={'schema_version':'talos.export.v1','source_id':'test-import','generated_at':stamp,'customers':[{'external_id':'EXT-C','full_name':'Import Customer'}],'policies':[{'external_id':'EXT-P','customer_external_id':'EXT-C','number':'EXT-001','branch':'Πυρός','expires_on':'2027-12-31','gross_premium':'120.00','net_premium':None}],'coverages':[]};raw=json.dumps(payload)
 post(a,'import-preview',files={'file':('test.json',raw.encode(),'application/json')});rid=sql("SELECT id FROM import_runs WHERE status='ready' LIMIT 1");check('validated import preview',len(rid)==32);post(a,'import-apply',{'id':rid});check('transactional import applied',sql("SELECT COUNT(*) FROM customers WHERE name='Import Customer'")=='1')
 post(a,'import-preview',files={'file':('test.json',raw.encode(),'application/json')});check('same export recognized',sql("SELECT COUNT(*) FROM import_runs WHERE status='identical'")=='1')
 check('CSV export works and restricted reader cannot export','text/csv' in a.get(BASE+'?page=export').headers.get('Content-Type','') and reader.get(BASE+'?page=export').status_code==403)
 # Platform cannot lose its final full administrator through ordinary edit.
 ownerid=sql("SELECT id FROM users WHERE kind='platform' LIMIT 1");role=sql("SELECT role_id FROM users WHERE id='"+ownerid+"'");post(owner,'user-save',{'id':ownerid,'name':'Test Owner','email':'owner@example.test','role_id':role});check('last/current administrator protected',sql("SELECT active FROM users WHERE id='"+ownerid+"'")=='1')
 # Reusable platform roles and protection against editing more privileged users.
 post(owner,'role-save',{'name':'Limited manager','permissions[]':['overview.view','users.view','users.create','users.edit','users.assign','roles.view','roles.create','roles.edit']})
 lowrole=sql("SELECT id FROM roles WHERE name='Limited manager'")
 post(owner,'user-save',{'name':'Limited Manager','email':'limited@example.test','role_id':lowrole})
 lowid=sql("SELECT id FROM users WHERE email='limited@example.test'");post(owner,'user-invite',{'id':lowid})
 body=sql("SELECT body FROM outbox WHERE recipient='limited@example.test' ORDER BY created_at DESC LIMIT 1");lowtoken=re.search(r'token=([a-f0-9]{64})',body).group(1)
 guest=session();g=guest.get(BASE+'?page=activate&token='+lowtoken);guest.post(BASE,data={'action':'activate','csrf':csrf(g.text),'token':lowtoken,'password':password});limited=login('limited@example.test')
 post(limited,'user-save',{'id':ownerid,'name':'Owner','email':'takeover@example.test','role_id':role,'active':'1'});check('limited manager cannot edit full administrator',sql("SELECT email FROM users WHERE id='"+ownerid+"'")=='owner@example.test')
 post(limited,'role-save',{'name':'Overgrant','all_access':'1'});check('role overgrant rejected',sql("SELECT COUNT(*) FROM roles WHERE name='Overgrant'")=='0')
 # Subscriptions and SMS credit become effective exactly once after confirmation.
 planid=sql("SELECT id FROM plans LIMIT 1")
 features=['customers','policies','renewals','payments','coverage','products','needs','analytics','imports','files','portal','mail','users','roles','integrations','purchases','settings','audit','requests']
 post(owner,'plan-save',{'id':planid,'name':'Test Plan','monthly':'99.00','annual':'990.00','active':'1','features[]':features})
 post(a,'order-create',{'kind':'plan','plan_id':planid,'cycle':'monthly'});orderid=sql("SELECT id FROM orders WHERE kind='plan' LIMIT 1");post(owner,'order-confirm',{'id':orderid,'reference':'SUB-1'});end=sql("SELECT subscription_end FROM offices WHERE id='"+ids['A']['office']+"'");post(owner,'order-confirm',{'id':orderid,'reference':'SUB-1'});check('subscription applied once',sql("SELECT subscription_end FROM offices WHERE id='"+ids['A']['office']+"'")==end and sql("SELECT paid_at FROM orders WHERE id='"+orderid+"'")!='NULL')
 post(owner,'tariff-save',{'kind':'sms','quantity':'100','amount':'7.00','enabled':'1'});post(a,'order-create',{'kind':'sms'});smsorder=sql("SELECT id FROM orders WHERE kind='sms' LIMIT 1");post(owner,'order-confirm',{'id':smsorder,'reference':'SMS-1'});post(owner,'order-confirm',{'id':smsorder,'reference':'SMS-1'});check('SMS wallet credit idempotent',sql("SELECT SUM(delta) FROM wallet_ledger WHERE office_id='"+ids['A']['office']+"'")=='100')
 check('financial analytics updated from transactions','106,00 €' in owner.get(BASE+'?page=analytics').text)
 # A consumed invitation cannot change the password a second time.
 g=guest.get(BASE+'?page=activate&token='+lowtoken);r=guest.post(BASE,data={'action':'activate','csrf':csrf(g.text),'token':lowtoken,'password':password+'changed'});check('consumed invitation cannot reactivate','δεν είναι διαθέσιμη' in r.text)
 # Folder-restricted analytics must not aggregate another customer's receipts.
 post(a,'customer-save',{'name':'Hidden Customer','email':'hidden@example.test'});hidden=sql("SELECT id FROM customers WHERE name='Hidden Customer'")
 post(a,'payment-create',{'customer_id':hidden,'amount':'100.00','due_on':TODAY});hidpay=sql("SELECT id FROM payments WHERE customer_id='"+hidden+"'")
 post(a,'payment-review',{'id':hidpay,'received':'100.00','received_on':TODAY,'reference':'HIDDEN-1','decision':'confirm'})
 sql("UPDATE roles SET permissions='[\"overview.view\",\"customers.view\",\"policies.view\",\"files.view\",\"analytics.view\"]' WHERE name='Ανάγνωση πελατών'")
 sql("UPDATE roles SET permissions=JSON_ARRAY_APPEND(permissions,'$','payments.view') WHERE name='Ανάγνωση πελατών'")
 _,restricted_assistant=ask(reader,'Πόσα εισέπραξα μέσα στον μήνα;')
 check('assistant receipt totals exclude same-office unassigned folders','240,00' in restricted_assistant['text'] and '340,00' not in restricted_assistant['text'])
 sql("UPDATE roles SET permissions=JSON_REMOVE(permissions,'$[5]') WHERE name='Ανάγνωση πελατών'")
 r=reader.get(BASE+'?page=analytics');check('folder restrictions also apply to aggregate analytics','240,00 €' in r.text and '340,00 €' not in r.text)
 check('same-office unassigned customer blocked',reader.get(BASE+'?page=customer&id='+hidden).status_code==403)
 # Renewal scheduling doesn't repeat, email transport remains disabled by default.
 run([PHP,str(APP/'bin/console.php'),'reminders','10']);run([PHP,str(APP/'bin/console.php'),'reminders','10']);check('scheduled reminders idempotent',sql('SELECT COUNT(*) FROM reminder_log')=='2');check('mail delivery disabled until configured','blocked' in run([PHP,str(APP/'bin/console.php'),'worker']).stdout)
 # Restored settings tabs and a real authenticated STARTTLS submission to a local sink.
 for tab in ['general','security','email','registration','billing','links','system']:
  r=owner.get(BASE+'?page=settings&tab='+tab);check('platform settings '+tab,r.status_code==200 and 'Κωδικός ελέγχου:' not in r.text)
 for tab in ['general','payments','email','portal','users','links','system']:
  r=a.get(BASE+'?page=settings&tab='+tab);check('office settings '+tab,r.status_code==200 and 'Κωδικός ελέγχου:' not in r.text)
 post(owner,'settings-section-save',{'section':'security','return_tab':'security','session_minutes':'25','login_attempts':'4','block_minutes':'10','password_min':'12'})
 check('security policy persisted','25' in sql("SELECT value FROM settings WHERE name='policy_security'"))
 cert=TMP/'smtp.crt';key=TMP/'smtp.key'
 run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',str(key),'-out',str(cert),'-days','30','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-addext','basicConstraints=critical,CA:TRUE'])
 run([PHP,'-r',"$p=$argv[1];$c=require $p;$c['smtp_ca_file']=$argv[2];file_put_contents($p,'<?php return '.var_export($c,true).';');",str(APP/'config/local.php'),str(cert)])
 smtp_password=secrets.token_urlsafe(28);sink=TestSMTPServer(cert,key,smtp_password).start()
 def mail_config(pwd=smtp_password,allowed='owner@example.test\nofficea@example.test\nofficeb@example.test\nnew-office@example.test'):
  return post(owner,'mail-settings-save',{'transport':'smtp','from':'sender@example.test','sender_name':'TALOS test','reply_to':'owner@example.test','host':'localhost','port':str(sink.server_address[1]),'encryption':'starttls','username':sink.username,'smtp_password':pwd,'allowed_recipients':allowed},page='settings&tab=email')
 r=mail_config();check('SMTP password encrypted and absent from page',smtp_password not in r.text and smtp_password not in sql("SELECT value FROM settings WHERE name='mail_config' AND scope_id='platform'"))
 post(owner,'mail-test',{'test_recipient':'owner@example.test'},page='settings&tab=email')
 check('authenticated STARTTLS test email submitted',sql("SELECT status FROM outbox WHERE recipient='owner@example.test' ORDER BY created_at DESC,id DESC LIMIT 1")=='submitted' and len(sink.messages)==1)
 before_messages=len(sink.messages);post(owner,'office-save',{'name':'New office via SMTP','owner':'New owner','email':'new-office@example.test'})
 newoffice=sql("SELECT id FROM offices WHERE email='new-office@example.test'");check('office invitation automatically submitted',sql("SELECT status FROM outbox WHERE recipient='new-office@example.test' LIMIT 1")=='submitted' and len(sink.messages)==before_messages+1)
 submitted=sql("SELECT id FROM outbox WHERE recipient='new-office@example.test' LIMIT 1");post(owner,'mail-dispatch',{'id':submitted},page='jobs');check('submitted invitation cannot double send',len(sink.messages)==before_messages+1)
 before_messages=len(sink.messages);post(owner,'office-save',{'name':'Blocked staging office','owner':'Blocked owner','email':'blocked@example.test'})
 blocked=sql("SELECT id FROM outbox WHERE recipient='blocked@example.test' LIMIT 1");blockedoffice=sql("SELECT id FROM offices WHERE email='blocked@example.test'")
 check('staging allowlist blocks before SMTP',sql("SELECT status FROM outbox WHERE id='"+blocked+"'")=='blocked' and len(sink.messages)==before_messages)
 mail_config(allowed='owner@example.test\nofficea@example.test\nofficeb@example.test\nnew-office@example.test\nblocked@example.test')
 post(owner,'mail-dispatch',{'id':blocked},page='jobs');check('existing blocked invitation safely sent after config',sql("SELECT status FROM outbox WHERE id='"+blocked+"'")=='submitted' and len(sink.messages)==before_messages+1)
 # A definitely rejected AUTH may retry explicitly; unknown DATA acceptance may not.
 mail_config(pwd='incorrect-password');post(owner,'mail-test',{'test_recipient':'owner@example.test'},page='settings&tab=email')
 failed=sql("SELECT id FROM outbox WHERE status='failed' LIMIT 1");check('bad SMTP authentication visibly failed',len(failed)==32)
 mail_config();post(owner,'mail-dispatch',{'id':failed},page='jobs');check('failed before acceptance can retry once',sql("SELECT status FROM outbox WHERE id='"+failed+"'")=='submitted')
 sink.drop_after_data=True;post(owner,'mail-test',{'test_recipient':'owner@example.test'},page='settings&tab=email');unknown=sql("SELECT id FROM outbox WHERE status='unknown' LIMIT 1");before_messages=len(sink.messages)
 check('missing final DATA acknowledgement is unknown',len(unknown)==32)
 post(owner,'mail-dispatch',{'id':unknown},page='jobs');check('unknown outcome not retried',len(sink.messages)==before_messages)
 sink.drop_after_data=False
 # No SMTP key, password, or invitation token is returned by the settings or queue pages.
 for endpoint in ['settings&tab=email','jobs']:
  html=owner.get(BASE+'?page='+endpoint).text;check('secret-free UI '+endpoint,smtp_password not in html and 'password_cipher' not in html and 'token=' not in html)
 mail_config(allowed='owner@example.test\nofficea@example.test\nofficeb@example.test\nnew-office@example.test\nblocked@example.test');before_messages=len(sink.messages)
 post(owner,'office-owner-invite',{'id':blockedoffice});check('existing office owner can receive a new invitation',len(sink.messages)==before_messages+1)

 # Real AJAX endpoint responses are rendered beside the action in the browser.
 feedback_fixtures={}
 def json_test(to='owner@example.test',payload=None):
  g=owner.get(BASE+'?page=settings&tab=email')
  p=payload or {'action':'mail-test','csrf':csrf(g.text),'test_recipient':to,'submission_id':re.search(r'name="submission_id" value="([^"]+)"',g.text).group(1)}
  r=owner.post(BASE,data=p,headers={'Accept':'application/json'})
  assert r.headers.get('content-type','').startswith('application/json'),r.text[:200]
  return r,p
 before_messages=len(sink.messages);r,replay=json_test();feedback_fixtures['submitted']=r.json()
 check('AJAX test returns submitted recipient and reference',r.status_code==200 and r.json()['status']=='submitted' and r.json()['recipient']=='owner@example.test' and len(sink.messages)==before_messages+1)
 r,_=json_test(payload=replay);check('replayed test submission does not resend',r.json()['status']=='submitted' and len(sink.messages)==before_messages+1)
 html=owner.get(BASE+'?page=settings&tab=email').text
 check('last test outcome persists beside button after refresh','id="mail-test-result" class="mail-feedback" data-state="submitted"' in html and 'Τελευταίες δικές σας δοκιμές' in html)
 r,_=json_test(to='not-allowed@example.test');feedback_fixtures['blocked']=r.json();check('AJAX staging block has explicit inline reason',r.json()['status']=='blocked' and len(sink.messages)==before_messages+1)
 mail_config(pwd='incorrect-password');r,_=json_test();feedback_fixtures['failed']=r.json();check('AJAX auth failure gives safe actionable cause',r.json()['status']=='failed' and 'πιστοποίηση' in r.json()['message'] and '535' in r.json()['message'] and 'incorrect-password' not in r.text)
 mail_config();sink.drop_after_data=True;r,_=json_test();feedback_fixtures['unknown']=r.json();check('AJAX uncertain delivery truthfully unknown',r.json()['status']=='unknown');sink.drop_after_data=False
 r,_=json_test(to='invalid-email');feedback_fixtures['error']=r.json();check('AJAX validation returns explicit JSON error',r.status_code==400 and r.json()['status']=='error')
 old_count=sql('SELECT COUNT(*) FROM outbox');bad={**replay,'csrf':'invalid'};r,_=json_test(payload=bad);check('AJAX CSRF rejection does not send',r.status_code==400 and r.json()['status']=='error' and sql('SELECT COUNT(*) FROM outbox')==old_count)
 g=owner.get(BASE+'?page=settings&tab=email');r=owner.post(BASE,data={'action':'mail-settings-save','csrf':csrf(g.text),'transport':'smtp','from':'sender@example.test','sender_name':'TALOS test','reply_to':'owner@example.test','host':'localhost','port':'99999','encryption':'starttls','username':sink.username},allow_redirects=False)
 check('native settings error stays at relevant inline result',r.status_code==303 and r.headers['Location'].endswith('page=settings&tab=email#mail-save-result'))
 g=owner.get(BASE+'?page=settings&tab=email');payload={'action':'mail-test','csrf':csrf(g.text),'test_recipient':'owner@example.test','submission_id':re.search(r'name="submission_id" value="([^"]+)"',g.text).group(1)}
 r=owner.post(BASE,data=payload,allow_redirects=False);check('native test redirects to result beside button',r.status_code==303 and r.headers['Location'].endswith('#mail-test-result'))
 g=owner.get(BASE+'?page=settings&tab=email');r=owner.post(BASE,data={'action':'mail-settings-save','csrf':csrf(g.text),'transport':'smtp','from':'sender@example.test','sender_name':'TALOS test','reply_to':'owner@example.test','host':'localhost','port':str(sink.server_address[1]),'encryption':'starttls','username':sink.username,'allowed_recipients':'owner@example.test'},headers={'Accept':'application/json'});feedback_fixtures['saved']=r.json()
 check('AJAX save is distinct from test and secret-free',r.status_code==200 and r.json()['status']=='saved' and r.json()['transport']=='smtp' and 'δοκιμή' in r.json()['message'] and smtp_password not in r.text)
 officehtml=a.get(BASE+'?page=settings&tab=email').text
 check('mail test history cannot cross actors or offices','not-allowed@example.test' not in officehtml and 'id="mail-test-result" class="mail-feedback" data-state="idle"' in officehtml)
 preview_fixture=ROOT.parent/'php-settings-preview';preview_fixture.mkdir(exist_ok=True)
 (preview_fixture/'mail-feedback-fixtures.json').write_text(json.dumps(feedback_fixtures,ensure_ascii=False))

 # Drive source setup is office-scoped; real private credentials are never used in tests.
 source_sa={'type':'service_account','client_email':'source-test@fixture.iam.gserviceaccount.com','private_key':key.read_text()}
 source_body=json.dumps(source_sa)
 r=post(a,'source-save',{'drive_folder':'https://drive.google.com/drive/folders/folder-fixture-123','source_pattern':'*','interval_minutes':'60'},page='imports',files={'service_account':('service-account.json',source_body,'application/json')})
 check('source credentials encrypted and absent from HTML',source_sa['private_key'] not in r.text and source_sa['private_key'] not in sql("SELECT value FROM settings WHERE name='drive_source_credentials' AND scope_id='"+ids['A']['office']+"'"))
 before_sources=sql("SELECT value FROM settings WHERE name='drive_source' AND scope_id='"+ids['A']['office']+"'")
 post(reader,'source-save',{'drive_folder':'folder-foreign-123','source_pattern':'*','interval_minutes':'60'})
 check('restricted staff cannot change source',sql("SELECT value FROM settings WHERE name='drive_source' AND scope_id='"+ids['A']['office']+"'")==before_sources)
 post(a,'source-save',{'drive_folder':'folder-fixture-123','source_pattern':'*','interval_minutes':'60','auto_apply':'1'},page='imports');check('automatic first import cannot bypass approval',json.loads(sql("SELECT value FROM settings WHERE name='drive_source' AND scope_id='"+ids['A']['office']+"'"))['auto_apply'] is False)
 post(a,'source-queue',{},page='imports');check('large source download queued honestly','queued' in sql("SELECT value FROM settings WHERE name='drive_source_state' AND scope_id='"+ids['A']['office']+"'"))
 source_test=subprocess.run([PHP,str(APP/'tests/source-sync.php'),ids['A']['office'],ids['B']['office']],env=env,capture_output=True,text=True)
 assert source_test.returncode==0,source_test.stderr[-3000:]
 source_result=json.loads(source_test.stdout)
 for source_check in source_result['checks']:check(source_check)
 run([PHP,str(APP/'bin/source-worker.php')]);check('scheduled source worker heartbeat recorded','at' in sql("SELECT value FROM settings WHERE name='source_worker_heartbeat'"))
 zip_test=TMP/'normalized.zip'
 import zipfile
 with zipfile.ZipFile(zip_test,'w') as z:z.writestr('talos-export.json',raw)
 zip_hash=__import__('hashlib').sha256(raw.encode()).hexdigest();before_zip=int(sql("SELECT COUNT(*) FROM import_runs WHERE file_hash='"+zip_hash+"'"))
 post(a,'import-preview',files={'file':('normalized.zip',zip_test.read_bytes(),'application/zip')});check('manual zipped JSON uses validated import core',int(sql("SELECT COUNT(*) FROM import_runs WHERE file_hash='"+zip_hash+"'"))==before_zip+1)

 # Platform administrators activate bridges per office; office users cannot grant access.
 grant={'office_id':ids['A']['office'],'enable_bluebyte_backup':'1','enable_bluebyte_xml':'1','enable_generic':'1','active_bridge':'bluebyte_backup','backup_name':'demo.bak','bridge_source_id':'bluebyte','mapping_preset':'','generic_preset':'standard','drive_folder':'folder-fixture-123','source_pattern':'*','interval_minutes':'60'}
 check('platform integrations exposes central bridge management','Γέφυρες δεδομένων' in owner.get(BASE+'?page=integrations').text)
 post(owner,'bridge-office-save',grant,page='integrations')
 check('platform activates selected bridges for one office',len(json.loads(sql("SELECT value FROM settings WHERE name='bridge_access' AND scope_id='"+ids['A']['office']+"'"))['enabled'])==3)
 check('another office does not inherit activated bridges','name="import_files[]"' not in b.get(BASE+'?page=imports').text and not sql("SELECT value FROM settings WHERE name='bridge_access' AND scope_id='"+ids['B']['office']+"'"))
 before_grant=sql("SELECT value FROM settings WHERE name='bridge_access' AND scope_id='"+ids['A']['office']+"'")
 post(a,'bridge-office-save',{**grant,'office_id':ids['B']['office']})
 check('office user cannot grant bridges to another tenant',not sql("SELECT value FROM settings WHERE name='bridge_access' AND scope_id='"+ids['B']['office']+"'") and sql("SELECT value FROM settings WHERE name='bridge_access' AND scope_id='"+ids['A']['office']+"'")==before_grant)
 check('platform can observe selected office progress',owner.get(BASE+'?page=bridge-progress&office='+ids['A']['office']).status_code==200)
 check('office cannot use platform progress route',a.get(BASE+'?page=bridge-progress&office='+ids['B']['office']).status_code==403)
 check('platform bridge panel does not expose private Drive key',source_sa['private_key'] not in owner.get(BASE+'?page=integrations&office='+ids['A']['office']).text)

 # Schema download is the third source action, revealed only when discovery needs mapping.
 source_state_sql="SELECT value FROM settings WHERE name='drive_source_state' AND scope_id='"+ids['A']['office']+"'"
 saved_source_state=sql(source_state_sql)
 def source_state(value):
  encoded=json.dumps(value,ensure_ascii=False).encode().hex()
  sql("UPDATE settings SET value=CONVERT(0x"+encoded+" USING utf8mb4) WHERE name='drive_source_state' AND scope_id='"+ids['A']['office']+"'")
 def source_actions(html):return re.search(r'<div class="tl-actions" data-source-actions>(.*?)</div>',html,re.S).group(1)
 def schema_tag(html):return re.search(r'<a\b[^>]*data-source-schema-download[^>]*>',html).group(0)
 schema_file=APP/'storage/offices'/ids['A']['office']/'source-cache/bluebyte-schema.json'
 schema_file.parent.mkdir(parents=True,exist_ok=True)
 source_state({'status':'needs_mapping','message':'Discovery complete; mapping required'})
 schema_file.write_text('')
 check('empty schema never enables download',' hidden' in schema_tag(a.get(BASE+'?page=imports').text) and not a.get(BASE+'?page=import-progress').json()['controls']['schema_download'])
 schema_body={'columns':[],'foreign_keys':[],'primary_keys':[],'schema_sha256':'f'*64}
 schema_file.write_text(json.dumps(schema_body));os.chmod(schema_file,0o600)
 schema_html=a.get(BASE+'?page=imports').text;actions=source_actions(schema_html)
 check('schema download is third button in same source action row',re.findall(r'<(form|a)\b',actions)==['form','form','a'] and actions.index('value="source-check"')<actions.index('value="source-queue"')<actions.index('data-source-schema-download') and 'class="tl-button tl-primary"' in schema_tag(actions))
 check('schema download appears for completed discovery awaiting mapping',' hidden' not in schema_tag(schema_html) and a.get(BASE+'?page=import-progress').json()['controls']['schema_download'])
 downloaded=a.get(BASE+'?page=import-schema');check('office schema download remains authenticated and is an attachment',downloaded.status_code==200 and downloaded.json()==schema_body and 'attachment' in downloaded.headers.get('Content-Disposition',''))
 platform_html=owner.get(BASE+'?page=integrations&office='+ids['A']['office']).text
 platform_row=re.search(r'<div class="tl-actions">(?:(?!</div>).)*data-source-schema-download(?:(?!</div>).)*</div>',platform_html,re.S).group(0)
 check('platform schema action also stays third in the matching office row',re.findall(r'<(form|a)\b',platform_row)==['form','form','a'] and ' hidden' not in schema_tag(platform_row))
 for stage in ['queued','checking','ready','applied','unchanged','failed']:
  source_state({'status':stage})
  check('schema download hidden when '+stage,' hidden' in schema_tag(a.get(BASE+'?page=imports').text) and not a.get(BASE+'?page=import-progress').json()['controls']['schema_download'])
 source_state({'status':'needs_mapping'})
 progress_file=schema_file.parent/'progress.json';old_progress=progress_file.read_bytes()
 legacy_progress=json.loads(old_progress);legacy_progress['stage']='needs_bridge';legacy_progress['terminal']=True;progress_file.write_text(json.dumps(legacy_progress))
 status=a.get(BASE+'?page=import-progress').json()
 check('existing rc5 mapping state displays mapping wait without rerunning SQL',status['progress']['stage']=='needs_mapping' and status['progress']['terminal'] and status['controls']['schema_download'])
 progress_file.write_bytes(old_progress)
 legacy_state={'status':'unchanged','message':'File did not change','report':{'kind':'bluebyte_backup','reports':1,'databases':[],'expanded_bytes':1},'last_run_id':None}
 source_state(legacy_state)
 legacy_progress['stage']='unchanged';progress_file.write_text(json.dumps(legacy_progress))
 legacy_html=a.get(BASE+'?page=imports').text;legacy_poll=a.get(BASE+'?page=import-progress').json()
 check('rc6 unchanged page restores pending mapping and third button immediately','αναμονή πρώτης αντιστοίχισης' in legacy_html and ' hidden' not in schema_tag(legacy_html) and legacy_poll['source']['status']=='needs_mapping' and legacy_poll['source']['transport_status']=='unchanged' and legacy_poll['progress']['stage']=='needs_mapping' and legacy_poll['controls']['schema_download'])
 check('unchanged mapping display never reports completed import',legacy_poll['progress']['percent'] is None and 'δεν έχει γίνει εισαγωγή' in legacy_poll['progress']['message'] and legacy_poll['progress']['stage']!='completed')
 source_state({'status':'needs_mapping'});progress_file.write_bytes(old_progress)
 check('schema availability does not leak across offices',not b.get(BASE+'?page=import-progress').json()['controls']['schema_download'] and ' hidden' in schema_tag(b.get(BASE+'?page=imports').text))
 reader_role=sql("SELECT role_id FROM users WHERE email='reader@example.test'");saved_permissions=sql("SELECT permissions FROM roles WHERE id='"+reader_role+"'")
 sql("UPDATE users SET folders_all=1 WHERE email='reader@example.test'")
 sql("UPDATE roles SET permissions='[\"imports.view\",\"imports.run\"]' WHERE id='"+reader_role+"'")
 check('staff without configure permission cannot see or download schema','data-source-schema-download' not in reader.get(BASE+'?page=imports').text and reader.get(BASE+'?page=import-schema').status_code==403 and not reader.get(BASE+'?page=import-progress').json()['controls']['schema_download'])
 sql("UPDATE users SET folders_all=0 WHERE email='reader@example.test'");sql("UPDATE roles SET permissions=CONVERT(0x"+saved_permissions.encode().hex()+" USING utf8mb4) WHERE id='"+reader_role+"'")
 source_state(json.loads(saved_source_state));schema_file.unlink()

 # CSV/XML adapters and real queued file imports use the same existing SQL core.
 adapters=json.loads(run([PHP,str(APP/'tests/import-adapters.php')]).stdout)
 for label in adapters['checks']:check(label)
 g=a.get(BASE+'?page=import-progress');check('office progress JSON endpoint authenticated',g.status_code==200 and 'progress' in g.json())
 check('restricted folder user cannot inspect whole-office progress',reader.get(BASE+'?page=import-progress').status_code==403)
 check('other office cannot see progress history of office A',b.get(BASE+'?page=import-progress').json().get('progress',{}).get('job_id')!=g.json().get('progress',{}).get('job_id'))
 post(b,'import-files-queue',{'preset':'standard','export_version':'2026-01-01T10:00:00Z'},files=[('import_files[]',('denied.csv',b'customer_id;full_name\nX;FORBIDDEN\n','text/csv'))])
 check('disabled bridge cannot queue files',sql("SELECT COUNT(*) FROM customers WHERE name='FORBIDDEN'")=='0' and not (APP/'storage/offices'/ids['B']['office']/'source-cache/file-job').exists())
 version=__import__('datetime').datetime.now(__import__('datetime').timezone.utc)-__import__('datetime').timedelta(hours=1)
 def version_at(delta=0):return (version+__import__('datetime').timedelta(seconds=delta)).strftime('%Y-%m-%dT%H:%M:%SZ')
 csv_body='customer_id;full_name;policy_id;number;expires_on;gross_premium;branch\nCSV-C1;CSV Synthetic;CSV-P1;CSV-N1;'+TODAY+';123.45;Auto\n'
 post(a,'import-files-queue',{'preset':'standard','export_version':version_at()},page='imports',files=[('import_files[]',('data.csv',csv_body.encode(),'text/csv'))])
 check('CSV upload queues without changing customer records',sql("SELECT COUNT(*) FROM customers WHERE name='CSV Synthetic'")=='0')
 run([PHP,str(APP/'bin/source-worker.php')]);rid=sql("SELECT r.id FROM import_runs r JOIN import_sources s ON r.source_id=s.id WHERE s.office_id='"+ids['A']['office']+"' AND s.name='standard' AND r.status='ready' ORDER BY r.created_at DESC LIMIT 1")
 check('worker produces CSV preview with approval required',len(rid)==32 and a.get(BASE+'?page=import-progress').json()['progress']['stage']=='ready')
 post(a,'import-apply',{'id':rid},page='imports');cid=sql("SELECT id FROM customers WHERE name='CSV Synthetic'")
 check('CSV approved import writes actual customer and policy',len(cid)==32 and sql("SELECT gross_cents FROM policies WHERE number='CSV-N1'")=='12345')
 csv_pid=sql("SELECT id FROM policies WHERE number='CSV-N1'")
 post(a,'policy-save',{'id':csv_pid,'customer_id':cid,'number':'CSV-N1','title':'Custom local policy title','description':'Independent object description','branch':'Auto','expires_on':TODAY,'gross':'123.45','management':'review'},page='policy&id='+csv_pid)
 check('custom policy title and description save independently',sql("SELECT CONCAT(title,':',description) FROM policies WHERE id='"+csv_pid+"'")=='Custom local policy title:Independent object description')
 sql("UPDATE customers SET phone='2100000000',mobile='6900000000' WHERE id='"+cid+"'")
 post(a,'import-files-queue',{'preset':'standard','export_version':version_at(60)},page='imports',files=[('import_files[]',('data.csv',csv_body.replace('CSV Synthetic','CSV Updated').encode(),'text/csv'))])
 run([PHP,str(APP/'bin/source-worker.php')]);rid=sql("SELECT r.id FROM import_runs r JOIN import_sources s ON r.source_id=s.id WHERE s.office_id='"+ids['A']['office']+"' AND s.name='standard' AND r.status='ready' ORDER BY r.generated_at DESC LIMIT 1")
 post(a,'import-apply',{'id':rid},page='imports')
 check('import update preserves custom policy title',sql("SELECT title FROM policies WHERE id='"+csv_pid+"'")=='Custom local policy title')
 check('CSV updates existing IDs without duplicate policies',sql("SELECT COUNT(*) FROM policies WHERE number='CSV-N1'")=='1' and sql("SELECT name FROM customers WHERE id='"+cid+"'")=='CSV Updated')
 check('unmapped fields preserve existing local contact data',sql("SELECT CONCAT(phone,':',mobile) FROM customers WHERE id='"+cid+"'")=='2100000000:6900000000')
 summary=json.loads(sql("SELECT report FROM import_runs WHERE id='"+rid+"'"))['summary']
 check('applied import reports real new update unchanged counts',summary['customers_updated']==1 and summary['policies_new']==0 and summary['policies_unchanged']==1)
 # A previous snapshot is never an allowlist: the next file can add new external IDs.
 expanded_csv=csv_body.replace('CSV Synthetic','CSV Updated')+'CSV-C2;CSV Newly Added;CSV-P2;CSV-N2;'+TODAY+';88.00;Fire\n'
 post(a,'import-files-queue',{'preset':'standard','export_version':version_at(90)},page='imports',files=[('import_files[]',('expanded.csv',expanded_csv.encode(),'text/csv'))])
 run([PHP,str(APP/'bin/source-worker.php')]);rid=sql("SELECT r.id FROM import_runs r JOIN import_sources s ON r.source_id=s.id WHERE s.office_id='"+ids['A']['office']+"' AND s.name='standard' AND r.status='ready' ORDER BY r.generated_at DESC LIMIT 1")
 check('new customer after baseline is revalidated before application',sql("SELECT COUNT(*) FROM customers WHERE name='CSV Newly Added'")=='0' and len(rid)==32)
 post(a,'import-apply',{'id':rid},page='imports');expanded_summary=json.loads(sql("SELECT report FROM import_runs WHERE id='"+rid+"'"))['summary']
 check('new external ID grows population without fixed baseline filter',sql("SELECT COUNT(*) FROM customers WHERE name='CSV Newly Added'")=='1' and sql("SELECT COUNT(*) FROM policies WHERE number='CSV-N2'")=='1' and expanded_summary['customers_new']==1 and expanded_summary['customers_unchanged']==1)
 check('adding a new customer retains earlier customer identity and local fields',sql("SELECT name FROM customers WHERE id='"+cid+"'")=='CSV Updated' and sql("SELECT phone FROM customers WHERE id='"+cid+"'")=='2100000000')
 post(a,'note-save',{'id':cid,'body':'Keep this customer history after expiry'})
 post(a,'document-upload',{'customer_id':cid},files={'file':('retained-policy.pdf',pdf,'application/pdf')})
 retained_document=sql("SELECT id FROM documents WHERE customer_id='"+cid+"' AND name='retained-policy.pdf'")
 expired_day=(__import__('datetime').date.fromisoformat(TODAY)-__import__('datetime').timedelta(days=1)).isoformat()
 sql("UPDATE policies SET expires_on='"+expired_day+"' WHERE number='CSV-N1'")
 retained_policy=sql("SELECT id FROM policies WHERE number='CSV-N1'")
 remaining_csv=expanded_csv.splitlines()[0]+'\n'+expanded_csv.splitlines()[2]+'\n'
 post(a,'import-files-queue',{'preset':'standard','export_version':version_at(100)},page='imports',files=[('import_files[]',('remaining.csv',remaining_csv.encode(),'text/csv'))])
 run([PHP,str(APP/'bin/source-worker.php')]);rid=sql("SELECT r.id FROM import_runs r JOIN import_sources s ON r.source_id=s.id WHERE s.office_id='"+ids['A']['office']+"' AND s.name='standard' AND r.status='ready' ORDER BY r.generated_at DESC LIMIT 1")
 post(a,'import-apply',{'id':rid},page='imports')
 check('customer omitted after expiry retains the same card and expired policy',sql("SELECT name FROM customers WHERE id='"+cid+"'")=='CSV Updated' and sql("SELECT expires_on FROM policies WHERE id='"+retained_policy+"'")==expired_day)
 check('customer history and notes survive a smaller source snapshot',sql("SELECT COUNT(*) FROM notes WHERE customer_id='"+cid+"' AND body='Keep this customer history after expiry'")=='1' and sql("SELECT COUNT(*) FROM customers WHERE name IN ('CSV Updated','CSV Newly Added')")=='2')
 check('expired customer document stays downloadable after omission',len(retained_document)==32 and a.get(BASE+'?page=download&id='+retained_document).content==pdf)
 post(a,'import-files-queue',{'preset':'standard','export_version':version_at(-60)},page='imports',files=[('import_files[]',('old.csv',csv_body.encode(),'text/csv'))])
 run([PHP,str(APP/'bin/source-worker.php')]);check('older CSV snapshot blocked without overwriting current data',a.get(BASE+'?page=import-progress').json()['progress']['stage']=='blocked' and sql("SELECT name FROM customers WHERE id='"+cid+"'")=='CSV Updated')
 post(a,'import-files-queue',{'preset':'standard','export_version':version_at(120)},page='imports',files=[('import_files[]',('invalid.csv',csv_body.replace('123.45','bad').encode(),'text/csv'))])
 failed_worker=subprocess.run([PHP,str(APP/'bin/source-worker.php')],env=env,capture_output=True,text=True)
 check('CSV validation failure is visible and does not apply data',failed_worker.returncode==1 and a.get(BASE+'?page=import-progress').json()['progress']['stage']=='failed' and sql("SELECT gross_cents FROM policies WHERE number='CSV-N1'")=='12345')
 fields={'preset_id':'fixture','preset_name':'Fixture mapping','preset_source':'fixture-csv','delimiter':';','encoding':'UTF-8','date_format':'Y-m-d','decimal':'.','map_customer_id':'CRM_ID','map_full_name':'Name'}
 post(a,'import-preset-save',fields,page='imports')
 check('custom mapping saved per office','fixture' in json.loads(sql("SELECT value FROM settings WHERE name='import_presets' AND scope_id='"+ids['A']['office']+"'")))
 post(reader,'import-preset-save',{**fields,'preset_name':'FORBIDDEN'})
 check('restricted user cannot change mappings','FORBIDDEN' not in sql("SELECT value FROM settings WHERE name='import_presets' AND scope_id='"+ids['A']['office']+"'"))
 check('mapping not exposed to another office','Fixture mapping' not in b.get(BASE+'?page=imports').text)
 drive_adapter=json.loads(run([PHP,str(APP/'tests/adapter-source.php'),ids['A']['office']]).stdout)
 native_fixture=TMP/'native-export.json'
 run(['python3',str(APP/'tests/test_bluebyte_native.py'),'--fixture',str(native_fixture)])
 native_result=json.loads(run([PHP,str(APP/'tests/native-bluebyte.php'),ids['A']['office'],ids['B']['office'],str(native_fixture)]).stdout)
 for label in native_result['checks']:check(label)
 native_card=a.get(BASE+'?page=customer&id='+native_result['native_customer_id']+'&tab=source_history').text
 check('native customer history is visible in correct customer card','source_history' in native_card and 'Στοιχεία πηγής' in native_card)
 native_policy=a.get(BASE+'?page=policy&id='+native_result['native_policy_id']+'&tab=history').text
 check('native original profile and secondary contacts are visible',all(x in native_card for x in ['BlueByte · Στοιχεία πηγής και όλες οι διευθύνσεις','Τηλέφωνο 2','Email 2']))
 check('native profile cannot cross office', 'BlueByte · Στοιχεία πηγής και όλες οι διευθύνσεις' not in b.get(BASE+'?page=customer&id='+native_result['native_customer_id']+'&tab=source_history').text)
 check('native endorsements are visible within linked policy','Πρόσθετη πράξη' in native_policy and 'Μεταβολή Π.Π.' in native_policy)
 money_form=a.get(BASE+'?page=policy&id='+ids['A']['policy']+'&tab=edit').text
 check('money fields render Greek grouping hint and decimal keyboard', 'placeholder="1.234,56"' in money_form and 'inputmode="decimal"' in money_form)
 money_data=json.loads(sql("SELECT JSON_OBJECT('id',id,'customer_id',customer_id,'number',number,'title',title,'description',COALESCE(description,''),'insurer',COALESCE(insurer,''),'branch',COALESCE(branch,''),'starts_on',COALESCE(starts_on,''),'expires_on',expires_on,'management',management) FROM policies WHERE id='"+ids['A']['policy']+"'"))
 money_data.update(gross='1.234,56',net='1.000,00',commission='10,00')
 post(a,'policy-save',money_data)
 check('Greek grouped money form submits exact cents',sql("SELECT gross_cents FROM policies WHERE id='"+ids['A']['policy']+"'")=='123456')
 check('saved form redisplays grouped two-decimal amount','value="1.234,56"' in a.get(BASE+'?page=policy&id='+ids['A']['policy']+'&tab=edit').text)
 money_data.update(gross='240,00',net='200,00');post(a,'policy-save',money_data)
 for label in drive_adapter['checks']:check(label)

 # Rendering parity checks use the same HTTP-authenticated pages as a native installation.
 html=owner.get(BASE+'?page=settings&tab=links').text
 check('approved TALOS layout and local icon asset restored',all(x in html for x in ['id="talos-panel-preview"','class="tl-sidebar"','class="tl-brand"','class="tl-topbar"','assets/talos-design.css','assets/talos-icons.js','Ρυθμίσεις · Σύνδεσμοι']))
 check('settings seven tabs and original navigation labels',all(x in html for x in ['Γενικά','Ασφάλεια','Mail server','Εγγραφές','Χρεώσεις','Σύνδεσμοι','Σύστημα','Χρήστες &amp; ρόλοι','Αντίγραφα &amp; επαναφορά']))
 check('users and roles share sidebar section','aria-current="page" href="/index.php?page=users"' in owner.get(BASE+'?page=roles').text)
 post(owner,'settings-section-save',{'section':'links','return_tab':'links','terms':'/terms','privacy':'/privacy','help':'/help','status':'/status'})
 check('customer card includes source-style sections',all(x in a.get(BASE+'?page=customer&id='+ids['A']['customer']).text for x in ['class="tl-hero"','tab=notes','tab=acceptances','tab=edit']))
 check('original relative legal links save', '/terms' in sql("SELECT value FROM settings WHERE name='policy_links' AND scope_id='platform'"))
 # Exercise list state and record sections against the real HTTP/SQL backend.
 for i in range(25):
  sql("INSERT INTO customers(id,office_id,name,email,phone,created_at,updated_at) VALUES(REPLACE(UUID(),'-',''),'"+ids['A']['office']+"','Pagination "+str(i).zfill(2)+"','pagination"+str(i)+"@example.test','2123456789',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
 list_first=a.get(BASE+'?page=customers&q=Pagination&sort=name_desc&size=10').text
 list_second=a.get(BASE+'?page=customers&q=Pagination&sort=name_desc&size=10&p=2').text
 check('numbered pagination reports exact first range','1–10 από 25 εγγραφές' in list_first and 'Σελίδα 1 από 3' in list_first)
 check('second page changes records and preserves list state','11–20 από 25 εγγραφές' in list_second and 'Pagination 24' not in list_second and 'sort=name_desc' in list_second and 'q=Pagination' in list_second)
 check('out-of-range page clamps to final page','21–25 από 25 εγγραφές' in a.get(BASE+'?page=customers&q=Pagination&size=10&p=999').text)
 check('phone search uses real customer phone field','1–10 από 25 εγγραφές' in a.get(BASE+'?page=customers&q=2123456789&size=10').text)
 check('customer page size selector is below the list and associated with search form', list_first.index('name="size"')>list_first.index('id="customer-results"') and 'form="customer-list-filter" name="size"' in list_first)
 sql("UPDATE customers SET email=' ',phone='',mobile='' WHERE office_id='"+ids['A']['office']+"' AND name='Pagination 00'")
 missing_email=a.get(BASE+'?page=customers&q=Pagination&missing=email&size=10').text
 check('missing email combines with search and handles blank values','1–1 από 1 εγγραφές' in missing_email and 'Pagination 00' in missing_email and 'Pagination 01' not in missing_email)
 check('missing phone combines both phone fields','1–1 από 1 εγγραφές' in a.get(BASE+'?page=customers&q=Pagination&missing=phone').text)
 check('missing contact matches email and both phone fields','1–1 από 1 εγγραφές' in a.get(BASE+'?page=customers&q=Pagination&missing=contact').text)
 check('missing policies filter counts customers without policies','1–10 από 25 εγγραφές' in a.get(BASE+'?page=customers&q=Pagination&missing=policies&size=10').text)
 check('missing filter survives numbered page links','missing=consent' in a.get(BASE+'?page=customers&q=Pagination&missing=consent&size=10').text)
 check('unknown missing filter falls back to all customers','1–10 από 25 εγγραφές' in a.get(BASE+'?page=customers&q=Pagination&missing=invalid&size=10').text)
 check('list GET selects have automatic-apply hook','data-auto-filter' in list_first and 'Καθαρισμός' in list_first)
 check('customer list exposes partial results and live-search asset','data-live-search' in list_first and 'id="customer-results"' in list_first and 'assets/live-search.js' in list_first)
 check('customer list separates ID email and phone columns',all(x in list_first for x in ['<th>ID</th>','<th>Email</th>','<th>Τηλέφωνα</th>','class="customer-list-id"']))
 check('customer internal ID can be searched',ids['A']['customer'] in a.get(BASE+'?page=customers&q='+ids['A']['customer']).text)
 check('customer source ID can be searched',native_result['native_customer_id'] in a.get(BASE+'?page=customers&q='+sql("SELECT external_id FROM customers WHERE id='"+native_result['native_customer_id']+"'")).text)
 for prefix,code in [('a'*32,'10'),('b'*32,'2'),('a'*32,'0003')]:
  sql("INSERT INTO customers(id,office_id,external_id,name,created_at,updated_at) VALUES(REPLACE(UUID(),'-',''),'"+ids['A']['office']+"','"+prefix+":"+code+"','Code sorting fixture',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
 codes_html=a.get(BASE+'?page=customers&q=Code+sorting+fixture&sort=id').text
 displayed_codes=re.findall(r'class="customer-list-id"[^>]*>([^<]*)</span>',codes_html)
 check('customer ID column shows original database codes in numeric order',displayed_codes==['2','0003','10'])
 check('customer source prefix is not presented as the customer code',not any(':' in x for x in displayed_codes))
 check('customer card also displays original customer code','Κωδικός πελάτη: 0003' in a.get(BASE+'?page=customer&id='+sql("SELECT id FROM customers WHERE external_id='"+'a'*32+":0003'")).text)
 import csv,io
 def customer_csv(query):
  response=a.get(BASE+'?page=export&'+query)
  assert response.status_code==200 and 'text/csv' in response.headers.get('Content-Type',''),response.text[:1000]
  return list(csv.DictReader(io.StringIO(response.content.decode('utf-8-sig'))))
 filtered_csv=customer_csv('scope=filtered&q=Pagination&sort=name_desc&size=10')
 check('filtered CSV exports all matching rows beyond current page',len(filtered_csv)==25 and filtered_csv[0]['Ονοματεπώνυμο']=='Pagination 24')
 missing_csv=customer_csv('scope=filtered&q=Pagination&missing=email')
 check('CSV combines search and missing-details filter',len(missing_csv)==1 and missing_csv[0]['Ονοματεπώνυμο']=='Pagination 00')
 page_csv=customer_csv('scope=page&q=Pagination&sort=name_desc&size=10&p=2')
 check('page CSV matches second page membership and order',[r['Ονοματεπώνυμο'] for r in page_csv]==['Pagination '+str(i).zfill(2) for i in range(14,4,-1)])
 check('out of range CSV page clamps like list',len(customer_csv('scope=page&q=Pagination&size=10&p=999'))==5)
 check('empty filtered CSV retains headers without customer rows',customer_csv('scope=filtered&q=NoSuchCustomerXYZ')==[])
 check('CSV uses original customer codes without source UUID',[r['ID πελάτη'] for r in customer_csv('scope=filtered&q=Code+sorting+fixture&sort=id')]==['2','0003','10'])
 all_csv=customer_csv('scope=all&q=NoSuchCustomerXYZ&missing=email')
 check('all CSV ignores UI filters but stays within office',len(all_csv)==int(sql("SELECT COUNT(*) FROM customers WHERE office_id='"+ids['A']['office']+"'")))
 invalid_csv=a.get(BASE+'?page=export&scope=invalid')
 check('invalid export scope rejected without CSV payload','text/csv' not in invalid_csv.headers.get('Content-Type','') and invalid_csv.status_code!=200)
 reader_role=sql("SELECT role_id FROM users WHERE id='"+ids['reader']+"'")
 permissions_before=sql("SELECT permissions FROM roles WHERE id='"+reader_role+"'")
 sql("UPDATE roles SET permissions=JSON_ARRAY_APPEND(permissions,'$','customers.export') WHERE id='"+reader_role+"'")
 for export_scope in ['all','filtered','page']:
  restricted_csv=reader.get(BASE+'?page=export&scope='+export_scope)
  restricted_rows=list(csv.DictReader(io.StringIO(restricted_csv.content.decode('utf-8-sig'))))
  check('CSV '+export_scope+' respects assigned customer folders',restricted_csv.status_code==200 and len(restricted_rows)==1)
 sql("UPDATE roles SET permissions='"+permissions_before+"' WHERE id='"+reader_role+"'")
 filtered_menu=a.get(BASE+'?page=customers&q=Pagination&missing=email').text
 check('export menu is inside live results with filtered state',filtered_menu.index('class="customer-export"')>filtered_menu.index('id="customer-results"') and 'scope=filtered' in filtered_menu and 'scope=page' in filtered_menu and 'missing=email' in filtered_menu)
 policies_html=a.get(BASE+'?page=policies').text
 check('policy period tabs remain above live search',policies_html.index('period-tabs')<policies_html.index('id="policy-list-filter"') and 'data-results="policy-results"' in policies_html)
 number_html=a.get(BASE+'?page=policies&q=TEST-A').text
 check('policy number has separate hideable column and is searchable','<th>Αριθμός συμβολαίου</th>' in number_html and 'TEST-A' in number_html and 'Συνθετικός πελάτης B' not in number_html)
 check('policy page size is below list and attached to policy search form',policies_html.index('name="size"')>policies_html.index('id="policy-results"') and 'form="policy-list-filter" name="size"' in policies_html)
 check('policy branch is rendered with icon and original label','class="policy-branch' in policies_html and 'data-lucide=' in policies_html)
 def policy_csv(query):
  response=a.get(BASE+'?page=policy-export&'+query)
  assert response.status_code==200 and 'text/csv' in response.headers.get('Content-Type',''),response.text[:1000]
  return list(csv.DictReader(io.StringIO(response.content.decode('utf-8-sig'))))
 exported_number=policy_csv('scope=filtered&q=TEST-A')
 check('policy CSV filters by policy number',len(exported_number)==1 and exported_number[0]['Αριθμός συμβολαίου']=='TEST-A')
 check('policy CSV raw insurer and branch preserved',exported_number[0]['Ασφαλιστική']==sql("SELECT insurer FROM policies WHERE id='"+ids['A']['policy']+"'"))
 check('policy CSV permission enforced',reader.get(BASE+'?page=policy-export&scope=all').status_code==403)
 check('policy CSV empty filter gives header-only file',policy_csv('scope=filtered&q=NoSuchPolicyNumberXYZ')==[])
 check('all policy CSV ignores search but stays in office',len(policy_csv('scope=all&q=NoSuchPolicyNumberXYZ'))==int(sql("SELECT COUNT(*) FROM policies WHERE office_id='"+ids['A']['office']+"'")))
 # Exercise pagination and raw insurer identifiers using isolated synthetic policies.
 for n in range(12):
  sql("INSERT INTO policies(id,office_id,customer_id,number,title,branch,insurer,starts_on,expires_on,gross_cents,created_at,updated_at) VALUES(REPLACE(UUID(),'-',''),'"+ids['A']['office']+"','"+ids['A']['customer']+"','ICON-"+str(n).zfill(2)+"','Icon fixture','AYTOKINHTO','*SOURCE-TEST','2026-01-01','2009-12-31',1000,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
 old_policy=a.get(BASE+'?page=policies&q=ICON-&show_past=1&size=10&p=2').text
 check('historic policy list remains available with original star name','11–12 από 12 εγγραφές' in old_policy and 'SOURCE-TEST' in old_policy)
 check('current period tab hides expired fixtures without deleting history','Δεν υπάρχουν εγγραφές' in a.get(BASE+'?page=policies&q=ICON-&show_past=1&period=current').text)
 check('policy export preserves second page and number sort',[r['Αριθμός συμβολαίου'] for r in policy_csv('scope=page&q=ICON-&show_past=1&sort=id&size=10&p=2')]==['ICON-10','ICON-11'])
 check('policy insurer filter retains literal asterisk',len(policy_csv('scope=filtered&show_past=1&insurer=%2ASOURCE-TEST'))==12)
 check('policy historical filter remains compatible with CSV',len(policy_csv('scope=filtered&q=ICON-&show_past=1&period=past'))==12)
 hidden_historic=a.get(BASE+'?page=policies&q=ICON-').text
 check('expired policies are hidden by default without deletion','Δεν υπάρχουν εγγραφές' in hidden_historic and int(sql("SELECT COUNT(*) FROM policies WHERE number LIKE 'ICON-%'"))==12)
 check('history submenu keeps prior-year hiding checked by default','class="policy-list-tools"' in hidden_historic and 'class="policy-hide-menu list-tool-menu"' in hidden_historic and 'name="hide_before" value="1" form="policy-list-filter" checked' in hidden_historic)
 check('explicit history toggle includes old policy results','11–12 από 12 εγγραφές' in old_policy)
 check('past period remains explicit historical access','1–12 από 12 εγγραφές' in a.get(BASE+'?page=policies&q=ICON-&period=past').text)
 check('filtered CSV respects hidden expired policies',policy_csv('scope=filtered&q=ICON-')==[])

 policy_card=a.get(BASE+'?page=policy&id='+ids['A']['policy']).text
 check('policy card hero uses branch icon instead of generic check','lucide-car' in policy_card.split('policy-hero',1)[1].split('</section>',1)[0] and 'Αλλαγή τίτλου / περιγραφής' in policy_card)
 check('branch dropdown embeds the same SVG as policy list','class="branch-picker"' in old_policy and 'data-branch-value="AYTOKINHTO"' in old_policy and 'lucide-car' in old_policy and '🚗' not in old_policy)
 sql("UPDATE policies SET gross_cents=NULL,branch='Πυρός' WHERE number='ICON-00' AND office_id='"+ids['A']['office']+"'")
 sql("UPDATE policies SET branch='Υγεία' WHERE number='ICON-01' AND office_id='"+ids['A']['office']+"'")
 check('policy missing gross filter combines with search',len(policy_csv('scope=filtered&q=ICON-&show_past=1&missing=gross'))==1)
 check('policy missing net filter includes unknown not zero values',len(policy_csv('scope=filtered&q=ICON-&show_past=1&missing=net'))==12)
 check('policy document filter identifies no linked document',len(policy_csv('scope=filtered&q=ICON-&show_past=1&missing=documents'))==12)
 sorted_branches=policy_csv('scope=filtered&q=ICON-&show_past=1&sort=branch_desc')
 expected_branch_numbers=sql("SELECT number FROM policies WHERE office_id='"+ids['A']['office']+"' AND number LIKE 'ICON-%' ORDER BY branch DESC,expires_on ASC,id ASC").splitlines()
 check('branch sorting applies to entire filtered policy result',[r['Αριθμός συμβολαίου'] for r in sorted_branches]==expected_branch_numbers)
 sorted_html=a.get(BASE+'?page=policies&q=ICON-&show_past=1&sort=branch_desc&missing=net&size=10&p=2').text
 check('sortable policy headers expose accessible direction and preserve filters','data-column-label="Κλάδος" aria-sort="descending"' in sorted_html and 'Λήξη · Αύξουσα ταξινόμηση' in sorted_html and 'missing=net' in sorted_html)

 unknown_policy=sql("SELECT id FROM policies WHERE number='ICON-00' AND office_id='"+ids['A']['office']+"'")
 post(a,'policy-save',{'id':unknown_policy,'customer_id':ids['A']['customer'],'number':'ICON-00','title':'Unknown premium custom title','description':'Independent description','insurer':'*SOURCE-TEST','branch':'Πυρός','expires_on':'2009-12-31','gross':'','management':'review'},page='policy&id='+unknown_policy)
 check('custom title can change without inventing an unknown premium',sql("SELECT CONCAT(title,':',IF(gross_cents IS NULL,'unknown','known')) FROM policies WHERE id='"+unknown_policy+"'")=='Unknown premium custom title:unknown')
 yesterday=(__import__('datetime').date.fromisoformat(TODAY)-__import__('datetime').timedelta(days=1)).isoformat()
 if yesterday[:4]==TODAY[:4]:
  sql("UPDATE policies SET expires_on='"+yesterday+"' WHERE id='"+unknown_policy+"'")
  recent_expired=a.get(BASE+'?page=policies&q=ICON-00').text
  check('yesterday expiry remains visible for renewal','Unknown premium custom title' in recent_expired and 'Δεν υπάρχουν εγγραφές' not in recent_expired)
  check('historical submenu states year boundary','Πριν το '+TODAY[:4] in recent_expired)
 sql("UPDATE policies SET insurer='SOURCE-TEST' WHERE office_id='"+ids['A']['office']+"' AND number='ICON-01'")
 canonical_html=a.get(BASE+'?page=policies&q=ICON-&show_past=1').text
 check('starred and plain insurer names share one filter option',canonical_html.count('<option value="SOURCE-TEST"')==1 and '<option value="*SOURCE-TEST"' not in canonical_html)
 check('canonical insurer filter includes starred and plain variants',len(policy_csv('scope=filtered&q=ICON-&show_past=1&insurer=SOURCE-TEST'))==12)
 check('canonical presentation preserves raw source names in CSV',any(row['Αρχική ονομασία ασφαλιστικής'].startswith('*') for row in policy_csv('scope=filtered&q=ICON-&show_past=1&insurer=SOURCE-TEST')))
 title_html=a.get(BASE+'?page=policies&q=TEST-A').text
 check('combined list title retains category and policy number','Αυτοκίνητο · TEST-A' in title_html)
 sort_icon_html=a.get(BASE+'?page=policies&q=ICON-&show_past=1&sort=branch').text
 check('sorting header has one alternating line-and-arrow icon',sort_icon_html.count('class="policy-sort-icon"')==4 and 'data-direction="ascending"' in sort_icon_html and 'class="policy-sort-arrows"' not in sort_icon_html)

 hidden_menu=a.get(BASE+'?page=policies').text
 check('hidden submenu exposes year-to-date month and quarter choices',all(label in hidden_menu for label in ['Απόκρυψη περιόδων','Πριν το '+TODAY[:4],TODAY[:4]+' έως σήμερα','Τελευταίος μήνας','Τελευταίο τρίμηνο']))
 if yesterday[:4]==TODAY[:4]:
  check('hide current-year past expiries excludes yesterday but baseline stays unchanged',policy_csv('scope=filtered&q=ICON-00&hide_before=1&hide_ytd=1')==[] and len(policy_csv('scope=filtered&q=ICON-00&hide_before=1'))==1)
  check('hide last month excludes recent expiry',policy_csv('scope=filtered&q=ICON-00&hide_before=1&hide_month=1')==[])
  check('hide last quarter excludes recent expiry',policy_csv('scope=filtered&q=ICON-00&hide_before=1&hide_quarter=1')==[])
 check('show earlier years independent from newer hidden ranges',len(policy_csv('scope=filtered&q=ICON-&hide_before=0&hide_month=1'))>=11)
 check('hide-period state survives pagination and export links','hide_quarter=1' in a.get(BASE+'?page=policies&show_past=1&hide_quarter=1&size=10').text)
 customer_sort_html=a.get(BASE+'?page=policies&sort=name_desc').text
 check('customer heading has toggle sort with direction','data-column-label="Πελάτης" aria-sort="descending"' in customer_sort_html and 'Πελάτης · Αύξουσα ταξινόμηση' in customer_sort_html)
 customer_sorted=policy_csv('scope=filtered&show_past=1&sort=name_desc')
 expected_customers=sql("SELECT p.number FROM policies p JOIN customers c ON c.id=p.customer_id WHERE p.office_id='"+ids['A']['office']+"' ORDER BY c.name DESC,p.expires_on ASC,p.id ASC").splitlines()
 check('customer header sort applies to whole accessible policy result',[r['Αριθμός συμβολαίου'] for r in customer_sorted]==expected_customers)
 # Insurer ordering uses the displayed canonical company, with blanks last.
 insurer_fixtures=[('ICON-00','* Zeta'),('ICON-01','Alpha'),('ICON-02','* Alpha'),('ICON-03','  ** Beta'),('ICON-04',''),('ICON-05',None)]
 for number,insurer in insurer_fixtures:
  sql("UPDATE policies SET insurer="+("NULL" if insurer is None else "'"+insurer+"'")+" WHERE office_id='"+ids['A']['office']+"' AND number='"+number+"'")
 asc_insurers=policy_csv('scope=filtered&q=ICON-&show_past=1&sort=insurer')
 desc_insurers=policy_csv('scope=filtered&q=ICON-&show_past=1&sort=insurer_desc')
 check('insurer ascending sort uses displayed company and puts missing last',[r['Ασφαλιστική'] for r in asc_insurers]==['Alpha','Alpha','Beta']+['SOURCE-TEST']*6+['Zeta','',''])
 check('insurer descending sort keeps missing last and ignores prefix stars',[r['Ασφαλιστική'] for r in desc_insurers]==['Zeta']+['SOURCE-TEST']*6+['Beta','Alpha','Alpha','',''])
 insurer_page=policy_csv('scope=page&q=ICON-&show_past=1&sort=insurer&size=10&p=2')
 check('insurer ordering is applied before pagination and shared with CSV',[r['Αριθμός συμβολαίου'] for r in insurer_page]==[r['Αριθμός συμβολαίου'] for r in asc_insurers[10:]])
 insurer_html=a.get(BASE+'?page=policies&q=ICON-&show_past=1&sort=insurer&missing=net&size=10&p=2').text
 check('insurer header shows ascending direction and next descending action','data-column-label="Ασφαλιστική" aria-sort="ascending"' in insurer_html and 'Ασφαλιστική · Φθίνουσα ταξινόμηση' in insurer_html and 'sort=insurer_desc' in insurer_html)
 check('insurer header retains active filters and dropdown sort options',all(value in insurer_html for value in ['missing=net','size=10','value="insurer" selected','value="insurer_desc"']))
 desc_html=a.get(BASE+'?page=policies&sort=insurer_desc').text
 check('insurer second click reverses the single arrow','data-column-label="Ασφαλιστική" aria-sort="descending"' in desc_html and 'Ασφαλιστική · Αύξουσα ταξινόμηση' in desc_html)
 sql("UPDATE policies SET insurer='*SOURCE-TEST' WHERE office_id='"+ids['A']['office']+"' AND number LIKE 'ICON-%'")
 sql("UPDATE policies SET insurer='SOURCE-TEST' WHERE office_id='"+ids['A']['office']+"' AND number='ICON-01'")
 check('policy date filters and date sorts are available',all(x in a.get(BASE+'?page=policies').text for x in ['period=current','period=past','value="expiry"','value="expiry_desc"']))
 check('policy opens read-only summary by default','Ταυτότητα συμβολαίου' in a.get(BASE+'?page=policy&id='+ids['A']['policy']).text and 'name="gross"' not in a.get(BASE+'?page=policy&id='+ids['A']['policy']).text)
 check('limited reader cannot open editing section','name="gross"' not in reader.get(BASE+'?page=policy&id='+ids['A']['policy']+'&tab=edit').text)
 check('policy coverage and document sections are separate',all(x in a.get(BASE+'?page=policy&id='+ids['A']['policy']).text for x in ['tab=coverage','tab=documents','tab=history']))
 check('paperclip help is explicitly a navigation guide','Οδηγός χρήσης εφαρμογής' in list_first and 'Δεν αναλύει συμβόλαια ή καλύψεις με AI' in list_first)
 # Locale-independent calendars and scope-specific timezone settings.
 locale_form=a.get(BASE+'?page=policy&id='+ids['A']['policy']+'&tab=edit').text
 check('policy edit serves European dates and shared calendar asset','data-european-date' in locale_form and '/assets/date-picker.js?v=' in locale_form)
 check('date picker script is served',a.get(BASE.replace('/index.php','')+'/assets/date-picker.js').status_code==200)
 aligned=a.get(BASE+'?page=policies').text
 check('policy search and reset share an action group','<div class="policy-filter-actions"><button>Αναζήτηση</button><a class="tl-button filter-reset"' in aligned)
 check('policy form action wrapper remains balanced',aligned.count('class="policy-filter-actions"')==1 and '</a></div></form>' in aligned)
 euro=a.get(BASE+'?page=overview&horizon=custom&from=28%2F11%2F2026&to=02%2F12%2F2026').text
 check('European custom date range is normalized and rendered','28/11/2026 έως 02/12/2026' in euro and 'class="forecast-bar"' in euro and 'role="alert"' not in euro)
 check('invalid European custom date is rejected','role="alert"' in a.get(BASE+'?page=overview&horizon=custom&from=31%2F11%2F2026&to=02%2F12%2F2026').text)
 post(owner,'settings-section-save',{'section':'localization','return_tab':'general','timezone':'UTC'})
 check('platform timezone saved independently','UTC' in sql("SELECT value FROM settings WHERE scope_id='platform' AND name='localization'"))
 post(a,'settings-section-save',{'section':'localization','return_tab':'general','timezone':'America/New_York'})
 check('office timezone is persisted in its own scope',sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.timezone')) FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='localization'")=='America/New_York')
 note_id='a7'*16
 note_user=sql("SELECT id FROM users WHERE office_id='"+ids['A']['office']+"' AND kind='office' LIMIT 1")
 sql("INSERT INTO notes(id,office_id,customer_id,user_id,body,created_at) VALUES('"+note_id+"','"+ids['A']['office']+"','"+ids['A']['customer']+"','"+note_user+"','Timezone synthetic note','2026-01-01 01:00:00')")
 note_html=a.get(BASE+'?page=customer&id='+ids['A']['customer']+'&tab=notes').text
 check('office timezone converts displayed timestamps across year boundary','31/12/2025 20:00' in note_html)
 check('timezone display preserves original UTC database timestamps',sql("SELECT created_at FROM notes WHERE id='"+note_id+"'")=='2026-01-01 01:00:00')
 sql("DELETE FROM notes WHERE id='"+note_id+"'")
 check('office inherits platform timezone until overridden','value="UTC" selected' in b.get(BASE+'?page=settings&tab=general').text)
 check('office override is selected for its users','value="America/New_York" selected' in a.get(BASE+'?page=settings&tab=general').text)
 check('insured continues to load its office workspace',insured.get(BASE+'?page=policies').status_code==200)
 before_timezone=sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='localization'")
 bad_zone=a.post(BASE,data={'csrf':csrf(a.get(BASE).text),'action':'settings-section-save','section':'localization','timezone':'Invalid/Zone'})
 check('invalid timezone is rejected without changing the setting','Επίλεξε έγκυρη ζώνη ώρας.' in bad_zone.text and sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='localization'")==before_timezone)
 blocked_zone=reader.post(BASE,data={'csrf':csrf(reader.get(BASE).text),'action':'settings-section-save','section':'localization','timezone':'UTC'})
 check('settings permission protects timezone writes','Δεν έχετε δικαίωμα για αυτή την ενέργεια.' in blocked_zone.text and sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='localization'")==before_timezone)
 money_data['expires_on']=datetime.date.fromisoformat(money_data['expires_on']).strftime('%d/%m/%Y')
 post(a,'policy-save',money_data)
 check('European policy date stores ISO in SQL',sql("SELECT expires_on FROM policies WHERE id='"+ids['A']['policy']+"'")==datetime.datetime.strptime(money_data['expires_on'],'%d/%m/%Y').date().isoformat())
 post(owner,'settings-section-save',{'section':'localization','return_tab':'general','timezone':'Europe/Athens'})
 post(a,'settings-section-save',{'section':'localization','return_tab':'general','timezone':'Europe/Athens'})
 # Office operations: searchable lists, aggregate analytics, audit quality and isolated connections.
 post(a,'product-save',{'name':'OPS Product Alpha','insurer':'OPS Insurance','branch':'Πυρός','description':'OPS documented product'})
 product_id=sql("SELECT id FROM products WHERE office_id='"+ids['A']['office']+"' AND name='OPS Product Alpha'")
 post(a,'product-save',{'id':product_id,'name':'OPS Product Updated','insurer':'OPS Insurance','branch':'Πυρός','description':'OPS documented product edited'})
 check('products can be created and updated without duplication',sql("SELECT COUNT(*) FROM products WHERE office_id='"+ids['A']['office']+"' AND name LIKE 'OPS Product%'")=='1')
 products_html=a.get(BASE+'?page=products&q=OPS+Product').text
 check('product search uses live region and bottom size control','id="products-results"' in products_html and 'OPS Product Updated' in products_html and 'form="products-list-filter" name="size"' in products_html)
 check('product search matches descriptions','OPS Product Updated' in a.get(BASE+'?page=products&q=documented').text)
 check('product search excludes nonmatching rows','OPS Product Updated' not in a.get(BASE+'?page=products&q=NoSuchProductXYZ').text)
 post(b,'product-save',{'id':product_id,'name':'FOREIGN MUTATION'})
 check('product edit is scoped to its office',sql("SELECT name FROM products WHERE id='"+product_id+"'")=='OPS Product Updated')
 post(a,'needs-save',{'customer_id':ids['A']['customer'],'finding':'OPS Need finding','next_action':'OPS Call','due_on':'15/11/2026','status':'open'})
 need_id=sql("SELECT id FROM needs WHERE office_id='"+ids['A']['office']+"' AND finding='OPS Need finding'")
 post(a,'needs-save',{'id':need_id,'customer_id':ids['A']['customer'],'finding':'OPS Need finding','next_action':'OPS Review','due_on':'16/11/2026','status':'in_progress'})
 check('needs edit preserves record and changes status and date',sql("SELECT CONCAT(status,':',due_on) FROM needs WHERE id='"+need_id+"'")=='in_progress:2026-11-16')
 needs_html=a.get(BASE+'?page=needs&q=OPS&status=in_progress').text
 check('needs search and status filter are functional','OPS Need finding' in needs_html and 'id="needs-results"' in needs_html)
 check('needs status filter excludes other states','OPS Need finding' not in a.get(BASE+'?page=needs&q=OPS&status=closed').text)
 post(b,'needs-save',{'id':need_id,'customer_id':ids['B']['customer'],'finding':'FOREIGN NEED'})
 check('need edit cannot move a foreign office record',sql("SELECT finding FROM needs WHERE id='"+need_id+"'")=='OPS Need finding')
 sql("INSERT INTO coverages(id,policy_id,label,terms) VALUES(REPLACE(UUID(),'-',''),'"+ids['A']['policy']+"','OPS Coverage Fixture','OPS Unique Terms')")
 coverage_html=a.get(BASE+'?page=coverage&q=OPS+Unique+Terms').text
 check('coverage search uses coverage terms and live result section','id="policy-results"' in coverage_html and '1–1 από 1 εγγραφές' in coverage_html)
 check('portfolio products come from policies','Προϊόντα χαρτοφυλακίου' in a.get(BASE+'?page=products&tab=portfolio').text and 'SOURCE-TEST' in a.get(BASE+'?page=products&tab=portfolio').text)
 check('customer period selector exists','name="customer_period"' in a.get(BASE+'?page=customers').text)
 current_customers=customer_csv('scope=filtered&customer_period=current')
 check('filtered customer CSV applies current policy period',len(current_customers)==int(sql("SELECT COUNT(*) FROM customers c WHERE c.office_id='"+ids['A']['office']+"' AND EXISTS(SELECT 1 FROM policies p WHERE p.customer_id=c.id AND p.office_id=c.office_id AND p.management<>'cancelled' AND p.starts_on<='"+TODAY+"' AND p.expires_on>='"+TODAY+"')")))
 check('all-accessible customer CSV bypasses period selection',len(customer_csv('scope=all&customer_period=none'))==int(sql("SELECT COUNT(*) FROM customers WHERE office_id='"+ids['A']['office']+"'")))
 for dataset in ['policies','payments','receipts','customers','coverages','documents','needs','requests','notes','products','imports','audit','acceptances']:
  analytics=a.get(BASE+'?page=analytics&range=custom&from=01%2F01%2F2000&to=01%2F01%2F2001&details=1&dataset='+dataset)
  check('analytics detail dataset '+dataset,analytics.status_code==200 and 'Κωδικός ελέγχου:' not in analytics.text and 'name="dataset"' in analytics.text)
 full_analytics=a.get(BASE+'?page=analytics&range=ytd&details=1&dataset=products').text
 check('analytics contains recorded product detail and all category counts','OPS Product Updated' in full_analytics and 'Εκτελέσεις εισαγωγών' in full_analytics and 'Νέες καταγραφές αναγκών' in full_analytics)
 restricted_analytics=reader.get(BASE+'?page=analytics&range=ytd&details=1&dataset=payments').text
 check('analytics does not expose unauthorized payment detail selector','value="payments"' not in restricted_analytics and 'Hidden Customer' not in restricted_analytics)
 for tab in ['events','customers','policies','renewals','sync']:
  result=a.get(BASE+'?page=audit&tab='+tab)
  check('audit tab '+tab,result.status_code==200 and 'Κωδικός ελέγχου:' not in result.text)
 check('audit customer missing email filter matches source records','Pagination 00' in a.get(BASE+'?page=audit&tab=customers&missing=email&q=Pagination').text)
 check('portal explains staff and insured access separately','Χρήστες → Επεξεργασία → Πρόσβαση σε φακέλους' in a.get(BASE+'?page=portal').text)
 user_edit=a.get(BASE+'?page=users&id='+sql("SELECT id FROM users WHERE email='reader@example.test'")).text
 check('folder access assignment has searchable preserved checkboxes','data-folder-search' in user_edit and 'data-folder-options' in user_edit)
 check('requests explain purpose and communication channel','αιτήματα' in a.get(BASE+'?page=requests').text and 'δεν αποστέλλεται αυτόματα email' in a.get(BASE+'?page=requests').text)
 subscription_end=sql("SELECT COALESCE(subscription_end,'') FROM offices WHERE id='"+ids['A']['office']+"'")
 subscription_html=a.get(BASE+'?page=purchases').text
 check('subscription shows actual assigned state','Η συνδρομή του γραφείου' in subscription_html and (subscription_end.split('-')[::-1] and '/'.join(subscription_end.split('-')[::-1]) in subscription_html if subscription_end else 'Χωρίς ημερομηνία λήξης' in subscription_html))
 rules={'office_id':ids['A']['office'],'bb_mode':'active_policy','bb_field':'Group2','bb_value':'TALOS','bb_future':'1','bb_period_from':'01/01/2026','bb_period_to':'31/12/2026'}
 rule_import_count=sql("SELECT COUNT(*) FROM import_runs WHERE office_id='"+ids['A']['office']+"'")
 post(owner,'bluebyte-rule-save',rules,page='integrations')
 check('saving a bridge rule does not execute an import',sql("SELECT COUNT(*) FROM import_runs WHERE office_id='"+ids['A']['office']+"'")==rule_import_count)
 check('platform edits office BlueByte rule independently',sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.mode')) FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='bluebyte_contact_filter'")=='active_policy')
 rule_before=sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='bluebyte_contact_filter'")
 post(a,'bluebyte-rule-save',{**rules,'bb_mode':'source_tag'},page='integrations')
 check('office cannot use platform rule mutation',sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='bluebyte_contact_filter'")==rule_before)
 post(owner,'bluebyte-rule-save',{**rules,'bb_period_from':'31/12/2026','bb_period_to':'01/01/2026'},page='integrations')
 check('invalid rule interval leaves settings intact',sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='bluebyte_contact_filter'")==rule_before)
 check('rule changes are visible in office audit',sql("SELECT COUNT(*) FROM audit_log WHERE office_id='"+ids['A']['office']+"' AND action='bridge.rules.saved'")=='1')
 rule_panel=owner.get(BASE+'?page=integrations&office='+ids['A']['office']).text
 check('platform bridge exposes rules and active inactive states','Επεξεργασία κανόνων BlueByte ανά γραφείο' in rule_panel and 'name="bb_period_from"' in rule_panel and 'Ανενεργή' in rule_panel)
 post(owner,'wordpress-grant-save',{'office_id':ids['A']['office'],'enabled':'1'},page='integrations')
 wp_secret='SYNTHETIC-WP-APP-PASSWORD-123456'
 post(a,'wordpress-save',{'wordpress_url':'https://office.example.test','wordpress_username':'office-api','wordpress_password':wp_secret},page='integrations')
 wp_stored=sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='wordpress_connection'")
 wp_html=a.get(BASE+'?page=integrations').text
 check('WordPress secret is encrypted and never rendered',wp_secret not in wp_stored and wp_secret not in wp_html and 'office-api' in wp_html)
 check('WordPress connection is isolated from other office','office-api' not in b.get(BASE+'?page=integrations').text)
 post(b,'wordpress-save',{'wordpress_url':'https://foreign.example.test','wordpress_username':'blocked','wordpress_password':wp_secret},page='integrations')
 check('WordPress setup requires a platform grant',sql("SELECT COUNT(*) FROM settings WHERE scope_id='"+ids['B']['office']+"' AND name='wordpress_connection'")=='0')
 post(a,'wordpress-save',{'wordpress_url':'http://office.example.test','wordpress_username':'office-api','wordpress_password':wp_secret},page='integrations')
 check('insecure WordPress URL cannot overwrite credentials',sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='wordpress_connection'")==wp_stored)
 own_payment=sql("SELECT id FROM payments WHERE office_id='"+ids['A']['office']+"' ORDER BY id LIMIT 1")
 payment_drilldown=a.get(BASE+'?page=payments&id='+own_payment)
 check('analytics payment links open one scoped payment',payment_drilldown.status_code==200 and 'Κωδικός ελέγχου:' not in payment_drilldown.text)
 foreign_drilldown=b.get(BASE+'?page=payments&id='+own_payment)
 check('payment drilldown cannot cross office boundaries',foreign_drilldown.status_code==403)
 settings_assistant=a.get(BASE+'?page=settings&tab=email').text.split('class="talos-assistant"',1)[1]
 check('settings assistant suggests SMTP and has role-checked routes','data-help-topic="email"' in settings_assistant and 'data-help-topic="metric-expiry"' not in settings_assistant and 'data-assistant-routes=' in settings_assistant)
 # End-to-end office settings and staff assignment use the real POST handlers.
 other_identity=sql("SELECT COUNT(*) FROM settings WHERE scope_id='"+ids['B']['office']+"' AND name='identity'")
 post(a,'settings-section-save',{'section':'identity','return_tab':'general','name':'OPS Office Identity','support_email':'officea@example.test','phone':'2100000000','address':'Synthetic address','tax_id':'000000000'},page='settings&tab=general')
 check('office identity settings persist in correct scope',sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.name')) FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='identity'")=='OPS Office Identity' and sql("SELECT COUNT(*) FROM settings WHERE scope_id='"+ids['B']['office']+"' AND name='identity'")==other_identity)
 post(a,'settings-section-save',{'section':'office-payments','return_tab':'payments','bank_name[]':['Synthetic bank'],'bank_iban[]':['GB82WEST12345698765432'],'bank_beneficiary[]':['Synthetic beneficiary'],'iris':'synthetic-iris','instructions':'Fixture instructions'},page='settings&tab=payments')
 accounts_before=sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='payment_accounts'")
 check('office bank and IRIS settings save and reload','Synthetic bank' in a.get(BASE+'?page=settings&tab=payments').text and 'synthetic-iris' in accounts_before)
 post(a,'settings-section-save',{'section':'office-payments','return_tab':'payments','bank_name[]':['Invalid bank'],'bank_iban[]':['INVALID'],'bank_beneficiary[]':['Fixture']},page='settings&tab=payments')
 check('invalid IBAN does not overwrite office payment settings',sql("SELECT value FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='payment_accounts'")==accounts_before)
 post(a,'role-save',{'name':'OPS Staff Reader','permissions[]':['customers.view','overview.view']},page='roles')
 staff_role=sql("SELECT id FROM roles WHERE office_id='"+ids['A']['office']+"' AND name='OPS Staff Reader'")
 post(a,'user-save',{'name':'OPS Staff','email':'ops-staff@example.test','role_id':staff_role},page='users')
 staff_id=sql("SELECT id FROM users WHERE email='ops-staff@example.test'")
 check('staff user has the assigned office role',sql("SELECT role_id FROM users WHERE id='"+staff_id+"'")==staff_role)
 post(a,'folder-access',{'id':staff_id,'customers[]':[ids['A']['customer']]},page='users&id='+staff_id)
 check('folder assignment handler restricts staff to selected customer',sql("SELECT folders_all FROM users WHERE id='"+staff_id+"'")=='0' and sql("SELECT customer_id FROM user_customers WHERE user_id='"+staff_id+"'")==ids['A']['customer'])
 post(reader,'folder-access',{'id':staff_id,'folders_all':'1'},page='customers')
 check('read-only staff cannot grant folder access',sql("SELECT folders_all FROM users WHERE id='"+staff_id+"'")=='0')
 post(insured,'request-create',{'topic':'OPS Portal Request','body':'OPS Portal Message'},page='requests')
 request_id=sql("SELECT id FROM requests WHERE office_id='"+ids['A']['office']+"' AND topic='OPS Portal Request'")
 post(a,'request-reply',{'id':request_id,'reply':'OPS Office Answer'},page='requests')
 check('office reply appears in insured request thread','OPS Office Answer' in insured.get(BASE+'?page=requests&q=OPS').text and sql("SELECT status FROM requests WHERE id='"+request_id+"'")=='answered')
 post(b,'request-reply',{'id':request_id,'reply':'FOREIGN REPLY'},page='requests')
 check('request reply is isolated to the office',sql("SELECT reply FROM requests WHERE id='"+request_id+"'")=='OPS Office Answer')
 wp_cipher_before=sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.password')) FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='wordpress_connection'")
 post(a,'wordpress-save',{'wordpress_url':'https://office.example.test','wordpress_username':'office-api','wordpress_password':''},page='integrations')
 check('blank WordPress password preserves encrypted secret for same site',sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.password')) FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='wordpress_connection'")==wp_cipher_before)
 post(owner,'wordpress-grant-save',{'office_id':ids['A']['office']},page='integrations')
 post(a,'wordpress-save',{'wordpress_url':'https://changed.example.test','wordpress_username':'office-api','wordpress_password':wp_secret},page='integrations')
 check('revoked platform grant blocks office API configuration',sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.url')) FROM settings WHERE scope_id='"+ids['A']['office']+"' AND name='wordpress_connection'")=='https://office.example.test')
 post(owner,'wordpress-grant-save',{'office_id':ids['A']['office'],'enabled':'1'},page='integrations')
 # A transferred portfolio must not be silently reimported under a new source namespace.
 orphan_prefix='cafe1234'*4
 sql("INSERT INTO customers(id,office_id,external_id,name,created_at,updated_at) VALUES(REPLACE(UUID(),'-',''),'"+ids['A']['office']+"','"+orphan_prefix+":LEGACY','OPS Copied Customer',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
 copied_before=sql("SELECT COUNT(*) FROM customers WHERE office_id='"+ids['A']['office']+"'")
 sources_before=sql("SELECT COUNT(*) FROM import_sources WHERE office_id='"+ids['A']['office']+"'")
 copied_payload={'schema_version':'talos.export.v1','source_id':'OPS-Copied-Native','generated_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),'customers':[{'external_id':'LEGACY','full_name':'OPS Copied Customer'}],'policies':[],'coverages':[]}
 binding_code='require $argv[1]."/app/bootstrap.php";$oid=$argv[2];$old=Talos\\bridgeAccess($oid);$g=$old;$g["active"]="bluebyte_backup";$g["source_id"]="OPS-Copied-Native";Talos\\setSetting("bridge_access",$g,$oid);try{Talos\\previewImportForOffice($argv[3],$oid);echo "UNEXPECTED";}catch(DomainException $e){echo $e->getMessage();}finally{Talos\\setSetting("bridge_access",$old,$oid);}'
 binding_result=run([PHP,'-r',binding_code,str(APP),ids['A']['office'],json.dumps(copied_payload)]).stdout
 check('unbound transferred portfolio blocks native preview before mutation','μεταφερμένο πελατολόγιο' in binding_result and sql("SELECT COUNT(*) FROM customers WHERE office_id='"+ids['A']['office']+"'")==copied_before and sql("SELECT COUNT(*) FROM import_sources WHERE office_id='"+ids['A']['office']+"'")==sources_before)
 binding_panel=owner.get(BASE+'?page=integrations&office='+ids['A']['office']).text
 check('platform shows source binding preflight issue','Απαιτείται αντιστοίχιση μεταφερμένου χαρτοφυλακίου' in binding_panel and orphan_prefix in binding_panel)
 sql("DELETE FROM customers WHERE office_id='"+ids['A']['office']+"' AND external_id='"+orphan_prefix+":LEGACY'")
 from client_portal_checks import run_checks as client_portal_checks
 client_portal_checks(BASE,login,post,csrf,sql,ids,check,session,run,PHP,APP)
 preview=ROOT.parent/'php-settings-preview';(preview/'assets').mkdir(parents=True,exist_ok=True)
 for scope,client,pages in [
   ('platform',owner,['overview','analytics','offices','users','roles','subscriptions','plans','usage','integrations','jobs','audit','backups','announcements','releases']),
   ('office',a,['overview','customers','policies','renewals','payments','coverage','products','needs','analytics','imports','files','portal','users','roles','requests','mail','integrations','purchases','audit']),
   ('insured',insured,['overview','policies','files','payments','methods','requests','profile','acceptances'])]:
  (preview/scope).mkdir(exist_ok=True)
  for page in pages:(preview/scope/(page+'.html')).write_text(client.get(BASE+'?page='+page).text.replace('href="/index.php','href="/'+scope+'/index.php'))
  if scope!='insured':
   for tab in (['general','security','email','registration','billing','links','system'] if scope=='platform' else ['general','payments','email','portal','users','links','system']):
    (preview/scope/('settings-'+tab+'.html')).write_text(client.get(BASE+'?page=settings&tab='+tab).text.replace('href="/index.php','href="/'+scope+'/index.php'))
 (preview/'office/customer.html').write_text(a.get(BASE+'?page=customer&id='+ids['A']['customer']).text.replace('href="/index.php','href="/office/index.php'))
 shutil.copytree(APP/'public/assets',preview/'assets',dirs_exist_ok=True)
 sink.shutdown();sink.server_close();sink=None
 backup=run([PHP,str(APP/'bin/console.php'),'backup']).stdout.strip();check('backup archive verifies','Verified' in run([PHP,str(APP/'bin/console.php'),'verify-backup',backup]).stdout)
 sql("UPDATE customers SET name='CHANGED' WHERE id='"+ids['A']['customer']+"'");run([PHP,str(APP/'bin/console.php'),'maintenance-on']);check('maintenance blocks HTTP',session().get(BASE).status_code==503)
 status=json.loads(run([PHP,str(APP/'bin/console.php'),'status']).stdout);run([PHP,str(APP/'bin/console.php'),'restore-staging',backup,status['installation_id']]);run([PHP,str(APP/'bin/console.php'),'maintenance-off']);check('staging baseline restore',sql("SELECT name FROM customers WHERE id='"+ids['A']['customer']+"'")=='Συνθετικός πελάτης A');check('restore invalidates existing sessions','Σύνδεση' in a.get(BASE).text)
 a=login('officea@example.test');post(a,'portal-revoke',{'id':ids['A']['customer']});check('revocation invalidates insured session','Σύνδεση' in insured.get(BASE).text)
 logweb.flush();errors=(TMP/'web.log').read_text();check('no PHP fatal errors or warnings','PHP Fatal' not in errors and 'PHP Warning' not in errors)
 report={'status':'passed','checks':checks,'php':run([PHP,'-r','echo PHP_VERSION;']).stdout,'database':sql('SELECT VERSION()'),'scope':('disposable local PHP + MariaDB HTTP integration; private full-source audit CSV replay included; no remote deployment or provider calls' if os.environ.get('TALOS_BLUEBYTE_REAL_EXPORT') else 'disposable local PHP + MariaDB HTTP integration; synthetic fixtures; no remote deployment or provider calls'),'count':len(checks)}
 (ROOT/'tests/VALIDATION.json').write_text(json.dumps(report,ensure_ascii=False,indent=2));print(json.dumps({'status':'passed','count':len(checks)},indent=2))
except Exception:
 print('Test workspace:',TMP,file=sys.stderr)
 if (TMP/'web.log').exists():print((TMP/'web.log').read_text()[-5000:],file=sys.stderr)
 raise
finally:
 if sink:
  sink.shutdown();sink.server_close()
 for child in reversed(children):
  if child.poll() is None:
   child.terminate()
   try:child.wait(timeout=15)
   except subprocess.TimeoutExpired:child.kill()
