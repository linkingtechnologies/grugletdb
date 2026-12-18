#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Evidence-based PHP capability matrix. Never grants beta approval."""
import argparse, json, pathlib, hashlib
from adapter_contract import CASES
from runtime_transactions import scenario
from qualify_sql import qualify as qualify_sql

def require(ok, message):
    if not ok: raise ValueError(message)

def matrix(directory, commit):
    result={'schema':1,'commit':commit,'adapter':'php-original','status':'FAIL',
            'capabilities':{},'errors':[],'beta_status':'BLOCKED',
            'not_qualified':['independent runtime writers','cross-runtime concurrent access',
                             'automatic format migration','physical power loss','target filesystem endurance',
                             'distributed backends','independent security and licensing review','release approval']}
    def load(name):
        raw=(directory/name).read_bytes()
        data=json.loads(raw)
        require(data.get('schema')==1 and data.get('commit')==commit,'wrong schema or commit')
        return data,hashlib.sha256(raw).hexdigest()
    def check(name, filename, validate):
        try:
            data,digest=load(filename)
            validate(data)
            result['capabilities'][name]={'status':'PASS','report':filename,'sha256':digest}
        except Exception as e:
            result['capabilities'][name]={'status':'FAIL'}
            result['errors'].append({'capability':name,'error':str(e)})
    def adapter(d):
        require(d['adapter']=='php-original' and d['status']=='PASS' and 'error' not in d,
                'wrong adapter or failed admission')
        require(d['batch']==d['stream']==len(CASES) and d['fresh_session']==2,'incomplete admission')
    def transactions(d):
        require(d['adapter']=='php-original' and d['status']=='PASS' and d['sqlite']=='3.40.1'
                and 'error' not in d,'wrong adapter, oracle or status')
        expected=[{'seed':s,'batch':len(scenario(s)),'stream':len(scenario(s))} for s in (1,17,2026)]
        require(d['cases']==expected,'incomplete or unexpected transactions')
    def sql(d):
        require(d['status']=='PASS' and d==qualify_sql(directory,commit),'SQL report differs from independently recomputed gate')
    check('adapter_protocol','adapter-contract.json',adapter)
    check('transaction_semantics','runtime-transactions.json',transactions)
    check('shared_sql','qualification.json',sql)
    if not result['errors']: result['status']='PASS'
    return result

def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--directory',type=pathlib.Path,required=True)
    p.add_argument('--commit',required=True)
    a=p.parse_args()
    result=matrix(a.directory,a.commit)
    a.directory.mkdir(parents=True,exist_ok=True)
    (a.directory/'runtime-capabilities.json').write_text(json.dumps(result,indent=2)+'\n')
    print(json.dumps(result,indent=2))
    return int(result['status']!='PASS')

if __name__=='__main__':raise SystemExit(main())
