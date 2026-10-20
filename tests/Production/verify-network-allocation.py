#!/usr/bin/env python3
"""Exercise backend IP allocation on an owned, disposable Docker network.

Run in WSL with a locally built web image, for example:
python3 tests/Production/verify-network-allocation.py --image mtp-web:release-RELEASE-ID
"""

import argparse
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import uuid


ROOT = Path(__file__).resolve().parents[2]
LABEL = 'org.mtp.network-allocation-test'


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def docker(*args):
    # Ignore ambient Docker host/context overrides; the test is laptop-only.
    environment = {key: os.environ[key] for key in ('PATH', 'HOME', 'LANG', 'LC_ALL')
                   if key in os.environ}
    result = subprocess.run(['docker', *args], capture_output=True, text=True,
                            check=False, env=environment)
    require(result.returncode == 0,
            f'Docker {args[0]} failed (exit status {result.returncode}).')
    return result.stdout.strip()


def inspect_network(name):
    return json.loads(docker('network', 'inspect', name))[0]


def inspect_container(container_id):
    return json.loads(docker('container', 'inspect', container_id))[0]


def assigned_address(container_id, network):
    details = inspect_container(container_id)
    address = details['NetworkSettings']['Networks'][network]['IPAddress']
    require(address, f'Container {container_id} has no backend IPv4 address.')
    return ipaddress.ip_address(address)


def remove_owned_container(container_id, network, token):
    details = inspect_container(container_id)
    require(details['Config']['Labels'].get(LABEL) == token
            and network in details['NetworkSettings']['Networks'],
            'Refusing to remove a container without this test ownership and network.')
    docker('container', 'rm', '--force', container_id)


def verify_compose_contract():
    compose = (ROOT / 'compose.production.yaml').read_text(encoding='utf-8')
    backend = compose.split('\n  backend:\n', 1)[1].split('\n  outbound:\n', 1)[0]
    prefix = '${SAAS_BACKEND_NETWORK_PREFIX:-10.248.0}'
    require(f'subnet: {prefix}.0/24' in backend
            and f'ip_range: {prefix}.128/25' in backend,
            'Production backend must reserve .2/.3 outside its dynamic .128/25 range.')
    staging = (ROOT / 'scripts/staging.py').read_text(encoding='utf-8')
    require('SAAS_BACKEND_NETWORK_PREFIX=10.249.83' in staging,
            'Staging backend prefix changed; review its network allocation too.')


def verify_local_docker_and_subnet(subnet):
    endpoint = docker('context', 'inspect', '--format', '{{.Endpoints.docker.Host}}')
    require(endpoint.startswith('unix://'), 'A local Unix Docker socket is required.')
    network_ids = docker('network', 'ls', '--quiet').splitlines()
    if not network_ids:
        return
    for existing in json.loads(docker('network', 'inspect', *network_ids)):
        for config in existing.get('IPAM', {}).get('Config', []) or []:
            other = config.get('Subnet')
            if other:
                require(not subnet.overlaps(ipaddress.ip_network(other, strict=False)),
                        f'Test subnet overlaps existing Docker network {existing["Name"]}.')


def run_container(image, network, token, name, address=None):
    args = ['run', '--detach', '--name', name, '--network', network,
            '--label', f'{LABEL}={token}', '--read-only', '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges', '--no-healthcheck']
    if address:
        args += ['--ip', str(address)]
    args += ['--entrypoint', '/bin/sh', image, '-c', 'sleep 300']
    return docker(*args)


def cleanup(network, token):
    owned = docker('container', 'ls', '--all', '--quiet', '--filter', f'label={LABEL}={token}')
    for container_id in owned.splitlines():
        remove_owned_container(container_id, network, token)
    details = inspect_network(network)
    require(details.get('Labels', {}).get(LABEL) == token,
            'Refusing to remove a network without this test ownership label.')
    require(not details.get('Containers'),
            'Test network still has connected endpoints; it was retained for inspection.')
    docker('network', 'rm', network)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--image', required=True, help='Existing local web image with /bin/sh')
    parser.add_argument('--prefix', default='10.253.83', help='Unused private /24 prefix')
    args = parser.parse_args()
    require(re.fullmatch(r'(?:\d{1,3}\.){2}\d{1,3}', args.prefix),
            'Use a three-octet IPv4 prefix, such as 10.253.83.')
    subnet = ipaddress.ip_network(args.prefix + '.0/24', strict=True)
    require(subnet.is_private, 'Test subnet must be private.')
    dynamic_range = ipaddress.ip_network(args.prefix + '.128/25')
    mysql = ipaddress.ip_address(args.prefix + '.2')
    redis = ipaddress.ip_address(args.prefix + '.3')
    verify_compose_contract()
    verify_local_docker_and_subnet(subnet)
    image = json.loads(docker('image', 'inspect', args.image))[0]
    require(not image.get('Config', {}).get('Volumes'),
            'Test image declares volumes; refusing to create anonymous storage.')

    token = uuid.uuid4().hex
    network = f'mtp-ipam-test-{token[:16]}'
    docker('network', 'create', '--driver', 'bridge', '--internal',
           '--subnet', str(subnet), '--ip-range', str(dynamic_range),
           '--label', f'{LABEL}={token}', network)
    try:
        config = inspect_network(network)['IPAM']['Config']
        require(any(item.get('Subnet') == str(subnet)
                    and item.get('IPRange') == str(dynamic_range) for item in config),
                'Docker did not install the requested subnet and dynamic range.')

        def start(suffix, fixed=None):
            container = run_container(args.image, network, token,
                                      f'{network}-{suffix}', fixed)
            actual = assigned_address(container, network)
            if fixed:
                require(actual == fixed, f'{suffix} did not bind its reserved address.')
            else:
                require(actual in dynamic_range and actual not in (mysql, redis),
                        f'{suffix} took an address outside the dynamic range.')
            return container

        start('dynamic-first')
        fixed_mysql = start('mysql', mysql)
        fixed_redis = start('redis', redis)
        start('dynamic-second')
        remove_owned_container(fixed_mysql, network, token)
        remove_owned_container(fixed_redis, network, token)
        start('dynamic-after-stop')
        start('mysql-restarted', mysql)
        start('redis-restarted', redis)
        print('Backend IP allocation passed: dynamic-first and restart order preserve .2/.3.')
    finally:
        cleanup(network, token)


if __name__ == '__main__':
    try:
        main()
    except (KeyError, IndexError, OSError, ValueError, RuntimeError) as error:
        print(f'Network allocation test refused: {error}', file=sys.stderr)
        sys.exit(1)
