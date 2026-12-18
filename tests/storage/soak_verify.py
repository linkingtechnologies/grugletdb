#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import gzip, hashlib, json, pathlib, sys
from ledger import verify

def check(p):
    if not __debug__:raise RuntimeError('Assertions required')
    r=json.loads((p/'report.json').read_text());assert r['status']=='PASS' and r['elapsed_seconds']>=r['target_seconds'] and r['epochs']
    n=0
    for i,e in enumerate(r['epochs']):
        assert e['epoch']==i and e['acknowledged']==r['workers']*r['ops']
        f=p/f'epoch-{i:06d}/evidence.json.gz';assert hashlib.sha256(f.read_bytes()).hexdigest()==e['evidence_sha256']
        with gzip.open(f,'rt') as fp:v=json.load(fp)
        acks={x[0]:x for x in v['acks']};assert len(acks)==len(v['acks'])==e['acknowledged']
        assert set(acks)=={i*1000000000+w*1000000+k+1 for w in range(r['workers']) for k in range(r['ops'])}
        n+=verify(v['final'],acks)
    assert n==r['acknowledged'];return dict(mode=r['mode'],epochs=len(r['epochs']),verified=n)
if __name__=='__main__':print(json.dumps(check(pathlib.Path(sys.argv[1]))))
