# SPDX-License-Identifier: LGPL-3.0-only
"""Python counterpart of bin/operations.php: health, inspect, verify, verify-quick and tx-status of a local store.

main(argv) takes the arguments after the program name and returns the exit code: 0 ok/committed, 1 not ok or error,
2 busy, 3 transaction not committed, 64 invalid arguments. The JSON line is the one PHP prints.
"""
import os
import re
import sys

from ..storage import keyenvelope, operations
from ..storage.canonical_json import encode
from ..storage.writer import StorageBusy

_LIMIT = re.compile(r'\A[1-9][0-9]{0,6}\Z')
_TXID = re.compile(r'\A[0-9a-f]{32}\Z')


def _output(report, code):
    sys.stdout.write(encode(report) + '\n')
    sys.stdout.flush()
    return code


def _limit(s):
    if not _LIMIT.match(s) or int(s) > 1000000:
        raise operations.InvalidArguments('Limit')
    return int(s)


def main(argv):
    args = list(argv)
    op = args[0] if args else ''
    try:
        tx = op == 'tx-status'
        inspect = op == 'inspect'
        if (op not in ('health', 'inspect', 'verify', 'verify-quick', 'tx-status') or len(args) < 2
                or len(args) > (4 if tx else (3 if inspect else 2))
                or (tx and (len(args) < 3 or not _TXID.match(args[2])))):
            raise operations.InvalidArguments('Usage')
        at = 3 if tx else 2
        limit = _limit(args[at]) if len(args) > at else 100000
        path = args[1]
        if ('://' in path or os.path.islink(path) or not os.path.isdir(path)
                or not os.path.isfile(os.path.join(path, 'STORAGE_MODE'))
                or not os.path.isdir(os.path.join(path, 'objects'))
                or not os.path.isfile(os.path.join(path, 'commit.lock'))):
            raise RuntimeError('Existing store required')
        # Ledger is external mutable state. Do not initialize a missing ledger lock via a health probe.
        budget = keyenvelope.Environment.get('GRUGLETDB_GCM_BUDGET')
        if not tx and budget is not None and (not os.path.isfile(budget + '.lock') or os.path.islink(budget + '.lock')):
            raise RuntimeError('Existing ledger lock required')
        enc = keyenvelope.from_environment(path)
        # Reconciliation is the one operation allowed to take an exclusive durability barrier.
        store = operations.NonBlockingStore(path, encryption=enc) if tx else operations.for_inspection(path, enc)
        if tx:
            r = operations.transaction_status(store, args[2], limit)
            return _output(r, 0 if r['status'] == 'committed' else 3)
        r = operations.inspect(store, 'quick' if op == 'verify-quick' else op, limit)
        return _output(r, 0 if r['status'] == 'ok' else 1)
    except StorageBusy:
        return _output({'schema': 1, 'scope': 'local_store', 'status': 'busy', 'reason': 'lock_contention'}, 2)
    except operations.InvalidArguments:
        return _output({'schema': 1, 'status': 'invalid_arguments',
                        'usage': 'health|inspect|verify|verify-quick DATABASE_DIR [inventory_limit for inspect]; '
                                 'tx-status DATABASE_DIR TXID [manifest_limit]'}, 64)
    except Exception:
        return _output({'schema': 1, 'scope': 'local_store', 'status': 'error',
                        'reason': 'store_or_configuration_unavailable'}, 1)


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
