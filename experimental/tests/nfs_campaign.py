#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Repeated M11.5 functional qualification with fresh scratch per round, optional M12.2 faults. Not persistent-db endurance."""
import argparse,json,pathlib,subprocess,sys,time,shutil,os
R=pathlib.Path(__file__).resolve().parents[2]
p=argparse.ArgumentParser(description=__doc__);p.add_argument('--root',required=True,type=pathlib.Path);p.add_argument('--work',required=True,type=pathlib.Path);p.add_argument('--peer');p.add_argument('--local-control',action='store_true');p.add_argument('--confirm-disposable-lab',action='store_true');p.add_argument('--enable-network-and-reboot',action='store_true');p.add_argument('--seconds',type=int,default=3600);p.add_argument('--max-rounds',type=int,default=1000);p.add_argument('--ops',type=int,default=40);p.add_argument('--timeout',type=int,default=900);p.add_argument('--fault-every',type=int,default=0);p.add_argument('--min-free-mib',type=int,default=512);a=p.parse_args()
if not (bool(a.peer)!=a.local_control and a.root.is_absolute() and a.root.is_dir() and a.work.is_absolute() and 1<=a.seconds<=259200 and 1<=a.max_rounds<=10000 and 1<=a.ops<=1000 and a.timeout>=120 and a.fault_every>=0 and a.min_free_mib>=0 and (a.local_control or a.confirm_disposable_lab) and (not a.enable_network_and_reboot or not a.local_control) and (not a.fault_every or a.local_control or a.enable_network_and_reboot)):p.error('invalid bounds or missing disposable lab confirmation')
a.work.mkdir(mode=0o700,parents=False,exist_ok=False);r={'status':'RUNNING','scope':'repeated fresh database rounds; not persistent NFS endurance','target_seconds':a.seconds,'local_control':a.local_control,'rounds':[]};start=time.monotonic()
def save():
    tmp=a.work/'report.tmp'
    with tmp.open('w') as f:json.dump(r,f,indent=2);f.write('\n');f.flush();os.fsync(f.fileno())
    os.replace(tmp,a.work/'report.json')
def run(script,name,extra):
    out=a.work/(name+'.json');cmd=[sys.executable,str(R/'experimental/tests'/script),'--root',str(a.root),'--output',str(out),'--timeout',str(a.timeout),*(['--local-control'] if a.local_control else ['--peer',a.peer]),*extra]
    with (a.work/(name+'.log')).open('w') as f:subprocess.run(cmd,stdout=f,stderr=subprocess.STDOUT,check=True,timeout=a.timeout*20)
    v=json.loads(out.read_text());allowed={'PASS_LOCAL_CONTROL','PASS_LOCAL_FAULT_CONTROL'} if a.local_control else {'PASS_TWO_CLIENT_FUNCTIONAL','PASS_TWO_CLIENT_SELECTED_FAULTS'}
    if v['status'] not in allowed:raise RuntimeError('unexpected qualification status')
    return {'report':out.name,'status':v['status']}
save()
try:
    for i in range(a.max_rounds):
        if i and time.monotonic()-start>=a.seconds:break
        if shutil.disk_usage(a.root).free<a.min_free_mib*1024**2:raise RuntimeError('free space guard')
        row={'round':i,'functional':run('nfs_qualify.py',f'functional-{i:05d}',['--ops',str(a.ops)])};r['rounds'].append(row);save()
        if a.fault_every and (i+1)%a.fault_every==0:
            row['faults']=run('nfs_qualify_faults.py',f'faults-{i:05d}',['--hold-seconds','1']+([] if a.local_control else ['--confirm-disposable-lab','--enable-network-and-reboot']));save()
        print('PASS round',i+1,flush=True)
    r['elapsed_seconds']=time.monotonic()-start;r['status']='PASS_SHORT_CONTROL' if a.seconds<3600 else 'PASS_SELECTED_DURATION' if r['elapsed_seconds']>=a.seconds else 'INCOMPLETE_ROUND_CAP';save()
    if r['status']=='INCOMPLETE_ROUND_CAP':sys.exit(2)
except Exception as e:r.update(status='FAIL',error=str(e),elapsed_seconds=time.monotonic()-start);save();raise
