#!/usr/bin/env python3
"""Move one GitHub Actions release manifest through the guarded VM deployer."""

import argparse
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from tempfile import TemporaryDirectory
from urllib.request import Request, urlopen


ROOT = Path(__file__).resolve().parents[1]
EXPECTED_REPOSITORY = 'Migu-ell/saas_capstone'
SHA = re.compile(r'[a-f0-9]{40}\Z')
HOST = re.compile(r'[A-Za-z0-9][A-Za-z0-9.-]{0,252}\Z')
USER = re.compile(r'[a-z_][a-z0-9_-]{0,31}\Z')


def require(condition, message):
    if not condition:
        raise ValueError(message)


def release_module():
    path = ROOT / 'scripts/deploy-release.py'
    spec = importlib.util.spec_from_file_location('deploy_release', path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def checked_manifest(path, sha):
    require(SHA.fullmatch(sha or ''), 'GITHUB_SHA must be a commit SHA.')
    require(path.is_file() and not path.is_symlink(), 'Missing regular release manifest.')
    module = release_module()
    try:
        data = module.validate_manifest(json.loads(path.read_text(encoding='utf-8')))
    except module.DeploymentError as error:
        raise ValueError(f'Release manifest failed VM validation: {error}') from error
    source = data['source']
    require(source.get('git_head') == sha and source.get('dirty') is False,
            'Release source is not the clean merged main commit.')
    require(data['publication']['images']['ml']['image_id'] == data['staging']['image_ids']['ml'],
            'Published model image differs from staging.')
    return data


def latest_main_sha(token):
    require(bool(token), 'GITHUB_TOKEN is required to verify main.')
    request = Request('https://api.github.com/repos/Migu-ell/saas_capstone/branches/main',
                      headers={'Accept': 'application/vnd.github+json',
                               'Authorization': 'Bearer ' + token,
                               'X-GitHub-Api-Version': '2022-11-28'})
    with urlopen(request, timeout=20) as response:
        head = json.load(response)['commit']['sha']
    require(SHA.fullmatch(head or ''), 'GitHub returned an invalid main commit.')
    return head


def current_main(env):
    sha = env.get('GITHUB_SHA', '')
    require(env.get('GITHUB_REPOSITORY') == EXPECTED_REPOSITORY
            and env.get('GITHUB_REF') == 'refs/heads/main',
            'Production deployment requires a push to this repository main branch.')
    require(latest_main_sha(env.get('GITHUB_TOKEN')) == sha,
            'A newer main commit exists; skipping this superseded release.')


def private_file(path, value):
    require(bool(value), 'Production SSH credential is missing.')
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as stream:
        stream.write(value.rstrip('\n') + '\n')


def invoke(args):
    result = subprocess.run(args, check=False)
    require(result.returncode == 0, 'Production SSH operation failed; inspect the job log and VM.')


def deploy(path, env):
    data = checked_manifest(path, env.get('GITHUB_SHA', ''))
    current_main(env)
    host, user = env.get('MTP_DEPLOY_HOST', ''), env.get('MTP_DEPLOY_USER', '')
    require(HOST.fullmatch(host) and USER.fullmatch(user), 'Invalid production SSH target.')
    manifest_hash = hashlib.sha256(path.read_bytes()).hexdigest()
    remote_path = f'/home/{user}/mtp-release-{data["release_id"]}.json'
    remote = f'{user}@{host}'
    with TemporaryDirectory(prefix='mtp-deploy-') as folder:
        folder = Path(folder)
        key, known_hosts = folder / 'key', folder / 'known_hosts'
        private_file(key, env.get('MTP_DEPLOY_SSH_KEY', ''))
        private_file(known_hosts, env.get('MTP_DEPLOY_KNOWN_HOSTS', ''))
        ssh_options = ['-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
                       '-o', 'IdentitiesOnly=yes', '-o', 'ConnectTimeout=15',
                       '-o', f'UserKnownHostsFile={known_hosts}', '-i', str(key)]
        invoke(['scp', '-q', *ssh_options, str(path), f'{remote}:{remote_path}'])
        # Values interpolated in the remote command are constrained above.
        remote_check = (f"set -eu; printf '%s  %s\\n' {manifest_hash} {remote_path} "
                        f"| sha256sum -c -; sudo -n /usr/local/sbin/mtp-deploy {remote_path} --check")
        invoke(['ssh', *ssh_options, remote, remote_check])
        current_main(env)
        remote_deploy = (f"set -eu; printf '%s  %s\\n' {manifest_hash} {remote_path} "
                         f"| sha256sum -c -; sudo -n /usr/local/sbin/mtp-deploy {remote_path}")
        invoke(['ssh', *ssh_options, remote, remote_deploy])
    print(f'Deployment command completed for {data["release_id"]}.')


def prepare(path, sha):
    data = checked_manifest(path, sha)
    print(f'Validated staged, published release {data["release_id"]} for {sha}.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('prepare', 'deploy'))
    parser.add_argument('manifest', type=Path)
    args = parser.parse_args()
    try:
        if args.action == 'prepare':
            prepare(args.manifest, os.environ.get('GITHUB_SHA', ''))
        else:
            deploy(args.manifest, os.environ)
    except (ValueError, OSError, KeyError, TypeError, json.JSONDecodeError) as error:
        print(f'CI release refused: {error}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
