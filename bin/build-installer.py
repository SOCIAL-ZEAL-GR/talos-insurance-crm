#!/usr/bin/env python3
"""Build a complete clean-install distribution; never copies installed state."""
from pathlib import Path
import hashlib
import json
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
DEST = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else ROOT.parent / 'TALOS_STAGING_FULL_1.1.0-preview.2.zip'
FOLDERS = {'app', 'public', 'bin', 'docs', 'tests', 'vendor', 'templates', 'database'}
ROOT_FILES = {'.htaccess', 'README.md', 'README.el.md', 'UPGRADE.el.md', 'RELEASE.json', 'START_HERE.el.txt'}
CONFIG_FILES = {'config/.htaccess', 'config/installation.example.json'}
payload = {}
for path in sorted(ROOT.rglob('*')):
    if not path.is_file():
        continue
    rel = path.relative_to(ROOT)
    name = rel.as_posix()
    if rel.parts[0] not in FOLDERS and name not in ROOT_FILES | CONFIG_FILES:
        continue
    if any(part in {'.git', '__pycache__', 'node_modules'} for part in rel.parts):
        continue
    if path.name.endswith(('.token', '.lock', '.mutex', '.tmp', '.zip', '.log', '.pyc')):
        continue
    payload[name] = path.read_bytes()

payload['storage/.htaccess'] = b'Require all denied\n'
for required in ['app/Installer.php', 'public/install.php', 'database/migrations/001_initial.sql', 'config/.htaccess', 'storage/.htaccess', 'public/assets/assistant/talos-paperclip-3d.png']:
    assert required in payload, 'Missing fresh-install dependency: ' + required
assert not any(name in payload for name in ['config/local.php', 'config/bridge.php', 'config/setup.token'])
assert all(not name.startswith('storage/') or name == 'storage/.htaccess' for name in payload)
manifest = ''.join(hashlib.sha256(data).hexdigest() + '  ' + name + '\n' for name, data in sorted(payload.items()))
payload['MANIFEST.sha256'] = manifest.encode()
DEST.parent.mkdir(parents=True, exist_ok=True)
with zipfile.ZipFile(DEST, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
    for name, data in sorted(payload.items()):
        info = zipfile.ZipInfo(name, date_time=(2026, 11, 1, 0, 0, 0))
        info.compress_type = zipfile.ZIP_DEFLATED
        info.external_attr = 0o100644 << 16
        archive.writestr(info, data)
with zipfile.ZipFile(DEST) as archive:
    assert archive.testzip() is None
    for line in archive.read('MANIFEST.sha256').decode().splitlines():
        digest, name = line.split('  ', 1)
        assert hashlib.sha256(archive.read(name)).hexdigest() == digest
print(json.dumps({'archive': str(DEST), 'files': len(payload), 'bytes': DEST.stat().st_size, 'sha256': hashlib.sha256(DEST.read_bytes()).hexdigest()}, indent=2))
