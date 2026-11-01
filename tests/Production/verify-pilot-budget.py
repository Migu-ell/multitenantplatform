#!/usr/bin/env python3
"""Validate the merged profile and optionally observe running containers, read-only.

Never starts/stops/resizes a container or prints Compose secret/environment data.
Observations are not acceptance of the target host or an authenticated workload.
"""
import argparse
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
import statistics
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
MIB = 1024 * 1024
EXPECTED = {'mysql': 512, 'redis': 144, 'php': 288, 'web': 48,
            'worker': 144, 'central-provisioning-worker': 176, 'scheduler': 128}
LIMITS = {'ML_FORECASTING_ENABLED': 'false', 'INVENTORY_IMPORT_MAX_FILE_BYTES': '2097152',
          'INVENTORY_IMPORT_MAX_ROWS': '500', 'INVENTORY_IMPORT_XLSX_MAX_UNCOMPRESSED_BYTES': '8388608',
          'INVENTORY_IMPORT_QUEUE_THRESHOLD_ROWS': '100'}


def command(args):
    result = subprocess.run(args, cwd=ROOT, text=True, capture_output=True, timeout=60)
    if result.returncode:
        raise RuntimeError(f'{args[0]} command failed (exit {result.returncode}); inspect configuration locally')
    return result.stdout


def profile():
    env = os.environ.copy()
    base = (ROOT / 'compose.production.yaml').read_text()
    for name in re.findall(r'\$\{([A-Z_]*ENV_FILE):', base):
        env[name] = '/dev/null'
    env['APP_DOMAIN'] = 'pilot-budget.invalid'
    # Do not load the calling project's .env when validating static structure.
    result = subprocess.run(['docker', 'compose', '--env-file', '/dev/null',
        '-f', 'compose.production.yaml', '-f', 'compose.pilot.yaml', '--profile', '*', 'config', '--format', 'json'],
        cwd=ROOT, env=env, text=True, capture_output=True, timeout=60)
    if result.returncode:
        raise RuntimeError('Merged Compose validation failed; inspect required local config paths')
    services = json.loads(result.stdout)['services']
    defaults = {name for name, value in services.items() if not value.get('profiles')}
    assert defaults == set(EXPECTED), f'Unexpected default services: {sorted(defaults)}'
    for name, ceiling in EXPECTED.items():
        assert int(services[name]['mem_limit']) == ceiling * MIB, name
        assert name == 'web' or not services[name].get('ports'), f'{name} exposes a port'
    mounts = {
        'mysql': {'/etc/mysql/conf.d/zz-pilot.cnf': 'mysql.cnf'},
        'redis': {'/usr/local/etc/redis/redis.production.conf': 'redis.conf'},
        'php': {'/usr/local/etc/php-fpm.d/zz-production.conf': 'php-fpm.conf',
                '/usr/local/etc/php/conf.d/zz-pilot.ini': 'php.ini'},
        'worker': {'/usr/local/etc/php/conf.d/zz-pilot.ini': 'php.ini'},
        'central-provisioning-worker': {'/usr/local/etc/php/conf.d/zz-pilot.ini': 'provisioning.ini'},
        'scheduler': {'/usr/local/etc/php/conf.d/zz-pilot.ini': 'scheduler.ini'},
    }
    for name, targets in mounts.items():
        volumes = {volume['target']: volume for volume in services[name]['volumes']}
        for target, filename in targets.items():
            volume = volumes.get(target, {})
            expected_source = ROOT / 'docker/production/pilot' / filename
            assert volume.get('type') == 'bind' and volume.get('read_only'), f'{name}: {target}'
            assert Path(volume.get('source', '')).resolve() == expected_source, f'{name}: {filename}'
    for name in ['php', 'worker', 'central-provisioning-worker', 'scheduler',
                 'central-migrator', 'tenant-migrator']:
        env_config = services[name]['environment']
        assert all(env_config.get(key) == value for key, value in LIMITS.items()), name
        assert env_config['SAAS_VERIFY_GRANTS'] == 'true', name
    assert 'legacy-cutover' not in services
    assert '--queue=tenant,default' in services['worker']['command']
    assert '--queue=provisioning' in services['central-provisioning-worker']['command']
    assert services['scheduler']['command'] == ['php', 'artisan', 'schedule:work']
    assert '--timeout=900' in services['central-provisioning-worker']['command']
    assert 'pm = ondemand' in (ROOT / 'docker/production/pilot/php-fpm.conf').read_text()
    assert 'pm.max_children = 2' in (ROOT / 'docker/production/pilot/php-fpm.conf').read_text()
    mysql = (ROOT / 'docker/production/mysql/conf.d/production.cnf').read_text()
    mysql += '\n' + (ROOT / 'docker/production/pilot/mysql.cnf').read_text()
    mysql_values = dict(re.findall(r'^([a-z_]+)\s*=\s*(\S+)', mysql, re.M))
    assert mysql_values['sync_binlog'] == mysql_values['innodb_flush_log_at_trx_commit'] == '1'
    assert mysql_values['innodb_buffer_pool_size'] == '192M'
    assert mysql_values['max_connections'] == '20'
    redis = (ROOT / 'docker/production/pilot/redis.conf').read_text()
    assert 'maxmemory 48mb' in redis
    assert 'maxmemory-policy noeviction' in redis and 'appendonly yes' in redis
    assert 'appendfsync everysec' in redis
    for filename, memory in [('php.ini', '96M'), ('provisioning.ini', '128M'), ('scheduler.ini', '64M')]:
        ini = (ROOT / 'docker/production/pilot' / filename).read_text()
        assert f'memory_limit = {memory}' in ini and 'opcache.enable_cli = 0' in ini
    assert all(name in services for name in ['backup-full', 'binlog-archive', 'recovery-drill'])
    return {'structural_check': 'passed', 'default_services': EXPECTED,
            'total_container_ceiling_mib': sum(EXPECTED.values()),
            'nominal_2gib_host_remainder_mib': 2048 - sum(EXPECTED.values()),
            'capacity_acceptance': 'UNVERIFIED',
            'limits': LIMITS}


def container_state(identifier):
    data = json.loads(command(['docker', 'inspect', identifier]))[0]
    labels = data['Config'].get('Labels') or {}
    host = data['HostConfig']
    state = data['State']
    snapshot = {'service': labels.get('com.docker.compose.service'),
        'memory_limit_bytes': host['Memory'], 'nano_cpus': host['NanoCpus'],
        'running': state['Running'], 'oom_killed': state['OOMKilled'],
        'restarts': data['RestartCount'], 'health': state.get('Health', {}).get('Status')}
    snapshot['cgroup'] = {}
    for filename in ['memory.current', 'memory.peak', 'memory.stat', 'memory.events', 'cpu.stat']:
        try:
            raw = command(['docker', 'exec', identifier, 'cat', f'/sys/fs/cgroup/{filename}'])
            snapshot['cgroup'][filename] = (int(raw.strip()) if filename in ['memory.current', 'memory.peak']
                else {row.split()[0]: int(row.split()[1]) for row in raw.splitlines()})
        except RuntimeError:
            snapshot['cgroup'][filename] = None
    return snapshot


def observe(args):
    assert re.fullmatch(r'[a-z0-9][a-z0-9_-]*', args.project), 'Invalid project name'
    identifiers = command(['docker', 'ps', '--filter', f'label=com.docker.compose.project={args.project}',
                           '--format', '{{.ID}}']).splitlines()
    if not identifiers:
        raise RuntimeError('No running containers for the selected project')
    info = json.loads(command(['docker', 'info', '--format', '{{json .}}']))
    samples = []
    for index in range(args.samples):
        samples.append([container_state(identifier) for identifier in identifiers])
        if index + 1 < args.samples:
            time.sleep(args.interval)
    services = {row['service'] for row in samples[-1]}
    capped = all(row['memory_limit_bytes'] == EXPECTED.get(row['service'], -1) * MIB for row in samples[-1])
    target_host = info['NCPU'] == 1 and 1800 * MIB <= info['MemTotal'] <= 2200 * MIB
    result = {'project': args.project, 'docker_host_cpus': info['NCPU'],
        'docker_host_memory_mib': round(info['MemTotal'] / MIB, 1),
        'default_profile_services_match': services == set(EXPECTED),
        'memory_caps_match': capped, 'target_host_shape_match': target_host,
        'samples': samples, 'capacity_acceptance': 'UNVERIFIED',
        'reason': 'Short observations do not cover authenticated checkout, outage replay, imports, backups or a 24-hour representative trial.'}
    if args.url:
        parsed = urllib.parse.urlsplit(args.url)
        if parsed.scheme not in ['http', 'https'] or parsed.username or parsed.password or parsed.query or parsed.fragment:
            raise ValueError('Use a plain public health/login URL with no credentials or query')
        timings = []
        statuses = []
        for _ in range(5):
            start = time.monotonic()
            try:
                with urllib.request.urlopen(args.url, timeout=15) as response:
                    statuses.append(response.status)
                    response.read(1024)
            except urllib.error.HTTPError as error:
                statuses.append(error.code)
            except (urllib.error.URLError, TimeoutError):
                statuses.append('connection-failed')
            timings.append(round((time.monotonic() - start) * 1000, 2))
        result['http_probe'] = {'requests': len(timings), 'statuses': statuses,
            'median_ms': statistics.median(timings), 'max_ms': max(timings),
            'scope': 'sequential public GET only; not checkout p95 evidence'}
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--project', help='Observe this already-running Compose project without modifying it')
    parser.add_argument('--samples', type=int, default=3)
    parser.add_argument('--interval', type=float, default=2)
    parser.add_argument('--url', help='Optional public health/login GET probe, no credentials')
    parser.add_argument('--output', required=True)
    args = parser.parse_args()
    if not 1 <= args.samples <= 10 or not 0 <= args.interval <= 5:
        parser.error('Use 1–10 samples and 0–5 seconds between samples')
    result = {'checked_at': datetime.now(timezone.utc).isoformat(), 'profile': profile()}
    if args.project:
        result['observation'] = observe(args)
    destination = Path(args.output)
    destination.parent.mkdir(parents=True, exist_ok=True)
    destination.write_text(json.dumps(result, indent=2) + '\n')
    print(json.dumps({'structural_check': 'passed', 'container_ceiling_mib': sum(EXPECTED.values()),
        'capacity_acceptance': 'UNVERIFIED', 'report': str(destination)}))


if __name__ == '__main__':
    main()
