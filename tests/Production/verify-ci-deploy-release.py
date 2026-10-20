#!/usr/bin/env python3
"""Offline checks for the Actions to VM promotion boundary."""

import importlib.util
import json
from pathlib import Path
import tempfile
from unittest import TestCase, main, mock


ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('ci_deploy', ROOT / 'scripts/ci-deploy-release.py')
ci = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(ci)
FIXTURE_SPEC = importlib.util.spec_from_file_location(
    'deploy_fixture', ROOT / 'tests/Production/verify-deploy-release.py')
fixture = importlib.util.module_from_spec(FIXTURE_SPEC)
FIXTURE_SPEC.loader.exec_module(fixture)
COMMIT = 'b' * 40


def release_file(directory):
    data = fixture.manifest()
    data['source']['git_head'] = COMMIT
    data['source']['dirty'] = False
    data['publication']['images']['ml'] = {
        'ref': 'ghcr.io/migu-ell/saas-capstone/ml@sha256:' + 'a' * 64,
        'image_id': 'sha256:' + 'a' * 64,
    }
    path = Path(directory) / 'release.json'
    path.write_text(json.dumps(data), encoding='utf-8')
    return path, data


def environment():
    return {'GITHUB_SHA': COMMIT, 'GITHUB_REPOSITORY': ci.EXPECTED_REPOSITORY,
            'GITHUB_REF': 'refs/heads/main', 'GITHUB_TOKEN': 'test-token',
            'MTP_DEPLOY_HOST': 'vm.example.test', 'MTP_DEPLOY_USER': 'mtpadmin',
            'MTP_DEPLOY_SSH_KEY': 'private-test-key',
            'MTP_DEPLOY_KNOWN_HOSTS': 'vm.example.test ssh-ed25519 test-key'}


class CiDeployTests(TestCase):
    def test_rejects_dirty_or_foreign_commit_before_ssh(self):
        with tempfile.TemporaryDirectory() as folder:
            path, data = release_file(folder)
            data['source']['dirty'] = True
            path.write_text(json.dumps(data), encoding='utf-8')
            with mock.patch.object(ci, 'invoke') as invoke, self.assertRaisesRegex(ValueError, 'clean'):
                ci.deploy(path, environment())
            invoke.assert_not_called()
            data['source']['dirty'] = False
            data['source']['git_head'] = 'c' * 40
            path.write_text(json.dumps(data), encoding='utf-8')
            with self.assertRaisesRegex(ValueError, 'clean'):
                ci.checked_manifest(path, COMMIT)

    def test_rejects_superseded_main_before_ssh(self):
        with tempfile.TemporaryDirectory() as folder:
            path, _ = release_file(folder)
            with mock.patch.object(ci, 'latest_main_sha', return_value='c' * 40), \
                 mock.patch.object(ci, 'invoke') as invoke, \
                 self.assertRaisesRegex(ValueError, 'newer main'):
                ci.deploy(path, environment())
            invoke.assert_not_called()

    def test_preflight_and_deploy_use_strict_ssh_and_checksum(self):
        with tempfile.TemporaryDirectory() as folder:
            path, _ = release_file(folder)
            with mock.patch.object(ci, 'latest_main_sha', return_value=COMMIT) as head, \
                 mock.patch.object(ci, 'invoke') as invoke:
                ci.deploy(path, environment())
            self.assertEqual(head.call_count, 2)
            self.assertEqual(invoke.call_count, 3)
            transfer, preflight, deployment = [call.args[0] for call in invoke.call_args_list]
            self.assertEqual(transfer[0], 'scp')
            for command in (transfer, preflight, deployment):
                self.assertIn('StrictHostKeyChecking=yes', command)
                self.assertTrue(any(arg.startswith('UserKnownHostsFile=') for arg in command))
            self.assertIn('sha256sum -c -', preflight[-1])
            self.assertTrue(preflight[-1].endswith(' --check'))
            self.assertTrue(deployment[-1].endswith('/home/mtpadmin/mtp-release-pilot-20261007-a.json'))

    def test_new_main_after_preflight_prevents_deploy(self):
        with tempfile.TemporaryDirectory() as folder:
            path, _ = release_file(folder)
            with mock.patch.object(ci, 'latest_main_sha', side_effect=[COMMIT, 'c' * 40]), \
                 mock.patch.object(ci, 'invoke') as invoke, \
                 self.assertRaisesRegex(ValueError, 'newer main'):
                ci.deploy(path, environment())
            self.assertEqual(invoke.call_count, 2)


if __name__ == '__main__':
    main()
