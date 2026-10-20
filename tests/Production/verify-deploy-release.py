#!/usr/bin/env python3
"""Read-only unit checks for the deliberate VM release gate."""

import hashlib
import fcntl
import importlib.util
import json
from pathlib import Path
import tempfile
from unittest import TestCase, main, mock


ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('deploy_release', ROOT / 'scripts/deploy-release.py')
deploy = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(deploy)
SHA = 'a' * 64
ID = 'sha256:' + SHA


def manifest():
    return {
        'format': 1,
        'release_id': 'pilot-20261007-a',
        'source': {
            'context_sha256': SHA,
            'migration_sha256': SHA,
            'schema_change': 'none',
            'deployment_files': {name: SHA for name in deploy.REQUIRED_DEPLOYMENT_FILES},
        },
        'staging': {
            'format': 1, 'release_id': 'pilot-20261007-a', 'status': 'passed',
            'source_context_sha256': SHA,
            'image_ids': {'app': ID, 'web': ID, 'ml': ID},
            'checks': sorted(deploy.REQUIRED_STAGING_CHECKS),
        },
        'publication': {'images': {
            kind: {'ref': f'ghcr.io/migu-ell/saas-capstone/{kind}@sha256:{SHA}', 'image_id': ID}
            for kind in ('app', 'web')
        }},
    }


class DeployReleaseTests(TestCase):
    def test_accepts_exact_staged_digest_manifest(self):
        self.assertEqual(deploy.validate_manifest(manifest())['release_id'], 'pilot-20261007-a')

    def test_rejects_untested_or_mutable_image(self):
        data = manifest()
        data['publication']['images']['app']['ref'] = 'ghcr.io/migu-ell/saas-capstone/app:latest'
        with self.assertRaises(deploy.DeploymentError):
            deploy.validate_manifest(data)
        data = manifest()
        data['publication']['images']['web']['image_id'] = 'sha256:' + 'b' * 64
        with self.assertRaises(deploy.DeploymentError):
            deploy.validate_manifest(data)

    def test_rejects_stale_staging_and_incomplete_config(self):
        data = manifest()
        data['staging']['source_context_sha256'] = 'b' * 64
        with self.assertRaises(deploy.DeploymentError):
            deploy.validate_manifest(data)

    def test_rejects_incomplete_or_foreign_passed_staging(self):
        data = manifest()
        data['staging']['checks'] = ['central_migration']
        with self.assertRaisesRegex(deploy.DeploymentError, 'every required'):
            deploy.validate_manifest(data)
        data = manifest()
        data['staging']['release_id'] = 'some-other-release'
        with self.assertRaisesRegex(deploy.DeploymentError, 'matching staging'):
            deploy.validate_manifest(data)
        data = manifest()
        data['source']['deployment_files'].pop('compose.production.yaml')
        with self.assertRaises(deploy.DeploymentError):
            deploy.validate_manifest(data)

    def test_rejects_schema_change(self):
        data = manifest()
        data['source']['schema_change'] = 'additive'
        with self.assertRaises(deploy.DeploymentError):
            deploy.validate_manifest(data)

    def test_environment_replacement_changes_only_image_refs(self):
        content = '# private\nAPP_IMAGE=old-app\nNGINX_IMAGE=old-web\nAPP_DOMAIN=multitenantplatform.app\n'
        changed = deploy.replace_env(content, {'APP_IMAGE': 'new-app', 'NGINX_IMAGE': 'new-web'})
        self.assertEqual(changed,
                         '# private\nAPP_IMAGE=new-app\nNGINX_IMAGE=new-web\nAPP_DOMAIN=multitenantplatform.app\n')

    def test_migration_catalog_hash_uses_file_names_and_hashes(self):
        listing = ('b' * 64 + '  database/migrations/b.php\n'
                   + 'a' * 64 + '  database/migrations/a.php')
        expected = hashlib.sha256(json.dumps({
            'database/migrations/a.php': 'a' * 64,
            'database/migrations/b.php': 'b' * 64,
        }, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
        with mock.patch.object(deploy, 'run', return_value=listing) as command:
            self.assertEqual(deploy.image_migration_hash('app-image', Path('/tmp'), {}), expected)
            args = command.call_args.args[0]
            self.assertIn('--network', args)
            self.assertIn('none', args)
            self.assertIn('--read-only', args)

    def test_preflight_checks_current_migration_before_deploy(self):
        values = {'APP_IMAGE': 'old-app', 'NGINX_IMAGE': 'old-web', 'ML_IMAGE': 'old-ml'}
        with mock.patch.object(deploy, 'verify_deployment_files'), \
             mock.patch.object(deploy, 'compose', return_value=''), \
             mock.patch.object(deploy, 'image_migration_hash', return_value='b' * 64), \
             self.assertRaisesRegex(deploy.DeploymentError, 'Candidate migrations differ'):
            deploy.preflight(manifest(), values, Path('/tmp'), require_running=False)

    def test_active_provisioning_waits_then_refuses_to_interrupt(self):
        with mock.patch.object(deploy, 'running_provisioning_attempts', return_value=1), \
             mock.patch.object(deploy.time, 'monotonic', side_effect=[0, 2]), \
             self.assertRaisesRegex(deploy.DeploymentError, 'remained active'):
            deploy.wait_for_provisioning_idle(Path('/tmp'), {}, timeout=1)

    def test_check_does_not_pull_or_write(self):
        values = {'APP_IMAGE': 'old-app', 'NGINX_IMAGE': 'old-web', 'ML_IMAGE': 'old-ml'}
        with mock.patch.object(deploy, 'preflight', return_value={}) as gate, \
             mock.patch.object(deploy, 'run') as command, \
             mock.patch.object(deploy, 'atomic_private_write') as write, \
             mock.patch('builtins.print'):
            deploy.deploy(manifest(), 'APP_IMAGE=old-app\n', values, Path('/tmp'), check=True)
            gate.assert_called_once()
            command.assert_not_called()
            write.assert_not_called()

    def test_preflight_failure_preserves_installed_state(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            env_file = root / 'deployment.env'
            original = 'APP_IMAGE=old-app\nNGINX_IMAGE=old-web\n'
            env_file.write_text(original)
            values = {'APP_IMAGE': 'old-app', 'NGINX_IMAGE': 'old-web', 'ML_IMAGE': 'old-ml'}
            with mock.patch.object(deploy, 'ENV_FILE', env_file), \
                 mock.patch.object(deploy, 'HISTORY_DIR', root / 'releases'), \
                 mock.patch.object(deploy, 'preflight', side_effect=deploy.DeploymentError('preflight failed')), \
                 mock.patch.object(deploy, 'run') as command, \
                 mock.patch.object(deploy, 'compose') as services, \
                 self.assertRaisesRegex(deploy.DeploymentError, 'preflight failed'):
                deploy.deploy(manifest(), original, values, root)
            self.assertEqual(env_file.read_text(), original)
            self.assertFalse((root / 'releases').exists())
            command.assert_not_called()
            services.assert_not_called()

    def test_success_installs_tested_refs_and_writes_rollback_record(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            env_file = root / 'deployment.env'
            history = root / 'releases'
            original = 'APP_IMAGE=old-app\nNGINX_IMAGE=old-web\nAPP_DOMAIN=multitenantplatform.app\n'
            env_file.write_text(original)
            values = {'APP_IMAGE': 'old-app', 'NGINX_IMAGE': 'old-web', 'ML_IMAGE': 'old-ml'}
            calls = []

            def fake_compose(args, cwd, env):
                calls.append((args, env['APP_IMAGE'], env['NGINX_IMAGE']))
                return ''

            with mock.patch.object(deploy, 'ENV_FILE', env_file), \
                 mock.patch.object(deploy, 'HISTORY_DIR', history), \
                 mock.patch.object(deploy, 'preflight', return_value=deploy.docker_env(values)) as gate, \
                 mock.patch.object(deploy, 'run', return_value='') as command, \
                 mock.patch.object(deploy, 'image_id', return_value=ID), \
                 mock.patch.object(deploy, 'image_migration_hash', return_value=SHA), \
                 mock.patch.object(deploy, 'wait_for_provisioning_idle') as idle, \
                 mock.patch.object(deploy, 'running_provisioning_attempts', return_value=0), \
                 mock.patch.object(deploy, 'service_image_id', return_value=ID), \
                 mock.patch.object(deploy, 'compose', side_effect=fake_compose), \
                 mock.patch('builtins.print'):
                deploy.deploy(manifest(), original, values, root)
            expected_app = manifest()['publication']['images']['app']['ref']
            expected_web = manifest()['publication']['images']['web']['ref']
            self.assertEqual(env_file.read_text(),
                             f'APP_IMAGE={expected_app}\nNGINX_IMAGE={expected_web}\nAPP_DOMAIN=multitenantplatform.app\n')
            self.assertEqual((history / 'pilot-20261007-a.deployment.env').read_text(), original)
            record = json.loads((history / 'pilot-20261007-a.json').read_text())
            self.assertEqual(record['previous'], {'app': 'old-app', 'web': 'old-web'})
            self.assertEqual(record['current'], {'app': expected_app, 'web': expected_web})
            self.assertEqual(record['state'], 'deployed')
            self.assertEqual(gate.call_count, 2)
            self.assertEqual(command.call_count, 2)
            idle.assert_called_once()
            self.assertEqual([entry[0][0] for entry in calls], ['stop', 'stop', 'up'])
            self.assertEqual(calls[-1][1:], (expected_app, expected_web))
            with (history / 'deploy.lock').open('r+') as lock:
                fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_write_failure_after_replace_restores_environment_and_services(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            env_file = root / 'deployment.env'
            history = root / 'releases'
            original = 'APP_IMAGE=old-app\nNGINX_IMAGE=old-web\n'
            env_file.write_text(original)
            values = {'APP_IMAGE': 'old-app', 'NGINX_IMAGE': 'old-web', 'ML_IMAGE': 'old-ml'}
            actual_write = deploy.atomic_private_write
            calls = []

            def interrupted_write(path, content):
                actual_write(path, content)
                if path == env_file and content != original:
                    raise OSError('post-replace fsync failed')

            def fake_compose(args, cwd, env):
                calls.append((args, env['APP_IMAGE']))
                return ''

            with mock.patch.object(deploy, 'ENV_FILE', env_file), \
                 mock.patch.object(deploy, 'HISTORY_DIR', history), \
                 mock.patch.object(deploy, 'preflight', return_value=deploy.docker_env(values)), \
                 mock.patch.object(deploy, 'run', return_value=''), \
                 mock.patch.object(deploy, 'image_id', return_value=ID), \
                 mock.patch.object(deploy, 'image_migration_hash', return_value=SHA), \
                 mock.patch.object(deploy, 'wait_for_provisioning_idle'), \
                 mock.patch.object(deploy, 'running_provisioning_attempts', return_value=0), \
                 mock.patch.object(deploy, 'compose', side_effect=fake_compose), \
                 mock.patch.object(deploy, 'atomic_private_write', side_effect=interrupted_write), \
                 self.assertRaisesRegex(OSError, 'post-replace fsync failed'):
                deploy.deploy(manifest(), original, values, root)
            self.assertEqual(env_file.read_text(), original)
            self.assertFalse((history / 'pilot-20261007-a.json').exists())
            self.assertEqual([entry[0][0] for entry in calls], ['stop', 'stop', 'up'])
            self.assertEqual(calls[-1][1], 'old-app')

    def test_sigterm_during_replacement_restores_previous_services(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            env_file = root / 'deployment.env'
            history = root / 'releases'
            original = 'APP_IMAGE=old-app\nNGINX_IMAGE=old-web\n'
            env_file.write_text(original)
            values = {'APP_IMAGE': 'old-app', 'NGINX_IMAGE': 'old-web', 'ML_IMAGE': 'old-ml'}
            calls = []
            handlers = []

            def fake_signal(signum, handler):
                self.assertEqual(signum, deploy.signal.SIGTERM)
                handlers.append(handler)

            def fake_compose(args, cwd, env):
                calls.append((args, env['APP_IMAGE']))
                if args[0] == 'up' and len([entry for entry in calls if entry[0][0] == 'up']) == 1:
                    handlers[0](deploy.signal.SIGTERM, None)
                return ''

            with mock.patch.object(deploy, 'ENV_FILE', env_file), \
                 mock.patch.object(deploy, 'HISTORY_DIR', history), \
                 mock.patch.object(deploy, 'preflight', return_value=deploy.docker_env(values)), \
                 mock.patch.object(deploy, 'run', return_value=''), \
                 mock.patch.object(deploy, 'image_id', return_value=ID), \
                 mock.patch.object(deploy, 'image_migration_hash', return_value=SHA), \
                 mock.patch.object(deploy, 'wait_for_provisioning_idle'), \
                 mock.patch.object(deploy, 'running_provisioning_attempts', return_value=0), \
                 mock.patch.object(deploy, 'compose', side_effect=fake_compose), \
                 mock.patch.object(deploy.signal, 'signal', side_effect=fake_signal), \
                 self.assertRaisesRegex(KeyboardInterrupt, 'SIGTERM'):
                deploy.deploy(manifest(), original, values, root)
            self.assertEqual(env_file.read_text(), original)
            self.assertEqual([entry[0][0] for entry in calls], ['stop', 'stop', 'up', 'up'])
            self.assertEqual(calls[-1][1], 'old-app')
            self.assertEqual(handlers[-1], deploy.signal.getsignal(deploy.signal.SIGTERM))

    def test_failed_replacement_restores_previous_environment_and_services(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            env_file = root / 'deployment.env'
            history = root / 'releases'
            original = 'APP_IMAGE=old-app\nNGINX_IMAGE=old-web\n'
            env_file.write_text(original)
            values = {'APP_IMAGE': 'old-app', 'NGINX_IMAGE': 'old-web', 'ML_IMAGE': 'old-ml'}
            calls = []

            def fake_compose(args, cwd, env):
                calls.append(args)
                if args[:1] == ['up'] and len([item for item in calls if item[:1] == ['up']]) == 1:
                    raise deploy.DeploymentError('start failed')
                return ''

            with mock.patch.object(deploy, 'ENV_FILE', env_file), \
                 mock.patch.object(deploy, 'HISTORY_DIR', history), \
                 mock.patch.object(deploy, 'preflight', return_value={}), \
                 mock.patch.object(deploy, 'run', return_value=''), \
                 mock.patch.object(deploy, 'image_id', return_value=ID), \
                 mock.patch.object(deploy, 'image_migration_hash', return_value=SHA), \
                 mock.patch.object(deploy, 'wait_for_provisioning_idle'), \
                 mock.patch.object(deploy, 'running_provisioning_attempts', return_value=0), \
                 mock.patch.object(deploy, 'compose', side_effect=fake_compose), \
                 self.assertRaisesRegex(deploy.DeploymentError, 'start failed'):
                deploy.deploy(manifest(), original, values, root)
            self.assertEqual(env_file.read_text(), original)
            self.assertEqual(len([args for args in calls if args[:1] == ['up']]), 2)


if __name__ == '__main__':
    main()
