#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Bind distribution and provenance evidence to one checkout; never authorize release."""
import argparse,hashlib,json,pathlib,re,subprocess,sys
ROOT=pathlib.Path(__file__).resolve().parents[1]
def require(ok,msg):
    if not ok:raise ValueError(msg)
def digest(p):return hashlib.sha256(p.read_bytes()).hexdigest()
def evaluate(directory,commit,version):
    result={'schema':1,'commit':commit,'version':version,'status':'FAIL','beta_authorized':False,
            'external_gates':dict.fromkeys(['target_filesystem_endurance','physical_durability',
            'rpo_rto','independent_security_crypto_review','independent_provenance_review',
            'private_disclosure','trusted_signing','owner_approval'],'not_verified')}
    try:
        pre=json.loads((directory/'public-preflight.json').read_text())
        prov=json.loads((directory/'provenance.json').read_text())
        require(pre['version']==version and pre['status']=='PASS_LOCAL_PREFLIGHT_PUBLICATION_BLOCKED','preflight failed')
        for k in ('public_upload_authorized','packagist_submission_authorized','beta_authorized'):
            require(pre[k] is False,'unexpected authorization')
        require(type(prov['preserved_files_checked']) is int and prov['preserved_files_checked']>0
                and prov['problems']==[],'provenance failed')
        require(prov['equal_to_original_member'] is None,'unexpected original archive claim')
        for edition in ('source','php'):
            path=directory/'dist-a'/f'grugletdb-{version}-{edition}.zip'
            require(digest(path)==pre[edition+'_sha256'],'archive digest mismatch: '+edition)
        require((directory/'distribution.log').stat().st_size>0,'missing consumer log')
        result['evidence_sha256']={name:digest(directory/name) for name in
            ('public-preflight.json','provenance.json','distribution.log')}
        result['status']='PASS_LOCAL_CANDIDATE_BETA_BLOCKED'
    except (OSError,ValueError,TypeError,KeyError) as e:result['error']=str(e)
    return result
def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--directory',required=True,type=pathlib.Path)
    p.add_argument('--commit',required=True)
    a=p.parse_args()
    require(re.fullmatch('[0-9a-f]{40}',a.commit) is not None,'invalid commit')
    require(subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()==a.commit,'wrong checkout')
    r=evaluate(a.directory,a.commit,(ROOT/'VERSION').read_text().strip())
    (a.directory/'release-readiness.json').write_text(json.dumps(r,indent=2)+'\n')
    print(json.dumps(r,indent=2))
    return int(r['status']!='PASS_LOCAL_CANDIDATE_BETA_BLOCKED')
if __name__=='__main__':sys.exit(main())
