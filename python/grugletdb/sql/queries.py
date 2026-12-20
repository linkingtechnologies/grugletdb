"""Original GrugletDB query composition (port of src/Sql/Queries.php): derived tables, table-valued functions,
common table expressions (also recursive ones), compound SELECTs and uncorrelated and correlated subqueries.

Derived tables, CTEs and catalog tables are materialised as in-memory "virtual" tables for the duration of the
statement. An uncorrelated subquery is evaluated once. A correlated one becomes a
['csub', kind, query, refs, left, negated, affinity, owner] node: its outer column references are replaced by
["\\0outer", owner, n] placeholders, and Evaluator calls back into the subquery hook once per distinct tuple of
outer values.
"""
import functools

from . import sqldate
from . import values as Values
from .evaluator import Evaluator
from .result import Result
from .strs import b as _b, lc, uc
from .values import SqlError

_BYTES_LOWER = bytes((c + 32) if 65 <= c <= 90 else c for c in range(256))


def _at(lst, i, default=None):
    """PHP $a[$i] ?? $default for a list."""
    if isinstance(lst, dict):
        v = lst.get(i)
    else:
        v = lst[i] if 0 <= i < len(lst) else None
    return default if v is None else v


def _is_int(v):
    return isinstance(v, int) and not isinstance(v, bool)


class Queries:
    correlation_seq = 0
    subquery_cache = {}

    def _init_queries(self):
        self.correlation_seq = 0
        self.subquery_cache = {}

    # $affinities and $collations are those of the output columns of the query: a column of a derived table or
    # CTE keeps the affinity and collating sequence of the expression behind it.
    def register_virtual(self, name, columns, rows, types, bytes_, affinities=None, collations=None):
        affinities = affinities or []
        collations = collations or []
        cols = []
        for i, column in enumerate(columns):
            type_ = _at(types, i)
            aff = _at(affinities, i)
            if aff is None:
                aff = None if type_ is None else Values.affinity(type_)
            cols.append({
                'name': lc(column),
                'label': column,
                'type': '' if type_ is None else type_,
                'aff': aff,
                'collate': _at(collations, i)
            })
        encoded = []
        for row in rows:
            raw = Values.encode_row(row)
            encoded.append(raw)
            bytes_[0] += len(raw) + 128
            if bytes_[0] > 33554432 or len(encoded) > 100000:
                raise SqlError('Materialization limit')
        self.virtual[name] = {
            'id': '',
            'table': name,
            'pk': None,
            'cols': cols,
            'indexes': [],
            'virtual': encoded
        }

    def register_result(self, name, r, columns=None):
        if columns is None:
            columns = r.columns
        if len(columns) != len(r.columns):
            raise SqlError('Column list does not match the query: ' + name)
        if len({lc(c) for c in columns}) != len(columns):
            raise SqlError('Duplicate column name in: ' + name)
        bytes_ = [0]
        self.register_virtual(name, columns, r.rows, r.declared_types, bytes_, r.affinities, r.collations)

    def run_select(self, t, s, p, hint=None):
        if s.get('with'):
            return self.with_select(t, s, p)
        outer = dict(self.virtual)
        try:
            if s['compound']:
                return self.compound_select(t, s, p)
            s = self.materialize_sources(t, s, p)
            s = self.resolve_subqueries(t, s, p)
            if (
                s['joins']
                or s['group']
                or s['having'] is not None
                or (s['source'] is not None and s['source']['alias'] != s['table'])
                or any(c[0][0] == 'qstar' for c in s['cols'])
                or self.mixed_aggregate(s)
            ):
                return self.advanced_select(t, s, p)
            schema = None if s['table'] is None else self.schema(t, s['table'])
            e = self.evaluator(p, schema, s['table'])
            if s['where'] is not None:
                e.validate(s['where'])
            return self.select(t, s, p, schema, e)
        finally:
            self.virtual = outer

    # An aggregate query that also reads a bare column; the advanced executor gives it SQLite's meaning.
    def mixed_aggregate(self, s):
        aggregate = False
        bare = False
        for c in s['cols']:
            x = c[0]
            if x[0] == 'star':
                continue
            aggs = []
            y = self.extract_aggregates(x, aggs)
            if aggs:
                aggregate = True
                bare = bare or not self.is_constant(self.fill_aggregates(y, [None] * len(aggs)))
            else:
                bare = bare or not self.is_constant(x)
        return aggregate and bare

    def materialize_sources(self, t, s, p):
        def fix(src):
            src = dict(src)
            table = src['table']
            if src.get('query') is not None:
                self.register_result(table, self.run_select(t, src['query'], p))
                del src['query']
            elif src.get('call') is not None:
                name, args = src['call']
                self.register_result(table, self.table_function(t, name, args, p))
                del src['call']
            elif (
                table.startswith('pragma_') and table not in self.virtual
                and t.get(self.schema_key(table)) is None
            ):
                self.register_result(table, self.table_function(t, table, [], p))
            elif self.is_sequence_table(table) and table not in self.virtual:
                self.register_result(table, self.sequence_result(t))
            elif (
                table in ('sqlite_master', 'sqlite_schema', 'sqlite_temp_master', 'sqlite_temp_schema')
                and table not in self.virtual
            ):
                self.register_result(table, self.catalog_result(t, table))
            return src

        s = dict(s)
        if s['source'] is not None:
            s['source'] = fix(s['source'])
            s['table'] = s['source']['table']
        s['joins'] = [fix(j) for j in s['joins']]
        return s

    # True when the query reads table $name in any FROM clause, however deeply nested.
    def reads_table(self, x, name):
        if isinstance(x, dict):
            if 'table' in x and 'alias' in x and x['table'] == name:
                return True
            children = x.values()
        else:
            children = x
        for child in children:
            if isinstance(child, (list, dict)) and self.reads_table(child, name):
                return True
        return False

    # Each common table expression is materialised once, in order; later ones may read earlier ones. A table that
    # reads itself is evaluated recursively. Names shadow stored tables for the duration of the query.
    def with_select(self, t, s, p):
        outer = dict(self.virtual)
        try:
            self.materialize_with(t, s, p, self.recursion_hint(s, p))
            s = dict(s)
            s['with'] = []
            return self.run_select(t, s, p)
        finally:
            self.virtual = outer

    # Register each CTE of $s as a virtual table. The caller restores self.virtual.
    def materialize_with(self, t, s, p, hint):
        defined = {}
        bytes_ = [0]
        for name, columns, query in s['with']:
            if name in defined:
                raise SqlError('Duplicate WITH table name: ' + name)
            defined[name] = True
            reads = self.reads_table(query, name)
            if reads and not self.referenced_after(s, name):
                # A recursive table nothing reads is never evaluated.
                self.register_virtual(name, columns if columns is not None else [], [], [], bytes_)
                continue
            r = (self.recursive_table(t, name, columns, query, p, hint, bytes_) if reads
                 else self.run_select(t, query, p))
            if columns is None:
                columns = r.columns
            if len(columns) != len(r.columns):
                raise SqlError('WITH column list does not match the query: ' + name)
            if len({lc(c) for c in columns}) != len(columns):
                raise SqlError('Duplicate column name in WITH table: ' + name)
            self.register_virtual(
                name,
                columns,
                r.rows,
                [] if reads else r.declared_types,
                bytes_,
                [] if reads else r.affinities,
                [] if reads else r.collations
            )

    # True when the query body, or a CTE defined after $name, reads it.
    def referenced_after(self, s, name):
        after = False
        for entry in s['with']:
            other, query = entry[0], entry[2]
            if other == name:
                after = True
                continue
            if after and self.reads_table(query, name):
                return True
        return self.reads_table({**s, 'with': []}, name)

    # An outer "SELECT ... FROM cte LIMIT n" needs at most n + offset rows of a recursive table.
    def recursion_hint(self, s, p):
        if (
            s['limit'] is None
            or s['where'] is not None
            or s['order']
            or s['group']
            or s['joins']
            or s['compound']
            or s['distinct']
            or s['having'] is not None
        ):
            return None
        for c in s['cols']:
            if self.adv_is_agg(c[0]):
                return None
        const = Evaluator(p)
        try:
            const.validate(s['limit'])
            limit = Values.integer_key(const.value(s['limit']))
            offset = 0
            if s['offset'] is not None:
                const.validate(s['offset'])
                offset = max(0, Values.integer_key(const.value(s['offset'])))
        except SqlError:
            return None
        return None if limit < 0 else limit + offset

    # initial-select UNION [ALL] recursive-select: the recursive select reads the rows added by the previous
    # round. The queue is first in, first out unless the query has an ORDER BY.
    def recursive_table(self, t, name, columns, query, p, hint, bytes_):
        if not query['compound']:
            raise SqlError('Circular reference: ' + name)
        branches = [[True, {**query, 'compound': [], 'order': [], 'limit': None, 'offset': None}, 'union']]
        for entry in query['compound']:
            if len(entry) > 3:
                raise SqlError('CORRESPONDING is not allowed in a recursive query')
            branches.append(entry)
        initial = []
        recursive = []
        distinct = False
        for i, (all_, branch, op) in enumerate(branches):
            if self.reads_table(branch, name):
                if i == 0:
                    raise SqlError('Circular reference: ' + name)
                if op != 'union':
                    raise SqlError('Recursive table ' + name + ' must use UNION or UNION ALL')
                recursive.append(branch)
                distinct = distinct or not all_
            elif recursive:
                raise SqlError('Recursive SELECT must follow the initial SELECTs: ' + name)
            else:
                initial.append([all_, branch, op])
        if not recursive:
            raise SqlError('Circular reference: ' + name)
        head = initial.pop(0)[1]
        init = self.run_select(t, {**head, 'compound': initial}, p)
        names = [lc(c) for c in (columns if columns is not None else init.columns)]
        const = Evaluator(p)
        bounds = {'limit': -1, 'offset': 0}
        for k in ('limit', 'offset'):
            if query[k] is not None:
                const.validate(query[k])
                bounds[k] = Values.integer_key(const.value(query[k]))
        limit = bounds['limit']
        offset = max(0, bounds['offset'])
        order = []
        for x, dir_ in query['order']:
            i = None
            if x[0] == 'literal' and x[1] == 'int':
                i = Values.literal('int', _b(x[2])) - 1
            elif x[0] == 'col':
                if x[1] in names:
                    i = names.index(x[1])
            if not _is_int(i) or i < 0 or i >= len(names):
                raise SqlError('ORDER BY of a recursive table must name an output column or position')
            order.append([i, dir_])
        seen = {}
        queue = []

        def push(row):
            if distinct:
                key = self.distinct_key(row)
                if key in seen:
                    return
                seen[key] = True
            queue.append(row)

        for row in init.rows:
            push(row)
        out = []
        emitted = 0
        need = limit + offset if limit >= 0 else None
        if hint is not None:
            need = hint if need is None else min(need, hint)

        def cmp(a, b):
            for i, dir_ in order:
                c = Values.compare(a[i], b[i])
                if c != 0:
                    return c * dir_
            return 0

        while queue and (need is None or emitted < need):
            if order:
                best = 0
                for i, row in enumerate(queue):
                    if cmp(row, queue[best]) < 0:
                        best = i
                batch = [queue.pop(best)]
            else:
                batch = list(queue)
                del queue[:]
            for row in batch:
                out.append(row)
                emitted += 1
                if emitted > 100000:
                    raise SqlError('Recursive table row limit: ' + name)
            self.register_virtual(name, names, batch, [], bytes_)
            for branch in recursive:
                for row in self.run_select(t, branch, p).rows:
                    push(row)
        out = out[offset:] if limit < 0 else out[offset:offset + limit]
        return Result(names, out, plan='RECURSIVE CTE')

    # The columns two operands of CORRESPONDING share by name (or the BY list); each side is cut down to them,
    # in the order of the left operand (of the BY list when there is one).
    @staticmethod
    def corresponding_columns(left, right, by):
        def lower(names):
            return [_b(n).translate(_BYTES_LOWER) for n in names]
        l_, r_ = lower(left), lower(right)
        names = lower(by) if by else [n for n in dict.fromkeys(l_) if n in r_]
        if not names:
            raise SqlError('CORRESPONDING operands have no column in common')
        li, ri = [], []
        for n in names:
            if n not in l_ or n not in r_ or l_.count(n) > 1 or r_.count(n) > 1:
                raise SqlError('CORRESPONDING column is missing or ambiguous: ' + n.decode('utf-8', 'surrogateescape'))
            li.append(l_.index(n))
            ri.append(r_.index(n))
        return li, ri

    # UNION, UNION ALL, INTERSECT and EXCEPT have equal precedence and combine from left to right.
    def compound_select(self, t, s, p):
        first = {**s, 'compound': [], 'order': [], 'limit': None, 'offset': None}
        r = self.run_select(t, first, p)
        columns = r.columns
        types = list(r.declared_types)
        colls = list(r.collations)
        collated = list(r.collated)
        affinities = r.affinities
        rows = r.rows
        for entry in s['compound']:
            all_, query, op = entry[:3]
            r = self.run_select(t, query, p)
            if len(entry) > 3:
                li, ri = self.corresponding_columns(columns, r.columns, entry[3])

                def pick(lst, at):
                    return [_at(lst, i) for i in at]
                rows = [pick(row, li) for row in rows]
                columns, types, colls, collated, affinities = (pick(x, li) for x in (columns, types, colls, collated, affinities))
                r = Result(pick(r.columns, ri), [pick(row, ri) for row in r.rows], declared_types=pick(r.declared_types, ri),
                           collations=pick(r.collations, ri), affinities=pick(r.affinities, ri),
                           collated=pick(r.collated, ri))
            if len(r.columns) != len(columns):
                raise SqlError('SELECTs to the left and right of ' + uc(op)
                               + ' do not have the same number of result columns')
            for i, type_ in enumerate(types):
                if type_ != (r.declared_types[i] if i < len(r.declared_types) else None):
                    types[i] = None
            # The collation of a compound column comes from the leftmost branch that has one.
            for i in range(len(columns)):
                if not _at(collated, i, False) and _at(r.collated, i, False):
                    while len(colls) <= i:
                        colls.append(None)
                    while len(collated) <= i:
                        collated.append(False)
                    colls[i] = _at(r.collations, i)
                    collated[i] = True
            if op == 'union':
                # SQLite keeps the last of several equal rows of a UNION (1 UNION 1.0 gives 1.0); when it merges
                # two ordered sides instead, each side keeps its first row and the right one wins a tie.
                if not all_ and s['order']:
                    rows = self.distinct_rows(rows, colls)
                    r = Result(r.columns, self.distinct_rows(r.rows, colls))
                rows = rows + r.rows
                if not all_:
                    rows = self.distinct_rows(rows, colls, True)
            else:
                right = {}
                for row in r.rows:
                    right[self.distinct_key(row, colls)] = True
                kept = {}
                for row in rows:
                    key = self.distinct_key(row, colls)
                    # Like UNION: the last of several equal rows survives, unless an ORDER BY merges sorted sides.
                    if key in kept and s['order']:
                        continue
                    if (key in right) == (op == 'intersect'):
                        kept[key] = row
                rows = list(kept.values())
            # Without ORDER BY the rows come back in the order of SQLite's temporary index.
            if not all_ and not s['order']:
                rows = self.sort_rows(rows, colls)
            if len(rows) > 100000:
                raise SqlError('Compound SELECT result limit')
        orders = []
        for x, dir_ in s['order']:
            i = None
            coll = None
            if x[0] == 'collate':
                coll = Values.collation(x[2])
                x = x[1]
            if x[0] == 'literal' and x[1] == 'int':
                i = Values.literal('int', _b(x[2])) - 1
            elif x[0] == 'col':
                lowered = [lc(c) for c in columns]
                if x[1] in lowered:
                    i = lowered.index(x[1])
            if not _is_int(i) or i < 0 or i >= len(columns):
                raise SqlError('ORDER BY term does not match any column in the result set')
            orders.append([i, dir_, coll if coll is not None else _at(colls, i)])
        if orders:
            def order_cmp(a, b):
                for i, dir_, coll in orders:
                    c = Values.compare_with(a[i], b[i], coll)
                    if c != 0:
                        return c * dir_
                return 0

            rows = sorted(rows, key=functools.cmp_to_key(order_cmp))
        const = Evaluator(p)
        bounds = {'limit': -1, 'offset': 0}
        for name in ('limit', 'offset'):
            if s[name] is not None:
                const.validate(s[name])
                bounds[name] = Values.integer_key(const.value(s[name]))
        limit = bounds['limit']
        offset = max(0, bounds['offset'])
        return Result(
            columns,
            rows[offset:] if limit < 0 else rows[offset:offset + limit],
            plan='COMPOUND SELECT',
            declared_types=types,
            collations=colls,
            affinities=affinities,
            collated=collated
        )

    def sort_rows(self, rows, colls):
        def cmp(a, b):
            for i, v in enumerate(a):
                c = Values.compare_with(v, b[i], _at(colls, i))
                if c != 0:
                    return c
            return 0

        return sorted(rows, key=functools.cmp_to_key(cmp))

    def distinct_rows(self, rows, colls=None, last_wins=False):
        colls = colls or []
        unique = {}
        for row in rows:
            key = self.distinct_key(row, colls)
            if last_wins:
                unique[key] = row
            else:
                unique.setdefault(key, row)
        return list(unique.values())

    # ---- subqueries -------------------------------------------------------------------------

    def resolve_subqueries(self, t, s, p):
        def walk(x):
            return self.resolve_expr(t, x, p)

        s = dict(s)
        s['cols'] = [[walk(c[0])] + list(c[1:]) for c in s['cols']]
        for k in ('where', 'having', 'limit', 'offset'):
            if s[k] is not None:
                s[k] = walk(s[k])
        s['group'] = [walk(x) for x in s['group']]
        s['order'] = [[walk(o[0])] + list(o[1:]) for o in s['order']]
        s['joins'] = [{**j, 'on': walk(j['on'])} if j['on'] is not None else j for j in s['joins']]
        return s

    # Subqueries of one expression of a statement that is about to run.
    def resolve_expr(self, t, x, p):
        if x[0] not in ('subquery', 'inquery'):
            return self.adv_children(x, lambda y: self.resolve_expr(t, y, p))
        q, refs, owner = self.correlate_sub(t, x[2], p, {})
        left = self.resolve_expr(t, x[1], p) if x[0] == 'inquery' else None
        if refs:
            return self.correlated_node(t, x, q, refs, left, owner)
        return self.materialize_subquery(t, x, q, left, p)

    def correlated_node(self, t, x, q, refs, left, owner):
        kind = 'in' if x[0] == 'inquery' else x[1]
        node = ['csub', kind, q, refs, left, x[3] if kind == 'in' else False, self.subquery_affinity(q, t), owner]
        if len(x) > 4:
            node.append(x[4])
        return node

    # The affinity of the first column of a subquery: a CAST or a plain column of one of its tables.
    def subquery_affinity(self, q, t=None):
        expr = q['cols'][0][0] if q['cols'] else None
        if expr is None:
            return None
        k = expr[0]
        if k == 'cast':
            return Values.affinity(expr[2])
        if k == 'resolved':
            return expr[2]
        if k in ('col', 'qualified'):
            return None if t is None else self.source_column_affinity(t, q, expr)
        return None

    def source_column_affinity(self, t, q, expr):
        sources = []
        if q['table'] is not None:
            alias = q['source'].get('alias') if q['source'] is not None else None
            sources.append([q['table'] if alias is None else alias, q['table']])
        for j in q['joins']:
            sources.append([j['alias'], j['table']])
        name = expr[1] if expr[0] == 'col' else expr[2]
        for alias, table in sources:
            if expr[0] == 'qualified' and expr[1] != alias:
                continue
            try:
                schema = self.schema(t, table)
            except SqlError:
                continue
            for c in schema['cols']:
                if c['name'] == name:
                    return c.get('aff')
        return None

    # A subquery without outer references runs once, on the same snapshot.
    def materialize_subquery(self, t, x, q, left, p):
        kind = 'in' if x[0] == 'inquery' else x[1]
        q = dict(q)
        q['subqueryCap'] = True
        if kind != 'in':
            e = Evaluator(p)
            limit = -1
            if q['limit'] is not None:
                e.validate(q['limit'])
                limit = Values.integer_key(e.value(q['limit']))
            if not q['compound'] or q['limit'] is None:
                q['limit'] = ['lit', 0 if limit == 0 else 1]
        r = self.run_select(t, q, p)
        if kind == 'exists':
            return ['lit', int(r.rows != [])]
        if len(r.columns) != 1:
            raise SqlError('Subquery must return one column')
        type_ = _at(r.declared_types, 0)
        aff = self.subquery_affinity(q)
        if aff is None:
            aff = None if type_ is None else Values.affinity(type_)
        if kind == 'scalar':
            return ['resolved', r.rows[0][0] if r.rows and r.rows[0] else None, aff]
        self.correlation_seq += 1
        node = [
            'inselect',
            left,
            [['resolved', row[0], aff] for row in r.rows],
            x[3],
            _at(r.collations, 0),
            self.correlation_seq  # names the list, so that the evaluator can keep a hash of it
        ]
        if len(x) > 4:
            node.append(x[4])
        return node

    def outer_ref(self, x, R):
        key = repr(x)
        if key not in R['index']:
            R['index'][key] = len(R['list'])
            R['list'].append(x)
        return ["\0outer", R['owner'], R['index'][key]]

    # Analyse a subquery found in an expression: [query with outer references replaced by placeholders, outer
    # column references, owner id].
    def correlate_sub(self, t, q, p, ctes):
        self.correlation_seq += 1
        R = {'owner': self.correlation_seq, 'list': [], 'index': {}}
        q = self.correlate_inline(t, q, p, ctes, R)
        return [q, R['list'], R['owner']]

    def correlate_inline(self, t, q, p, ctes, R):
        ctes = dict(ctes)
        q = dict(q)
        with_ = list(q.get('with') or [])
        for i, (name, columns, cq) in enumerate(list(with_)):
            inner = dict(ctes)
            inner.setdefault(name, [])
            ctes[name] = self.scope_columns(t, columns, cq, inner)
            with_[i] = [name, columns, self.correlate_inline(t, cq, p, ctes, R)]
        if with_:
            q['with'] = with_
        q = self.correlate_level(t, q, p, ctes, R)
        q['compound'] = [[e[0], self.correlate_level(t, e[1], p, ctes, R), e[2]] + e[3:] for e in q['compound']]
        return q

    def correlate_level(self, t, q, p, ctes, R):
        scope = self.level_scope(t, q, ctes)

        def w(x):
            return self.correlate_expr(t, x, p, scope, ctes, R)

        q = dict(q)
        q['cols'] = [[w(c[0])] + list(c[1:]) for c in q['cols']]
        for k in ('where', 'having', 'limit', 'offset'):
            if q[k] is not None:
                q[k] = w(q[k])
        q['group'] = [w(x) for x in q['group']]
        q['order'] = [[w(o[0])] + list(o[1:]) for o in q['order']]
        q['joins'] = [{**j, 'on': w(j['on'])} if j['on'] is not None else dict(j) for j in q['joins']]
        # Derived tables run inline with the query; what they cannot resolve comes from outside it.
        if q['source'] is not None and q['source'].get('query') is not None:
            q['source'] = {**q['source'], 'query': self.correlate_inline(t, q['source']['query'], p, ctes, R)}
        for j in q['joins']:
            if j.get('query') is not None:
                j['query'] = self.correlate_inline(t, j['query'], p, ctes, R)
        return q

    def correlate_expr(self, t, x, p, scope, ctes, R):
        if x[0] == 'col' or x[0] == 'qualified':
            if x[0] == 'col':
                known = x[1] in scope['bare']
            else:
                known = (x[1] + '.' + x[2]) in scope['qual']
            return x if known else self.outer_ref(x, R)
        if x[0] not in ('subquery', 'inquery'):
            return self.adv_children(x, lambda y: self.correlate_expr(t, y, p, scope, ctes, R))
        q, refs, owner = self.correlate_sub(t, x[2], p, ctes)
        left = self.correlate_expr(t, x[1], p, scope, ctes, R) if x[0] == 'inquery' else None
        if refs:
            refs = [self.correlate_expr(t, ref, p, scope, ctes, R) for ref in refs]
            return self.correlated_node(t, x, q, refs, left, owner)
        # Outside any WITH of the enclosing query an uncorrelated subquery is evaluated now, once.
        if not ctes:
            return self.materialize_subquery(t, x, q, left, p)
        return (['inquery', left, q, x[3]] + ([x[4]] if len(x) > 4 else [])) if x[0] == 'inquery' \
            else ['subquery', x[1], q]

    # The columns a SELECT level can see: bare names, alias.name pairs and select-list aliases.
    def level_scope(self, t, q, ctes):
        bare = {}
        qual = {}
        sources = [] if q['source'] is None else [q['source']] + list(q['joins'])
        for src in sources:
            columns, rowid = self.source_columns(t, src, ctes)
            for c in (list(columns) + ['rowid', '_rowid_', 'oid']) if rowid else columns:
                bare[c] = True
                qual[src['alias'] + '.' + c] = True
        for c in q['cols']:
            if c[1] is not None:
                bare[c[1]] = True
        return {'bare': bare, 'qual': qual}

    # [column names, has rowid] of one FROM item.
    def source_columns(self, t, src, ctes):
        if src['table'] in ctes and src.get('query') is None:
            return [ctes[src['table']], False]
        if src.get('query') is not None:
            return [self.query_columns(t, src['query'], ctes), False]
        if src.get('call') is not None:
            return [self.table_function_columns(src['call'][0]), False]
        try:
            schema = self.schema(t, src['table'])
        except SqlError:
            return [[], False]
        return [[c['name'] for c in schema['cols']], schema.get('virtual') is None]

    # Lower case column names of a common table expression, for the lookups.
    def scope_columns(self, t, columns, q, ctes):
        return self.query_columns(t, q, ctes) if columns is None else [lc(c) for c in columns]

    def query_columns(self, t, q, ctes):
        ctes = dict(ctes)
        for name, columns, cq in q.get('with') or []:
            inner = dict(ctes)
            inner.setdefault(name, [])
            ctes[name] = self.scope_columns(t, columns, cq, inner)
        names = []
        sources = [] if q['source'] is None else [q['source']] + list(q['joins'])
        for c in q['cols']:
            x, alias = c[0], c[1]
            if x[0] == 'star' or x[0] == 'qstar':
                for src in sources:
                    if x[0] == 'qstar' and x[1] != src['alias']:
                        continue
                    names.extend(self.source_columns(t, src, ctes)[0])
            elif alias is not None:
                names.append(alias)
            elif x[0] == 'col':
                names.append(x[1])
            elif x[0] == 'qualified':
                names.append(x[2])
        return names

    def substitute(self, x, owner, values, affinities, collations):
        if isinstance(x, list) and x and x[0] == "\0outer" and x[1] == owner:
            node = ['resolved', values[x[2]], affinities[x[2]]]
            if _at(collations, x[2]) is not None:
                node.append(collations[x[2]])
            return node
        if isinstance(x, dict):
            return {k: self.substitute(v, owner, values, affinities, collations) if isinstance(v, (list, dict)) else v
                    for k, v in x.items()}
        return [self.substitute(v, owner, values, affinities, collations) if isinstance(v, (list, dict)) else v
                for v in x]

    # Statement-scoped hooks: correlated subqueries and the connection state functions.
    def with_hooks(self, t, p, work, cache=True):
        previous = [Evaluator.subquery, Evaluator.context, sqldate.now, self.subquery_cache]
        self.subquery_cache = {}
        sqldate.now = None

        def context(name):
            if name == 'last_insert_rowid':
                return self.last_id
            if name == 'changes':
                return self._changes
            return self.total_changes

        def subquery(node, values, affinities, collations):
            key = str(node[7]).encode() + b'|' + Values.encode_row(values)
            if cache and key in self.subquery_cache:
                return self.subquery_cache[key]
            kind, q = node[1], node[2]
            q = self.substitute(q, node[7], values, affinities, collations)
            if kind != 'in' and q['limit'] is None and not q['compound']:
                q['limit'] = ['lit', 1]
            r = self.run_select(t, q, p)
            if kind == 'exists':
                out = ['exists', int(r.rows != []), None]
            else:
                if len(r.columns) != 1:
                    raise SqlError('Subquery must return one column')
                type_ = _at(r.declared_types, 0)
                # A column of the outer row has no declared type here, but it keeps its affinity.
                aff = _at(r.affinities, 0) if type_ is None else Values.affinity(type_)
                if kind == 'scalar':
                    out = ['scalar', r.rows[0][0] if r.rows and r.rows[0] else None,
                           node[6] if len(node) > 6 and node[6] is not None else aff]
                else:
                    out = ['in', [row[0] for row in r.rows], aff, _at(r.collations, 0)]
            if not cache:
                return out
            if len(self.subquery_cache) >= 20000:
                self.subquery_cache = {}
            self.subquery_cache[key] = out
            return out

        Evaluator.context = context
        Evaluator.subquery = subquery
        try:
            return work()
        finally:
            Evaluator.subquery, Evaluator.context, sqldate.now, self.subquery_cache = previous

