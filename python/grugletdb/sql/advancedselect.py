"""Original relational execution (port of src/Sql/AdvancedSelect.php). AST is resolved to fully qualified
internal column keys before evaluation, so duplicate column names cannot shadow."""
import functools

from . import values as Values
from .evaluator import Evaluator
from .result import Result
from .strs import b as _b
from .parser import ascii_lower
from .topn import TopN
from .values import Blob, SqlError

INT_MIN = -(1 << 63)
INT_MAX = (1 << 63) - 1


def _union(a, b):
    """PHP `$a + $b`: keys of a win, new keys of b follow."""
    out = dict(a)
    for k, v in b.items():
        if k not in out:
            out[k] = v
    return out


def _php_add(a, b):
    """PHP `+` on int/float: an int overflow gives a float."""
    if isinstance(a, int) and isinstance(b, int):
        r = a + b
        return r if INT_MIN <= r <= INT_MAX else float(a) + float(b)
    return float(a) + float(b)


def _identical(a, b):
    """PHP `===` on SQL values: objects (BLOBs) by identity, int and float never identical."""
    if isinstance(a, Blob) or isinstance(b, Blob):
        return a is b
    return type(a) is type(b) and a == b


def _coalesce(*xs):
    for x in xs:
        if x is not None:
            return x
    return None


class AdvancedSelect:
    # Estimated memory of the joined tables of one statement.
    JOIN_BYTES = 50331648

    def adv_children(self, x, f):
        x = list(x)
        k = x[0]
        if k == 'case':
            if x[1] is not None:
                x[1] = f(x[1])
            x[2] = [[f(arm[0]), f(arm[1])] for arm in x[2]]
            if x[3] is not None:
                x[3] = f(x[3])
        elif k == 'unary':
            x[2] = f(x[2])
        elif k == 'cast':
            x[1] = f(x[1])
        elif k == 'binary':
            x[2] = f(x[2])
            x[3] = f(x[3])
        elif k in ('in', 'inselect'):
            x[1] = f(x[1])
            x[2] = [f(y) for y in x[2]]
        elif k == 'between':
            for i in (1, 2, 3):
                x[i] = f(x[i])
        elif k == 'call':
            x[2] = [f(y) for y in x[2]]
        elif k == 'collate':
            x[1] = f(x[1])
        elif k == 'escape':
            for i in (2, 3, 4):
                x[i] = f(x[i])
        elif k == 'csub':
            x[3] = [f(y) for y in x[3]]
            if x[4] is not None:
                x[4] = f(x[4])
        return x

    # Columns of a table joined with USING or NATURAL that stand for the same column of the left side: a bare
    # name no longer reaches them, and * lists them once.
    adv_hidden = {}
    # The USING / NATURAL columns of a RIGHT or FULL join, which are COALESCE(left, right): a bare name and *
    # read them through this expression, keyed by the left column.
    adv_merged = {}

    def adv_resolve(self, x, scope, aliases=None, prefer_alias=False):
        if aliases is None:
            aliases = {}
        if x[0] == 'qualified':
            key = x[1] + '.' + x[2]
            if key not in scope:
                raise SqlError('Unknown column: ' + key)
            return ['col', key]
        if x[0] == 'col':
            n = x[1]
            if prefer_alias and aliases.get(n) is not None:
                return aliases[n]
            matches = [k for k in scope if k not in self.adv_hidden and k[k.find('.') + 1:] == n]
            if len(matches) > 1:
                raise SqlError('Ambiguous column: ' + n)
            if matches:
                return self.adv_resolve(self.adv_merged[matches[0]], scope) if matches[0] in self.adv_merged else ['col', matches[0]]
            if aliases.get(n) is not None:
                return aliases[n]
            raise SqlError('Unknown column: ' + n)
        return self.adv_children(x, lambda y: self.adv_resolve(y, scope, aliases, prefer_alias))

    def adv_is_agg(self, x):
        if Evaluator.is_aggregate(x):
            return True
        has = [False]

        def visit(y):
            has[0] = self.adv_is_agg(y) or has[0]
            return y

        self.adv_children(x, visit)
        return has[0]

    def adv_check(self, x, e, grouped, group):
        # Validate nested aggregate arguments independently and reject bare
        # ungrouped columns rather than silently implementing arbitrary rows.
        def walk(x):
            if Evaluator.is_aggregate(x):
                e.validate(x, True)
                return ['lit', None]
            # A column outside every aggregate and not grouped is a bare column: SQLite takes it from
            # one row of the group.
            return self.adv_children(x, walk)

        e.validate(walk(x))

    # Columns still read outside aggregate calls; a group keeps only these.
    def adv_columns(self, x, out):
        if x[0] == 'col':
            out[x[1]] = True

        def visit(y):
            self.adv_columns(y, out)
            return y

        self.adv_children(x, visit)

    # The accumulators of a group are slots of one flat list. The first slot of a call holds the row count
    # (count, sum, total, avg), the value so far (min, max) or the text so far (group_concat); sum, total and
    # avg keep their sum in the next one, and DISTINCT adds the values seen.
    @staticmethod
    def aggregate_layout(aggs):
        at = []
        initial = []
        for i, call in enumerate(aggs):
            at.append(len(initial))
            if call[1] == 'count':
                initial.append(0)
            elif call[1] in ('sum', 'total', 'avg'):
                initial.extend([0, 0])
            else:
                initial.append(None)
            if len(call) > 3 and call[3]:
                initial.append(None)
        return at, initial

    # Memory of a value beyond its slot.
    @staticmethod
    def heap_bytes(v):
        if isinstance(v, bytes):
            return 0 if v == b'' else 32 + len(v)
        return 80 + len(v.bytes) if isinstance(v, Blob) else 0

    # Folds one input row into the slots of one aggregate call; returns the updated byte estimate.
    def adv_step(self, state, at, call, row, e, bytes_):
        name = call[1]
        args = call[2]
        v = 1 if args[0][0] == 'star' else e.value(args[0], row)
        if v is None:
            return bytes_
        coll = None if args[0][0] == 'star' else e.collation_of(args[0])
        if len(call) > 3 and call[3]:
            seen = at + (2 if name in ('sum', 'total', 'avg') else 1)
            key = self.distinct_key([Values.fold(v, coll)])
            if state[seen] is not None and key in state[seen]:
                return bytes_
            bytes_ += len(key) + (448 if state[seen] is None else 128)
            if state[seen] is None:
                state[seen] = {}
            state[seen][key] = True
        if name == 'count':
            state[at] += 1
        elif name == 'group_concat':
            # As in SQLite, the separator belongs to the row it precedes, also after an empty first value,
            # and is NULL-safe.
            if state[at] is not None:
                if len(args) > 1 and args[1] is not None:
                    sep = Values.text(e.value(args[1], row))
                    if sep is None:
                        sep = b''
                else:
                    sep = b','
                state[at] += sep
                bytes_ += len(sep)
            else:
                state[at] = b''
            piece = Values.text(v)
            state[at] += piece
            bytes_ += len(piece)
            if len(state[at]) > 16777216:
                raise SqlError('SQL value byte limit')
        elif name == 'min' or name == 'max':
            if state[at] is None or Values.compare_with(v, state[at], coll) * (1 if name == 'min' else -1) < 0:
                bytes_ += self.heap_bytes(v) - self.heap_bytes(state[at])
                state[at] = v
        else:
            num = Values.number(v, True)
            # As in SQLite, a sum over a BLOB or over text that is not a number is REAL.
            if isinstance(v, Blob) or (isinstance(v, bytes) and Values.number(v) is None):
                num = float(num)
            nxt = _php_add(state[at + 1], num)
            if name == 'sum' and isinstance(state[at + 1], int) and isinstance(num, int) and isinstance(nxt, float):
                raise SqlError('Integer overflow in sum')
            state[at] += 1
            state[at + 1] = nxt
        return bytes_

    def adv_final(self, name, state, at):
        if name == 'sum':
            r = state[at + 1] if state[at] else None
        elif name == 'total':
            r = float(state[at + 1])
        elif name == 'avg':
            if state[at]:
                a = state[at + 1]
                n = state[at]
                if isinstance(a, int) and a % n == 0:
                    r = float(a // n)
                else:
                    r = float(a) / float(n)
            else:
                r = None
        else:
            r = state[at]
        return Values.normalize(r)

    def adv_row(self, row, alias):
        out = {}
        for k, v in row.items():
            out[alias + '.' + str(k)] = v
        return out

    def adv_scope(self, schema, alias):
        return self.adv_row(self.affinities(schema), alias)

    def adv_collations(self, schema, alias):
        return self.adv_row(self.collations(schema), alias)

    # Only simple, deterministic predicates are moved. In particular do not move
    # calls, subqueries, arithmetic that can raise, or outer-join filters.
    # Boolean subtrees move as a unit; never split OR into individual filters.
    def adv_movable(self, x):
        def atom(v):
            return v[0] in ('col', 'literal', 'lit', 'param')

        if x[0] == 'binary' and x[1] in ('AND', 'OR'):
            return self.adv_movable(x[2]) and self.adv_movable(x[3])
        if x[0] == 'unary' and x[1] == 'NOT':
            return self.adv_movable(x[2])
        if x[0] == 'binary' and x[1] in ('=', '==', '!=', '<>', '<', '<=', '>', '>=', 'IS', 'IS NOT'):
            return atom(x[2]) and atom(x[3])
        if x[0] == 'in':
            return atom(x[1]) and all(atom(v) for v in x[2])
        if x[0] == 'between':
            return atom(x[1]) and atom(x[2]) and atom(x[3])
        return False

    def adv_and(self, a, b):
        return b if a is None else ['binary', 'AND', a, b]

    # Translate a resolved single-table predicate to the local evaluator's keys.
    def adv_local(self, where, scope, alias):
        out = None
        for term in self.terms(where):
            cols = {}
            self.adv_columns(term, cols)
            if not cols or any(k not in scope for k in cols):
                continue

            def walk(x):
                if x[0] == 'col':
                    return ['col', x[1][len(alias) + 1:]]
                return self.adv_children(x, walk)

            out = self.adv_and(out, walk(term))
        return out

    # Greedy, bounded plan for comma joins only. Prefer a local equality on a
    # primary key, then a constrained source; once started prefer connected
    # equality edges over disconnected Cartesian products. Every moved term
    # remains in the final WHERE, and column resolution is never reordered.
    def adv_comma_plan(self, first, joins, schemas, where):
        remaining = {}
        for source in [first] + list(joins):
            remaining[source['alias']] = source
        terms = []
        for term in self.terms(where):
            cols = {}
            self.adv_columns(term, cols)
            if cols:
                terms.append([term, cols])
        scope = {}
        ordered = []
        while remaining:
            best = None
            best_score = -1
            for alias, source in remaining.items():
                schema = schemas[alias]
                right = self.adv_scope(schema, alias)
                available = _union(scope, right)
                score = 0
                for term, cols in terms:
                    # Nothing is joined yet: start from the side that holds the foreign key, so the other side is
                    # reached by primary-key point reads.
                    if (not scope and len(cols) == 2 and any(k in right for k in cols) and any(k not in right for k in cols)
                            and term[0] == 'binary' and term[1] in ('=', '==')
                            and term[2][0] == 'col' and term[3][0] == 'col'):
                        is_pk = {}
                        for k in cols:
                            a = k[:k.rindex('.')]
                            pk = schemas[a]['pk']
                            is_pk[k in right] = k == a + '.' + ('\0' if pk is None else str(pk))
                        if not is_pk[True] and is_pk[False]:
                            score += 5
                    if not any(k in right for k in cols) or any(k not in available for k in cols):
                        continue
                    local = all(k in right for k in cols)
                    if local:
                        score += 10
                        if term[0] == 'binary' and term[1] in ('=', '=='):
                            for operand in (term[2], term[3]):
                                pk = '' if schema['pk'] is None else str(schema['pk'])
                                if operand[0] == 'col' and operand[1] == alias + '.' + pk:
                                    score += 100
                    elif term[0] == 'binary' and term[1] in ('=', '=='):
                        score += 1000
                if score > best_score:
                    best = alias
                    best_score = score
            source = dict(remaining.pop(best))
            right = self.adv_scope(schemas[best], best)
            available = _union(scope, right)
            on = None
            for term, cols in terms:
                if any(k in right for k in cols) and all(k in available for k in cols):
                    on = self.adv_and(on, term)
            source['on'] = on
            source['kind'] = 'inner'
            ordered.append(source)
            scope = available
        return ordered[0], ordered[1:]

    def adv_source(self, t, first, schemas, joins, p, where, needed=None, comma_plan=False):
        needed = {} if needed is None else dict(needed)
        if first is None:
            yield {}
            return
        if comma_plan:
            first, joins = self.adv_comma_plan(first, joins, schemas, where)
        alias = first['alias']
        schema = schemas[alias]
        scope = self.adv_scope(schema, alias)
        # Only push AND terms whose resolved columns belong to the first
        # (preserved) source. Keep the complete WHERE as a residual predicate.
        local_where = None
        for term in self.terms(where):
            flags = {'valid': True, 'has_column': False}

            def walk(x):
                if x[0] == 'col':
                    flags['has_column'] = True
                    if x[1] not in scope:
                        flags['valid'] = False
                        return x
                    return ['col', x[1][len(alias) + 1:]]
                return self.adv_children(x, walk)

            local = walk(term)
            if flags['valid'] and flags['has_column']:
                local_where = local if local_where is None else ['binary', 'AND', local_where, local]
        local_eval = self.evaluator(p, schema, schema['table'])
        coll_scope = self.adv_collations(schema, alias)

        def first_rows():
            for _id, row in self.candidates(t, schema, local_eval, local_where):
                if comma_plan and local_where is not None and Values.truth(local_eval.value(local_where, row)) != 1:
                    continue
                yield self.adv_row(row, alias)

        rows = first_rows()
        plan = []
        for j in joins:
            right = j['alias']
            rs = schemas[right]
            ra = self.adv_scope(rs, right)
            previous = dict(scope)
            scope = _union(scope, ra)
            coll_scope = _union(coll_scope, self.adv_collations(rs, right))
            ev = Evaluator(p, dict(scope), None, False, dict(coll_scope))
            if j['on'] is None:
                on = None
            else:
                on = j['on'] if comma_plan else self.adv_resolve(j['on'], scope)
            if on is not None:
                ev.validate(on)
                self.adv_columns(on, needed)
            plan.append([rs, right, ra, previous, on, ev, j['kind'], dict(coll_scope)])
        # Built after all ON conditions are known: a joined table keeps only the columns the statement
        # reads, and all of them share one memory budget (used and wide work are one-element lists).
        used = [0]
        wide_work = [0]
        wide = len(plan) > 8
        for rs, right, ra, previous, on, ev, kind, colls in plan:
            rows = self.adv_join(t, rows, rs, right, ra, previous, on, ev, kind, p, colls, needed, used,
                                 comma_plan, wide, wide_work)
        yield from rows

    # The equality terms of an ON condition that pair an expression on the joined table with one on the
    # tables before it: the keys of a hash join. Each is [joined, earlier, joined-is-first, affinity of the
    # first operand, affinity of the second, collation].
    def adv_hash_terms(self, on, right_scope, left_scope, e):
        out = []
        for term in self.terms(on):
            if term[0] != 'binary' or term[1] not in ('=', '==') or self.adv_volatile(term):
                continue
            for right, left, right_first in ((term[2], term[3], True), (term[3], term[2], False)):
                rc = {}
                lc = {}
                self.adv_columns(right, rc)
                self.adv_columns(left, lc)
                if (not rc or not lc or any(k not in right_scope for k in rc)
                        or any(k not in left_scope for k in lc)):
                    continue
                out.append([right, left, right_first, e.expr_affinity(term[2]), e.expr_affinity(term[3]),
                            e.collation_of(term[2], term[3])])
                break
        return out

    # Expressions that must be evaluated for every pair of rows.
    def adv_volatile(self, x):
        if x[0] == 'csub' or (x[0] == 'call' and x[1] in ('random', 'randomblob')):
            return True
        volatile = [False]

        def visit(y):
            volatile[0] = self.adv_volatile(y) or volatile[0]
            return y

        self.adv_children(x, visit)
        return volatile[0]

    # Values that compare equal under their ON term give equal keys, after the same affinity conversion and
    # collating sequence. None when a NULL, which equals nothing, is involved.
    def adv_hash_key(self, terms, row, joined, e):
        vals = []
        for right, left, right_first, aa, ba, collation in terms:
            v = e.value(right if joined else left, row)
            first = joined == right_first
            a, b = Values.compare_affinity(v if first else None, None if first else v, aa, ba)
            v = a if first else b
            if v is None:
                return None
            vals.append(Values.fold(v, collation))
        return self.distinct_key(vals)

    def adv_join(self, t, left, schema, alias, right_scope, left_scope, on, e, kind, p, coll_scope, needed, used,
                 comma_plan, wide, wide_work):
        local = self.evaluator(p, schema, schema['table'])
        local_where = self.adv_local(on, right_scope, alias) if comma_plan else None
        probes = {}
        # Select equality terms within AND, not OR. Compare like affinities;
        # preserve the full ON predicate including non-indexable conditions.
        for term in self.terms(on):
            if term[0] != 'binary' or term[1] not in ('=', '=='):
                continue
            for a, b in ((term[2], term[3]), (term[3], term[2])):
                if (a[0] != 'col'
                        or b[0] != 'col'
                        or a[1] not in right_scope
                        or b[1] not in left_scope
                        or right_scope[a[1]] != left_scope[b[1]]
                        or (coll_scope.get(a[1]) or None) != (coll_scope.get(b[1]) or None)):  # False is "none"
                    continue
                col = a[1][len(alias) + 1:]
                probes.setdefault(col, b[1])
                break
        indexed = False
        for col in probes:
            indexed = indexed or col == schema['pk'] or col in ('rowid', '_rowid_', 'oid')
            for idx in schema.get('indexes') or []:
                indexed = indexed or idx['cols'][0] == col
        # RIGHT and FULL joins must see which joined rows nothing matched, so they always read the table once.
        outer = kind in ('right', 'full')
        if not indexed or outer:
            probes = {}
        # Without a usable index the joined table is read once, hashed on the equality terms if there are any.
        hash_terms = [] if probes else self.adv_hash_terms(on, right_scope, left_scope, e)
        keep = {}
        for key in right_scope:
            if key in needed:
                keep[key[len(alias) + 1:]] = key
        only = next(iter(probes)) if len(probes) == 1 else None
        direct = only if only is not None and 'virtual' not in schema \
            and (only == schema['pk'] or only in ('rowid', '_rowid_', 'oid')) else None
        build = None
        work = 0
        count = 0
        nulls = {k: None for k in right_scope}
        left_nulls = {k: None for k in left_scope}
        orphans = []
        hit = set()
        def materialize():
            nonlocal build, count
            build = {}
            if comma_plan:
                build_rows = (r for _id, r in self.candidates(t, schema, local, local_where))
            else:
                build_rows = (self.row(schema, rid, raw) for rid, raw in self.raw_rows(t, schema))
            for row in build_rows:
                if local_where is not None and Values.truth(local.value(local_where, row)) != 1:
                    continue
                r = {}
                bytes_ = 400  # the PHP array and its place in the list
                for col, key in keep.items():
                    v = r[key] = row[col]
                    bytes_ += self.materialized_value_bytes(v)
                k = b''
                if hash_terms:
                    k = self.adv_hash_key(hash_terms, r, True, e)
                    if k is None:
                        # Never matches, but a RIGHT or FULL join still returns it.
                        if outer:
                            orphans.append(r)
                        continue
                    if k not in build:
                        bytes_ += 100 + len(k)
                count += 1
                if count > 100000:
                    raise SqlError('JOIN materialization limit')
                used[0] += bytes_
                if used[0] > self.JOIN_BYTES:
                    raise SqlError('JOIN materialization limit')
                build.setdefault(k, {})[count] = r

        # Probing an index costs a lookup per left row. Once many rows have been probed, read the table once
        # and hash it instead, unless it is too big to hold: then keep probing.
        switch_terms = self.adv_hash_terms(on, right_scope, left_scope, e) if probes and direct is None and not outer else []
        probed = 0
        for l in left:
            if wide:
                wide_work[0] += 1
                if wide_work[0] > 10000000:
                    raise SqlError('JOIN total work limit')
            matched = False
            if probes and switch_terms:
                probed += 1
                if probed > 32:
                    saved = (used[0], count)
                    hash_terms = switch_terms
                    try:
                        materialize()
                        probes = {}
                    except SqlError as x:
                        if str(x) != 'JOIN materialization limit':
                            raise
                        used[0], count = saved
                        build, hash_terms = None, []
                    switch_terms = []
            if probes:
                predicate = local_where
                missing = False
                for col, left_key in probes.items():
                    v = l[left_key]
                    if v is None:
                        missing = True
                        break
                    term = ['binary', '=', ['col', col], ['lit', v]]
                    predicate = term if predicate is None else ['binary', 'AND', predicate, term]
                if missing:
                    candidates = []
                elif direct is not None:
                    # A lone primary-key probe is a point read; skip the access planning.
                    rid = Values.apply(l[probes[direct]], 'INTEGER')
                    raw = t.get(self.row_key(schema, rid)) if isinstance(rid, int) else None
                    candidates = [] if raw is None else [self.row(schema, rid, raw)]
                else:
                    candidates = (r for _id, r in self.candidates(t, schema, local, predicate))
            else:
                if build is None:
                    materialize()
                k = b''
                if hash_terms and build:
                    k = self.adv_hash_key(hash_terms, l, False, e)
                candidates = {} if k is None else build.get(k, {})
            for n, r in (candidates.items() if isinstance(candidates, dict) else enumerate(candidates)):
                if wide:
                    wide_work[0] += 1
                    if wide_work[0] > 10000000:
                        raise SqlError('JOIN total work limit')
                work += 1
                if work > 10000000:
                    raise SqlError('JOIN work limit')
                joined = _union(l, self.adv_row(r, alias) if probes else r)
                if on is None or Values.truth(e.value(on, joined)) == 1:
                    matched = True
                    if outer:
                        hit.add(n)
                    yield joined
            if not matched and kind in ('left', 'full'):
                yield _union(l, nulls)
        if outer:
            # The joined rows that no left row matched come back with NULL for every earlier table.
            if build is None:
                for rid, raw in self.raw_rows(t, schema):
                    row = self.row(schema, rid, raw)
                    orphans.append({key: row[col] for col, key in keep.items()})
            else:
                for rows in build.values():
                    for n, r in rows.items():
                        if n not in hit:
                            orphans.append(r)
            for r in orphans:
                yield _union(left_nulls, r)

    # Turns each USING / NATURAL join into an equality ON condition and works out the hidden right-hand
    # columns and the order of * (merged columns, then the rest of the left side, then the rest of the right).
    def adv_using(self, s, schemas):
        if not any('using' in j or 'natural' in j for j in s['joins']):
            return {}, None
        hidden = {}
        first = s['source']['alias']
        left = [[first, c['name'], _coalesce(c.get('label'), c['name'])] for c in schemas[first]['cols']]

        def lookup(lst, n):
            n = ascii_lower(n)
            return [i for i, e in enumerate(lst) if ascii_lower(e[1]) == n]

        joins = []
        for j in s['joins']:
            alias = j['alias']
            right = [[alias, c['name'], _coalesce(c.get('label'), c['name'])] for c in schemas[alias]['cols']]
            if 'using' not in j and 'natural' not in j:
                left = left + right
                joins.append(j)
                continue
            names = list(j.get('using', []))
            if 'natural' in j:
                for e in left:
                    if lookup(right, e[1]) and ascii_lower(e[1]) not in [ascii_lower(x) for x in names]:
                        names.append(e[1])
            on = None
            merged = []
            gone = set()
            for n in names:
                l = lookup(left, n)
                r = lookup(right, n)
                if len(l) > 1:
                    raise SqlError('Ambiguous column: ' + n)
                if not l or not r:
                    raise SqlError('Unknown column in USING: ' + n)
                le = left[l[0]]
                re_ = right[r[0]]
                lk = le[0] + '.' + le[1]
                lq = self.adv_merged.get(lk) or ['qualified', le[0], le[1]]
                on = self.adv_and(on, ['binary', '=', lq, ['qualified', re_[0], re_[1]]])
                if j['kind'] in ('right', 'full'):
                    self.adv_merged[lk] = ['call', 'coalesce', [lq, ['qualified', re_[0], re_[1]]]]
                hidden[re_[0] + '.' + re_[1]] = True
                merged.append(le)
                gone.add(('l', l[0]))
                gone.add(('r', r[0]))
            j = {k: v for k, v in j.items() if k not in ('using', 'natural')}
            j['on'] = on
            joins.append(j)
            rest = [e for k, e in enumerate(left) if ('l', k) not in gone]
            rest += [e for k, e in enumerate(right) if ('r', k) not in gone]
            left = merged + rest
        s['joins'] = joins
        return hidden, left

    def advanced_select(self, t, s, p):
        s = dict(s)
        schemas = {}
        scope = {}
        coll_scope = {}
        sources = [] if s['source'] is None else [s['source']] + list(s['joins'])
        self.adv_hidden = {}
        self.adv_merged = {}
        for src in sources:
            alias = src['alias']
            if '.' in alias or alias in schemas:
                raise SqlError('Unsupported or duplicate table alias')
            schema = schemas[alias] = self.schema(t, src['table'])
            scope = _union(scope, self.adv_scope(schema, alias))
            coll_scope = _union(coll_scope, self.adv_collations(schema, alias))
        hidden, star_order = self.adv_using(s, schemas)
        self.adv_hidden = hidden
        seen = {}
        seen_coll = {}
        for src in ([] if s['source'] is None else [s['source']] + list(s['joins'])):
            seen = _union(seen, self.adv_scope(schemas[src['alias']], src['alias']))
            seen_coll = _union(seen_coll, self.adv_collations(schemas[src['alias']], src['alias']))
            if src.get('on') is not None:
                Evaluator(p, dict(seen), None, False, dict(seen_coll)).validate(
                    self.adv_resolve(src['on'], seen))
        e = Evaluator(p, dict(scope), None, False, dict(coll_scope))
        exprs = []
        columns = []
        aliases = {}
        for x, alias, text, spelled in s['cols']:
            if x[0] in ('star', 'qstar'):
                if alias is not None or not schemas:
                    raise SqlError('Invalid star')
                if x[0] == 'star' and star_order is not None:
                    for a, n, label in star_order:
                        columns.append(label)
                        exprs.append(self.adv_resolve(self.adv_merged[a + '.' + n], scope) if a + '.' + n in self.adv_merged else ['col', a + '.' + n])
                    continue
                if x[0] == 'star':
                    tables = schemas
                else:
                    if x[1] not in schemas:
                        raise SqlError('Unknown table')
                    tables = {x[1]: schemas[x[1]]}
                for a, sc in tables.items():
                    for c in sc['cols']:
                        columns.append(_coalesce(c.get('label'), c['name']))
                        exprs.append(['col', a + '.' + c['name']])
                continue
            columns.append(_coalesce(spelled, alias) if _coalesce(spelled, alias) is not None
                           else self.label(x, text, schemas))
            resolved = self.adv_resolve(x, scope)
            exprs.append(resolved)
            if alias is not None:
                aliases[alias] = resolved
        where = None if s['where'] is None else self.adv_resolve(s['where'], scope)
        if where is not None:
            e.validate(where)
        group = []
        for x in s['group']:
            if x[0] == 'literal' and x[1] == 'int':
                n = Values.literal('int', _b(x[2]))
                if not 1 <= n <= len(exprs):
                    raise SqlError('GROUP BY position out of range')
                x = exprs[n - 1]
            else:
                x = self.adv_resolve(x, scope, aliases)
            e.validate(x)
            group.append(x)
        having = None if s['having'] is None else self.adv_resolve(s['having'], scope, aliases)
        orders = []
        for x, direction in s['order']:
            if x[0] == 'literal' and x[1] == 'int':
                n = Values.literal('int', _b(x[2]))
                if not 1 <= n <= len(exprs):
                    raise SqlError('ORDER BY position out of range')
                x = exprs[n - 1]
            else:
                x = self.adv_resolve(x, scope, aliases, True)
            orders.append([x, direction])
        allx = exprs + ([] if having is None else [having]) + [o[0] for o in orders]
        grouped = bool(group)
        for x in allx:
            grouped = grouped or self.adv_is_agg(x)
        if having is not None and not grouped:
            raise SqlError('HAVING requires aggregation')
        for x in allx:
            self.adv_check(x, e, grouped, group)
        # Every column the statement reads outside the ON conditions.
        needed = {}
        for x in allx + ([] if where is None else [where]) + group:
            self.adv_columns(x, needed)
        # Aggregate calls become ['agg', n] placeholders. Groups accumulate them row
        # by row, so memory follows the number of groups and not the number of rows.
        aggs = []
        keep = {}
        if grouped:
            for i in range(len(exprs)):
                exprs[i] = self.extract_aggregates(exprs[i], aggs)
            if having is not None:
                having = self.extract_aggregates(having, aggs)
            for o in orders:
                o[0] = self.extract_aggregates(o[0], aggs)
            for x in exprs + ([] if having is None else [having]) + [o[0] for o in orders]:
                self.adv_columns(x, keep)
        const = Evaluator(p)
        limit = -1
        offset = 0
        if s['limit'] is not None:
            const.validate(s['limit'])
            limit = Values.integer_key(const.value(s['limit']))
        if s['offset'] is not None:
            const.validate(s['offset'])
            offset = Values.integer_key(const.value(s['offset']))
        offset = max(0, offset)
        out = []
        seen = {}
        groups = {}
        count = 0
        group_bytes = 0
        output_bytes = 0
        order_coll = [e.collation_of(o[0]) for o in orders]
        out_coll = [e.collation_of(x) for x in exprs]
        # With one min() or max() aggregate, bare columns come from the row that holds the extreme value.
        # The other aggregates (count, sum ...) do not change that.
        # The same call written twice (in the select list and in ORDER BY) is one aggregate.
        extremes = {}
        for i, call in enumerate(aggs):
            if call[1] in ('min', 'max'):
                extremes.setdefault(repr(call), i)
        extreme = len(extremes) == 1
        extreme_at = next(iter(extremes.values())) if extreme else 0
        group_coll = [e.collation_of(x) for x in group]
        at, initial = self.aggregate_layout(aggs)
        # An ordered page keeps only the rows up to its end.
        top_n = TopN(limit + offset, [[None, None, o[1]] for o in orders]) \
            if orders and limit > 0 and limit + offset <= 10000 else None

        def emit(source, states):
            nonlocal output_bytes
            values = [self.adv_final(call[1], states, at[i]) for i, call in enumerate(aggs)]

            def value(x):
                return e.value(self.fill_aggregates(x, values) if aggs else x, source)

            if having is not None and Values.truth(value(having)) != 1:
                return
            row = [value(x) for x in exprs]
            if s['distinct']:
                key = self.distinct_key(row, out_coll)
                if key in seen:
                    return
                seen[key] = True
            keys = []
            for i, o in enumerate(orders):
                keys.append(Values.fold(value(o[0]), order_coll[i]))
            bytes_ = 400 + 24 * (len(row) + len(keys))
            for v in row:
                bytes_ += self.heap_bytes(v)
            for v in keys:
                bytes_ += self.heap_bytes(v)
            if top_n is not None:
                top_n.add(row, keys, bytes_)
                return
            output_bytes += bytes_
            if output_bytes > 33554432:
                raise SqlError('Advanced SELECT result budget')
            out.append([row, keys])

        # Reordering can change which row supplies bare aggregate columns or an
        # unordered LIMIT. Keep those, explicit joins and complex/volatile
        # predicates on the existing execution path.
        comma_plan = bool(where is not None and not grouped and limit < 0 and offset == 0
                          and s['joins'] and all(j.get('comma') for j in s['joins'])
                          and all(self.adv_movable(term) for term in self.terms(where))
                          and not any(self.adv_volatile(x) for x in allx))
        # All-inner explicit joins are the same query as a comma join with the ON terms moved into WHERE, so they
        # get the same greedy plan (a selective filter or a primary-key equality can start the join).
        if (not comma_plan and s['joins'] and not hidden and limit < 0 and offset == 0
                and all(j['kind'] == 'inner' for j in s['joins'])
                and not any(self.adv_volatile(x) for x in allx)):
            group_cols = {x[1] for x in group if x[0] == 'col'}
            if not grouped or all(k in group_cols for k in keep):
                promoted = where
                prefix = {}
                for i, src in enumerate(sources):
                    for k, v in self.adv_scope(schemas[src['alias']], src['alias']).items():
                        prefix.setdefault(k, v)
                    if i > 0 and src['on'] is not None:
                        promoted = self.adv_and(promoted, self.adv_resolve(src['on'], prefix))
                if promoted is not None and all(self.adv_movable(term) for term in self.terms(promoted)):
                    where = promoted
                    s = dict(s, joins=[dict(j, comma=True, on=None) for j in s['joins']])
                    self.adv_columns(where, needed)
                    comma_plan = True
        if len(s['joins']) > 8 and not comma_plan:
            raise SqlError('JOIN limit: wide join requires optimized comma plan')
        if limit != 0:
            self.adv_hidden = hidden
            # A WHERE term cannot be pushed down to the first table when a later RIGHT or FULL join returns rows without it.
            pushed = None if any(j['kind'] in ('right', 'full') for j in s['joins']) else where
            for row in self.adv_source(t, s['source'], schemas, s['joins'], p, pushed, needed, comma_plan):
                if where is not None and Values.truth(e.value(where, row)) != 1:
                    continue
                if grouped:
                    key_values = []
                    for i, x in enumerate(group):
                        key_values.append(Values.fold(e.value(x, row), group_coll[i]))
                    key = self.distinct_key(key_values)
                    if key not in groups:
                        # The first row of a group supplies its grouped columns.
                        first = {k: v for k, v in row.items() if k in keep}
                        # The entry and its two arrays, then the columns and the accumulator slots.
                        group_bytes += len(key) + 600 + 48 * len(first) + 24 * len(initial)
                        for v in first.values():
                            group_bytes += self.heap_bytes(v)
                        groups[key] = [first, list(initial)]
                    before = groups[key][1][at[extreme_at]] if extreme else None
                    for i, call in enumerate(aggs):
                        group_bytes = self.adv_step(groups[key][1], at[i], call, row, e, group_bytes)
                    if extreme and not _identical(groups[key][1][at[extreme_at]], before):
                        groups[key][0] = {k: v for k, v in row.items() if k in keep}
                    if group_bytes > 33554432:
                        raise SqlError('GROUP BY memory budget')
                else:
                    count += 1
                    if count > 100000:
                        raise SqlError('Advanced SELECT row limit')
                    emit(row, [])
                    if not orders and limit >= 0 and len(out) >= limit + offset:
                        break
            if grouped:
                if not group and not groups:
                    groups = {0: [{}, list(initial)]}
                for gk in list(groups):
                    first, states = groups[gk]
                    groups[gk] = None  # released as the result grows
                    emit(first, states)
                    if not orders and limit >= 0 and len(out) >= limit + offset:
                        break
        if top_n is not None:
            out = top_n.sorted()
        elif orders:
            def by_order(a, b):
                for i, o in enumerate(orders):
                    c = Values.compare(a[1][i], b[1][i])
                    if c != 0:
                        return c * o[1]
                return 0

            out.sort(key=functools.cmp_to_key(by_order))
        types = {}
        for alias, schema in schemas.items():
            for c in schema['cols']:
                types[alias + '.' + c['name']] = _coalesce(c.get('typeText'), c['type'])
        page = out[offset:] if limit < 0 else out[offset:offset + limit]
        return Result(
            columns,
            [entry[0] for entry in page],
            plan=('JOIN (indexed equality, hash or nested loop)' if s['joins'] else 'SCAN')
            + (' + GROUP' if grouped else ''),
            declared_types=[types.get(x[1]) if x[0] == 'col' else None for x in exprs],
            collations=out_coll,
            collated=[e.decides_collation(x) for x in exprs],
            affinities=[e.expr_affinity(x) for x in exprs]
        )

