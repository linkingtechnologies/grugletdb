#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json,os,pathlib,tempfile,subprocess
from unittest.mock import patch
from s3_qualify import run,ROOT
n=0
def check(b,label):
    global n
    assert b,label;n+=1;print('PASS '+label)
with tempfile.TemporaryDirectory() as td:
    output=pathlib.Path(td)/'report.json'
    base={'GRUGLETDB_M123_CONFIRM':'disposable-synthetic-only','GRUGLETDB_S3_TEST_ROOT':'qualification','GRUGLETDB_S3_BUCKET':'grugletdb-m123-test','GRUGLETDB_S3_ENDPOINT':'https://s3.eu-west-1.amazonaws.com','AWS_REGION':'eu-west-1'}
    for backend,change in [('aws',{'GRUGLETDB_M123_CONFIRM':''}),('aws',{'GRUGLETDB_S3_TEST_ROOT':'../live'}),('aws',{'GRUGLETDB_S3_LOOPBACK_HTTP':'yes'}),('aws',{'GRUGLETDB_S3_ENDPOINT':'https://other.invalid'}),('minio',{}),('minio',{'GRUGLETDB_S3_ENDPOINT':'http://localhost:9000'}),('minio',{'GRUGLETDB_S3_ENDPOINT':'https://localhost:9000','GRUGLETDB_AWS_ROLE_ARN':'fake'}),('loopback',{})]:
        with patch.dict(os.environ,base|change,clear=True),patch('subprocess.run',side_effect=AssertionError('unexpected network/process')):
            try:run(output,backend)
            except ValueError:check(not output.exists(),f'{backend} rejects unsafe configuration {n+1}')
            else:raise AssertionError('unsafe config accepted')
    with patch.dict(os.environ,base|{'PATH':os.environ['PATH']},clear=True):
        for prefix in ('qualification/live','qualification/m123-abc/probe','other/m123-'+'1'*24+'/probe'):
            p=subprocess.run(['php','-n',str(ROOT/'experimental/tests/s3_probe.php'),prefix],capture_output=True,text=True,timeout=5)
            check(p.returncode!=0 and 'isolated test configuration' in p.stdout+p.stderr,'PHP rejects prefix '+prefix)
tf=json.loads((ROOT/'experimental/tools/s3-lab/terraform/main.tf.json').read_text());r=tf['resource'];b=r['aws_s3_bucket']['lab'];block=r['aws_s3_bucket_public_access_block']['lab'];policy=r['aws_iam_policy']['qualification']['policy']
check(b['force_destroy'] is False,'no automatic bucket purge');check(all(block[k] is True for k in ('block_public_acls','ignore_public_acls','block_public_policy','restrict_public_buckets')),'public access blocked')
check(tf['provider']['aws']['allowed_account_ids']==['${var.account_id}'],'account pinning');check('aws:SecureTransport' in r['aws_s3_bucket_policy']['lab']['policy'],'TLS policy');check('/qualification/*' in policy and 's3:DeleteObjectVersion' not in policy,'object permissions scoped, no version deletion');check('kms:EncryptionContext:grugletdb-domain' in policy,'KMS context restriction');check('aws_iam_role_policy_attachment' not in r,'no automatic role attachment')
compose=(ROOT/'experimental/tools/s3-lab/minio-compose.yaml').read_text();check('127.0.0.1:9000:9000' in compose and '127.0.0.1:9001:9001' in compose,'MinIO bind loopback');check(':/certs:ro' in compose,'TLS cert mount read-only');print(f'{n}/{n} PASS')
