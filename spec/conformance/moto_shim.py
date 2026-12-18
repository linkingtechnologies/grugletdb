# SPDX-License-Identifier: LGPL-3.0-only
"""Runs the S3 cross-tests against moto (`pip install "moto[server]" boto3`) or, with a port, an already running S3 server on 127.0.0.1
whose access key is TESTACCESS and secret test-secret-not-a-real-key (the credentials the tests sign with).

make_server() starts a moto server on a free loopback port, creates the test bucket and returns an object with the
same surface the cross-tests use on experimental/tests/mock_s3.py: `server_port`, `objects` (a mapping of
'/bucket/key' to (data, etag)), `stats`, `shutdown()` and `server_close()`. moto does not verify signatures,
so SigV4 stays covered by the botocore-checked mock; this checks conditional writes and the S3 wire behavior
against a second implementation.
"""
import os
import socket


class _Objects:
    def __init__(self, client, bucket):
        self.c, self.bucket = client, bucket

    def _key(self, k):
        prefix = '/%s/' % self.bucket
        assert k.startswith(prefix)
        return k[len(prefix):]

    def __setitem__(self, k, v):
        self.c.put_object(Bucket=self.bucket, Key=self._key(k), Body=v[0])

    def __getitem__(self, k):
        r = self.c.get_object(Bucket=self.bucket, Key=self._key(k))
        return r['Body'].read(), r['ETag']

    def __delitem__(self, k):
        self.c.delete_object(Bucket=self.bucket, Key=self._key(k))

    def items(self):
        out = []
        for page in self.c.get_paginator('list_objects_v2').paginate(Bucket=self.bucket):
            for o in page.get('Contents', []):
                data, tag = self['/%s/%s' % (self.bucket, o['Key'])]
                out.append(('/%s/%s' % (self.bucket, o['Key']), (data, tag)))
        return out


class MotoServer:
    def __init__(self, bucket, port=None):
        import boto3
        self.srv = None
        if port is None:
            from moto.server import ThreadedMotoServer
            with socket.socket() as s:
                s.bind(('127.0.0.1', 0))
                port = s.getsockname()[1]
            self.srv = ThreadedMotoServer(ip_address='127.0.0.1', port=port, verbose=False)
            self.srv.start()
        else:
            os.environ['GRUGLETDB_S3_NO_TOKEN'] = '1'  # real servers validate session tokens
        self.server_port = port
        client = boto3.client('s3', endpoint_url='http://127.0.0.1:%d' % port, aws_access_key_id='TESTACCESS',
                              aws_secret_access_key='test-secret-not-a-real-key', region_name='us-east-1')
        try:
            client.create_bucket(Bucket=bucket)
        except client.exceptions.BucketAlreadyOwnedByYou:
            pass
        self.objects = _Objects(client, bucket)
        self.stats = {'implementation': 'moto' if self.srv else 'external port %d' % port, 'bad_signatures': 0}

    def shutdown(self):
        if self.srv:
            self.srv.stop()

    def server_close(self):
        pass


def make_server(bucket, port=None):
    return MotoServer(bucket, port)
