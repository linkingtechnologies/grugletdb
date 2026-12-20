# SPDX-License-Identifier: LGPL-3.0-only
"""export, import and salvage commands of python -m grugletdb (mirror of src/ExportCli.php).

main(argv) takes the arguments including the command and returns the exit code: 0 ok, 4 partial salvage, 2 busy,
1 error or nothing recovered. One canonical JSON line goes to stdout.
"""
import os
import re
import sys

from .. import exportimport as ex
from .. import salvage
from ..storage import keyenvelope, operations
from ..storage.canonical_json import encode
from ..storage.writer import StorageBusy

EXPORT_USAGE = ('export DATABASE_DIR OUT_DIR [--snapshot=ID | --at=ISO8601]; import EXPORT_DIR NEW_DATABASE_DIR; '
                'salvage DATABASE_DIR OUT_DIR')


def _out(report, code):
    sys.stdout.write(encode(report) + '\n')
    sys.stdout.flush()
    return code


def main(argv):
    op = argv[0]
    args, snapshot, at = [], None, None
    try:
        for a in argv[1:]:
            if op == 'export' and a.startswith('--snapshot='):
                if snapshot is not None or at is not None:
                    raise ValueError('Usage')
                snapshot = a[11:]
                if not re.fullmatch(r'[0-9a-f]{64}', snapshot):
                    raise ValueError('Usage')
            elif op == 'export' and a.startswith('--at='):
                if snapshot is not None or at is not None:
                    raise ValueError('Usage')
                at = a[5:]
                ex.iso_to_micros(at)
            elif a.startswith('--'):
                raise ValueError('Usage')
            else:
                args.append(a)
        if len(args) != 2:
            raise ValueError('Usage')
    except ValueError:
        sys.stderr.write('Usage: python -m grugletdb ' + EXPORT_USAGE + '\n')
        return 1
    src, dst = args
    try:
        if op == 'import':
            if not os.path.isfile(os.path.join(src, ex.MANIFEST)):
                raise ex.ExportError('Export directory not found')
            r = ex.import_export(src, dst, keyenvelope.from_environment(dst))
            return _out({'status': 'ok', **r}, 0)
        if not os.path.isdir(src) or os.path.islink(src) or not os.path.isdir(os.path.join(src, 'objects')):
            raise ex.ExportError('Existing store required')
        enc = keyenvelope.from_environment(src)
        if op == 'salvage':
            r, code = salvage.run(src, dst, enc)
            return _out({'status': r['status'], 'partial': r['partial'], 'chosen_snapshot': r['chosen_snapshot'],
                         'tables': len(r['tables']), 'rows': r['rows'],
                         'skipped_snapshots': len(r['skipped_snapshots']),
                         'unreadable_objects': len(r['unreadable_objects'])}, code)
        if (not os.path.isfile(os.path.join(src, 'STORAGE_MODE'))
                or not os.path.isfile(os.path.join(src, 'commit.lock'))):
            raise ex.ExportError('Existing store required')
        r = ex.export_store(operations.for_inspection(src, enc), src, dst, snapshot, at)
        return _out({'status': 'ok', 'snapshot': r['snapshot'], 'time_us': r['time_us'], 'tables': len(r['tables']),
                     'rows': r['rows'], 'views': r['views']}, 0)
    except StorageBusy:
        return _out({'status': 'busy', 'reason': 'lock_contention'}, 2)
    except Exception as e:
        detail = e.__cause__
        sys.stderr.write(str(e) + (': ' + str(detail) if detail is not None else '') + '\n')
        return _out({'status': 'error',
                     'error': str(e) if isinstance(e, ex.ExportError) else 'store_or_configuration_unavailable'}, 1)
