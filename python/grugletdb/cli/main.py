# SPDX-License-Identifier: LGPL-3.0-only
"""Python counterpart of bin/grugletdb.php and the `python -m grugletdb` dispatcher.

Same commands, JSON output and exit codes as PHP: compact, gc, stats, integrity_check, quick_check, repack,
health, inspect, verify, verify-quick, tx-status, plus the administrative tools key, rekey, gcm-budget and backup.
main(argv) takes the arguments after the program name and returns the exit code.
"""
import json
import os
import sys

from . import pretty_json
from ..storage import keyenvelope
from ..storage.writer import Database, BinaryLsm, LocalStore, StorageBusy

USAGE = ('Usage: python -m grugletdb compact|gc|stats|integrity_check|quick_check|repack DATABASE_DIR '
         '[retained manifests for gc]; or history DATABASE_DIR [LIMIT]; or health|inspect|verify|verify-quick DATABASE_DIR; '
         'tx-status DATABASE_DIR TXID; or export DATABASE_DIR OUT_DIR [--snapshot=ID | --at=ISO8601]; '
         'import EXPORT_DIR NEW_DATABASE_DIR; salvage DATABASE_DIR OUT_DIR; journal-verify JOURNAL_DIR [DATABASE_DIR]; '
         'journal-replay JOURNAL_DIR NEW_DATABASE_DIR [--to-seq=N | --at=ISO8601] [--source=DATABASE_DIR]; or key|rekey|gcm-budget|backup ...')


def _database(path, encryption, nonblocking):
    from ..storage.operations import NonBlockingStore
    store = NonBlockingStore(path, encryption=encryption) if nonblocking else LocalStore(path, True, encryption)
    return Database(store, BinaryLsm(store, 16384, 262144), None, 0, 64, group_commit=False, compact_threshold=0)


def main(argv=None):
    argv = list(sys.argv[1:] if argv is None else argv)
    cmd = argv[0] if argv else ''
    if cmd in ('health', 'inspect', 'verify', 'verify-quick', 'tx-status'):
        from . import operations
        return operations.main(argv)
    if cmd in ('export', 'import', 'salvage'):
        from . import exportcmd
        return exportcmd.main(argv)
    if cmd in ('journal-verify', 'journal-replay'):
        from . import journalcmd
        return journalcmd.main(argv)
    if cmd == 'key':
        from . import key
        return key.main(argv[1:])
    if cmd == 'rekey':
        from . import rekey
        return rekey.main(argv[1:])
    if cmd == 'gcm-budget':
        from . import gcm_budget
        return gcm_budget.main(argv[1:])
    if cmd == 'backup':
        from . import backup
        return backup.main(argv[1:])
    try:
        if len(argv) < 2 or cmd not in ('compact', 'gc', 'stats', 'integrity_check', 'quick_check', 'repack', 'history'):
            raise ValueError(USAGE)
        path = argv[1]
        if not os.path.isfile(os.path.join(path, 'HEAD')):
            raise ValueError('Database HEAD not found')
        encryption = keyenvelope.from_environment(path)
        db = _database(path, encryption, cmd == 'gc')
        if cmd in ('integrity_check', 'quick_check'):
            from ..sql import integrity
            result = integrity.check(db, cmd == 'integrity_check')
        elif cmd == 'repack':
            result = {'repacked': db.compact(1)}
        elif cmd == 'compact':
            result = {'compacted': db.compact()}
        elif cmd == 'history':
            result = db.history(int(argv[2]) if len(argv) > 2 else 100)
        elif cmd == 'gc':
            result = db.collect(int(argv[2]) if len(argv) > 2 else 8)
        else:
            t = db.begin()
            try:
                result = {'snapshot': t.snapshot, 'runs': len(db.state(t.snapshot)['runs'])}
            finally:
                t.rollback()
        sys.stdout.write(pretty_json(result) + '\n')
        return 2 if isinstance(result, dict) and result.get('busy') else 0
    except StorageBusy:
        sys.stdout.write(json.dumps({'busy': True, 'deleted': 0, 'bytes': 0}, separators=(',', ':')) + '\n')
        return 2
    except Exception as e:
        sys.stderr.write(str(e) + '\n')
        return 1
