# SPDX-License-Identifier: LGPL-3.0-only
"""Readers of a journal directory (docs/JOURNAL.md): scan, verify and replay. Mirror of src/JournalTools.php."""
import json
import os
import re

from . import csvcodec
from . import exportimport as ex
from .journal import COLUMNS, JournalError
from .sql.connection import Connection
from .sql.integrity import check as integrity_check
from .storage import canonical_json, operations
from .storage.writer import open_database

_MAX_PROBLEMS = 20
_MAX_WALK = 100000
_S = lambda v: v.decode('utf-8') if isinstance(v, bytes) else v  # noqa: E731
_TABLE_FILE = re.compile(r'tables/[a-z0-9_]+(?:\.[0-9]+)?\.csv')


def scan(directory):
    """Lines of commits.csv up to the last complete marker, with the byte range each marker adds to every file."""
    try:
        with open(os.path.join(directory, 'commits.csv'), 'rb') as f:
            raw = f.read()
    except OSError:
        raise JournalError('Missing commits.csv')
    end = raw.rfind(b'\n')
    complete = b'' if end < 0 else raw[:end + 1]
    problems, lines, cursor = [], [], {}
    offset, first = 0, True
    while offset < len(complete):
        nl = complete.index(b'\n', offset)
        text = complete[offset:nl]
        offset = nl + 1
        try:
            f = csvcodec.parse_record(text)
        except csvcodec.CsvError:
            problems.append('commits.csv: damaged record after line ' + str(len(lines)))
            break
        if first:
            first = False
            if [_S(x) for x in f] != COLUMNS:
                raise JournalError('Not a journal: commits.csv header')
            continue
        if (len(f) != len(COLUMNS) or type(f[0]) is not int or not isinstance(f[1], bytes) or type(f[3]) is not int
                or type(f[6]) is not int or type(f[8]) is not int):
            problems.append('commits.csv: malformed line ' + str(len(lines) + 1))
            break
        line = {c: _S(v) if isinstance(v, bytes) else v for c, v in zip(COLUMNS, f)}
        line['items'] = {}
        if line['kind'] == 'commit' and isinstance(line['tables'], str):
            for item in line['tables'].split(';'):
                at = item.rfind('@')
                if at < 0:
                    problems.append('seq %d: malformed file list' % line['seq'])
                    continue
                file, to = item[:at], int(item[at + 1:])
                line['items'][file] = (cursor.get(file, 0), to)
                cursor[file] = to
        lines.append(line)
    if first and not complete:
        raise JournalError('Not a journal: commits.csv is empty')
    return {'lines': lines, 'torn': len(complete) < len(raw), 'problems': problems, 'ends': cursor}


def _range(path, start, end):
    try:
        with open(path, 'rb') as h:
            h.seek(start)
            data = h.read(end - start) if end > start else b''
    except OSError:
        return None
    return data if len(data) == end - start else None


def _header(path):
    try:
        with open(path, 'rb') as h:
            line = h.readline()
    except OSError:
        return None
    if not line:
        return None
    try:
        return [_S(x) for x in csvcodec.parse_record(line.rstrip(b'\n'))]
    except csvcodec.CsvError:
        return None


# ---- verify ---------------------------------------------------------------------------------------------------

def verify(directory, db_dir=None, enc=None):
    """Returns (report, exit code): 0 ok, 4 gaps, 1 problems."""
    sc = scan(directory)
    lines, problems, warnings, torn = sc['lines'], list(sc['problems']), [], sc['torn']
    records = commits = baselines = gaps = 0
    prev, headers = None, {}
    for i, l in enumerate(lines):
        seq = l['seq']
        if seq != i + 1:
            problems.append('seq %d: expected %d' % (seq, i + 1))
        if prev is not None:
            sibling = l['snapshot'] == prev['snapshot']
            if l['time_us'] < prev['time_us'] or (l['time_us'] == prev['time_us'] and not sibling and l['time_us'] != 0):
                problems.append('seq %d: time_us does not increase' % seq)
            if l['kind'] == 'commit' and l['skipped'] == 0:
                want = prev['parent'] if sibling else prev['snapshot']
                if l['parent'] != want:
                    problems.append('seq %d: parent does not continue the chain' % seq)
        elif l['kind'] == 'commit' and l['parent'] is not None:
            problems.append('seq %d: the first commit has a parent' % seq)
        prev = l
        if l['kind'] == 'gap':
            gaps += 1
        if l['kind'] in ('baseline', 'gap'):
            baselines += 1
            name = str(l['tables'])
            if re.fullmatch(r'baseline-[0-9]+', name) is None:
                problems.append('seq %d: invalid baseline directory' % seq)
                continue
            try:
                m = ex.verify_dir(os.path.join(directory, name))['manifest']
                if m.get('snapshot') != l['snapshot']:
                    problems.append('seq %d: baseline snapshot differs' % seq)
            except Exception as e:
                problems.append('seq %d: %s: %s' % (seq, name, e))
            continue
        if l['kind'] != 'commit':
            problems.append('seq %d: unknown kind' % seq)
            continue
        commits += 1
        n = 0
        for file, (start, to) in l['items'].items():
            if file == 'ddl.sql':
                text = _range(os.path.join(directory, 'ddl.sql'), start, to)
                if text is None:
                    problems.append('seq %d: ddl.sql is shorter than recorded' % seq)
                elif ('-- seq %d ' % seq).encode() not in text:
                    problems.append('seq %d: ddl.sql block mismatch' % seq)
                continue
            if _TABLE_FILE.fullmatch(file) is None:
                problems.append('seq %d: invalid file %s' % (seq, file))
                continue
            data = _range(os.path.join(directory, file), start, to)
            if data is None:
                problems.append('seq %d: %s is shorter than recorded' % (seq, file))
                continue
            try:
                rows = csvcodec.decode(data)
            except csvcodec.CsvError:
                problems.append('seq %d: %s is not valid CSV' % (seq, file))
                continue
            if start == 0:
                headers[file] = [_S(x) for x in rows.pop(0)] if rows else None
                if headers[file] is None or headers[file][:3] != ['_seq', '_op', '_rowid']:
                    problems.append('seq %d: %s has an invalid header' % (seq, file))
            elif file not in headers:
                headers[file] = _header(os.path.join(directory, file))
            width = len(headers[file]) if isinstance(headers.get(file), list) else -1
            for r in rows:
                if (len(r) != width or r[0] != seq or type(r[0]) is not int or r[1] not in (b'I', b'D')
                        or type(r[2]) is not int or (r[1] == b'D' and any(v is not None for v in r[3:]))):
                    problems.append('seq %d: %s has an invalid record' % (seq, file))
                    break
            n += len(rows)
        records += n
        if n != l['rows']:
            problems.append('seq %d: %d records, %d recorded' % (seq, n, l['rows']))
    for file, to in sc['ends'].items():
        try:
            if os.path.getsize(os.path.join(directory, file)) > to:
                torn = True
        except OSError:
            pass
    if torn:
        warnings.append('torn tail: bytes after the last commit marker are ignored')
    head = lines[-1]['snapshot'] if lines else None
    db_head = db_status = behind = None
    missing = 0
    if db_dir is not None:
        db_head, db_status, behind, missing, more = _compare_db(db_dir, enc, lines, head)
        warnings.extend(more)
    gapped = gaps > 0 or missing > 0
    status = 'error' if problems else ('gaps' if gapped else 'ok')
    report = {
        'status': status, 'lines': len(lines), 'commits': commits, 'baselines': baselines, 'gaps': gaps,
        'unjournaled_commits': None if db_dir is None else missing, 'torn_tail': torn, 'records': records,
        'head': head, 'head_seq': lines[-1]['seq'] if lines else 0, 'db_head': db_head, 'db_status': db_status,
        'behind': behind, 'problems': problems[:_MAX_PROBLEMS], 'warnings': warnings,
    }
    return report, (0 if status == 'ok' else 4 if status == 'gaps' else 1)


def _compare_db(db_dir, enc, lines, head):
    store = operations.for_inspection(db_dir, enc)
    db_head = store.head()
    warnings, known = [], {l['snapshot'] for l in lines}
    first = lines[0]['snapshot'] if lines else None
    behind = missing = n = 0
    found = False
    try:
        sid = db_head
        while sid is not None and n < _MAX_WALK:
            n += 1
            if sid == head:
                found = True
            m = json.loads(store.get(sid))
            commit = m.get('tx') is not None or (m.get('txs') or []) != []
            if commit and not found:
                behind += 1
            elif commit and sid not in known:
                missing += 1
            if sid == first:
                break
            sid = m.get('parent')
    except Exception:
        warnings.append('the store history could not be read completely')
    status = 'unknown'
    if head is None:
        status = 'unknown'
    elif db_head == head:
        status = 'equal'
    elif found:
        status = 'behind'
    elif (db_head or '') in known:
        status = 'ahead'
    if status == 'unknown':
        behind = None
        warnings.append('the journal head is not in the store history')
    elif status == 'ahead':
        behind = None
        warnings.append('the journal is ahead of the store (store restored from an older state?)')
    return db_head, status, behind, missing if found else 0, warnings


# ---- replay ---------------------------------------------------------------------------------------------------

def replay(directory, out, to_seq=None, at=None, source=None, enc=None):
    """Rebuild a database at out from the journal up to to_seq / at; compare with source when given. (report, code)."""
    sc = scan(directory)
    lines = sc['lines']
    if sc['problems']:
        raise JournalError(sc['problems'][0])
    if not lines:
        raise JournalError('The journal has no commits')
    target = lines[-1]['seq']
    if to_seq is not None:
        target = min(target, to_seq)
    if at is not None:
        limit = ex.iso_to_micros(at)
        t = 0
        for l in lines:
            if l['time_us'] <= limit:
                t = l['seq']
        target = min(target, t)
    if target < 1:
        raise JournalError('No journal entry at or before the requested point')
    start = 0
    for l in lines:
        if l['seq'] <= target and l['kind'] != 'commit':
            start = l['seq']
    if os.path.islink(out) or (os.path.exists(out) and not os.path.isdir(out)):
        raise JournalError('Target must be a directory')
    if os.path.isdir(out) and os.listdir(out):
        raise JournalError('Target directory must be empty')
    if start > 0:
        ex.import_export(os.path.join(directory, lines[start - 1]['tables']), out, enc)
    elif lines[0]['parent'] is not None:
        raise JournalError('The journal does not start at an empty database')
    database = open_database(out, encryption=enc, compact_threshold=0)
    db = Connection(database)
    applied = 0
    for l in lines:
        if l['seq'] <= start or l['seq'] > target:
            continue
        _apply_line(db, directory, l)
        applied += 1
    last = lines[target - 1]
    del db
    integrity = integrity_check(database, True)
    db = Connection(database)
    tables = rows = 0
    for name in db.table_names():
        tables += 1
        rows += int(db.query('SELECT COUNT(*) FROM ' + ex.quote(_S(name))).rows[0][0])
    state = integrity.get('status', 'ok') if isinstance(integrity, dict) else 'ok'
    ok = state == 'ok'
    equal = None
    if source is not None and ok:
        equal = _equal_to_source(database, source, last['snapshot'], out, enc)
    del db
    status = 'error' if not ok else ('mismatch' if equal is False else 'ok')
    return ({'status': status, 'snapshot': last['snapshot'], 'seq': target, 'baseline_seq': start, 'commits': applied,
             'tables': tables, 'rows': rows, 'integrity': state, 'equal': equal}, 0 if status == 'ok' else 1)


def _apply_line(db, directory, l):
    pre, post, ops = [], [], []
    for file, (start, to) in l['items'].items():
        data = _range(os.path.join(directory, file), start, to)
        if data is None:
            raise JournalError(file + ' is shorter than recorded')
        if file == 'ddl.sql':
            text = data.decode('utf-8')
            mark = '-- seq %d post\n' % l['seq']
            p = 0 if text.startswith(mark) else text.find('\n' + mark)
            if p < 0:
                pre = ex.split_sql(text)
            else:
                pre, post = ex.split_sql(text[:p]), ex.split_sql(text[p:])
            continue
        rows = csvcodec.decode(data)
        header = [_S(x) for x in rows.pop(0)] if start == 0 else _header(os.path.join(directory, file))
        if header is None:
            raise JournalError(file + ' has no header')
        ops.append((file, header[3:], rows))
    for sql in pre:
        db.execute(sql)
    names = {ex.file_name(_S(n)): _S(n) for n in db.table_names()}
    db.begin_transaction()
    try:
        deletes, inserts = [], []
        for file, cols, rows in ops:
            base = re.sub(r'\Atables/|(?:\.[0-9]+)?\.csv\Z', '', file)
            if base not in names:
                raise JournalError('Unknown table in ' + file)
            table = names[base]
            pk = db.table_metadata(table)['primaryKey']
            for r in rows:
                (deletes if r[1] == b'D' else inserts).append((table, pk, cols, r))
        pending = deletes + inserts
        while pending:
            failed, error = [], None
            for item in pending:
                try:
                    _apply_row(db, item)
                except Exception as e:
                    failed.append(item)
                    error = error or e
            if len(failed) == len(pending):
                raise error
            pending = failed
        db.commit()
    except BaseException:
        if db.in_transaction():
            db.roll_back()
        raise
    for sql in post:
        db.execute(sql)


def _apply_row(db, item):
    table, pk, cols, r = item
    q = ex.quote(table)
    rowid = r[2]
    if r[1] == b'D':
        db.execute('DELETE FROM ' + q + ' WHERE rowid = ?', [rowid])
        return
    vals = list(r[3:])
    sets, params = [], []
    for i, c in enumerate(cols):
        if c == pk:
            continue
        sets.append(ex.quote(c) + ' = ?')
        params.append(vals[i])
    exists = db.query('SELECT 1 FROM ' + q + ' WHERE rowid = ?', [rowid]).rows != []
    if exists and sets:
        params.append(rowid)
        db.execute('UPDATE ' + q + ' SET ' + ', '.join(sets) + ' WHERE rowid = ?', params)
    elif not exists:
        names = [ex.quote(c) for c in cols]
        if pk is None:
            names.insert(0, 'rowid')
            vals.insert(0, rowid)
        db.execute('INSERT INTO ' + q + ' (' + ', '.join(names) + ') VALUES (' + ', '.join(['?'] * len(vals)) + ')', vals)


# ---- comparison with the source -----------------------------------------------------------------------------------

def _equal_to_source(database, source, snapshot, out, enc):
    store = operations.for_inspection(source, enc)
    try:
        store.get(snapshot)
    except Exception:
        return None
    a, b = out + '.cmp-source', out + '.cmp-replay'
    try:
        ex.export_store(store, source, a, snapshot, None)
        ex.export(ex.LsmSource(database.engine, database.state(database.store.head())), b, {'snapshot': None, 'time_us': None})
        return _digest(a) == _digest(b)
    finally:
        for d in (a, b):
            if os.path.isdir(d):
                ex.wipe(d)
                os.rmdir(d)


def _digest(directory):
    m = ex.verify_dir(directory)['manifest']
    with open(os.path.join(directory, 'schema.sql'), 'rb') as f:
        schema = sorted(s.encode('utf-8') for s in ex.split_sql(f.read().decode('utf-8')))
    tables = [[t['name'], t['columns'], t['primary_key'], t['rows'], t['sha256']] for t in m['tables']]
    return canonical_json.encode({'schema': [s.decode('utf-8') for s in schema], 'sequences': m['sequences'],
                                  'user_version': m['user_version'], 'tables': tables})
