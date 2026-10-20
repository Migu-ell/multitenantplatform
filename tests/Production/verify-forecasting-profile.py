#!/usr/bin/env python3
"""Check the private ML override without reading deployment secrets."""
import json
import os
from pathlib import Path
import re
import subprocess

root = Path(__file__).resolve().parents[2]
env = os.environ.copy()
for name in re.findall(r'\$\{([A-Z_]*ENV_FILE):', (root / 'compose.production.yaml').read_text()):
    env[name] = '/dev/null'
env['APP_DOMAIN'] = 'forecast-profile.invalid'
result = subprocess.run(['docker', 'compose', '--env-file', '/dev/null',
    '-f', 'compose.production.yaml', '-f', 'compose.pilot.yaml', '-f', 'compose.forecasting.yaml',
    '--profile', '*', 'config', '--format', 'json'], cwd=root, env=env,
    text=True, capture_output=True, timeout=60)
if result.returncode:
    raise SystemExit('Compose validation failed; inspect required paths locally.')
services = json.loads(result.stdout)['services']
defaults = {name: value for name, value in services.items() if not value.get('profiles')}
assert set(defaults) == {'mysql', 'redis', 'php', 'web', 'worker', 'central-provisioning-worker', 'scheduler', 'ml'}
assert sum(int(value['mem_limit']) for value in defaults.values()) == 1696 * 1024 * 1024
assert int(services['ml']['mem_limit']) == 256 * 1024 * 1024
assert not services['ml'].get('ports') and services['ml']['networks'] == {'backend': None}
assert services['ml']['read_only'] and services['ml']['cpus'] == 0.7
assert all(not key.startswith(('DB_', 'MYSQL_', 'CENTRAL_DB_', 'APP_KEY')) for key in services['ml']['environment'])
assert '--queue=tenant,default,forecasts' in services['worker']['command']
for name in ['php', 'worker', 'scheduler']:
    assert services[name]['environment']['ML_FORECASTING_ENABLED'] == 'true'
    assert services[name]['environment']['ML_FORECASTING_KEY_FILE'] == '/run/secrets/ml_forecasting_key'
    assert any(item['source'] == 'ml_forecasting_key' for item in services[name]['secrets'])
assert all(name == 'web' or not service.get('ports') for name, service in defaults.items())
print(json.dumps({'structural_check': 'passed', 'default_services': sorted(defaults),
    'container_ceiling_mib': 1696, 'nominal_2gib_remainder_mib': 352,
    'capacity_acceptance': 'UNVERIFIED'}))
