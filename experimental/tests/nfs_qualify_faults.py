#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Disposable Linux lab only. Local control uses SIGSTOP/SIGKILL, never claims real NFS."""
import argparse, ipaddress, json, os, pathlib, select, shlex, signal, subprocess, sys, time, uuid
R=pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0,str(R/'experimental/tests'))
from nfs_qualify import check_mount, require

def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--root',required=True,type=pathlib.Path);p.add_argument('--output',required=True,type=pathlib.Path)
    p.add_argument('--peer');p.add_argument('--local-control',action='store_true');p.add_argument('--confirm-disposable-lab',action='store_true');p.add_argument('--enable-network-and-reboot',action='store_true');p.add_argument('--timeout',type=int,default=240);p.add_argument('--hold-seconds',type=int,default=5)
    a=p.parse_args();require(__debug__,'assertions must be enabled');require(bool(a.peer)!=a.local_control,'choose local control or peer');require(1<=a.hold_seconds<=20 and a.timeout>=120,'bounds');require(a.root.is_absolute() and a.root.is_dir(),'existing absolute scratch parent required');require(not a.output.exists(),'report already exists');require(a.local_control or (a.confirm_disposable_lab and a.enable_network_and_reboot),'explicit disposable lab and disruptive fault confirmations required');require(not a.local_control or not a.enable_network_and_reboot,'no disruptive flags in local mode');require(not a.peer or not a.peer.startswith('-'),'invalid peer');
    run=uuid.uuid4().hex;root=a.root/('m122-'+run);result={'schema':1,'run_id':run,'scope':'local_control' if a.local_control else 'two_client_nfs41_disruptive','status':'FAIL','cases':[],'scratch':str(root),'limitations':['no server power loss','no proof of storage durability','no EFS service identity or TLS attestation','no production qualification']};workers=[];undo=None
    def save():
        tmp=a.output.with_name(a.output.name+'.tmp');tmp.write_text(json.dumps(result,indent=2)+'\n');os.replace(tmp,a.output)
    def command(peer,cmd):
        if peer and a.peer:return ['ssh','-o','BatchMode=yes','-o','StrictHostKeyChecking=yes','-o','ConnectTimeout=5','-o','ServerAliveInterval=5','-o','ServerAliveCountMax=2',a.peer,shlex.join(list(map(str,cmd))) ]
        return list(map(str,cmd))
    def call(peer,cmd,timeout=None):return subprocess.check_output(command(peer,cmd),text=True,stderr=subprocess.PIPE,timeout=timeout or a.timeout)
    def start(peer,cmd):
        proc=subprocess.Popen(command(peer,cmd),text=True,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE);workers.append(proc);return proc
    def line(proc,timeout=None):
        require(select.select([proc.stdout],[],[],timeout or a.timeout)[0],'worker readiness timeout');s=proc.stdout.readline();require(bool(s),'worker exited before readiness');return json.loads(s)
    def finish(proc):
        out,err=proc.communicate(timeout=a.timeout);require(proc.returncode==0,f'worker failed {proc.returncode}: {err[-600:]}');return json.loads(out)
    def probe(path,mode,action,*extra):return ['php',R/'experimental/tests/nfs_fault_probe.php',path,mode,run,action,*extra]
    def pc(peer,path,mode,action,*extra):return json.loads(call(peer,probe(path,mode,action,*extra)))
    def info(peer):return json.loads(call(peer,['python3',R/'experimental/tests/nfs_agent.py','info',a.root,run],20))
    def record(name,**kw):result['cases'].append(dict(name=name,status='PASS',**kw));save();print(name,'PASS',flush=True)
    try:
        i0,i1=info(0),info(1);result['clients']=[i0,i1];require(i0['source_digest']==i1['source_digest'] and i0['php']==i1['php'],'source or PHP mismatch')
        paths=[R/'experimental/tests/nfs_fault_probe.php',R/'experimental/tests/nfs_qualify_faults.py'];require(call(0,['sha256sum',*paths])==call(1,['sha256sum',*paths]),'fault harness mismatch')
        if not a.local_control:
            require(i0['boot']!=i1['boot'],'not distinct kernels');check_mount(i0);check_mount(i1)
            # Target is taken from the actual mounted NFS client, not arbitrary input.
            options=dict(x.split('=',1) for x in i1['mount']['options'].split(',') if '=' in x);address=str(ipaddress.IPv4Address(options['addr']));require(ipaddress.IPv4Address(address).is_private and not ipaddress.IPv4Address(address).is_loopback,'private IPv4 raw NFS target required');result['partition_target']=address
            require(pathlib.Path('/mnt/grugletdb-efs/qualification')==a.root or pathlib.Path('/mnt/grugletdb-nfs/qualification')==a.root,'use dedicated lab root');require(ipaddress.IPv4Address(address) in ipaddress.IPv4Network('10.84.0.0/16'),'lab VPC target only')
        root.mkdir(mode=0o700);marker=root/'identity';marker.write_text(run);require(call(1,['cat',marker])==run,'not same shared storage');record('preflight_shared_marker')
        all_ids={}
        for mode in ('plain','encrypted'):
            packets=None;db=root/mode;ack=pc(0,db,mode,'seed','seed','0')['ack'];proc=start(1,probe(db,mode,'gated-write','peer','2'));ready=line(proc);require(ready['ready'] is True,'not ready')
            if a.local_control:os.kill(proc.pid,signal.SIGSTOP)
            else:
                rule=['-d',address+'/32','-p','tcp','--dport','2049','-m','comment','--comment','gdb-m122-'+run+'-'+mode,'-j','DROP'];unit='gdb-m122-'+run+'-'+mode
                # Independent rollback is scheduled before blocking. SSH itself is not blocked.
                undo=['sudo','-n','iptables','-w','-D','OUTPUT',*rule]
                call(1,['sudo','-n','systemd-run','--unit='+unit,'--on-active=90s','/usr/sbin/iptables','-w','-D','OUTPUT',*rule],15)
                call(1,['sudo','-n','iptables','-w','-I','OUTPUT','1',*rule],15)
                call(1,['sudo','-n','iptables','-w','-C','OUTPUT',*rule],15)
            started=time.monotonic();proc.stdin.write('GO\n');proc.stdin.flush();time.sleep(a.hold_seconds)
            require(not select.select([proc.stdout],[],[],0)[0] and proc.poll() is None,'peer returned during fault')
            other=pc(0,db,mode,'write','local','1')['ack'];require(not select.select([proc.stdout],[],[],0)[0] and proc.poll() is None,'peer returned during fault or rollback timer expired')
            if a.local_control:os.kill(proc.pid,signal.SIGCONT)
            else:
                call(1,['sudo','-n','iptables','-w','-C','OUTPUT',*rule],15)
                counters=call(1,['sudo','-n','iptables','-w','-L','OUTPUT','-v','-x','-n'],15)
                hits=[int(x.split()[0]) for x in counters.splitlines() if 'gdb-m122-'+run+'-'+mode in x];require(len(hits)==1 and hits[0]>0,'no packets observed at fault rule');packets=hits[0]
                call(1,undo,15);undo=None
            elapsed=time.monotonic()-started;peer_ack=finish(proc)['ack'];ids=[ack,other,peer_ack];require(len(set(ids))==3,'duplicate transaction IDs')
            for h in (0,1):
                observed=pc(h,db,mode,'inspect',*ids);require(observed['integrity'] and observed['rows']=={'seed':'0','local':'1','peer':'2'} and observed['statuses']==dict.fromkeys(ids,'committed'),'ACK reconciliation or integrity failure')
            all_ids[mode]=ids;record(mode+('_sigstop_resume' if a.local_control else '_network_partition_resume'),seconds=round(elapsed,3),acks=ids,dropped_packets=packets)
        # Lock holder on peer; local SIGKILL or actual client reboot. Verify competing flock, then reacquisition.
        lockdir=root/'lock';lockdir.mkdir();raw=lambda action,mode:['php',R/'experimental/tests/nfs_probe.php',lockdir,'plain',action,mode]
        holder=start(1,raw('raw-hold','exclusive'));require(line(holder)['ready'],'holder not ready');require(json.loads(call(0,raw('raw-try','exclusive')))['blocked'],'lock not exclusive')
        if a.local_control:
            holder.kill();holder.communicate(timeout=10);require(holder.returncode==-signal.SIGKILL,'holder not killed');newboot=i1['boot']
        else:
            try:call(1,['sudo','-n','systemctl','reboot','--no-block'],15)
            except (subprocess.CalledProcessError,subprocess.TimeoutExpired):pass
            deadline=time.monotonic()+a.timeout;newboot=None
            while time.monotonic()<deadline:
                try:
                    j=info(1);check_mount(j)
                    if j['boot']!=i1['boot'] and j['source_digest']==i0['source_digest'] and j['php']==i0['php'] and call(1,['cat',marker],10)==run:newboot=j['boot'];break
                except (OSError,ValueError,RuntimeError,subprocess.SubprocessError):pass
                time.sleep(3)
            require(newboot is not None,'reboot or shared mount recovery not observed')
        deadline=time.monotonic()+a.timeout
        while time.monotonic()<deadline:
            r=json.loads(call(0,raw('raw-try','exclusive')))
            if r['acquired']:break
            require(r['blocked'],'unexpected lock failure');time.sleep(1)
        else:raise RuntimeError('lock reclaim/release timeout')
        for mode in ('plain','encrypted'):
            db=root/mode;tx=pc(1,db,mode,'write','after-recovery','3')['ack']
            for h in (0,1):
                ids=[*all_ids[mode],tx];j=pc(h,db,mode,'inspect',*ids);require(j['integrity'] and j['rows']=={'seed':'0','local':'1','peer':'2','after-recovery':'3'} and j['statuses']==dict.fromkeys(ids,'committed'),'post-recovery verification')
        require(json.loads(call(1,raw('raw-try','exclusive')))['acquired'],'peer cannot reacquire lock')
        record('local_sigkill_lock_release' if a.local_control else 'peer_reboot_lock_release',old_boot=i1['boot'],new_boot=newboot,post_recovery_acks=2)
        result['status']='PASS_LOCAL_FAULT_CONTROL' if a.local_control else 'PASS_TWO_CLIENT_SELECTED_FAULTS';save()
    except BaseException as e:result['error']=type(e).__name__+': '+str(e);save();raise
    finally:
        if undo is not None:
            try:call(1,undo,15)
            except Exception:print('Manual rollback required; independent rollback timer was requested. Verify peer firewall.',file=sys.stderr)
        for proc in workers:
            if proc.poll() is None:
                if a.local_control:proc.kill()
                else:proc.terminate()
                try:proc.communicate(timeout=5)
                except subprocess.TimeoutExpired:proc.kill()
        print('Scratch retained:',root,flush=True)
if __name__=='__main__':main()
