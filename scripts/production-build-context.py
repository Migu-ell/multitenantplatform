#!/usr/bin/env python3
"""Stream an allowlisted production context without traversing private storage.

Use: python3 scripts/production-build-context.py | docker build -f Dockerfile.production ... -
"""
from pathlib import Path
import argparse
import fnmatch
import sys
import tarfile

root = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser()
parser.add_argument('--dockerfile', type=Path, help='Use a verification Dockerfile as Dockerfile.production in the stream.')
args = parser.parse_args()
directories = ['app', 'bootstrap', 'config', 'database', 'docker', 'public', 'resources', 'routes', 'scripts']
files = ['artisan', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
         'vite.config.js', 'postcss.config.js', 'tailwind.config.js', 'Dockerfile.production', '.dockerignore']
files += ['docs/legal/terms-of-service.md', 'docs/legal/privacy-policy.md',
          'compose.production.yaml', 'compose.pilot.yaml', 'compose.forecasting.yaml',
          'compose.staging.yaml']
blocked = {'secrets', 'certs', 'backups', 'private-backups', 'node_modules', 'vendor', '__pycache__', '.git'}
patterns = ['*.env', '.env*', '*.key', '*.pem', '*.p12', '*.pfx', '*.sqlite', '*.sqlite-*',
            '*.sql', '*.dump', '*.sql.gz', '*.tar.gz', 'auth.json', '.npmrc', '.netrc']

def permitted(path):
    relative = path.relative_to(root)
    return not path.is_symlink() and not any(part in blocked for part in relative.parts) \
        and not any(fnmatch.fnmatch(path.name, pattern) for pattern in patterns) \
        and not str(relative).startswith(('public/build/', 'bootstrap/cache/'))

with tarfile.open(fileobj=sys.stdout.buffer, mode='w|gz') as archive:
    for name in files:
        path = args.dockerfile if name == 'Dockerfile.production' and args.dockerfile else root / name
        if path.is_file():
            archive.add(path, arcname=name, recursive=False)
    for name in directories:
        for path in sorted((root / name).rglob('*')):
            if path.is_file() and permitted(path):
                archive.add(path, arcname=str(path.relative_to(root)), recursive=False)
