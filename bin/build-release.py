#!/usr/bin/env python3
"""Build a non-destructive rc1-rc8 -> rc9 code overlay; not a fresh installer."""
from pathlib import Path
import hashlib,json,zipfile,sys
root=Path(__file__).resolve().parents[1]
out=Path(sys.argv[1]).resolve() if len(sys.argv)>1 else root.parent/'TALOS_PHP_UPGRADE_1.0.0-rc9.zip'
allowed={'app','public','bin','docs','tests','vendor','templates'}
files=[]
for p in sorted(root.rglob('*')):
 if not p.is_file():continue
 rel=p.relative_to(root)
 if rel.parts[0] not in allowed and rel.as_posix() not in {'.htaccess','README.el.md','UPGRADE.el.md','RELEASE.json'}:continue
 if any(x in rel.parts for x in ['.git','__pycache__','node_modules']):continue
 if p.name.endswith(('.token','.lock','.mutex','.tmp','.zip')):continue
 files.append(p)
manifest=''.join(hashlib.sha256(p.read_bytes()).hexdigest()+'  '+p.relative_to(root).as_posix()+'\n' for p in files)
(root/'MANIFEST.sha256').write_text(manifest)
with zipfile.ZipFile(out,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
 for p in files+[root/'MANIFEST.sha256']:z.write(p,p.relative_to(root).as_posix())
with zipfile.ZipFile(out) as z:
 assert z.testzip() is None
 assert not any(Path(x).parts[0] in {'config','storage','database'} or x.endswith('/local.php') or 'sess_' in x for x in z.namelist())
 for line in manifest.splitlines():
  digest,name=line.split('  ',1)
  assert hashlib.sha256(z.read(name)).hexdigest()==digest
print(json.dumps({'archive':str(out),'files':len(files)+1,'bytes':out.stat().st_size,'sha256':hashlib.sha256(out.read_bytes()).hexdigest()},indent=2))
