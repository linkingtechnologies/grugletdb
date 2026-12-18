"""Constraints, sequences, foreign keys and upserts (port of src/Sql/Constraints.php)."""
import json
import re
from functools import cmp_to_key  # noqa: F401

from . import codec as Codec
from . import values as Values
from .evaluator import Evaluator
from .values import SqlError


def _b(s):
    return s.encode('utf-8', 'surrogateescape')


class Constraints:
    def _init_constraints(self):
        self.fk_touched = {}
        self.fk_removed = {}
        self.fk_catalog = None
        self.fk_depth = 0
        self.fk_actions = 0

    @staticmethod
    def sequence_key(schema):
        return b'sql:a:' + _b(schema['id'])

    def sequence(self, t, schema):
        raw = t.get(self.sequence_key(schema))
        if raw is None:
            return 0
        if not re.fullmatch(rb'(?:0|[1-9][0-9]*)', raw) or int(raw) > Values.INT_MAX:
            raise SqlError('Invalid AUTOINCREMENT sequence')
        return int(raw)

    def advance_sequence(self, t, schema, id):
        seq = self.sequence(t, schema)
        if id > seq or t.get(self.sequence_key(schema)) is None:
            t.put(self.sequence_key(schema), str(max(id, seq)).encode())

    def add_constraints(self, t, schema, s):
        checks = list(s.get('checks') or [])
        check_text = list(s.get('checkText') or [])
        foreign = list(s.get('foreign') or [])
        for c in schema['cols']:
            checks.extend(c.get('checks') or [])
            check_text.extend(c.get('checkText') or [])
            foreign.extend(c.get('foreign') or [])
        if checks and s['slots'] != 0:
            raise SqlError('Parameters prohibited in CHECK')
        e = Evaluator([], self.affinities(schema), schema['table'])
        for check in checks:
            e.validate(check)
        names = [c['name'] for c in schema['cols']]
        out = []
        for fk in foreign:
            fk = dict(fk)
            if fk['column'] not in names:
                raise SqlError('Unknown foreign key column')
            fk['explicit'] = fk['parent'] is not None
            parent = schema if fk['table'] == schema['table'] else self.schema(t, fk['table'])
            if parent['pk'] is None or (fk['parent'] is not None and fk['parent'] != parent['pk']):
                raise SqlError('Foreign key requires INTEGER PRIMARY KEY parent')
            fk['parent'] = parent['pk']
            out.append(fk)
        schema = dict(schema)
        schema['checks'] = checks
        schema['checkText'] = check_text
        schema['foreign'] = out
        return schema

    @staticmethod
    def check_constraints(schema, row):
        if not schema.get('checks'):
            return
        aff = {}
        for c in schema['cols']:
            aff[c['name']] = c['aff']
        for n in ('rowid', '_rowid_', 'oid'):
            aff[n] = 'INTEGER'
        e = Evaluator([], aff, schema['table'])
        for i, check in enumerate(schema['checks']):
            e.validate(check)
            if Values.truth(e.value(check, row)) == 0:
                texts = schema.get('checkText') or []
                text = texts[i] if i < len(texts) and texts[i] is not None else schema['table']
                raise SqlError('CHECK constraint failed: ' + text)

    @staticmethod
    def foreign_parent_id(v):
        if v is None:
            return None
        try:
            return Values.integer_key(v)
        except SqlError:
            raise SqlError('FOREIGN KEY constraint failed')

    def foreign_schemas(self, t):
        out = []
        for _, raw in t.range(b'sql:s:', b'sql:s;'):
            s = Codec.decode(raw)
            if s.get('foreign'):
                out.append(s)
        return out

    def reset_foreign(self):
        self.fk_touched = {}
        self.fk_removed = {}
        self.fk_catalog = None
        self.fk_depth = 0
        self.fk_actions = 0

    def touch_foreign(self, schema, id):
        if schema.get('foreign'):
            self.fk_touched.setdefault(schema['table'], {})[id] = True

    def referencing(self, t, parent):
        if self.fk_catalog is None:
            self.fk_catalog = self.foreign_schemas(t)
        out = []
        for child in self.fk_catalog:
            for fk in child['foreign']:
                if fk['table'] == parent['table']:
                    out.append((child, fk))
        return out

    def reference_rows(self, t, child, fk, id):
        col = fk['column']
        aff = self.affinities(child)[col]
        if col == child['pk']:
            raw = t.get(self.row_key(child, id))
            if raw is not None:
                yield id, self.row(child, id, raw)
            return
        if aff in ('INTEGER', 'NUMERIC', 'REAL'):
            for idx in child.get('indexes') or []:
                if idx['cols'][0] != col:
                    continue
                prefix = self.index_prefix(idx) + self.value_key(id)
                for key, _ in t.range(prefix, self.prefix_end(prefix)):
                    rid = self.row_id(key)
                    raw = t.get(self.row_key(child, rid))
                    if raw is None:
                        raise SqlError('Dangling foreign key index')
                    row = self.row(child, rid, raw)
                    if self.foreign_parent_id(row[col]) == id:
                        yield rid, row
                return
        for rid, raw in self.raw_rows(t, child):
            row = self.row(child, rid, raw)
            if self.foreign_parent_id(row[col]) == id:
                yield rid, row

    def parent_changed(self, t, schema, old, new):
        if schema['pk'] is None or old == new:
            return
        self.fk_removed.setdefault(schema['table'], {})[old] = True
        self.fk_depth += 1
        if self.fk_depth > 64:
            raise SqlError('Foreign key cascade depth limit')
        try:
            for child, fk in self.referencing(t, schema):
                action = (fk['actions'] or {}).get('DELETE' if new is None else 'UPDATE')
                if action is None:
                    action = 'NO ACTION'
                if action == 'NO ACTION':
                    continue
                for rid, _ in self.reference_rows(t, child, fk, old):
                    raw = t.get(self.row_key(child, rid))
                    if raw is None:
                        continue
                    row = self.row(child, rid, raw)
                    if self.foreign_parent_id(row[fk['column']]) != old:
                        continue
                    self.fk_actions += 1
                    if self.fk_actions > 100000:
                        raise SqlError('Foreign key cascade work limit')
                    if action == 'CASCADE' and new is None:
                        self.delete_row(t, child, rid, row)
                    else:
                        given = dict(row)
                        given[fk['column']] = None if action == 'SET NULL' else new
                        self.replace_row(t, child, rid, row, given)
        finally:
            self.fk_depth -= 1

    def delete_row(self, t, schema, id, row):
        self.index_row(t, schema, row, id, False)
        t.delete(self.row_key(schema, id))
        self.parent_changed(t, schema, id, None)

    def verify_affected_foreign(self, t, schema, incoming):
        for name, ids in list(self.fk_touched.items()):
            child = self.schema(t, name)
            for rid in list(ids):
                raw = t.get(self.row_key(child, rid))
                if raw is None:
                    continue
                row = self.row(child, rid, raw)
                for fk in child['foreign']:
                    parent = self.schema(t, fk['table'])
                    if parent['pk'] != fk['parent']:
                        raise SqlError('Foreign key mismatch')
                    pid = self.foreign_parent_id(row[fk['column']])
                    if pid is not None and t.get(self.row_key(parent, pid)) is None:
                        raise SqlError('FOREIGN KEY constraint failed')
        for name, ids in list(self.fk_removed.items()):
            parent = self.schema(t, name)
            for id in list(ids):
                if t.get(self.row_key(parent, id)) is not None:
                    continue
                for child, fk in self.referencing(t, parent):
                    for _ in self.reference_rows(t, child, fk, id):
                        raise SqlError('FOREIGN KEY constraint failed')

    def protect_foreign_drop(self, t, schema):
        for child in self.foreign_schemas(t):
            if child['table'] == schema['table']:
                continue
            for fk in child['foreign']:
                if fk['table'] == schema['table']:
                    raise SqlError('Cannot drop referenced table')

    def upsert_target(self, schema, target):
        if target is None:
            return None
        if len(target) == 1 and (target[0] == schema['pk'] or target[0] in ('rowid', '_rowid_', 'oid')):
            return ['pk']
        cols = sorted(target)
        for idx in schema.get('indexes') or []:
            c = sorted(idx['cols'])
            if idx['unique'] and cols == c:
                return ['index', idx['id']]
        raise SqlError('ON CONFLICT clause does not match PRIMARY KEY or UNIQUE constraint')

    def conflicting_rows(self, t, schema, row, id, target):
        hits = {}
        if (target is None or target[0] == 'pk') and t.get(self.row_key(schema, id)) is not None:
            hits[id] = True
        for idx in schema.get('indexes') or []:
            if not idx['unique'] or (target is not None and target != ['index', idx['id']]):
                continue
            tup, null = self.index_tuple(idx, row)
            if null:
                continue
            suffix = t.get(b'sql:u:' + _b(idx['id']) + b':' + tup)
            if suffix is not None:
                hits[self.row_id(suffix)] = True
        return hits

    def upsert_conflict(self, t, schema, row, id, target, ignore=False):
        hits = self.conflicting_rows(t, schema, row, id, target)
        if not hits:
            return None
        if len(hits) > 1 and not ignore:
            raise SqlError('Ambiguous UPSERT conflict; specify a target')
        return next(iter(hits))

    def remove_conflicting(self, t, schema, row, id):
        for hit in list(self.conflicting_rows(t, schema, row, id, None)):
            raw = t.get(self.row_key(schema, hit))
            if raw is not None:
                self.delete_row(t, schema, hit, self.row(schema, hit, raw))

    def replace_defaults(self, schema, given):
        given = dict(given)
        for c in schema['cols']:
            n = c['name']
            if c['notnull'] and not c['pk'] and (n not in given or given[n] is None):
                d = self.default_of(c)
                if d is not None:
                    given[n] = d
        return given

    def resolve_update_conflict(self, t, schema, id, given, mode):
        try:
            pk = schema['pk'] if schema.get('pk') is not None else 'rowid'
            new = Values.integer_key(given[pk])
            row = self.row(schema, new, Values.encode_row(self.make_row(schema, given, new)))
            self.check_constraints(schema, row)
        except SqlError as x:
            if mode == 'ignore' and re.match(r'(NOT NULL|CHECK|UNIQUE) constraint failed', str(x)):
                return False
            raise
        hits = self.conflicting_rows(t, schema, row, new, None)
        hits.pop(id, None)
        if not hits:
            return True
        if mode == 'ignore':
            return False
        for hit in list(hits):
            raw = t.get(self.row_key(schema, hit))
            if raw is not None:
                self.delete_row(t, schema, hit, self.row(schema, hit, raw))
        return True

    def replace_row(self, t, schema, id, old, given):
        pk = schema['pk'] if schema.get('pk') is not None else 'rowid'
        new = Values.integer_key(given[pk])
        new_key = self.row_key(schema, new)
        if new != id and t.get(new_key) is not None:
            raise SqlError('UNIQUE constraint failed: ' + self.qualified(schema, pk))
        raw = Values.encode_row(self.make_row(schema, given, new))
        row = self.row(schema, new, raw)
        self.check_constraints(schema, row)
        if new != id:
            t.delete(self.row_key(schema, id))
        self.index_row(t, schema, old, id, False)
        self.index_row(t, schema, row, new, True)
        t.put(new_key, raw)
        self.touch_foreign(schema, new)
        self.parent_changed(t, schema, id, new)
