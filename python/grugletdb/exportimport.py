# SPDX-License-Identifier: LGPL-3.0-only
"""Human-readable export (schema.sql + CSV per table) and import of a GrugletDB SQL store.

Exact mirror of src/Export.php: both runtimes write byte-identical exports. Format and guarantees:
docs/EXPORT_AND_SALVAGE.md.
"""
import hashlib
import json
import os
import re
import shutil
import struct

from . import csvcodec
from .csvcodec import CsvReader, CsvWriter, encode_row
from .sql import values
from .sql.connection import Connection
from .sql.integrity import check as integrity_check
from .storage import canonical_json
from .storage.manifestmetadata import ManifestMetadata
from .storage.writer import BinaryLsm, FileLock, open_database, LocalStore

FORMAT = 'grugletdb-export-v1'
MANIFEST = 'grugletdb-export.json'


class ExportError(RuntimeError):
    pass


class LsmSource:
    def __init__(self, lsm, state):
        self.lsm, self.state = lsm, state

    def range(self, lo, hi):
        return self.lsm.range(self.state, lo, hi)


class MemorySource:
    """Sorted in-memory entries; used by salvage after merging the readable blocks of damaged runs."""

    def __init__(self, entries):
        self.items = sorted(entries.items())

    def range(self, lo, hi):
        for k, v in self.items:
            if k < lo:
                continue
            if k >= hi:
                return
            yield k, v


def quote(name):
    return '"' + name.replace('"', '""') + '"'


_RESERVED = re.compile(r'\A(con|prn|aux|nul|com[0-9]|lpt[0-9])(_.*)?\Z')


def file_name(table):
    if re.fullmatch(r'[a-z0-9_]{1,64}', table) and not _RESERVED.match(table):
        return table
    return 'x_' + hashlib.sha256(table.encode('utf-8')).hexdigest()[:32]


_ISO = re.compile(r'\A([0-9]{4})-([0-9]{2})-([0-9]{2})[T ]([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{1,6}))?'
                  r'(Z|[+-][0-9]{2}:[0-9]{2})?\Z')


def iso_to_micros(s):
    """ISO 8601 (UTC when no offset is given) to microseconds since the epoch."""
    m = _ISO.match(s)
    if m is None:
        raise ValueError('Invalid ISO 8601 time')
    y, mo, d, h, mi, se = (int(x) for x in m.groups()[:6])
    if mo < 1 or mo > 12 or d < 1 or d > 31 or h > 23 or mi > 59 or se > 59:
        raise ValueError('Invalid ISO 8601 time')
    if mo <= 2:
        y -= 1
    era = y // 400
    yoe = y - era * 400
    doy = (153 * (mo + (-3 if mo > 2 else 9)) + 2) // 5 + d - 1
    doe = yoe * 365 + yoe // 4 - yoe // 100 + doy
    days = era * 146097 + doe - 719468
    secs = days * 86400 + h * 3600 + mi * 60 + se
    zone = m.group(8) or ''
    if zone and zone != 'Z':
        off = int(zone[1:3]) * 3600 + int(zone[4:6]) * 60
        secs -= -off if zone[0] == '-' else off
    frac = int(m.group(7).ljust(6, '0')) if m.group(7) else 0
    return secs * 1000000 + frac


def pretty(v, depth=0):
    """Deterministic pretty printer (2 spaces); scalars use the canonical JSON encoder."""
    if not isinstance(v, (list, dict)) or not v:
        return canonical_json.encode(v)
    pad, end = '  ' * (depth + 1), '  ' * depth
    if isinstance(v, list):
        return '[\n' + ',\n'.join(pad + pretty(i, depth + 1) for i in v) + '\n' + end + ']'
    return '{\n' + ',\n'.join(pad + canonical_json.encode(str(k)) + ': ' + pretty(i, depth + 1)
                              for k, i in v.items()) + '\n' + end + '}'


def _get(src, key):
    for k, v in src.range(key, key + b'\0'):
        return v if k == key else None
    return None


def ensure_empty_dir(out):
    if os.path.islink(out) or (os.path.exists(out) and not os.path.isdir(out)):
        raise ExportError('Output must be a directory')
    if os.path.isdir(out):
        if os.listdir(out):
            raise ExportError('Output directory must be empty')
    else:
        os.makedirs(out, exist_ok=True)


def prepare_dir(out):
    ensure_empty_dir(out)
    os.makedirs(os.path.join(out, 'data'), exist_ok=True)


def wipe(path):
    if not os.path.isdir(path):
        return
    for f in os.listdir(path):
        p = os.path.join(path, f)
        if os.path.isdir(p) and not os.path.islink(p):
            shutil.rmtree(p, ignore_errors=True)
        else:
            try:
                os.unlink(p)
            except OSError:
                pass


def export(src, out, info, tolerant=False):
    """Write the export of one snapshot into out and verify it by reading it back.

    info: snapshot, time_us, partial. With tolerant, damaged catalog entries and rows are skipped and listed in
    'problems' instead of failing. Returns {'tables': [...], 'rows': n, 'problems': [...], 'views': n}."""
    prepare_dir(out)
    try:
        return _write(src, out, info, tolerant)
    except Exception as e:
        wipe(out)
        if isinstance(e, ExportError):
            raise
        raise ExportError('Export failed') from e


def _statement(sql):
    sql = sql.rstrip(' \t\r\n;')
    last = sql.rfind('\n')
    tail = sql if last < 0 else sql[last + 1:]
    return sql + ('\n;' if '--' in tail else ';') + '\n'


def _write(src, out, info, tolerant):
    problems, tables = [], []
    for key, raw in src.range(b'sql:s:', b'sql:s;'):
        suffix = key[6:].decode('ascii', 'replace')
        try:
            s = json.loads(raw)
            ok = (isinstance(s, dict) and isinstance(s.get('table'), str)
                  and key == b'sql:s:' + s['table'].encode('utf-8').hex().encode()
                  and isinstance(s.get('id'), str) and re.fullmatch(r'[0-9a-f]{32}', s['id']) is not None
                  and isinstance(s.get('cols'), list) and s['cols']
                  and isinstance(s.get('sql'), str) and isinstance(s.get('seq'), int)
                  and not isinstance(s['seq'], bool))
            if ok:
                for c in s['cols']:
                    ok = ok and isinstance(c, dict) and isinstance(c.get('name'), str)
            if not ok:
                raise ExportError('Invalid table catalog')
            tables.append(s)
        except Exception:
            if not tolerant:
                raise ExportError('Invalid table catalog entry ' + suffix)
            problems.append('table_catalog_invalid:' + suffix)
    views = []
    for key, raw in src.range(b'sql:w:', b'sql:w;'):
        try:
            v = json.loads(raw)
            ok = (isinstance(v, dict) and isinstance(v.get('name'), str) and isinstance(v.get('sql'), str)
                  and isinstance(v.get('seq'), int) and not isinstance(v['seq'], bool)
                  and key == b'sql:w:' + v['name'].encode('utf-8').hex().encode())
        except Exception:
            ok = False
        if not ok:
            if not tolerant:
                raise ExportError('Invalid view catalog entry ' + key[6:].decode('ascii', 'replace'))
            problems.append('view_catalog_invalid:' + key[6:].decode('ascii', 'replace'))
            continue
        views.append(v)
    entries = []
    for s in tables:
        entries.append((s['seq'], 0, s['table'], s['sql']))
        for idx in s.get('indexes') or []:
            if idx.get('auto') or not isinstance(idx.get('name'), str):
                continue
            sql = idx.get('sql')
            if sql is None:
                sql = ('CREATE ' + ('UNIQUE ' if idx['unique'] else '') + 'INDEX ' + quote(idx['name']) + ' ON '
                       + quote(s['table']) + ' (' + ', '.join(quote(c) for c in idx['cols']) + ')')
            entries.append((idx.get('seq', s['seq']), 1, idx['name'], sql))
    for v in views:
        entries.append((v['seq'], 2, v['name'], v['sql']))
    entries.sort(key=lambda e: (e[0], e[1], e[2].encode('utf-8')))
    schema = '-- grugletdb-export-v1 schema\n' + ''.join(_statement(e[3]) for e in entries)
    tables.sort(key=lambda s: (s['seq'], s['table'].encode('utf-8')))
    sequences = []
    for s in tables:
        if not s.get('autoincrement'):
            continue
        v = _get(src, b'sql:a:' + s['id'].encode('ascii'))
        if v is None or re.fullmatch(rb'-?[0-9]+', v) is None:
            continue
        sequences.append({'table': s['table'], 'seq': int(v)})
    sequences.sort(key=lambda q: q['table'].encode('utf-8'))
    for q in sequences:
        schema += "INSERT INTO sqlite_sequence(name,seq) VALUES('" + q['table'].replace("'", "''") + "'," \
            + str(q['seq']) + ');\n'
    uv = _get(src, b'sql:v:user_version')
    user_version = int(uv) if uv is not None and re.fullmatch(rb'-?[0-9]+', uv) else None
    if user_version is not None:
        schema += 'PRAGMA user_version=' + str(user_version) + ';\n'
    schema_bytes = schema.encode('utf-8')
    with open(os.path.join(out, 'schema.sql'), 'wb') as f:
        f.write(schema_bytes)

    doc, report, total = [], [], 0
    for s in tables:
        names = [c['name'] for c in s['cols']]
        file = 'data/' + file_name(s['table']) + '.csv'
        pre = b'sql:r:' + s['id'].encode('ascii') + b':'
        rows = skipped = 0
        with open(os.path.join(out, file), 'wb') as h:
            w = CsvWriter(h, True)
            w.write_row(['_rowid'] + names)
            for key, raw in src.range(pre, b'sql:r:' + s['id'].encode('ascii') + b';'):
                try:
                    suffix = key[len(pre):]
                    if re.fullmatch(rb'[0-9a-f]{16}', suffix) is None:
                        raise ExportError('Invalid row key')
                    vals = values.decode_row(raw)
                    if len(vals) != len(names):
                        raise ExportError('Row arity mismatch')
                    rowid = struct.unpack('>q', bytes.fromhex(suffix.decode('ascii')))[0] ^ -(1 << 63)
                except Exception as e:
                    if not tolerant:
                        raise ExportError('Invalid row in table ' + s['table'])
                    skipped += 1
                    problems.append('row_invalid:' + s['id'] + ':' + key[len(pre):].decode('ascii', 'replace'))
                    continue
                w.write_row([rowid] + vals)
                rows += 1
        total += rows
        doc.append({'name': s['table'], 'file': file, 'columns': names, 'primary_key': s.get('pk'),
                    'foreign': [{'column': fk['column'], 'table': fk['table']} for fk in s.get('foreign') or []],
                    'rows': rows, 'sha256': w.sha256()})
        report.append({'name': s['table'], 'rows': rows, 'skipped_rows': skipped})
    manifest = {
        'format': FORMAT, 'csv_format': csvcodec.FORMAT, 'snapshot': info.get('snapshot'),
        'time_us': info.get('time_us'), 'partial': bool(info.get('partial', False)), 'user_version': user_version,
        'schema': {'file': 'schema.sql', 'sha256': hashlib.sha256(schema_bytes).hexdigest()},
        'sequences': sequences, 'tables': doc,
    }
    with open(os.path.join(out, MANIFEST), 'wb') as f:
        f.write((pretty(manifest) + '\n').encode('utf-8'))
    # Read the output back: counts, hashes and shape must match what was written.
    if verify_dir(out)['rows'] != total:
        raise ExportError('Verification row count mismatch')
    return {'tables': report, 'rows': total, 'problems': problems, 'views': len(views)}


def _sha256_file(path):
    h = hashlib.sha256()
    with open(path, 'rb') as f:
        for chunk in iter(lambda: f.read(1 << 20), b''):
            h.update(chunk)
    return h.hexdigest()


def verify_dir(path):
    """Re-read an export directory: manifest, schema hash, every CSV hash, header and row count."""
    try:
        with open(os.path.join(path, MANIFEST), 'rb') as f:
            m = json.loads(f.read())
    except (OSError, ValueError):
        raise ExportError('Missing or invalid ' + MANIFEST)
    if (not isinstance(m, dict) or m.get('format') != FORMAT or m.get('csv_format') != csvcodec.FORMAT
            or not isinstance(m.get('tables'), list) or not isinstance(m.get('schema'), dict)):
        raise ExportError('Invalid export manifest')
    schema = os.path.join(path, 'schema.sql')
    if not os.path.isfile(schema) or _sha256_file(schema) != m['schema'].get('sha256'):
        raise ExportError('schema.sql hash mismatch')
    rows = 0
    for t in m['tables']:
        file = os.path.join(path, t['file'])
        if re.fullmatch(r'data/[a-z0-9_]+\.csv', t['file']) is None or not os.path.isfile(file):
            raise ExportError('Missing data file for ' + t['name'])
        if _sha256_file(file) != t['sha256']:
            raise ExportError('CSV hash mismatch for ' + t['name'])
        header = [c.encode('utf-8') for c in ['_rowid'] + t['columns']]
        n, width = 0, len(t['columns']) + 1
        with open(file, 'rb') as h:
            for i, row in enumerate(CsvReader(h)):
                if i == 0:
                    if row != header:
                        raise ExportError('CSV header mismatch for ' + t['name'])
                    continue
                if len(row) != width or type(row[0]) is not int:
                    raise ExportError('CSV row shape mismatch for ' + t['name'])
                n += 1
        if n != t['rows']:
            raise ExportError('CSV row count mismatch for ' + t['name'])
        rows += n
    return {'manifest': m, 'rows': rows}


def chain(store, head):
    """(snapshot id, time_us) from head along the parent chain, newest first."""
    out, seen, sid = [], set(), head
    while sid is not None and sid not in seen:
        seen.add(sid)
        m = json.loads(store.get(sid))
        out.append((sid, m.get('time_us')))
        sid = m.get('parent')
    return out


def export_store(store, path, out, snapshot=None, at=None):
    """Export the (default HEAD) snapshot of a healthy store. Returns the CLI report."""
    lease = FileLock(os.path.join(path, 'maintenance.lock'), False, True).acquire()
    try:
        sid = snapshot if snapshot is not None else store.head()
        if sid is None:
            raise ExportError('Store has no committed snapshot')
        if at is not None:
            limit = iso_to_micros(at)
            sid = None
            for cid, t in chain(store, store.head()):
                if isinstance(t, int) and t <= limit:
                    sid = cid
                    break
            if sid is None:
                raise ExportError('No snapshot at or before the requested time')
        m = ManifestMetadata(store).read(sid, 'lsm-binary', True)
        r = export(LsmSource(BinaryLsm(store, 16384, 262144), m['state']), out,
                   {'snapshot': sid, 'time_us': m.get('time_us')})
        return {'snapshot': sid, 'time_us': m.get('time_us'), **r}
    finally:
        lease.release()


def split_sql(sql):
    """Statements of a SQL script: quote- and comment-aware split at top-level semicolons."""
    out, cur, n, i = [], [], len(sql), 0
    while i < n:
        c = sql[i]
        if c in '\'"`[':
            close = ']' if c == '[' else c
            j = i + 1
            while True:
                if j >= n:
                    raise ExportError('Unterminated quoted text in schema.sql')
                if sql[j] == close:
                    if close != ']' and j + 1 < n and sql[j + 1] == close:
                        j += 2
                        continue
                    break
                j += 1
            cur.append(sql[i:j + 1])
            i = j + 1
        elif c == '-' and sql[i + 1:i + 2] == '-':
            j = sql.find('\n', i)
            j = n if j < 0 else j
            cur.append(sql[i:j])
            i = j
        elif c == '/' and sql[i + 1:i + 2] == '*':
            j = sql.find('*/', i + 2)
            if j < 0:
                raise ExportError('Unterminated comment in schema.sql')
            cur.append(sql[i:j + 2])
            i = j + 2
        elif c == ';':
            out.append(''.join(cur))
            cur = []
            i += 1
        else:
            cur.append(c)
            i += 1
    out.append(''.join(cur))
    res = []
    for s in out:
        while True:
            s = s.lstrip(' \t\r\n\v\f')
            if s.startswith('--'):
                j = s.find('\n')
                s = '' if j < 0 else s[j + 1:]
            else:
                break
        s = s.rstrip(' \t\r\n\v\f')
        if s:
            res.append(s)
    return res


def import_export(export_dir, path, encryption=None):
    """Create the store at path from an export and verify it. Returns the CLI report."""
    m = verify_dir(export_dir)['manifest']
    if os.path.islink(path) or (os.path.exists(path) and not os.path.isdir(path)):
        raise ExportError('Target must be a directory')
    if os.path.isdir(path) and os.listdir(path):
        raise ExportError('Target directory must be empty')
    with open(os.path.join(export_dir, 'schema.sql'), 'rb') as f:
        statements = split_sql(f.read().decode('utf-8'))
    ddl = [s for s in statements if re.match(r'CREATE\s', s, re.I)]
    post = [s for s in statements if not re.match(r'CREATE\s', s, re.I)]
    database = open_database(path, encryption=encryption, compact_threshold=0)
    db = Connection(database)
    for s in ddl:
        db.execute(s)
    deferred, loaded = [], set()
    by_name = {t['name']: t for t in m['tables']}
    pending = [t['name'] for t in m['tables']]
    while pending:
        pick = None
        for i, name in enumerate(pending):
            if all(fk['table'] == name or fk['table'] not in by_name or fk['table'] in loaded
                   for fk in by_name[name]['foreign']):
                pick = i
                break
        name = pending.pop(0 if pick is None else pick)
        t = by_name[name]
        defer = {fk['column'] for fk in t['foreign']
                 if fk['table'] == name or (fk['table'] in by_name and fk['table'] not in loaded)}
        _load(db, export_dir, t, defer, deferred)
        loaded.add(name)
    for table, col, rowid, value in deferred:
        db.execute('UPDATE ' + quote(table) + ' SET ' + quote(col) + ' = ? WHERE rowid = ?', [value, rowid])
    for s in post:
        db.execute(s)
    del db
    integrity = integrity_check(database, True)
    db = Connection(database)
    rows = _compare(db, export_dir, m, ddl)
    return {'tables': len(m['tables']), 'rows': rows, 'snapshot': m['snapshot'],
            'integrity': integrity.get('status', 'ok') if isinstance(integrity, dict) else 'ok'}


def _load(db, directory, t, defer, deferred):
    cols = t['columns']
    names = [quote(c) for c in cols]
    use_pk = t['primary_key'] is not None
    head = 'INSERT INTO ' + quote(t['name']) + ' (' + ('' if use_pk else 'rowid, ') + ', '.join(names) + ') VALUES '
    one = '(' + ', '.join(['?'] * (len(cols) + (0 if use_pk else 1))) + ')'
    batch, params = 0, []

    def flush():
        nonlocal batch, params
        if batch:
            db.execute(head + ', '.join([one] * batch), params)
            batch, params = 0, []

    db.begin_transaction()
    try:
        with open(os.path.join(directory, t['file']), 'rb') as h:
            for i, row in enumerate(CsvReader(h)):
                if i == 0:
                    continue
                rowid, row = row[0], row[1:]
                for j, c in enumerate(cols):
                    if c in defer and row[j] is not None:
                        deferred.append((t['name'], c, rowid, row[j]))
                        row[j] = None
                if use_pk:
                    if row[cols.index(t['primary_key'])] != rowid:
                        raise ExportError('Primary key differs from _rowid in ' + t['name'])
                else:
                    row.insert(0, rowid)
                batch += 1
                params.extend(row)
                if batch >= 100:
                    flush()
        flush()
        db.commit()
    except BaseException:
        if db.in_transaction():
            db.roll_back()
        raise


def _text(v):
    return v.decode('utf-8') if isinstance(v, bytes) else v


def _compare(db, directory, m, ddl):
    total = 0
    for t in m['tables']:
        cols = ', '.join(quote(c) for c in t['columns'])
        res = db.query('SELECT rowid, ' + cols + ' FROM ' + quote(t['name']) + ' ORDER BY rowid')
        n = 0
        with open(os.path.join(directory, t['file']), 'rb') as h:
            it = iter(CsvReader(h))
            next(it)
            for row in res.rows:
                want = next(it, None)
                if want is None or encode_row(list(row)) != encode_row(want):
                    raise ExportError('Imported row differs from the export in ' + t['name'] + ' (row ' + str(n + 1) + ')')
                n += 1
            if next(it, None) is not None or n != t['rows']:
                raise ExportError('Imported row count differs from the export in ' + t['name'])
        total += n
    have = [_text(r[0]) for r in db.query(
        "SELECT sql FROM sqlite_master WHERE sql IS NOT NULL AND name <> 'sqlite_sequence'").rows]
    if have != ddl:
        raise ExportError('Imported schema differs from schema.sql')
    seq = [{'table': _text(r[0]), 'seq': r[1]} for r in db.query('SELECT name, seq FROM sqlite_sequence ORDER BY name').rows]
    if seq != m['sequences']:
        raise ExportError('Imported sequences differ from the export')
    if m['user_version'] is not None and db.query('PRAGMA user_version').rows[0][0] != m['user_version']:
        raise ExportError('Imported user_version differs from the export')
    return total
