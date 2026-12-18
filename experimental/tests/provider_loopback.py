#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import os,sys,pathlib,threading,subprocess,json,select,socket
ROOT=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(ROOT/'experimental/tests'))
from mock_s3 import Server,Handler,KEY,SECRET,TOKEN,REGION
from provider_qualify import run
class FaultHandler(Handler):
    def reply(self,status,body=b'',tag=None,content_range=None):
        kind=self.server.response_fault.pop(self.path,None) if self.command=='PUT' and status==503 else None
        if kind=='disconnect':
            self.close_connection=True
            self.connection.shutdown(socket.SHUT_RDWR);return
        if kind=='duplicate':
            self.send_response(200);self.send_header('Content-Length','0');self.send_header('ETag','"first"');self.send_header('ETag','"second"');self.send_header('Connection','close');self.end_headers();return
        if kind=='short':
            self.send_response(200);self.send_header('Content-Length','12');self.send_header('Connection','close');self.end_headers();self.wfile.write(b'x');return
        return super().reply(status,body,tag,content_range)
server=Server();server.RequestHandlerClass=FaultHandler;server.response_fault={};threading.Thread(target=server.serve_forever,daemon=True).start()
os.environ.update(GRUGLETDB_S3_SMOKE_CONFIRM='yes',GRUGLETDB_S3_ENDPOINT=f'http://127.0.0.1:{server.server_port}',GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_TEST_ROOT='test-m116',GRUGLETDB_S3_LOOPBACK_HTTP='yes',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN,AWS_REGION=REGION)
for k in ('GRUGLETDB_AWS_ROLE_ARN','GRUGLETDB_AWS_ROLE_SESSION','GRUGLETDB_AWS_EXTERNAL_ID'):os.environ.pop(k,None)
output=pathlib.Path(sys.argv[1]);report=run(output,4,4,120);report['status']='FAIL';output.write_text(json.dumps(report,indent=2)+'\n')
try:
    for kind in ('disconnect','duplicate','short'):
        for phase in ('before','after'):
            prefix=report['prefix']+'/fault-'+kind+'-'+phase
            subprocess.run(['php','-n',str(ROOT/'experimental/tests/provider_client.php'),'init',prefix,'plain','direct'],check=True,capture_output=True,timeout=30)
            p=subprocess.Popen(['php','-n',str(ROOT/'experimental/tests/provider_client.php'),'fault',prefix],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
            try:
                assert select.select([p.stdout],[],[],15)[0] and p.stdout.readline().strip()=='READY'
                key='/test-bucket/'+prefix+'/HEAD';server.fail[key]=phase;server.response_fault[key]=kind
                o,e=p.communicate('GO\n',timeout=30);assert p.returncode==0,(kind,phase,o,e)
                r=json.loads(o);assert r['committed'] is not False,r
                report['cases'].append(dict(case=kind+'-'+phase,**r));print('PASS',kind,phase,flush=True)
            finally:
                if p.poll() is None:p.kill();p.wait()
    assert server.stats['bad_signatures']==0
    report['http']=server.stats;report['status']='PASS_LOOPBACK_CONTROL'
finally:
    output.write_text(json.dumps(report,indent=2)+'\n');server.shutdown();server.server_close()
