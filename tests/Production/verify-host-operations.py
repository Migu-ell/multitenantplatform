#!/usr/bin/env python3
"""Exercise installed-backup command routing using a Docker stub, no database."""
import os
from pathlib import Path
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='saas-host-operation-') as directory:
    temp = Path(directory)
    stub = temp / 'docker'
    stub.write_text('#!/bin/sh\nprintf "%s|%s\\n" "$COMPOSE_FILE" "$*" >> "$STUB_LOG"\n')
    stub.chmod(0o700)
    env = dict(os.environ, PATH=f'{temp}:{os.environ["PATH"]}', SAAS_APP_PATH=str(root),
        APP_DOMAIN='operation-test.invalid', STUB_LOG=str(temp/'calls'),
        COMPOSE_FILE='compose.production.yaml:compose.pilot.yaml:compose.forecasting.yaml')
    for mode, expected in [('full', 'backup-full'), ('archive', 'binlog-archive')]:
        result = subprocess.run(['bash', str(root/'docker/production/backup/run-host-operation.sh'), mode],
            env=env, text=True, capture_output=True, timeout=5)
        assert result.returncode == 0
        assert expected in (temp/'calls').read_text()
    result = subprocess.run(['bash', str(root/'docker/production/backup/run-host-operation.sh'), 'recovery'],
        env=dict(env, RECOVERY_DRILL_ALLOWED='false'), text=True, capture_output=True, timeout=5)
    assert result.returncode == 78 and 'separate recovery host' in result.stderr
    assert all(row.startswith(env['COMPOSE_FILE']+'|') for row in (temp/'calls').read_text().splitlines())
    assert 'recovery-mysql' not in (temp/'calls').read_text()
print('Passed: backups inherit all Compose overrides; recovery requires separate-target opt-in; Docker was stubbed.')
