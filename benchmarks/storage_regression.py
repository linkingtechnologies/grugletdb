#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Compare matched storage trials; performance flags are advisory, invalid evidence is fatal."""
import argparse
import json
import math
import statistics
from pathlib import Path

# M2.A run 49080722725, three trials, 1000 rows, 30 ops per worker.
# Values are median ops/s and median trial p95 ms, respectively.
BASELINE = {
    ('lsm-group',0,1,'disjoint'):(338.8,3.562),
    ('lsm-group',32,1,'disjoint'):(330.5,3.473),
    ('lsm-o1',0,1,'disjoint'):(338.4,3.497),
    ('lsm-o1',32,1,'disjoint'):(311.2,4.884),
    ('sqlite-wal',0,1,'disjoint'):(1718.6,.466),
    ('lsm-group',0,1,'mixed'):(1310,3.172),
    ('lsm-group',32,1,'mixed'):(1388.9,3.293),
    ('lsm-o1',0,1,'mixed'):(1536.6,2.636),
    ('lsm-o1',32,1,'mixed'):(1475.9,2.937),
    ('sqlite-wal',0,1,'mixed'):(3632.9,.408),
    ('lsm-group',0,4,'disjoint'):(512.6,11.297),
    ('lsm-group',32,4,'disjoint'):(431.7,14.027),
    ('lsm-o1',0,4,'disjoint'):(367.7,16.281),
    ('lsm-o1',32,4,'disjoint'):(361.2,16.834),
    ('sqlite-wal',0,4,'disjoint'):(1658.4,.485),
    ('lsm-group',0,4,'mixed'):(1944.3,8.85),
    ('lsm-group',32,4,'mixed'):(1921,8.385),
    ('lsm-o1',0,4,'mixed'):(1852.1,7.77),
    ('lsm-o1',32,4,'mixed'):(1683.8,10.153),
    ('sqlite-wal',0,4,'mixed'):(4385.7,.493),
}
def compare(report):
    grouped = {k:{} for k in BASELINE}
    for row in report['results']:
        k = (row['engine'],row['threshold'],row['workers'],row['mode'])
        trial = row['trial']
        if (k not in grouped or type(trial) is not int or trial not in (1,2,3)
                or trial in grouped[k] or row['rows'] != 1000 or row['ops_per_worker'] != 30
                or row['verified'] is not True):
            raise ValueError(f'unmatched or unverified trial {k}/{trial}')
        values = (row['ops_s'],row['p95_ms'])
        if any(type(x) not in (float,int) or not math.isfinite(x) or x <= 0 for x in values):
            raise ValueError(f'invalid timings {k}/{trial}')
        grouped[k][trial] = values
    if any(set(v) != {1,2,3} for v in grouped.values()):
        raise ValueError('incomplete trial matrix')
    med = {k:tuple(statistics.median(v[i] for v in trials.values()) for i in (0,1))
           for k,trials in grouped.items()}
    rows = []
    for k,b in BASELINE.items():
        if k[0] == 'sqlite-wal':
            continue
        ref = ('sqlite-wal',0,k[2],k[3])
        now = med[k]
        throughput = now[0]/b[0]
        latency = now[1]/b[1]
        normalized = throughput/(med[ref][0]/BASELINE[ref][0])
        # Flag when both absolute and reference-relative throughput drop
        # materially, or latency alone doubles. Do not equate SQLite drift
        # with hardware drift; this is an investigative signal only.
        flags = []
        if throughput < .75 and normalized < .75:
            flags.append('throughput_drop')
        if latency > 2:
            flags.append('latency_growth')
        rows.append(dict(engine=k[0],threshold=k[1],workers=k[2],mode=k[3],
                         baseline_ops_s=b[0],current_ops_s=now[0],
                         baseline_p95_ms=b[1],current_p95_ms=now[1],
                         throughput_ratio=throughput,latency_ratio=latency,
                         sqlite_relative_throughput_ratio=normalized,flags=flags))
    return dict(schema=1,baseline_run=49080722725,status='REVIEW' if any(r['flags'] for r in rows) else 'PASS',
                advisory=True,rows=rows)

def self_test():
    rows = [dict(engine=k[0],threshold=k[1],workers=k[2],mode=k[3],trial=t,
                 rows=1000,ops_per_worker=30,verified=True,ops_s=v[0],p95_ms=v[1])
            for k,v in BASELINE.items() for t in (1,2,3)]
    assert compare({'results':rows})['status']=='PASS'
    for row in rows:
        if row['engine']=='lsm-o1':
            row['ops_s'] *= .5
            row['p95_ms'] *= 3
    assert compare({'results':rows})['status']=='REVIEW'
    for invalid in (rows[:-1],rows+[rows[0]], [dict(rows[0],verified=False)]+rows[1:]):
        try:
            compare({'results':invalid})
        except ValueError:
            pass
        else:
            raise AssertionError('invalid report accepted')

def main():
    p=argparse.ArgumentParser()
    p.add_argument('--input',type=Path,required=True)
    p.add_argument('--output',type=Path,required=True)
    args=p.parse_args()
    self_test()
    result=compare(json.loads(args.input.read_text()))
    args.output.write_text(json.dumps(result,indent=2)+'\n')
    print('Storage performance advisory:',result['status'])
    for row in result['rows']:
        if row['flags']:
            print('::warning::'+str(row))
if __name__=='__main__':
    main()
