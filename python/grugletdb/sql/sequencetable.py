"""Original GrugletDB sqlite_sequence (port of src/Sql/SequenceTable.php).

It is not stored as a table: the rows are read from the sequence of every AUTOINCREMENT table, and INSERT,
UPDATE and DELETE on it set those sequences.
"""
import functools
import json

from . import values
from .evaluator import Evaluator
from .result import Result
from .values import Blob, SqlError


def _string(v):
    """PHP (string) of a SQL value."""
    if v is None:
        return b''
    if isinstance(v, Blob):
        raise SqlError('Object of class Blob could not be converted to string')
    return values.text(v)


class SequenceTable:
    @staticmethod
    def is_sequence_table(name):
        return name is not None and name.lower() == 'sqlite_sequence'

    def autoincrement_tables(self, t):
        """The AUTOINCREMENT tables in creation order: [seq-of-creation, schema]."""
        lst = []
        for _, raw in t.range(b'sql:s:', b'sql:s;'):
            schema = json.loads(raw)
            if schema.get('autoincrement'):
                lst.append([float(schema.get('seq') or 0), schema])
        lst.sort(key=functools.cmp_to_key(lambda a, b: (a[0] > b[0]) - (a[0] < b[0])))
        return lst

    def sequence_result(self, t):
        rows = []
        for _, schema in self.autoincrement_tables(t):
            v = t.get(self.sequence_key(schema))
            if v is not None:
                rows.append([self.shown(schema, 'table').encode('utf-8', 'surrogateescape'), int(v)])
        return Result(['name', 'seq'], rows, declared_types=['', ''])

    def sequence_write(self, t, s, p):
        by_name = {}
        for _, schema in self.autoincrement_tables(t):
            by_name[schema['table'].lower().encode('utf-8', 'surrogateescape')] = schema
        const = Evaluator(p)
        count = 0

        def store(name, seq):
            schema = by_name.get(_string(name).lower())
            # A row for a table that has no AUTOINCREMENT has no effect.
            if schema is None:
                return
            n = values.integer_key(seq)
            t.put(self.sequence_key(schema), str(max(0, n)).encode())

        if s['op'] == 'insert':
            if s['query'] is not None:
                raise SqlError('INSERT ... SELECT into sqlite_sequence is unsupported')
            cols = ['name', 'seq'] if s['cols'] is None else [c.lower() for c in s['cols']]
            for c in cols:
                if c not in ('name', 'seq'):
                    raise SqlError('table sqlite_sequence has no column named ' + c)
            for row in s['rows']:
                if len(row) != len(cols):
                    raise SqlError('Column count does not match')
                given = {'name': None, 'seq': None}
                for i, c in enumerate(cols):
                    given[c] = const.value(row[i])
                store(given['name'], given['seq'])
                count += 1
            return Result(affected=count)
        e = Evaluator(p, {'name': 'BLOB', 'seq': 'BLOB'}, 'sqlite_sequence')
        where = s.get('where')
        if where is not None:
            e.validate(where)
        for name, seq in self.sequence_result(t).rows:
            if where is not None and values.truth(e.value(where, {'name': name, 'seq': seq})) != 1:
                continue
            schema = by_name[name.lower()]
            if s['op'] == 'delete':
                t.delete(self.sequence_key(schema))
            else:
                given = {'name': name, 'seq': seq}
                for n, expr in s['sets']:
                    n = n.lower()
                    if given.get(n) is None:
                        raise SqlError('no such column: ' + n)
                    e.validate(expr)
                    given[n] = e.value(expr, {'name': name, 'seq': seq})
                if _string(given['name']).lower() != name.lower():
                    t.delete(self.sequence_key(schema))
                store(given['name'], given['seq'])
            count += 1
        return Result(affected=count)
