#!/usr/bin/env python3
"""Local STS/KMS wire simulator; signatures independently checked with botocore, not AWS validation."""
import base64, datetime, hashlib, hmac, json, os, re, secrets, subprocess, tempfile, threading, urllib.parse
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
from botocore.auth import SigV4Auth
from botocore.awsrequest import AWSRequest
from botocore.credentials import Credentials
import mock_s3 as s3
ROOT=s3.ROOT
BASE=('TESTBASEACCESS1234567','base-secret-test-only','base-test-token')
ROLE=('ASIAEXAMPLE0123456789','A'*40,'test-session-role')
ARN='arn:aws:kms:us-east-1:123456789012:key/12345678-1234-1234-1234-123456789abc'
class Server(ThreadingHTTPServer):
 daemon_threads=True
 def __init__(self):
  super().__init__(('127.0.0.1',0),Handler);self.fault='';self.short=False;self.blobs={};self.stats={'sts':0,'kms':0,'bad_signatures':0,'redirect_followed':0};self.lock=threading.Lock()
class Handler(BaseHTTPRequestHandler):
 protocol_version='HTTP/1.1'
 def log_message(self,*a):pass
 def reply(self,status,data=b'',**headers):
  self.send_response(status);self.send_header('Content-Length',str(len(data)));self.send_header('Connection','close')
  for k,v in headers.items():self.send_header(k,v)
  self.end_headers();self.wfile.write(data)
 def do_GET(self):
  self.server.stats['redirect_followed']+=1;self.reply(403)
 def do_POST(self):
  body=self.rfile.read(int(self.headers.get('Content-Length',0)));auth=self.headers.get('Authorization','');service='kms' if self.headers.get('x-amz-target') else 'sts';creds=ROLE if service=='kms' else BASE
  try:
   m=re.fullmatch(r'AWS4-HMAC-SHA256 Credential=([^/]+)/([^,]+),SignedHeaders=([^,]+),Signature=([0-9a-f]{64})',auth);assert m and m[1]==creds[0] and m[2].endswith('/us-east-1/'+service+'/aws4_request');names=m[3].split(';');headers={k:self.headers[k] for k in names};assert all(v is not None for v in headers.values());assert headers['x-amz-security-token']==creds[2] and headers['x-amz-content-sha256']==hashlib.sha256(body).hexdigest();assert self.path=='/'
   req=AWSRequest(method='POST',url='http://'+headers['host']+'/',data=body,headers=headers);req.context['timestamp']=headers['x-amz-date'];sig=SigV4Auth(Credentials(*creds),service,'us-east-1');assert hmac.compare_digest(sig.signature(sig.string_to_sign(req,sig.canonical_request(req)),req),m[4]);assert 'content-type' in names and ('x-amz-target' in names if service=='kms' else True)
  except Exception:
   self.server.stats['bad_signatures']+=1;return self.reply(403)
  with self.server.lock:
   self.server.stats[service]+=1;fault=self.server.fault
   if fault.startswith(service+'-'):self.server.fault='';fault=fault[len(service)+1:]
   else:fault=''
   if fault=='http503':return self.reply(503,b'not for logs: secret')
   if fault=='redirect':return self.reply(307,b'',Location='http://127.0.0.1:'+str(self.server.server_port)+'/redirect')
   if service=='sts':
    p=urllib.parse.parse_qs(body.decode(),strict_parsing=True);assert p=={'Action':['AssumeRole'],'Version':['2011-06-15'],'RoleArn':['arn:aws:iam::123456789012:role/test/GrugletDB'],'RoleSessionName':['grugletdb-test'],'DurationSeconds':['900'],'ExternalId':['test:external']},p
    exp=(datetime.datetime.now(datetime.timezone.utc)+datetime.timedelta(seconds=-5 if fault=='expired' else 3 if self.server.short else 900)).strftime('%Y-%m-%dT%H:%M:%SZ');self.server.short=False
    access,secret,token=ROLE;fields=f'<SessionToken>{token}</SessionToken><SecretAccessKey>{secret}</SecretAccessKey><Expiration>{exp}</Expiration><AccessKeyId>{access}</AccessKeyId>'
    if fault=='duplicate':fields+=f'<AccessKeyId>{access}</AccessKeyId>'
    if fault=='missing':fields=fields.replace(f'<SessionToken>{token}</SessionToken>','')
    xml=f'<AssumeRoleResponse xmlns="https://sts.amazonaws.com/doc/2011-06-15/"><AssumeRoleResult><AssumedRoleUser><Arn>arn:aws:sts::123456789012:assumed-role/GrugletDB/grugletdb-test</Arn><AssumedRoleId>AROA:test</AssumedRoleId></AssumedRoleUser><Credentials>{fields}</Credentials><PackedPolicySize>0</PackedPolicySize></AssumeRoleResult><ResponseMetadata><RequestId>fake-request</RequestId></ResponseMetadata></AssumeRoleResponse>'
    if fault=='dtd':xml='<!DOCTYPE foo [<!ENTITY x SYSTEM "file:///etc/passwd">]>'+xml
    if fault=='namespace':xml=xml.replace('sts.amazonaws.com','wrong.example')
    return self.reply(200,xml.encode(),**{'Content-Type':'text/xml'})
   p=json.loads(body);assert p['KeyId']==ARN and isinstance(p['EncryptionContext'],dict)
   op=self.headers['x-amz-target'];assert op in ('TrentService.GenerateDataKeyWithoutPlaintext','TrentService.Decrypt');result={'KeyId':ARN}
   if op.endswith('GenerateDataKeyWithoutPlaintext'):
    assert p['KeySpec']=='AES_256';blob=secrets.token_bytes(48);self.server.blobs[blob]=(secrets.token_bytes(32),p['EncryptionContext']);result['CiphertextBlob']=base64.b64encode(blob).decode()
    if fault=='plaintext':result['Plaintext']='unexpected'
   else:
    assert p['EncryptionAlgorithm']=='SYMMETRIC_DEFAULT';blob=base64.b64decode(p['CiphertextBlob'],validate=True);old=self.server.blobs.get(blob)
    if fault=='decrypt-short':result['Plaintext']=base64.b64encode(b'short').decode()
    elif old is None or old[1]!=p['EncryptionContext']:return self.reply(400,b'{"__type":"InvalidCiphertextException"}')
    else:result['Plaintext']=base64.b64encode(old[0]).decode()
    result['EncryptionAlgorithm']='SYMMETRIC_DEFAULT'
   if fault=='wrong-key':result['KeyId']=ARN[:-1]+'d'
   if fault=='bad-base64':result['CiphertextBlob']='%%%'
   data=b'not JSON' if fault=='bad-json' else json.dumps(result).encode();return self.reply(200,data,**{'Content-Type':'application/x-amz-json-1.1'})

def main():
 s3.KEY,s3.SECRET,s3.TOKEN=ROLE;aws=Server();remote=s3.Server()
 for server in (aws,remote):threading.Thread(target=server.serve_forever,daemon=True).start()
 env=dict(os.environ,GRUGLETDB_M72_AWS_ENDPOINT=f'http://127.0.0.1:{aws.server_port}',GRUGLETDB_M72_S3_ENDPOINT=f'http://127.0.0.1:{remote.server_port}')
 count=0
 def run(*args):
  nonlocal count
  p=subprocess.run(['php','-n',str(ROOT/'experimental/tests/aws_cloud.php'),*args],env=env,text=True,capture_output=True,timeout=60);assert p.returncode==0,(args,p.stdout,p.stderr);assert not p.stderr,p.stderr;print(p.stdout,end='',flush=True);count+=sum(x.startswith('PASS ') for x in p.stdout.splitlines())
 try:
  with tempfile.TemporaryDirectory() as td:run('functional',td)
  aws.short=True;run('refresh')
  for fault in ('expired','duplicate','missing','dtd','namespace','http503','redirect'):
   aws.fault='sts-'+fault;run('sts-fail',fault);assert not aws.fault
  for fault in ('wrong-key','bad-base64','bad-json','plaintext','decrypt-short','http503','redirect'):
   aws.fault='kms-'+fault;run('kms-fail',fault);assert not aws.fault
  assert not aws.stats['bad_signatures'] and not remote.stats['bad_signatures'] and not aws.stats['redirect_followed'];print('PASS independent signatures and no redirects');count+=1
  print('TOTAL',count,'PASS',json.dumps({'aws_mock':aws.stats,'s3_mock':remote.stats}))
 finally:
  for server in (aws,remote):server.shutdown();server.server_close()
if __name__=='__main__':main()
