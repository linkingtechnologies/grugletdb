# SPDX-License-Identifier: LGPL-3.0-only
"""journal-verify and journal-replay commands of python -m grugletdb (mirror of src/JournalCli.php).

main(argv) takes the arguments including the command and returns the exit code: 0 ok, 4 gaps, 2 busy, 1 error or
mismatch. One canonical JSON line goes to stdout.
"""
import os
import re
import sys

from .. import exportimport as ex
from ..storage import keyenvelope
from ..storage.canonical_json import encode
from ..storage.writer import StorageBusy

JOURNAL_USAGE = ('journal-verify JOURNAL_DIR [DATABASE_DIR]; journal-replay JOURNAL_DIR NEW_DATABASE_DIR '
                 '[--to-seq=N | --at=ISO8601] [--source=DATABASE_DIR]')


def _out(report, code):
    sys.stdout.write(encode(report) + '\n')
    sys.stdout.flush()
    return code


def main(argv):
    from ..journal import JournalError
    from .. import journaltools
    op = argv[0]
    args, to_seq, at, source = [], None, None, None
    try:
        for a in argv[1:]:
            if op == 'journal-replay' and a.startswith('--to-seq='):
                if to_seq is not None or at is not None or not re.fullmatch(r'[0-9]{1,15}', a[9:]):
                    raise ValueError('Usage')
                to_seq = int(a[9:])
            elif op == 'journal-replay' and a.startswith('--at='):
                if to_seq is not None or at is not None:
                    raise ValueError('Usage')
                at = a[5:]
                ex.iso_to_micros(at)
            elif op == 'journal-replay' and a.startswith('--source='):
                if source is not None or len(a) == 9:
                    raise ValueError('Usage')
                source = a[9:]
            elif a.startswith('--'):
                raise ValueError('Usage')
            else:
                args.append(a)
        if not (1 <= len(args) <= 2) if op == 'journal-verify' else len(args) != 2:
            raise ValueError('Usage')
    except ValueError:
        sys.stderr.write('Usage: python -m grugletdb ' + JOURNAL_USAGE + '\n')
        return 1
    try:
        if not os.path.isfile(os.path.join(args[0], 'commits.csv')) or not os.path.isfile(os.path.join(args[0], 'journal.json')):
            raise JournalError('Journal directory not found')
        if op == 'journal-verify':
            enc = keyenvelope.from_environment(args[1]) if len(args) > 1 else None
            r, code = journaltools.verify(args[0], args[1] if len(args) > 1 else None, enc)
        else:
            enc = keyenvelope.from_environment(args[1])
            r, code = journaltools.replay(args[0], args[1], to_seq, at, source, enc)
        return _out(r, code)
    except StorageBusy:
        return _out({'status': 'busy', 'reason': 'lock_contention'}, 2)
    except Exception as e:
        sys.stderr.write(str(e) + '\n')
        return _out({'status': 'error',
                     'error': str(e) if isinstance(e, (JournalError, ex.ExportError)) else 'store_or_configuration_unavailable'}, 1)
