#!/usr/bin/env python3
"""Freeze, stage and optionally publish one production image release.

Examples: python3 scripts/release.py build | stage | status | login | publish
No command edits Git history or deploys the VM. Publication is explicit.
"""

import argparse
from datetime import datetime, timezone
import getpass
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tarfile


ROOT = Path(__file__).resolve().parents[1]
RELEASES = ROOT / 'storage/app/private/releases'
CONTEXT_SCRIPT = ROOT / 'scripts/production-build-context.py'
REGISTRY = 'ghcr.io/migu-ell/saas-capstone'
IMAGE_ID = re.compile(r'sha256:[a-f0-9]{64}\Z')
RELEASE_ID = re.compile(r'[a-z0-9][a-z0-9-]{0,79}\Z')
DEPLOYMENT_FILES = (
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
)
STAGING_CHECKS = {
    'central_migration', 'grant_reconciliation', 'eight_services_healthy',
    'browser_first_tenant_active_restricted_worker',
    'late_failed_retry_rotates_credential',
}


class ReleaseError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise ReleaseError(message)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def catalog_hash(catalog):
    return digest(json.dumps(catalog, sort_keys=True, separators=(',', ':')).encode('utf-8'))


def archive_catalog(path):
    catalog = {}
    with tarfile.open(path, 'r:gz') as archive:
        for member in archive:
            name = member.name
            parts = Path(name).parts
            require(member.isfile() and not Path(name).is_absolute() and '..' not in parts
                    and name not in catalog, 'Frozen context has an unsafe or duplicate member.')
            content = archive.extractfile(member)
            require(content is not None, 'Frozen context contains unreadable source.')
            catalog[name] = digest(content.read())
    require(catalog and 'Dockerfile.production' in catalog, 'Frozen context lacks production Dockerfile.')
    return catalog


def command(args, *, input_bytes=None, cwd=ROOT, show_output=False):
    result = subprocess.run(args, cwd=cwd, input=input_bytes,
                            stdout=None if show_output else subprocess.PIPE,
                            stderr=None if show_output else subprocess.PIPE, check=False)
    if result.returncode:
        # Docker output and environment may contain private operational details.
        raise ReleaseError(f'{args[0]} operation failed (exit status {result.returncode}).')
    return result.stdout.decode('utf-8', 'replace').strip() if result.stdout else ''


def docker_image_id(ref):
    found = command(['docker', 'image', 'inspect', '--format', '{{.Id}}', ref])
    require(IMAGE_ID.fullmatch(found), f'Invalid local image identity for {ref}.')
    return found


def atomic_json(path, value):
    tmp = path.with_suffix(path.suffix + '.tmp')
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    try:
        with os.fdopen(fd, 'w', encoding='utf-8') as stream:
            json.dump(value, stream, sort_keys=True, indent=2)
            stream.write('\n')
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(tmp, path)
    finally:
        if tmp.exists():
            tmp.unlink()


def git_metadata():
    head = command(['git', 'rev-parse', 'HEAD'])
    dirty = bool(command(['git', 'status', '--porcelain', '--untracked-files=all']))
    return head, dirty


def freeze_context(target):
    with target.open('xb') as output:
        process = subprocess.run([sys.executable, str(CONTEXT_SCRIPT)], cwd=ROOT,
                                 stdout=output, stderr=subprocess.PIPE, check=False)
    require(process.returncode == 0, 'Production build-context creation failed.')
    return archive_catalog(target)


def build_image(archive, role, release_id):
    ref = f'mtp-{role}:release-{release_id}'
    target = 'app' if role == 'app' else 'nginx'
    log_path = archive.parent / f'build-{role}.log'
    with archive.open('rb') as stream:
        fd = os.open(log_path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, 'wb') as log:
            process = subprocess.run(['docker', 'build', '--file', 'Dockerfile.production',
                                      '--target', target, '--tag', ref,
                                      '--label', 'org.opencontainers.image.source=https://github.com/Migu-ell/saas_capstone',
                                      '-'], cwd=ROOT, stdin=stream, stdout=log,
                                     stderr=subprocess.STDOUT, check=False)
    require(process.returncode == 0,
            f'Docker {role} image build failed (exit status {process.returncode}); private log: {log_path}.')
    return {'local_ref': ref, 'image_id': docker_image_id(ref)}


def build(ml_image):
    require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._:/@-]{0,250}', ml_image),
            'Invalid ML image reference.')
    RELEASES.mkdir(mode=0o700, parents=True, exist_ok=True)
    os.chmod(RELEASES, 0o700)
    head, dirty = git_metadata()
    # A timestamp plus source HEAD prefix identifies one immutable local build.
    release_id = datetime.now(timezone.utc).strftime('%Y%m%d%H%M%S') + '-' + head[:10]
    folder = RELEASES / release_id
    folder.mkdir(mode=0o700)
    archive = folder / 'context.tar.gz'
    catalog = freeze_context(archive)
    missing = [name for name in DEPLOYMENT_FILES if name not in catalog]
    require(not missing, 'Frozen context lacks installed deployment configuration: ' + ', '.join(missing))
    migration_catalog = {name: checksum for name, checksum in catalog.items()
                         if name.startswith('database/migrations/') and name.endswith('.php')}
    require(migration_catalog, 'Frozen context lacks migrations.')
    app = build_image(archive, 'app', release_id)
    web = build_image(archive, 'web', release_id)
    ml = {'local_ref': ml_image, 'image_id': docker_image_id(ml_image)}
    manifest = {
        'format': 1,
        'release_id': release_id,
        'created_at_utc': datetime.now(timezone.utc).isoformat(),
        'source': {
            'context_sha256': digest(archive.read_bytes()),
            'content_sha256': catalog_hash(catalog),
            'migration_sha256': catalog_hash(migration_catalog),
            'schema_change': 'none',
            'deployment_files': {name: catalog[name] for name in DEPLOYMENT_FILES},
            'git_head': head,
            'dirty': dirty,
        },
        'images': {'app': app, 'web': web, 'ml': ml},
    }
    atomic_json(folder / 'release.json', manifest)
    print(f'Built release {release_id} from frozen source at {folder}.')
    if dirty:
        print('Source included uncommitted working-tree changes; Git was not changed.')
    return folder


def release_folder(value):
    if value is None or value == 'latest':
        require(RELEASES.is_dir(), 'No local releases exist.')
        options = sorted(path for path in RELEASES.iterdir()
                         if path.is_dir() and not path.is_symlink() and RELEASE_ID.fullmatch(path.name)
                         and (path / 'release.json').is_file())
        require(options, 'No local releases exist.')
        return options[-1]
    require(RELEASE_ID.fullmatch(value), 'Invalid release ID.')
    folder = RELEASES / value
    require(folder.is_dir() and not folder.is_symlink(), 'Release directory is missing.')
    return folder


def load_release(folder):
    data = json.loads((folder / 'release.json').read_text(encoding='utf-8'))
    require(data.get('format') == 1 and data.get('release_id') == folder.name,
            'Release manifest identity mismatch.')
    archive = folder / 'context.tar.gz'
    require(archive.is_file() and not archive.is_symlink(), 'Frozen context is missing.')
    require(digest(archive.read_bytes()) == data['source']['context_sha256'],
            'Frozen source context changed after build.')
    catalog = archive_catalog(archive)
    require(catalog_hash(catalog) == data['source']['content_sha256'],
            'Frozen source content changed after build.')
    for role in ('app', 'web', 'ml'):
        image = data['images'][role]
        require(docker_image_id(image['local_ref']) == image['image_id'],
                f'{role} local image differs from release manifest.')
    return data


def load_staging(folder, manifest):
    path = folder / 'staging.json'
    require(path.is_file() and not path.is_symlink(), 'Release has no staging result.')
    staging = json.loads(path.read_text(encoding='utf-8'))
    require(staging.get('format') == 1 and staging.get('status') == 'passed'
            and staging.get('release_id') == manifest['release_id']
            and staging.get('source_context_sha256') == manifest['source']['context_sha256'],
            'Release has no matching passed staging result.')
    ids = {role: manifest['images'][role]['image_id'] for role in ('app', 'web', 'ml')}
    require(staging.get('image_ids') == ids, 'Staging tested different image identities.')
    checks = staging.get('checks')
    require(isinstance(checks, list) and len(checks) == len(STAGING_CHECKS)
            and set(checks) == STAGING_CHECKS,
            'Staging did not complete every required production smoke check.')
    return staging


def stage(folder, keep=False):
    manifest = load_release(folder)
    command([sys.executable, str(ROOT / 'scripts/staging.py'), '--release', str(folder),
             *(['--keep'] if keep else [])], show_output=True)
    staging = load_staging(folder, manifest)
    manifest['staging'] = staging
    atomic_json(folder / 'release.json', manifest)
    print(f"Release {manifest['release_id']} passed staging ({len(staging.get('checks', []))} checks).")


def pushed_digest(tag, image_id):
    found = json.loads(command(['docker', 'image', 'inspect', '--format', '{{json .RepoDigests}}', tag]))
    matches = [item for item in (found or []) if item.startswith(tag.split(':')[0] + '@sha256:')]
    require(len(matches) == 1 and re.fullmatch(r'.+@sha256:[a-f0-9]{64}', matches[0]),
            'Published registry digest could not be determined unambiguously.')
    require(docker_image_id(tag) == image_id, 'Tagged image changed during publication.')
    return matches[0]


def publish(folder):
    manifest = load_release(folder)
    staging = load_staging(folder, manifest)
    require('publication' not in manifest, 'Release was already published.')
    published = {}
    for role in ('app', 'web', 'ml'):
        item = manifest['images'][role]
        tag = f'{REGISTRY}/{role}:{manifest["release_id"]}'
        command(['docker', 'tag', item['local_ref'], tag])
        require(docker_image_id(tag) == item['image_id'], f'{role} registry tag differs from staging.')
        command(['docker', 'push', tag])
        published[role] = {'ref': pushed_digest(tag, item['image_id']),
                           'image_id': item['image_id']}
    manifest['staging'] = staging
    manifest['publication'] = {'registry': REGISTRY, 'images': published,
                               'completed_at_utc': datetime.now(timezone.utc).isoformat()}
    atomic_json(folder / 'release.json', manifest)
    print(f"Published release {manifest['release_id']} by digest; manifest: {folder / 'release.json'}.")


def login(username):
    require(re.fullmatch(r'[A-Za-z0-9-]{1,39}', username), 'Invalid registry username.')
    token = getpass.getpass('GitHub Container Registry token: ')
    require(bool(token), 'A registry token is required.')
    command(['docker', 'login', 'ghcr.io', '--username', username, '--password-stdin'],
            input_bytes=(token + '\n').encode('utf-8'))
    print('Docker registry login succeeded.')


def status(folder):
    data = json.loads((folder / 'release.json').read_text(encoding='utf-8'))
    staging = data.get('staging', {})
    if not staging and (folder / 'staging.json').is_file():
        staging = json.loads((folder / 'staging.json').read_text(encoding='utf-8'))
    print(json.dumps({'release_id': data.get('release_id'), 'directory': str(folder),
                      'manifest': str(folder / 'release.json'),
                      'source_context_sha256': data.get('source', {}).get('context_sha256'),
                      'dirty': data.get('source', {}).get('dirty'),
                      'staging_status': staging.get('status', 'not-run'),
                      'staging_checks': staging.get('checks', []),
                      'published': 'publication' in data}, indent=2))


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    actions = parser.add_subparsers(dest='action', required=True)
    build_parser = actions.add_parser('build', help='Freeze local source and build app/web images once')
    build_parser.add_argument('--ml-image', default='capstone-forecast:r1-r3-20261005')
    stage_parser = actions.add_parser('stage', help='Run isolated production-profile smoke checks')
    stage_parser.add_argument('release_id', nargs='?', default='latest')
    stage_parser.add_argument('--keep', action='store_true')
    publish_parser = actions.add_parser('publish', help='Publish passed images to private GHCR')
    publish_parser.add_argument('release_id', nargs='?', default='latest')
    status_parser = actions.add_parser('status', help='Show local release state')
    status_parser.add_argument('release_id', nargs='?', default='latest')
    login_parser = actions.add_parser('login', help='Log Docker in to GHCR with a private token prompt')
    login_parser.add_argument('--username', default='migu-ell')
    args = parser.parse_args(argv)
    try:
        if args.action == 'build':
            build(args.ml_image)
        elif args.action == 'stage':
            stage(release_folder(args.release_id), args.keep)
        elif args.action == 'publish':
            publish(release_folder(args.release_id))
        elif args.action == 'status':
            status(release_folder(args.release_id))
        else:
            login(args.username)
    except (ReleaseError, OSError, KeyError, TypeError, ValueError, json.JSONDecodeError) as error:
        print(f'Release refused: {error}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
