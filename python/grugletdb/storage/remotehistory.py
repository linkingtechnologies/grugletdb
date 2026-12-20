"""Experimental S3 history inventory (src/RemoteHistory.php): non-destructive, verified, never authorizes deletion."""
from .manifestmetadata import ManifestMetadata, codec_decode
from .s3 import S3Store, validate_request
from .writer import Conflict, StorageError


def reachability(db):
    """Verified inventory of an S3 v9 database; same report as PHP's RemoteHistory::reachability."""
    s = db.store
    if not isinstance(s, S3Store):
        raise RuntimeError('Requires S3 v9')
    engine = db.engine.name()
    metadata = ManifestMetadata(s, reader=lambda oid: s.get(oid, True))
    c = s.control()
    roots, live, manifests = [], {}, {}
    for p in c['pins'].values():
        roots.append(p['manifest_id'])
    for p in c['readers'].values():
        roots.append(p['snapshot'])
    for key, p in c['queue'].items():
        raw = s.get(p['object'], True)
        r = codec_decode(raw)
        validate_request(r)
        if 't:' + r['id'] != key or p['snapshot'] != r['snapshot'] or len(raw) != p['bytes']:
            raise StorageError('Queue inventory mismatch')
        roots.append(p['snapshot'])
        live[p['object']] = True
    for p in c['receipts'].values():
        s.get(p['object'], True)
        live[p['object']] = True
        roots.append(p['head'])
    h = c['head']
    while h is not None:
        if h in manifests:
            raise StorageError('Manifest cycle')
        manifests[h] = True
        live[h] = True
        m = metadata.read(h, engine, True)
        for oid in ManifestMetadata.objects(m['state']):
            if oid not in live:
                s.get(oid, True)
            live[oid] = True
        h = m['parent']
    for root in roots:
        if root is not None and root not in manifests:
            raise StorageError('Protected snapshot not in confirmed history')
    if s.control()['revision'] != c['revision']:
        raise Conflict('Control changed during inventory; repeat')
    return {'revision': c['revision'], 'manifests': len(manifests), 'objects': len(live),
            'reader_pins': len(c['readers']), 'pending': len(c['queue']), 'receipts': len(c['receipts']),
            'deletion_authorized': False}
