"""SQL scanner (port of src/Sql/Lexer.php).

The scanner works on the bytes of the statement. A token is [kind, text, start, end]: text is a str decoded with
surrogateescape (see `text`), start and end are byte offsets into the statement.
"""
from .values import SqlError


def text(b):
    return b.decode('utf-8', 'surrogateescape')


def raw(s):
    return s.encode('utf-8', 'surrogateescape')


def _digit(c):
    return c != b'' and 48 <= c[0] <= 57


def _alpha(c):
    return c != b'' and (97 <= c[0] <= 122 or 65 <= c[0] <= 90 or c[0] >= 128)


def _ident(c):
    return _alpha(c) or _digit(c) or c == b'_' or c == b'$'


def _hex(c):
    return _digit(c) or (c != b'' and c in b'abcdefABCDEF')


class Lexer:
    def __init__(self, sql):
        self.sql = sql
        self.i = 0
        self.start = 0

    def _peek(self, n=0):
        j = self.i + n
        return self.sql[j:j + 1] if j < len(self.sql) else b''

    def _read(self):
        c = self._peek()
        self.i += 1
        return c

    def _quoted(self, quote):
        out = b''
        while True:
            ch = self._read()
            if ch == b'':
                break
            if ch == quote:
                if quote != b']' and self._peek() == quote:
                    self._read()
                    out += quote
                    continue
                return out
            out += ch
        raise SqlError('Unterminated quoted token')

    def _number(self):
        buf = b''
        kind = 'int'
        if self._peek() == b'0':
            buf += self._read()
            if self._peek() in (b'x', b'X'):
                self._read()
                buf += b'x'
                while _hex(self._peek()):
                    buf += self._read()
                if len(buf) == 2 or len(buf) > 18:
                    raise SqlError('Invalid hexadecimal integer')
                return ['int', buf]
        while _digit(self._peek()):
            buf += self._read()
        if self._peek() == b'.':
            kind = 'real'
            buf += self._read()
            while _digit(self._peek()):
                buf += self._read()
        if buf == b'.':
            return ['op', b'.']
        if self._peek() in (b'e', b'E'):
            kind = 'real'
            buf += self._read()
            if self._peek() in (b'+', b'-'):
                buf += self._read()
            if not _digit(self._peek()):
                raise SqlError('Invalid exponent')
            while _digit(self._peek()):
                buf += self._read()
        return [kind, buf]

    def scan(self):
        token = self._token()
        token[1] = text(token[1])
        token.append(self.start)
        token.append(self.i)
        return token

    def _token(self):
        while True:
            self.start = self.i
            ch = self._peek()
            if ch == b'':
                return ['eof', b'']
            if ch in b' \t\r\n\v\f':
                self._read()
                continue
            if _digit(ch) or ch == b'.':
                return self._number()
            if ch in (b'x', b'X') and self._peek(1) == b"'":
                self._read()
                self._read()
                buf = b''
                while _hex(self._peek()):
                    buf += self._read()
                if self._read() != b"'" or len(buf) % 2:
                    raise SqlError('Invalid blob literal')
                return ['blob', buf]
            if _alpha(ch) or ch == b'_':
                buf = b''
                while _ident(self._peek()):
                    buf += self._read()
                return ['word', buf]
            if ch in (b'"', b'`', b'[', b"'"):
                self._read()
                return ['text' if ch == b"'" else 'ident', self._quoted(b']' if ch == b'[' else ch)]
            if ch in (b'?', b':', b'@', b'$'):
                buf = self._read()
                if ch == b'?':
                    while _digit(self._peek()):
                        buf += self._read()
                else:
                    while _ident(self._peek()):
                        buf += self._read()
                    if len(buf) == 1:
                        raise SqlError('Invalid parameter')
                    if ch == b'$':
                        while self._peek() == b':':
                            buf += self._read()
                            if self._peek() != b':':
                                raise SqlError('Invalid parameter')
                            buf += self._read()
                            while _ident(self._peek()):
                                buf += self._read()
                        if self._peek() == b'(':
                            while True:
                                c = self._read()
                                if c == b'' or c in b' \t\n\r\v\f':
                                    raise SqlError('Invalid parameter')
                                buf += c
                                if c == b')':
                                    break
                return ['bind', buf]
            ch = self._read()
            nxt = self._peek()
            if ch == b'-' and nxt == b'-':
                while True:
                    c = self._read()
                    if c == b'' or c == b'\n':
                        break
                continue
            if ch == b'/' and nxt == b'*':
                self._read()
                while True:
                    c = self._read()
                    if c == b'':
                        break
                    if c == b'*' and self._peek() == b'/':
                        self._read()
                        break
                continue
            if ch + nxt in (b'!=', b'==', b'<=', b'>=', b'<>', b'<<', b'>>', b'||'):
                return ['op', ch + self._read()]
            if ch in b';(),=<> &|+-*/%~':
                return ['op', ch]
            raise SqlError('Invalid token at byte %d' % (self.i - 1))
