#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent manifest fixtures, exercised against durable local stores."""
import json, pathlib, subprocess, tempfile, struct
from vectors import block, block2, bloom, sha
ROOT=pathlib.Path(__file__).resolve().parents[2]
def raw(doc):return json.dumps(doc,separators=(',',':')).encode()
run={'min':'61','max':'63','blocks':[{'min':'61','max':'62','id':sha(block)},{'min':'63','max':'63','id':sha(block2)}],'bloom':bloom([b'a',b'b',b'c']),'count':3}
descriptor=raw({'format':'grugletdb-run-v1','run':run})
def read_snapshot(directory, head):
    def obj(oid):
        data=(directory/'objects'/oid).read_bytes()
        assert sha(data)==oid, 'object identity'
        return data
    m=json.loads(obj(head))
    state=m['state']
    if m['format']==1: runs=state['runs']
    else:
        entries=state['run_entries'] if m['format']==3 else state['run_refs']
        runs=[json.loads(obj(e))['run'] if isinstance(e,str) else e for e in entries]
    visible={}
    for run in runs:
        for b in run['blocks']:
            data=obj(b['id'])
            if 'offset' in b:
                assert data[:4]==b'GDP1'
                data=data[b['offset']:b['offset']+b['length']]
                if 'sha256' in b: assert sha(data)==b['sha256']
            assert data[:4]==b'GDB3'
            pos=4
            while pos<len(data):
                kl,vl=struct.unpack_from('>II',data,pos);pos+=8
                k=data[pos:pos+kl];pos+=kl
                v=None if vl==0xffffffff else data[pos:pos+vl]
                if v is not None: pos+=vl
                assert pos<=len(data)
                visible.setdefault(k,v)
    return m,{k:v for k,v in visible.items() if v is not None}

for version in (4,):
    state={1:{'runs':[run]},2:{'run_refs':[sha(descriptor)]},3:{'run_entries':[sha(descriptor)]},4:{'run_refs':[sha(descriptor)]}}[version]
    manifest={'format':version,'engine':'lsm-binary','parent':None,'tx':None,'time_us':1,'state':state}
    if version==4:manifest['sql_index_format']='O1'
    payload={'objects':[x.hex() for x in (block,block2,descriptor)],'manifest':raw(manifest).hex(),'head':sha(raw(manifest)),'version':version}
    with tempfile.TemporaryDirectory() as td:
        result=subprocess.run(['php','-n',str(ROOT/'spec/conformance/manifest_check.php'),str(pathlib.Path(td)/'db')],input=json.dumps(payload),text=True,capture_output=True,timeout=60)
        if result.returncode:raise RuntimeError(result.stdout+result.stderr)
        reply=json.loads(result.stdout)
        directory=pathlib.Path(td)/'db'
        m,rows=read_snapshot(directory,reply['head'])
        assert reply['version']==version and m['parent']==payload['head']
        assert rows=={b'a':b'\x00\xff',b'c':b'',b'd':b'new'}
        print(f'PASS v{version} independent bidirectional object decoding',flush=True)
