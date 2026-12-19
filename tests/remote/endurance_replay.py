#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent evidence check: exact acknowledged rows, not server certification. Optional request-price inputs are operator supplied."""
import argparse,gzip,hashlib,json,pathlib,sys
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parents[2]/'tests/storage'))
from ledger import verify
p=argparse.ArgumentParser(description=__doc__);p.add_argument('work',type=pathlib.Path,nargs='+');p.add_argument('--get-per-1000',type=float);p.add_argument('--put-per-1000',type=float);p.add_argument('--delete-per-1000',type=float);a=p.parse_args()
if not __debug__:p.error('assertions required')
rates=[a.get_per_1000,a.put_per_1000,a.delete_per_1000]
if any(x is not None for x in rates) and not all(x is not None and 0<=x<float('inf') for x in rates):p.error('provide all three finite nonnegative rates')
for work in a.work:
    report=json.loads((work/'report.json').read_text());count=0
    if 'backend_declared' in report:
        expected=[[0,'seed']];verified_epochs=0;lat=[]
        for row in report['epochs']:
            ep=work/f"epoch-{row['epoch']:05d}";obs=ep/'observed.json'
            if not obs.exists():break
            records=[json.loads(line) for log in sorted(ep.glob('worker-*.jsonl'),key=lambda p:int(p.stem.split('-')[-1])) for line in log.read_text().splitlines()];acks=[r['ack'] for r in records if 'ack' in r];assert len(acks)==row['acks'];assert all(v==[len(expected)+i,'event-'+str(len(expected)+i)] for i,v in enumerate(acks));expected.extend(acks);assert json.loads(obs.read_text())['rows']==expected;count+=len(acks);verified_epochs+=1;lat.extend(r['us']/1000 for r in records if 'ack' in r)
            if (ep/'restore.json').exists():assert json.loads((ep/'restore.json').read_text())['rows']==expected
        assert verified_epochs>0;assert report['status']=='FAIL' or count==report['acknowledged'];r={'run':work.name,'status':report['status'],'independently_reconciled_acks':count,'verified_epochs':verified_epochs,'p99_ms':sorted(lat)[(99*len(lat)+99)//100-1]}
        requests=report.get('failure_simulator',report['epochs'][verified_epochs-1].get('simulator',{})).get('requests')
        if requests:
            r['simulated_requests']={k:requests[k] for k in ('GET','PUT','DELETE')};assert requests['bad_signatures']==0
            if rates[0] is not None:r['illustrative_request_cost_in_input_currency']=sum(requests[k]*rate/1000 for k,rate in zip(('GET','PUT','DELETE'),rates));r['cost_limitation']='simulated request volume; excludes storage, transfer, KMS and real billing/error treatment'
    else:
        for row in report['epochs']:
            ep=work/f"epoch-{row['epoch']:06d}"/'evidence.json.gz';assert hashlib.sha256(ep.read_bytes()).hexdigest()==row['evidence_sha256'];e=json.loads(gzip.decompress(ep.read_bytes()));acks={v[0]:v for v in e['acks']};assert len(acks)==len(e['acks'])==row['acknowledged'];assert verify(e['final'],acks)==len(acks);count+=len(acks)
        assert count==report['acknowledged'];r={'run':work.name,'status':report['status'],'independently_reconciled_acks':count,'verified_epochs':len(report['epochs'])}
    print(json.dumps(r),flush=True)
