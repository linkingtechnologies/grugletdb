"""SQL parser (port of src/Sql/Parser.php): statement bytes to the compact list/dict AST."""
import copy
import json
import re

from .functions import AGGREGATES
from .lexer import Lexer, raw, text
from .values import SqlError, literal
from ..storage.instant import parse as parse_instant

NO_AS_OF = ('sqlite_master', 'sqlite_schema', 'sqlite_temp_master', 'sqlite_temp_schema', 'sqlite_sequence')

INT_MIN = -(1 << 63)
INT_MAX = (1 << 63) - 1

_UP = {c: c - 32 for c in range(97, 123)}
_LOW = {c: c + 32 for c in range(65, 91)}


def ascii_upper(s):
    return s.translate(_UP)


def ascii_lower(s):
    return s.translate(_LOW)


def php_trim(s, chars=' \n\r\t\v\0'):
    return s.strip(chars)


NOT_AN_ALIAS = (
    'FROM', 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'OFFSET', 'UNION', 'INTERSECT', 'EXCEPT', 'ON', 'AND',
    'OR', 'NOT', 'IS', 'IN', 'BETWEEN', 'LIKE', 'ISNULL', 'NOTNULL', 'COLLATE', 'GLOB', 'REGEXP', 'MATCH', 'ESCAPE',
    'WINDOW', 'OVER', 'FILTER', 'NULLS', 'RETURNING', 'AS'
)
UNSUPPORTED = (
    'RETURNING', 'REGEXP', 'MATCH', 'WINDOW', 'OVER', 'FILTER', 'NULLS', 'RIGHT', 'FULL', 'NATURAL', 'USING'
)
PREC = {
    'OR': 1,
    'AND': 2,
    '=': 4,
    '==': 4,
    '!=': 4,
    '<>': 4,
    'IS': 4,
    'IN': 4,
    'BETWEEN': 4,
    'LIKE': 4,
    'GLOB': 4,
    'ISNULL': 4,
    'NOTNULL': 4,
    'NOT': 4,
    '<': 5,
    '>': 5,
    '<=': 5,
    '>=': 5,
    '&': 7,
    '|': 7,
    '<<': 7,
    '>>': 7,
    '+': 8,
    '-': 8,
    '*': 9,
    '/': 9,
    '%': 9,
    '||': 10
}


class Parser:
    def __init__(self, sql, quantified=False, time_travel=True):
        self.quantified = quantified
        self.time_travel = time_travel
        # FOR SYSTEM_TIME AS OF clauses by their text, the plain tables read without one, and the CTE names.
        self.asof = {}
        self.plain = set()
        self.ctes = set()
        self.spelled = ''
        self.slot = 0
        self.named = {}
        self.used = {}
        self.depth = 0
        self.tokens = 0
        self.last_end = 0
        self.subqueries = 0
        self.sql = sql
        if len(sql) > 1048576 or b'\0' in sql:
            raise SqlError('Invalid SQL length or NUL')
        self.lexer = Lexer(sql)
        self.t = self.lexer.scan()

    def sub(self, start, end):
        return text(self.sql[start:end])

    def take(self):
        self.tokens += 1
        if self.tokens > 32768:
            raise SqlError('SQL token budget exceeded')
        t = self.t
        self.last_end = t[3]
        self.t = self.lexer.scan()
        return t

    def token(self):
        return ascii_upper(self.t[1]) if self.t[0] in ('word', 'op') else ''

    def at(self, s):
        return self.token() == s

    def eat(self, s):
        if not self.at(s):
            return False
        self.take()
        return True

    def need(self, s):
        if not self.eat(s):
            raise SqlError('Expected ' + s + '; got ' + self.t[1])

    def name(self):
        if self.t[0] not in ('word', 'ident'):
            raise SqlError('Expected identifier')
        n = self.take()[1]
        if n == '' or '\0' in n:
            raise SqlError('Invalid identifier')
        self.spelled = n
        return ascii_lower(n)

    def spelled_list(self):
        self.need('(')

        def f():
            self.name()
            return self.spelled
        names = self.list_(f)
        self.need(')')
        return names

    def list_(self, f):
        a = []
        while True:
            a.append(f())
            if not self.eat(','):
                break
        return a

    def name_list(self):
        self.need('(')
        names = self.list_(lambda: self.name())
        self.need(')')
        return names

    def param(self, s):
        if s == '?':
            self.slot += 1
            i = self.slot
        elif s[0] == '?':
            i = min(int(s[1:]), INT_MAX)
            self.slot = max(i, self.slot)
        else:
            i = self.named.get(s)
            if i is None:
                self.slot += 1
                i = self.named[s] = self.slot
        if i < 1 or i > 32766:
            raise SqlError('Parameter index out of range')
        self.used[i] = True
        return i

    def operand(self):
        x = self.primary()
        while self.eat('COLLATE'):
            x = ['collate', x, ascii_upper(self.name())]
        return x

    def subselect(self):
        self.subqueries += 1
        if self.subqueries > 256:
            raise SqlError('Subquery limit')
        if self.eat('WITH'):
            return self.with_select()
        if self.eat('VALUES'):
            return self.select_body(True)
        self.need('SELECT')
        return self.select_body()

    def primary(self):
        op = self.token()
        if op in ('+', '-', '~', 'NOT'):
            self.take()
            if op == '-' and self.t[0] == 'int' and self.t[1] == '9223372036854775808':
                self.take()
                return ['lit', INT_MIN]
            return ['unary', op, self.expr(3 if op == 'NOT' else 11)]
        if self.eat('CAST'):
            self.need('(')
            e = self.expr()
            self.need('AS')
            type_ = ''
            while self.t[0] in ('word', 'ident'):
                type_ += ('' if type_ == '' else ' ') + ascii_upper(self.take()[1])
            if type_ == '':
                raise SqlError('Expected CAST type')
            if self.eat('('):
                self.literal_size()
                if self.eat(','):
                    self.literal_size()
                self.need(')')
            self.need(')')
            return ['cast', e, type_]
        if self.eat('CASE'):
            return self.case_expression()
        if self.eat('EXISTS'):
            self.need('(')
            q = self.subselect()
            self.need(')')
            return ['subquery', 'exists', q]
        if self.eat('('):
            if self.at('SELECT') or self.at('WITH') or self.at('VALUES'):
                q = self.subselect()
                self.need(')')
                return ['subquery', 'scalar', q]
            e = self.expr()
            if self.at(','):
                items = [e]
                while self.eat(','):
                    items.append(self.expr())
                self.need(')')
                return ['row', items]
            self.need(')')
            return e
        if self.eat('NULL'):
            return ['lit', None]
        for keyword in ('CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME'):
            if self.eat(keyword):
                return ['call', keyword.lower(), []]
        if self.eat('TRUE'):
            return ['bool', 1]
        if self.eat('FALSE'):
            return ['bool', 0]
        kind, v = self.t[0], self.t[1]
        if kind in ('int', 'real', 'text', 'blob'):
            self.take()
            return ['literal', kind, v]
        if kind == 'bind':
            self.take()
            return ['param', self.param(v)]
        name = self.name()
        if self.eat('('):
            args = []
            if self.eat('*'):
                args = [['star']]
                self.need(')')
            elif self.eat(')'):
                if name == 'count':
                    args = [['star']]
            else:
                distinct = self.eat('DISTINCT')
                args = self.list_(lambda: self.expr())
                self.need(')')
                if distinct:
                    return self.filtered(['call', name, args, True])
            return self.filtered(['call', name, args])
        if self.eat('.'):
            if self.eat('*'):
                return ['qstar', name]
            return ['qualified', name, self.name()]
        return ['col', name]

    def filtered(self, call):
        if not self.at('FILTER'):
            return call
        self.take()
        self.need('(')
        self.need('WHERE')
        when = self.expr()
        self.need(')')
        name = call[1]
        if name not in AGGREGATES or (name in ('min', 'max') and len(call[2]) != 1):
            raise SqlError('FILTER may not be used with non-aggregate ' + name + '()')
        # An empty argument list reads a missing PHP array element, which is null.
        first = call[2][0] if call[2] else None
        value = ['literal', 'int', '1'] if first is not None and first[0] == 'star' else first
        case = ['case', None, [[when, value]], None]
        if call[2]:
            call[2][0] = case
        else:
            call[2].append(case)
        return call

    def case_expression(self):
        base = None if self.at('WHEN') else self.expr()
        arms = []
        self.need('WHEN')
        while True:
            when = self.expr()
            self.need('THEN')
            arms.append([when, self.expr()])
            if not self.eat('WHEN'):
                break
        else_ = self.expr() if self.eat('ELSE') else None
        self.need('END')
        return ['case', base, arms, else_]

    def expr(self, min_=1):
        self.depth += 1
        if self.depth > 100:
            raise SqlError('Expression nesting limit')
        try:
            x = self.operand()
            chain = 0
            while True:
                p = PREC.get(self.token(), 0)
                if p < min_:
                    break
                chain += 1
                if chain > 100:
                    raise SqlError('Expression operator limit')
                op = ascii_upper(self.take()[1])
                neg = False
                if op == 'ISNULL' or op == 'NOTNULL':
                    x = ['binary', 'IS' if op == 'ISNULL' else 'IS NOT', x, ['lit', None]]
                    continue
                if op == 'NOT':
                    neg = True
                    op = self.token()
                    if op == 'NULL':
                        self.take()
                        x = ['binary', 'IS NOT', x, ['lit', None]]
                        continue
                    if op not in ('IN', 'BETWEEN', 'LIKE', 'GLOB'):
                        raise SqlError('Unsupported NOT operator')
                    self.take()
                if op == 'IS':
                    if self.eat('NOT'):
                        op = self.need_from('IS') if self.eat('DISTINCT') else 'IS NOT'
                    elif self.eat('DISTINCT'):
                        op = self.need_from('IS NOT')
                if op == 'IN':
                    self.need('(')
                    if self.at('SELECT') or self.at('WITH') or self.at('VALUES'):
                        q = self.subselect()
                        self.need(')')
                        x = self.row_in(x[1], q, neg) if x[0] == 'row' else ['inquery', x, q, neg]
                        continue
                    ys = [] if self.eat(')') else self.list_(lambda: self.expr())
                    if ys:
                        self.need(')')
                    if x[0] == 'row':
                        any_ = None
                        for y in ys:
                            eq = self.row_compare('=', x, y)
                            any_ = eq if any_ is None else ['binary', 'OR', any_, eq]
                        if any_ is None:
                            any_ = ['bool', 0]
                        x = ['unary', 'NOT', any_] if neg else any_
                        continue
                    x = ['in', x, ys, neg]
                    continue
                if op == 'BETWEEN':
                    a = self.expr(p + 1)
                    self.need('AND')
                    b = self.expr(p + 1)
                    if x[0] == 'row':
                        both = ['binary', 'AND', self.row_compare('>=', x, a), self.row_compare('<=', x, b)]
                        x = ['unary', 'NOT', both] if neg else both
                        continue
                    x = ['between', x, a, b, neg]
                    continue
                if (self.quantified and op in ('=', '==', '<>', '!=', '<', '>', '<=', '>=')
                        and self.token() in ('ALL', 'ANY', 'SOME')):
                    if x[0] == 'row':
                        raise SqlError('Unsupported quantified row comparison')
                    all_ = self.take()[1].upper() == 'ALL'
                    self.need('(')
                    if not self.at('SELECT') and not self.at('WITH') and not self.at('VALUES'):
                        raise SqlError('Quantified comparison needs a subquery')
                    q = self.subselect()
                    self.need(')')
                    cmp_ = '=' if op == '==' else ('<>' if op == '!=' else op)
                    x = ['inquery', x, q, False, [cmp_, all_]]
                    continue
                y = self.expr(p + 1)
                if (op == 'LIKE' or op == 'GLOB') and self.eat('ESCAPE'):
                    x = ['escape', op, x, y, self.expr(p + 1), neg]
                    continue
                if x[0] == 'row' or y[0] == 'row':
                    x = self.row_compare('NOT ' + op if neg else op, x, y)
                    continue
                x = ['binary', 'NOT ' + op if neg else op, x, y]
            return x
        finally:
            self.depth -= 1

    def row_compare(self, op, a, b):
        if a[0] != 'row' or b[0] != 'row' or len(a[1]) != len(b[1]):
            raise SqlError('Row value misused')
        l, r = a[1], b[1]
        n = len(l)

        def join(each, glue):
            x = ['binary', each, l[0], r[0]]
            for i in range(1, n):
                x = ['binary', glue, x, ['binary', each, l[i], r[i]]]
            return x
        if op in ('=', '=='):
            return join('=', 'AND')
        if op in ('<>', '!='):
            return join('<>', 'OR')
        if op == 'IS':
            return join('IS', 'AND')
        if op == 'IS NOT':
            return join('IS NOT', 'OR')
        if op in ('<', '<=', '>', '>='):
            strict = op[0]
            x = ['binary', op, l[n - 1], r[n - 1]]
            for i in range(n - 2, -1, -1):
                x = ['binary', 'OR', ['binary', strict, l[i], r[i]],
                     ['binary', 'AND', ['binary', '=', l[i], r[i]], x]]
            return x
        raise SqlError('Row value misused')

    def row_in(self, left, query, neg):
        names = []
        match = None
        for i, item in enumerate(left):
            names.append('__c' + str(i))
            eq = ['binary', '=', item, ['col', '__c' + str(i)]]
            match = eq if match is None else ['binary', 'AND', match, eq]
        outer = Parser(('WITH __r(' + ', '.join(names) + ') AS (SELECT 1) SELECT CASE WHEN sum(__m IS 1) > 0 THEN 1 '
                        'WHEN sum(__m IS NULL) > 0 THEN NULL ELSE 0 END FROM (SELECT 0 AS __m FROM __r)').encode()).parse()
        outer['source']['query']['cols'][0][0] = match
        outer['with'][0][2] = query
        x = ['subquery', 'scalar', outer]
        return ['unary', 'NOT', x] if neg else x

    def need_from(self, op):
        self.need('FROM')
        return op

    def column(self):
        label = self.t[1]
        name = self.name()
        type_ = ''
        type_from = self.t[2]
        while self.t[0] in ('word', 'ident') and self.token() not in (
                'PRIMARY', 'NOT', 'NULL', 'DEFAULT', 'UNIQUE', 'CHECK', 'REFERENCES', 'COLLATE', 'GENERATED',
                'CONSTRAINT', 'AUTOINCREMENT'):
            type_ += ('' if type_ == '' else ' ') + ascii_upper(self.take()[1])
        if self.eat('('):
            self.literal_size()
            if self.eat(','):
                self.literal_size()
            self.need(')')
            type_ += '(...)'
        type_text = '' if type_ == '' else php_trim(self.sub(type_from, self.last_end))
        if ascii_upper(php_trim(type_text, '"`[]\'')) in ('ANY', 'BLOB', 'INT', 'INTEGER', 'REAL', 'TEXT'):
            type_text = ascii_upper(php_trim(type_text, '"`[]\''))
        pk = False
        auto = False
        nn = False
        unique = False
        primary = False
        default = ['lit', None]
        checks = []
        check_text = []
        foreign = []
        collate = None
        default_text = None
        constraint = None
        while True:
            if self.eat('CONSTRAINT'):
                self.name()
                constraint = self.spelled
                continue
            if self.at('CHECK'):
                c, ct = self.check_constraint(constraint)
                checks.append(c)
                check_text.append(ct)
                constraint = None
                continue
            constraint = None
            if self.eat('PRIMARY'):
                self.need('KEY')
                if not self.eat('ASC'):
                    self.eat('DESC')
                if pk or primary:
                    raise SqlError('Multiple primary keys')
                if type_ == 'INTEGER':
                    pk = True
                    auto = self.eat('AUTOINCREMENT')
                else:
                    primary = True
                    if self.at('AUTOINCREMENT'):
                        raise SqlError('AUTOINCREMENT requires INTEGER PRIMARY KEY')
            elif self.eat('NOT'):
                self.need('NULL')
                nn = True
            elif self.eat('UNIQUE'):
                unique = True
            elif self.eat('COLLATE'):
                collate = ascii_upper(self.name())
            elif self.at('NULL'):
                self.take()
            elif self.at('REFERENCES'):
                foreign.append(self.foreign_constraint(name))
            elif self.eat('DEFAULT'):
                if self.eat('('):
                    start = self.t[2]
                    default = self.expr()
                    default_text = self.sub(start, self.last_end)
                    self.need(')')
                else:
                    start = self.t[2]
                    default = self.operand()
                    default_text = self.sub(start, self.last_end)
                if default[0] not in ('lit', 'literal', 'unary', 'bool', 'call', 'binary', 'case', 'cast'):
                    raise SqlError('Only literal defaults supported')
            else:
                break
        return {
            'name': name,
            'label': label,
            'type': type_,
            'typeText': type_text,
            'pk': pk,
            'autoincrement': auto,
            'notnull': nn,
            'unique': unique,
            'primary': primary,
            'default': default,
            'defaultText': default_text,
            'checks': checks,
            'checkText': check_text,
            'foreign': foreign,
            'collate': collate
        }

    def check_constraint(self, name):
        self.need('CHECK')
        start = self.t[2] + 1
        self.need('(')
        e = self.expr()
        end = self.t[2]
        self.need(')')
        return [e, name if name is not None else php_trim(self.sub(start, end))]

    def foreign_constraint(self, column=None):
        if column is None:
            self.need('FOREIGN')
            self.need('KEY')
            self.need('(')
            column = self.name()
            self.need(')')
        self.need('REFERENCES')
        table = self.name()
        label = self.spelled
        parent = parent_label = None
        if self.eat('('):
            parent = self.name()
            parent_label = self.spelled
            self.need(')')
        actions = {}
        while self.eat('ON'):
            event = self.token()
            if event not in ('DELETE', 'UPDATE') or event in actions:
                raise SqlError('Unsupported foreign key action')
            self.take()
            if self.eat('NO'):
                self.need('ACTION')
                action = 'NO ACTION'
            elif self.eat('CASCADE'):
                action = 'CASCADE'
            elif self.eat('SET'):
                self.need('NULL')
                action = 'SET NULL'
            else:
                raise SqlError('Unsupported foreign key action')
            actions[event] = action
        return {'column': column, 'table': table, 'parent': parent, 'actions': actions, 'label': label,
                'parentLabel': parent_label}

    def upsert_clause(self):
        self.need('ON')
        self.need('CONFLICT')
        target = None
        if self.eat('('):
            target = self.list_(lambda: self.name())
            self.need(')')
        self.need('DO')
        if self.eat('NOTHING'):
            return {'target': target, 'sets': [], 'where': None}
        self.need('UPDATE')
        self.need('SET')

        def f():
            n = self.name()
            self.need('=')
            return [n, self.expr()]
        sets = self.list_(f)
        where = self.expr() if self.eat('WHERE') else None
        return {'target': target, 'sets': sets, 'where': where}

    def pragma_value(self):
        sign = -1 if self.eat('-') else (1 if self.eat('+') else 1)
        kind, v = self.t[0], self.t[1]
        if kind not in ('int', 'real', 'text', 'ident', 'word'):
            raise SqlError('Invalid PRAGMA value')
        self.take()
        if kind == 'int':
            r = sign * literal('int', raw(v))
            return float(r) if isinstance(r, int) and not INT_MIN <= r <= INT_MAX else r
        if kind == 'real':
            return sign * float(v)
        return ascii_lower(v) if kind == 'word' else v

    def literal_size(self):
        if self.take()[0] != 'int':
            raise SqlError('Expected a numeric type size, for example VARCHAR(100)')

    def next_is_word(self, word):
        nxt = copy.copy(self.lexer).scan()
        return nxt[0] == 'word' and ascii_upper(nxt[1]) == word

    # FOR SYSTEM_TIME AS OF TIMESTAMP '<ISO 8601 with zone>' | SNAPSHOT '<manifest id>' | CHECKPOINT '<name>'
    def as_of(self):
        if not self.time_travel:
            raise SqlError('FOR SYSTEM_TIME AS OF is not supported by this SQL dialect')
        self.take()
        self.need('SYSTEM_TIME')
        self.need('AS')
        self.need('OF')
        kind = self.token()
        if kind not in ('TIMESTAMP', 'SNAPSHOT', 'CHECKPOINT'):
            raise SqlError('Expected TIMESTAMP, SNAPSHOT or CHECKPOINT after FOR SYSTEM_TIME AS OF')
        self.take()
        if self.t[0] != 'text':
            raise SqlError('Expected a quoted string after FOR SYSTEM_TIME AS OF ' + kind)
        value = self.take()[1]
        if kind == 'TIMESTAMP':
            value = parse_instant(value)
            if value is None:
                raise SqlError('Invalid TIMESTAMP in FOR SYSTEM_TIME AS OF: expected ISO 8601 with a time zone, '
                               'for example 2026-12-20T10:00:00Z')
        elif kind == 'SNAPSHOT':
            value = ascii_lower(value)
            if not re.fullmatch(r'[0-9a-f]{64}', value):
                raise SqlError('Invalid SNAPSHOT in FOR SYSTEM_TIME AS OF: expected a 64 digit hexadecimal manifest id')
        elif not re.fullmatch(r'[A-Za-z0-9_-]{1,64}', value):
            raise SqlError('Invalid CHECKPOINT name in FOR SYSTEM_TIME AS OF')
        return {'kind': kind.lower(), 'value': value}

    def source(self):
        query = None
        call = None
        if self.eat('('):
            query = self.subselect()
            self.need(')')
            self.subqueries += 1
            table = '(subquery ' + str(self.subqueries) + ')'
        else:
            table = self.name()
            if self.eat('.'):
                table = self.name()
            if self.at('('):
                self.take()
                args = [] if self.at(')') else self.list_(lambda: self.expr())
                self.need(')')
                call = [table, args]
                self.subqueries += 1
                table = '(' + table + ' ' + str(self.subqueries) + ')'
        if self.at('FOR') and self.next_is_word('SYSTEM_TIME'):
            if query is not None or call is not None:
                raise SqlError('FOR SYSTEM_TIME AS OF applies to tables and views only')
            asof = self.as_of()
            self.asof[json.dumps(asof, separators=(',', ':'))] = asof
        elif query is None and call is None and table not in NO_AS_OF and not table.startswith('pragma_'):
            self.plain.add(table)
        alias = self.name() if self.eat('AS') else None
        if (alias is None and self.t[0] in ('word', 'ident') and self.token() not in (
                'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS',
                'NATURAL', 'OUTER', 'ON', 'USING', 'UNION', 'INTERSECT', 'EXCEPT', 'WINDOW', 'INDEXED', 'NOT',
                'RETURNING')):
            alias = self.name()
        source = {'table': table, 'alias': alias if alias is not None else table}
        if query is not None:
            source['query'] = query
        if call is not None:
            source['call'] = call
        return source

    def joins(self):
        joins = []
        starts = ('JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS', ',', 'NATURAL') if self.quantified \
            else ('JOIN', 'INNER', 'LEFT', 'CROSS', ',')
        while self.token() in starts:
            kind = 'inner'
            natural = False
            # NATURAL and USING are resolved against the table columns when the SELECT runs; only the dialect
            # frontend (flag on) produces them.
            if self.token() == 'NATURAL':
                self.take()
                natural = True
            if not natural and self.eat(','):
                source = self.source()
                source.update({'kind': 'cross', 'on': None, 'comma': True})
                joins.append(source)
                if len(joins) > 63 or (len(joins) > 8 and any(not j.get('comma') for j in joins)):
                    raise SqlError('JOIN limit')
                continue
            if self.eat('LEFT'):
                kind = 'left'
                self.eat('OUTER')
            elif self.quantified and (self.at('RIGHT') or self.at('FULL')):
                kind = ascii_lower(self.take()[1])
                self.eat('OUTER')
            elif self.eat('CROSS'):
                if natural:
                    raise SqlError('NATURAL CROSS JOIN is not valid')
                kind = 'cross'
            else:
                self.eat('INNER')
            self.need('JOIN')
            source = self.source()
            extra = {}
            if natural:
                extra['natural'] = True
            elif self.quantified and self.eat('USING'):
                if kind == 'cross':
                    raise SqlError('CROSS JOIN cannot have USING')
                names = self.name_list()
                if len({ascii_lower(n) for n in names}) != len(names):
                    raise SqlError('Duplicate column in USING')
                extra['using'] = names

            on = None if extra or not self.eat('ON') else self.expr()
            source.update({'kind': kind, 'on': on})
            source.update(extra)
            joins.append(source)
            if len(joins) > 8:
                raise SqlError('JOIN limit')
        return joins

    def column_alias(self):
        as_ = self.eat('AS')
        if self.t[0] in ('text', 'ident') and self.t[1] == '':
            self.take()
            self.spelled = ''
            return ''
        if self.t[0] == 'text':
            self.t[0] = 'ident'
            return self.name()
        if as_:
            return self.name()
        if self.t[0] == 'ident':
            return self.name()
        if self.t[0] != 'word' or self.token() in NOT_AN_ALIAS:
            return None
        return self.name()

    def select_core(self):
        distinct = self.eat('DISTINCT')
        if not distinct:
            self.eat('ALL')

        def f():
            start = self.t[2]
            e = ['star'] if self.eat('*') else self.expr()
            text_ = '' if e[0] == 'star' else php_trim(self.sub(start, self.last_end))
            alias = self.column_alias()
            return [e, alias, text_, None if alias is None else self.spelled]
        cols = self.list_(f)
        source = self.source() if self.eat('FROM') else None
        table = source['table'] if source is not None else None
        joins = [] if source is None else self.joins()
        where = self.expr() if self.eat('WHERE') else None
        group = []
        if self.eat('GROUP'):
            self.need('BY')
            group = self.list_(lambda: self.expr())
        having = self.expr() if self.eat('HAVING') else None
        return {'table': table, 'source': source, 'joins': joins, 'group': group, 'having': having, 'cols': cols,
                'where': where, 'distinct': distinct}

    def values_rows(self):
        def f():
            self.need('(')
            row = self.list_(lambda: self.expr())
            self.need(')')
            return row
        return self.list_(f)

    def values_core(self, row):
        cols = []
        for i, e in enumerate(row):
            cols.append([e, 'column' + str(i + 1), '', None])
        return {
            'table': None,
            'source': None,
            'joins': [],
            'group': [],
            'having': None,
            'cols': cols,
            'where': None,
            'distinct': False
        }

    def branch(self):
        return {
            'order': [],
            'limit': None,
            'offset': None,
            'compound': [],
            'with': [],
            'op': 'select'
        }

    def select_body(self, values=False):
        compound = []
        if values:
            rows = self.values_rows()
            core = self.values_core(rows[0])
            for row in rows[1:]:
                if len(row) != len(rows[0]):
                    raise SqlError('All VALUES must have the same number of terms')
                compound.append([True, {**self.values_core(row), **self.branch()}, 'union'])
        else:
            core = self.select_core()
        while self.token() in ('UNION', 'INTERSECT', 'EXCEPT'):
            kind = ascii_lower(self.take()[1])
            all_ = kind == 'union' and self.eat('ALL')
            # UNION CORRESPONDING [BY (columns)]: only the dialect frontend (flag on) produces it.
            by = None
            if self.quantified and self.eat('CORRESPONDING'):
                by = []
                if self.eat('BY'):
                    self.need('(')
                    by = self.list_(lambda: self.name())
                    self.need(')')
            if self.eat('VALUES'):
                rows = self.values_rows()
                if len(rows) != 1:
                    raise SqlError('A compound VALUES branch must have one row')
                branch = self.values_core(rows[0])
            else:
                self.need('SELECT')
                branch = self.select_core()
            compound.append([all_, {**branch, **self.branch()}, kind] + ([] if by is None else [by]))
            if len(compound) > 63:
                raise SqlError('Compound SELECT limit exceeded')
        order = []
        if self.eat('ORDER'):
            self.need('BY')

            def f():
                e = self.expr()
                dir_ = -1 if self.eat('DESC') else 1
                if dir_ == 1:
                    self.eat('ASC')
                return [e, dir_]
            order = self.list_(f)
        limit = None
        offset = None
        if self.eat('LIMIT'):
            limit = self.expr()
            if self.eat('OFFSET'):
                offset = self.expr()
            elif self.eat(','):
                offset = limit
                limit = self.expr()
        return {**core, 'order': order, 'limit': limit, 'offset': offset, 'compound': compound, 'with': [],
                'op': 'select'}

    def with_select(self):
        recursive, with_ = self.with_clause()
        if self.eat('VALUES'):
            s = self.select_body(True)
        elif self.eat('SELECT'):
            s = self.select_body()
        else:
            raise SqlError('WITH is only supported before SELECT, VALUES, INSERT, UPDATE or DELETE')
        s['with'] = with_
        s['recursive'] = recursive
        return s

    def with_clause(self):
        recursive = self.eat('RECURSIVE')

        def f():
            name = self.name()
            self.ctes.add(name)
            columns = self.spelled_list() if self.at('(') else None
            self.need('AS')
            if self.eat('NOT'):
                self.need('MATERIALIZED')
            else:
                self.eat('MATERIALIZED')
            self.need('(')
            query = self.subselect()
            self.need(')')
            return [name, columns, query]
        with_ = self.list_(f)
        if len(with_) > 32:
            raise SqlError('WITH limit exceeded')
        return [recursive, with_]

    def if_exists(self, create):
        if_ = self.eat('IF')
        if if_:
            if create:
                self.need('NOT')
            self.need('EXISTS')
        return if_

    def set_list(self):
        def f():
            n = self.name()
            self.need('=')
            return [n, self.expr()]
        return self.list_(f)

    def parse(self):
        op = self.token()
        self.take()
        with_ = None
        while True:
            restart = False
            while True:
                if op == 'CREATE':
                    unique = self.eat('UNIQUE')
                    if not unique and self.eat('VIEW'):
                        if_ = self.if_exists(True)
                        start = self.t[2]
                        name = self.name()
                        label = self.spelled
                        cols = self.spelled_list() if self.at('(') else None
                        self.need('AS')
                        body_start = self.t[2]
                        self.subselect()
                        s = {
                            'op': 'create_view',
                            'name': name,
                            'label': label,
                            'if': if_,
                            'cols': cols,
                            'text': self.sub(start, self.last_end),
                            'body': self.sub(body_start, self.last_end)
                        }
                        break
                    if unique or self.at('INDEX'):
                        self.need('INDEX')
                        if_ = self.if_exists(True)
                        start = self.t[2]
                        index = self.name()
                        label = self.spelled
                        self.need('ON')
                        table = self.name()
                        self.need('(')
                        cols = []
                        collations = []
                        while True:
                            cols.append(self.name())
                            collations.append(ascii_upper(self.name()) if self.eat('COLLATE') else None)
                            if not self.eat('ASC'):
                                self.eat('DESC')
                            if not self.eat(','):
                                break
                        self.need(')')
                        text_ = self.sub(start, self.last_end)
                        s = {'index': index, 'label': label, 'table': table, 'cols': cols, 'collations': collations,
                             'unique': unique, 'if': if_, 'text': text_, 'op': 'create_index'}
                        break
                    self.need('TABLE')
                    if_ = self.if_exists(True)
                    start = self.t[2]
                    table = self.name()
                    label = self.spelled
                    name_text = self.sub(start, self.last_end)
                    if self.eat('AS'):
                        s = {'op': 'create_as', 'table': table, 'label': label, 'if': if_, 'text': name_text,
                             'query': self.subselect()}
                        break
                    self.need('(')
                    cols = []
                    checks = []
                    check_text = []
                    foreign = []
                    uniques = []
                    primary_key = None
                    while True:
                        constraint = None
                        if self.eat('CONSTRAINT'):
                            self.name()
                            constraint = self.spelled
                        if self.at('CHECK'):
                            c, ct = self.check_constraint(constraint)
                            checks.append(c)
                            check_text.append(ct)
                        elif self.at('FOREIGN'):
                            foreign.append(self.foreign_constraint())
                        elif self.eat('UNIQUE'):
                            uniques.append(self.name_list())
                        elif self.eat('PRIMARY'):
                            if primary_key is not None:
                                raise SqlError('Multiple primary keys')
                            self.need('KEY')
                            primary_key = self.name_list()
                            uniques.append(['primary key'])
                        else:
                            cols.append(self.column())
                        if not self.eat(','):
                            break
                    self.need(')')
                    without = False
                    strict = False
                    if self.at('WITHOUT') or self.at('STRICT'):
                        while True:
                            if not without and self.eat('WITHOUT'):
                                self.need('ROWID')
                                without = True
                            elif not strict and self.eat('STRICT'):
                                strict = True
                            else:
                                raise SqlError('Invalid table option')
                            if not self.eat(','):
                                break
                    text_ = self.sub(start, self.last_end)
                    if primary_key is not None:
                        for c in cols:
                            if c['pk'] or c['primary']:
                                raise SqlError('Multiple primary keys')
                        by_name = {c['name']: c['type'] for c in cols}
                        for n in primary_key:
                            if n not in by_name:
                                raise SqlError('Unknown primary key column: ' + n)
                        at = uniques.index(['primary key'])
                        if len(primary_key) == 1 and by_name[primary_key[0]] == 'INTEGER':
                            for c in cols:
                                if c['name'] == primary_key[0]:
                                    c['pk'] = True
                            del uniques[at]
                        else:
                            uniques[at] = primary_key
                    if not cols:
                        raise SqlError('Expected column')
                    if without:
                        has_key = primary_key is not None
                        for c in cols:
                            has_key = has_key or c['pk'] or c['primary']
                        if not has_key:
                            raise SqlError('PRIMARY KEY missing on table ' + table)
                        for c in cols:
                            if c['pk'] or c['primary'] or c['name'] in (primary_key or []):
                                c['notnull'] = True
                    s = {
                        'op': 'create',
                        'table': table,
                        'label': label,
                        'cols': cols,
                        'if': if_,
                        'checks': checks,
                        'checkText': check_text,
                        'foreign': foreign,
                        'uniques': uniques,
                        'primaryKey': primary_key,
                        'strict': strict,
                        'text': text_
                    }
                    break
                elif op == 'ALTER':
                    self.need('TABLE')
                    table = self.name()
                    if self.eat('RENAME'):
                        if self.eat('TO'):
                            to = self.name()
                            s = {'op': 'alter_rename', 'table': table, 'to': to, 'label': self.spelled}
                            break
                        self.eat('COLUMN')
                        from_ = self.name()
                        self.need('TO')
                        to = self.name()
                        s = {'op': 'alter_rename_column', 'table': table, 'from': from_, 'to': to,
                             'label': self.spelled}
                        break
                    if self.eat('DROP'):
                        self.eat('COLUMN')
                        s = {'op': 'alter_drop', 'table': table, 'column': self.name()}
                        break
                    self.need('ADD')
                    self.eat('COLUMN')
                    start = self.t[2]
                    column = self.column()
                    text_ = self.sub(start, self.last_end)
                    s = {'op': 'alter_add', 'table': table, 'column': column, 'text': text_}
                    break
                elif op == 'PRAGMA':
                    name = self.name()
                    if self.eat('.'):
                        name = self.name()
                    arg = None
                    value = None
                    if self.eat('='):
                        value = self.pragma_value()
                    elif self.eat('('):
                        arg = self.pragma_value()
                        self.need(')')
                    s = {'op': 'pragma', 'name': name, 'arg': arg, 'value': value}
                    break
                elif op == 'DROP':
                    if self.eat('INDEX'):
                        if_ = self.if_exists(False)
                        s = {'op': 'drop_index', 'index': self.name(), 'if': if_}
                        break
                    if self.eat('VIEW'):
                        if_ = self.if_exists(False)
                        s = {'op': 'drop_view', 'name': self.name(), 'if': if_}
                        break
                    self.need('TABLE')
                    if_ = self.if_exists(False)
                    s = {'op': 'drop', 'table': self.name(), 'if': if_}
                    break
                elif op == 'INSERT' or op == 'REPLACE':
                    replace = op == 'REPLACE'
                    ignore = False
                    if not replace and self.eat('OR'):
                        if self.eat('REPLACE'):
                            replace = True
                        elif self.eat('IGNORE'):
                            ignore = True
                        elif not self.eat('ABORT'):
                            raise SqlError('Only INSERT OR REPLACE, IGNORE and ABORT are supported')
                    self.need('INTO')
                    table = self.name()
                    cols = self.name_list() if self.at('(') else None
                    rows = []
                    query = None
                    if self.eat('SELECT'):
                        query = self.select_body()
                    elif self.eat('WITH'):
                        query = self.with_select()
                    else:
                        self.need('VALUES')

                        def f():
                            self.need('(')
                            a = self.list_(lambda: self.expr())
                            self.need(')')
                            return a
                        rows = self.list_(f)
                    upsert = self.upsert_clause() if self.at('ON') else None
                    if (replace or ignore) and upsert is not None:
                        raise SqlError('OR REPLACE and OR IGNORE cannot be combined with ON CONFLICT')
                    if ignore:
                        upsert = {'target': None, 'sets': [], 'where': None}
                    s = {
                        'op': 'insert',
                        'table': table,
                        'cols': cols,
                        'rows': rows,
                        'query': query,
                        'replace': replace,
                        'ignore': ignore,
                        'upsert': upsert
                    }
                    break
                elif op == 'UPDATE':
                    mode = 'abort'
                    if self.eat('OR'):
                        if self.eat('REPLACE'):
                            mode = 'replace'
                        elif self.eat('IGNORE'):
                            mode = 'ignore'
                        elif not self.eat('ABORT'):
                            raise SqlError('Only UPDATE OR REPLACE, IGNORE and ABORT are supported')
                    table = self.name()
                    self.need('SET')
                    sets = self.set_list()
                    s = {
                        'op': 'update',
                        'mode': mode,
                        'table': table,
                        'sets': sets,
                        'where': self.expr() if self.eat('WHERE') else None
                    }
                    break
                elif op == 'DELETE':
                    self.need('FROM')
                    s = {
                        'op': 'delete',
                        'table': self.name(),
                        'where': self.expr() if self.eat('WHERE') else None
                    }
                    break
                elif op == 'SELECT':
                    s = self.select_body()
                    break
                elif op == 'VALUES':
                    s = self.select_body(True)
                    break
                elif op == 'WITH':
                    recursive, list_ = self.with_clause()
                    if self.token() in ('INSERT', 'REPLACE', 'UPDATE', 'DELETE'):
                        with_ = [recursive, list_]
                        op = self.token()
                        self.take()
                        restart = True
                        break
                    if self.eat('VALUES'):
                        s = self.select_body(True)
                    elif self.eat('SELECT'):
                        s = self.select_body()
                    else:
                        raise SqlError('WITH is only supported before SELECT, VALUES, INSERT, UPDATE or DELETE')
                    s['with'] = list_
                    s['recursive'] = recursive
                    break
                elif op == 'ANALYZE':
                    s = {'op': 'analyze', 'table': self.name()}
                    break
                elif op == 'EXPLAIN':
                    self.need('QUERY')
                    self.need('PLAN')
                    self.need('SELECT')
                    s = self.select_body()
                    s['op'] = 'explain'
                    break
                elif op == 'BEGIN':
                    self.eat('DEFERRED')
                    self.eat('TRANSACTION')
                    s = {'op': 'begin'}
                    break
                elif op == 'SAVEPOINT':
                    s = {'op': 'savepoint', 'name': self.name()}
                    break
                elif op == 'RELEASE':
                    self.eat('SAVEPOINT')
                    s = {'op': 'release', 'name': self.name()}
                    break
                elif op in ('COMMIT', 'END', 'ROLLBACK'):
                    self.eat('TRANSACTION')
                    s = {'op': 'commit' if op == 'END' else op.lower()}
                    if op == 'ROLLBACK' and self.eat('TO'):
                        self.eat('SAVEPOINT')
                        s = {'op': 'rollback_to', 'name': self.name()}
                    break
                else:
                    raise SqlError('Unsupported statement: ' + op)
            if not restart:
                break
        if with_ is not None:
            s['with'] = with_[1]
            s['recursive'] = with_[0]
        self.eat(';')
        if self.t[0] != 'eof':
            if self.token() in UNSUPPORTED:
                raise SqlError(self.token() + ' is not supported')
            raise SqlError('Unsupported syntax near ' + self.t[1])
        stack = [[s, 0]]
        while stack:
            node, depth = stack.pop()
            if depth > 128:
                raise SqlError('SQL AST nesting limit')
            for child in (node.values() if isinstance(node, dict) else node):
                if isinstance(child, (list, dict)):
                    stack.append([child, depth + 1])
        extra = {}
        if self.asof:
            if s['op'] not in ('select', 'explain'):
                raise SqlError('FOR SYSTEM_TIME AS OF is only allowed in SELECT: a past snapshot is read-only')
            if self.plain - self.ctes:
                raise SqlError('FOR SYSTEM_TIME AS OF cannot be mixed with tables read at the current state: '
                               'give every table of the statement the same clause')
            extra['asof'] = list(self.asof.values())
        return {**s, **extra, 'slots': self.slot, 'named': self.named, 'used': list(self.used)}
