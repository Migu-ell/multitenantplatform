#!/usr/bin/env python3
"""Bounded safety checks for local release publication gates."""

import importlib.util
import io
import json
from pathlib import Path
import tarfile
import tempfile
from unittest import TestCase, main, mock


ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location('release', ROOT / 'scripts/release.py')
release = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(release)
SHA = 'a' * 64
IMAGE = 'sha256:' + SHA


class ReleaseTests(TestCase):
    def fixture(self, directory):
        folder = Path(directory) / '20261007000000-abcdef1234'
        folder.mkdir()
        archive = folder / 'context.tar.gz'
        with tarfile.open(archive, 'w:gz') as stream:
            for name, content in [('Dockerfile.production', b'FROM scratch'),
                                  ('database/migrations/one.php', b'<?php')]:
                member = tarfile.TarInfo(name)
                member.size = len(content)
                stream.addfile(member, io.BytesIO(content))
        catalog = release.archive_catalog(archive)
        context_hash = release.digest(archive.read_bytes())
        manifest = {
            'format': 1, 'release_id': folder.name,
            'source': {'context_sha256': context_hash,
                       'content_sha256': release.catalog_hash(catalog)},
            'images': {role: {'local_ref': f'local/{role}:test', 'image_id': IMAGE}
                       for role in ('app', 'web', 'ml')},
        }
        (folder / 'release.json').write_text(json.dumps(manifest))
        return folder, manifest

    def test_matching_staging_is_required_for_publication(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder, manifest = self.fixture(tmp)
            with self.assertRaisesRegex(release.ReleaseError, 'no staging'):
                release.load_staging(folder, manifest)
            stage = {'format': 1, 'release_id': folder.name, 'status': 'passed',
                     'source_context_sha256': manifest['source']['context_sha256'],
                     'image_ids': {role: IMAGE for role in ('app', 'web', 'ml')},
                     'checks': sorted(release.STAGING_CHECKS)}
            (folder / 'staging.json').write_text(json.dumps(stage))
            self.assertEqual(release.load_staging(folder, manifest), stage)
            stage['image_ids']['web'] = 'sha256:' + 'b' * 64
            (folder / 'staging.json').write_text(json.dumps(stage))
            with self.assertRaisesRegex(release.ReleaseError, 'different image'):
                release.load_staging(folder, manifest)

    def test_passed_staging_without_login_and_retry_check_is_rejected(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder, manifest = self.fixture(tmp)
            stage = {'format': 1, 'release_id': folder.name, 'status': 'passed',
                     'source_context_sha256': manifest['source']['context_sha256'],
                     'image_ids': {role: IMAGE for role in ('app', 'web', 'ml')},
                     'checks': ['central_migration', 'grant_reconciliation', 'eight_services_healthy']}
            (folder / 'staging.json').write_text(json.dumps(stage))
            with self.assertRaisesRegex(release.ReleaseError, 'every required'):
                release.load_staging(folder, manifest)

    def test_changed_context_fails_before_publication(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder, _ = self.fixture(tmp)
            with mock.patch.object(release, 'docker_image_id', return_value=IMAGE):
                release.load_release(folder)
                with (folder / 'context.tar.gz').open('ab') as stream:
                    stream.write(b'changed')
                with self.assertRaisesRegex(release.ReleaseError, 'context changed'):
                    release.load_release(folder)

    def test_publish_never_pushes_without_staging(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder, _ = self.fixture(tmp)
            with mock.patch.object(release, 'docker_image_id', return_value=IMAGE), \
                 mock.patch.object(release, 'command') as command:
                with self.assertRaises(release.ReleaseError):
                    release.publish(folder)
                command.assert_not_called()

    def test_release_name_rejects_path_escape(self):
        with self.assertRaisesRegex(release.ReleaseError, 'Invalid release ID'):
            release.release_folder('../private')


if __name__ == '__main__':
    main()
