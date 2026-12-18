#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import os,pathlib,subprocess,tempfile
R=pathlib.Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory() as td:
    work=pathlib.Path(td)/'work';base=os.environ.copy();base.update(GRUGLETDB_M123_CONFIRM='disposable-synthetic-only',GRUGLETDB_S3_TEST_ROOT='qualification',GRUGLETDB_S3_BUCKET='grugletdb-m123-test',GRUGLETDB_S3_ENDPOINT='https://s3.eu-west-1.amazonaws.com',AWS_REGION='eu-west-1')
    for backend,change,extra in [('aws',{'GRUGLETDB_M123_CONFIRM':''},[]),('aws',{'GRUGLETDB_S3_TEST_ROOT':'../live'},[]),('aws',{'GRUGLETDB_S3_BUCKET':'production'},[]),('aws',{'GRUGLETDB_S3_ENDPOINT':'http://localhost:9000'},[]),('minio',{},[]),('aws',{},['--inject-receipt-cas']),('loopback',{},['--seconds','259201'])]:
        q=subprocess.run(['python3',str(R/'experimental/tests/endurance.py'),'--backend',backend,'--mode','plain','--work',str(work),*extra],env=base|change,capture_output=True,timeout=10)
        assert q.returncode!=0 and not work.exists(),(backend,change,extra,q.stdout,q.stderr)
        print('PASS reject unsafe',backend,list(change),extra)
    q=subprocess.run(['python3',str(R/'experimental/tests/nfs_campaign.py'),'--root',td,'--work',str(work),'--peer','ubuntu@unused','--fault-every','1'],capture_output=True,timeout=10);assert q.returncode!=0 and not work.exists();print('PASS NFS rejects unconfirmed remote faults')
