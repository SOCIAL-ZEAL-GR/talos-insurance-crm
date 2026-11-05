#!/usr/bin/env python3
"""Build a complete code release and separate optional merchant WordPress plugin.
Never packages private configuration, storage, uploads or sessions.
"""
from pathlib import Path
import hashlib,json,zipfile,sys
root=Path(__file__).resolve().parents[1]
out=Path(sys.argv[1]).resolve() if len(sys.argv)>1 else root.parent/'output/launch';out.mkdir(parents=True,exist_ok=True)
allowed={'app','public','bin','vendor','templates','database'}
extra={'.htaccess','README.el.md','START_HERE.el.txt','RELEASE.json','config/.htaccess','config/installation.example.json','storage/.htaccess','docs/LAUNCH_1.1.0.el.md','docs/USER_GUIDE_23.el.md','tests/VALIDATION.json','tests/WORKFLOW23_VALIDATION.json','tests/WORDPRESS_COMMERCE_VALIDATION.json','tests/LAUNCH_VALIDATION.json'}
files=[]
for p in sorted(root.rglob('*')):
 if not p.is_file():continue
 r=p.relative_to(root)
 if r.parts[0] not in allowed and r.as_posix() not in extra:continue
 if any(x in r.parts for x in ['__pycache__','node_modules','.git']) or ('storage' in r.parts and r.as_posix()!='storage/.htaccess'):continue
 if p.name in ['local.php','bridge.php'] or p.suffix in ['.zip','.rar','.lock','.token','.tmp','.pyc']:continue
 files.append(p)
assert root/'database/migrations/024_commerce.sql' in files
manifest=''.join(hashlib.sha256(p.read_bytes()).hexdigest()+'  '+p.relative_to(root).as_posix()+'\n' for p in files)
(root/'MANIFEST.sha256').write_text(manifest)
app=out/'TALOS_LAUNCH_1.1.0.zip'
with zipfile.ZipFile(app,'w',zipfile.ZIP_DEFLATED,9) as z:
 for p in files+[root/'MANIFEST.sha256']:z.write(p,p.relative_to(root).as_posix())
with zipfile.ZipFile(app) as z:
 assert z.testzip() is None
 for line in manifest.splitlines():
  digest,name=line.split('  ',1);assert hashlib.sha256(z.read(name)).hexdigest()==digest
 assert not any((n.startswith('storage/') and n!='storage/.htaccess') or n.endswith('local.php') or n.endswith('bridge.php') for n in z.namelist())
plugin=out/'social-zeal-talos-1.0.0.zip'
with zipfile.ZipFile(plugin,'w',zipfile.ZIP_DEFLATED,9) as z:
 for p in sorted((root/'wordpress/social-zeal-talos').rglob('*')):
  if p.is_file():z.write(p,p.relative_to(root/'wordpress').as_posix())
with zipfile.ZipFile(plugin) as z:assert z.testzip() is None
for p in [app,plugin]:print(json.dumps({'file':str(p),'bytes':p.stat().st_size,'sha256':hashlib.sha256(p.read_bytes()).hexdigest()}))
