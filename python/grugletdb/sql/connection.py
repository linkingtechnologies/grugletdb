"""SQL connection (port of src/Sql/Connection.php, lines 1-1196: Statement and the first part of Connection).

The rest of Connection lives in the mixins ConnectionRun, Queries, AdvancedSelect, Catalog, Constraints,
Views and SequenceTable. Storage keys are bytes; names and identifiers of the catalog are str.
"""
import os
import random
import re
import sys
import time
from functools import cmp_to_key  # noqa: F401
from pathlib import Path

from ..storage import writer  # noqa: E402

from . import codec as Codec
from . import values as Values
from .advancedselect import AdvancedSelect
from .catalog import Catalog
from .connection_run import ConnectionRun
from .constraints import Constraints
from .evaluator import Evaluator
from .orderedkey import OrderedKey
from .plannerstatistics import PlannerStatistics
from .queries import Queries
from .result import Result
from .semantic_profile import SemanticProfile
from .sequencetable import SequenceTable
from .statementir import SQLiteDialect, StatementIR
from .strs import b as _b, lc
from .topn import TopN  # noqa: F401
from .txn import LogicException, SqlTransaction
from .values import SqlError
from .views import Views

Conflict = writer.Conflict
_INT_KEY = re.compile(r'(?:0|-?[1-9][0-9]*)\Z')


def _hex(name):
    return _b(name).hex().encode()


class Statement:
    def __init__(self, db, sql):
        self.db = db
        self.ir = StatementIR.from_ast(db.compile(sql))

    def execute(self, params=()):
        return self.db.execute_ast(self.ir.execution_ast(), params)

    def operation(self):
        return self.ir.operation()


class Connection(ConnectionRun, Queries, AdvancedSelect, Catalog, Constraints, Views, SequenceTable,
                 PlannerStatistics):
    AUTOCOMMIT_RETRIES = 50
    INDEX_PROBES = 1000   # lookups one IN or OR may expand to
    UNION_ROWS = 100000   # rowids collected from them before the table is scanned instead
    SAMPLES = (32, 256, 4096)  # keys counted in turn to tell the lookups of a WHERE apart
    CHEAP_LOOKUP = 32          # a first choice this cheap (8 index entries) is simply taken

    def __init__(self, storage, dialect=None):
        self.storage = storage
        self.savepoint_root = False
        self.tx = None
        self.last_id = 0
        self._changes = 0
        self.total_changes = 0
        self.statement_cache = {}
        # Common table expressions of the running statement, as in-memory table schemas.
        self.virtual = {}
        self.dialect = dialect if dialect is not None else SQLiteDialect()
        # State of the mixins (the properties of the PHP traits).
        for klass in type(self).__mro__:
            for name, fn in list(vars(klass).items()):
                if name.startswith('_init_') and callable(fn):
                    fn(self)

    def __del__(self):
        try:
            if getattr(self, 'tx', None) is not None:
                self.tx.rollback()
        except BaseException:
            pass

    def _begin_storage(self):
        return SqlTransaction(self.storage)

    def dialect_name(self):
        return self.dialect.name()

    def compile(self, sql):
        """Internal frontend boundary; the dialect is trusted application code."""
        sql = _b(sql)
        if len(sql) > 1048576 or b'\0' in sql:
            raise SqlError('Invalid SQL length or NUL')
        return self.dialect.compile(sql)

    def prepare(self, sql):
        return Statement(self, sql)

    def execute(self, sql, params=()):
        # Bounded per-connection parsed statement cache; explicit prepare bypasses it.
        if len(sql) > 4096:
            return self.prepare(sql).execute(params)
        if sql not in self.statement_cache:
            if len(self.statement_cache) >= 64:
                del self.statement_cache[next(iter(self.statement_cache))]
            self.statement_cache[sql] = self.prepare(sql)
        return self.statement_cache[sql].execute(params)

    def query(self, sql, params=()):
        return self.execute(sql, params)

    def last_insert_row_id(self):
        return self.last_id

    def changes(self):
        return self._changes

    def committed(self, transaction_id):
        """True means found in visible history; false may not rule out an in-flight remote request."""
        if not hasattr(self.storage, 'committed'):
            raise SqlError('committed() is not supported by this storage')
        return self.storage.committed(transaction_id)

    def metrics(self):
        if not hasattr(self.storage, 'metrics'):
            raise SqlError('metrics() is not supported by this storage')
        return self.storage.metrics()

    def prometheus_metrics(self):
        if not hasattr(self.storage, 'prometheus'):
            raise SqlError('prometheusMetrics() is not supported by this storage')
        return self.storage.prometheus()

    def transaction(self, work, max_retries=50):
        """Run work(connection) in one transaction and commit it, starting again from a fresh snapshot when a
        concurrent commit wins. work may therefore run more than once. UnknownCommit is never retried."""
        if self.tx is not None:
            raise SqlError('Transaction already active')
        if max_retries < 0:
            raise ValueError('maxRetries')
        attempt = 0
        while True:
            last = self.last_id
            changes = self._changes
            self.begin_transaction()
            own = self.tx
            try:
                result = work(self)
                if self.tx is not own:
                    raise SqlError('The transaction() callback must not end the transaction')
                self.commit()
                return result
            except BaseException as e:
                if self.tx is not None:
                    self.roll_back()
                self.last_id = last
                self._changes = changes
                if not isinstance(e, Conflict) or attempt >= max_retries:
                    raise
                self.backoff(attempt)
            attempt += 1

    @staticmethod
    def backoff(attempt):
        """Randomised exponential pause, at most 20 ms, so that competing writers spread out."""
        time.sleep(random.randint(50, min(20000, 100 << min(attempt, 8))) / 1000000)

    def in_transaction(self):
        return self.tx is not None

    def begin_transaction(self):
        if self.tx is not None:
            raise SqlError('Transaction already active')
        self.tx = self._begin_storage()

    def commit(self):
        if self.tx is None:
            raise SqlError('No active transaction')
        tx = self.tx
        self.tx = None
        self.savepoint_root = False
        tx.commit()

    def roll_back(self):
        if self.tx is None:
            raise SqlError('No active transaction')
        tx = self.tx
        self.tx = None
        self.savepoint_root = False
        tx.rollback()

    rollback = roll_back

    def table_names(self):
        """Schema introspection shares the current transaction snapshot (including uncommitted DDL)."""
        own = self.tx is None
        t = self._begin_storage() if own else self.tx
        try:
            names = []
            for _, raw in t.range(b'sql:s:', b'sql:s;'):
                names.append(self.shown(Codec.decode(raw), 'table'))
            names.sort(key=_b)
            return names
        finally:
            if own:
                t.rollback()

    @staticmethod
    def shown(entry, key):
        """Tables, views, indexes and references are matched by their lower case name and shown as written."""
        label = entry.get('parentLabel' if key == 'parent' else 'label')
        return entry[key] if label is None else label

    @staticmethod
    def qualified(schema, column):
        """table.column as declared, the way SQLite names it in a constraint violation."""
        for c in schema['cols']:
            if c['name'] == column:
                column = Connection.shown(c, 'name')
                break
        return Connection.shown(schema, 'table') + '.' + column

    def table_metadata(self, name):
        own = self.tx is None
        t = self._begin_storage() if own else self.tx
        try:
            s = self.schema(t, lc(name))
            columns = []
            indexes = []
            for c in s['cols']:
                c = dict(c)
                c['default'] = Values.untag(c['default'])
                columns.append(c)
            for i in s.get('indexes') or []:
                indexes.append({'name': self.shown(i, 'name'), 'columns': i['cols'], 'unique': i['unique']})
            primary = s.get('primaryKey')
            if primary is None:
                primary = [] if s['pk'] is None else [s['pk']]
            return {
                'name': self.shown(s, 'table'),
                'primaryKey': s['pk'],
                'primaryKeyColumns': primary,
                'columns': columns,
                'indexes': indexes,
                'checks': s.get('checks') or [],
                'foreignKeys': [dict({'table': self.shown(f, 'table')}, **{k: v for k, v in f.items() if k != 'table'})
                                for f in s.get('foreign') or []],
                'autoincrement': s.get('autoincrement') or False,
            }
        finally:
            if own:
                t.rollback()

    def bind(self, s, params):
        out = {}
        if isinstance(params, dict):
            keys = list(params.keys())
            is_list = keys == list(range(len(keys)))
            items = params.items()
        else:
            is_list = True
            items = enumerate(params)
        for key, v in items:
            if isinstance(key, (bytes, bytearray)):
                key = bytes(key).decode('utf-8', 'surrogateescape')
            if isinstance(key, str) and _INT_KEY.match(key):
                key = int(key)
            if isinstance(key, int):
                i = key + 1 if is_list else key
            else:
                i = s['named'].get(key)
                if i is None:
                    matches = [slot for name, slot in s['named'].items() if name[1:] == key]
                    if len(matches) == 1:
                        i = matches[0]
                if i is None:
                    raise SqlError('Unknown bind parameter: ' + key)
            if i < 1 or i > s['slots'] or i in out:
                raise SqlError('Invalid or duplicate bind parameter: ' + str(i))
            out[i] = SemanticProfile.normalize(v)
        used = s['used']
        for i in (used.values() if isinstance(used, dict) else used):
            if i not in out:
                raise SqlError('Missing bind parameter: ' + str(i))
        return out

    def execute_ast(self, s, params):
        """Internal entry point for prepared statements. AST is produced by Parser."""
        p = self.bind(s, params)
        op = s['op']
        if op == 'begin':
            self.begin_transaction()
            return Result()
        if op == 'commit':
            self.commit()
            return Result()
        if op == 'rollback':
            self.roll_back()
            return Result()
        if op == 'savepoint':
            if self.tx is None:
                self.begin_transaction()
                self.savepoint_root = True
            self.tx.savepoint(s['name'])
            return Result()
        if op == 'rollback_to' or op == 'release':
            if self.tx is None:
                raise SqlError('No active transaction')
            try:
                if op == 'rollback_to':
                    self.tx.rollback_to(s['name'])
                else:
                    self.tx.release_savepoint(s['name'])
            except LogicException as ex:
                raise SqlError(str(ex)) from ex
            if op == 'release' and self.savepoint_root and self.tx.savepoint_count() == 0:
                self.commit()
            return Result()
        if s.get('asof') is not None:
            return self._time_travel(s, p)
        if self.tx is not None:
            return self.statement(self.tx, s, p, False)
        # A single autocommit statement that loses a race has had no visible effect,
        # so it is simply executed again on the newer snapshot.
        attempt = 0
        while True:
            try:
                return self.statement(self._begin_storage(), s, p, True)
            except Conflict:
                if attempt >= self.AUTOCOMMIT_RETRIES:
                    raise
                self.backoff(attempt)
            attempt += 1

    def _time_travel(self, s, p):
        """A statement with FOR SYSTEM_TIME AS OF reads one past snapshot on a transaction of its own: no writer
        lock, and pending writes of an open transaction are neither seen nor touched. The lease keeps garbage
        collection away from the blocks of that snapshot from resolving it until the statement ends."""
        clauses = s['asof']
        s = {k: v for k, v in s.items() if k != 'asof'}
        lease = self.storage.store.protect()
        try:
            try:
                snapshots = {}
                for c in clauses:
                    snapshots[self.storage.resolve_snapshot(c['kind'], c['value'])] = True
                if len(snapshots) > 1:
                    raise SqlError('FOR SYSTEM_TIME AS OF clauses must resolve to the same snapshot')
                t = SqlTransaction(self.storage, next(iter(snapshots)))
            except writer.StorageError as e:
                raise SqlError(self._collected(e)) from e
            try:
                return self.statement(t, s, p, True)
            except writer.StorageError as e:
                if not str(e).startswith('Missing object'):
                    raise
                raise SqlError(writer.Database.HISTORY_COLLECTED) from e
        finally:
            lease.release()

    @staticmethod
    def _collected(e):
        return writer.Database.HISTORY_COLLECTED if str(e).startswith('Missing object') else str(e)

    def statement(self, t, s, p, own):
        op = s['op']
        last = self.last_id
        changes = self._changes
        try:
            r = t.atomic_statement(
                lambda _: self.with_hooks(t, p, lambda: self.run(t, s, p), op == 'select'))
        except BaseException as e:
            if own:
                t.rollback()
            if isinstance(e, SqlError) and op in ('insert', 'update', 'delete') and 'constraint failed' in str(e):
                # As in SQLite: a write stopped by a constraint changed no rows, and the rowid of the last row
                # it had inserted stays visible although the statement is undone. The exception is a foreign
                # key broken by a single-row INSERT, which SQLite rejects before the row is written.
                self._changes = 0
                if (op == 'insert' and s['query'] is None and len(s['rows']) == 1
                        and str(e).startswith('FOREIGN KEY')):
                    self.last_id = last
            else:
                self.last_id = last
                self._changes = changes
            raise
        if own:
            try:
                if op in ('select', 'explain'):
                    t.rollback()
                else:
                    t.commit()
            except BaseException:
                self.last_id = last
                self._changes = changes
                raise
        if op in ('insert', 'update', 'delete'):
            self._changes = r.affected
            self.total_changes += r.affected
        return r

    @staticmethod
    def schema_key(table):
        return b'sql:s:' + _hex(table)

    @staticmethod
    def prefix(schema):
        return b'sql:r:' + _b(schema['id']) + b':'

    @staticmethod
    def row_key(schema, id):
        return Connection.prefix(schema) + b'%016x' % ((id + (1 << 63)) & 0xFFFFFFFFFFFFFFFF)

    @staticmethod
    def row_id(key):
        v = int(key[-16:], 16) ^ (1 << 63)
        return v - (1 << 64) if v >= (1 << 63) else v

    def schema(self, t, name):
        if name in self.virtual:
            return self.virtual[name]
        raw = t.get(self.schema_key(name))
        if raw is None:
            raise SqlError('No such table: ' + name)
        return Codec.decode(raw)

    def affinities(self, schema):
        if schema is None:
            return {}
        a = {}
        for c in schema['cols']:
            a[c['name']] = c['aff']
        if 'virtual' not in schema:
            for n in ('rowid', '_rowid_', 'oid'):
                a[n] = 'INTEGER'
        return a

    def collations(self, schema):
        """Column => collating sequence, for the columns that do not use BINARY. The rowid and its alias (an
        INTEGER PRIMARY KEY) map to False: SQLite does not see a collating sequence there at all, so the
        other operand of a comparison, or the other branch of a compound select, may supply one."""
        c = {}
        cols = schema['cols'] if schema is not None else []
        for col in cols:
            if col.get('collate') is not None:
                c[col['name']] = Values.collation(col['collate'])
        c = {k: v for k, v in c.items() if v}
        for col in cols:
            if col.get('pk'):
                c[col['name']] = False
        if schema is not None and 'virtual' not in schema:
            for n in ('rowid', '_rowid_', 'oid'):
                c.setdefault(n, False)
        return c

    def evaluator(self, p, schema, table):
        return Evaluator(p, self.affinities(schema), table, False, self.collations(schema))

    def create(self, t, s, p):
        name = s['table']
        if name.startswith('sqlite_'):
            raise SqlError('Reserved table name')
        key = self.schema_key(name)
        if t.get(self.index_name(name)) is not None:
            raise SqlError('Name already used by index')
        if t.get(self.view_key(name)) is not None:
            if s['if']:
                return Result()
            raise SqlError('View already exists: ' + name)
        if t.get(key) is not None:
            if s['if']:
                return Result()
            raise SqlError('Table already exists: ' + name)
        cols = []
        pk = None
        primary = False
        seen = {}
        e = Evaluator(p)
        if len(s['cols']) > 2000:
            raise SqlError('Column limit exceeded')
        # PHP array union of the two lists: the right-hand names at positions 0-2 are shadowed by the left.
        # CREATE TABLE AS names columns after the select list, whatever it says.
        reserved = ['rowid', '_rowid_', 'oid']
        if not s.get('ctas'):
            reserved += ['foreign', 'check', 'true', 'false', 'null']
        for c in s['cols']:
            n = c['name']
            if n in seen or n in reserved:
                raise SqlError('Duplicate or unsupported column name: ' + n)
            seen[n] = True
            if c['pk'] or c['primary']:
                if primary:
                    raise SqlError('Multiple primary keys')
                primary = True
                if c['pk']:
                    pk = n
            c = self.prepare_default(c, e)
            c['aff'] = SemanticProfile.affinity(c['type'])
            c['collate'] = Values.collation(c.get('collate'))
            if s.get('strict'):
                self.strict_column(s['label'], c)
            cols.append(c)
        schema = {
            'id': os.urandom(16).hex(),
            'table': name,
            'label': s['label'],
            'pk': pk,
            'cols': cols,
            'indexes': [],
            'autoincrement': any(c.get('autoincrement') is True for c in cols),
            'sql': 'CREATE TABLE ' + s['text'],
            'seq': self.next_sequence(t),
        }
        # sqlite_sequence appears with the first AUTOINCREMENT table and stays for good.
        if schema['autoincrement'] and t.get(b'sql:g') is None:
            t.put(b'sql:g', str(schema['seq']).encode())
        sets = []
        for c in cols:
            if (c['unique'] or c['primary']) and not c['pk']:
                sets.append([c['name']])
            if c['primary']:
                schema['primaryKey'] = [c['name']]
        if s['primaryKey'] is not None:
            schema['primaryKey'] = s['primaryKey']
        indexed = {}
        by_name = {c['name']: c['collate'] for c in cols}
        for set_ in sets + list(s['uniques']):
            for n in set_:
                if n not in seen:
                    raise SqlError('Unknown column in table constraint: ' + n)
            ordered = sorted(set_, key=_b)
            if len(set(ordered)) != len(ordered):
                raise SqlError('Duplicate column in constraint')
            # Equivalent constraints share one index, as in SQLite.
            joined = '\0'.join(ordered)
            if joined in indexed:
                continue
            indexed[joined] = True
            number = str(len(schema['indexes']) + 1)
            schema['indexes'].append({
                'id': os.urandom(16).hex(),
                'name': 'sqlite_autoindex_' + name + '_' + number,
                'label': 'sqlite_autoindex_' + s['label'] + '_' + number,
                'cols': set_,
                'coll': [by_name.get(n) for n in set_],
                'unique': True,
                'auto': True,
            })
        schema = self.add_constraints(t, schema, s)
        if s.get('strict'):
            schema['strict'] = True
        t.put(key, Codec.encode(schema))
        return Result()

    # A STRICT table accepts only these declared types, and every non-default value must fit its column.
    def strict_column(self, label, c):
        shown = c.get('label') or c['name']
        if c['type'] == '':
            raise SqlError('missing datatype for ' + label + '.' + shown)
        if c['type'] not in ('INT', 'INTEGER', 'REAL', 'TEXT', 'BLOB', 'ANY'):
            raise SqlError('unknown datatype for ' + label + '.' + shown + ': "' + (c.get('typeText') or c['type']) + '"')

    def strict_value(self, label, c, v):
        if v is None or c['type'] == 'ANY':
            return v
        r = Values.apply(v, c['aff'])
        t = c['type']
        if t in ('INT', 'INTEGER'):
            ok = isinstance(r, int)
        elif t == 'REAL':
            ok = isinstance(r, float)
        elif t == 'TEXT':
            ok = isinstance(r, bytes)
        else:
            ok = isinstance(r, Values.Blob)
        if not ok:
            raise SqlError('cannot store ' + Values.type_of(v).upper() + ' value in ' + t + ' column ' + label + '.' + (c.get('label') or c['name']))
        return r

    def alter_add(self, t, s, p):
        schema = self.schema(t, s['table'])
        c = s['column']
        n = c['name']
        if (len(schema['cols']) >= 2000
                or n in self.affinities(schema)
                or n in ('primary', 'unique', 'constraint', 'foreign', 'check', 'true', 'false', 'null')):
            raise SqlError('Duplicate or unsupported column')
        if c['pk'] or c['primary'] or c['unique'] or c['autoincrement'] or c['foreign'] or c['checks']:
            raise SqlError('ADD COLUMN supports literal defaults, COLLATE and NOT NULL only')
        e = Evaluator(p)
        c = self.prepare_default(c, e)
        if c.get('defaultExpr') is not None:
            raise SqlError('Cannot add a column with a non-constant default')
        c['aff'] = SemanticProfile.affinity(c['type'])
        c['collate'] = Values.collation(c.get('collate'))
        if schema.get('strict'):
            self.strict_column(schema.get('label') or schema['table'], c)
        default = Values.apply(Values.untag(c['default']), c['aff'])
        if c['notnull'] and default is None:
            raise SqlError('NOT NULL requires non-NULL default')
        # Keep the existing row format; rewrite atomically. Range dependencies
        # invalidate concurrent row insert/update and schema point read protects writers.
        for id, raw in list(self.raw_rows(t, schema)):
            vals = Values.decode_row(raw)
            vals.append(default)
            t.put(self.row_key(schema, id), Values.encode_row(vals))
        if schema.get('sql') is not None:
            schema['sql'] = self.append_column_sql(schema, s['text'])
        schema['cols'].append(c)
        schema.pop('planner_stats', None)
        t.put(self.schema_key(schema['table']), Codec.encode(schema))
        return Result()

    def prepare_default(self, c, e):
        """A literal default is stored as a tagged value; any other constant expression, such as
        CURRENT_TIMESTAMP or datetime('now'), is stored as an expression evaluated at INSERT time."""
        c = dict(c)
        e.validate(c['default'])
        if self.literal_default(c['default']):
            c['default'] = Values.tag(e.value(c['default']))
            return c
        if not self.is_constant(c['default']):
            raise SqlError('Default value of column [' + c['name'] + '] is not constant')
        c['defaultExpr'] = c['default']
        c['default'] = Values.tag(None)
        return c

    def default_of(self, c):
        if c.get('defaultExpr') is not None:
            return Evaluator([]).value(c['defaultExpr'])
        return Values.untag(c['default'])

    def literal_default(self, e):
        return e[0] in ('lit', 'literal', 'bool') or (
            e[0] == 'unary' and e[1] in ('+', '-') and self.literal_default(e[2]))

    def row(self, schema, id, raw):
        vals = Values.decode_row(raw)
        if len(vals) != len(schema['cols']):
            raise SqlError('Invalid stored row')
        r = {}
        for i, c in enumerate(schema['cols']):
            r[c['name']] = vals[i]
        if 'virtual' not in schema:
            for n in ('rowid', '_rowid_', 'oid'):
                r[n] = id
        return r

    def raw_rows(self, t, schema):
        if 'virtual' in schema:
            yield from enumerate(schema['virtual'])
            return
        pre = self.prefix(schema)
        for key, raw in t.range(pre, self.prefix_end(pre)):
            yield self.row_id(key), raw

    @staticmethod
    def prefix_end(prefix):
        # All SQL prefixes end in ASCII ':'; exclusive successor is ';'.
        if not prefix.endswith(b':'):
            raise LogicException('Invalid SQL prefix')
        return prefix[:-1] + b';'

    @staticmethod
    def index_name(name):
        return b'sql:i:' + _hex(name)

    def index_prefix(self, idx):
        return b'sql:o1:' + _b(idx['id']) + b':'

    def value_key(self, v):
        # Hex preserves unsigned byte order; colon separates components for ANALYZE.
        return OrderedKey.value(v).hex().encode() + b':'

    def index_tuple(self, idx, row):
        key = b''
        null = False
        colls = idx['coll']
        for i, name in enumerate(idx['cols']):
            v = row[name]
            null = null or v is None
            key += self.value_key(SemanticProfile.fold(v, colls[i] if i < len(colls) else None))
        return [key, null]

    def change_index(self, t, schema, idx, row, id, insert):
        tup, null = self.index_tuple(idx, row)
        prefix = self.index_prefix(idx)
        suffix = b'%016x' % ((id + (1 << 63)) & 0xFFFFFFFFFFFFFFFF)
        entry = prefix + tup + suffix
        guard = b'sql:u:' + _b(idx['id']) + b':' + tup
        if len(entry) > 1048576 or len(guard) > 1048576:
            raise SqlError('Index key too large')
        if insert:
            if idx['unique'] and not null:
                old = t.get(guard)
                if old is not None and old != suffix:
                    raise SqlError('UNIQUE constraint failed: '
                                   + ', '.join(self.qualified(schema, c) for c in idx['cols']))
                t.put(guard, suffix)
            t.put(entry, Values.encode_row([row[c] for c in idx['cols']]))
        else:
            if idx['unique'] and not null:
                t.delete(guard)
            t.delete(entry)

    def index_row(self, t, schema, row, id, insert):
        for idx in schema.get('indexes') or []:
            self.change_index(t, schema, idx, row, id, insert)

    def create_index(self, t, s):
        name = s['index']
        if name.startswith('sqlite_'):
            raise SqlError('Reserved index name')
        key = self.index_name(name)
        if t.get(key) is not None:
            if s['if']:
                return Result()
            raise SqlError('Index already exists')
        if t.get(self.schema_key(name)) is not None:
            raise SqlError('Name already used by table')
        schema = self.schema(t, s['table'])
        cols = [c['name'] for c in schema['cols']]
        for c in s['cols']:
            if c not in cols:
                raise SqlError('No such index column: ' + c)
        by_name = {c['name']: c.get('collate') for c in schema['cols']}
        coll = []
        collations = s['collations']
        for i, c in enumerate(s['cols']):
            given = Values.collation(collations[i] if i < len(collations) else None)
            coll.append(given if given is not None else by_name.get(c))
        idx = {
            'id': os.urandom(16).hex(),
            'name': name,
            'label': s['label'],
            'cols': s['cols'],
            'coll': coll,
            'unique': s['unique'],
            'auto': False,
            'sql': 'CREATE ' + ('UNIQUE ' if s['unique'] else '') + 'INDEX ' + s['text'],
            'seq': self.next_sequence(t),
        }
        for id, raw in list(self.raw_rows(t, schema)):
            self.change_index(t, schema, idx, self.row(schema, id, raw), id, True)
        schema['indexes'].append(idx)
        schema.pop('planner_stats', None)
        t.put(self.schema_key(s['table']), Codec.encode(schema))
        t.put(key, _b(s['table']))
        return Result()

    def drop_index(self, t, s):
        key = self.index_name(s['index'])
        table = t.get(key)
        if table is None:
            if s['if']:
                return Result()
            raise SqlError('No such index')
        table = table.decode('utf-8', 'surrogateescape')
        schema = self.schema(t, table)
        for i, idx in enumerate(schema.get('indexes') or []):
            if idx['name'] == s['index']:
                if idx['unique']:
                    for child in self.foreign_schemas(t):
                        for fk in child['foreign']:
                            if self.fk_key(fk) and fk['table'] == table and idx['cols'] == [fk['parent']]:
                                raise SqlError('Cannot drop index: referenced by a FOREIGN KEY')
                for id, raw in list(self.raw_rows(t, schema)):
                    self.change_index(t, schema, idx, self.row(schema, id, raw), id, False)
                del schema['indexes'][i]
                schema.pop('planner_stats', None)
                t.put(self.schema_key(table), Codec.encode(schema))
                t.delete(key)
                return Result()
        raise SqlError('Invalid index catalog')

    def terms(self, where):
        if where is None:
            return []
        if where[0] == 'binary' and where[1] == 'AND':
            return self.terms(where[2]) + self.terms(where[3])
        return [where]

    def access(self, where, e, schema, cost_based=False, t=None):
        """With a transaction, several possible lookups are told apart by counting what each would read."""
        point, id = self.point_key(where, e, schema)
        if point:
            return ['SEARCH INTEGER PRIMARY KEY', id]
        prefix = self.prefix(schema)
        lo = prefix
        hi = self.prefix_end(prefix)
        bounded = False
        equal = {}
        inequalities = {}
        lists = {}
        alternatives = []
        rowids = None
        aff = self.affinities(schema)
        indexed = set()
        for idx in schema.get('indexes') or []:
            indexed.update(idx['cols'])
        for term in self.terms(where):
            if term[0] == 'binary' and term[1] == 'OR':
                alternatives.append(term)
            if (term[0] == 'in' or term[0] == 'inselect') and not term[3] and not (len(term) > 6 and term[6] is not None):
                n = e.column(term[1])
                if n is None:
                    continue
                rowid = n == schema['pk'] or n in ('rowid', '_rowid_', 'oid')
                # Preparing a long list is not free, so only for a column that something can look up.
                if not rowid and n not in indexed:
                    continue
                values = self.probe_values(term, e, aff.get(n))
                if values is None:
                    continue
                # As in the comparison itself: the left side decides, else the column of an IN (SELECT).
                coll = e.collation_of(term[1])
                if term[0] == 'inselect' and not e.decides_collation(term[1]):
                    coll = term[4] if len(term) > 4 else None
                if len(term[2]) == 1 and term[0] == 'in':
                    coll = e.collation_of(term[1], term[2][0])
                lists.setdefault(n, {}).setdefault('' if coll is None else coll, values)
                if rowid and rowids is None:
                    rowids = []
                    for v in values:
                        v = Values.apply(v, 'INTEGER')
                        if isinstance(v, int):
                            rowids.append(['SEARCH INTEGER PRIMARY KEY', v])
                continue
            tests = []
            if term[0] == 'binary' and term[1] in ('=', '==', '<', '>', '<=', '>='):
                tests.append([term[1], term[2], term[3]])
            if term[0] == 'between' and not term[4]:
                tests.append(['>=', term[1], term[2]])
                tests.append(['<=', term[1], term[3]])
            for op, a, b in tests:
                n = e.column(a)
                if n is None or not e.constant(b) or self.adv_volatile(b):
                    n = e.column(b)
                    if n is None or not e.constant(a) or self.adv_volatile(a):
                        continue
                    a, b = b, a
                    op = {'<': '>', '>': '<', '<=': '>=', '>=': '<='}.get(op, op)
                v = e.value(b)
                v = SemanticProfile.compare_affinity(None, v, aff.get(n), None)[1]
                # A CAST or an outer value of a correlated subquery has its own comparison affinity. A TEXT or
                # untyped column cannot be probed through an index by a numeric operand: SQLite converts the
                # stored text, e.g. '01' = CAST(1 AS INTEGER). Those terms stay residual scans (the same rule as
                # sqlite3IndexAffinityOk()).
                other = e.expr_affinity(b)
                numeric = other in ('INTEGER', 'REAL', 'NUMERIC')
                safe = not numeric or aff.get(n) in ('INTEGER', 'REAL', 'NUMERIC')
                coll_ab = e.collation_of(a, b)
                if op in ('=', '==') and v is not None and safe:
                    equal.setdefault(n, {})['' if coll_ab is None else coll_ab] = v
                if (safe and v is not None and op in ('<', '>', '<=', '>=')
                        and coll_ab is None and other is None):
                    inequalities.setdefault(n, []).append([op, self.value_key(v)])
                if (n == schema['pk'] or n in ('rowid', '_rowid_', 'oid')) and isinstance(v, int):
                    k = self.row_key(schema, v)
                    bounded = True
                    if op == '>' or op == '>=':
                        bound = k + b'\0' if op == '>' else k
                        if bound > lo:
                            lo = bound
                    if op == '<' or op == '<=':
                        bound = k + b'\0' if op == '<=' else k
                        if bound < hi:
                            hi = bound
        # Selective adaptation of SQLite 3.40.1 whereShortCut() (where.c):
        # ROWID equality first, then a fully constrained unique index, then
        # multi-row paths. Here the unique guard gives the rowid directly.
        best = None
        length = 0
        probed = 1
        choices = []
        unique = None
        unique_list = None
        cost_best = None
        cost = Values.INT_MAX
        unknown = False
        for idx in schema.get('indexes') or []:
            key = self.index_prefix(idx)
            # One probe for each combination of the values the leading columns are compared with.
            tuples = [b'']
            n = 0
            listed = False
            for ci, c in enumerate(idx['cols']):
                ic = idx['coll'][ci] if ci < len(idx['coll']) else None
                ik = '' if ic is None else ic
                if ik in equal.get(c, ()):
                    values = [equal[c][ik]]
                elif ik in lists.get(c, ()) and len(tuples) * len(lists[c][ik]) <= self.INDEX_PROBES:
                    values = lists[c][ik]
                    listed = True
                else:
                    break
                nxt = {}
                for start in tuples:
                    for v in values:
                        tup = start + self.value_key(SemanticProfile.fold(v, ic))
                        nxt[tup] = tup
                tuples = list(nxt.values())
                n += 1
            if not listed and n < len(idx['cols']) and (idx['coll'][n] if n < len(idx['coll']) else None) is None:
                range_ = inequalities.get(idx['cols'][n], [])
            else:
                range_ = []
            if n == 0 and not range_:
                continue
            full = n == len(idx['cols']) and idx['unique']
            paths = []
            for tup in tuples:
                if full:
                    paths.append(['SEARCH UNIQUE INDEX ' + idx['name'], b'sql:u:' + _b(idx['id']) + b':' + tup,
                                  None, 'unique'])
                else:
                    paths.append(['SEARCH INDEX ' + idx['name'], key + tup, self.prefix_end(key + tup)])
            if listed:
                path = [('SEARCH UNIQUE INDEX ' if full else 'SEARCH INDEX ') + idx['name'], paths, None, 'union']
            else:
                path = paths[0]
            if range_:
                fixed = key + tuples[0]
                # NULL cannot satisfy any ordinary inequality, even an
                # upper-only range. Skip its whole component prefix.
                lower = self.prefix_end(fixed + self.value_key(None))
                upper = self.prefix_end(fixed)
                for op, component in range_:
                    bound = fixed + component
                    if op == '>' or op == '>=':
                        if op == '>':
                            bound = self.prefix_end(bound)
                        if bound > lower:
                            lower = bound
                    else:
                        if op == '<=':
                            bound = self.prefix_end(bound)
                        if bound < upper:
                            upper = bound
                if lower > upper:
                    upper = lower
                path = ['SEARCH INDEX ' + idx['name'], lower, upper]
                n += 1
            if full and not listed and unique is None:
                unique = paths[0]
            if full and listed and unique_list is None:
                unique_list = path
            choices.append(path)
            if n > length or (n == length and len(tuples) < probed):
                best = path
                length = n
                probed = len(tuples)
            if cost_based:
                estimate = None if range_ else self.estimated_prefix(schema, idx, n)
                if estimate is None:
                    unknown = True
                else:
                    c = (4 * estimate + 2) * len(tuples)
                    if c < cost:
                        cost = c
                        cost_best = path
        if unique is not None:
            return unique
        if rowids is not None:
            return ['SEARCH INTEGER PRIMARY KEY', rowids, None, 'union']
        if unique_list is not None:
            return unique_list
        row_range = ['SEARCH INTEGER PRIMARY KEY RANGE', lo, hi] if bounded else None
        if row_range is None and cost_based and not unknown and cost_best is not None:
            # Approximate random lookup cost (4) versus sequential scan (1), from the statistics of ANALYZE.
            return cost_best if cost < max(1, schema['planner_stats']['rows']) else ['SCAN', lo, hi]
        # Without them the first choice is the ROWID range, else the longest prefix; another one is taken when a
        # count shows that it reads far less.
        # Only for lsm-o1: a remote backend would fetch blocks just to count.
        first = row_range if row_range is not None else best
        if t is not None and len(choices) + (0 if row_range is None else 1) > 1 and choices:
            return self.cheapest(t, first, choices)
        if first is not None:
            return first
        for term in alternatives:
            union = self.union_access(term, e, schema, cost_based, t)
            if union is not None:
                return union
        return ['SCAN', lo, hi]

    def cheapest(self, t, first, choices):
        """Index statistics gathered when they are needed: the entries each lookup would read are counted, in
        growing samples, until one of them ends. Another lookup replaces first only if it costs at most half, so
        it is never counted further than that. An index entry counts four times a row of a ROWID range, which
        needs no second read. Nothing is stored, so there is nothing to refresh."""
        for limit in self.SAMPLES:
            mine, ended = self.sample_cost(t, first, limit)
            # A few entries are not worth a second count.
            if ended and mine <= self.CHEAP_LOOKUP:
                break
            best = None
            least = mine // 2
            for path in choices:
                if path == first:
                    continue
                enough = min(limit, least // self.entry_cost(path) + 1)
                cost, whole = self.sample_cost(t, path, enough)
                if whole and (cost <= least if best is None else cost < least):
                    best = path
                    least = cost
            if best is not None:
                return best
            if ended:
                break
        return first

    @staticmethod
    def entry_cost(path):
        return 1 if path[0] == 'SEARCH INTEGER PRIMARY KEY RANGE' else 4

    def sample_cost(self, t, path, limit):
        """[cost, whether the lookup was counted to its end] of at most limit entries."""
        parts = path[1] if len(path) > 3 and path[3] == 'union' else [path]
        # Seeking costs too: more lookups than the sample holds are not all tried.
        if len(parts) > limit:
            return [self.entry_cost(path) * limit, False]
        n = 0
        for part in parts:
            if n >= limit:
                break
            n += t.estimate(part[1], part[2], limit - n)
        return [self.entry_cost(path) * n, n < limit]

    def probe_values(self, term, e, affinity):
        """The values an "x IN (...)" term can match, converted as an index probe needs them (NULL matches
        nothing); None when the list cannot be probed."""
        if len(term[2]) > 10000:
            return None
        numeric = ('INTEGER', 'REAL', 'NUMERIC')
        out = []
        for item in term[2]:
            if term[0] == 'in' and (not e.constant(item) or self.adv_volatile(item)):
                return None
            # As for "=": a numeric value from a subquery converts the text a TEXT column stores.
            if (term[0] == 'inselect' and affinity not in numeric
                    and e.expr_affinity(item) in numeric):
                return None
            v = SemanticProfile.compare_affinity(None, e.value(item), affinity, None)[1]
            if v is not None:
                out.append(v)
        return out

    def union_access(self, term, e, schema, cost_based, t):
        """An OR whose every branch can be looked up by primary key or index reads the union of those rows, as
        exprAnalyzeOrTerm() and the MULTI-INDEX OR of SQLite's where.c do; None when one branch needs a scan."""
        paths = []
        branches = [term]
        while branches:
            branch = branches.pop()
            if branch[0] == 'binary' and branch[1] == 'OR':
                branches.append(branch[2])
                branches.append(branch[3])
                continue
            if len(paths) >= self.INDEX_PROBES:
                return None
            path = self.access(branch, e, schema, cost_based, t)
            if path[0] == 'SCAN':
                return None
            paths.append(path)
        return ['MULTI-INDEX OR', paths, None, 'union']

    def path_ids(self, t, schema, path):
        """The rowids a lookup names. The rows themselves are read, and the WHERE is checked, by the caller."""
        kind = path[3] if len(path) > 3 else None
        if kind == 'union':
            for part in path[1]:
                yield from self.path_ids(t, schema, part)
        elif kind == 'unique':
            suffix = t.get(path[1])
            if suffix is None:
                return
            yield self.guard_id(suffix)
        elif len(path) == 2:
            if path[1] is not None:
                yield path[1]
        else:
            for key, _ in t.range(path[1], path[2]):
                yield self.row_id(key)

    @staticmethod
    def guard_id(suffix):
        if not re.fullmatch(rb'[0-9a-f]{16}', suffix):
            raise SqlError('Invalid unique guard')
        return Connection.row_id(suffix)

    def point_key(self, where, e, schema):
        if where is None:
            return [False, None]
        if where[0] == 'binary' and where[1] == 'AND':
            for branch in (where[2], where[3]):
                key = self.point_key(branch, e, schema)
                if key[0]:
                    return key
        if where[0] == 'binary' and where[1] in ('=', '=='):
            for col, expr in ((where[2], where[3]), (where[3], where[2])):
                n = e.column(col)
                if (n is not None
                        and (n == schema['pk'] or n in ('rowid', '_rowid_', 'oid'))
                        and e.constant(expr)
                        and not self.adv_volatile(expr)):
                    v = Values.apply(e.value(expr), 'INTEGER')
                    return [True, v if isinstance(v, int) else None]
        return [False, None]

    def candidates(self, t, schema, e, where, access=None, reverse=False):
        """Generator of (id, row)."""
        if 'virtual' in schema:
            for id, raw in enumerate(schema['virtual']):
                yield id, self.row(schema, id, raw)
            return
        if access is None:
            access = self.access(where, e, schema, False, t)
        if len(access) > 3 and access[3] == 'union':
            # Read in rowid order, each row once, as a scan of the table would.
            ids = {}
            for id in self.path_ids(t, schema, access):
                ids[id] = True
                if len(ids) > self.UNION_ROWS:
                    break
            if len(ids) <= self.UNION_ROWS:
                for id in sorted(ids, reverse=reverse):
                    raw = t.get(self.row_key(schema, id))
                    if raw is not None:
                        yield id, self.row(schema, id, raw)
                return
            # Too many rows to collect first: the scan streams them.
            access = ['SCAN', self.prefix(schema), self.prefix_end(self.prefix(schema))]
        if len(access) > 3 and access[3] == 'unique':
            suffix = t.get(access[1])
            if suffix is None:
                return
            id = self.guard_id(suffix)
            raw = t.get(self.row_key(schema, id))
            if raw is None:
                raise SqlError('Dangling unique guard')
            yield id, self.row(schema, id, raw)
            return
        if len(access) == 2:
            id = access[1]
            if id is not None:
                raw = t.get(self.row_key(schema, id))
                if raw is not None:
                    yield id, self.row(schema, id, raw)
            return
        names = [c['name'] for c in schema['cols']]
        width = len(names)
        via_index = access[0].startswith('SEARCH INDEX ')
        decode = Values.decode_row
        for key, raw in t.range(access[1], access[2], reverse):
            id = self.row_id(key)
            if via_index:
                raw = t.get(self.row_key(schema, id))
                if raw is None:
                    raise SqlError('Dangling index entry')
            vals = decode(raw)
            if len(vals) != width:
                raise SqlError('Invalid stored row')
            r = dict(zip(names, vals))
            r['rowid'] = r['_rowid_'] = r['oid'] = id
            yield id, r

    def next_row_id(self, t, schema):
        prefix = self.prefix(schema)
        last = t.last_in_range(prefix, self.prefix_end(prefix))
        mx = None if last is None else self.row_id(last[0])
        if schema.get('autoincrement'):
            mx = max(0, mx if mx is not None else 0, self.sequence(t, schema))
        if mx == Values.INT_MAX:
            raise SqlError('Automatic ROWID exhausted (random fallback not implemented)')
        return (mx if mx is not None else 0) + 1

    def target_column(self, n, schema, aff):
        if n not in aff:
            raise SqlError('No such column: ' + n)
        if n in ('rowid', '_rowid_', 'oid'):
            return schema['pk'] if schema['pk'] is not None else 'rowid'
        return n

    def make_row(self, schema, given, id):
        row = []
        for c in schema['cols']:
            n = c['name']
            v = id if c['pk'] else (given[n] if n in given else self.default_of(c))
            if schema.get('strict'):
                v = self.strict_value(schema.get('label') or schema['table'], c, v)
            else:
                v = Values.apply(v, c['aff'])
            if v is None and c['notnull']:
                raise SqlError('NOT NULL constraint failed: ' + self.qualified(schema, n))
            row.append(v)
        return row

    def insert(self, t, s, p, schema, e, aff):
        names = s.get('cols')
        if names is None:
            names = [c['name'] for c in schema['cols']]
        names = [self.target_column(n, schema, aff) for n in names]
        if len(set(names)) != len(names):
            raise SqlError('Duplicate insert column')
        const = Evaluator(p)
        count = 0
        nxt = None
        up = s.get('upsert')
        target = None
        sets = {}
        ue = None
        if up is not None:
            target = self.upsert_target(schema, up['target'])
            ua = dict(aff)
            for n, a in aff.items():
                ua['excluded.' + n] = a
            ue = Evaluator(p, ua, schema['table'], True)
            for n, ex in up['sets']:
                n = self.target_column(n, schema, aff)
                if n in sets:
                    raise SqlError('Duplicate update column')
                ue.validate(ex)
                sets[n] = ex
            if up['where'] is not None:
                ue.validate(up['where'])
        rows = s['rows']
        if s['query'] is not None:
            # Materialised before the first write, so inserting from the target table terminates.
            result = self.run_select(t, s['query'], p)
            if len(result.columns) != len(names):
                raise SqlError('Wrong number of values')
            rows = [[['resolved', v, None] for v in row] for row in result.rows]
        for exprs in rows:
            if len(exprs) != len(names):
                raise SqlError('Wrong number of values')
            vals = []
            for expr in exprs:
                const.validate(expr)
                vals.append(const.value(expr))
            given = dict(zip(names, vals))
            provided = given.get(schema['pk'] if schema['pk'] is not None else 'rowid')
            if provided is None:
                id = nxt if nxt is not None else self.next_row_id(t, schema)
            else:
                id = Values.integer_key(provided)
            if provided is None or (nxt is not None and id >= nxt):
                nxt = None if id == Values.INT_MAX else id + 1
            key = self.row_key(schema, id)
            if s['replace']:
                given = self.replace_defaults(schema, given)
            try:
                raw = Values.encode_row(self.make_row(schema, given, id))
                row = self.row(schema, id, raw)
                self.check_constraints(schema, row)
                self.check_view(s, e, row)
            except SqlError as x:
                # OR IGNORE also skips a row that breaks NOT NULL or CHECK.
                if s.get('ignore') and re.match(r'(NOT NULL|CHECK) constraint failed', str(x)):
                    continue
                raise
            if schema.get('autoincrement'):
                self.advance_sequence(t, schema, id)
            hit = None
            if up is not None:
                hit = self.upsert_conflict(t, schema, row, id, target, not sets)
            if hit is not None:
                # An ignored insert must not advance the implicit ROWID allocator.
                nxt = None
                if not sets:
                    continue
                old_raw = t.get(self.row_key(schema, hit))
                if old_raw is None:
                    raise SqlError('Dangling UPSERT index')
                old = self.row(schema, hit, old_raw)
                ctx = dict(old)
                for n, v in row.items():
                    ctx['excluded.' + n] = v
                if up['where'] is not None and SemanticProfile.truth(ue.value(up['where'], ctx)) != 1:
                    continue
                given = dict(old)
                for n, expr in sets.items():
                    given[n] = ue.value(expr, ctx)
                self.replace_row(t, schema, hit, old, given)
                count += 1
                continue
            if s['replace']:
                self.remove_conflicting(t, schema, row, id)
            if t.get(key) is not None:
                raise SqlError('UNIQUE constraint failed: '
                               + self.qualified(schema, schema['pk'] if schema['pk'] is not None else 'rowid'))
            self.index_row(t, schema, row, id, True)
            t.put(key, raw)
            self.touch_foreign(schema, id)
            self.last_id = id
            count += 1
        self.verify_affected_foreign(t, schema, up is not None and bool(sets))
        return Result(affected=count, plan='INSERT ROWID')

