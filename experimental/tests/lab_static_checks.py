#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Static safety/shape checks only; NOT Terraform init/validate or infrastructure tests."""
import json,pathlib,subprocess,tempfile,sys
R=pathlib.Path(__file__).resolve().parents[2];t=R/'experimental/tools/nfs-lab/terraform';d=json.loads((t/'main.tf.json').read_text());r=d['resource'];n=0

def check(b,desc):
    global n
    if not b:raise RuntimeError(desc)
    n+=1;print(desc,'PASS')
check(r['aws_instance']['client']['count']==2,'two independent clients declared')
check(r['aws_subnet']['lab']['count']==2 and r['aws_efs_mount_target']['lab']['count']==2,'two subnets and mount targets declared')
check(r['aws_efs_file_system']['lab']['encrypted'] is True,'EFS encryption at rest')
for i in r['aws_instance'].values():check(i['metadata_options']['http_tokens']=='required' and i['root_block_device']['encrypted'] is True,'IMDSv2 and encrypted boot volume')
for name,v in r['aws_vpc_security_group_ingress_rule'].items():
    if v['from_port']==2049:check(v.get('referenced_security_group_id')=='${aws_security_group.clients.id}' and 'cidr_ipv4' not in v,'NFS ingress restricted to client SG '+name)
    elif v['from_port']==22:check(v.get('cidr_ipv4')=='${var.operator_cidr}' or v.get('referenced_security_group_id')=='${aws_security_group.clients.id}','SSH restricted '+name)
    else:raise RuntimeError('unexpected ingress')
check('/32' in d['variable']['operator_cidr']['validation']['condition'],'operator CIDR constrained')
for s in (t/'client.sh',t/'nfs-server.sh',R/'experimental/tools/nfs-lab/mount-lab.sh'):
    subprocess.run(['bash','-n',str(s)],check=True);check(True,'shell syntax '+s.name)
subprocess.run(['php','-l',str(R/'experimental/tests/nfs_fault_probe.php')],check=True);check(True,'PHP syntax')
with tempfile.TemporaryDirectory() as td:
    p=pathlib.Path(td);base=[sys.executable,str(R/'experimental/tests/nfs_qualify_faults.py'),'--root',td,'--output',str(p/'result.json')]
    for flags in ([],['--peer','example.invalid'],['--local-control','--enable-network-and-reboot'],['--local-control','--peer','example.invalid']):
        x=subprocess.run(base+flags,capture_output=True,timeout=10);check(x.returncode!=0 and not (p/'result.json').exists(),'reject unsafe mode '+str(flags))
print(f'{n}/{n} static safety checks PASS; Terraform provider schema and live execution not tested')
