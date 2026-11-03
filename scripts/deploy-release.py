#!/usr/bin/env python3
"""Deliberately deploy a locally tested, digest-pinned code-only release.

Install as /usr/local/sbin/mtp-deploy and run as root on the production VM.
The default action changes only APP_IMAGE and NGINX_IMAGE in the existing
/etc/saas/deployment.env. Database, Redis, secrets and Compose files stay put.
"""

import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import stat
import subprocess
import sys
import tempfile
import time


ENV_FILE = Path('/etc/saas/deployment.env')
HISTORY_DIR = Path('/etc/saas/releases')
SERVICES = ('php', 'worker', 'central-provisioning-worker', 'scheduler', 'web')
PHP_SERVICES = SERVICES[:-1]
EXPECTED_COMPOSE = 'compose.production.yaml:compose.pilot.yaml:compose.forecasting.yaml'
IMAGE_ID = re.compile(r'sha256:[a-f0-9]{64}\Z')
RELEASE_ID = re.compile(r'[a-z0-9][a-z0-9-]{0,79}\Z')
HEX = re.compile(r'[a-f0-9]{64}\Z')
REF = {
    kind: re.compile(rf'ghcr\.io/migu-ell/saas-capstone/{kind}@sha256:[a-f0-9]{{64}}\Z')
    for kind in ('app', 'web')
}
DEPLOYMENT_FILE_PREFIXES = ('compose.', 'docker/production/')
REQUIRED_DEPLOYMENT_FILES = {
    'compose.production.yaml', 'compose.pilot.yaml', 'compose.forecasting.yaml',
    'docker/production/mysql/conf.d/production.cnf',
    'docker/production/mysql/init/10-bootstrap-accounts.sh',
    'docker/production/mysql/reconcile-grants.sh',
    'docker/production/redis.conf',
    'docker/production/redis-entrypoint.sh',
    'docker/production/redis-healthcheck.sh',
    'docker/production/pilot/mysql.cnf',
    'docker/production/pilot/redis.conf',
    'docker/production/pilot/php-fpm.conf',
    'docker/production/pilot/php.ini',
    'docker/production/pilot/provisioning.ini',
    'docker/production/pilot/scheduler.ini',
}
REQUIRED_STAGING_CHECKS = {
    'central_migration', 'grant_reconciliation', 'eight_services_healthy',
    'browser_first_tenant_active_restricted_worker',
    'late_failed_retry_rotates_credential',
}


class DeploymentError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise DeploymentError(message)


def regular_private_file(path):
    path = Path(path)
    require(path.is_absolute(), 'Expected an absolute private file path.')
    require(not path.is_symlink(), f'Refusing symlink: {path}')
    info = path.stat()
    require(stat.S_ISREG(info.st_mode), f'Expected a regular file: {path}')
    require(info.st_uid == 0 and info.st_mode & 0o077 == 0,
            f'File must be root-owned and private: {path}')


def parse_env(content):
    values = {}
    for line in content.splitlines():
        if not line or line.startswith('#'):
            continue
        require('=' in line, 'Malformed deployment environment line.')
        key, value = line.split('=', 1)
        require(re.fullmatch(r'[A-Z][A-Z0-9_]*', key) and key not in values,
                'Invalid or duplicate deployment environment key.')
        require(not any(ch in value for ch in ('\x00', '\r', '\n')),
                'Invalid deployment environment value.')
        values[key] = value
    return values


def replace_env(content, updates):
    lines = content.splitlines()
    found = set()
    for index, line in enumerate(lines):
        if line.startswith('#') or '=' not in line:
            continue
        key = line.split('=', 1)[0]
        if key in updates:
            lines[index] = key + '=' + updates[key]
            found.add(key)
    require(found == set(updates), 'Installed deployment environment lacks image keys.')
    return '\n'.join(lines) + '\n'


def atomic_private_write(path, content):
    fd, tmp = tempfile.mkstemp(prefix='.mtp-release-', dir=path.parent)
    try:
        os.fchmod(fd, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as stream:
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(tmp, path)
        directory = os.open(path.parent, os.O_DIRECTORY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    finally:
        if os.path.exists(tmp):
            os.unlink(tmp)


def validate_manifest(data):
    require(isinstance(data, dict), 'Release manifest must be an object.')
    require(data.get('format') == 1, 'Unsupported release manifest format.')
    release_id = data.get('release_id')
    require(isinstance(release_id, str) and RELEASE_ID.fullmatch(release_id), 'Invalid release ID.')
    staging = data.get('staging', {})
    require(isinstance(staging, dict), 'Invalid staging results.')
    require(staging.get('format') == 1 and staging.get('release_id') == release_id
            and staging.get('status') == 'passed', 'Release has not passed matching staging.')
    checks = staging.get('checks')
    require(isinstance(checks, list) and len(checks) == len(REQUIRED_STAGING_CHECKS)
            and set(checks) == REQUIRED_STAGING_CHECKS,
            'Staging did not complete every required production smoke check.')
    staged_ids = staging.get('image_ids', {})
    require(isinstance(staged_ids, dict), 'Invalid staging image IDs.')
    for kind in ('app', 'web', 'ml'):
        require(isinstance(staged_ids.get(kind), str) and IMAGE_ID.fullmatch(staged_ids[kind]),
                f'Missing tested {kind} image ID.')
    publication = data.get('publication', {})
    require(isinstance(publication, dict), 'Invalid publication results.')
    published = publication.get('images', {})
    require(isinstance(published, dict), 'Invalid published images.')
    for kind in ('app', 'web'):
        item = published.get(kind, {})
        require(isinstance(item, dict), f'Invalid published {kind} image.')
        require(isinstance(item.get('ref'), str) and REF[kind].fullmatch(item['ref']),
                f'Expected private GHCR digest reference for {kind}.')
        require(item.get('image_id') == staged_ids[kind],
                f'Published {kind} image differs from staging.')
    source = data.get('source', {})
    require(isinstance(source, dict), 'Invalid source evidence.')
    require(isinstance(source.get('context_sha256'), str) and HEX.fullmatch(source['context_sha256']),
            'Release lacks a valid frozen build context fingerprint.')
    require(staging.get('source_context_sha256') == source['context_sha256'],
            'Staging results belong to another source context.')
    require(isinstance(source.get('migration_sha256'), str) and HEX.fullmatch(source['migration_sha256']),
            'Release lacks a valid migration fingerprint.')
    require(source.get('schema_change') == 'none',
            'This deployer supports reviewed code-only releases; schema changes need a separate plan.')
    deployment_files = source.get('deployment_files')
    require(isinstance(deployment_files, dict) and deployment_files,
            'Release lacks installed configuration fingerprints.')
    require(set(deployment_files) == REQUIRED_DEPLOYMENT_FILES,
            'Release configuration fingerprint list is incomplete or unexpected.')
    for name, digest in deployment_files.items():
        require(isinstance(name, str) and not name.startswith('/') and '..' not in Path(name).parts
                and name.startswith(DEPLOYMENT_FILE_PREFIXES) and isinstance(digest, str)
                and HEX.fullmatch(digest), 'Invalid deployment file fingerprint.')
    return data


def verify_deployment_files(app_dir, fingerprints):
    for name, expected in fingerprints.items():
        path = app_dir / name
        require(not path.is_symlink() and path.is_file(), f'Missing installed configuration: {name}')
        actual = hashlib.sha256(path.read_bytes()).hexdigest()
        require(actual == expected, f'Installed configuration differs: {name}')


def run(args, *, cwd=None, env=None):
    result = subprocess.run(args, cwd=cwd, env=env, text=True,
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    require(result.returncode == 0, f'Command failed: {args[0]} {args[1] if len(args) > 1 else ""}.')
    return result.stdout.strip()


def docker_env(values):
    # Do not inherit a caller's Docker context, profile, Compose project or env-file.
    return {'PATH': '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME': '/root', 'DOCKER_CONFIG': '/root/.docker', **values}


def image_id(reference, cwd, env):
    return run(['docker', 'image', 'inspect', '--format', '{{.Id}}', reference], cwd=cwd, env=env)


def image_php_version(reference, cwd, env):
    return run(['docker', 'run', '--rm', '--network', 'none', '--read-only',
                '--entrypoint', 'php', reference, '-r', 'echo PHP_VERSION;'], cwd=cwd, env=env)


def image_migration_hash(reference, cwd, env):
    # Execute only the image's shell in an ephemeral, read-only, networkless
    # container. No Laravel entrypoint, credentials or production mounts.
    listing = run(['docker', 'run', '--rm', '--network', 'none', '--read-only',
                   '--entrypoint', '/bin/sh', reference, '-ec',
                   "cd /var/www/html && find database/migrations -type f -name '*.php' -exec sha256sum {} +"],
                  cwd=cwd, env=env)
    catalog = {}
    for line in listing.splitlines():
        match = re.fullmatch(r'([a-f0-9]{64})  (database/migrations/[^\r\n]+\.php)', line)
        require(match is not None and match[2] not in catalog, 'Malformed migration list in app image.')
        catalog[match[2]] = match[1]
    require(catalog, 'App image has no migrations.')
    encoded = json.dumps(catalog, sort_keys=True, separators=(',', ':')).encode('utf-8')
    return hashlib.sha256(encoded).hexdigest()


def compose(args, cwd, env):
    return run(['docker', 'compose', *args], cwd=cwd, env=env)


def service_image_id(service, cwd, env):
    container = compose(['ps', '-q', service], cwd, env)
    require(container and '\n' not in container, f'{service} is not a single running container.')
    return run(['docker', 'inspect', '--format', '{{.Image}}', container], cwd=cwd, env=env)


def running_provisioning_attempts(cwd, env):
    # The current web account may read central attempt state; use its existing
    # file secrets through the image entrypoint, without passwords in argv.
    code = ('require "vendor/autoload.php"; '
            '$app=require "bootstrap/app.php"; '
            '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
            'echo Illuminate\\Support\\Facades\\DB::connection("central")'
            '->table("tenant_provisioning_attempts")->where("state","running")->count();')
    count = compose(['exec', '-T', 'php', '/usr/local/bin/saas-entrypoint',
                     'php', '-r', code], cwd, env)
    require(re.fullmatch(r'[0-9]+', count), 'Could not verify active provisioning attempt count.')
    return int(count)


def wait_for_provisioning_idle(cwd, env, timeout=930):
    deadline = time.monotonic() + timeout
    while True:
        if running_provisioning_attempts(cwd, env) == 0:
            return
        require(time.monotonic() < deadline,
                'A provisioning attempt remained active; release did not interrupt it.')
        time.sleep(10)


def read_installed():
    require(os.geteuid() == 0, 'Run this deployer as root.')
    regular_private_file(ENV_FILE)
    original = ENV_FILE.read_text(encoding='utf-8')
    values = parse_env(original)
    require(values.get('SAAS_APP_PATH') == '/srv/saas/app', 'Unexpected installed application path.')
    require(values.get('COMPOSE_PROJECT_NAME') == 'mtp-pilot', 'Unexpected production Compose project.')
    require(values.get('COMPOSE_FILE') == EXPECTED_COMPOSE, 'Unexpected production Compose files.')
    require(values.get('APP_DOMAIN') == 'multitenantplatform.app', 'Unexpected production domain.')
    app_dir = Path(values['SAAS_APP_PATH'])
    require(app_dir.is_dir() and not app_dir.is_symlink(), 'Installed application directory is missing.')
    require(values.get('APP_IMAGE') and values.get('NGINX_IMAGE') and values.get('ML_IMAGE'),
            'Installed deployment environment lacks current image references.')
    return original, values, app_dir


def verify_expected_baseline(values, app_dir, expected_app_ref, expected_app_image_id):
    if expected_app_ref is None:
        return
    require(values['APP_IMAGE'] == expected_app_ref,
            'Configured app image differs from the expected deployment baseline.')
    require(image_id(values['APP_IMAGE'], app_dir, docker_env(values)) == expected_app_image_id,
            'Current app image ID differs from the expected deployment baseline.')


def preflight(manifest, values, app_dir, *, require_running=True,
              expected_app_ref=None, expected_app_image_id=None):
    verify_expected_baseline(values, app_dir, expected_app_ref, expected_app_image_id)
    verify_deployment_files(app_dir, manifest['source']['deployment_files'])
    env = docker_env(values)
    compose(['config', '--quiet'], app_dir, env)
    require(image_migration_hash(values['APP_IMAGE'], app_dir, env) == manifest['source']['migration_sha256'],
            'Candidate migrations differ from the currently deployed app image.')
    require(image_id(values['ML_IMAGE'], app_dir, env) == manifest['staging']['image_ids']['ml'],
            'The installed ML image differs from the staging-tested ML image.')
    if require_running:
        for service in PHP_SERVICES:
            require(service_image_id(service, app_dir, env) == image_id(values['APP_IMAGE'], app_dir, env),
                    f'{service} is not running the configured app image.')
        require(service_image_id('web', app_dir, env) == image_id(values['NGINX_IMAGE'], app_dir, env),
                'web is not running the configured web image.')
        require(service_image_id('ml', app_dir, env) == manifest['staging']['image_ids']['ml'],
                'ML container differs from staging-tested image.')
    return env


def deploy(manifest, original, values, app_dir, *, check=False,
           expected_app_ref=None, expected_app_image_id=None, expected_php_version=None):
    env = preflight(manifest, values, app_dir, expected_app_ref=expected_app_ref,
                    expected_app_image_id=expected_app_image_id)
    target = {kind: manifest['publication']['images'][kind]['ref'] for kind in ('app', 'web')}
    if check:
        print(f"Preflight passed for {manifest['release_id']}; no images pulled or services changed.")
        return
    for kind in ('app', 'web'):
        run(['docker', 'pull', target[kind]], cwd=app_dir, env=env)
        require(image_id(target[kind], app_dir, env) == manifest['staging']['image_ids'][kind],
                f'Pulled {kind} image differs from staging-tested image.')
    require(image_migration_hash(target['app'], app_dir, env) == manifest['source']['migration_sha256'],
            'Published app image migration fingerprint differs from the tested source.')
    if expected_php_version is not None:
        require(image_php_version(target['app'], app_dir, env) == expected_php_version,
                'Published app image PHP version differs from the expected runtime.')
    # Recheck after network operations; another operator may have changed the VM.
    require(ENV_FILE.read_text(encoding='utf-8') == original,
            'Deployment environment changed during preflight.')
    preflight(manifest, values, app_dir, expected_app_ref=expected_app_ref,
              expected_app_image_id=expected_app_image_id)
    HISTORY_DIR.mkdir(mode=0o700, parents=True, exist_ok=True)
    require(not HISTORY_DIR.is_symlink(), 'Refusing symlink release history directory.')
    os.chmod(HISTORY_DIR, 0o700)
    lock_fd = os.open(HISTORY_DIR / 'deploy.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    try:
        fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        os.close(lock_fd)
        raise DeploymentError('Another production deployment is running.')
    try:
        # Recheck after acquiring the single-deployer lock.
        require(ENV_FILE.read_text(encoding='utf-8') == original,
                'Deployment environment changed while acquiring the deployment lock.')
        verify_expected_baseline(values, app_dir, expected_app_ref, expected_app_image_id)
        release_id = manifest['release_id']
        record = HISTORY_DIR / (release_id + '.json')
        backup = HISTORY_DIR / (release_id + '.deployment.env')
        require(not record.exists() and not backup.exists(), 'Release ID was already deployed or attempted.')
        atomic_private_write(backup, original)
        previous = {kind: values['APP_IMAGE' if kind == 'app' else 'NGINX_IMAGE'] for kind in ('app', 'web')}
        updated = replace_env(original, {'APP_IMAGE': target['app'], 'NGINX_IMAGE': target['web']})
        touched = False
        changed = False
        previous_sigterm = signal.getsignal(signal.SIGTERM)

        def interrupt_deployment(_signum, _frame):
            raise KeyboardInterrupt('Deployment interrupted by SIGTERM.')

        signal.signal(signal.SIGTERM, interrupt_deployment)
        try:
            # Let active tenant work finish before the worker is stopped.
            wait_for_provisioning_idle(app_dir, env)
            touched = True
            compose(['stop', '-t', '930', 'central-provisioning-worker'], app_dir, env)
            compose(['stop', '-t', '120', 'worker'], app_dir, env)
            require(running_provisioning_attempts(app_dir, env) == 0,
                    'Provisioning began during quiescence; original workers will be restarted.')
            # A failed directory fsync can occur after os.replace has changed
            # the installed file, so restoration must already be armed.
            changed = True
            atomic_private_write(ENV_FILE, updated)
            new_values = parse_env(updated)
            new_env = docker_env(new_values)
            compose(['up', '-d', '--no-deps', '--no-build', '--pull', 'never', '--wait',
                     '--wait-timeout', '180', *SERVICES], app_dir, new_env)
            for service in PHP_SERVICES:
                require(service_image_id(service, app_dir, new_env) == manifest['staging']['image_ids']['app'],
                        f'{service} did not start with the staged app image.')
            require(service_image_id('web', app_dir, new_env) == manifest['staging']['image_ids']['web'],
                    'web did not start with the staged web image.')
            if expected_php_version is not None:
                require(compose(['exec', '-T', 'php', 'php', '-r', 'echo PHP_VERSION;'],
                                app_dir, new_env) == expected_php_version,
                        'Running PHP service version differs from the expected runtime.')
            atomic_private_write(record, json.dumps({
                'format': 1, 'release_id': release_id, 'state': 'deployed',
                'current': target, 'previous': previous,
                'image_ids': manifest['staging']['image_ids'],
                'schema_change': 'none',
            }, sort_keys=True, indent=2) + '\n')
            print(f'Release {release_id} deployed; private rollback record: {record}.')
        except (Exception, KeyboardInterrupt):
            if changed:
                atomic_private_write(ENV_FILE, original)
            if touched:
                try:
                    compose(['up', '-d', '--no-deps', '--no-build', '--pull', 'never', '--wait',
                             '--wait-timeout', '180', *SERVICES], app_dir, env)
                except DeploymentError:
                    raise DeploymentError('Deployment failed and automatic service restoration also failed; inspect VM locally.')
            raise
        finally:
            signal.signal(signal.SIGTERM, previous_sigterm)
    finally:
        os.close(lock_fd)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('manifest', type=Path, help='Reviewed, published release manifest JSON')
    parser.add_argument('--check', action='store_true', help='Read-only VM preflight')
    parser.add_argument('--expected-app-ref', help='Require this exact current app digest reference')
    parser.add_argument('--expected-app-image-id', help='Require this exact current app image ID')
    parser.add_argument('--expected-php-version', help='Require this candidate and running PHP version')
    args = parser.parse_args(argv)
    try:
        require((args.expected_app_ref is None) == (args.expected_app_image_id is None),
                'Expected baseline app reference and image ID must be supplied together.')
        if args.expected_app_ref is not None:
            require(bool(REF['app'].fullmatch(args.expected_app_ref))
                    and bool(IMAGE_ID.fullmatch(args.expected_app_image_id)),
                    'Invalid expected baseline app identity.')
        if args.expected_php_version is not None:
            require(bool(re.fullmatch(r'8\.4\.[0-9]{1,3}', args.expected_php_version)),
                    'Invalid expected PHP version.')
        original, values, app_dir = read_installed()
        path = args.manifest.absolute()
        require(not path.is_symlink() and path.is_file(), 'Missing regular release manifest.')
        manifest = validate_manifest(json.loads(path.read_text(encoding='utf-8')))
        deploy(manifest, original, values, app_dir, check=args.check,
               expected_app_ref=args.expected_app_ref,
               expected_app_image_id=args.expected_app_image_id,
               expected_php_version=args.expected_php_version)
    except (DeploymentError, OSError, ValueError, KeyError, json.JSONDecodeError, KeyboardInterrupt) as error:
        print(f'Deployment refused: {error}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
