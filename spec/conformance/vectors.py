#!/usr/bin/env python3
"""Independent, deterministic wire vectors. Python stdlib only. Test keys are public, never operational."""
import base64, hashlib, hmac, json, pathlib, struct, sys
ROOT=pathlib.Path(__file__).resolve().parent
sha=lambda x:hashlib.sha256(x).hexdigest()
def hkdf(key,info):
    prk=hmac.digest(bytes(32),key,'sha256');return hmac.digest(prk,info+b'\x01','sha256')
def rec(k,v):return struct.pack('>II',len(k),0xffffffff if v is None else len(v))+k+(v or b'')
block=b'GDB3'+rec(b'a',b'\x00\xff')+rec(b'b',None)
block2=b'GDB3'+rec(b'c',b'')
pack=b'GDP1'+block+block2
row=b'GRS1'+struct.pack('>H',5)+b'\x00\x01'+struct.pack('>q',-42)+b'\x02'+struct.pack('>d',1.25)+b'\x03'+struct.pack('>I',3)+b'a\x00b'+b'\x04'+struct.pack('>I',2)+b'\x00\xff'
key=bytes(range(32));idkey=hkdf(key,b'GrugletDB M52 object identity v1')
domain=hmac.new(idkey,b'GrugletDB M52 domain v1','sha256').hexdigest()
objid=hmac.new(idkey,b'object\x00'+block,'sha256').hexdigest()
def bloom(keys,size=8):
    bits=bytearray(size)
    for key in keys:
        for p in struct.unpack('>IIII',hashlib.sha256(key).digest()[:16]):
            p%=size*8;bits[p//8]|=1<<(p%8)
    return base64.b64encode(bits).decode()
run={'min':'61','max':'63','blocks':[{'min':'61','max':'62','id':sha(pack),'offset':4,'length':len(block),'sha256':sha(block),'pack_size':len(pack)},{'min':'63','max':'63','id':sha(pack),'offset':4+len(block),'length':len(block2),'sha256':sha(block2),'pack_size':len(pack)}],'bloom':bloom([b'a',b'b',b'c']),'count':3}
descriptor=json.dumps({'format':'grugletdb-run-v1','run':run},separators=(',',':')).encode()
manifest={'format':4,'engine':'lsm-binary','parent':None,'tx':None,'time_us':1,'state':{'run_refs':[sha(descriptor)]},'sql_index_format':'O1'}
raw=json.dumps(manifest,separators=(',',':')).encode()
v={'version':1,'test_key_hex':key.hex(),'GRS1_hex':row.hex(),'GDB3_hex':block.hex(),'GDB3_sha256':sha(block),'GDP1_hex':pack.hex(),'GDP1_sha256':sha(pack),'encrypted_identity_domain':domain,'encrypted_block_id':objid,'descriptor_hex':descriptor.hex(),'descriptor_sha256':sha(descriptor),'manifest_hex':raw.hex(),'manifest_sha256':sha(raw),'visible_rows_hex':[['61','00ff'],['63','']]}
p=ROOT/'vectors-v1.json';output=json.dumps(v,indent=2)+'\n'
if '--write' in sys.argv:p.write_text(output)
else:
    assert p.read_text()==output,'vector drift';print('PASS independent vectors reproducible')
