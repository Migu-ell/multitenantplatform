#!/usr/bin/env python3
"""Validate the clean-host recovery topology without loading source secrets."""
import json
import os
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[2]
env = dict(os.environ, BACKUP_ENV_FILE='/dev/null')
env.pop('APP_DOMAIN', None)
result = subprocess.run(['docker', 'compose', '--env-file', '/dev/null', '-f', 'compose.recovery.yaml',
    '--profile', 'recovery-drill', 'config', '--format', 'json'],
    cwd=root, env=env, text=True, capture_output=True, timeout=30)
if result.returncode:
    raise SystemExit('Standalone recovery Compose validation failed.')
profile = json.loads(result.stdout)
services = profile['services']
assert set(services) == {'recovery-mysql', 'recovery-drill', 'recovery-tenant-drill'}
expected = {'recovery_mysql_root_password', 'restic_password', 'spaces_access_key_id', 'spaces_secret_access_key'}
assert set(profile['secrets']) == expected
for name, service in services.items():
    assert not service.get('ports')
    if name == 'recovery-mysql':
        continue
    assert service['environment']['RECOVERY_METADATA_MODE'] == 'independent'
    assert service['environment']['MYSQL_HOST'] == 'recovery-mysql'
    assert 'BACKUP_METADATA_PASSWORD_FILE' not in service['environment']
    assert 'MYSQL_METADATA_HOST' not in service['environment']
    assert {secret['source'] for secret in service['secrets']} == expected
    assert service['tmpfs'] == ['/tmp:size=128m,mode=1777']
print(json.dumps({'standalone_recovery_structure': 'passed', 'source_database_required': False,
    'source_metadata_secret_required': False, 'services': sorted(services)}))
