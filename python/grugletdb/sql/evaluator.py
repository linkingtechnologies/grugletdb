"""Closed AST interpreter (port of src/Sql/Evaluator.php).

NULL is None, INTEGER is int (always within 64 bits), REAL is float, TEXT is bytes and BLOB is Blob. AST strings are str.
PHP integer arithmetic, truncating division and C math functions are reproduced explicitly.
"""
import math
import os
import random as _random
import re

from . import printf as sql_printf
from . import values
from .functions import AGGREGATES as _AGGREGATES, SCALARS
from .lexer import raw
from .semantic_profile import SemanticProfile
from .values import Blob, SqlError, INT_MIN, INT_MAX

MAX_VALUE_BYTES = 16777216
MAX_CHARACTER_ARRAY_BYTES = 1048576
MASK64 = 0xFFFFFFFFFFFFFFFF

_NOT_SPECIAL = object()
_CONTINUATION = re.compile(rb'[\x80-\xBF]')
_RNG = _random.SystemRandom()

MATH = (
    'sign', 'ceil', 'ceiling', 'floor', 'trunc', 'sqrt', 'exp', 'ln', 'log', 'log10', 'log2', 'pow', 'power', 'mod',
    'pi', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2', 'sinh', 'cosh', 'tanh', 'degrees', 'radians'
)


def _isset(e, i):
    return len(e) > i and e[i] is not None


def _check_size(n):
    if n > MAX_VALUE_BYTES:
        raise SqlError('SQL value byte limit')


def _wrap64(n):
    n &= MASK64
    return n - (1 << 64) if n >= 1 << 63 else n


def _add(x, y):
    if isinstance(x, int) and isinstance(y, int):
        r = x + y
        return r if INT_MIN <= r <= INT_MAX else float(x) + float(y)
    return x + y


def _sub(x, y):
    if isinstance(x, int) and isinstance(y, int):
        r = x - y
        return r if INT_MIN <= r <= INT_MAX else float(x) - float(y)
    return x - y


def _mul(x, y):
    if isinstance(x, int) and isinstance(y, int):
        r = x * y
        return r if INT_MIN <= r <= INT_MAX else float(x) * float(y)
    return x * y


def _intdiv(x, y):
    q = abs(x) // abs(y)
    return -q if (x < 0) != (y < 0) else q


def _intmod(x, y):
    r = abs(x) % abs(y)
    return -r if x < 0 else r


def _negate(x):
    if isinstance(x, int):
        return -x if x != INT_MIN else float(-INT_MIN)
    return -x


def _signed_zero(r, x):
    return -0.0 if r == 0.0 and math.copysign(1.0, x) < 0 else r


def _ceil(x):
    if math.isinf(x) or math.isnan(x):
        return x
    return _signed_zero(float(math.ceil(x)), x)


def _floor(x):
    if math.isinf(x) or math.isnan(x):
        return x
    return _signed_zero(float(math.floor(x)), x)


def _c(f, *args):
    """A libm call: where C gives NAN or INF Python raises."""
    try:
        return f(*args)
    except ValueError:
        return math.nan
    except OverflowError:
        return math.inf


def _php_float_key(v):
    return ('%.14G' % v).encode()


class Evaluator:
    AGGREGATES = _AGGREGATES

    # Hooks installed by Connection for the statement being run: correlated subqueries and
    # connection state (last_insert_rowid, changes).
    subquery = None
    context = None

    @staticmethod
    def is_aggregate(e):
        return (e[0] == 'call'
                and e[1] in Evaluator.AGGREGATES
                and (e[1] not in ('min', 'max') or len(e[2]) == 1))

    def __init__(self, params, affinities=None, table=None, excluded=False, collations=None):
        self.params = params
        self.affinities = {} if affinities is None else affinities
        self.table = table
        self.excluded = excluded
        self.collations = {} if collations is None else collations
        self.subquery_comparisons = 0
        self.member_sets = {}

    def _concat(self, a, b):
        _check_size(len(a) + len(b))
        return a + b

    def _replace_bounded(self, s, find, replacement):
        if find != b'' and len(replacement) > len(find):
            _check_size(len(s) + s.count(find) * (len(replacement) - len(find)))
        return s.replace(find, replacement) if find != b'' else s

    # The collating sequence a comparison of a with b uses; None is BINARY. An explicit COLLATE
    # wins, the left operand first, then a column's own collation, again the left operand first.
    # True when the expression is a column or carries COLLATE: SQLite then stops looking for a collation.
    def decides_collation(self, x):
        while x[0] == 'cast':
            x = x[1]
        if x[0] in ('col', 'qualified'):
            c = self.column(x)
            return c is not None and self.collations.get(c) is not False
        return (x[0] == 'resolved' and _isset(x, 3)) or self._nested_collation(x) is not False

    # False when there is no COLLATE, None for BINARY.
    def _nested_collation(self, x):
        k = x[0]
        if k == 'collate':
            return None if x[2] == 'BINARY' else x[2]
        if k == 'cast':
            return self._nested_collation(x[1])
        if k == 'unary':
            return self._nested_collation(x[2])
        if k == 'binary':
            kids = [x[2], x[3]]
        elif k == 'call':
            kids = x[2]
        elif k == 'between':
            kids = [x[1]]
        elif k == 'in':
            kids = [x[1]] + list(x[2])
        elif k == 'case':
            kids = [] if x[1] is None else [x[1]]
            for when, then in x[2]:
                kids.extend((when, then))
            if x[3] is not None:
                kids.append(x[3])
        else:
            return False
        for kid in kids:
            c = self._nested_collation(kid)
            if c is not False:
                return c
        return False

    def collation_of(self, a, b=None):
        while a[0] == 'cast' or (a[0] == 'unary' and a[1] == '+'):
            a = a[1] if a[0] == 'cast' else a[2]
        while b is not None and (b[0] == 'cast' or (b[0] == 'unary' and b[1] == '+')):
            b = b[1] if b[0] == 'cast' else b[2]
        operands = [x for x in (a, b) if x is not None]
        for x in operands:
            c = self._nested_collation(x)
            if c is not False:
                return c
        # A column decides, the left one first, even when its collation is the default BINARY.
        for x in operands:
            if x[0] == 'resolved' and _isset(x, 3):
                return x[3][1]
            c = self.column(x) if x[0] in ('col', 'qualified') else None
            if c is None or self.collations.get(c) is False:
                continue
            return self.collations.get(c)
        return None

    def column(self, e):
        if e[0] == 'col':
            return e[1]
        if e[0] == 'qualified':
            if self.excluded and e[1] == 'excluded':
                return 'excluded.' + e[2]
            if e[1] != self.table:
                raise SqlError('Unknown table: ' + e[1])
            return e[2]
        return None

    def expr_affinity(self, e):
        try:
            return self._affinity(e)
        except SqlError:
            return None

    def _affinity(self, e):
        if e[0] == 'cast':
            return SemanticProfile.affinity(e[2])
        if e[0] == 'resolved':
            return e[2]
        if e[0] == 'collate':
            return self._affinity(e[1])
        if e[0] == 'csub':
            return (e[6] if len(e) > 6 else None) if e[1] == 'scalar' else None
        c = self.column(e)
        return None if c is None else self.affinities.get(c)

    def validate(self, e, aggregate=False):
        k = e[0]
        if k in ('col', 'qualified'):
            c = self.column(e)
            if c not in self.affinities:
                raise SqlError('Unknown column: ' + c)
        elif k == 'call':
            name = e[1]
            n = len(e[2])
            if aggregate and self.is_aggregate(e):
                if n < 1 or n > (2 if name == 'group_concat' else 1):
                    raise SqlError('Aggregate requires one argument')
                if _isset(e, 3) and n != 1:
                    raise SqlError('DISTINCT aggregates must have exactly one argument')
                if e[2][0][0] == 'star':
                    if name != 'count':
                        raise SqlError('Only count(*) supported')
                    return
            else:
                if _isset(e, 3):
                    raise SqlError('DISTINCT is only allowed inside an aggregate function')
                if self.is_aggregate(e) or (name not in SCALARS and name in self.AGGREGATES):
                    raise SqlError('Aggregate function not allowed here: ' + name)
                if name not in SCALARS:
                    raise SqlError('Unsupported function: ' + name)
                lo, hi = SCALARS[name]
                if n < lo or n > hi:
                    raise SqlError('Wrong number of function arguments')
            for a in e[2]:
                self.validate(a)
        elif k == 'case':
            if e[1] is not None:
                self.validate(e[1])
            for when, then in e[2]:
                self.validate(when)
                self.validate(then)
            if e[3] is not None:
                self.validate(e[3])
        elif k == 'unary':
            self.validate(e[2])
        elif k == 'cast':
            self.validate(e[1])
        elif k == 'binary':
            self.validate(e[2])
            self.validate(e[3])
        elif k in ('in', 'inselect'):
            self.validate(e[1])
            for a in e[2]:
                self.validate(a)
        elif k == 'between':
            self.validate(e[1])
            self.validate(e[2])
            self.validate(e[3])
        elif k == 'collate':
            self.validate(e[1])
        elif k == 'escape':
            self.validate(e[2])
            self.validate(e[3])
            self.validate(e[4])
        elif k == 'csub':
            for ref in e[3]:
                self.validate(ref)
            if e[1] == 'in':
                self.validate(e[4])
        elif k in ('lit', 'literal', 'param', 'bool', 'resolved'):
            pass
        else:
            raise SqlError('Unsupported expression')

    def constant(self, e):
        try:
            Evaluator(self.params).validate(e)
            return True
        except SqlError:
            return False

    def compile(self, e):
        """Same result as value(), with the per-node decisions that do not depend on the row
        (affinities, collation, constants) made once. Other nodes run through value()."""
        def generic(row):
            return self.value(e, row)
        try:
            k = e[0]
            if k in ('lit', 'bool', 'resolved'):
                v = SemanticProfile.normalize(e[1])
                return lambda row: v
            if k == 'literal':
                v = SemanticProfile.normalize(values.literal(e[1], raw(e[2])))
                return lambda row: v
            if k == 'param':
                params = self.params
                at = e[1]
                return lambda row: SemanticProfile.normalize(params[at])
            if k in ('col', 'qualified'):
                name = self.column(e)
                normalize = SemanticProfile.normalize
                return lambda row: normalize(row.get(name))
            if k == 'binary':
                op = e[1]
                left = self.compile(e[2])
                right = self.compile(e[3])
                truth = SemanticProfile.truth
                normalize = SemanticProfile.normalize
                if op in ('IS', 'IS NOT') and e[3][0] == 'bool':
                    want = e[3][1]
                    is_ = op == 'IS'
                    return lambda row: normalize(int((truth(left(row)) == want) == is_))
                if op in ('IS', 'IS NOT', '=', '==', '!=', '<>', '<', '>', '<=', '>='):
                    aa = self._affinity(e[2])
                    ba = self._affinity(e[3])
                    coll = self.collation_of(e[2], e[3])
                    comparison = self._comparison
                    return lambda row: normalize(comparison(op, left(row), right(row), aa, ba, coll))
                if op == 'AND' or op == 'OR':
                    is_and = op == 'AND'

                    def logic(row):
                        x = truth(left(row))
                        y = truth(right(row))
                        if is_and:
                            return normalize(0 if (x == 0 or y == 0) else (None if (x is None or y is None) else 1))
                        return normalize(1 if (x == 1 or y == 1) else (None if (x is None or y is None) else 0))
                    return logic
            return generic
        except SqlError:
            return generic

    def value(self, e, row=None):
        if row is None:
            row = {}
        k = e[0]
        if k in ('lit', 'bool', 'resolved'):
            r = e[1]
        elif k == 'cast':
            r = SemanticProfile.cast(self.value(e[1], row), e[2])
        elif k == 'literal':
            r = values.literal(e[1], raw(e[2]))
        elif k == 'param':
            r = self.params[e[1]]
        elif k in ('col', 'qualified'):
            r = row.get(self.column(e))
        elif k == 'unary':
            r = self._unary(e[1], self.value(e[2], row))
        elif k == 'binary':
            r = self._binary_expr(e, row)
        elif k in ('in', 'inselect'):
            r = self._in(e, row)
        elif k == 'between':
            r = self._between(e, row)
        elif k == 'collate':
            r = self.value(e[1], row)
        elif k == 'escape':
            r = self._like_escape(e, row)
        elif k == 'csub':
            r = self._correlated(e, row)
        elif k == 'case':
            r = self._choose(e, row)
        elif k == 'call':
            r = self._call(e[1], e[2], row)
        else:
            raise SqlError('Unsupported expression')
        return SemanticProfile.normalize(r)

    # Branches are evaluated lazily, like SQLite.
    def _choose(self, e, row):
        base, arms, else_ = e[1], e[2], e[3]
        x = None if base is None else self.value(base, row)
        for when, then in arms:
            if base is None:
                hit = SemanticProfile.truth(self.value(when, row))
            else:
                hit = self._comparison(
                    '=',
                    x,
                    self.value(when, row),
                    self._affinity(base),
                    self._affinity(when),
                    self.collation_of(base, when)
                )
            if hit == 1:
                return self.value(then, row)
        return None if else_ is None else self.value(else_, row)

    def _binary_expr(self, e, row):
        a = self.value(e[2], row)
        if e[1] in ('IS', 'IS NOT') and e[3][0] == 'bool':
            return int((SemanticProfile.truth(a) == e[3][1]) == (e[1] == 'IS'))
        b = self.value(e[3], row)
        return self._binary(
            e[1],
            a,
            b,
            self._affinity(e[2]),
            self._affinity(e[3]),
            self.collation_of(e[2], e[3])
        )

    def _unary(self, op, v):
        if v is None:
            return None
        if op == 'NOT':
            return 1 - SemanticProfile.truth(v)
        if op == '+':
            return v
        if op == '-':
            return _negate(values.number(v, True))
        if op == '~':
            return ~self._int_cast(v)
        raise SqlError('Unsupported unary operator')

    def _int_cast(self, v):
        return SemanticProfile.cast(v, 'INTEGER')

    def _comparison(self, op, a, b, aa, ba, coll=None):
        a, b = SemanticProfile.compare_affinity(a, b, aa, ba)
        if op in ('IS', 'IS NOT'):
            return int((SemanticProfile.compare_with(a, b, coll) == 0) == (op == 'IS'))
        if a is None or b is None:
            return None
        c = SemanticProfile.compare_with(a, b, coll)
        if op in ('=', '=='):
            return int(c == 0)
        if op in ('!=', '<>'):
            return int(c != 0)
        if op == '<':
            return int(c < 0)
        if op == '>':
            return int(c > 0)
        if op == '<=':
            return int(c <= 0)
        return int(c >= 0)

    def _binary(self, op, a, b, aa=None, ba=None, coll=None):
        if op in ('IS', 'IS NOT', '=', '==', '!=', '<>', '<', '>', '<=', '>='):
            return self._comparison(op, a, b, aa, ba, coll)
        if op == 'AND' or op == 'OR':
            x = SemanticProfile.truth(a)
            y = SemanticProfile.truth(b)
            if op == 'AND':
                return 0 if (x == 0 or y == 0) else (None if (x is None or y is None) else 1)
            return 1 if (x == 1 or y == 1) else (None if (x is None or y is None) else 0)
        if a is None or b is None:
            return None
        if op == '||':
            return self._concat(values.text(a), values.text(b))
        if op == 'LIKE' or op == 'NOT LIKE':
            return int(self._like(values.text(a), values.text(b)) == (op == 'LIKE'))
        if op == 'GLOB' or op == 'NOT GLOB':
            return int(self._glob(values.text(a), values.text(b)) == (op == 'GLOB'))
        x = values.number(a, True)
        y = values.number(b, True)
        if op == '+':
            return _add(x, y)
        if op == '-':
            return _sub(x, y)
        if op == '*':
            return _mul(x, y)
        if op == '/':
            if y == 0:
                return None
            if isinstance(x, int) and isinstance(y, int):
                if x == INT_MIN and y == -1:
                    return float(x) / float(y)
                return _intdiv(x, y)
            return x / y
        if op == '%':
            iy = self._int_cast(b)
            if iy == 0:
                return None
            r = _intmod(self._int_cast(a), iy)
            return float(r) if isinstance(x, float) or isinstance(y, float) else r
        if op == '&':
            return self._int_cast(a) & self._int_cast(b)
        if op == '|':
            return self._int_cast(a) | self._int_cast(b)
        if op in ('<<', '>>'):
            return self._shift(self._int_cast(a), self._int_cast(b), op == '<<')
        raise SqlError('Unsupported operator: ' + op)

    # SQLite-style ASCII case folding and wildcard matching. Limit pathological
    # patterns rather than allowing unrestricted work.
    def _like(self, text, pattern, escape=None):
        text = text.lower().split(b'\0', 1)[0]
        pattern = pattern.lower().split(b'\0', 1)[0]
        if len(pattern) > 50000 or len(text) > 1048576:
            raise SqlError('LIKE input too large')
        tokens = []
        p = self._characters(pattern)
        i = 0
        while i < len(p):
            c = p[i]
            if escape is not None and c == escape:
                if i + 1 >= len(p):
                    return False
                i += 1
                tokens.append(('c', p[i]))
            elif c == b'%':
                tokens.append(('*',))
            elif c == b'_':
                tokens.append(('?',))
            else:
                tokens.append(('c', c))
            i += 1
        return self._match_tokens(self._characters(text), tokens)

    # GLOB is case sensitive and has * ? and [set] with ranges and [^set].
    def _glob(self, text, pattern):
        text = text.split(b'\0', 1)[0]
        pattern = pattern.split(b'\0', 1)[0]
        if len(pattern) > 50000 or len(text) > 1048576:
            raise SqlError('GLOB input too large')
        p = self._characters(pattern)
        n = len(p)
        tokens = []
        i = 0
        while i < n:
            c = p[i]
            if c == b'*':
                tokens.append(('*',))
            elif c == b'?':
                tokens.append(('?',))
            elif c == b'[':
                j = i + 1
                invert = (p[j] if j < n else b'') == b'^'
                if invert:
                    j += 1
                members = []
                first = True
                while j < n and (p[j] != b']' or first):
                    first = False
                    if (p[j + 1] if j + 1 < n else b'') == b'-' and j + 2 < n and p[j + 2] != b']':
                        members.append((p[j], p[j + 2]))
                        j += 3
                    else:
                        members.append((p[j], p[j]))
                        j += 1
                if j >= n:
                    return False
                tokens.append(('[', members, invert))
                i = j
            else:
                tokens.append(('c', c))
            i += 1
        return self._match_tokens(self._characters(text), tokens)

    def _match_tokens(self, s, p):
        n = len(s)
        m = len(p)
        i = 0
        j = 0
        star = -1
        mark = 0
        steps = 0
        while i < n:
            steps += 1
            if steps > 10000000:
                raise SqlError('LIKE work limit exceeded')
            if j < m and p[j][0] != '*' and self._token_matches(p[j], s[i]):
                i += 1
                j += 1
                continue
            if j < m and p[j][0] == '*':
                star = j
                j += 1
                mark = i
                continue
            if star < 0:
                return False
            j = star + 1
            mark += 1
            i = mark
        while j < m and p[j][0] == '*':
            j += 1
        return j == m

    def _token_matches(self, token, c):
        if token[0] == '?':
            return True
        if token[0] == 'c':
            return token[1] == c
        hit = False
        for lo, hi in token[1]:
            hit = hit or (c >= lo and c <= hi)
        return hit != token[2]

    def _like_escape(self, e, row):
        op, x, y, esc, neg = e[1], e[2], e[3], e[4], e[5]
        a = self.value(x, row)
        b = self.value(y, row)
        c = self.value(esc, row)
        if a is None or b is None or c is None:
            return None
        char = values.text(c)
        if len(self._characters(char)) != 1:
            raise SqlError('ESCAPE expression must be a single character')
        if op == 'GLOB':
            r = self._glob(values.text(a), values.text(b))
        else:
            r = self._like(values.text(a), values.text(b), char.lower())
        return int(r != bool(neg))

    def _shift(self, x, n, left):
        if n < 0:
            left = not left
            n = 64 if n == INT_MIN else -n
        if n >= 64:
            return -1 if (not left and x < 0) else 0
        return _wrap64(x << n) if left else x >> n

    def _in(self, e, row):
        if _isset(e, 6):
            return self._quantified(e, row)
        if not e[2]:
            return 1 if e[3] else 0
        x = self.value(e[1], row)
        unknown = False
        # SQLite rewrites x IN (y) as x = +y when y is a constant: y's COLLATE counts, its affinity does not.
        # A list with a single non-constant element is an ordinary IN list.
        single = e[0] == 'in' and len(e[2]) == 1 and self.constant(e[2][0])
        # x IN (SELECT y ...) compares like x = y: the left side decides the collation, else the column of y does.
        coll = self.collation_of(e[1])
        if e[0] == 'inselect' and not self.decides_collation(e[1]):
            coll = e[4] if len(e) > 4 else None
        members = self._membership(e, coll)
        if members is not None:
            if x is None:
                return None
            if self._member_key(x, coll) in members['keys']:
                return 0 if e[3] else 1
            return None if members['null'] else (1 if e[3] else 0)
        for a in e[2]:
            if e[0] == 'inselect':
                self.subquery_comparisons += 1
                if self.subquery_comparisons > 10000000:
                    raise SqlError('IN subquery work limit')
            r = self._comparison(
                '=',
                x,
                self.value(a, row),
                self._affinity(e[1]),
                self._affinity(a) if e[0] == 'inselect' else None,
                self.collation_of(e[1], a) if single else coll
            )
            if r == 1:
                return 0 if e[3] else 1
            if r is None:
                unknown = True
        return None if unknown else (1 if e[3] else 0)

    # x op ALL|ANY (SELECT ...): ALL is true on an empty set, ANY false; an unknown comparison matters only when
    # no other one decides.
    def _quantified(self, e, row):
        op, all_ = e[6]
        if not e[2]:
            return 1 if all_ else 0
        x = self.value(e[1], row)
        coll = self.collation_of(e[1]) if self.decides_collation(e[1]) else (e[4] if len(e) > 4 else None)
        unknown = False
        for a in e[2]:
            self.subquery_comparisons += 1
            if self.subquery_comparisons > 10000000:
                raise SqlError('IN subquery work limit')
            r = self._comparison(op, x, self.value(a, row), self._affinity(e[1]), self._affinity(a), coll)
            if r is None:
                unknown = True
            elif r == (0 if all_ else 1):
                return r
        return None if unknown else (1 if all_ else 0)

    # A long list of values from an uncorrelated subquery is looked up in a hash instead of compared one by one.
    # That is the same answer only when no affinity is applied to either side, which holds when both have the
    # same one (or both a numeric one); otherwise None and the caller compares each value.
    def _membership(self, e, coll):
        if e[0] != 'inselect' or not _isset(e, 5) or len(e[2]) < 16:
            return None
        left = self._affinity(e[1])
        right = e[2][0][2] if len(e[2][0]) > 2 else None
        numeric = ('INTEGER', 'REAL', 'NUMERIC')
        if not (left == right or (left in numeric and right in numeric)):
            return None
        key = '%s|%s' % (e[5], coll or '')
        if key not in self.member_sets:
            members = {'keys': set(), 'null': False}
            for item in e[2]:
                if item[1] is None:
                    members['null'] = True
                else:
                    members['keys'].add(self._member_key(item[1], coll))
            self.member_sets[key] = members
        return self.member_sets[key]

    # Values that compare equal give the same key: 1 and 1.0, and text equal under the collation.
    @staticmethod
    def _member_key(v, coll):
        if isinstance(v, int):
            return b'n' + str(v).encode()
        if isinstance(v, float):
            if math.isfinite(v) and math.floor(v) == v and abs(v) < 9.2e18:
                return b'n' + str(int(v)).encode()
            return b'f' + _php_float_key(v)
        if isinstance(v, Blob):
            return b'b' + v.bytes
        return b's' + SemanticProfile.fold(v, coll)

    def _between(self, e, row):
        x = self.value(e[1], row)
        a = self._comparison(
            '>=',
            x,
            self.value(e[2], row),
            self._affinity(e[1]),
            self._affinity(e[2]),
            self.collation_of(e[1], e[2])
        )
        b = self._comparison(
            '<=',
            x,
            self.value(e[3], row),
            self._affinity(e[1]),
            self._affinity(e[3]),
            self.collation_of(e[1], e[3])
        )
        r = self._binary('AND', a, b)
        return None if r is None else (1 - r if e[4] else r)

    @staticmethod
    def _utf8(cp):
        """UTF-8 bytes of a code point; surrogates become U+FFFD."""
        if 0xD800 <= cp <= 0xDFFF:
            cp = 0xFFFD
        if cp < 0x80:
            return bytes([cp])
        if cp < 0x800:
            return bytes([0xC0 | cp >> 6, 0x80 | cp & 0x3F])
        if cp < 0x10000:
            return bytes([0xE0 | cp >> 12, 0x80 | cp >> 6 & 0x3F, 0x80 | cp & 0x3F])
        return bytes([0xF0 | cp >> 18, 0x80 | cp >> 12 & 0x3F, 0x80 | cp >> 6 & 0x3F, 0x80 | cp & 0x3F])

    @staticmethod
    def _codepoint(s):
        """Code point of the first character of a nonempty text; the first byte when the text is not UTF-8."""
        try:
            return ord(s.decode('utf-8')[0])
        except UnicodeDecodeError:
            return s[0]

    def _characters(self, text):
        if len(text) > MAX_CHARACTER_ARRAY_BYTES:
            raise SqlError('SQL character work limit')
        try:
            s = text.decode('utf-8')
        except UnicodeDecodeError:
            raise SqlError('Invalid UTF-8 text')
        return [c.encode('utf-8') for c in s]

    def _call(self, n, args, row):
        if n == 'coalesce' or n == 'ifnull':
            # SQLite evaluates these lazily.
            for e in args:
                v = self.value(e, row)
                if v is not None:
                    return v
            return None
        if n == 'iif':
            if SemanticProfile.truth(self.value(args[0], row)) == 1:
                return self.value(args[1], row)
            return self.value(args[2], row)
        a = [self.value(e, row) for e in args]
        v = a[0] if a else None
        special = self._special(n, a, args)
        if special is not _NOT_SPECIAL:
            return special
        if n == 'typeof':
            return values.type_of(v).encode()
        if n == 'nullif':
            # The collation of the first argument that has one, like the NEEDCOLL functions of SQLite.
            # A plain column counts even when its collation is BINARY.
            coll = self.collation_of(args[0]) if self.decides_collation(args[0]) else self.collation_of(args[1])
            return None if self._comparison('=', v, a[1], None, None, coll) == 1 else v
        if n == 'hex':
            t = values.text(v)
            if t is None:
                t = b''
            _check_size(2 * len(t))
            return t.hex().upper().encode()
        if any(x is None for x in a):
            return None
        t = values.text(v)
        if n == 'length':
            if isinstance(v, Blob):
                return len(v.bytes)
            return len(self._characters(t.split(b'\0', 1)[0]))
        if n == 'lower':
            return t.lower()
        if n == 'upper':
            return t.upper()
        if n == 'abs':
            return self._absolute(v)
        if n == 'round':
            f = float(values.number(v, True))
            return sql_printf.round(f, self._int32(a[1] if len(a) > 1 else 0))
        if n == 'replace':
            return self._replace_bounded(t, values.text(a[1]), values.text(a[2]))
        if n in ('trim', 'ltrim', 'rtrim'):
            return self._trim_text(t, values.text(a[1] if len(a) > 1 else b' '), n)
        if n in ('substr', 'substring'):
            return self._substring(v, a)
        raise SqlError('Unsupported function: ' + n)

    # Functions with their own NULL handling. _NOT_SPECIAL means "not one of these".
    def _special(self, n, a, args):
        if n in ('min', 'max'):
            if any(x is None for x in a):
                return None
            coll = None
            for x in args:
                if coll is None:
                    coll = self.collation_of(x)
            # As in minmaxFunc(): with equal arguments min() returns the later one, max() the earlier one.
            best = a[0]
            for x in a[1:]:
                c = SemanticProfile.compare_with(best, x, coll)
                if (n == 'min' and c >= 0) or (n == 'max' and c < 0):
                    best = x
            return best
        if n == 'replace':
            # The checks run in the order of replaceFunc(): an empty pattern wins over a NULL replacement.
            if a[0] is None or a[1] is None:
                return None
            if values.text(a[1]) == b'':
                return a[0]
            if a[2] is None:
                return None
            return self._replace_bounded(values.text(a[0]), values.text(a[1]), values.text(a[2]))
        if n in ('printf', 'format'):
            if (a[0] if a else None) is None:
                return None
            return sql_printf.format(values.text(a[0]), a[1:])
        if n == 'quote':
            return sql_printf.quote(a[0])
        if n == 'char':
            out = b''
            for x in a:
                cp = 0 if x is None else self._int_cast(x)
                if cp < 0 or cp > 0x10FFFF:
                    cp = 0xFFFD
                out += self._utf8(cp)
            _check_size(len(out))
            return out
        if n == 'unicode':
            if a[0] is None:
                return None
            s = values.text(a[0])
            return None if s == b'' else self._codepoint(s)
        if n == 'zeroblob':
            if a[0] is None:
                return None
            length = max(0, self._int_cast(a[0]))
            _check_size(length)
            return Blob(b'\0' * length)
        if n == 'randomblob':
            if a[0] is None:
                return None
            length = max(1, self._int_cast(a[0]))
            _check_size(length)
            return Blob(os.urandom(length))
        if n == 'random':
            return _RNG.randint(INT_MIN, INT_MAX)
        if n in ('last_insert_rowid', 'changes', 'total_changes'):
            return 0 if Evaluator.context is None else Evaluator.context(n)
        if n == 'sqlite_version':
            return b'3.40.1'
        if n in ('likely', 'unlikely', 'likelihood'):
            return a[0]
        if n == 'concat':
            # Not in SQLite 3.40.1: as in SQLite 3.44 and later, NULL arguments count as empty text.
            out = b''
            for x in a:
                if x is not None:
                    out += values.text(x)
                _check_size(len(out))
            return out
        if n == 'instr':
            if a[0] is None or a[1] is None:
                return None
            blobs = isinstance(a[0], Blob) and isinstance(a[1], Blob)
            hay = values.text(a[0])
            need = values.text(a[1])
            if need == b'':
                return 1
            at = hay.find(need)
            if at < 0:
                return 0
            return at + 1 if blobs else at - len(_CONTINUATION.findall(hay[:at])) + 1
        if n == 'glob':
            if a[0] is None or a[1] is None:
                return None
            return int(self._glob(values.text(a[1]), values.text(a[0])))
        if n == 'like':
            # PHP's ($a[2] ?? 0) === null is never true: a NULL escape means no escape.
            if a[0] is None or a[1] is None:
                return None
            esc = values.text(a[2]) if len(a) > 2 and a[2] is not None else None
            if esc is not None and len(self._characters(esc)) != 1:
                raise SqlError('ESCAPE expression must be a single character')
            return int(self._like(values.text(a[1]), values.text(a[0]), None if esc is None else esc.lower()))
        if n in ('date', 'time', 'datetime', 'julianday', 'unixepoch'):
            from . import sqldate
            return getattr(sqldate, n)(a)
        if n in ('current_timestamp', 'current_date', 'current_time'):
            from . import sqldate
            return getattr(sqldate, {'current_timestamp': 'datetime', 'current_date': 'date', 'current_time': 'time'}[n])([])
        if n == 'strftime':
            if a[0] is None:
                return None
            from . import sqldate
            return sqldate.strftime(values.text(a[0]), a[1:])
        if n in MATH:
            return self._math(n, a)
        return _NOT_SPECIAL

    # The math functions of SQLite's SQLITE_ENABLE_MATH_FUNCTIONS build; a non-numeric argument or a
    # domain error gives NULL.
    def _math(self, n, a):
        if n == 'pi':
            return math.pi
        for x in a:
            if x is None:
                return None
        nums = []
        for x in a:
            # sqlite3_value_numeric_type(): text counts only when all of it is a number; a blob never does.
            if isinstance(x, Blob) or (isinstance(x, bytes) and values.number(x) is None):
                return None
            nums.append(values.number(x))
        x = float(nums[0])
        if n == 'sign':
            r = 1 if nums[0] > 0 else (-1 if nums[0] < 0 else 0)
        elif n in ('ceil', 'ceiling'):
            r = nums[0] if isinstance(nums[0], int) else _ceil(x)
        elif n == 'floor':
            r = nums[0] if isinstance(nums[0], int) else _floor(x)
        elif n == 'trunc':
            r = nums[0] if isinstance(nums[0], int) else (_ceil(x) if x < 0 else _floor(x))
        elif n == 'sqrt':
            r = None if x < 0 else _c(math.sqrt, x)
        elif n == 'exp':
            r = _c(math.exp, x)
        elif n == 'ln':
            r = None if x <= 0 else _c(math.log, x)
        elif n == 'log10':
            r = None if x <= 0 else _c(math.log10, x)
        elif n == 'log2':
            r = None if x <= 0 else _c(math.log2, x)
        elif n == 'log':
            if len(nums) > 1:
                if x <= 0 or nums[1] <= 0 or x == 1.0:
                    r = None
                else:
                    r = _c(math.log, float(nums[1])) / _c(math.log, x)
            else:
                r = None if x <= 0 else _c(math.log10, x)
        elif n in ('pow', 'power'):
            r = _c(math.pow, x, float(nums[1]))
            r = None if math.isnan(r) else r
        elif n == 'mod':
            r = None if float(nums[1]) == 0.0 else _c(math.fmod, x, float(nums[1]))
        elif n == 'sin':
            r = _c(math.sin, x)
        elif n == 'cos':
            r = _c(math.cos, x)
        elif n == 'tan':
            r = _c(math.tan, x)
        elif n == 'asin':
            r = None if x < -1 or x > 1 else _c(math.asin, x)
        elif n == 'acos':
            r = None if x < -1 or x > 1 else _c(math.acos, x)
        elif n == 'atan':
            r = math.atan(x)
        elif n == 'atan2':
            r = math.atan2(x, float(nums[1]))
        elif n == 'sinh':
            r = _c(math.sinh, x)
        elif n == 'cosh':
            r = _c(math.cosh, x)
        elif n == 'tanh':
            r = math.tanh(x)
        elif n == 'degrees':
            r = (x / math.pi) * 180.0
        else:
            r = (x / 180.0) * math.pi
        return None if isinstance(r, float) and (math.isnan(r) or math.isinf(r)) else r

    # A correlated subquery: the hook runs the query once per distinct set of outer values.
    def _correlated(self, e, row):
        vals = []
        affinities = []
        collations = []
        for ref in e[3]:
            vals.append(self.value(ref, row))
            affinities.append(self._affinity(ref))
            collations.append([True, self.collation_of(ref)] if self.decides_collation(ref) else None)
        if Evaluator.subquery is None:
            raise SqlError('Unsupported subquery here')
        res = list(Evaluator.subquery(e, vals, affinities, collations))
        res += [None] * (4 - len(res))
        kind, result, aff, coll = res[:4]
        if kind == 'in':
            items = [['resolved', v, aff] for v in result]
            node = ['inselect', e[4], items, e[5], coll]
            if len(e) > 8:
                node += [None, e[8]]
            return self._in(node, row)
        return result

    def _absolute(self, v):
        if isinstance(v, (bytes, Blob)):
            return abs(float(values.number(v, True)))
        if v == INT_MIN and isinstance(v, int):
            raise SqlError('Integer overflow')
        return abs(v)

    def _trim_text(self, s, chars, n):
        members = set(self._characters(chars))
        a = self._characters(s)
        lo = 0
        hi = len(a)
        if n != 'rtrim':
            while lo < hi and a[lo] in members:
                lo += 1
        if n != 'ltrim':
            while hi > lo and a[hi - 1] in members:
                hi -= 1
        return b''.join(a[lo:hi])

    # Port of SQLite 3.40.1 src/func.c substrFunc (public domain).
    # SQLite 3.40.1 reads both position arguments as signed 32-bit integers.
    def _int32(self, v):
        n = self._int_cast(v) & 0xFFFFFFFF
        return n - 0x100000000 if n >= 0x80000000 else n

    def _substring(self, v, a):
        blob = isinstance(v, Blob)
        chars = None if blob else self._characters(values.text(v).split(b'\0', 1)[0])
        length_all = len(v.bytes) if blob else len(chars)
        p1 = self._int32(a[1])
        p2 = self._int32(a[2]) if len(a) > 2 else 1000000000
        negative = False
        if p2 < 0:
            p2 = -p2
            negative = True
        if p1 < 0:
            p1 += length_all
            if p1 < 0:
                p2 = max(0, p2 + p1)
                p1 = 0
        elif p1 > 0:
            p1 -= 1
        elif p2 > 0:
            p2 -= 1
        if negative:
            p1 -= p2
            if p1 < 0:
                p2 += p1
                p1 = 0
        start = min(length_all, p1)
        length = max(0, min(p2, length_all - p1))
        if blob:
            return Blob(v.bytes[start:start + length])
        return b''.join(chars[start:start + length])
