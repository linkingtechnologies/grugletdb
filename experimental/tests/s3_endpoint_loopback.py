#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import os,sys,pathlib,threading,json
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
from mock_s3 import Server,Handler,KEY,SECRET,TOKEN,REGION
from s3_qualify import run
class DeleteHandler(Handler):
    def do_DELETE(self):
        if not self.verify(b''):
            with self.server.lock:self.server.stats['bad_signatures']+=1
            return self.reply(403)
        with self.server.lock:
            self.server.stats['DELETE']+=1;old=self.server.objects.get(self.path)
            if old is None or old[1]!=self.headers.get('If-Match'):
                self.server.stats['412']+=1;return self.reply(412)
            del self.server.objects[self.path];return self.reply(204)
s=Server();s.RequestHandlerClass=DeleteHandler;s.stats['DELETE']=0;threading.Thread(target=s.serve_forever,daemon=True).start()
os.environ.update(GRUGLETDB_M123_CONFIRM='disposable-synthetic-only',GRUGLETDB_S3_TEST_ROOT='test-m123',GRUGLETDB_S3_ENDPOINT=f'http://127.0.0.1:{s.server_port}',GRUGLETDB_S3_BUCKET='test-bucket',GRUGLETDB_S3_LOOPBACK_HTTP='yes',AWS_ACCESS_KEY_ID=KEY,AWS_SECRET_ACCESS_KEY=SECRET,AWS_SESSION_TOKEN=TOKEN,AWS_REGION=REGION)
for k in list(os.environ):
    if k.startswith('GRUGLETDB_AWS_'):os.environ.pop(k)
try:
    report=run(sys.argv[1],'loopback',120);report['http']=s.stats
    if s.stats['bad_signatures']:report['status']='FAIL'
    pathlib.Path(sys.argv[1]).write_text(json.dumps(report,indent=2)+'\n');assert report['status']=='PASS_LOOPBACK_CONTROL'
finally:s.shutdown();s.server_close()
