"""One optimistic transaction with the SQL layer's extras (statement undo, savepoints, range helpers).

Port of the parts of src/Transaction.php that Connection uses, on top of writer.Transaction.
"""

from bisect import bisect_left, insort  # noqa: E402

from ..storage import writer  # noqa: E402


class LogicException(Exception):
    pass


class SqlTransaction(writer.Transaction):
    def __init__(self, db, snapshot=writer._HEAD):
        self.statement_undo = None
        self.savepoints = []
        self._wsorted = None
        super().__init__(db, snapshot)

    def _write_keys(self):
        """Sorted keys of the writes, kept in step so that a range read does not walk every write."""
        if self._wsorted is None:
            self._wsorted = sorted(self.writes)
        return self._wsorted

    def _overlay(self, items, lo, hi):
        keys = self._write_keys()
        a = 0 if lo is None else bisect_left(keys, lo)
        b = len(keys) if hi is None else bisect_left(keys, hi)
        merged = dict(items)
        for k in keys[a:b]:
            merged[k] = self.writes[k]
        return [(k, merged[k]) for k in sorted(merged) if merged[k] is not None]

    def _active(self):
        if self.closed:
            raise LogicException('Transaction closed')

    def _remember_statement_write(self, key):
        if self.statement_undo is None or key in self.statement_undo:
            return
        self.statement_undo[key] = (key in self.writes, self.writes.get(key))

    def put(self, key, value):
        self.get(key)
        key = bytes(key)
        self._remember_statement_write(key)
        if self._wsorted is not None and key not in self.writes:
            insort(self._wsorted, key)
        self.writes[key] = bytes(value)

    def delete(self, key):
        self.get(key)
        key = bytes(key)
        self._remember_statement_write(key)
        if self._wsorted is not None and key not in self.writes:
            insort(self._wsorted, key)
        self.writes[key] = None

    def estimate(self, lo, hi, limit):
        """Keys of the snapshot in [lo, hi), counted up to limit; advice for choosing between indexes only."""
        self._active()
        n = 0
        if limit > 0 and lo < hi:
            for _ in self.db.engine.range(self.base_state, lo, hi):
                n += 1
                if n >= limit:
                    break
        return n

    def last_in_range(self, lo, hi):
        self._active()
        best = None
        top = None
        for k, v in self.writes.items():
            if v is not None and k >= lo and k < hi and (top is None or k > top):
                top = k
        if top is not None:
            best = (top, self.writes[top])
        for k, v in self.db.engine.range(self.base_state, lo, hi, True):
            if best is not None and k <= best[0]:
                break
            if k in self.writes:
                continue
            best = (k, v)
            break
        frm = best[0] if best is not None else lo
        self.ranges[(frm, hi)] = (frm, hi)
        return best

    def atomic_statement(self, work):
        self._active()
        if self.statement_undo is not None:
            raise LogicException('Nested atomic statement')
        self.statement_undo = {}
        try:
            return work(self)
        except BaseException:
            for key, (existed, value) in self.statement_undo.items():
                if existed:
                    self.writes[key] = value
                else:
                    self.writes.pop(key, None)
            self._wsorted = None
            raise
        finally:
            self.statement_undo = None

    def savepoint(self, name):
        self._active()
        if len(self.savepoints) >= 64:
            raise LogicException('Savepoint limit')
        self.savepoints.append([name, dict(self.writes)])

    def _savepoint_index(self, name):
        for i in range(len(self.savepoints) - 1, -1, -1):
            if self.savepoints[i][0] == name:
                return i
        raise LogicException('No such savepoint: ' + name)

    def rollback_to(self, name):
        self._active()
        i = self._savepoint_index(name)
        self.writes = dict(self.savepoints[i][1])
        self._wsorted = None
        self.savepoints = self.savepoints[:i + 1]

    def release_savepoint(self, name):
        self._active()
        self.savepoints = self.savepoints[:self._savepoint_index(name)]

    def savepoint_count(self):
        return len(self.savepoints)

    def rollback(self):
        self._active()
        super().rollback()
