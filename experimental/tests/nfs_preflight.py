#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
from nfs_qualify import check_mount
base='rw,vers=4.1,hard,local_lock=none,proto=tcp'
check_mount({'mount':{'fstype':'nfs4','options':base}})
n=1
for typ,opts in [('overlay',base),('nfs4',base.replace('vers=4.1','vers=3')),('nfs4',base.replace('hard','soft')),('nfs4',base.replace('local_lock=none','local_lock=all')),('nfs4',base.replace('local_lock=none','local_lock=flock')),('nfs4',base.replace('local_lock=none','local_lock=posix')),('nfs4',base+',nocto'),('nfs4',base+',nolock'),('nfs4',base+',ro'),('nfs4',base.replace('hard','softerr')),('nfs4',base.replace(',local_lock=none',''))]:
    try: check_mount({'mount':{'fstype':typ,'options':opts}})
    except RuntimeError: n+=1
    else: raise RuntimeError(f'accepted unsafe mount {typ} {opts}')
print(f'{n}/{n} mount policy checks PASS')
