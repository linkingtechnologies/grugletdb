#!/usr/bin/env python3
"""Loopback S3 subset; independently verifies signatures with botocore. Not AWS certification."""
import re, hashlib, hmac, json, os, pathlib, subprocess, tempfile, threading, time, sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from botocore.auth import S3SigV4Auth
from botocore.awsrequest import AWSRequest
from botocore.credentials import Credentials
ROOT=pathlib.Path(__file__).resolve().parents[2]
SECRET='test-secret-not-a-real-key'; KEY='TESTACCESS'; TOKEN='test-session'; REGION='us-east-1'
class Server(ThreadingHTTPServer):
    daemon_threads=True
    def __init__(self):
        super().__init__(('127.0.0.1',0),Handler); self.objects={}; self.lock=threading.Lock(); self.fail={}; self.range_fail={}; self.stats={'GET':0,'PUT':0,'412':0,'bad_signatures':0,'ranges':0}
class Handler(BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*a): pass
    def reply(self,status,body=b'',tag=None,content_range=None):
        self.send_response(status);self.send_header('Content-Length',str(len(body)));self.send_header('Connection','close')
        if tag:self.send_header('ETag',tag)
        if content_range:self.send_header('Content-Range',content_range)
        self.end_headers();self.wfile.write(body)
    def verify(self,body):
        try:
            auth=self.headers['authorization']; signed=auth.split('SignedHeaders=')[1].split(',')[0].split(';'); headers={k:self.headers[k] for k in signed}
            assert all(v is not None for v in headers.values()); assert self.headers['x-amz-security-token']==TOKEN
            assert self.headers['x-amz-content-sha256']==hashlib.sha256(body).hexdigest()
            assert set(k for k in ('if-match','if-none-match','range') if k in self.headers)<=set(signed)
            req=AWSRequest(method=self.command,url='http://'+self.headers['host']+self.path,data=body,headers=headers)
            req.context['timestamp']=self.headers['x-amz-date']; signer=S3SigV4Auth(Credentials(KEY,SECRET,TOKEN),'s3',REGION)
            expected=signer.signature(signer.string_to_sign(req,signer.canonical_request(req)),req)
            return hmac.compare_digest(expected,auth.split('Signature=')[1]) and auth.startswith('AWS4-HMAC-SHA256 Credential='+KEY+'/')
        except Exception:return False
    def do_GET(self): self.run_request()
    def do_PUT(self): self.run_request()
    def do_DELETE(self): self.run_request()
    def run_request(self):
        body=self.rfile.read(int(self.headers.get('Content-Length',0)))
        if not self.verify(body):
            with self.server.lock:self.server.stats['bad_signatures']+=1
            return self.reply(403)
        with self.server.lock:
            self.server.stats[self.command]=self.server.stats.get(self.command,0)+1; old=self.server.objects.get(self.path)
            if self.command=='GET':
                if old is None:return self.reply(404)
                range_header=self.headers.get('Range')
                if range_header:
                    self.server.stats['ranges']+=1
                    match=re.fullmatch(r'bytes=(\d+)-(\d+)',range_header)
                    if not match:return self.reply(416)
                    a,b=map(int,match.groups());data,tag=old
                    if a>b or b>=len(data):return self.reply(416)
                    fault=self.server.range_fail.pop(self.path,None)
                    if fault=='status':return self.reply(200,data,tag)
                    cr=f'bytes {a}-{b}/{len(data)}'; part=data[a:b+1]
                    if fault=='offset':cr=f'bytes {a+1}-{b+1}/{len(data)}'
                    if fault=='short':part=part[:-1]
                    if fault=='missing':cr=None
                    if fault=='total':cr=f'bytes {a}-{b}/{len(data)+1}'
                    return self.reply(206,part,tag,cr)
                return self.reply(200,*old)
            if self.command=='DELETE':
                match=self.headers.get('If-Match')
                if old is None:return self.reply(404)
                if match and old[1]!=match:
                    self.server.stats['412']+=1;return self.reply(412)
                del self.server.objects[self.path];return self.reply(204)
            none=self.headers.get('If-None-Match');match=self.headers.get('If-Match')
            if (none=='*' and old is not None) or (match and (old is None or old[1]!=match)):
                self.server.stats['412']+=1;return self.reply(412)
            if not (none=='*' or match):return self.reply(403)
            fault=self.server.fail.pop(self.path,None)
            if fault=='before':return self.reply(503)
            tag='"'+hashlib.sha256(body).hexdigest()+'"';self.server.objects[self.path]=(body,tag)
            if fault=='after':return self.reply(503)
            return self.reply(200,tag=tag)
