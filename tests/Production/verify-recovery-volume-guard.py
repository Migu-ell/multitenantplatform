#!/usr/bin/env python3
"""Rejected recovery targets must cause no Docker operations, including EXIT cleanup."""
import os
from pathlib import Path
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='saas-recovery-guard-') as directory:
    temp = Path(directory)
    stub = temp / 'docker'
    stub.write_text('#!/bin/sh\nprintf "%s\\n" "$*" >> "$STUB_LOG"\nexit 0\n')
    stub.chmod(0o700)
    env = dict(os.environ, PATH=f'{temp}:{os.environ["PATH"]}', STUB_LOG=str(temp/'calls'),
        RECOVERY_MYSQL_VOLUME_NAME='saas_recovery_guard_mysql',
        RECOVERY_DRILL_WORK_VOLUME_NAME='saas_recovery_guard_work')
    for variable in ['RECOVERY_MYSQL_VOLUME_NAME', 'RECOVERY_DRILL_WORK_VOLUME_NAME']:
        for value in ['production_data', '../unexpected', '']:
            # Empty env is a valid default in the operator script; test explicit invalid targets only.
            if value == '':
                continue
            result = subprocess.run(['bash', str(root/'docker/production/backup/run-recovery-drill.sh')],
                cwd=root, env=dict(env, **{variable: value}), text=True, capture_output=True, timeout=5)
            assert result.returncode == 78, (variable, value, result.returncode)
            assert 'Refusing unexpected recovery volume name' in result.stderr
            assert not (temp/'calls').exists(), f'Docker ran after invalid {variable}: {(temp/"calls").read_text()}'
print('Passed: four invalid recovery-volume cases exit before Docker or cleanup can inspect/delete a volume.')
