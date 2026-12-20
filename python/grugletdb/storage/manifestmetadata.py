"""Manifest and run-descriptor access with a bounded descriptor cache and metrics (src/ManifestMetadata.php).

read() validates a manifest the way PHP does (format, O1 index, engine, history boundary, every run descriptor through
RunDescriptor.from_array); pack() stores new run descriptors as immutable objects; objects() enumerates the blocks and
descriptor objects a state references.
"""
import collections
import json

from .canonical_json import encode_bytes
from .rundescriptor import RunDescriptor, _check_id, _is_int
from .writer import StorageError, same_runs

FORMAT = 4


def codec_decode(data):
    """Codec::decode: a JSON array or object, else StorageError."""
    try:
        v = json.loads(data.decode('utf-8') if isinstance(data, (bytes, bytearray)) else data,
                       parse_constant=lambda name: (_ for _ in ()).throw(ValueError(name)))
    except (ValueError, RecursionError) as e:
        raise StorageError('Invalid JSON object') from e
    if not isinstance(v, (dict, list)):
        raise StorageError('Expected JSON array or object')
    return v


def _identical(a, b):
    """PHP `===` on decoded arrays: same keys in the same order with identical values."""
    if isinstance(a, dict) and isinstance(b, dict):
        return list(a) == list(b) and all(_identical(a[k], b[k]) for k in a)
    if isinstance(a, list) and isinstance(b, list):
        return len(a) == len(b) and all(_identical(x, y) for x, y in zip(a, b))
    return type(a) is type(b) and a == b


class ManifestMetadata:
    def __init__(self, store, limit=4194304, reader=None):
        self.store, self.limit, self.reader = store, limit, reader
        self._cache, self._bytes = collections.OrderedDict(), 0
        self.metrics = {'descriptor_reads': 0, 'descriptor_hits': 0, 'descriptor_puts': 0}

    def _read_object(self, oid):
        return self.reader(oid) if self.reader is not None else self.store.get(oid)

    def clear(self):
        self._cache, self._bytes = collections.OrderedDict(), 0

    def _descriptor(self, oid, fresh=False):
        _check_id(oid)
        if not fresh and oid in self._cache:
            self.metrics['descriptor_hits'] += 1
            self._cache.move_to_end(oid)
            return self._cache[oid][0]
        raw = self._read_object(oid)
        self.metrics['descriptor_reads'] += 1
        doc = codec_decode(raw)
        r = doc.get('run') if isinstance(doc, dict) else None
        if not isinstance(doc, dict) or doc.get('format') != 'grugletdb-run-v1' or not isinstance(r, dict):
            raise StorageError('Invalid immutable run descriptor')
        RunDescriptor.from_array(r, True)
        r['_ref'] = oid
        n = len(raw)
        if not fresh and n <= self.limit:
            while self._cache and (self._bytes + n > self.limit or len(self._cache) >= 256):
                self._bytes -= self._cache.popitem(last=False)[1][1]
            self._cache[oid] = (r, n)
            self._bytes += n
        return r

    def read(self, oid, engine, fresh=False):
        return self.decode_manifest(codec_decode(self._read_object(oid)), engine, fresh)

    def decode_manifest(self, m, engine, fresh=False):
        """Validate and expand an already identity-checked manifest from this store."""
        if not isinstance(m, dict):
            m = {str(i): v for i, v in enumerate(m)}
        if not _is_int(m.get('format')) or m['format'] != FORMAT:
            raise StorageError('Invalid or incompatible manifest format')
        if m.get('sql_index_format') != 'O1' or engine != 'lsm-binary':
            raise StorageError('Invalid O1 manifest')
        state = m.get('state')
        if not isinstance(state, (dict, list)) or 'parent' not in m:
            raise StorageError('Invalid manifest format')
        parent = m['parent']
        if parent is not None:
            if not isinstance(parent, str):
                raise StorageError('Invalid parent identifier')
            _check_id(parent)
        if 'history_truncated' in m and (m['history_truncated'] is not True or parent is not None):
            raise StorageError('Invalid history boundary')
        if m.get('engine') != engine:
            raise StorageError('Engine mismatch')
        refs = state.get('run_refs') if isinstance(state, dict) else None
        if not isinstance(refs, list) or list(state) != ['run_refs']:
            raise StorageError('Invalid manifest run references')
        runs = []
        for ref in refs:
            if not isinstance(ref, str):
                raise StorageError('Invalid run reference')
            runs.append(self._descriptor(ref, fresh))
        m['state'] = {'runs': runs}
        return m

    def pack(self, state):
        """Store each new run descriptor as an immutable object and return the manifest state."""
        refs = []
        for r in state['runs']:
            if '_ref' in r:
                oid = r['_ref']
                if not _identical(self._descriptor(oid), r):
                    raise StorageError('Modified immutable run descriptor')
            else:
                oid = self.store.put(encode_bytes({'format': 'grugletdb-run-v1', 'run': r}))
                self.metrics['descriptor_puts'] += 1
            refs.append(oid)
        return {'run_refs': refs}

    @staticmethod
    def objects(state):
        for run in state['runs']:
            last = None
            for block in run['blocks']:
                if block['id'] != last:
                    yield block['id']
                last = block['id']
            if '_ref' in run:
                yield run['_ref']

    same_runs = staticmethod(same_runs)
