#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Windows: another program holding a database file open must delay a commit or refuse it, never leave it uncertain.

Antivirus, backup, indexing and synchronisation programs open files without allowing them to be replaced or deleted.
This test does the same through CreateFileW, with the sharing each case names.
"""
import ctypes, json, os, pathlib, subprocess, sys, tempfile, time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1]))
from portable import line

if os.name != 'nt':
    print('SKIP files held open by another program block nothing outside Windows')
    raise SystemExit(0)

ROOT = pathlib.Path(__file__).resolve().parents[2]
NOTHING, READ, ALL = 0, 1, 1 | 2 | 4  # FILE_SHARE_READ, FILE_SHARE_WRITE, FILE_SHARE_DELETE
kernel32 = ctypes.WinDLL('kernel32', use_last_error=True)
kernel32.CreateFileW.restype = ctypes.c_void_p
kernel32.CreateFileW.argtypes = [ctypes.c_wchar_p, ctypes.c_uint32, ctypes.c_uint32, ctypes.c_void_p,
                                 ctypes.c_uint32, ctypes.c_uint32, ctypes.c_void_p]
kernel32.CloseHandle.argtypes = [ctypes.c_void_p]

WORKER = r'''<?php
require $argv[1] . '/src/GrugletDB.php';
use GrugletDB\{Integrity, LocalStore};
use function GrugletDB\{openDatabase, openSql};
[, , $path, $action] = $argv;
$store = new LocalStore($path);
$sql = openSql($store);
if ($action === 'make') { $sql->execute('CREATE TABLE t(id INTEGER PRIMARY KEY)'); exit; }
echo "ready\n";
fgets(STDIN);
try {
    $value = match ($action) {
        'insert' => (bool) $sql->execute('INSERT INTO t VALUES(?)', [(int) $argv[4]]),
        'rows' => array_column($sql->query('SELECT id FROM t ORDER BY id')->rows, 0),
        'collect' => openDatabase('lsm-o1', $store)->collect(1),
        'checkpoint' => $store->createCheckpoint($argv[4]),
        'integrity' => Integrity::check(openDatabase('lsm-o1', $store, 0), true)['ok'],
    };
    echo json_encode(['ok' => $value]), "\n";
} catch (Throwable $e) {
    echo json_encode(['error' => get_class($e), 'message' => $e->getMessage()]), "\n";
}
'''


def check(condition, what):
    if not condition:
        raise AssertionError(what)


class Held:
    def __init__(self, path, share):
        self.handle = kernel32.CreateFileW(str(path), 0x80000000, share, None, 3, 0x80, None)
        check(self.handle != ctypes.c_void_p(-1).value, f'cannot hold {path}: {ctypes.get_last_error()}')

    def release(self):
        if self.handle is not None:
            kernel32.CloseHandle(self.handle)
            self.handle = None


with tempfile.TemporaryDirectory(prefix='gdb-held-') as temporary:
    worker = pathlib.Path(temporary) / 'worker.php'
    worker.write_text(WORKER, encoding='utf-8')
    database = pathlib.Path(temporary) / 'db'

    def command(action, *more):
        return ['php', '-n', str(worker), str(ROOT), str(database), action, *map(str, more)]

    def run(action, *more, hold=(), share=ALL, release_after=None):
        """Opens the database, then takes the holds, then lets the worker act."""
        process = subprocess.Popen(command(action, *more), stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        holds = []
        try:
            check(line(process, 30) == 'ready', f'{action}: worker did not start')
            holds = [Held(path, share) for path in hold]
            started = time.monotonic()
            process.stdin.write('go\n')
            process.stdin.flush()
            if release_after is not None:
                time.sleep(release_after)
                for held in holds:
                    held.release()
            answer = line(process, 60)
            check(answer, f'{action}: no answer')
            check(process.wait(30) == 0, f'{action}: worker failed')
            return json.loads(answer), time.monotonic() - started
        finally:
            for held in holds:
                held.release()
            if process.poll() is None:
                process.kill()
                process.wait()

    def rows():
        return run('rows')[0]['ok']

    subprocess.run(command('make'), check=True, timeout=60)
    head = database / 'HEAD'

    for number, (name, share) in enumerate((('readable', READ), ('unreadable', NOTHING)), 1):
        answer, seconds = run('insert', number, hold=[head], share=share, release_after=0.3)
        check(answer == {'ok': True}, f'brief hold, HEAD {name}: {answer}')
        check(seconds >= 0.3, f'brief hold, HEAD {name}: did not wait for the file')
    check(rows() == [1, 2], 'brief holds: rows')
    print('PASS a commit waits for a file that is held briefly')

    for name, share in (('readable', ALL), ('readable', READ), ('unreadable', NOTHING)):
        answer, seconds = run('insert', 3, hold=[head], share=share)
        check(answer.get('error') == 'GrugletDB\\StorageBusy', f'lasting hold, HEAD {name}: {answer}')
        check(rows() == [1, 2], f'lasting hold, HEAD {name}: the refused row must not be there')
    check(not list(database.glob('.tmp-*')), 'lasting hold: temporary files left behind')
    check(run('insert', 3)[0] == {'ok': True} and rows() == [1, 2, 3], 'the database must work after the hold')
    print('PASS a lasting hold refuses the commit with a certain outcome and leaves the database as it was')

    held = sorted((database / 'objects').iterdir())
    for number in range(4, 9):
        check(run('insert', number)[0] == {'ok': True}, 'filler rows')
    answer = run('collect', hold=held, share=READ)[0]
    check('ok' in answer, f'collection with held objects: {answer}')
    kept = [path for path in held if path.exists()]
    check(kept == held, 'held objects cannot have been deleted')
    second = run('collect')[0]
    check('ok' in second, f'collection after the holds: {second}')
    check(any(not path.exists() for path in held), 'released garbage is collected the next time')
    check(rows() == list(range(1, 9)) and run('integrity')[0] == {'ok': True}, 'rows and integrity after collection')
    print(f"PASS collection leaves held files for later ({answer['ok']['deleted']} then "
          f"{second['ok']['deleted']} objects deleted)")

    check('ok' in run('checkpoint', 'first')[0], 'first checkpoint')
    answer = run('checkpoint', 'second', hold=[database / 'CHECKPOINTS'], share=READ)[0]
    check(answer.get('error') == 'GrugletDB\\StorageBusy', f'held checkpoint catalog: {answer}')
    check('ok' in run('checkpoint', 'second')[0], 'checkpoint after the hold')
    print('PASS a held checkpoint catalog refuses the change with a certain outcome')
