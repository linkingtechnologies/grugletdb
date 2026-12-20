# SPDX-License-Identifier: LGPL-3.0-only
"""Python counterpart of bin/backup.php: archives of a local store and its checkpoints.

main(argv) takes the arguments after the program name and returns the exit code (0, 2 when a collection was busy,
1 with the message on stderr). The output is PHP's json_encode(JSON_PRETTY_PRINT).
"""
import os
import re
import sys

from ..storage import keyenvelope
from ..storage.backup import BackupRepository
from ..storage.canonical_json import _string, float_text
from ..storage.operations import decode, InvalidArguments
from ..storage.phpcompat import utc_timestamp
from ..storage.writer import BinaryLsm, Database, LocalStore

_TIME = re.compile(r'\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})\Z')
_COUNT = re.compile(r'\A[1-9][0-9]*\Z')
_COMMANDS = ('Commands: full, incremental, list, verify, restore, retain, gc, checkpoint-create, checkpoint-list, '
             'checkpoint-delete')


def php_pretty(value, depth=0):
    """json_encode($value, JSON_PRETTY_PRINT): four spaces, escaped slashes, an empty array as []."""
    if isinstance(value, dict) and value:
        pad, inner = '    ' * depth, '    ' * (depth + 1)
        return '{\n' + ',\n'.join(inner + _string(str(k)).replace('/', '\\/') + ': ' + php_pretty(v, depth + 1)
                                  for k, v in value.items()) + '\n' + pad + '}'
    if isinstance(value, (list, tuple)) and value:
        pad, inner = '    ' * depth, '    ' * (depth + 1)
        return '[\n' + ',\n'.join(inner + php_pretty(v, depth + 1) for v in value) + '\n' + pad + ']'
    if isinstance(value, (dict, list, tuple)):
        return '[]'
    if isinstance(value, str):
        return _string(value).replace('/', '\\/')
    if isinstance(value, float):
        return float_text(value)
    if value is None:
        return 'null'
    if isinstance(value, bool):
        return 'true' if value else 'false'
    return str(value)


def _store(path):
    return LocalStore(path, encryption=keyenvelope.from_environment(path))


def _existing(path):
    if not os.path.isfile(os.path.join(path, 'HEAD')):
        raise InvalidArguments('HEAD not found: ' + path)
    return _store(path)


def _source_database(path):
    s = _existing(path)
    head = s.head()
    if head is not None:
        decode(s.get(head))
    return Database(s, BinaryLsm(s, 16384, 262144), compact_threshold=0)


def _fresh(path):
    if os.path.lexists(path) and (not os.path.isdir(path) or any(os.scandir(path))):
        raise InvalidArguments('Destination must be new or empty')
    return _store(path)


def _time_us(value):
    m = _TIME.match(value)
    if not m:
        raise InvalidArguments('Use ISO 8601 timestamp with timezone')
    y, mo, d, h, mi, s = (int(g) for g in m.groups()[:6])
    seconds = utc_timestamp(y, mo, d, h, mi, s)
    if seconds is None:
        raise InvalidArguments('Invalid timestamp')
    zone = m.group(8)
    if zone != 'Z':
        offset = int(zone[1:3]) * 3600 + int(zone[4:6]) * 60
        if int(zone[4:6]) > 59 or int(zone[1:3]) > 99:
            raise InvalidArguments('Invalid timestamp')
        seconds -= offset if zone[0] == '+' else -offset
    return seconds * 1000000 + int((m.group(7) or '').ljust(6, '0') or 0)


def _run(cmd, a):
    n = len(a)
    if cmd in ('full', 'incremental'):
        if n != 2:
            raise InvalidArguments('SOURCE ARCHIVE required')
        repository = BackupRepository(_fresh(a[1]) if cmd == 'full' else _existing(a[1]))
        return repository.capture(_source_database(a[0]), cmd == 'incremental')
    if cmd == 'list':
        if n != 1:
            raise InvalidArguments('ARCHIVE required')
        return BackupRepository(_existing(a[0])).entries()
    if cmd == 'verify':
        if n != 1:
            raise InvalidArguments('ARCHIVE required')
        return BackupRepository(_existing(a[0])).verify()
    if cmd == 'restore':
        if not (n == 2 or (n == 4 and a[2] in ('--snapshot', '--at'))):
            raise InvalidArguments('ARCHIVE DEST [--snapshot ID|--at ISO8601]')
        repository = BackupRepository(_existing(a[0]))
        destination = _fresh(a[1])
        return repository.restore(destination, a[3] if n == 4 and a[2] == '--snapshot' else None,
                                  _time_us(a[3]) if n == 4 and a[2] == '--at' else None)
    if cmd == 'retain':
        if not (n == 2 and _COUNT.match(a[1])):
            raise InvalidArguments('ARCHIVE COUNT required')
        return {'removed': BackupRepository(_existing(a[0])).retain(min(int(a[1]), 2 ** 63 - 1))}
    if cmd == 'gc':
        if n != 1:
            raise InvalidArguments('ARCHIVE required')
        return BackupRepository(_existing(a[0])).collect()
    if cmd == 'checkpoint-create':
        if n not in (2, 3):
            raise InvalidArguments('DATABASE NAME [SOURCE_CHECKPOINT] required')
        return {'snapshot': _existing(a[0]).create_checkpoint(a[1], a[2] if n == 3 else None)}
    if cmd == 'checkpoint-list':
        if n != 1:
            raise InvalidArguments('DATABASE required')
        return _existing(a[0]).checkpoints()
    if cmd == 'checkpoint-delete':
        if n != 2:
            raise InvalidArguments('DATABASE NAME required')
        _existing(a[0]).delete_checkpoint(a[1])
        return {'deleted': True}
    raise InvalidArguments(_COMMANDS)


def main(argv):
    try:
        result = _run(argv[0] if argv else '', list(argv[1:]))
        sys.stdout.write(php_pretty(result) + '\n')
        sys.stdout.flush()
        if isinstance(result, dict) and result.get('busy'):
            return 2
        return 0
    except Exception as e:
        sys.stderr.write(str(e) + '\n')
        return 1


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
