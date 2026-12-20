# SPDX-License-Identifier: LGPL-3.0-only
"""Python counterpart of bin/rekey.php: copy one snapshot of an encrypted store into a new encryption domain."""
import os
import sys

from ..storage import keyenvelope, migration
from ..storage.writer import LocalStore, StorageError, check_id, open_database
from . import pretty_json


def main(argv):
    try:
        if len(argv) < 2 or len(argv) > 4:
            raise ValueError('Usage: rekey.php SOURCE NEW_DESTINATION [--snapshot=ID] [--kv]')
        source = os.path.realpath(argv[0]) if os.path.exists(argv[0]) else None
        dest_parent = os.path.dirname(argv[1]) or '.'
        parent = os.path.realpath(dest_parent) if os.path.exists(dest_parent) else None
        base = os.path.basename(argv[1])
        if (source is None or not os.path.isfile(os.path.join(source, 'HEAD')) or parent is None
                or base in ('.', '..', '')):
            raise StorageError('Invalid source or destination parent')
        destination = os.path.join(parent, base)
        if (destination == source or destination.startswith(source + os.sep) or os.path.lexists(destination)):
            raise StorageError('Destination must be a new directory outside the source')
        snapshot = None
        sql = True
        for arg in argv[2:]:
            if arg == '--kv':
                sql = False
            elif arg.startswith('--snapshot='):
                snapshot = arg[11:]
                check_id(snapshot)
            else:
                raise ValueError('Unknown option')
        src = keyenvelope.from_environment(source, 'GRUGLETDB_SRC_')
        dst = keyenvelope.from_environment(destination, 'GRUGLETDB_DST_')
        if dst is None:
            raise StorageError('Destination key configuration required')
        # Reserve a new directory; never reuse an incomplete migration automatically.
        try:
            os.mkdir(destination, 0o700)
        except OSError:
            raise StorageError('Cannot reserve new destination directory')
        db = open_database(source, encryption=src, compact_threshold=0)
        if db.store.head() is None:
            raise StorageError('Empty source')
        result = migration.copy(db, LocalStore(destination, encryption=dst), snapshot, sql)
        sys.stdout.write(pretty_json(result) + '\n')
        return 0
    except Exception as e:
        sys.stderr.write(str(e) + '\nDo not cut over. Inspect destination if created; preserve source and both keys.'
                         '\n')
        return 1
