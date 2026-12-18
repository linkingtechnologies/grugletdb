"""Transitional execution IR (port of src/Sql/StatementIR.php) and the SQLite dialect of src/Sql/Dialect.php."""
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
    def name(self):
        return 'sqlite'

    def compile(self, sql):
        return Parser(sql).parse()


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
        return SQLiteDialect().compile(sql)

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
