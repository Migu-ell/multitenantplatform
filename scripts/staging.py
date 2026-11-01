#!/usr/bin/env python3
"""Exercise one frozen release in a disposable local production-profile stack."""

import argparse
import base64
from datetime import datetime, timezone
import hashlib
from http.cookiejar import CookieJar
from http.client import HTTPSConnection
from html import unescape
import ipaddress
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tarfile
import tempfile
import time
import ssl
from urllib.parse import urlencode, urlparse, urlsplit, urlunsplit
from urllib.request import HTTPRedirectHandler, HTTPCookieProcessor, HTTPSHandler, ProxyHandler, Request, build_opener


ROOT = Path(__file__).resolve().parents[1]
PORT = 18445
SUBNETS = ('10.249.83.0/24', '10.249.84.0/24', '172.30.83.0/24')
SECRET_NAMES = ('mysql_root_password redis_password central_web_password central_provisioning_password '
                'central_cutover_password legacy_copy_reader_password central_deployer_password '
                'grant_reconciler_password tenant_provisioner_password tenant_session_reaper_password '
                'tenant_migrator_password tenant_lifecycle_lock_password backup_reader_password '
                'binlog_archiver_password backup_metadata_password restic_password spaces_access_key_id '
                'spaces_secret_access_key recovery_mysql_root_password ml_forecasting_key').split()
ENV_TEMPLATES = ('provisioning', 'central-migration', 'tenant-migration', 'tenant-lifecycle-lock')


def fail(message):
    raise RuntimeError(message)


def command(args, *, data=None, timeout=180, quiet=False):
    # Compose shell variables override --env-file; never inherit production paths.
    environment = {key: os.environ[key] for key in ('PATH', 'HOME', 'LANG', 'LC_ALL')
                   if key in os.environ}
    result = subprocess.run(args, input=data, capture_output=True, timeout=timeout,
                            check=False, env=environment)
    if result.returncode:
        # Docker/PHP errors may include private configuration, SQL, or credentials.
        fail(f'{args[0]} operation failed (exit status {result.returncode}).')
    return result.stdout if quiet else result.stdout.decode('utf-8', 'replace').strip()


def inspect_image(ref, expected_id):
    actual = command(['docker', 'image', 'inspect', '--format', '{{.Id}}', ref])
    if actual != expected_id or not actual.startswith('sha256:'):
        fail(f'Local image identity mismatch for {ref}.')


def preflight():
    endpoint = command(['docker', 'context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'])
    if not endpoint.startswith('unix://'):
        fail('Laptop staging requires a local Unix Docker socket.')
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', PORT))
    ids = command(['docker', 'network', 'ls', '-q']).split()
    if ids:
        networks = json.loads(command(['docker', 'network', 'inspect', *ids]))
        requested = [ipaddress.ip_network(item) for item in SUBNETS]
        for network in networks:
            for item in network.get('IPAM', {}).get('Config', []) or []:
                subnet = item.get('Subnet')
                if subnet and any(ipaddress.ip_network(subnet).overlaps(want) for want in requested):
                    fail('A staging subnet overlaps an existing Docker network.')


def extract_context(archive, target):
    with tarfile.open(archive, 'r:gz') as source:
        for member in source:
            path = Path(member.name)
            if (path.is_absolute() or '..' in path.parts or not (member.isfile() or member.isdir())
                    or member.issym() or member.islnk()):
                fail('Frozen build context contains an unsafe path.')
            resolved = (target / path).resolve()
            if target.resolve() not in resolved.parents and resolved != target.resolve():
                fail('Frozen build context escapes staging state.')
        source.extractall(target, filter='data')


def verify_frozen_runner(archive):
    with tarfile.open(archive, 'r:gz') as source:
        try:
            member = source.getmember('scripts/staging.py')
            frozen = source.extractfile(member)
        except KeyError:
            fail('Frozen context lacks the staging runner.')
        if frozen is None or frozen.read() != Path(__file__).read_bytes():
            fail('Staging runner differs from the frozen release context.')


def make_state(release):
    state = Path(tempfile.mkdtemp(prefix='saas-staging-', dir='/tmp')).resolve()
    marker = secrets.token_hex(8)
    project = 'saas-staging-' + marker
    (state / 'owner.json').write_text(json.dumps({'project': project, 'release': str(release), 'marker': marker}))
    for name in ('secrets', 'storage/app/public', 'storage/logs', 'mysql', 'redis', 'backups/repository', 'context'):
        (state / name).mkdir(parents=True, exist_ok=True)
    return state, project


def prepare_secrets(state):
    for name in SECRET_NAMES:
        (state / 'secrets' / name).write_text(base64.b64encode(secrets.token_bytes(36)).decode())
    (state / 'secrets/app_key').write_text('base64:' + base64.b64encode(secrets.token_bytes(32)).decode())
    command(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2',
             '-subj', '/CN=staging.localhost', '-keyout', str(state / 'secrets/cloudflare_origin.key'),
             '-out', str(state / 'secrets/cloudflare_origin.crt'),
             '-addext', 'subjectAltName=DNS:staging.localhost,DNS:*.staging.localhost'])
    shutil.copyfile(state / 'secrets/cloudflare_origin.crt', state / 'staging-ca.crt')
    os.chmod(state / 'staging-ca.crt', 0o644)
    command(['docker', 'run', '--rm', '--volume', f'{state}:/state', 'alpine:3.22', 'sh', '-ec',
             'chown -R 999:2100 /state/secrets && chmod 0750 /state/secrets && chmod 0440 /state/secrets/*; '
             'chown -R 33:2200 /state/storage && chmod 0755 /state/storage; '
             'chmod 0770 /state/storage/app /state/storage/app/public /state/storage/logs; '
             'chown -R 999:1000 /state/redis'])


def write_configuration(state, project, images):
    runtime = '''APP_NAME="Synthetic Laptop Staging"
APP_ENV=production
APP_DEBUG=false
DB_CONNECTION=central
APP_URL=https://staging.localhost:18445
APP_CANONICAL_HOST=staging.localhost
CENTRAL_DOMAIN=staging.localhost
TENANCY_CENTRAL_DOMAINS=staging.localhost
TRUSTED_HOSTS=staging.localhost,.staging.localhost
TRUSTED_PROXIES=172.30.83.2
TRUSTED_PROXY_HEADERS=26
LOG_CHANNEL=stderr
LOG_LEVEL=warning
CENTRAL_DB_DRIVER=mysql
CENTRAL_DB_HOST=mysql
CENTRAL_DB_PORT=3306
CENTRAL_DB_DATABASE=central
CENTRAL_DB_USERNAME=central_web
DB_CONNECT_TIMEOUT=3
TENANCY_CENTRAL_CONNECTION=central
TENANCY_TEMPLATE_CONNECTION=tenant_template
TENANCY_DATABASE_PREFIX=tenant_
TENANT_RUNTIME_DB_DRIVER=mysql
TENANT_RUNTIME_DB_HOST=mysql
TENANT_RUNTIME_DB_PORT=3306
TENANT_RUNTIME_ACCOUNT_HOST=10.249.83.0/255.255.255.0
TENANT_RUNTIME_ACCOUNT_MIN_PREFIX_LENGTH=24
TENANT_RUNTIME_ACCOUNT_REQUIRE_SSL=false
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PORT=6379
REDIS_DB=0
REDIS_CACHE_DB=1
REDIS_QUEUE_CONNECTION=default
REDIS_QUEUE=default
REDIS_QUEUE_RETRY_AFTER=960
REDIS_CONNECT_TIMEOUT=2
REDIS_READ_TIMEOUT=2
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
LEGAL_REQUIRE_TERMS_ACCEPTANCE=true
MAIL_MAILER=array
'''
    (state / 'runtime.env').write_text(runtime + 'TENANT_CUTOVER_EVIDENCE_CURRENT_KEY_ID=staging-test\n'
                                       + 'TENANT_CUTOVER_EVIDENCE_CURRENT_KEY=' + secrets.token_hex(32) + '\n')
    for name in ENV_TEMPLATES:
        source = state / 'context/docker/production' / (name + '.env.example')
        if not source.is_file():
            fail(f'Frozen context lacks {name} environment template.')
        shutil.copyfile(source, state / (name + '.env'))
    (state / 'backup.env').write_text('MYSQL_HOST=mysql\nMYSQL_METADATA_HOST=mysql\nMYSQL_PORT=3306\n'
                                      'MYSQL_BACKUP_READER_USERNAME=backup_reader\n'
                                      'MYSQL_BINLOG_ARCHIVER_USERNAME=binlog_archiver\n'
                                      'MYSQL_BACKUP_METADATA_USERNAME=backup_metadata_writer\n'
                                      'MYSQL_LIFECYCLE_LOCK_USERNAME=lifecycle_lock\n'
                                      'BACKUP_WORK_ROOT=/work\nBACKUP_MIN_FREE_KB=1024\n'
                                      'BACKUP_GLOBAL_LOCK_TIMEOUT=15\nRESTIC_REPOSITORY=/work/repository\n')
    lines = [f'COMPOSE_PROJECT_NAME={project}', 'APP_DOMAIN=staging.localhost',
             f'APP_IMAGE={images["app"]["local_ref"]}', f'NGINX_IMAGE={images["web"]["local_ref"]}',
             f'ML_IMAGE={images["ml"]["local_ref"]}', 'SAAS_BACKEND_NETWORK_PREFIX=10.249.83',
             'SAAS_SECRET_GID=2100', 'SAAS_STORAGE_GID=2200',
             f'RECOVERY_MYSQL_VOLUME_NAME={project}-recovery-mysql',
             f'RECOVERY_DRILL_WORK_VOLUME_NAME={project}-recovery-work']
    for name in ('runtime', 'provisioning', 'central-migration', 'tenant-migration', 'tenant-lifecycle-lock', 'backup'):
        lines.append(name.upper().replace('-', '_') + '_ENV_FILE=' + str(state / (name + '.env')))
    for key, subpath in {'SAAS_STORAGE_PATH': 'storage', 'SAAS_MYSQL_PATH': 'mysql',
                         'SAAS_REDIS_PATH': 'redis', 'SAAS_BACKUP_PATH': 'backups'}.items():
        lines.append(key + '=' + str(state / subpath))
    for name in SECRET_NAMES + ['app_key']:
        lines.append(name.upper() + '_SECRET_FILE=' + str(state / 'secrets' / name))
    lines += ['CLOUDFLARE_ORIGIN_CERT_FILE=' + str(state / 'secrets/cloudflare_origin.crt'),
              'CLOUDFLARE_ORIGIN_KEY_FILE=' + str(state / 'secrets/cloudflare_origin.key')]
    (state / 'compose.env').write_text('\n'.join(lines) + '\n')
    os.chmod(state / 'compose.env', 0o600)
    return hashlib.sha256((state / 'compose.env').read_bytes()).hexdigest()


def compose_args(state, project):
    context = state / 'context'
    files = [context / 'compose.production.yaml', context / 'compose.pilot.yaml',
             context / 'compose.forecasting.yaml', context / 'compose.staging.yaml']
    if not all(path.is_file() for path in files):
        fail('Frozen release lacks required production Compose files.')
    args = ['docker', 'compose', '--project-name', project, '--project-directory', str(context),
            '--env-file', str(state / 'compose.env')]
    for path in files:
        args += ['-f', str(path)]
    return args


def owned_resources(project):
    selectors = [(['docker', 'ps', '-aq', '--filter', f'label=com.docker.compose.project={project}']),
                 (['docker', 'network', 'ls', '-q', '--filter', f'label=com.docker.compose.project={project}']),
                 (['docker', 'volume', 'ls', '-q', '--filter', f'label=com.docker.compose.project={project}'])]
    return any(command(args) for args in selectors)


def assert_owned_state(state, project):
    owner = json.loads((state / 'owner.json').read_text())
    if (owner['project'] != project or not project.startswith('saas-staging-')
            or state.parent != Path('/tmp') or not state.name.startswith('saas-staging-')
            or not state.is_dir() or state.is_symlink()):
        fail('Staging ownership check failed; state retained.')


def cleanup(state, project, compose):
    assert_owned_state(state, project)
    command(compose + ['down', '--remove-orphans'], timeout=240)
    volumes = command(['docker', 'volume', 'ls', '-q', '--filter',
                       f'label=com.docker.compose.project={project}']).splitlines()
    for volume in volumes:
        inspected = json.loads(command(['docker', 'volume', 'inspect', volume]))[0]
        if (inspected.get('Labels', {}).get('com.docker.compose.project') != project
                or not inspected['Name'].startswith(project + '-')):
            fail('A staging volume failed ownership checks; state retained.')
        command(['docker', 'volume', 'rm', volume])
    if owned_resources(project):
        fail('Staging Docker resources remain; state retained.')
    command(['docker', 'run', '--rm', '--volume', f'{state}:/state', 'alpine:3.22',
             'chown', '-R', f'{os.getuid()}:{os.getgid()}', '/state'])
    shutil.rmtree(state)


def check_running_images(compose, images):
    groups = {'app': ('php', 'worker', 'central-provisioning-worker', 'scheduler'),
              'web': ('web',), 'ml': ('ml',)}
    for role, services in groups.items():
        for service in services:
            container_id = command(compose + ['ps', '-q', service])
            if not container_id:
                fail(f'Staging service {service} is missing.')
            running_id = command(['docker', 'inspect', '--format', '{{.Image}}', container_id])
            if running_id != images[role]['image_id']:
                fail(f'Staging service {service} image identity changed.')


def wait_health(compose, services, seconds=180):
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        rows = command(compose + ['ps', '--format', 'json']).splitlines()
        states = {row['Service']: row for row in (json.loads(line) for line in rows if line)}
        if all(states.get(name, {}).get('Health') == 'healthy' for name in services):
            return
        if any(states.get(name, {}).get('State') in ('exited', 'dead') for name in services):
            fail('A required staging service exited.')
        time.sleep(3)
    fail('Staging services did not become healthy.')


def bootstrap_admin(compose, state, seed):
    password = secrets.token_urlsafe(24)
    email = seed + '@example.invalid'
    payload = json.dumps({'password': password}).encode()
    hashed = command(compose + ['--profile', 'central-migration', 'run', '--rm', '--no-deps',
                                '--pull', 'never', '--interactive=true', '-T', 'central-migrator', 'php',
                                'scripts/staging-smoke.php', 'hash', seed], data=payload)
    if not re.fullmatch(r'\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}', hashed):
        fail('Synthetic administrator hash was invalid.')
    def encoded(value):
        return '0x' + value.encode().hex()
    sql = ("INSERT INTO central.users (tenant_id,name,email,password,role,is_active,created_at,updated_at) "
           f"VALUES (NULL,CONVERT({encoded('Synthetic Staging Admin')} USING utf8mb4),"
           f"CONVERT({encoded(email)} USING utf8mb4),CONVERT({encoded(hashed)} USING utf8mb4),"
           "'super_admin',1,UTC_TIMESTAMP(),UTC_TIMESTAMP());")
    mysql_client = '''set -eu
umask 077
defaults_file="$(mktemp)"
trap 'rm -f "$defaults_file"' EXIT
password="$(cat /run/secrets/mysql_root_password)"
printf '[client]\\nuser=root\\npassword=%s\\nprotocol=socket\\n' "$password" > "$defaults_file"
unset password
mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --silent
'''
    command(compose + ['exec', '-T', 'mysql', 'sh', '-c', mysql_client], data=sql.encode())
    credentials = state / 'synthetic-admin.json'
    credentials.write_text(json.dumps({'email': email, 'password': password}) + '\n')
    os.chmod(credentials, 0o600)
    return email, password


def browser(state, host='staging.localhost'):
    context = ssl.create_default_context(cafile=str(state / 'staging-ca.crt'))
    class LoopbackConnection(HTTPSConnection):
        def connect(self):
            # Preserve the virtual host/SNI while keeping every request on this laptop.
            sock = socket.create_connection(('127.0.0.1', PORT), self.timeout)
            self.sock = context.wrap_socket(sock, server_hostname=self.host)
    class LoopbackHTTPSHandler(HTTPSHandler):
        def https_open(self, request):
            return self.do_open(LoopbackConnection, request, context=context)
    class StagingRedirect(HTTPRedirectHandler):
        def redirect_request(self, req, fp, code, msg, headers, newurl):
            parsed = urlsplit(newurl)
            if (parsed.scheme != 'https' or parsed.hostname != host
                    or parsed.port not in (None, PORT)):
                fail('Staging browser refused an external redirect.')
            local_url = urlunsplit(('https', f'{host}:{PORT}', parsed.path, parsed.query, parsed.fragment))
            return super().redirect_request(req, fp, code, msg, headers, local_url)
    opener = build_opener(ProxyHandler({}), HTTPCookieProcessor(CookieJar()),
                          LoopbackHTTPSHandler(context=context), StagingRedirect())
    if host != 'staging.localhost' and re.fullmatch(r'staging-[a-z0-9]{12}\.staging\.localhost', host) is None:
        fail('Invalid staging browser hostname.')
    base = f'https://{host}:{PORT}'
    def request(path, fields=None):
        body = None if fields is None else urlencode(fields).encode()
        req = Request(base + path, data=body)
        response = opener.open(req, timeout=15)
        return response.geturl(), response.read().decode('utf-8', 'replace')
    def token(html):
        match = re.search(r'<input[^>]+name="_token"[^>]+value="([^"]+)"', html)
        if match is None:
            match = re.search(r'<meta name="csrf-token" content="([^"]+)"', html)
        if match is None:
            fail('Staging browser CSRF token was unavailable.')
        return unescape(match.group(1))
    return request, token


def smoke(compose, state):
    seed = 'staging-' + secrets.token_hex(6)
    checks = []
    admin_email, admin_password = bootstrap_admin(compose, state, seed)
    request, token = browser(state)
    _, login_page = request('/admin/login')
    login_url, login_page = request('/admin/login', {'_token': token(login_page),
                                                    'email': admin_email, 'password': admin_password})
    if urlparse(login_url).path == '/admin/login':
        fail('Synthetic administrator browser login failed.')
    if urlparse(login_url).path == '/legal/accept':
        match = re.search(r'name="terms_version" value="([^"]+)"', login_page)
        if match is None:
            fail('Staging terms form was unavailable.')
        request('/legal/accept', {'_token': token(login_page), 'terms_version': unescape(match.group(1)),
                                  'terms_accepted': '1'})
    _, tenants_page = request('/admin/tenants')
    first_password = secrets.token_urlsafe(24)
    create_url, _ = request('/admin/tenants', {
        '_token': token(tenants_page), 'shop_name': 'Staging',
        'owner_name': 'Synthetic Staging Owner', 'email': seed + '@example.invalid',
        'phone_number': '09171234567',
        'password': first_password, 'status': 'active',
    })
    if urlparse(create_url).path != '/admin/tenants':
        fail('Synthetic tenant browser creation did not return to tenant list.')
    tenant_id = command(compose + ['exec', '-T', 'php', '/usr/local/bin/saas-entrypoint',
                                   'php', 'scripts/staging-smoke.php', 'find-email', seed])
    if not re.fullmatch(r'staging-[a-z0-9]{12}', tenant_id):
        fail('Synthetic tenant identifier was invalid.')
    def run(service, action):
        return command(compose + ['exec', '-T', service, '/usr/local/bin/saas-entrypoint',
                                  'php', 'scripts/staging-smoke.php', action, tenant_id])
    def status(generation):
        deadline = time.monotonic() + 150
        while time.monotonic() < deadline:
            value = json.loads(run('php', 'status'))
            if value['state'] == 'failed':
                fail('Synthetic tenant provisioning failed.')
            if (value['state'] == 'succeeded' and value['stage'] == 'verified'
                    and value['tenant_status'] == 'active' and value['ready'] is True
                    and value['domain_exists'] is True and value['run_generation'] == generation
                    and value['credential_run_generation'] == generation):
                return value
            time.sleep(3)
        fail('Synthetic tenant provisioning did not complete.')
    def tenant_login(password, *, accepted=True):
        tenant_request, tenant_token = browser(state, tenant_id + '.staging.localhost')
        _, page = tenant_request('/login')
        destination, page = tenant_request('/login', {
            '_token': tenant_token(page), 'email': seed + '@example.invalid', 'password': password,
        })
        if not accepted:
            if urlparse(destination).path != '/login':
                fail('Previous synthetic tenant password was still accepted.')
            return
        if urlparse(destination).path == '/login':
            fail('Synthetic tenant browser login failed.')
        if urlparse(destination).path == '/legal/accept':
            match = re.search(r'name="terms_version" value="([^"]+)"', page)
            if match is None:
                fail('Synthetic tenant terms form was unavailable.')
            tenant_request('/legal/accept', {
                '_token': tenant_token(page), 'terms_version': unescape(match.group(1)),
                'terms_accepted': '1',
            })
        dashboard_url, _ = tenant_request('/dashboard')
        if urlparse(dashboard_url).path != '/dashboard':
            fail('Synthetic tenant dashboard was unavailable.')
    first = status(1)
    tenant_login(first_password)
    checks.append('browser_first_tenant_active_restricted_worker')
    run('central-provisioning-worker', 'mark-failed')
    _, repair_page = request('/admin/tenants/' + tenant_id)
    second_password = secrets.token_urlsafe(24)
    repair_url, _ = request('/admin/tenants/' + tenant_id + '/repair', {
        '_token': token(repair_page), 'admin_password': second_password,
    })
    if urlparse(repair_url).path != '/admin/tenants':
        fail('Synthetic tenant browser repair did not return to tenant list.')
    second = status(2)
    if second['credential_generation'] <= first['credential_generation']:
        fail('Synthetic repair did not rotate the runtime credential.')
    tenant_login(second_password)
    tenant_login(first_password, accepted=False)
    checks.append('late_failed_retry_rotates_credential')
    return checks


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    target = parser.add_mutually_exclusive_group(required=True)
    target.add_argument('--release', type=Path)
    target.add_argument('--stop', type=Path)
    parser.add_argument('--keep', action='store_true')
    args = parser.parse_args()
    if args.stop is not None:
        if args.keep:
            fail('--keep cannot be combined with --stop.')
        if args.stop.is_symlink():
            fail('Staging state symlink was refused.')
        state = args.stop.resolve(strict=True)
        owner = json.loads((state / 'owner.json').read_text())
        project = owner['project']
        assert_owned_state(state, project)
        cleanup(state, project, compose_args(state, project))
        print('Owned staging stack and private state removed.')
        return
    release = args.release.resolve(strict=True)
    manifest = json.loads((release / 'release.json').read_text())
    if manifest.get('format') != 1 or not isinstance(manifest.get('release_id'), str):
        fail('Release manifest format is unsupported.')
    images = manifest['images']
    for role in ('app', 'web', 'ml'):
        inspect_image(images[role]['local_ref'], images[role]['image_id'])
    archive = release / 'context.tar.gz'
    if not archive.is_file():
        fail('Frozen build context is missing.')
    source_context_sha = manifest.get('source', {}).get('context_sha256')
    if (not isinstance(source_context_sha, str)
            or re.fullmatch(r'[a-f0-9]{64}', source_context_sha) is None
            or hashlib.sha256(archive.read_bytes()).hexdigest() != source_context_sha):
        fail('Frozen build context digest differs from the release manifest.')
    verify_frozen_runner(archive)
    preflight()
    state, project = make_state(release)
    compose = None
    checks = []
    status = 'failed'
    config_sha = None
    try:
        extract_context(archive, state / 'context')
        prepare_secrets(state)
        config_sha = write_configuration(state, project, images)
        compose = compose_args(state, project)
        command(compose + ['config', '--format', 'json'])
        command(compose + ['up', '--detach', '--no-build', '--pull', 'never', 'mysql', 'redis'], timeout=240)
        wait_health(compose, ('mysql', 'redis'))
        command(compose + ['--profile', 'central-migration', 'run', '--rm', 'central-migrator'], timeout=360)
        checks.append('central_migration')
        command(compose + ['--profile', 'grant-reconciliation', 'run', '--rm', 'mysql-grant-reconciler'], timeout=180)
        checks.append('grant_reconciliation')
        command(compose + ['up', '--detach', '--no-build', '--pull', 'never'], timeout=240)
        wait_health(compose, ('mysql', 'redis', 'php', 'web', 'worker', 'central-provisioning-worker', 'scheduler', 'ml'))
        check_running_images(compose, images)
        checks.append('eight_services_healthy')
        checks += smoke(compose, state)
        status = 'passed'
    finally:
        result = {'format': 1, 'release_id': manifest['release_id'], 'status': status,
                  'source_context_sha256': source_context_sha,
                  'image_ids': {key: images[key]['image_id'] for key in ('app', 'web', 'ml')},
                  'checks': checks, 'completed_at_utc': datetime.now(timezone.utc).isoformat(),
                  'config_sha256': config_sha}
        (release / 'staging.json').write_text(json.dumps(result, indent=2) + '\n')
        if args.keep:
            print(f'Staging state retained at {state}; project {project}; '
                  f'URL https://staging.localhost:{PORT}/admin/login; '
                  f'private credentials {state / "synthetic-admin.json"}.')
        elif compose:
            cleanup(state, project, compose)
        else:
            assert_owned_state(state, project)
            shutil.rmtree(state)
    if status != 'passed':
        fail('Staging failed; see staging.json for completed checks.')
    print('Staging passed: ' + ', '.join(checks))


if __name__ == '__main__':
    try:
        main()
    except (KeyError, ValueError, OSError, RuntimeError, subprocess.TimeoutExpired) as error:
        print(f'Staging failed: {error}', file=sys.stderr)
        sys.exit(1)
