#!/usr/bin/env python3
"""One-time isolated BlueByte SQL worker setup, run by the hosting administrator.

Requires Docker Engine + Compose, Python venv and PHP CLI >=8.3 already installed.
Does not install Docker, change existing databases, or open a public SQL port.
"""
import argparse, grp, json, os, pathlib, pwd, re, secrets, shutil, subprocess, sys

def command(args, **kw): return subprocess.run(args,check=True,**kw)
def private(path, content, uid=0, gid=0):
    path.write_text(content);os.chmod(path,0o600);os.chown(path,uid,gid)
def main():
    p=argparse.ArgumentParser();p.add_argument('--office',required=True);p.add_argument('--system-user');p.add_argument('--php');p.add_argument('--backup-name',default='01_01048_papanagnos.bak');p.add_argument('--root',default='/var/lib/talos-bluebyte');p.add_argument('--accept-eula',action='store_true');a=p.parse_args()
    if os.geteuid()!=0:raise RuntimeError('Run this setup as the hosting root administrator.')
    if not a.accept_eula:raise RuntimeError('Review the Microsoft SQL Server EULA and use --accept-eula to continue.')
    if not shutil.which('docker'):raise RuntimeError('Docker Engine and Compose must be installed first.')
    command(['docker','compose','version'])
    app=pathlib.Path(__file__).resolve().parents[2]
    if not a.system_user:
        a.system_user=pwd.getpwuid((app/'config/local.php').stat().st_uid).pw_name
    if not re.fullmatch(r'[A-Za-z0-9_.-]+',a.system_user):raise RuntimeError('Invalid hosting system user.')
    user=pwd.getpwnam(a.system_user)
    if user.pw_uid==0:raise RuntimeError('Use --system-user with the domain hosting system user, not root.')
    if not a.php:
        candidates=['/opt/plesk/php/'+v+'/bin/php' for v in ['8.5','8.4','8.3']]+[shutil.which('php')]
        for candidate in candidates:
            if candidate and pathlib.Path(candidate).is_file():
                ok=subprocess.run([candidate,'-r',"exit(PHP_VERSION_ID>=80300 && extension_loaded('pdo_mysql') && function_exists('proc_open') ? 0 : 1);"],capture_output=True)
                if ok.returncode==0:a.php=candidate;break
        if not a.php:raise RuntimeError('PHP CLI 8.3+ with PDO MySQL and proc_open is required; use --php with its path.')
    if not (app/'config/local.php').is_file():raise RuntimeError('Run from an installed TALOS package.')
    oid=subprocess.check_output([a.php,str(app/'bin/bridge/office-id.php'),a.office],text=True).strip()
    if not re.fullmatch('[a-f0-9]{32}',oid):raise RuntimeError('Office lookup failed.')
    root=pathlib.Path(a.root).resolve()
    if (root/'config.json').exists() or (app/'config/bridge.php').exists():raise RuntimeError('Bridge already configured. Existing configuration has been preserved; use the upgrade guide.')
    if not (0<len(a.backup_name)<180) or '/' in a.backup_name or '\\' in a.backup_name:raise RuntimeError('Select one exact database backup basename.')
    try:group=grp.getgrnam('talos-bridge')
    except KeyError:
        command(['groupadd','--system','talos-bridge']);group=grp.getgrnam('talos-bridge')
    command(['usermod','-a','-G','talos-bridge',a.system_user])
    root.mkdir(mode=0o750,parents=True,exist_ok=True);os.chown(root,0,group.gr_gid);os.chmod(root,0o750)
    shared=root/'jobs';shared.mkdir(mode=0o2770,exist_ok=True);os.chown(shared,user.pw_uid,group.gr_gid);os.chmod(shared,0o2770)
    venv=root/'venv';command([sys.executable,'-m','venv',str(venv)])
    command([str(venv/'bin/python'),'-m','pip','install','-r',str(app/'bin/bridge/requirements.txt')])
    password=secrets.token_urlsafe(32)+'aA1!'
    private(root/'sql-password',password,user.pw_uid,group.gr_gid)
    private(root/'.env','TALOS_SQL_PASSWORD='+password+'\n')
    config={'server':'127.0.0.1','port':14330,'user':'sa','password_file':str(root/'sql-password'),'shared_dir':str(shared),'sql_shared_dir':'/bridge','sql_data_dir':'/var/opt/mssql/data','offices':{oid:{'backup_name':a.backup_name,'source_id':'bluebyte','approved_schema_sha256':'','mapping':None}}}
    private(root/'config.json',json.dumps(config,ensure_ascii=False,indent=2),user.pw_uid,group.gr_gid)
    compose='''services:
  sql:
    image: mcr.microsoft.com/mssql/server:2022-latest
    environment:
      ACCEPT_EULA: "Y"
      MSSQL_PID: "Express"
      MSSQL_SA_PASSWORD: "${TALOS_SQL_PASSWORD}"
      MSSQL_MEMORY_LIMIT_MB: "2048"
    ports:
      - "127.0.0.1:14330:1433"
    volumes:
      - sql-data:/var/opt/mssql
      - type: bind
        source: SHARED_DIR
        target: /bridge
        read_only: true
    group_add:
      - "GROUP_ID"
    restart: unless-stopped
    mem_limit: 3g
    cpus: 2
    security_opt:
      - no-new-privileges:true
volumes:
  sql-data:
'''.replace('SHARED_DIR',json.dumps(str(shared))).replace('GROUP_ID',str(group.gr_gid))
    private(root/'compose.yaml',compose)
    command(['docker','compose','--project-name','talos-bluebyte','--env-file',str(root/'.env'),'-f',str(root/'compose.yaml'),'up','-d'])
    # Persist the pulled digest, so subsequent starts do not silently change SQL versions.
    result=subprocess.check_output(['docker','image','inspect','mcr.microsoft.com/mssql/server:2022-latest','--format','{{index .RepoDigests 0}}'],text=True).strip()
    if not re.fullmatch(r'mcr\.microsoft\.com/mssql/server@sha256:[a-f0-9]{64}',result):raise RuntimeError('Could not pin the downloaded SQL image digest.')
    private(root/'compose.yaml',compose.replace('mcr.microsoft.com/mssql/server:2022-latest',result))
    def php_string(value):return "'"+str(value).replace('\\','\\\\').replace("'","\\'")+"'"
    php="<?php\n// Private host configuration. Keep outside public.\nreturn ['python'=>"+php_string(venv/'bin/python')+",'configuration'=>"+php_string(root/'config.json')+"];\n"
    # Verify the private configuration is valid PHP before activating it.
    candidate=app/'config/bridge.pending.php';private(candidate,php,user.pw_uid,user.pw_gid)
    try:
        command([a.php,'-l',str(candidate)])
        os.replace(candidate,app/'config/bridge.php')
    finally:
        if candidate.exists():candidate.unlink()
    print(json.dumps({'configured':True,'office_id':oid,'next':'Wait for SQL startup, then queue one source check in TALOS. First run discovers schema only; no customer import is applied.'},ensure_ascii=False))

if __name__=='__main__':
    try:main()
    except Exception as e:
        print('Setup stopped: '+str(e),file=sys.stderr);sys.exit(1)
