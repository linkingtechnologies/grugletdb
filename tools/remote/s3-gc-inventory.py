#!/usr/bin/env python3
"""Convert a complete AWS CLI list-objects-v2 response (Contents[].Key) to IDs.
Read-only; never invokes AWS or deletes anything. SPDX-License-Identifier: LGPL-3.0-only.
"""
import argparse,json,re,sys
p=argparse.ArgumentParser();p.add_argument('prefix');p.add_argument('input');a=p.parse_args()
if not re.fullmatch(r'[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*',a.prefix):p.error('invalid prefix')
with open(a.input,encoding='utf-8') as f: keys=json.load(f)
if keys is None:keys=[]
if not isinstance(keys,list) or len(keys)>10000:p.error('expected at most 10000 keys')
pattern=re.compile(re.escape(a.prefix)+'/objects/([0-9a-f]{64})')
ids=[]
for key in keys:
    m=pattern.fullmatch(key) if isinstance(key,str) else None
    if not m:p.error('unexpected key in objects namespace')
    ids.append(m[1])
if len(set(ids))!=len(ids):p.error('duplicate keys')
json.dump(sorted(ids),sys.stdout);print()
