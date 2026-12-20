# SPDX-License-Identifier: LGPL-3.0-only
"""Python counterpart of bin/gcm-budget.php: explicit administration of the GCM budget ledger."""
import os
import sys

from ..storage import keyenvelope
from ..storage.encryption import Aes256Gcm, EncryptionError, GcmBudget
from ..storage.writer import StorageError
from . import php_int, pretty_json


def _real(p):
    return os.path.realpath(p) if os.path.exists(p) else None


def main(argv):
    try:
        if len(argv) < 3 or len(argv) > 5:
            raise ValueError('Usage: gcm-budget.php init-fresh|status STORE LEDGER [CALL_LIMIT] [BYTE_LIMIT]')
        if keyenvelope.Environment.get('GRUGLETDB_GCM_BUDGET') is not None:
            raise StorageError('Unset GRUGLETDB_GCM_BUDGET for explicit ledger administration')
        provider = keyenvelope.from_environment(argv[1])
        if not isinstance(provider, Aes256Gcm):
            raise StorageError('AES key required')
        parent = _real(os.path.dirname(argv[2]) or '.')
        store = _real(argv[1])
        store_parent = _real(os.path.dirname(argv[1]) or '.')
        if parent is None or (store is None and store_parent is None):
            raise StorageError('Invalid store/ledger path')
        if store is None:
            store = os.path.join(store_parent, os.path.basename(argv[1]))
        path = os.path.join(parent, os.path.basename(argv[2]))
        if path == store or path.startswith(store + os.sep):
            raise StorageError('Ledger must be outside store')
        try:
            if argv[0] == 'init-fresh':
                if os.path.lexists(store):
                    raise StorageError('Fresh store path must not exist; key must also be new and unused')
                ledger = GcmBudget.initialize(provider, path,
                                              php_int(argv[3]) if len(argv) > 3 else 16777216,
                                              php_int(argv[4]) if len(argv) > 4 else 1099511627776)
            elif argv[0] == 'status' and len(argv) == 3:
                ledger = GcmBudget.open_ledger(provider, path)
            else:
                raise ValueError('Unknown command')
            status = ledger.status()
        except EncryptionError as e:
            raise StorageError(str(e))
        sys.stdout.write(pretty_json(status) + '\n')
        return 0
    except Exception as e:
        sys.stderr.write(str(e) + '\n')
        return 1
