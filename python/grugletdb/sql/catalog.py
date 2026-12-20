"""Schema introspection and schema change (port of src/Sql/Catalog.php): PRAGMA, sqlite_master, pragma_*(),
ALTER TABLE and CREATE TABLE AS SELECT."""
import re

from . import codec as Codec
from . import values as Values
from .evaluator import Evaluator
from .lexer import Lexer
from .result import Result
from .strs import b as _b, s as _s, lc, uc
from .values import SqlError

PRAGMA_COLUMNS = {
    'table_info': ['cid', 'name', 'type', 'notnull', 'dflt_value', 'pk'],
    'table_xinfo': ['cid', 'name', 'type', 'notnull', 'dflt_value', 'pk', 'hidden'],
    'index_list': ['seq', 'name', 'unique', 'origin', 'partial'],
    'index_info': ['seqno', 'cid', 'name'],
    'index_xinfo': ['seqno', 'cid', 'name', 'desc', 'coll', 'key'],
    'foreign_key_list': ['id', 'seq', 'table', 'from', 'to', 'on_update', 'on_delete', 'match'],
    'table_list': ['schema', 'name', 'type', 'ncol', 'wr', 'strict'],
    'database_list': ['seq', 'name', 'file'],
    'collation_list': ['seq', 'name'],
}

_PLAIN = re.compile(r'[A-Za-z_][A-Za-z0-9_]*')


def _n(x):
    """str of the catalog as a TEXT cell."""
    return None if x is None else _b(x)


class Catalog:
    HISTORY_COLUMNS = ['snapshot', 'parent', 'time_us', 'time', 'tx']

    def table_function_columns(self, name):
        if name == 'grugletdb_history':
            return self.HISTORY_COLUMNS
        pragma = name[7:] if name.startswith('pragma_') else ''
        if pragma in ('user_version', 'schema_version', 'foreign_keys', 'encoding', 'page_size', 'journal_mode'):
            return [pragma]
        if pragma in PRAGMA_COLUMNS:
            return PRAGMA_COLUMNS[pragma]
        raise SqlError('No such table-valued function: ' + name)

    def table_function(self, t, name, args, p):
        self.table_function_columns(name)
        const = Evaluator(p)
        values = []
        for x in args:
            const.validate(x)
            values.append(const.value(x))
        if name == 'grugletdb_history':
            if len(values) > 1:
                raise SqlError('grugletdb_history takes at most one argument: the number of snapshots')
            limit = Values.integer_key(values[0]) if values and values[0] is not None else 100
            if limit is None or limit < 1:
                raise SqlError('grugletdb_history limit must be a positive integer')
            rows = [[_n(h['snapshot']), _n(h['parent']), h['time_us'], _n(h['time']), _n(h['tx'])]
                    for h in self.storage.history(limit)]
            return Result(self.HISTORY_COLUMNS, rows, declared_types=['TEXT', 'TEXT', 'INTEGER', 'TEXT', 'TEXT'])
        arg = _s(Values.text(values[0])) if values and values[0] is not None else None
        return self.pragma_result(t, name[7:], None if arg is None else lc(arg), None)

    def pragma(self, t, s):
        arg = s.get('arg')
        return self.pragma_result(t, lc(s['name']), None if arg is None else lc(str(arg)), s.get('value'))

    def table_or_null(self, t, name):
        if name is None:
            return None
        raw = t.get(self.schema_key(name))
        return None if raw is None else Codec.decode(raw)

    def primary_position(self, schema, column):
        pk = schema.get('primaryKey')
        lst = pk if pk is not None else ([] if schema['pk'] is None else [schema['pk']])
        return lst.index(column) + 1 if column in lst else 0

    def pragma_result(self, t, name, arg, value):
        columns = PRAGMA_COLUMNS.get(name)
        rows = []
        if name in ('table_info', 'table_xinfo'):
            schema = self.table_or_null(t, arg)
            if schema is None and self.is_sequence_table(arg):
                rows = [[0, b'name', b'', 0, None, 0], [1, b'seq', b'', 0, None, 0]]
                if name == 'table_xinfo':
                    for row in rows:
                        row.append(0)
            elif schema is None and arg is not None:
                rows = self.view_info(t, arg)
                if name == 'table_xinfo':
                    for row in rows:
                        row.append(0)
            else:
                for i, c in enumerate((schema or {}).get('cols') or []):
                    dt = c.get('defaultText')
                    row = [
                        i,
                        _b(c['label'] if c.get('label') is not None else c['name']),
                        _b(c['typeText'] if c.get('typeText') is not None else c['type']),
                        int(c['notnull']),
                        _b(dt) if dt is not None else self.default_sql(c),
                        self.primary_position(schema, c['name']),
                    ]
                    if name == 'table_xinfo':
                        row.append(0)
                    rows.append(row)
        elif name == 'index_list':
            schema = self.table_or_null(t, arg)
            lst = list(reversed((schema or {}).get('indexes') or []))
            primary = (schema or {}).get('primaryKey')
            for i, idx in enumerate(lst):
                if not idx['auto']:
                    origin = 'c'
                elif primary is not None and self.same_columns(idx['cols'], primary):
                    origin = 'pk'
                else:
                    origin = 'u'
                rows.append([i, _b(self.shown(idx, 'name')), int(idx['unique']), _b(origin), 0])
        elif name in ('index_info', 'index_xinfo'):
            table = None if arg is None else t.get(self.index_name(arg))
            schema = self.auto_index_owner(t, arg) if table is None else self.table_or_null(t, _s(table))
            for idx in (schema or {}).get('indexes') or []:
                if idx['name'] != arg:
                    continue
                names = [c['name'] for c in schema['cols']]
                for i, col in enumerate(idx['cols']):
                    cid = names.index(col)
                    lab = schema['cols'][cid].get('label')
                    label = _b(col if lab is None else lab)
                    if name == 'index_info':
                        rows.append([i, cid, label])
                    else:
                        coll = idx['coll'][i] if i < len(idx['coll']) and idx['coll'][i] is not None else 'BINARY'
                        rows.append([i, cid, label, 0, _b(coll), 1])
                if name == 'index_xinfo':
                    rows.append([len(idx['cols']), -1, None, 0, b'BINARY', 0])
        elif name == 'foreign_key_list':
            schema = self.table_or_null(t, arg)
            foreign = list(reversed((schema or {}).get('foreign') or []))
            labels = {}
            for c in (schema or {}).get('cols') or []:
                labels[c['name']] = c.get('label')
            for i, fk in enumerate(foreign):
                lab = labels.get(fk['column'])
                explicit = fk.get('explicit')
                if explicit is None:
                    explicit = True
                if explicit:
                    to = _b(self.shown(fk, 'parent')) if fk.get('parent') is not None else None
                else:
                    to = None
                actions = fk['actions'] or {}  # an empty PHP array is stored as []
                upd = actions.get('UPDATE')
                dele = actions.get('DELETE')
                rows.append([
                    i,
                    0,
                    _b(self.shown(fk, 'table')),
                    _b(fk['column'] if lab is None else lab),
                    to,
                    _b('NO ACTION' if upd is None else upd),
                    _b('NO ACTION' if dele is None else dele),
                    b'NONE',
                ])
        elif name == 'table_list':
            tables = [Codec.decode(raw) for _, raw in t.range(b'sql:s:', b'sql:s;')]
            tables.sort(key=lambda x: -(x['seq'] if x.get('seq') is not None else 0))
            for schema in tables:
                if arg is not None and arg != schema['table']:
                    continue
                rows.append([b'main', _b(self.shown(schema, 'table')), b'table', len(schema['cols']), 0, 0])
            if arg is None or arg == 'sqlite_master' or arg == 'sqlite_schema':
                rows.append([b'main', b'sqlite_schema', b'table', 5, 0, 0])
                rows.append([b'temp', b'sqlite_temp_schema', b'table', 5, 0, 0])
        elif name == 'database_list':
            rows.append([0, b'main', b''])
        elif name == 'collation_list':
            rows = [[0, b'RTRIM'], [1, b'NOCASE'], [2, b'BINARY']]
        elif name in ('user_version', 'schema_version'):
            key = b'sql:v:' + name.encode()
            if value is not None:
                t.put(key, str(Values.integer_key(value)).encode())
                return Result()
            raw = t.get(key)
            return Result([name], [[0 if raw is None else self.php_int(raw)]], plan='PRAGMA')
        elif name == 'foreign_keys':
            return Result(['foreign_keys'], [[1]] if value is None else [], plan='PRAGMA')
        elif name == 'encoding':
            return Result(['encoding'], [[b'UTF-8']], plan='PRAGMA')
        elif name in ('integrity_check', 'quick_check'):
            return Result([name], [[b'ok']], plan='PRAGMA')
        elif name == 'page_size':
            return Result(['page_size'], [[4096]] if value is None else [], plan='PRAGMA')
        elif name == 'journal_mode':
            return Result(['journal_mode'], [[b'wal']], plan='PRAGMA')
        else:
            return Result()
        return Result(columns or [], rows, plan='PRAGMA')

    @staticmethod
    def php_int(raw):
        m = re.match(rb'\s*([+-]?\d+)', raw)
        if not m:
            return 0
        return max(Values.INT_MIN, min(Values.INT_MAX, int(m.group(1))))

    def same_columns(self, a, b):
        return sorted(a) == sorted(b)

    def auto_index_owner(self, t, index):
        if index is None:
            return None
        m = re.fullmatch(r'sqlite_autoindex_(.+)_[0-9]+', index, re.S)
        if not m:
            return None
        return self.table_or_null(t, m.group(1))

    def default_sql(self, c):
        """The default of a column as SQLite prints it (bytes or None)."""
        if c.get('defaultExpr') is not None:
            return None
        v = Values.untag(c['default'])
        if v is None:
            return None
        if isinstance(v, bytes):
            return b"'" + v.replace(b"'", b"''") + b"'"
        if isinstance(v, Values.Blob):
            return b"x'" + v.bytes.hex().encode() + b"'"
        return Values.text(v)

    # ---- sqlite_master ----

    def catalog_result(self, t, name):
        columns = ['type', 'name', 'tbl_name', 'rootpage', 'sql']
        types = ['TEXT', 'TEXT', 'TEXT', 'INT', 'TEXT']
        if name == 'sqlite_temp_master' or name == 'sqlite_temp_schema':
            return Result(columns, [], declared_types=types)
        entries = []
        first_auto = None
        for _, raw in t.range(b'sql:s:', b'sql:s;'):
            schema = Codec.decode(raw)
            seq = float(schema['seq'] if schema.get('seq') is not None else 0)
            if schema.get('autoincrement') and (first_auto is None or seq < first_auto):
                first_auto = seq
            table = self.shown(schema, 'table')
            entries.append([seq, 0, ['table', table, table, schema.get('sql')]])
            for i, idx in enumerate(schema.get('indexes') or []):
                if idx['auto']:
                    entries.append([seq, i + 1, ['index', self.shown(idx, 'name'), table, None]])
                else:
                    iseq = idx.get('seq')
                    entries.append([float(iseq if iseq is not None else 0), 0,
                                    ['index', self.shown(idx, 'name'), table, idx.get('sql')]])
        marker = t.get(b'sql:g')
        if marker is not None:
            first_auto = float(self.php_int(marker))
        if first_auto is not None:
            entries.append([first_auto, 0.5, ['table', 'sqlite_sequence', 'sqlite_sequence',
                                                'CREATE TABLE sqlite_sequence(name,seq)']])
        for v in self.view_list(t):
            entries.append([v[3], 0, ['view', v[4], v[4], v[2]]])
        entries.sort(key=lambda e: (e[0], e[1]))
        rows = []
        page = 2
        for _, _, (type_, n, table, sql) in entries:
            if type_ == 'view':
                rootpage = 0
            else:
                rootpage = page
                page += 1
            rows.append([_b(type_), _b(n), _b(table), rootpage, _n(sql)])
        return Result(columns, rows, declared_types=types)

    def next_sequence(self, t):
        raw = t.get(b'sql:q')
        nxt = 1 if raw is None else self.php_int(raw) + 1
        t.put(b'sql:q', str(nxt).encode())
        return nxt

    # ---- SQL text of a table ----

    @staticmethod
    def quote_name(name):
        return '"' + name.replace('"', '""') + '"'

    def tokens(self, sql):
        lexer = Lexer(_b(sql))
        out = []
        while True:
            tok = lexer.scan()
            if tok[0] == 'eof':
                return out
            out.append(tok)

    @staticmethod
    def is_name(tok, name):
        return tok[0] in ('word', 'ident') and lc(tok[1]) == name

    def rename_tokens(self, sql, pick, new, always=True):
        tokens = self.tokens(sql)
        sb = _b(sql)
        out = bytearray()
        at = 0
        for i, tok in enumerate(tokens):
            if not pick(tokens, i):
                continue
            bare = (not always) and tok[0] == 'word' and _PLAIN.fullmatch(new) is not None
            out += sb[at:tok[2]] + _b(new if bare else self.quote_name(new))
            at = tok[3]
        return _s(bytes(out + sb[at:]))

    def rename_table_sql(self, sql, old, new):
        def pick(tokens, i):
            if not self.is_name(tokens[i], old) or i == 0:
                return False
            before = uc(tokens[i - 1][1])
            return before in ('TABLE', 'ON', 'REFERENCES') or (before == 'EXISTS' and i > 1)
        return self.rename_tokens(sql, pick, new)

    def column_spans(self, sql):
        tokens = self.tokens(sql)
        open_ = None
        for i, tok in enumerate(tokens):
            if tok[1] == '(' and tok[0] == 'op':
                open_ = i
                break
        if open_ is None:
            raise SqlError('Unsupported table definition')
        spans = []
        depth = 0
        start = None
        first = None
        count = len(tokens)
        for i in range(open_ + 1, count):
            tok = tokens[i]
            if tok[0] == 'op' and tok[1] == '(':
                depth += 1
            if tok[0] == 'op' and tok[1] == ')':
                if depth == 0:
                    if start is not None:
                        spans.append([lc(first[1]), start, tokens[i - 1][3]])
                    return spans, tok[2]
                depth -= 1
            if depth == 0 and tok[0] == 'op' and tok[1] == ',':
                spans.append([lc(first[1] if first else ''), start, tokens[i - 1][3], tok[2], tok[3]])
                start = None
                continue
            if start is None:
                start = tok[2]
                first = tok
        raise SqlError('Unsupported table definition')

    # ---- ALTER TABLE ----

    def alter_rename(self, t, s):
        old = s['table']
        new = s['to']
        label = s['label']
        schema = self.schema(t, old)
        if new.startswith('sqlite_'):
            raise SqlError('Reserved table name')
        if old == new:
            raise SqlError('There is already another table or index with this name: ' + new)
        if t.get(self.schema_key(new)) is not None or t.get(self.index_name(new)) is not None:
            raise SqlError('There is already another table or index with this name: ' + new)
        self.protect_rename(t, old, new)
        self.rename_in_views(t, old, label)
        for child in self.foreign_schemas(t):
            changed = False
            for fk in child['foreign']:
                if fk['table'] == old:
                    fk['table'] = new
                    fk['label'] = label
                    changed = True
            if not changed or child['table'] == old:
                continue
            if child.get('sql') is not None:
                child['sql'] = self.rename_table_sql(child['sql'], old, label)
            t.put(self.schema_key(child['table']), Codec.encode(child))
        for fk in schema.get('foreign') or []:
            if fk['table'] == old:
                fk['table'] = new
                fk['label'] = label
        if schema.get('sql') is not None:
            schema['sql'] = self.rename_table_sql(schema['sql'], old, label)
        schema['table'] = new
        schema['label'] = label
        for idx in schema.get('indexes') or []:
            if idx['auto']:
                number = re.sub(r'\A.*_', '', idx['name'], count=1)
                idx['name'] = 'sqlite_autoindex_' + new + '_' + number
                idx['label'] = 'sqlite_autoindex_' + label + '_' + number
            else:
                t.put(self.index_name(idx['name']), _b(new))
                if idx.get('sql') is not None:
                    idx['sql'] = self.rename_table_sql(idx['sql'], old, label)
        schema.pop('planner_stats', None)
        t.delete(self.schema_key(old))
        t.put(self.schema_key(new), Codec.encode(schema))
        return Result()

    def protect_rename(self, t, old, new):
        for name in self.virtual:
            if name == new:
                raise SqlError('Name is in use')

    def map_column_names(self, x, frm, to):
        if x[0] == 'col' and x[1] == frm:
            return ['col', to]
        if x[0] == 'qualified' and x[2] == frm:
            return ['qualified', x[1], to]
        return self.adv_children(x, lambda y: self.map_column_names(y, frm, to))

    def column_position(self, schema, name):
        names = [c['name'] for c in schema['cols']]
        if name not in names:
            raise SqlError('No such column: ' + name)
        return names.index(name)

    def alter_rename_column(self, t, s):
        schema = self.schema(t, s['table'])
        frm = s['from']
        to = s['to']
        at = self.column_position(schema, frm)
        self.check_views_before_column_rename(t, s['table'])
        if frm != to and to in [c['name'] for c in schema['cols']]:
            raise SqlError('Duplicate column name: ' + to)
        if to in ('rowid', '_rowid_', 'oid', 'primary', 'unique', 'constraint', 'foreign', 'check', 'true', 'false',
                  'null'):
            raise SqlError('Unsupported column name: ' + to)

        def rename(n):
            return to if n == frm else n
        schema['cols'][at]['name'] = to
        schema['cols'][at]['label'] = s['label']
        if schema['pk'] == frm:
            schema['pk'] = to
        if schema.get('primaryKey') is not None:
            schema['primaryKey'] = [rename(n) for n in schema['primaryKey']]
        for idx in schema.get('indexes') or []:
            idx['cols'] = [rename(n) for n in idx['cols']]
            if not idx['auto'] and idx.get('sql') is not None:
                idx['sql'] = self.rename_tokens(
                    idx['sql'],
                    lambda tokens, k: self.is_name(tokens[k], frm) and self.after_on(tokens, k),
                    s['label'], False)
        schema['checks'] = [self.map_column_names(c, frm, to) for c in (schema.get('checks') or [])]
        if schema.get('checkText') is not None:
            for i, text in enumerate(schema['checkText']):
                schema['checkText'][i] = self.rename_tokens(
                    text, lambda tokens, k: self.is_name(tokens[k], frm), s['label'], False)
        for c in schema['cols']:
            c['checks'] = [self.map_column_names(x, frm, to) for x in (c.get('checks') or [])]
        for fk in schema.get('foreign') or []:
            if fk['column'] == frm:
                fk['column'] = to
            if fk['table'] == schema['table'] and fk['parent'] == frm:
                fk['parent'] = to
                fk['parentLabel'] = s['label']
        if schema.get('sql') is not None:
            skip = self.reference_tokens(self.tokens(schema['sql']), schema['table'])
            schema['sql'] = self.rename_tokens(
                schema['sql'],
                lambda tokens, k: (self.is_name(tokens[k], frm) and k not in skip
                                   and not (k > 0 and tokens[k - 1][1] == '.') and k > 3),
                s['label'], False)
        for child in self.foreign_schemas(t):
            if child['table'] == schema['table']:
                continue
            changed = False
            for fk in child['foreign']:
                if fk['table'] == schema['table'] and fk['parent'] == frm:
                    fk['parent'] = to
                    fk['parentLabel'] = s['label']
                    changed = True
            if not changed:
                continue
            if child.get('sql') is not None:
                tbl = schema['table']
                child['sql'] = self.rename_tokens(
                    child['sql'],
                    lambda tokens, k: (self.is_name(tokens[k], frm) and k >= 3 and tokens[k - 1][1] == '('
                                       and self.is_name(tokens[k - 2], tbl) and uc(tokens[k - 3][1]) == 'REFERENCES'),
                    s['label'], False)
            t.put(self.schema_key(child['table']), Codec.encode(child))
        schema.pop('planner_stats', None)
        t.put(self.schema_key(schema['table']), Codec.encode(schema))
        return Result()

    def reference_tokens(self, tokens, self_name):
        skip = {}
        count = len(tokens)
        for i in range(count):
            if tokens[i][0] != 'word' or uc(tokens[i][1]) != 'REFERENCES' or i + 1 >= count:
                continue
            skip[i + 1] = True
            if self.is_name(tokens[i + 1], self_name):
                continue
            if (tokens[i + 2][1] if i + 2 < count else '') != '(':
                continue
            k = i + 3
            while k < count and tokens[k][1] != ')':
                skip[k] = True
                k += 1
        return skip

    def after_on(self, tokens, k):
        for i in range(k):
            if uc(tokens[i][1]) == 'ON' and tokens[i][0] == 'word':
                return True
        return False

    def mentions(self, x, column):
        if (x[0] == 'col' and x[1] == column) or (x[0] == 'qualified' and x[2] == column):
            return True
        hit = [False]

        def f(y):
            hit[0] = hit[0] or self.mentions(y, column)
            return y
        self.adv_children(x, f)
        return hit[0]

    def alter_drop(self, t, s):
        schema = self.schema(t, s['table'])
        name = s['column']
        at = self.column_position(schema, name)
        why = None
        if len(schema['cols']) == 1:
            why = 'no other columns exist'
        elif schema['pk'] == name or name in (schema.get('primaryKey') or []):
            why = 'PRIMARY KEY'
        elif schema['cols'][at].get('unique'):
            why = 'UNIQUE'
        for idx in schema.get('indexes') or []:
            if name in idx['cols'] and why is None:
                why = 'UNIQUE' if idx['auto'] else 'indexed'
        for check in schema.get('checks') or []:
            if self.mentions(check, name) and why is None:
                why = 'used in a CHECK constraint'
        for c in schema['cols']:
            for check in c.get('checks') or []:
                if self.mentions(check, name) and why is None:
                    why = 'used in a CHECK constraint'
        for child in self.foreign_schemas(t):
            for fk in child['foreign']:
                if fk['table'] == schema['table'] and fk['parent'] == name and why is None:
                    why = 'referenced by a FOREIGN KEY'
        if why is not None:
            raise SqlError('Cannot drop column "' + name + '": ' + why)
        for id, raw in list(self.raw_rows(t, schema)):
            vals = Values.decode_row(raw)
            del vals[at]
            t.put(self.row_key(schema, id), Values.encode_row(vals))
        if schema.get('sql') is not None:
            spans, _ = self.column_spans(schema['sql'])
            lab = schema['cols'][at].get('label')
            for k, span in enumerate(spans):
                if span[0] != name and span[0] != lc(name if lab is None else lab):
                    continue
                text = _b(schema['sql'])
                if len(span) > 3:
                    text = text[:span[1]] + text[spans[k + 1][1]:]
                elif k > 0:
                    text = text[:spans[k - 1][2]] + text[span[2]:]
                schema['sql'] = _s(text)
                break
        schema['foreign'] = [fk for fk in (schema.get('foreign') or []) if fk['column'] != name]
        schema['cols'][at]['foreign'] = []
        del schema['cols'][at]
        schema.pop('planner_stats', None)
        t.put(self.schema_key(schema['table']), Codec.encode(schema))
        return Result()

    def append_column_sql(self, schema, text):
        if schema.get('sql') is None:
            return ''
        spans, close = self.column_spans(schema['sql'])
        end = close
        last = None
        for span in spans:
            if span[0] not in ('constraint', 'primary', 'unique', 'check', 'foreign'):
                last = span
        if last is not None:
            end = last[2]
        sb = _b(schema['sql'])
        return _s(sb[:end] + b', ' + _b(text) + sb[end:])

    # ---- CREATE TABLE AS SELECT ----

    def ctas_columns(self, table, labels, defs):
        def ident(n):
            return len(_b(n)) + n.count('"') + 2
        n = ident(table)
        for label in labels:
            n += ident(label) + 5
        return '(' + ','.join(defs) + ')' if n < 50 else '(\n  ' + ',\n  '.join(defs) + '\n)'

    def create_as(self, t, s, p):
        name = s['table']
        if name.startswith('sqlite_'):
            raise SqlError('Reserved table name')
        if (t.get(self.schema_key(name)) is not None or t.get(self.index_name(name)) is not None
                or t.get(self.view_key(name)) is not None):
            if s['if']:
                return Result()
            raise SqlError('Table already exists: ' + name)
        r = self.run_select(t, s['query'], p)
        cols = []
        defs = []
        used = {}
        for i, column in enumerate(r.columns):
            base = column
            k = 1
            while lc(column) in used:
                column = base + ':' + str(k)
                k += 1
            used[lc(column)] = True
            n = lc(column)
            aff = r.affinities[i] if i < len(r.affinities) and r.affinities[i] is not None else (
                None if (r.declared_types[i] if i < len(r.declared_types) else None) is None
                else Values.affinity(r.declared_types[i]))
            type_ = {'INTEGER': 'INT', 'TEXT': 'TEXT', 'REAL': 'REAL', 'NUMERIC': 'NUM'}.get(aff, '')
            cols.append({
                'name': n,
                'label': column,
                'type': type_,
                'typeText': type_,
                'pk': False,
                'autoincrement': False,
                'notnull': False,
                'unique': False,
                'primary': False,
                'default': ['lit', None],
                'defaultText': None,
                'checks': [],
                'foreign': [],
                'collate': None,
            })
            quoted = column if _PLAIN.fullmatch(column) else self.quote_name(column)
            defs.append(quoted + ('' if type_ == '' else ' ' + type_))
        if not cols:
            raise SqlError('Table must have at least one column')
        text = s.get('text')
        create = {
            'op': 'create',
            'table': name,
            'label': s['label'],
            'cols': cols,
            'if': False,
            'checks': [],
            'foreign': [],
            'uniques': [],
            'primaryKey': None,
            'ctas': True,
            'text': (name if text is None else text) + self.ctas_columns(name, [c['label'] for c in cols], defs),
        }
        self.create(t, create, p)
        schema = self.schema(t, name)
        rows = [[['resolved', v, None] for v in row] for row in r.rows]
        insert = {'op': 'insert', 'table': name, 'cols': None, 'rows': rows, 'query': None, 'replace': False,
                  'upsert': None}
        if rows:
            e = self.evaluator(p, schema, name)
            self.insert(t, insert, p, schema, e, self.affinities(schema))
        return Result(affected=len(r.rows))
