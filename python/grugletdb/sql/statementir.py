"""Transitional execution IR (port of src/Sql/StatementIR.php) and the SQLite dialect of src/Sql/Dialect.php."""
import copy
import re

from .lexer import Lexer
from .parser import Parser
from .strs import b, uc
from .values import SqlError

OPS = ('select', 'create', 'create_view', 'create_index', 'create_as', 'alter_rename', 'alter_rename_column',
       'alter_drop', 'alter_add', 'pragma', 'drop_index', 'drop_view', 'drop', 'insert', 'update', 'delete',
       'analyze', 'explain', 'begin', 'savepoint', 'release', 'commit', 'rollback', 'rollback_to')


class StatementIR:
    VERSION = 1

    def __init__(self, node):
        self.node = node

    @staticmethod
    def from_ast(node):
        slots = node.get('slots')
        used = node.get('used')
        if (node.get('op') not in OPS
                or not isinstance(slots, int) or isinstance(slots, bool) or slots < 0 or slots > 32766
                or not isinstance(node.get('named'), dict) or not isinstance(used, (list, dict))):
            raise SqlError('Invalid statement IR header')
        seen = {}
        for slot in (used.values() if isinstance(used, dict) else used):
            if not isinstance(slot, int) or slot < 1 or slot > slots or slot in seen:
                raise SqlError('Invalid statement IR slot')
            seen[slot] = True
        for name, slot in node['named'].items():
            if not isinstance(slot, int) or slot not in seen:
                raise SqlError('Invalid statement IR named binding')
        return StatementIR(node)

    def operation(self):
        return self.node['op']

    def execution_ast(self):
        return self.node


class SQLiteDialect:
    # Time travel (FOR SYSTEM_TIME AS OF) is a native extension; the other frontends build this dialect without it.
    def __init__(self, time_travel=True):
        self.time_travel = time_travel

    def name(self):
        return 'sqlite'

    def compile(self, sql):
        return Parser(sql, False, self.time_travel).parse()


UNSUPPORTED_WORDS = frozenset((
    'IGNORE', 'AUTO_INCREMENT', 'UNSIGNED', 'ZEROFILL', 'DUPLICATE', 'ENGINE', 'STRAIGHT_JOIN', 'DIV', 'MOD', 'XOR',
    'REGEXP', 'RLIKE', 'SQL_CALC_FOUND_ROWS', 'COLLATION', 'CHARSET'))
STATEMENTS = frozenset((
    'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT',
    'RELEASE', 'WITH'))


class MySQLDialect:
    """Restricted MySQL-inspired syntax frontend, NOT a MySQL semantic emulator (port of src/Sql/Dialect.php)."""

    def name(self):
        return 'mysql-subset'

    def compile(self, sql):
        sql = b(sql)
        if len(sql) > 1048576 or b'\0' in sql:
            raise SqlError('Invalid SQL length or NUL')
        self._check_lexical_subset(sql)
        lexer = Lexer(sql)
        tokens = []
        while True:
            t = lexer.scan()
            if len(tokens) >= 32768:
                raise SqlError('SQL token budget exceeded')
            tokens.append(t)
            if t[0] == 'word' and uc(t[1]) in UNSUPPORTED_WORDS:
                raise SqlError('Unsupported MySQL subset token: ' + t[1])
            if t[0] == 'op' and t[1] == '||':
                raise SqlError('Ambiguous MySQL operator')
            if t[0] == 'bind' and t[1] != '?':
                raise SqlError('MySQL subset requires positional ? parameters')
            if t[0] == 'eof':
                break

        def word(t, w):
            return t[0] == 'word' and uc(t[1]) == w

        def at(i):
            return tokens[i] if i < len(tokens) else ['', '']

        first = tokens[0]
        if word(first, 'START'):
            if not word(at(1), 'TRANSACTION'):
                raise SqlError('Expected START TRANSACTION')
            sql = sql[:first[2]] + b'BEGIN' + sql[tokens[1][3]:]
        else:
            if first[0] != 'word' or uc(first[1]) not in STATEMENTS:
                raise SqlError('Unsupported MySQL subset statement')
            for i, t in enumerate(tokens):
                if (word(t, 'INSERT') or word(t, 'UPDATE')) and word(at(i + 1), 'OR'):
                    raise SqlError('Unsupported conflict clause')
                if word(t, 'ON') and word(at(i + 1), 'CONFLICT'):
                    raise SqlError('Unsupported conflict clause')
        return SQLiteDialect(False).compile(sql)

    @staticmethod
    def _check_lexical_subset(sql):
        n = len(sql)
        i = 0
        while i < n:
            c = sql[i:i + 1]
            nxt = sql[i + 1:i + 2]
            if c == b"'" or c == b'`':
                closed = False
                i += 1
                while i < n:
                    if sql[i:i + 1] == b'\\' and c == b"'":
                        raise SqlError('MySQL backslash escapes unsupported')
                    if sql[i:i + 1] != c:
                        i += 1
                        continue
                    if sql[i + 1:i + 2] == c:
                        i += 2
                        continue
                    closed = True
                    break
                if not closed:
                    raise SqlError('Unterminated quoted token')
            elif c in (b'"', b'[', b'#'):
                raise SqlError('Unsupported MySQL subset quoting or comment')
            elif c == b'/' and nxt == b'*':
                if sql[i + 2:i + 3] in (b'!', b'+'):
                    raise SqlError('Executable comments or hints unsupported')
                end = sql.find(b'*/', i + 2)
                if end < 0:
                    raise SqlError('Unterminated comment')
                i = end + 1
            elif c == b'-' and nxt == b'-':
                space = sql[i + 2:i + 3]
                if space == b'' or space not in b' \t\r\n\v\f':
                    raise SqlError('Ambiguous MySQL line comment')
                end = sql.find(b'\n', i + 2)
                i = n if end < 0 else end
            i += 1


class Sql92Dialect:
    """SQL-92 entry-level syntax frontend, NOT a conforming SQL-92 implementation: it rewrites the spellings it knows
    into the native syntax; types, coercions and functions keep their native semantics (port of src/Sql/Dialect.php)."""

    ALLOWED = frozenset(('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'BEGIN', 'COMMIT',
                         'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'WITH', 'START'))
    FUNCTIONS = frozenset(('CHAR_LENGTH', 'CHARACTER_LENGTH', 'OCTET_LENGTH', 'SUBSTRING', 'TRIM', 'POSITION'))
    COMPARISONS = frozenset(('=', '<>', '!=', '<', '>', '<=', '>='))
    mode = None
    quantified = False
    DATE = r'(?:[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01]))'
    TIME = r'(?:(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]+)?)'

    def name(self):
        return 'sql92-entry'

    def __init__(self):
        self._cache = {}

    def compile(self, sql):
        sql = b(sql)
        hit = self._cache.get(sql)
        if hit is not None:
            return copy.deepcopy(hit)
        ast = self._build(sql)
        if len(sql) <= 4096:
            if len(self._cache) >= 256:
                self._cache = {}
            self._cache[sql] = copy.deepcopy(ast)
        return ast

    def _build(self, sql):
        if len(sql) > 1048576 or b'\0' in sql:
            raise SqlError('Invalid SQL length or NUL')
        lexer = Lexer(sql)
        tokens = []
        while True:
            t = lexer.scan()
            if t[0] == 'eof':
                break
            if len(tokens) >= 32768:
                raise SqlError('SQL token budget exceeded')
            tokens.append(t)
        if not tokens:
            raise SqlError('Empty statement')
        # Checked on the tokens: the TIMESTAMP literal that follows would otherwise be rewritten as a SQL-92 one first.
        for i in range(len(tokens) - 3):
            if (self._is(tokens[i], ('FOR',)) and self._is(tokens[i + 1], ('SYSTEM_TIME',))
                    and self._is(tokens[i + 2], ('AS',)) and self._is(tokens[i + 3], ('OF',))):
                raise SqlError('FOR SYSTEM_TIME AS OF is not supported by this SQL dialect')
        tokens = self._statement(tokens)
        check, tokens = self._check_option(tokens)
        self.quantified = False
        out = [t[1].encode('utf-8', 'surrogateescape') if t[2] < 0 else sql[t[2]:t[3]] for t in self._rewrite(tokens)]
        # A stored definition is read back by the native parser, which has neither quantified comparisons nor
        # NATURAL/USING joins; the flag covers all of them.
        if self.quantified and self._is(tokens[0], ('CREATE', 'ALTER')):
            raise SqlError('Quantified comparison or NATURAL/USING join is not allowed in a stored definition')
        ast = Parser(b' '.join(out), self.quantified, False).parse()
        if self.mode is not None:
            ast['mode'] = self.mode
        if check:
            ast['check'] = True
        if ast['op'] in ('insert', 'update', 'delete'):
            ast['view'] = True
        return ast

    def _check_option(self, t):
        """CREATE VIEW ... WITH [CASCADED|LOCAL] CHECK OPTION: the clause is cut off the tokens; the view stores a flag."""
        end = len(t)
        if end and self._op(t[end - 1], ';'):
            end -= 1
        if end < 3 or not self._is(t[end - 1], ('OPTION',)) or not self._is(t[end - 2], ('CHECK',)):
            return False, t
        frm = end - 2
        if frm > 0 and self._is(t[frm - 1], ('CASCADED', 'LOCAL')):
            frm -= 1
        if frm < 1 or not self._is(t[frm - 1], ('WITH',)) or not self._is(t[0], ('CREATE',)):
            raise SqlError('Unsupported CHECK OPTION syntax')
        head = t[:frm - 1]
        if not any(self._is(x, ('VIEW',)) for x in head):
            raise SqlError('WITH CHECK OPTION applies to views')
        return True, head + t[end:]

    @staticmethod
    def _syn(kind, text):
        return [kind, text, -1, -1]

    @staticmethod
    def _is(t, words):
        return t[0] == 'word' and uc(t[1]) in words

    @staticmethod
    def _op(t, v):
        return t is not None and t[0] == 'op' and t[1] == v

    def _statement(self, t):
        if not self._is(t[0], self.ALLOWED):
            raise SqlError('Unsupported SQL-92 entry statement')
        for i, x in enumerate(t):
            nxt = t[i + 1] if i + 1 < len(t) else None
            if nxt is not None and ((self._is(x, ('INSERT', 'UPDATE')) and self._is(nxt, ('OR',)))
                                    or (self._is(x, ('ON',)) and self._is(nxt, ('CONFLICT',)))):
                raise SqlError('Unsupported conflict clause')
        if self._is(t[0], ('START',)):
            if len(t) < 2 or not self._is(t[1], ('TRANSACTION',)):
                raise SqlError('Expected START TRANSACTION')
            t = [self._syn('word', 'BEGIN')] + t[2:]
        elif self._is(t[0], ('BEGIN', 'COMMIT', 'ROLLBACK')) and len(t) > 1 and self._is(t[1], ('WORK',)):
            del t[1]
        n = len(t)
        self.mode = None
        if self._is(t[0], ('DROP',)) and self._is(t[n - 1], ('RESTRICT', 'CASCADE')):
            if len(t) < 2 or not self._is(t[1], ('TABLE', 'VIEW')):
                raise SqlError('DROP ... RESTRICT|CASCADE applies to tables and views')
            self.mode = t[n - 1][1].lower()
            t.pop()
            n -= 1
        depth = 0
        for i in range(n):
            if self._op(t[i], '('):
                depth += 1
            elif self._op(t[i], ')'):
                depth -= 1
            elif depth == 0 and self._is(t[i], ('FETCH',)):
                j = i + 1
                if j >= n or not self._is(t[j], ('FIRST', 'NEXT')):
                    raise SqlError('Unsupported FETCH syntax')
                j += 1
                count = self._syn('int', '1')
                if j < n and t[j][0] in ('int', 'bind'):
                    count = t[j]
                    j += 1
                if j + 1 >= n or not self._is(t[j], ('ROW', 'ROWS')) or not self._is(t[j + 1], ('ONLY',)):
                    raise SqlError('Unsupported FETCH syntax')
                rest = t[j + 2:]
                if rest and not (len(rest) == 1 and self._op(rest[0], ';')):
                    raise SqlError('Unsupported FETCH syntax')
                return t[:i] + [self._syn('word', 'LIMIT'), count] + rest
        return t

    def _close(self, t, open_):
        depth = 0
        for i in range(open_, len(t)):
            if self._op(t[i], '('):
                depth += 1
            elif self._op(t[i], ')'):
                depth -= 1
                if depth == 0:
                    return i
        raise SqlError('Unbalanced parentheses')

    def _top(self, t, word):
        depth = 0
        for i, x in enumerate(t):
            if self._op(x, '('):
                depth += 1
            elif self._op(x, ')'):
                depth -= 1
            elif depth == 0 and self._is(x, (word,)):
                return i
        return -1

    def _part(self, t):
        if not t:
            raise SqlError('Empty function argument')
        return self._rewrite(t)

    def _call(self, name, inner):
        def w(v):
            return self._syn('word', v)

        def o(v):
            return self._syn('op', v)

        if name in ('CHAR_LENGTH', 'CHARACTER_LENGTH'):
            return [w('LENGTH'), o('(')] + self._part(inner) + [o(')')]
        if name == 'OCTET_LENGTH':
            return [w('LENGTH'), o('('), w('CAST'), o('(')] + self._part(inner) + [w('AS'), w('BLOB'), o(')'), o(')')]
        if name == 'SUBSTRING':
            f = self._top(inner, 'FROM')
            if f < 0:
                return [w('SUBSTR'), o('(')] + self._part(inner) + [o(')')]
            rest = inner[f + 1:]
            g = self._top(rest, 'FOR')
            out = [w('SUBSTR'), o('(')] + self._part(inner[:f]) + [o(',')]
            if g < 0:
                return out + self._part(rest) + [o(')')]
            return out + self._part(rest[:g]) + [o(',')] + self._part(rest[g + 1:]) + [o(')')]
        if name == 'TRIM':
            f = self._top(inner, 'FROM')
            if f < 0:
                return [w('TRIM'), o('(')] + self._part(inner) + [o(')')]
            head = inner[:f]
            fn = 'TRIM'
            if head and self._is(head[0], ('BOTH', 'LEADING', 'TRAILING')):
                fn = {'BOTH': 'TRIM', 'LEADING': 'LTRIM', 'TRAILING': 'RTRIM'}[uc(head[0][1])]
                head = head[1:]
            out = [w(fn), o('(')] + self._part(inner[f + 1:])
            if head:
                out += [o(',')] + self._part(head)
            return out + [o(')')]
        f = self._top(inner, 'IN')
        if f < 0:
            raise SqlError('Expected POSITION(x IN y)')
        return [w('INSTR'), o('(')] + self._part(inner[f + 1:]) + [o(',')] + self._part(inner[:f]) + [o(')')]

    def _typed(self, kind, text):
        pattern = {'DATE': self.DATE, 'TIME': self.TIME, 'TIMESTAMP': self.DATE + ' ' + self.TIME}[kind]
        if not re.fullmatch(pattern, text):
            raise SqlError('Invalid ' + kind + ' literal')

    def _rewrite(self, t):
        out = []
        n = len(t)
        i = 0
        while i < n:
            x = t[i]
            if (x[0] == 'op' and x[1] in self.COMPARISONS and i + 2 < n
                    and self._is(t[i + 1], ('ALL', 'ANY', 'SOME')) and self._op(t[i + 2], '(')):
                all_ = uc(t[i + 1][1]) == 'ALL'
                if x[1] == '=' and not all_:
                    out.append(self._syn('word', 'IN'))
                    i += 2
                    continue
                if x[1] in ('<>', '!=') and all_:
                    out += [self._syn('word', 'NOT'), self._syn('word', 'IN')]
                    i += 2
                    continue
                self.quantified = True
            if self._is(x, ('NATURAL', 'USING')):
                self.quantified = True
            if self._is(x, ('RIGHT', 'FULL')) and i + 1 < n and self._is(t[i + 1], ('JOIN', 'OUTER')):
                self.quantified = True
            if i > 0 and self._is(x, ('CORRESPONDING',)) and self._is(t[i - 1], ('UNION', 'INTERSECT', 'EXCEPT', 'ALL')):
                self.quantified = True
            if x[0] == 'word' and i + 1 < n and self._op(t[i + 1], '(') and uc(x[1]) in self.FUNCTIONS:
                close = self._close(t, i + 1)
                out += self._call(uc(x[1]), t[i + 2:close])
                i = close + 1
                continue
            if self._is(x, ('DATE', 'TIME', 'TIMESTAMP')) and i + 1 < n and t[i + 1][0] == 'text':
                self._typed(uc(x[1]), t[i + 1][1])
                out.append(t[i + 1])
                i += 2
                continue
            out.append(x)
            i += 1
        return out
