"""Statement execution of Connection (second half of src/Sql/Connection.php): run, SELECT and its O1 access proofs.

Conventions of this mixin:
* Methods of the other parts are called by their snake_case names. Static PHP helpers (schema_key, row_key, row_id,
  prefix, prefix_end, index_prefix, guard_id, aggregate_layout, ...) are called as self.<name>.
* PHP by-reference parameters: lists/dicts that are only filled (extract_aggregates' $aggs, o1_cover_columns'
  $needed, the aggregate state of adv_step) are mutated in place; the one scalar out-parameter, ordered_access'
  `bool &$mixed`, is a one-element list holder (mixed[0]).
* Row sources (candidates, o1_* generators, raw_rows) yield (id, row) pairs, like PHP `yield $id => $row`.
* The AST is shared by cached statements, so it is never mutated: PHP copy-on-write arrays are copied here.
"""
import functools

from . import values as Values
from .evaluator import Evaluator
from .result import Result
from .semantic_profile import SemanticProfile
from .strs import b as _b, lc, uc
from .topn import TopN
from .values import Blob, SqlError

_ROWID_NAMES = ['rowid', '_rowid_', 'oid']
_CONST_KINDS = ('literal', 'param', 'lit', 'bool')
_MASK64 = 0xFFFFFFFFFFFFFFFF


def _at(a, i):
    """PHP `$a[$i] ?? null` on a list."""
    return a[i] if i < len(a) else None


def _first(a, b):
    return b if a is None else a


def _collated(idx):
    return any(c is not None for c in (idx.get('coll') or []))


class ConnectionRun:
    @staticmethod
    def check_view(s, e, row):
        """WITH CHECK OPTION: a row written through the view must satisfy its predicate."""
        if s.get('viewCheck') is not None and SemanticProfile.truth(e.value(s['viewCheck'], row)) != 1:
            raise SqlError('CHECK OPTION failed')

    def run(self, t, s, p):
        self.reset_foreign()
        op = s['op']
        if op in ('select', 'insert', 'update', 'delete', 'create_as'):
            s = self.expand_views(t, s)
        if s.get('with') and op != 'select':
            # WITH before INSERT, UPDATE or DELETE: the tables exist while the statement runs.
            outer = self.virtual
            try:
                self.materialize_with(t, s, p, None)
                s = dict(s)
                s['with'] = []
                return self.run(t, s, p)
            finally:
                self.virtual = outer
        if op == 'explain':
            # Explain never executes a subquery or scans table rows.
            if (
                s['joins']
                or s['group']
                or s['having'] is not None
                or s['compound']
                or s['with']
                or (s['source'] is not None and s['source']['alias'] != s['table'])
                or any(c[0][0] == 'qstar' for c in s['cols'])
            ):
                raise SqlError('EXPLAIN supports simple SELECT only')
            stack = [s]
            while stack:
                node = stack.pop()
                if isinstance(node, (list, tuple)) and node and node[0] in ('subquery', 'inquery'):
                    raise SqlError('EXPLAIN subqueries unsupported')
                for child in (node.values() if isinstance(node, dict) else node):
                    if isinstance(child, (list, tuple, dict)):
                        stack.append(child)
            schema = None if s['table'] is None else self.schema(t, s['table'])
            e = Evaluator(p, self.affinities(schema), s['table'])
            if s['where'] is not None:
                e.validate(s['where'])
            return self.select(t, s, p, schema, e, True)
        if op in ('insert', 'update', 'delete') and self.is_sequence_table(s.get('table')):
            return self.sequence_write(t, s, p)
        if (s.get('view') and op in ('insert', 'update', 'delete')
                and t.get(self.view_key(s['table'])) is not None):
            s = self.view_write(t, s)
        if op == 'create_view':
            return self.create_view(t, s)
        if op == 'drop_view':
            return self.drop_view(t, s)
        if op == 'analyze':
            return self.analyze_table(t, s['table'])
        if op == 'select':
            return self.run_select(t, s, p)
        if op == 'alter_add':
            return self.alter_add(t, s, p)
        if op == 'alter_rename':
            return self.alter_rename(t, s)
        if op == 'alter_rename_column':
            return self.alter_rename_column(t, s)
        if op == 'alter_drop':
            return self.alter_drop(t, s)
        if op == 'create_as':
            return self.create_as(t, s, p)
        if op == 'pragma':
            return self.pragma(t, s)
        if op == 'create':
            return self.create(t, s, p)
        if op == 'create_index':
            return self.create_index(t, s)
        if op == 'drop_index':
            return self.drop_index(t, s)
        if op == 'drop':
            k = self.schema_key(s['table'])
            if t.get(k) is None:
                if s['if']:
                    return Result()
                raise SqlError('No such table: ' + s['table'])
            schema = self.schema(t, s['table'])
            self.protect_foreign_drop(t, schema)
            self.drop_dependents(t, s, s['table'], 'table')
            for id, raw in list(self.raw_rows(t, schema)):
                self.index_row(t, schema, self.row(schema, id, raw), id, False)
                t.delete(self.row_key(schema, id))
            for idx in schema.get('indexes') or []:
                if not idx['auto']:
                    t.delete(self.index_name(idx['name']))
            if schema.get('autoincrement') or False:
                t.delete(self.sequence_key(schema))
            t.delete(k)
            return Result()
        schema = None if s['table'] is None else self.schema(t, s['table'])
        aff = self.affinities(schema)
        e = self.evaluator(p, schema, s['table'])

        def resolve(x):
            return self.resolve_expr(t, x, p)

        if s.get('viewCheck') is not None:
            s = dict(s)
            s['viewCheck'] = resolve(s['viewCheck'])
            e.validate(s['viewCheck'])
        if op == 'insert':
            s = dict(s)
            if s['rows']:
                s['rows'] = [[resolve(x) for x in row] for row in s['rows']]
            if s.get('upsert') is not None:
                up = dict(s['upsert'])
                up['sets'] = [[st[0], resolve(st[1])] + list(st[2:]) for st in up['sets']]
                if up['where'] is not None:
                    up['where'] = resolve(up['where'])
                s['upsert'] = up
            return self.insert(t, s, p, schema, e, aff)
        if s.get('where') is not None:
            s = dict(s)
            s['where'] = resolve(s['where'])
            e.validate(s['where'])
        sets = {}
        if op == 'update':
            for n, expr in s['sets']:
                n = self.target_column(n, schema, aff)
                if n in sets:
                    raise SqlError('Duplicate update column')
                expr = resolve(expr)
                e.validate(expr)
                sets[n] = expr
        count = 0
        # Chosen once, on the state before the statement changes anything.
        access = self.access(s['where'], e, schema, False, t)
        mode = s.get('mode') or 'abort'
        for id, r in self.candidates(t, schema, e, s['where'], access):
            if s['where'] is not None and SemanticProfile.truth(e.value(s['where'], r)) != 1:
                continue
            key = self.row_key(schema, id)
            current = t.get(key)
            if current is None:
                continue
            r = self.row(schema, id, current)
            if op == 'delete':
                self.delete_row(t, schema, id, r)
            else:
                given = dict(r)
                for n, expr in sets.items():
                    given[n] = e.value(expr, r)
                self.check_view(s, e, given)
                if mode == 'replace':
                    given = self.replace_defaults(schema, given)
                if mode != 'abort' and not self.resolve_update_conflict(t, schema, id, given, s['mode']):
                    continue
                self.replace_row(t, schema, id, r, given)
            count += 1
        self.verify_affected_foreign(t, schema, True)
        return Result(affected=count, plan=access[0])

    # The column name SQLite reports: the column itself, else the expression as written.
    def label(self, e, text='', schemas=None):
        schemas = schemas or {}

        # A column is shown as it was declared, whatever the statement writes; rowid takes the name of the
        # INTEGER PRIMARY KEY column that it stands for.
        def declared(tables, name):
            for table in tables:
                for c in (schemas.get(table) or {}).get('cols') or []:
                    if c['name'] == name:
                        return _first(c.get('label'), name)
            if name not in _ROWID_NAMES:
                return name
            for table in tables:
                for c in (schemas.get(table) or {}).get('cols') or []:
                    if c.get('pk') or False:
                        return _first(c.get('label'), c['name'])
            return 'rowid'

        if e[0] == 'col':
            return declared(list(schemas.keys()), e[1])
        if e[0] == 'qualified':
            return declared([e[1]], e[2])
        return text if text != '' else 'expression'

    def extract_aggregates(self, x, aggs):
        if Evaluator.is_aggregate(x):
            aggs.append(x)
            return ['agg', len(aggs) - 1]
        return self.adv_children(x, lambda y: self.extract_aggregates(y, aggs))

    def fill_aggregates(self, x, values):
        if x[0] == 'agg':
            return ['lit', values[x[1]]]
        return self.adv_children(x, lambda y: self.fill_aggregates(y, values))

    # True when no column is referenced.
    def is_constant(self, x):
        if x[0] == 'col' or x[0] == 'qualified':
            return False
        constant = [True]

        def visit(y):
            constant[0] = self.is_constant(y) and constant[0]
            return y

        self.adv_children(x, visit)
        return constant[0]

    def distinct_key(self, row, collations=None):
        row = list(row)
        if collations:
            for i, v in enumerate(row):
                row[i] = SemanticProfile.fold(v, _at(collations, i))

        def key(v):
            if isinstance(v, float):
                try:
                    return Values.integer_key(v)
                except SqlError:
                    pass
            return v

        return Values.encode_row([key(v) for v in row])

    @staticmethod
    def materialized_value_bytes(v):
        return 64 + (len(v.bytes) if isinstance(v, Blob) else (len(v) if isinstance(v, (bytes, str)) else 0))

    # O1 order proof: direct BINARY columns, uniform direction and an index
    # prefix, optionally followed by ROWID only after the full tuple.
    # SQL leaves ties unspecified without a complete tie breaker.
    # Reuse a matching single index range, or replace a table scan.
    # `mixed` is a one-element list holder for the PHP out-parameter `bool &$mixed`.
    def ordered_access(self, schema, e, orders, exprs, collations, access, mixed):
        if 'virtual' in schema or not orders:
            return None
        dir = orders[0][2]
        mixed[0] = len(orders) > 1 and orders[-1][2] != dir
        cols = []
        for i, (kind, x, d) in enumerate(orders):
            if (d != dir and not (mixed[0] and i == len(orders) - 1)) or collations[i] is not None:
                return None
            col = e.column(exprs[x] if kind == 'index' else x)
            if col is None:
                return None
            cols.append(col)
        for idx in schema.get('indexes') or []:
            if _collated(idx):
                continue
            prefix = self.index_prefix(idx)
            candidate = access
            if (len(access) == 3 and access[0].startswith('SEARCH INDEX ')
                    and access[0] != 'SEARCH INDEX ' + idx['name']):
                # A longer BINARY index can preserve the same range and also
                # satisfy ORDER BY. Translate only component-prefix bounds,
                # never rowid bounds, union paths or unique guards.
                for selected in schema['indexes']:
                    if (access[0] != 'SEARCH INDEX ' + selected['name']
                            or _collated(selected)
                            or idx['cols'][:len(selected['cols'])] != selected['cols']):
                        continue
                    source = self.index_prefix(selected)
                    source_end = self.prefix_end(source)
                    translated = []
                    for bound in (access[1], access[2]):
                        if bound == source_end:
                            translated.append(self.prefix_end(prefix))
                        elif bound.startswith(source) and (bound.endswith(b':') or bound.endswith(b';')):
                            translated.append(prefix + bound[len(source):])
                        else:
                            break
                    if len(translated) == 2:
                        candidate = ['SEARCH INDEX ' + idx['name']] + translated
                    break
            fixed = 0
            # Only exact prefix ranges prove that omitted leading fields are
            # constant. Inequality ranges must not be mistaken for equality.
            if (len(candidate) == 3 and candidate[0] == 'SEARCH INDEX ' + idx['name']
                    and candidate[1].startswith(prefix)
                    and candidate[1].endswith(b':')
                    and candidate[2] == self.prefix_end(candidate[1])):
                fixed = candidate[1][len(prefix):].count(b':')
            match = False
            for skip in ([0] if fixed == 0 else [0, fixed]):
                suffix = idx['cols'][skip:]
                n = len(cols)
                if not mixed[0] and n <= len(suffix) and suffix[:n] == cols:
                    match = True
                    break
                if n != len(suffix) + 1 or cols[:-1] != suffix:
                    continue
                last = cols[n - 1]
                if last == schema['pk'] or (last in _ROWID_NAMES
                                            and last not in [c['name'] for c in schema['cols']]):
                    match = True
                    break
            if not match:
                continue
            if access[0] == 'SCAN':
                return ['SEARCH INDEX ' + idx['name'], prefix, self.prefix_end(prefix)]
            # Keep the original bounds, possibly on a longer compatible
            # index. Unrelated selective paths, unions and unique probes stay.
            if (len(candidate) == 3
                    and candidate[0] == 'SEARCH INDEX ' + idx['name']
                    and candidate[1].startswith(prefix)
                    and candidate[2] <= self.prefix_end(prefix)):
                return candidate
        return None

    def _equal_terms(self, e, aff, where):
        """The `column = constant` terms of a WHERE as {column: value key}, or None when any term is anything else."""
        equal = {}
        for term in self.terms(where):
            if term[0] != 'binary' or term[1] not in ('=', '=='):
                return None
            a, b = term[2], term[3]
            if b[0] not in _CONST_KINDS:
                a, b = b, a
            if b[0] not in _CONST_KINDS:
                return None
            name = e.column(a)
            if (name is None or name not in aff or name in equal
                    or e.collation_of(a, b) is not None or e.expr_affinity(b) is not None):
                return None
            v = SemanticProfile.compare_affinity(None, e.value(b), aff[name], None)[1]
            # NULL equality, repeated conditions and expressions stay residual.
            if v is None:
                return None
            equal[name] = self.value_key(v)
        return equal

    # Index-only COUNT proof. Use a single range whose bounds account for
    # every predicate, never an approximate access path or a metadata count.
    def count_access(self, schema, e, where, aggs):
        if 'virtual' in schema or len(aggs) != 1:
            return None
        call = aggs[0]
        if call[1] != 'count' or len(call[2]) != 1:
            return None
        arg = call[2][0]
        star = arg[0] == 'star'
        distinct = _at(call, 3) or False
        if distinct and (star or e.collation_of(arg) is not None):
            return None
        col = None if star else e.column(arg)
        if not star and col is None:
            return None
        aff = self.affinities(schema)
        non_null = star or col == schema['pk']
        for c in schema['cols']:
            if c['name'] == col and c['notnull']:
                non_null = True
        equal = self._equal_terms(e, aff, where)
        if equal is None:
            return None
        for idx in schema.get('indexes') or []:
            if _collated(idx):
                continue
            n = len(equal)
            if any(c not in equal for c in idx['cols'][:n]) or n > len(idx['cols']):
                continue
            lo = self.index_prefix(idx)
            for c in idx['cols'][:n]:
                lo += equal[c]
            hi = self.prefix_end(lo)
            if distinct:
                # A fixed component is constant; otherwise the next component
                # groups equal values consecutively. Never count a later field.
                position = idx['cols'].index(col) if col in idx['cols'] else False
                if position is False or position > n:
                    continue
                if position == n:
                    lo = self.prefix_end(lo + self.value_key(None))
                return ['INDEX ONLY COUNT DISTINCT ' + idx['name'], lo, hi, position]
            if not non_null and col not in equal:
                # A nullable count column must immediately follow the fixed
                # prefix; NULL is the first component in O1.
                if _at(idx['cols'], n) != col:
                    continue
                lo = self.prefix_end(lo + self.value_key(None))
            return ['INDEX ONLY COUNT ' + idx['name'], lo, hi]
        if not distinct and where is None and non_null:
            lo = self.prefix(schema)
            return ['KEY ONLY COUNT', lo, self.prefix_end(lo)]
        return None

    # SELECT DISTINCT of direct BINARY columns matching a leading index
    # prefix. Read one representative row per group, preserving the original
    # SQL storage class (O1 intentionally merges INTEGER/REAL equal values).
    def distinct_access(self, schema, e, exprs, orders, collations, where):
        if 'virtual' in schema or not exprs:
            return None
        aff = self.affinities(schema)
        equal = self._equal_terms(e, aff, where)
        if equal is None:
            return None
        cols = []
        for x in exprs:
            c = e.column(x)
            if c is None or e.collation_of(x) is not None:
                return None
            cols.append(c)
        # Only accept ORDER BY matching the projected prefix, uniform direction.
        dir = orders[0][2] if orders else 1
        for i, (kind, x, d) in enumerate(orders):
            if (d != dir or collations[i] is not None or i >= len(cols)
                    or e.column(exprs[x] if kind == 'index' else x) != cols[i]):
                return None
        for idx in schema.get('indexes') or []:
            if _collated(idx):
                continue
            n = len(equal)
            if n > len(idx['cols']) or any(c not in equal for c in idx['cols'][:n]):
                continue
            # Accept the projected leading tuple, or the suffix immediately
            # following an exact fixed prefix. No arbitrary residual filters.
            skip = 0
            if idx['cols'][:len(cols)] != cols:
                if idx['cols'][n:n + len(cols)] != cols:
                    continue
                skip = n
            prefix = self.index_prefix(idx)
            for c in idx['cols'][:n]:
                prefix += equal[c]
            return ['INDEX DISTINCT ' + idx['name'], prefix, self.prefix_end(prefix),
                    len(cols), dir == -1, idx, skip]
        return None

    def ordered_distinct_rows(self, t, schema, path):
        previous = None
        prefix = self.index_prefix(path[5])
        for key, raw in t.range(path[1], path[2], path[4]):
            parts = key[len(prefix):].split(b':')
            group = b':'.join(parts[path[6]:path[6] + path[3]])
            if group == previous:
                continue
            previous = group
            yield self.row_id(key), self.o1_cover_row(t, schema, path[5], key, raw)

    # Only direct columns and simple predicate trees are eligible. Unknown
    # expression forms (including subqueries and functions) fail closed.
    def o1_cover_columns(self, e, x, needed):
        k = x[0]
        if k in ('col', 'qualified'):
            c = e.column(x)
            if c is None:
                return False
            needed[c] = True
            return True
        if k in ('literal', 'lit', 'bool', 'param'):
            return True
        if k == 'binary':
            return self.o1_cover_columns(e, x[2], needed) and self.o1_cover_columns(e, x[3], needed)
        if k == 'unary':
            return self.o1_cover_columns(e, x[2], needed)
        if k == 'between':
            return (self.o1_cover_columns(e, x[1], needed)
                    and self.o1_cover_columns(e, x[2], needed)
                    and self.o1_cover_columns(e, x[3], needed))
        if k in ('collate', 'cast'):
            return self.o1_cover_columns(e, x[1], needed)
        return False

    def o1_cover_index(self, schema, e, exprs, orders, where, access):
        unique = _at(access, 3) == 'unique'
        if 'virtual' in schema or (not unique and (len(access) != 3 or not access[0].startswith('SEARCH INDEX '))):
            return None
        needed = {}
        for x in exprs:
            if not self.o1_cover_columns(e, x, needed):
                return None
        if where is not None and not self.o1_cover_columns(e, where, needed):
            return None
        for o in orders:
            if not self.o1_cover_columns(e, exprs[o[1]] if o[0] == 'index' else o[1], needed):
                return None
        for idx in schema.get('indexes') or []:
            if unique:
                if (access[0] != 'SEARCH UNIQUE INDEX ' + idx['name']
                        or not access[1].startswith(b'sql:u:' + str(idx['id']).encode() + b':')):
                    continue
            elif access[0] != 'SEARCH INDEX ' + idx['name'] or not access[1].startswith(self.index_prefix(idx)):
                continue
            names = [c['name'] for c in schema['cols']]
            available = list(idx['cols']) + [n for n in _ROWID_NAMES if n not in names]
            if schema['pk'] is not None:
                available.append(schema['pk'])
            if any(n not in available for n in needed):
                continue
            return idx
        return None

    def o1_cover_row(self, t, schema, idx, key, raw):
        id = self.row_id(key)
        # Earlier experimental O1 entries carried no payload.
        if raw == b'':
            base = t.get(self.row_key(schema, id))
            if base is None:
                raise SqlError('Dangling index entry')
            return self.row(schema, id, base)
        vals = Values.decode_row(raw)
        if len(vals) != len(idx['cols']):
            raise SqlError('Invalid covering payload')
        row = dict(zip(idx['cols'], vals))
        if schema['pk'] is not None:
            row[schema['pk']] = id
        names = [c['name'] for c in schema['cols']]
        for name in _ROWID_NAMES:
            if name not in names:
                row[name] = id
        tup = self.index_tuple(idx, row)[0]
        if key != _b(self.index_prefix(idx)) + _b(tup) + b'%016x' % ((id & _MASK64) ^ (1 << 63)):
            raise SqlError('Covering payload key mismatch')
        return row

    def o1_cover_rows(self, t, schema, idx, access, reverse):
        if _at(access, 3) == 'unique':
            suffix = t.get(access[1])
            if suffix is None:
                return
            id = self.guard_id(suffix)
            key = self.index_prefix(idx) + access[1][len(b'sql:u:' + str(idx['id']).encode() + b':'):] + suffix
            raw = t.get(key)
            if raw is None:
                raise SqlError('Dangling unique guard')
            yield id, self.o1_cover_row(t, schema, idx, key, raw)
            return
        for key, raw in t.range(access[1], access[2], reverse):
            yield self.row_id(key), self.o1_cover_row(t, schema, idx, key, raw)

    # Visit complete equal-tuple groups in the requested index direction,
    # then scan each group in the opposite rowid direction. No unbounded
    # group buffer. Register the complete original range for OCC even if LIMIT
    # stops the consumer early. All bounds are component prefixes.
    def o1_mixed_rows(self, t, schema, access, reverse, cover):
        outer = t.range(access[1], access[2], reverse)
        previous = None
        for key, _ in outer:
            group = key[:-16]
            if group == previous:
                continue
            previous = group
            lo = access[1] if group < access[1] else group
            end = self.prefix_end(group)
            hi = access[2] if end > access[2] else end
            for entry, raw in t.range(lo, hi, not reverse):
                id = self.row_id(entry)
                if cover is not None:
                    yield id, self.o1_cover_row(t, schema, cover, entry, raw)
                else:
                    base = t.get(self.row_key(schema, id))
                    if base is None:
                        raise SqlError('Dangling index entry')
                    yield id, self.row(schema, id, base)

    def select(self, t, s, p, schema, e, explain=False):
        columns = []
        exprs = []
        aggs = []
        aliases = {}
        bare = False
        for expr, alias, text, spelled in s['cols']:
            if expr[0] == 'star':
                if schema is None or alias is not None:
                    raise SqlError('Invalid SELECT *')
                bare = True
                for c in schema['cols']:
                    columns.append(_first(c.get('label'), c['name']))
                    exprs.append(['col', c['name']])
                    aliases[c['name']] = len(exprs) - 1
                continue
            # Aggregate calls become ['agg', n] placeholders, filled in after the scan.
            if spelled is not None:
                columns.append(spelled)
            elif alias is not None:
                columns.append(alias)
            else:
                columns.append(self.label(
                    expr, text, {} if schema is None else {(s.get('source') or {}).get('alias') or s['table']: schema}))
            first = len(aggs)
            expr = self.extract_aggregates(expr, aggs)
            for i in range(first, len(aggs)):
                e.validate(aggs[i], True)
            e.validate(self.fill_aggregates(expr, [None] * len(aggs)))
            if len(aggs) == first and not self.is_constant(expr):
                bare = True
            exprs.append(expr)
            aliases[alias if alias is not None else lc(columns[-1])] = len(exprs) - 1
        if aggs:
            for x in exprs:
                if not self.is_constant(self.fill_aggregates(x, [None] * len(aggs))):
                    bare = True
            if bare:
                raise SqlError('Mixed aggregate and non-aggregate projection unsupported')
        orders = []
        for ex, dir in s['order']:
            if ex[0] == 'literal' and ex[1] == 'int':
                i = Values.literal('int', _b(ex[2]))
                if not isinstance(i, int) or i < 1 or i > len(exprs):
                    raise SqlError('ORDER BY position out of range')
                orders.append(['index', i - 1, dir])
            elif ex[0] == 'col' and ex[1] in aliases:
                orders.append(['index', aliases[ex[1]], dir])
            else:
                if aggs:
                    raise SqlError('Aggregate ORDER BY must reference output')
                e.validate(ex)
                orders.append(['expr', ex, dir])
        # The collating sequence of each sort term; keys are folded once, so every sort is binary.
        order_coll = [e.collation_of(exprs[o[1]] if o[0] == 'index' else o[1]) for o in orders]
        const = Evaluator(p)
        limit = -1
        offset = 0
        if s['limit'] is not None:
            const.validate(s['limit'])
            limit = Values.integer_key(const.value(s['limit']))
        if s['offset'] is not None:
            const.validate(s['offset'])
            offset = max(0, Values.integer_key(const.value(s['offset'])))
        access = ['CONSTANT'] if schema is None else self.access(s['where'], e, schema, True, t)
        plan = access[0]
        reverse = False
        mixed = [False]
        # ROWID and qualified O1 paths preserve order. Legacy secondary tuples do not.
        # These read the table in rowid order; a single index range is in the order of the index keys.
        by_rowid = (_at(access, 3) == 'union'
                    or plan in ('SCAN', 'SEARCH INTEGER PRIMARY KEY RANGE', 'SEARCH INTEGER PRIMARY KEY'))
        if (schema is not None and not aggs and not s['distinct'] and len(orders) == 1 and by_rowid):
            kind, x, dir = orders[0]
            col = e.column(exprs[x] if kind == 'index' else x)
            if (col is not None
                    and (col == schema['pk'] or (col in _ROWID_NAMES
                                                 and col not in [c['name'] for c in schema['cols']]))
                    and order_coll[0] is None):
                reverse = dir == -1
                orders = []
                plan += ' + ORDER ROWID ' + ('DESC' if reverse else 'ASC')
        # Keep selective lookups and avoid reordering volatile expressions.
        if (schema is not None and not aggs and not s['distinct']
                and (plan == 'SCAN' or plan.startswith('SEARCH INDEX '))
                and limit != 0 and orders
                and not s.get('subqueryCap')
                and (s['where'] is None or not self.adv_volatile(s['where']))
                and not any(self.adv_volatile(x) for x in exprs)):
            ordered = self.ordered_access(schema, e, orders, exprs, order_coll, access, mixed)
            if ordered is None:
                mixed[0] = False
            if ordered is not None:
                reverse = orders[0][2] == -1
                access = ordered
                plan = access[0] + ' + ORDER O1 ' + ('DESC' if reverse else 'ASC') + (' MIXED ROWID' if mixed[0] else '')
                orders = []
                by_rowid = False
        mixed = mixed[0]
        # A lone min() or max() of the rowid is in the first row that passes the WHERE, read from that end (the
        # min/max optimization of SQLite's select.c).
        first_only = False
        if (schema is not None and 'virtual' not in schema and by_rowid and len(aggs) == 1
                and aggs[0][1] in ('min', 'max')):
            col = e.column(aggs[0][2][0])
            if col is not None and (col == schema['pk'] or col in _ROWID_NAMES):
                first_only = True
                reverse = aggs[0][1] == 'max'
                plan += ' + ' + uc(aggs[0][1]) + ' ROWID'
        count_path = None if schema is None else self.count_access(schema, e, s['where'], aggs)
        if count_path is not None:
            plan = count_path[0]
        distinct_path = (self.distinct_access(schema, e, exprs, orders, order_coll, s['where'])
                         if schema is not None and not aggs and s['distinct'] else None)
        if distinct_path is not None:
            plan = distinct_path[0]
            orders = []
        cover = (self.o1_cover_index(schema, e, exprs, orders, s['where'], access)
                 if schema is not None and not aggs and count_path is None and distinct_path is None else None)
        if cover is not None:
            plan += ' + COVERING O1'
        top_n = (TopN(limit + offset, orders)
                 if orders and not aggs and not s['distinct'] and not s.get('subqueryCap')
                 and limit > 0 and limit <= 1024 and offset <= 1024 - limit else None)
        if explain:
            rows = [[0, 0, 0, _b(plan)]]
            if orders and not aggs:
                rows.append([1, 0, 0, b'USE TEMP SORT FOR ORDER BY' if top_n is None
                             else b'USE BOUNDED TOP-N SORT FOR ORDER BY'])
            return Result(['id', 'parent', 'notused', 'detail'], rows, plan=plan)
        out_coll = [e.collation_of(x) for x in exprs]
        if count_path is not None:
            source = []
        elif distinct_path is not None:
            source = self.ordered_distinct_rows(t, schema, distinct_path)
        elif mixed:
            source = self.o1_mixed_rows(t, schema, access, reverse, cover)
        elif cover is not None:
            source = self.o1_cover_rows(t, schema, cover, access, reverse)
        elif schema is None:
            source = [(0, {})]
        else:
            source = self.candidates(t, schema, e, s['where'], access, reverse)
        out = []
        seen = set()
        n = 0
        sub_bytes = 0
        result_bytes = 0
        distinct_bytes = 0
        at, acc = self.aggregate_layout(aggs)
        if count_path is not None:
            previous = None
            for key, _ in t.range(count_path[1], count_path[2]):
                if len(count_path) > 3:
                    # Namespace and index ID precede colon-framed components.
                    parts = key.split(b':')
                    component = _at(parts, 3 + count_path[3])
                    if component is None or component == b'':
                        raise SqlError('Invalid O1 index key')
                    if component == b'10' or component == previous:
                        continue
                    previous = component
                acc[at[0]] += 1
        pred = None if s['where'] is None else e.compile(s['where'])
        project = [] if aggs else [e.compile(x) for x in exprs]
        for _, r in source:
            if pred is not None and SemanticProfile.truth(pred(r)) != 1:
                continue
            if aggs:
                for i, call in enumerate(aggs):
                    # adv_step returns the updated byte counter (PHP by-reference int).
                    distinct_bytes = self.adv_step(acc, at[i], call, r, e, distinct_bytes)
                if distinct_bytes > 33554432:
                    raise SqlError('SELECT result memory budget')
                if first_only:
                    break
                continue
            if limit == 0:
                break
            row = []
            row_bytes = 256
            for f in project:
                v = f(r)
                row_bytes += self.materialized_value_bytes(v)
                if row_bytes > 33554432:
                    raise SqlError('SELECT result memory budget')
                row.append(v)
            if s['distinct'] and distinct_path is None:
                key = self.distinct_key(row, out_coll)
                if key in seen:
                    continue
                result_bytes += len(key) + 128
                if result_bytes > 33554432:
                    raise SqlError('SELECT result memory budget')
                seen.add(key)
            if not orders:
                n += 1
                if n - 1 < offset:
                    continue
            keys = []
            for k, (kind, x, dir) in enumerate(orders):
                v = SemanticProfile.fold(row[x] if kind == 'index' else e.value(x, r), order_coll[k])
                row_bytes += self.materialized_value_bytes(v)
                if row_bytes > 33554432:
                    raise SqlError('SELECT result memory budget')
                keys.append(v)
            if top_n is not None:
                top_n.add(row, keys, row_bytes)
                continue
            result_bytes += row_bytes
            if result_bytes > 33554432:
                raise SqlError('SELECT result memory budget')
            if s.get('subqueryCap'):
                if len(out) >= 10000:
                    raise SqlError('Subquery materialization limit')
                sub_bytes += len(Values.encode_row(row)) + len(Values.encode_row(keys)) + 256
                if sub_bytes > 8388608:
                    raise SqlError('Subquery materialization limit')
            out.append([row, keys])
            if not orders and limit >= 0 and len(out) >= limit:
                break
        if aggs:
            vals = [self.adv_final(call[1], acc, at[i]) for i, call in enumerate(aggs)]
            row = [e.value(self.fill_aggregates(x, vals)) for x in exprs]
            out = [] if offset or limit == 0 else [[row, []]]
        elif top_n is not None:
            out = top_n.sorted()[offset:offset + limit]
        elif orders:
            def compare(a, b):
                for i, o in enumerate(orders):
                    c = Values.compare(a[1][i], b[1][i])
                    if c != 0:
                        return c * o[2]
                return 0

            out.sort(key=functools.cmp_to_key(compare))
            out = out[offset:] if limit < 0 else out[offset:offset + limit]
        # Declared types for direct projections come from the same snapshot as rows.
        types = {}
        # As written, sizes included: a view reports the declared types of its columns.
        for c in (schema or {}).get('cols') or []:
            types[c['name']] = _first(c.get('typeText'), c['type'])

        def declare(x):
            if x[0] not in ('col', 'qualified'):
                return None
            name = x[1 if x[0] == 'col' else 2]
            if name in types and types[name] is not None:
                return types[name]
            return 'INTEGER' if name in _ROWID_NAMES else None

        return Result(
            columns,
            [o[0] for o in out],
            plan=plan,
            declared_types=[declare(x) for x in exprs],
            collations=out_coll,
            collated=[e.decides_collation(x) for x in exprs],
            affinities=[e.expr_affinity(x) for x in exprs],
        )
