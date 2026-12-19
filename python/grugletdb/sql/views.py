"""Original GrugletDB views (port of src/Sql/Views.php).

A view is stored as the text of its SELECT under sql:w:<hex name>. When a statement reads one, the view is
added to the statement's WITH list, so that it is materialised once per statement. Views are read-only.
"""
import json

from . import codec as cj
from .parser import Parser
from .result import Result
from .values import SqlError


def _b(s):
    return s.encode('utf-8', 'surrogateescape')


class Views:
    def _init_views(self):
        self.view_ast = {}

    @staticmethod
    def view_key(name):
        return b'sql:w:' + _b(name).hex().encode()

    def create_view(self, t, s):
        name = s['name']
        if name.startswith('sqlite_'):
            raise SqlError('Reserved table name')
        if (t.get(self.schema_key(name)) is not None or t.get(self.index_name(name)) is not None
                or t.get(self.view_key(name)) is not None):
            if s['if']:
                return Result()
            raise SqlError('Table already exists: ' + name)
        t.put(self.view_key(name), cj.encode({
            'name': name,
            'label': s['label'],
            'cols': s['cols'],
            'body': s['body'],
            'sql': 'CREATE VIEW ' + s['text'],
            'seq': self.next_sequence(t)
        }))
        return Result()

    def drop_view(self, t, s):
        key = self.view_key(s['name'])
        if t.get(key) is None:
            if s['if']:
                return Result()
            raise SqlError('No such view: ' + s['name'])
        self.drop_dependents(t, s, s['name'], 'view')
        t.delete(key)
        return Result()

    def dependent_views(self, t, name):
        """Views that read name, directly or through other views."""
        reads = {}
        for _, raw in t.range(b'sql:w:', b'sql:w;'):
            v = json.loads(raw)
            if v['body'] not in self.view_ast:
                self.view_ast[v['body']] = Parser(_b(v['body'])).parse()
            ast = self.view_ast[v['body']]
            names = {}
            self.source_names(ast, names)
            for w in ast.get('with') or []:
                names.pop(w[0], None)
            reads[str(v['name'])] = names
        found = {name}
        out = []
        grew = True
        while grew:
            grew = False
            for view, names in reads.items():
                if view not in found and any(n in found for n in names):
                    found.add(view)
                    out.append(view)
                    grew = True
        return out

    def drop_dependents(self, t, s, name, what):
        """DROP ... RESTRICT refuses while a view reads the object; DROP ... CASCADE drops those views as well."""
        mode = s.get('mode')
        if mode is None:
            return
        views = self.dependent_views(t, name)
        if mode == 'restrict':
            if views:
                raise SqlError('Cannot drop ' + what + ' ' + name + ': view ' + views[0] + ' depends on it')
            return
        for view in views:
            t.delete(self.view_key(view))

    def view_list(self, t):
        """[name, columns, sql text, creation order, name as written] of each view."""
        views = []
        for _, raw in t.range(b'sql:w:', b'sql:w;'):
            v = json.loads(raw)
            views.append([v['name'], v['cols'], v['sql'], float(v['seq']), v['name'] if v.get('label') is None else v['label']])
        return views

    def source_names(self, x, names):
        """Names read in the FROM clauses of a statement, however deeply nested."""
        if (isinstance(x, dict) and x.get('table') is not None and x.get('alias') is not None
                and isinstance(x['table'], str)):
            names[x['table']] = True
        for child in (x.values() if isinstance(x, dict) else x):
            if isinstance(child, (list, dict)):
                self.source_names(child, names)

    def expand_views(self, t, s):
        """Adds the views that the statement reads, and those they read, in front of its WITH list."""
        names = {}
        self.source_names(s, names)
        if not names:
            return s
        entries = {}
        self.view_entries(t, list(names), {w[0] for w in (s.get('with') or [])}, entries, [], 0)
        if entries:
            s = dict(s)
            s['with'] = list(entries.values()) + (s.get('with') or [])
        return s

    def view_entries(self, t, names, shadow, entries, path, depth):
        for name in names:
            if name in shadow or name in entries or name in self.virtual:
                continue
            raw = t.get(self.view_key(name))
            if raw is None:
                continue
            if name in path:
                raise SqlError('View ' + name + ' is circularly defined')
            if depth >= 16:
                raise SqlError('View nesting limit')
            v = json.loads(raw)
            if v['body'] not in self.view_ast:
                self.view_ast[v['body']] = Parser(_b(v['body'])).parse()
            ast = self.view_ast[v['body']]
            if ast.get('op') != 'select':
                raise SqlError('Invalid view: ' + name)
            inner = {}
            self.source_names(ast, inner)
            own = shadow | {w[0] for w in (ast.get('with') or [])}
            self.view_entries(t, list(inner), own, entries, path + [name], depth + 1)
            entries[name] = [name, v['cols'], ast]

    def table_tokens(self, sql, table):
        """Tokens of sql that name table: after FROM or JOIN, in the rest of a FROM list, or before a dot."""
        def match(tokens, i):
            if not self.is_name(tokens[i], table):
                return False
            prev = self._upper(tokens[i - 1][1]) if i > 0 else ''
            if prev == '.':
                return False
            if prev in ('FROM', 'JOIN'):
                return True
            if i + 1 < len(tokens) and tokens[i + 1][1] == '.':
                return True
            if prev != ',':
                return False
            for k in range(i - 1, -1, -1):
                word = self._upper(tokens[k][1])
                if word in ('FROM', 'JOIN'):
                    return True
                if word in ('SELECT', 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'ON', 'LIMIT', 'WITH', 'UNION', 'EXCEPT',
                            'INTERSECT'):
                    return False
            return False
        return match

    @staticmethod
    def _upper(s):
        return ''.join(c.upper() if c < '\x80' else c for c in s)

    def rename_in_views(self, t, old, new):
        """ALTER TABLE ... RENAME TO: the views that read the table follow its new name."""
        for key, raw in t.range(b'sql:w:', b'sql:w;'):
            v = json.loads(raw)
            body = self.rename_tokens(v['body'], self.table_tokens(v['body'], old), new)
            if body == v['body']:
                continue
            v['sql'] = self.rename_tokens(v['sql'], self.table_tokens(v['sql'], old), new)
            v['body'] = body
            t.put(key, cj.encode(v))

    def check_views_before_column_rename(self, t, table):
        """RENAME COLUMN would need the columns of each view rewritten; refuse instead of leaving a view broken."""
        for _, raw in t.range(b'sql:w:', b'sql:w;'):
            v = json.loads(raw)
            for tok in self.tokens(v['body']):
                if self.is_name(tok, table):
                    raise SqlError('RENAME COLUMN is not supported while a view reads the table: ' + v['name'])

    def view_info(self, t, name):
        """PRAGMA table_info of a view: the columns of its query."""
        if t.get(self.view_key(name)) is None:
            return []
        q = self.expand_views(t, Parser(_b('SELECT * FROM "' + name.replace('"', '""') + '" LIMIT 0')).parse())
        outer = self.virtual
        try:
            r = self.run_select(t, q, {})
        finally:
            self.virtual = outer
        rows = []
        for i, column in enumerate(r.columns):
            rows.append([i, _b(column), _b(r.declared_types[i]) if i < len(r.declared_types) and r.declared_types[i] is not None else b'', 0, None, 0])
        return rows
