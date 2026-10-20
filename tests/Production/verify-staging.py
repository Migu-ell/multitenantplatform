#!/usr/bin/env python3
"""Small fail-closed checks for local staging ownership and frozen inputs."""

import importlib.util
from pathlib import Path
import subprocess
import tarfile
import tempfile
from unittest import mock


ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('staging', ROOT / 'scripts/staging.py')
stage = importlib.util.module_from_spec(spec)
spec.loader.exec_module(stage)


with mock.patch.object(stage, 'command', return_value='sha256:wrong'):
    try:
        stage.inspect_image('candidate:app', 'sha256:expected')
    except RuntimeError as error:
        assert 'identity mismatch' in str(error)
    else:
        raise AssertionError('Changed image tag was accepted.')

private = b'synthetic-private-password'
with mock.patch.object(stage.subprocess, 'run', return_value=subprocess.CompletedProcess(
    [], 23, private, private,
)):
    try:
        stage.command(['docker', 'compose', 'exec'], data=private)
    except RuntimeError as error:
        assert 'exit status 23' in str(error)
        assert private.decode() not in str(error)
    else:
        raise AssertionError('Failed container command was accepted.')

with tempfile.TemporaryDirectory(prefix='staging-verify-') as directory:
    root = Path(directory)
    archive = root / 'context.tar.gz'
    source = root / 'source'
    source.mkdir()
    (source / 'safe.txt').write_text('synthetic')
    with tarfile.open(archive, 'w:gz') as output:
        output.add(source / 'safe.txt', arcname='../escape.txt')
    try:
        stage.extract_context(archive, root / 'extract')
    except RuntimeError as error:
        assert 'unsafe path' in str(error)
    else:
        raise AssertionError('Escaping frozen context was accepted.')
    assert not (root / 'escape.txt').exists()

    with tarfile.open(archive, 'w:gz') as output:
        output.add(ROOT / 'scripts/staging.py', arcname='scripts/staging.py')
    stage.verify_frozen_runner(archive)
    with tarfile.open(archive, 'w:gz') as output:
        output.add(source / 'safe.txt', arcname='scripts/staging.py')
    try:
        stage.verify_frozen_runner(archive)
    except RuntimeError as error:
        assert 'differs from the frozen release' in str(error)
    else:
        raise AssertionError('Changed staging runner was accepted.')

    foreign = root / 'foreign'
    foreign.mkdir()
    (foreign / 'owner.json').write_text('{"project":"unrelated"}')
    with mock.patch.object(stage, 'command', side_effect=AssertionError('Docker was reached')):
        try:
            stage.cleanup(foreign, 'saas-staging-claimed', ['docker', 'compose'])
        except RuntimeError as error:
            assert 'ownership check failed' in str(error)
        else:
            raise AssertionError('Foreign staging state was accepted.')
    assert foreign.exists()

    state = root / 'saas-staging-frozen'
    (state / 'context').mkdir(parents=True)
    (state / 'compose.env').write_text('SYNTHETIC=1\n')
    for name in ('compose.production.yaml', 'compose.pilot.yaml',
                 'compose.forecasting.yaml', 'compose.staging.yaml'):
        (state / 'context' / name).write_text('services: {}\n')
    compose = stage.compose_args(state, 'saas-staging-synthetic')
    assert str(state / 'context/compose.staging.yaml') in compose
    assert str(ROOT / 'compose.staging.yaml') not in compose

print('Staging frozen-input and owner guards: passed')
