# SPDX-License-Identifier: LGPL-3.0-only
"""Integrity check of one snapshot (port of src/Integrity.php): physical verification of every run and block, then
SQL catalog, rows, constraints, foreign keys, AUTOINCREMENT sequences and O1 secondary indexes cross-checked against
the rows. Raises StorageError on the first violation. The report equals PHP's except `seconds`."""
import json
import re
import time

from ..storage.sqlreader import rowid_from_hex
from ..storage.writer import StorageError
from . import values as Values
from .constraints import Constraints
from .orderedkey import OrderedKey
from .semantic_profile import SemanticProfile
from .values import SqlError

_ID = re.compile(r'\A[0-9a-f]{32}\Z')
_SUFFIX = re.compile(r'\A[0-9a-f]{16}\Z')
_HEXRUN = re.compile(r'\A(?:[0-9a-f]{2})+\Z')


def _require(ok, why):
    if not ok:
        raise StorageError(why)


def _is_id(v):
    return isinstance(v, str) and _ID.match(v) is not None


def _is_suffix(v):
    return isinstance(v, str) and _SUFFIX.match(v) is not None


def _is_bool(v):
    return isinstance(v, bool)


def _tuple(index, row):
    key, null = '', False
    colls = index.get('coll') or []
    for i, c in enumerate(index['cols']):
        v = SemanticProfile.fold(row[c], colls[i] if i < len(colls) else None)
        null = null or v is None
        key += OrderedKey.value(v).hex() + ':'
    return key, null


def _row(schema, suffix, raw):
    try:
        values = Values.decode_row(raw)
    except SqlError as e:
        raise StorageError(str(e)) from e
    _require(len(values) == len(schema['cols']), 'Row arity mismatch')
    row = {c['name']: v for c, v in zip(schema['cols'], values)}
    for c in schema['cols']:
        _require(not (c['notnull'] and row[c['name']] is None), 'NOT NULL violated')
    if schema['pk'] is not None:
        _require(row[schema['pk']] == rowid_from_hex(suffix), 'Primary key/ROWID mismatch')
    return row


def _name(raw):
    return raw.decode('utf-8', 'replace') if isinstance(raw, bytes) else raw


def check(db, sql=True, snapshot=None, lease=True):
    lease = db.store.protect() if lease else None
    start = time.monotonic()
    try:
        head = snapshot if snapshot is not None else db.store.head()
        if head is not None:
            m = json.loads(db.store.get(head))
            _require(m.get('format') == 4 and 'parent' in m, 'Manifest format')
        state = db.read_manifest(head)['state'] if head is not None else db.engine.empty()
        engine = db.engine
        physical = engine.verify_state(state)
        tables, indexes, names, expected, actual, guards = {}, {}, {}, {}, {}, {}
        table_names, sequence_checked = {}, set()
        row_count = visible = 0
        if sql:
            for key, raw in engine.range(state, b'sql:s:', b'sql:s;'):
                s = json.loads(raw)
                tid, name = s.get('id'), s.get('table')
                _require(_is_id(tid) and isinstance(name, str) and key == b'sql:s:' + name.encode().hex().encode()
                         and tid not in tables, 'Invalid or duplicate table catalog')
                _require(isinstance(s.get('cols'), list) and s['cols'] and 'pk' in s, 'Invalid columns')
                cols, pk = {}, None
                for c in s['cols']:
                    n = c.get('name')
                    _require(isinstance(n, str) and n not in cols and isinstance(c.get('type'), str)
                             and c.get('aff') == Values.affinity(c['type']) and _is_bool(c.get('pk'))
                             and _is_bool(c.get('notnull')), 'Invalid column catalog')
                    cols[n] = True
                    if c['pk']:
                        _require(pk is None, 'Multiple primary keys')
                        pk = n
                _require(pk == s['pk'], 'Primary key catalog mismatch')
                tables[tid] = s
                table_names[name] = tid
                for idx in s.get('indexes') or []:
                    iid, iname = idx.get('id'), idx.get('name')
                    _require(_is_id(iid) and iid not in indexes and isinstance(iname, str) and iname not in names
                             and isinstance(idx.get('cols'), list) and idx['cols'] and _is_bool(idx.get('unique'))
                             and _is_bool(idx.get('auto')), 'Invalid index catalog')
                    for c in idx['cols']:
                        _require(c in cols, 'Unknown indexed column')
                    indexes[iid] = (tid, idx)
                    names[iname] = (name, idx['auto'])
                    expected[iid], actual[iid], guards[iid] = [0, 0], 0, 0
        for s in tables.values():
            for fk in s.get('foreign') or []:
                _require(fk['table'] in table_names and fk['column'] in [c['name'] for c in s['cols']],
                         'Invalid foreign key catalog')
                parent = tables[table_names[fk['table']]]
                _require(parent['pk'] is not None and parent['pk'] == fk['parent'], 'Foreign key parent mismatch')
        for key, raw in engine.rows(state):
            visible += 1
            if not sql or key.startswith(b'sql:s:'):
                continue
            if key.startswith(b'sql:i:'):
                h = key[6:].decode('latin-1')
                _require(_HEXRUN.match(h) is not None, 'Invalid index name key')
                n = bytes.fromhex(h).decode('utf-8', 'replace')
                _require(n in names and names[n] == (_name(raw), False), 'Orphan or invalid index name mapping')
                continue
            if not key.startswith(b'sql:'):
                continue  # mixed KV/SQL stores allowed
            parts = key.decode('latin-1').split(':', 3)
            kind = parts[1] if len(parts) > 1 else ''
            tid = parts[2] if len(parts) > 2 else ''
            tail = parts[3] if len(parts) > 3 else ''
            if kind in ('q', 'v', 'g'):
                _require(re.match(rb'\A-?[0-9]+\Z', raw) is not None
                         and (tid in ('user_version', 'schema_version') if kind == 'v' else tid == ''),
                         'Invalid catalog counter')
                continue
            if kind == 'w':
                try:
                    v = json.loads(raw)
                except ValueError:
                    v = None
                _require(isinstance(v, dict) and isinstance(v.get('name'), str)
                         and key == b'sql:w:' + v['name'].encode().hex().encode()
                         and isinstance(v.get('body'), str) and isinstance(v.get('sql'), str)
                         and v['name'] not in table_names and (v.get('cols') is None or isinstance(v['cols'], list)),
                         'Invalid view catalog')
                continue
            if kind == 'a':
                _require(tid in tables and tables[tid].get('autoincrement') is True and tables[tid]['pk'] is not None
                         and tail == '' and re.match(rb'\A(?:0|[1-9][0-9]*)\Z', raw) is not None
                         and int(raw) < 2 ** 63, 'Invalid AUTOINCREMENT sequence')
                continue
            if kind == 'r':
                _require(tid in tables and _is_suffix(tail), 'Orphan row or invalid row key')
                schema = tables[tid]
                row = _row(schema, tail, raw)
                row_count += 1
                if schema.get('autoincrement') and tid not in sequence_checked:
                    _require(engine.get(state, b'sql:a:' + tid.encode()) is not None, 'Missing AUTOINCREMENT sequence')
                    sequence_checked.add(tid)
                rid = rowid_from_hex(tail)
                for alias in ('rowid', '_rowid_', 'oid'):
                    row[alias] = rid
                try:
                    Constraints.check_constraints(schema, row)
                    for fk in schema.get('foreign') or []:
                        pid = Constraints.foreign_parent_id(row[fk['column']])
                        if pid is not None:
                            _require(engine.get(state, ('sql:r:%s:%016x' % (table_names[fk['table']],
                                                                            (pid + (1 << 63)) & (2 ** 64 - 1))).encode())
                                     is not None, 'FOREIGN KEY violated')
                except SqlError as e:
                    raise StorageError(str(e)) from e
                for idx in schema.get('indexes') or []:
                    _, null = _tuple(idx, row)
                    expected[idx['id']][0] += 1
                    if idx['unique'] and not null:
                        expected[idx['id']][1] += 1
                continue
            _require(kind in ('o1', 'u') and tid in indexes, 'Orphan or unknown SQL key')
            table_id, idx = indexes[tid]
            suffix = tail[-16:] if kind != 'u' else raw.decode('latin-1')
            _require(_is_suffix(suffix), 'Invalid index ROWID')
            r = engine.get(state, ('sql:r:%s:%s' % (table_id, suffix)).encode())
            _require(r is not None, 'Dangling index entry')
            indexed = _row(tables[table_id], suffix, r)
            tup, null = _tuple(idx, indexed)
            if kind != 'u':
                _require(tail == tup + suffix, 'Index tuple mismatch')
                if raw != b'':
                    _require(raw == Values.encode_row([indexed[c] for c in idx['cols']]), 'Covering payload mismatch')
                actual[tid] += 1
            else:
                _require(idx['unique'] and not null and tail == tup, 'Unique guard mismatch')
                guards[tid] += 1
        for iid, (table_id, idx) in indexes.items():
            _require(expected[iid] == [actual[iid], guards[iid]], 'Missing index entry or unique guard')
            if not idx['auto']:
                _require(_name(engine.get(state, b'sql:i:' + idx['name'].encode().hex().encode()))
                         == tables[table_id]['table'], 'Missing index name mapping')
        return {'ok': True, 'snapshot': head, 'physical': physical, 'visible_keys': visible, 'sql_checked': sql,
                'tables': len(tables), 'rows': row_count, 'indexes': len(indexes), 'index_entries': sum(actual.values()),
                'unique_guards': sum(guards.values()), 'seconds': time.monotonic() - start}
    finally:
        if lease is not None:
            lease.release()
