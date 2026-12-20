# SPDX-License-Identifier: LGPL-3.0-only
"""Python counterpart of bin/key.php: key envelope administration (offline)."""
import sys

from ..storage import keyenvelope


def main(argv):
    try:
        args = list(argv[1:])
        cmd = argv[0] if argv else ''
        if cmd in ('create', 'wrap'):
            if len(args) != (2 if cmd == 'create' else 3):
                raise ValueError('create ENVELOPE KEK | wrap ENVELOPE KEK RAW_MASTER')
            keyenvelope.create(args[0], args[1], args[2] if len(args) > 2 else None)
        elif cmd == 'rotate':
            if len(args) != 3:
                raise ValueError('rotate ENVELOPE OLD_KEK NEW_KEK')
            keyenvelope.rotate(*args)
        elif cmd == 'verify':
            if len(args) != 2:
                raise ValueError('verify ENVELOPE KEK')
            keyenvelope.from_files(*args)
        else:
            raise ValueError('Commands: create, wrap, rotate, verify. All paths must be outside database/archive. '
                             'Offline administration only.')
        sys.stdout.write('OK\n')
        return 0
    except Exception as e:
        sys.stderr.write(str(e) + '\n')
        return 1
