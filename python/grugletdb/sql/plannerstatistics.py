"""Planner statistics (port of src/Sql/PlannerStatistics.php)."""
from . import codec as Codec
from . import values as Values
from .result import Result
from .values import SqlError


def _is_int(v):
    return isinstance(v, int) and not isinstance(v, bool)


class PlannerStatistics:
    def analyze_table(self, t, name):
        schema = self.schema(t, name)
        rows = 0
        work = 0
        stats = {}
        for _ in self.raw_rows(t, schema):
            work += 1
            if work > 2000000:
                raise SqlError('ANALYZE scan budget exceeded')
            rows += 1
        if len(schema.get('indexes') or []) > 128:
            raise SqlError('ANALYZE index budget exceeded')
        for idx in schema.get('indexes') or []:
            width = len(idx['cols'])
            distinct = [0] * width
            previous = None
            n = 0
            prefix = self.index_prefix(idx)
            for key, raw in t.range(prefix, self.prefix_end(prefix)):
                work += 1
                if work > 2000000:
                    raise SqlError('ANALYZE scan budget exceeded')
                parts = key[len(prefix):].split(b':')
                suffix = parts.pop()
                if len(parts) != width or len(suffix) != 16:
                    raise SqlError('Invalid index entry during ANALYZE')
                if raw != b'' and len(Values.decode_row(raw)) != width:
                    raise SqlError('Invalid covering payload during ANALYZE')
                first = 0
                if previous is not None:
                    while first < width and parts[first] == previous[first]:
                        first += 1
                for i in range(first, width):
                    distinct[i] += 1
                previous = parts
                n += 1
            if n != rows:
                raise SqlError('Index row count mismatch during ANALYZE')
            mean = []
            for d in distinct:
                v = 0 if d == 0 else (n + d - 1) // d
                if v == 2 and n * 10 <= d * 11:
                    v = 1
                mean.append(v)
            stats[idx['id']] = {'distinct': distinct, 'mean': mean}
        schema['planner_stats'] = {'version': 1, 'rows': rows, 'indexes': stats if stats else []}
        t.put(self.schema_key(name), Codec.encode(schema))
        return Result()
    def estimated_prefix(self, schema, idx, n):
        """Advisory only. A stale or malformed estimate may never change row matching."""
        stats = schema.get('planner_stats')
        if (not isinstance(stats, dict)
                or stats.get('version') != 1 or not _is_int(stats.get('version'))
                or not _is_int(stats.get('rows'))
                or stats['rows'] < 0
                or stats['rows'] > 2000000
                or not isinstance(stats.get('indexes'), dict)):
            return None
        entry = stats['indexes'].get(idx['id'])
        if not isinstance(entry, dict) or not isinstance(entry.get('mean'), list):
            return None
        mean = entry['mean']
        v = mean[n - 1] if 0 <= n - 1 < len(mean) else None
        return max(1, v) if _is_int(v) and 0 <= v <= stats['rows'] else None
