#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Eight processes insert and increment at once, with automatic GC running.

Set PHP_ARGS to pass extra interpreter options, for example to load openssl.
"""
import json
import os
import pathlib
import shlex
import shutil
import subprocess
import sys
import tempfile

WORKER = pathlib.Path(__file__).resolve().parent / 'autocommit_worker.php'
PHP = [shutil.which('php') or 'php', '-n', *shlex.split(os.environ.get('PHP_ARGS', ''))]


def main():
    for label, encrypt in (('plain', ''), ('encrypted', '1')):
        with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as directory:
            database = str(pathlib.Path(directory) / 'db')
            env = dict(os.environ, GRUGLET_TEST_ENCRYPT=encrypt)
            command = [*PHP, str(WORKER)]
            subprocess.run([*command, 'init', database], env=env, check=True, timeout=60)
            workers = [
                subprocess.Popen([*command, 'worker', database, str(n)], env=env, text=True,
                                 stdout=subprocess.PIPE, stderr=subprocess.PIPE)
                for n in range(8)
            ]
            for process in workers:
                out, err = process.communicate(timeout=500)
                if process.returncode or out != 'ok':
                    sys.exit(f'FAIL {label} worker: {(out + err)[-800:]}')
            result = json.loads(subprocess.check_output([*command, 'check', database], env=env, timeout=120))
            if result != {'rows': 320, 'counter': 320, 'integrity': True}:
                sys.exit(f'FAIL {label}: {result}')
            print(f'Autocommit concurrency {label}: 8 processes, 320 inserts, 320 increments PASS')


if __name__ == '__main__':
    main()
