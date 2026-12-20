# SPDX-License-Identifier: LGPL-3.0-only
"""Optional incremental CSV journal of committed transactions (docs/JOURNAL.md).

Exact mirror of src/Journal.php: both runtimes write byte-identical journals. Loaded only when a journal is attached
(Database.attach_journal), so a database without a journal never imports this module. The journal is written after the
commit is published, outside the commit lock, and never fails a commit: an error is counted, kept in last_error and the
next record starts with a baseline (a "gap").
"""
import json
import os
import re
import struct
import time

from . import csvcodec
from . import exportimport as ex
from .csvcodec import encode_row, parse_record
from .sql import values
from .storage import canonical_json
from .storage.writer import FileLock, LocalStore

FORMAT = 'grugletdb-journal-v1'
COLUMNS = ['seq', 'snapshot', 'parent', 'time_us', 'tx', 'tables', 'rows', 'kind', 'skipped']
_MAX_WALK = 256
_OPEN_FILES = 64
_BIN = getattr(os, 'O_BINARY', 0)
_I64 = -(1 << 63)
_INT = re.compile(rb'-?[0-9]+')
_TABLE_FILE = re.compile(r'tables/([a-z0-9_]+)(?:\.([0-9]+))?\.csv')


class JournalError(RuntimeError):
    pass


def _s(v):
    return v.decode('utf-8') if isinstance(v, bytes) else v


def _statement(sql):
    return ex._statement(sql)


class Journal:
    FORMAT = FORMAT
    COLUMNS = COLUMNS

    def __init__(self, db, directory, sync=False):
        store = db.store
        if not isinstance(store, LocalStore):
            raise JournalError('The journal requires a local store')
        self.db, self.sync = db, sync
        journal = os.path.realpath(str(directory))
        data = os.path.realpath(str(store.dir))
        a, b = os.path.normcase(journal).replace('\\', '/').rstrip('/') + '/', \
            os.path.normcase(data).replace('\\', '/').rstrip('/') + '/'
        if a.startswith(b) or b.startswith(a):
            raise JournalError('The journal directory must be outside the store directory')
        self.dir = journal
        if os.path.islink(journal) or (os.path.exists(journal) and not os.path.isdir(journal)):
            raise JournalError('Journal must be a directory')
        os.makedirs(journal, mode=0o700, exist_ok=True)
        marker = os.path.join(journal, 'journal.json')
        if not os.path.isfile(marker):
            if os.listdir(journal):
                raise JournalError('Not a journal directory')
            text = canonical_json.encode({'format': FORMAT, 'csv_format': csvcodec.FORMAT}) + '\n'
            with open(marker, 'wb') as f:
                f.write(text.encode('utf-8'))
            _chmod(marker)
        os.makedirs(os.path.join(journal, 'tables'), mode=0o700, exist_ok=True)
        # How long a writer waits for the commit before its own, which another process has not journaled yet.
        self.wait_ms = 50
        self.last_error = None
        self._stats = {'commits': 0, 'baselines': 0, 'covered': 0, 'errors': 0}
        self._need_gap = False
        self._commits = None
        self._handles = {}
        self._pos = 0
        self._seq = 0
        self._last = None
        self._ends = {}
        self._newest = {}
        self._headers = {}
        self._pending = {}
        self._image_ok = False
        self._image_snap = None
        self._tables = {}
        self._views = {}

    def close(self):
        for h in self._handles.values():
            h.close()
        self._handles = {}
        if self._commits is not None:
            self._commits.close()
            self._commits = None

    def __del__(self):
        try:
            self.close()
        except Exception:
            pass

    def directory(self):
        return self.dir

    def stats(self):
        """Counters: commits and baselines written, covered (skipped, already in a baseline), errors; the last error."""
        return {**self._stats, 'last_error': self.last_error, 'gap_pending': self._need_gap}

    # ---- recording ----------------------------------------------------------------------------------------

    def record(self, writes, snapshot, tx):
        """Called after commit snapshot of transaction tx was published. writes: key bytes -> value bytes or None."""
        try:
            self._record(writes, snapshot, tx)
        except Exception as e:
            self._stats['errors'] += 1
            self.last_error = str(e)
            self._need_gap = True
            self._image_ok = False

    def _manifest(self, oid):
        return json.loads(self.db.store.get(oid))

    def _reach(self, frm, ancestor):
        """Maintenance manifests (compaction) between ancestor (exclusive) and frm (inclusive); None when a commit lies between."""
        n, cur = 0, frm
        try:
            while cur != ancestor:
                if cur is None or n >= _MAX_WALK:
                    return None
                m = self._manifest(cur)
                if m.get('tx') is not None or (m.get('txs') or []) != []:
                    return None
                cur = m.get('parent')
                n += 1
        except Exception:
            return None
        return n

    def _load_image(self, parent):
        tables, views = {}, {}
        if parent is not None:
            state = self.db.state(parent)
            for _, raw in self.db.engine.range(state, b'sql:s:', b'sql:s;'):
                s = json.loads(raw)
                tables[s['id']] = s
            for _, raw in self.db.engine.range(state, b'sql:w:', b'sql:w;'):
                v = json.loads(raw)
                views[v['name']] = v
        self._tables, self._views = tables, views
        self._image_snap = parent
        self._image_ok = True

    def _record(self, writes, snapshot, tx):
        m = self._manifest(snapshot)
        parent = m.get('parent')
        time_us = int(m.get('time_us') or 0)
        group = len(m.get('txs') or []) > 1
        if not self._image_ok or (self._image_snap != parent and self._reach(parent, self._image_snap) is None):
            self._load_image(parent)

        rows, schemas, views, seqs, pragmas = {}, {}, {}, {}, {}
        for k, v in writes.items():
            if k[:4] != b'sql:' or k[5:6] != b':':
                continue
            t = k[4:5]
            if t == b'r':
                if len(k) == 55 and k[38:39] == b':':
                    rows.setdefault(k[6:38].decode('ascii'), {})[k[39:55].decode('ascii')] = v
            elif t == b's':
                schemas[k[6:].decode('ascii')] = v
            elif t == b'w':
                views[k[6:].decode('ascii')] = v
            elif t == b'a':
                seqs[k[6:].decode('ascii')] = v
            elif t == b'v':
                pragmas[k[6:].decode('ascii')] = v

        new_tables, new_views = dict(self._tables), dict(self._views)
        statements, fallback = [], False
        if schemas or views:
            for hx, raw in schemas.items():
                if raw is not None:
                    continue
                name = bytes.fromhex(hx).decode('utf-8')
                for tid in [i for i, s in new_tables.items() if s['table'] == name]:
                    del new_tables[tid]
            for raw in schemas.values():
                if raw is None:
                    continue
                s = json.loads(raw)
                new_tables[s['id']] = s
            for hx, raw in views.items():
                if raw is None:
                    new_views.pop(bytes.fromhex(hx).decode('utf-8'), None)
            for raw in views.values():
                if raw is None:
                    continue
                v = json.loads(raw)
                new_views[v['name']] = v
            statements = _ddl(self._tables, new_tables, self._views, new_views)
            if statements is None:
                fallback, statements = True, []

        files, total = {}, 0
        for tid, lst in rows.items():
            s = new_tables.get(tid)
            if s is None:
                continue
            names = [c['name'] for c in s['cols']]
            n = len(names)
            pieces = {}
            for hx, raw in lst.items():
                rowid = struct.unpack('>q', bytes.fromhex(hx))[0] ^ _I64
                if raw is None:
                    pieces[hx] = b'D,' + str(rowid).encode('ascii') + b',' * n + b'\n'
                    continue
                vals = values.decode_row(raw)
                if len(vals) != n:
                    raise JournalError('Row arity mismatch in table ' + s['table'])
                pieces[hx] = b'I,' + encode_row([rowid] + list(vals))
            total += len(pieces)
            files[ex.file_name(s['table'])] = (names, [pieces[k] for k in sorted(pieces)])
        files = dict(sorted(files.items()))

        post, named = [], {}
        for tid, raw in seqs.items():
            s = new_tables.get(tid)
            if s is not None and raw is not None and _INT.fullmatch(raw):
                named[s['table']] = int(raw)
        for name in sorted(named, key=lambda x: x.encode('utf-8')):
            post.append("INSERT INTO sqlite_sequence(name,seq) VALUES('" + name.replace("'", "''") + "'," + str(named[name]) + ');')
        for name, raw in pragmas.items():
            if name in ('user_version', 'schema_version'):
                post.append('PRAGMA ' + name + '=' + str(int(raw) if raw is not None and _INT.fullmatch(raw) else 0) + ';')

        deadline = time.monotonic_ns() + self.wait_ms * 1000000
        while True:
            lock = FileLock(os.path.join(self.dir, 'journal.lock'), True).acquire()
            try:
                self._refresh()
                d = self._classify(snapshot, parent, time_us, tx, fallback)
                if d[0] == 'wait' and time.monotonic_ns() >= deadline:
                    d = ('gap', 0)
                if d[0] != 'wait':
                    self._apply(d, snapshot, m, tx, files, total, statements, post)
                    if d[0] in ('commit', 'baseline', 'gap'):
                        self._tables, self._views = new_tables, new_views
                        self._image_snap = snapshot
                        self._image_ok = d[0] == 'commit' and not group
                    return
            finally:
                lock.release()
            time.sleep(0.001)

    def _classify(self, snapshot, parent, time_us, tx, fallback):
        last = self._last
        if last is None:
            return ('commit', 0) if parent is None and not fallback else ('baseline', 0)
        if snapshot == last['snapshot']:
            if (last['kind'] == 'commit' and parent == last['parent'] and last['tx'] != tx
                    and not self._need_gap and not fallback):
                return ('commit', 0)
            return ('covered', 0)
        skipped = None if self._need_gap else self._reach(parent, last['snapshot'])
        # Covered means an ancestor of the journaled head (a baseline already holds it), decided by the parent chain:
        # clocks of different processes or hosts do not order commits.
        if skipped is None and self._is_ancestor(snapshot, last['snapshot']):
            return ('covered', 0)
        if self._need_gap:
            return ('gap', 0)
        if fallback:
            return ('baseline', 0)
        if skipped is not None:
            return ('commit', skipped)
        return ('wait', 0) if self.wait_ms > 0 else ('gap', 0)

    def _is_ancestor(self, snapshot, head):
        try:
            cur = self._manifest(head).get('parent')
            n = 0
            while cur is not None and n < _MAX_WALK:
                if cur == snapshot:
                    return True
                cur = self._manifest(cur).get('parent')
                n += 1
        except Exception:
            pass
        return False

    # ---- the files, under the lock ------------------------------------------------------------------------

    def _open(self, path):
        new = not os.path.isfile(path)
        fd = os.open(path, os.O_RDWR | os.O_CREAT | _BIN, 0o600)
        if new:
            _chmod(path)
        return os.fdopen(fd, 'r+b', buffering=0)

    def _handle(self, file):
        h = self._handles.pop(file, None)
        if h is None:
            h = self._open(os.path.join(self.dir, file))
            if len(self._handles) >= _OPEN_FILES:
                self._handles.pop(next(iter(self._handles))).close()
        self._handles[file] = h
        return h

    def _reset(self):
        self._pos, self._seq, self._last = 0, 0, None
        self._ends, self._newest, self._headers = {}, {}, {}

    def _refresh(self):
        if self._commits is None:
            self._commits = self._open(os.path.join(self.dir, 'commits.csv'))
        h = self._commits
        size = os.fstat(h.fileno()).st_size
        if size < self._pos:
            self._reset()
        if size == 0:
            header = encode_row(COLUMNS)
            h.seek(0)
            _write(h, header)
            self._pos = len(header)
            return
        if size == self._pos:
            return
        h.seek(self._pos)
        data = h.read(size - self._pos) or b''
        end = data.rfind(b'\n')
        complete = b'' if end < 0 else data[:end + 1]
        offset = 0
        while offset < len(complete):
            nl = complete.index(b'\n', offset)
            line = complete[offset:nl]
            offset = nl + 1
            try:
                f = parse_record(line)
            except csvcodec.CsvError:
                raise JournalError('commits.csv is damaged')
            if self._pos == 0:
                if [_s(x) for x in f] != COLUMNS:
                    raise JournalError('Not a journal: commits.csv header')
            else:
                self._apply_line(f)
            self._pos += len(line) + 1
        if len(complete) < len(data):
            h.truncate(self._pos)

    def _apply_line(self, f):
        if (len(f) != len(COLUMNS) or type(f[0]) is not int or not isinstance(f[1], bytes) or type(f[3]) is not int):
            raise JournalError('commits.csv is damaged')
        self._seq = f[0]
        self._last = {'snapshot': _s(f[1]), 'parent': _s(f[2]), 'time': f[3], 'tx': _s(f[4]), 'kind': _s(f[7])}
        if self._last['kind'] != 'commit' or not isinstance(f[5], bytes):
            return
        for item in _s(f[5]).split(';'):
            at = item.rfind('@')
            if at < 0:
                continue
            file = item[:at]
            self._ends[file] = int(item[at + 1:])
            mm = _TABLE_FILE.fullmatch(file)
            if mm:
                n = int(mm.group(2)) if mm.group(2) else 1
                if n > self._newest.get(mm.group(1), 0):
                    self._newest[mm.group(1)] = n

    @staticmethod
    def _file_of(base, n):
        return 'tables/' + base + ('.' + str(n) if n > 1 else '') + '.csv'

    def _header_of(self, file):
        if file not in self._headers:
            h = self._handle(file)
            h.seek(0)
            data = h.read(1 << 20) or b''
            nl = data.find(b'\n')
            if nl < 0:
                return None
            self._headers[file] = [_s(x) for x in parse_record(data[:nl])]
        return self._headers[file]

    def _append(self, file, data):
        """Append data to file after its committed end (dropping bytes of a crashed writer); returns the new end."""
        h = self._handle(file)
        size = os.fstat(h.fileno()).st_size
        end = self._ends.get(file, 0)
        if size > end:
            h.truncate(end)
        elif size < end:
            end = size
            self._need_gap = True
        h.seek(0, 2)
        _write(h, data)
        if self.sync:
            os.fsync(h.fileno())
        return end + len(data)

    def _apply(self, d, snapshot, m, tx, files, total, statements, post):
        seq = self._seq + 1
        parent = m.get('parent')
        time_us = int(m.get('time_us') or 0)
        if d[0] == 'covered':
            self._stats['covered'] += 1
            return
        h = self._commits
        if d[0] != 'commit':
            name = 'baseline-' + str(seq)
            path = os.path.join(self.dir, name)
            if os.path.isdir(path):
                ex.wipe(path)
                os.rmdir(path)
            os.makedirs(path, mode=0o700, exist_ok=True)
            r = ex.export(ex.LsmSource(self.db.engine, self.db.state(snapshot)), path,
                          {'snapshot': snapshot, 'time_us': time_us})
            line = encode_row([seq, snapshot, parent, time_us, None, name, r['rows'], d[0], 0])
            self._stats['baselines'] += 1
        else:
            items = []
            if statements or post:
                text = ''
                if statements:
                    text += '-- seq %d snapshot %s\n' % (seq, snapshot) + ''.join(_statement(x) for x in statements)
                if post:
                    text += '-- seq %d post\n' % seq + ''.join(_statement(x) for x in post)
                items.append('ddl.sql@' + str(self._append('ddl.sql', text.encode('utf-8'))))
            prefix = str(seq).encode('ascii') + b','
            for base, (names, pieces) in files.items():
                n = self._newest.get(base, 0)
                file = self._file_of(base, max(n, 1))
                header = ['_seq', '_op', '_rowid'] + names
                head_line = b''
                if n == 0 or self._ends.get(file, 0) == 0:
                    n = max(n, 1)
                    file = self._file_of(base, n)
                    head_line = encode_row(header)
                elif self._header_of(file) != header:
                    n += 1
                    file = self._file_of(base, n)
                    head_line = encode_row(header)
                if head_line:
                    self._ends[file] = 0
                items.append(file + '@' + str(self._append(file, head_line + prefix + prefix.join(pieces))))
                self._pending[file] = header
            line = encode_row([seq, snapshot, parent, time_us, tx, ';'.join(items) if items else None, total, 'commit', d[1]])
            self._stats['commits'] += 1
        h.seek(0, 2)
        _write(h, line)
        if self.sync:
            os.fsync(h.fileno())
        self._apply_line(parse_record(line[:-1]))
        self._pos += len(line)
        self._headers.update(self._pending)
        self._pending = {}
        self._need_gap = False


def _write(h, data):
    if h.write(data) != len(data):
        raise JournalError('Write failed')


def _chmod(path):
    try:
        os.chmod(path, 0o600)
    except OSError:
        pass


# ---- schema changes ---------------------------------------------------------------------------------------

def _index_sql(s, idx):
    if idx.get('sql') is not None:
        return idx['sql']
    q = ex.quote
    return ('CREATE ' + ('UNIQUE ' if idx['unique'] else '') + 'INDEX ' + q(idx['name']) + ' ON ' + q(s['table'])
            + ' (' + ', '.join(q(c) for c in idx['cols']) + ')')


def _ddl(old_t, new_t, old_v, new_v):
    """SQL that turns catalog old_t/old_v into new_t/new_v, or None when no faithful statements are known (baseline)."""
    q = ex.quote
    drop_views, drop_tables, renames, columns, creates = [], [], [], [], []
    drop_indexes, add_indexes, create_views = [], [], []
    for v in old_v.values():
        now = new_v.get(v['name'])
        if now is None or now['sql'] != v['sql']:
            drop_views.append((v['seq'], v['name'], 'DROP VIEW ' + q(v['name'])))
    for v in new_v.values():
        was = old_v.get(v['name'])
        if was is None or was['sql'] != v['sql']:
            create_views.append((v['seq'], v['name'], v['sql']))
    for tid, o in old_t.items():
        if tid not in new_t:
            drop_tables.append((o['seq'], o['table'], 'DROP TABLE ' + q(o['table'])))
    for tid, n in new_t.items():
        if tid not in old_t:
            creates.append((n['seq'], n['table'], n['sql']))
            for idx in n.get('indexes') or []:
                if not idx.get('auto'):
                    creates.append((n['seq'], n['table'], _index_sql(n, idx)))
            continue
        o = old_t[tid]
        if o == n:
            continue
        label = n.get('label') if n.get('label') is not None else n['table']
        if o['table'] != n['table']:
            for other, x in new_t.items():
                if other != tid and other in old_t and old_t[other]['table'] == n['table']:
                    return None
            renames.append((n['seq'], o['table'], 'ALTER TABLE ' + q(o['table']) + ' RENAME TO ' + q(label)))
        on = [c['name'] for c in o['cols']]
        nn = [c['name'] for c in n['cols']]
        ol = [c['label'] if c.get('label') is not None else c['name'] for c in o['cols']]
        nl = [c['label'] if c.get('label') is not None else c['name'] for c in n['cols']]
        alter = 'ALTER TABLE ' + q(label) + ' '
        if len(on) == len(nn):
            changed = [i for i, name in enumerate(on) if name != nn[i] or ol[i] != nl[i]]
            for i in changed:
                for j in changed:
                    if i != j and on[j] == nn[i]:
                        return None
            for i in changed:
                if nn[i] in [x for j, x in enumerate(on) if j != i]:
                    return None
                columns.append((n['seq'], n['table'], alter + 'RENAME COLUMN ' + q(on[i]) + ' TO ' + q(nl[i])))
        elif len(nn) == len(on) + 1:
            if nn[:len(on)] != on or o['table'] != n['table'] or 'sql' not in o or 'sql' not in n:
                return None
            text = _added_text(o['sql'], n['sql'])
            if text is None:
                return None
            columns.append((n['seq'], n['table'], alter + 'ADD COLUMN ' + text))
        elif len(nn) == len(on) - 1:
            gone = None
            for i in range(len(on)):
                if on[:i] + on[i + 1:] == nn:
                    gone = i
                    break
            if gone is None:
                return None
            columns.append((n['seq'], n['table'], alter + 'DROP COLUMN ' + q(on[gone])))
        else:
            return None
        was = [i['name'] for i in (o.get('indexes') or []) if not i.get('auto')]
        now = []
        for idx in n.get('indexes') or []:
            if idx.get('auto'):
                continue
            now.append(idx['name'])
            if idx['name'] not in was:
                add_indexes.append((n['seq'], idx['name'], _index_sql(n, idx)))
        for name in was:
            if name not in now:
                drop_indexes.append((n['seq'], name, 'DROP INDEX ' + q(name)))

    def key(x):
        return (x[0], x[1].encode('utf-8'))

    drop_views.sort(key=key, reverse=True)
    drop_tables.sort(key=key, reverse=True)
    for lst in (renames, columns, drop_indexes, add_indexes, create_views):
        lst.sort(key=key)
    creates.sort(key=lambda x: x[0])
    out = []
    for group in (drop_views, drop_tables, renames, columns, creates, drop_indexes, add_indexes, create_views):
        out.extend(item[-1] for item in group)
    return out


def _added_text(old, new):
    """The column definition ALTER TABLE ... ADD COLUMN inserted into the CREATE TABLE text ", <text>"; None when not unique."""
    old, new = old.encode('utf-8'), new.encode('utf-8')
    lo, ln = len(old), len(new)
    if ln <= lo + 2:
        return None
    p = 0
    while p < lo and old[p] == new[p]:
        p += 1
    s = 0
    while s < lo and old[lo - 1 - s] == new[ln - 1 - s]:
        s += 1
    found = None
    for e in range(max(0, lo - s), p + 1):
        if new[e:e + 2] != b', ':
            continue
        text = new[e + 2:e + 2 + ln - lo - 2]
        if found is not None and found != text:
            return None
        found = text
    return None if found is None else found.decode('utf-8', 'replace')
