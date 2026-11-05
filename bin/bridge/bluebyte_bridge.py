#!/usr/bin/env python3
"""BlueByte EC2 -> isolated SQL Server restore -> approved, schema-bound export.

No SQL submitted by a browser is accepted. Configuration and credentials stay on
the host. The first run discovers metadata only (exit 3); it does not guess joins.
"""
from __future__ import annotations
import argparse, contextlib, datetime as dt, decimal, hashlib, json, os, pathlib
import re, shutil, signal, struct, sys, tempfile, threading, time, uuid, zlib
import fnmatch, stat, zipfile

MAX_EXPANDED = 2 * 1024**3
MAX_EXPORT = 20 * 1024**2
_emit_lock = threading.Lock()
def emit(stage, done=None, total=None, unit=''):
    with _emit_lock:
        print(json.dumps(dict(stage=stage, done=done, total=total, unit=unit)), flush=True)

class BridgeError(Exception): pass
def backup_matches(name, selector):
    if not isinstance(selector, str) or not selector or len(selector.encode('utf-8')) > 180 or not selector.lower().endswith('.bak') or any(c in selector for c in '/\\:[]') or any(ord(c)<32 or ord(c)==127 for c in selector):
        raise BridgeError('Invalid database .bak name or pattern')
    return fnmatch.fnmatchcase(name.casefold(), selector.casefold())

def read_sql_zip(path, output=None, selected=None):
    """Validate the archive inventory, then stream exactly one configured SQL backup."""
    path=pathlib.Path(path)
    if path.stat().st_size > 512*1024**2: raise BridgeError('Backup exceeds limit')
    try:
        with zipfile.ZipFile(path) as archive:
            entries=archive.infolist()
            if not entries or len(entries)>10000: raise BridgeError('Invalid ZIP entry count')
            seen=set();databases=[];expanded=0;matches=[]
            for entry in entries:
                name=entry.filename.replace('\\','/');key=name.casefold()
                if name.startswith('/') or ':' in name or '\0' in name or '..' in name.split('/') or key in seen or stat.S_ISLNK(entry.external_attr>>16):
                    raise BridgeError('Unsafe or duplicate ZIP path')
                seen.add(key);expanded+=entry.file_size
                if expanded>MAX_EXPANDED: raise BridgeError('Expanded backup exceeds limit')
                if entry.flag_bits & 1: raise BridgeError('Encrypted ZIP is unsupported')
                if entry.is_dir():continue
                if name.lower().endswith(('.json','.bck')): raise BridgeError('Mixed SQL ZIP payloads are unsupported')
                if not name.lower().endswith('.bak'):continue
                base=name.rsplit('/',1)[-1]
                with archive.open(entry) as stream:
                    if stream.read(4)!=b'TAPE': raise BridgeError('Unsupported database backup')
                databases.append(dict(name=base,bytes=entry.file_size))
                if selected is not None and backup_matches(base,selected):matches.append(entry)
            if not databases:raise BridgeError('ZIP contains no SQL .bak database')
            if selected is not None and len(matches)!=1:raise BridgeError('Database pattern must match exactly one .bak file')
            if output is not None:
                if selected is None:raise BridgeError('Database selection is required')
                entry=matches[0];written=0;last=0
                try:
                    with archive.open(entry) as stream, open(output,'wb') as destination:
                        os.chmod(output,0o600)
                        while True:
                            chunk=stream.read(1024**2)
                            if not chunk:break
                            written+=len(chunk)
                            if written>entry.file_size or written>MAX_EXPANDED:raise BridgeError('SQL backup exceeds declared size')
                            destination.write(chunk)
                            if time.monotonic()-last>0.5:
                                emit('unpacking',written,entry.file_size,'bytes');last=time.monotonic()
                    if written!=entry.file_size:raise BridgeError('SQL backup size mismatch')
                    emit('unpacking',written,entry.file_size,'bytes')
                except Exception:
                    pathlib.Path(output).unlink(missing_ok=True)
                    raise
            return dict(format='sql_zip',databases=databases,reports=0,expanded_bytes=expanded,
                        selected_database=matches[0].filename if matches else None)
    except (zipfile.BadZipFile, NotImplementedError, RuntimeError, EOFError, zlib.error) as e:
        raise BridgeError('Invalid, corrupted or unsupported SQL backup ZIP') from e

def read_source_backup(path, output=None, selected=None):
    if zipfile.is_zipfile(path):return read_sql_zip(path,output,selected)
    return read_bluebyte(path,output,selected)

def exact(f, n):
    b=f.read(n)
    if len(b)!=n: raise BridgeError('Truncated backup')
    return b
def u32(f): return struct.unpack('<I',exact(f,4))[0]
def read_bluebyte(path, output=None, selected=None):
    """Stream only the selected database into a generated private filename."""
    path=pathlib.Path(path); size=path.stat().st_size
    if size>512*1024**2: raise BridgeError('Backup exceeds limit')
    expected={}; seen=set(); dbs=[]; reports=0; expanded=0; selected_count=0; last=0
    with path.open('rb') as f:
        if u32(f)!=15 or exact(f,15)!=b'BlueByte Backup': raise BridgeError('Not a BlueByte EC2 backup')
        stamp=struct.unpack('<Q',exact(f,8))[0]
        entries=0
        while True:
            n=u32(f)
            if n==0:
                if f.tell()!=size: raise BridgeError('Unexpected trailing backup bytes')
                break
            if not 0<n<=4096 or entries>20000: raise BridgeError('Invalid backup entry')
            raw=exact(f,n); key=raw.lower(); name=raw.decode('cp1253',errors='replace'); mtime=u32(f)
            if key in seen or b'\0' in raw: raise BridgeError('Duplicate/invalid backup entry')
            seen.add(key)
            if exact(f,4)!=b'EC2\0': raise BridgeError('Unsupported compression')
            base=name.replace('\\','/').split('/')[-1]
            is_list=raw==b'FILE:LIST'
            if entries==0 and not is_list: raise BridgeError('Missing file list')
            chosen=not is_list and selected is not None and backup_matches(base,selected)
            if chosen:
                selected_count+=1
                if selected_count!=1 or not base.lower().endswith('.bak'): raise BridgeError('Ambiguous database selection')
            out=open(output,'wb') if chosen and output else None
            if out: os.chmod(output,0o600)
            length=0; head=b''; listing=bytearray()
            try:
                while (n:=u32(f)):
                    plain=n>=2**31; n=2**32-n if plain else n
                    if not 0<n<=1024**2: raise BridgeError('Invalid compression chunk')
                    block=exact(f,n)
                    if plain: data=block
                    else:
                        inflater=zlib.decompressobj(); data=inflater.decompress(block,1024**2+1)
                        if len(data)>1024**2 or not inflater.eof or inflater.unconsumed_tail or inflater.unused_data: raise BridgeError('Invalid compressed data')
                    length+=len(data); expanded+=len(data)
                    if expanded>MAX_EXPANDED: raise BridgeError('Expanded backup exceeds limit')
                    head=(head+data[:32])[:32]
                    if is_list:
                        listing.extend(data)
                        if len(listing)>2*1024**2: raise BridgeError('Excessive file list')
                    if out: out.write(data)
                    if time.monotonic()-last>0.5: emit('unpacking',f.tell(),size,'bytes'); last=time.monotonic()
            finally:
                if out: out.close()
            if is_list:
                for line in bytes(listing).splitlines():
                    match=re.fullmatch(rb'(.+)\t([0-9]+)=([0-9]+)',line)
                    if not match or match[1].lower() in expected: raise BridgeError('Invalid file list')
                    expected[match[1].lower()]=(int(match[2]),int(match[3]))
            elif expected.get(key)!=(mtime,length): raise BridgeError('Entry does not match file list')
            if base.lower().endswith('.bak'):
                if head[:4]!=b'TAPE': raise BridgeError('Unsupported database backup')
                dbs.append(dict(name=base,bytes=length))
            elif base.lower().endswith('.rpt'): reports+=1
            entries+=1
        if entries!=len(expected)+1: raise BridgeError('Incomplete backup')
    if selected is not None and selected_count!=1: raise BridgeError('Configured backup name was not found exactly once')
    generated=dt.datetime.fromtimestamp(stamp/1000,dt.timezone.utc)
    if generated.year<2000 or generated>dt.datetime.now(dt.timezone.utc)+dt.timedelta(minutes=5): raise BridgeError('Invalid archive timestamp')
    return dict(databases=dbs,reports=reports,expanded_bytes=expanded,generated_at=generated.strftime('%Y-%m-%dT%H:%M:%SZ'))

def write_private(path, value):
    path=pathlib.Path(path); path.parent.mkdir(mode=0o700,parents=True,exist_ok=True)
    with tempfile.NamedTemporaryFile('w',dir=path.parent,delete=False,encoding='utf-8') as f:
        tmp=pathlib.Path(f.name);os.chmod(tmp,0o600);json.dump(value,f,ensure_ascii=False,indent=2,default=str)
    try: os.replace(tmp,path)
    finally:
        if tmp.exists(): tmp.unlink()

def quote(name): return '['+name.replace(']',']]')+']'
def qualified(table, schema):
    # Require exact discovered names; never interpret input as SQL syntax.
    if table not in schema: raise BridgeError('Mapped table does not exist in discovered schema')
    return '.'.join(quote(x) for x in table.split('.',1))
def column(table, name, schema):
    if name not in schema[table]: raise BridgeError('Mapped column is absent from discovered schema')
    return quote(name)
def rows(cur, query, params=()):
    cur.execute(query,params)
    return list(cur.fetchall())
def discover(cur):
    columns=rows(cur,"SELECT s.name AS schema_name,t.name AS table_name,c.name AS column_name,ty.name AS data_type,c.max_length,c.precision,c.scale,c.is_nullable,c.is_identity FROM sys.tables t JOIN sys.schemas s ON s.schema_id=t.schema_id JOIN sys.columns c ON c.object_id=t.object_id JOIN sys.types ty ON ty.user_type_id=c.user_type_id WHERE t.is_ms_shipped=0 ORDER BY s.name,t.name,c.column_id")
    relations=rows(cur,"SELECT OBJECT_SCHEMA_NAME(f.parent_object_id) AS source_schema,OBJECT_NAME(f.parent_object_id) AS source_table,COL_NAME(fc.parent_object_id,fc.parent_column_id) AS source_column,OBJECT_SCHEMA_NAME(f.referenced_object_id) AS target_schema,OBJECT_NAME(f.referenced_object_id) AS target_table,COL_NAME(fc.referenced_object_id,fc.referenced_column_id) AS target_column FROM sys.foreign_keys f JOIN sys.foreign_key_columns fc ON f.object_id=fc.constraint_object_id ORDER BY source_schema,source_table,source_column,target_schema,target_table,target_column")
    primary=rows(cur,"SELECT s.name AS schema_name,t.name AS table_name,c.name AS column_name,ic.key_ordinal FROM sys.tables t JOIN sys.schemas s ON s.schema_id=t.schema_id JOIN sys.indexes i ON i.object_id=t.object_id AND i.is_primary_key=1 JOIN sys.index_columns ic ON ic.object_id=i.object_id AND ic.index_id=i.index_id JOIN sys.columns c ON c.object_id=ic.object_id AND c.column_id=ic.column_id ORDER BY s.name,t.name,ic.key_ordinal")
    body=dict(columns=columns,foreign_keys=relations,primary_keys=primary)
    body['schema_sha256']=hashlib.sha256(json.dumps(body,ensure_ascii=False,sort_keys=True,separators=(',',':'),default=str).encode()).hexdigest()
    return body
def schema_index(meta):
    schema={}
    for c in meta['columns']: schema.setdefault(c['schema_name']+'.'+c['table_name'],set()).add(c['column_name'])
    return schema
def money(value):
    if value is None: return ''
    number=decimal.Decimal(str(value))
    if not number.is_finite() or number!=number.quantize(decimal.Decimal('.01')): raise BridgeError('Premium requires explicit rounding decision')
    return format(number,'.2f')
def date(value):
    if value is None:return ''
    if isinstance(value,(dt.datetime,dt.date)):return value.strftime('%Y-%m-%d')
    raise BridgeError('Mapped date is not a SQL date')
def text(value): return '' if value is None else str(value).strip()
def select_mapped(cur, spec, schema, required):
    table=spec['table'];qtable=qualified(table,schema);mapping=spec['columns']
    if not required.issubset(mapping):raise BridgeError('Required export fields are not mapped')
    fields=dict(mapping)
    key=spec.get('key_column',mapping.get('external_id'))
    if key is not None:fields['__key']=key
    expressions=[column(table,c,schema)+' AS '+quote(k) for k,c in fields.items()]
    # TOP+1 fails explicitly instead of silently truncating a portfolio.
    query='SELECT TOP (50001) '+','.join(expressions)+' FROM '+qtable;params=[]
    filters=[]
    for item in spec.get('filters',[]):
        if set(item)!={'column','equals'} or not isinstance(item['equals'],(str,int,bool)):raise BridgeError('Only exact scalar filters are allowed')
        filters.append(column(table,item['column'],schema)+' = %s');params.append(item['equals'])
    if filters:query+=' WHERE '+' AND '.join(filters)
    result=rows(cur,query,tuple(params))
    if len(result)>50000:raise BridgeError('Mapped table exceeds 50000 rows; review source preset')
    return result
def export_data(cur, spec, meta, source, generated):
    if not re.fullmatch(r'[A-Za-z0-9_:.\-]{1,150}',source): raise BridgeError('Invalid configured source identity')
    schema=schema_index(meta)
    customers=select_mapped(cur,spec['customers'],schema,{'external_id','full_name'})
    policies=select_mapped(cur,spec['policies'],schema,{'external_id','customer_external_id','number','expires_on','gross_premium'})
    cfields={'external_id','full_name','email','phone','mobile','address','city'}
    pfields={'external_id','customer_external_id','number','expires_on','starts_on','gross_premium','net_premium','insured_object','insurer','branch'}
    if set(spec['customers']['columns'])-cfields or set(spec['policies']['columns'])-pfields:raise BridgeError('Unknown target field in mapping')
    customer_keys={};out_c=[];seen_c=set()
    for c in customers:
        key=text(c.pop('__key'));external=text(c['external_id'])
        if not external or not key or key in customer_keys or external in seen_c:raise BridgeError('Missing/duplicate customer identity')
        customer_keys[key]=external;seen_c.add(external);out_c.append({k:text(v) for k,v in c.items()})
    if 'addresses' in spec:
        addresses=select_mapped(cur,spec['addresses'],schema,{'customer_external_id'})
        if set(spec['addresses']['columns'])-{'customer_external_id','phone','mobile','address','city','email'}:raise BridgeError('Unknown address target field')
        by_id={c['external_id']:c for c in out_c}
        for address in addresses:
            address.pop('__key',None);customer=customer_keys.get(text(address.pop('customer_external_id')))
            if not customer:raise BridgeError('Address refers to missing customer')
            row=by_id[customer]
            for k,v in address.items():
                value=text(v)
                if not value:continue
                if row.get(k) and row[k]!=value:raise BridgeError('Conflicting addresses: configure an approved primary-address filter')
                row[k]=value
    # Optional lookups are approved schema-bound SELECTs, not free SQL joins.
    lookup_maps={}
    for field, lookup in spec.get('lookups',{}).items():
        if field not in {'insurer','branch'}:raise BridgeError('Unsupported lookup target')
        table=lookup['table'];qtable=qualified(table,schema)
        data=rows(cur,'SELECT '+column(table,lookup['key'],schema)+' AS k,'+column(table,lookup['label'],schema)+' AS v FROM '+qtable)
        values={}
        for item in data:
            if text(item['k']) in values:raise BridgeError('Duplicate lookup identity')
            values[text(item['k'])]=text(item['v'])
        lookup_maps[field]=values
    out_p=[];policy_keys={};seen_p=set();total=len(customers)+len(policies)
    emit('mapping',len(customers),total,'εγγραφές')
    for i,p in enumerate(policies,1):
        key=text(p.pop('__key'));external=text(p['external_id']);customer=customer_keys.get(text(p['customer_external_id']))
        if not key or not external or not customer or key in policy_keys or external in seen_p:raise BridgeError('Missing/duplicate policy identity or customer relationship')
        policy_keys[key]=external;seen_p.add(external)
        row={k:(money(v) if k.endswith('_premium') else date(v) if k.endswith('_on') else text(v)) for k,v in p.items()}
        row['customer_external_id']=customer
        for field,values in lookup_maps.items():
            if row.get(field):
                if row[field] not in values:raise BridgeError('Missing lookup relationship')
                row[field]=values[row[field]]
        out_p.append(row)
        if i%100==0:emit('mapping',len(customers)+i,total,'εγγραφές')
    payload=dict(schema_version='talos.export.v1',source_id=source,generated_at=generated,customers=out_c,policies=out_p)
    if 'coverages' in spec:
        cover=select_mapped(cur,spec['coverages'],schema,{'policy_external_id','label'})
        allowed={'policy_external_id','label','sum_insured','deductible','terms'}
        if set(spec['coverages']['columns'])-allowed:raise BridgeError('Unknown coverage target')
        output=[]
        for c in cover:
            c.pop('__key',None);pid=policy_keys.get(text(c['policy_external_id']))
            if not pid:raise BridgeError('Coverage refers to missing policy')
            c={k:money(v) if k=='sum_insured' else text(v) for k,v in c.items()};c['policy_external_id']=pid;output.append(c)
        payload['coverages']=output
    if len(json.dumps(payload,ensure_ascii=False).encode())>MAX_EXPORT:raise BridgeError('Converted export exceeds limit')
    return payload

def run(config, office, path, output, schema_output, tenant=None):
    import pymssql
    if not re.fullmatch('[a-f0-9]{32}',office):raise BridgeError('Invalid office identity')
    if config.get('server','127.0.0.1') not in ('127.0.0.1','localhost','::1'):raise BridgeError('Bridge SQL must be local/private loopback')
    tenant=tenant if tenant is not None else config.get('offices',{}).get(office)
    if tenant and tenant.get('office_id',office)!=office:raise BridgeError('Tenant manifest does not match office')
    if not tenant:raise BridgeError('This office is not configured for SQL conversion')
    base=pathlib.Path(config['shared_dir']).resolve();base.mkdir(mode=0o700,parents=True,exist_ok=True)
    import fcntl
    with (base/'bridge.lock').open('a') as lock:
        try:fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:raise BridgeError('SQL bridge is busy')
        password=pathlib.Path(config['password_file']).read_text().strip()
        def connect(database='master'):
            return pymssql.connect(server=config.get('server','127.0.0.1'),port=str(config.get('port',14330)),user=config.get('user','sa'),password=password,database=database,as_dict=True,charset='UTF-8',login_timeout=15,timeout=900,autocommit=True,tds_version='7.4',encryption='require')
        job='talos_tmp_'+uuid.uuid4().hex;directory=base/job;directory.mkdir(mode=0o700)
        backup=directory/'input.bak';db_created=False;connection=None;stop=threading.Event();monitor=None
        sql_path=config['sql_shared_dir'].rstrip('/')+'/'+job+'/input.bak'
        try:
            inventory=read_source_backup(path,backup,tenant['backup_name'])
            # SQL container reads only the generated backup. No archive path is used.
            os.chmod(directory,0o755);os.chmod(backup,0o644)
            connection=connect();cur=connection.cursor()
            header=rows(cur,'RESTORE HEADERONLY FROM DISK = %s',(sql_path,))
            full=[r for r in header if r['BackupType']==1]
            if len(full)!=1:raise BridgeError('Expected exactly one full database backup')
            position=int(full[0]['Position'])
            cur.execute('RESTORE VERIFYONLY FROM DISK = %s WITH FILE = '+str(position),(sql_path,))
            while cur.nextset():pass
            files=rows(cur,'RESTORE FILELISTONLY FROM DISK = %s WITH FILE = '+str(position),(sql_path,))
            if not files or sum(int(f['Size']) for f in files)>20*1024**3 or any(f['Type'] not in ('D','L') for f in files):raise BridgeError('Unsupported database files or size')
            data_dir=config.get('sql_data_dir','/var/opt/mssql/data').rstrip('/')
            clauses=[];params=[sql_path]
            for i,f in enumerate(files):
                clauses.append('MOVE %s TO %s');params.extend([f['LogicalName'],data_dir+'/'+job+'_'+str(i)+('.ldf' if f['Type']=='L' else '.mdf')])
            cur.execute('SELECT @@SPID AS spid');spid=int(cur.fetchone()['spid'])
            def progress():
                with contextlib.suppress(Exception):
                    monitor_db=connect();m=monitor_db.cursor()
                    try:
                        while not stop.wait(1):
                            m.execute('SELECT percent_complete FROM sys.dm_exec_requests WHERE session_id=%s',(spid,));row=m.fetchone()
                            if row:emit('restoring',int(decimal.Decimal(str(row['percent_complete']))*100),10000,'μονάδες')
                    finally:monitor_db.close()
            emit('restoring');monitor=threading.Thread(target=progress,daemon=True);monitor.start()
            # Mark cleanup responsibility before restore; even failed restores may leave a DB.
            db_created=True
            cur.execute('RESTORE DATABASE '+quote(job)+' FROM DISK = %s WITH FILE = '+str(position)+', '+','.join(clauses)+', RECOVERY',tuple(params))
            while cur.nextset():pass
            stop.set();monitor.join(timeout=3)
            cur.execute('ALTER DATABASE '+quote(job)+' SET TRUSTWORTHY OFF');cur.execute('ALTER DATABASE '+quote(job)+' SET DB_CHAINING OFF');cur.execute('ALTER DATABASE '+quote(job)+' SET READ_ONLY WITH ROLLBACK IMMEDIATE')
            cur.execute('USE '+quote(job));emit('reading');meta=discover(cur);write_private(schema_output,meta)
            spec=tenant.get('mapping')
            if tenant.get('approved_schema_sha256')!=meta['schema_sha256']:return 3
            if tenant.get('engine')=='bluebyte.native.v1':
                from bluebyte_native import SCHEMA_HASH, read_tables, build_export
                if meta['schema_sha256']!=SCHEMA_HASH:return 3
                backup_time=full[0].get('BackupFinishDate')
                if not isinstance(backup_time,(dt.datetime,dt.date)):raise BridgeError('Missing SQL backup completion timestamp')
                # This is the SQL backup version, not the stale outer BCK clock.
                from zoneinfo import ZoneInfo
                generated=backup_time.replace(tzinfo=ZoneInfo(tenant.get('source_timezone','Europe/Athens'))).astimezone(dt.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
                payload=build_export(read_tables(cur,meta,emit),tenant.get('source_id','bluebyte'),generated,str(output)+'.history.ndjson',as_of=tenant.get('as_of'),emit=emit,contact_filter=tenant.get('contact_filter'),retain_ids=tenant.get('retain_ids',[]))
                payload['bluebyte']['rule_sha256']=tenant['rule_sha256']
            else:
                if not spec:return 3
                generated=inventory.get('generated_at')
                if inventory.get('format')=='sql_zip':
                    backup_time=full[0].get('BackupFinishDate')
                    if not isinstance(backup_time,(dt.datetime,dt.date)):raise BridgeError('Missing SQL backup completion timestamp')
                    from zoneinfo import ZoneInfo
                    generated=backup_time.replace(tzinfo=ZoneInfo(tenant.get('source_timezone','Europe/Athens'))).astimezone(dt.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
                payload=export_data(cur,spec,meta,tenant.get('source_id','bluebyte'),generated)
            emit('validating');write_private(output,payload)
            return 0
        finally:
            stop.set()
            if monitor:monitor.join(timeout=3)
            cleanup_ok=not db_created
            if connection:
                try:
                    cur=connection.cursor();cur.execute('USE master')
                    if db_created:
                        cur.execute('IF DB_ID(%s) IS NOT NULL BEGIN ALTER DATABASE '+quote(job)+' SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE '+quote(job)+'; END',(job,));cleanup_ok=True
                finally:connection.close()
            # Keep failed restore inputs private for administrator cleanup, never silently claim removal.
            if cleanup_ok:shutil.rmtree(directory)

def main():
    p=argparse.ArgumentParser();p.add_argument('--config');p.add_argument('--office');p.add_argument('--input',required=True);p.add_argument('--output');p.add_argument('--schema');p.add_argument('--tenant');p.add_argument('--inspect-only',action='store_true');a=p.parse_args()
    if a.inspect_only:
        result=read_source_backup(a.input);print(json.dumps(dict(inventory=result),ensure_ascii=False));return 0
    if not all([a.config,a.office,a.output,a.schema]):raise BridgeError('Missing private bridge configuration')
    config=json.loads(pathlib.Path(a.config).read_text())
    return run(config,a.office,a.input,a.output,a.schema,json.loads(pathlib.Path(a.tenant).read_text()) if a.tenant else None)

if __name__=='__main__':
    try:sys.exit(main())
    except Exception as e:
        # Driver exceptions can contain SQL text. Do not return them to office users.
        print(json.dumps({'error':'BlueByte bridge failed','type':type(e).__name__}),file=sys.stderr);sys.exit(1)
