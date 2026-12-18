#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Python FileLock and PHP flock() must exclude each other on the same lock file (both directions)."""
import argparse
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import writer  # noqa: E402

PHP_TRY = ("$f=fopen($argv[1],'c+b');$m=$argv[2]==='ex'?LOCK_EX:LOCK_SH;"
           "echo flock($f,$m|LOCK_NB)?'got':'busy';")
PHP_HOLD = ("$f=fopen($argv[1],'c+b');flock($f,$argv[2]==='ex'?LOCK_EX:LOCK_SH);echo \"held\\n\";"
            "fflush(STDOUT);fgets(STDIN);")


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    args = p.parse_args()
    php = [args.php, *(args.php_arg or ['-n', *([] if subprocess.Popen.__init__.__name__ == '_with_flags' else json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]')))])]
    path = os.path.join(tempfile.mkdtemp(prefix='gdb-lock-'), 'commit.lock')

    def php_try(mode):
        return subprocess.run([*php, '-r', PHP_TRY, path, mode], capture_output=True, text=True).stdout

    def check(label, got, want):
        if got != want:
            print('FAIL', label, 'got', got, 'expected', want)
            sys.exit(1)

    for held, other, want in (('ex', 'ex', 'busy'), ('ex', 'sh', 'busy'), ('sh', 'ex', 'busy'), ('sh', 'sh', 'got')):
        with writer.FileLock(path, held == 'ex'):
            check('python %s held, php %s' % (held, other), php_try(other), want)
    check('python released', php_try('ex'), 'got')
    for held, other, want in (('ex', 'ex', 'busy'), ('ex', 'sh', 'busy'), ('sh', 'ex', 'busy'), ('sh', 'sh', 'got')):
        holder = subprocess.Popen([*php, '-r', PHP_HOLD, path, held], stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                  text=True)
        try:
            check('php hold start', holder.stdout.readline().strip(), 'held')
            try:
                writer.FileLock(path, other == 'ex', True).acquire().release()
                got = 'got'
            except writer.StorageBusy:
                got = 'busy'
            check('php %s held, python %s' % (held, other), got, want)
        finally:
            holder.stdin.close()
            holder.wait()
    print('PASS lock interop: Python FileLock and PHP flock exclude each other (8 combinations)')


if __name__ == '__main__':
    main()
