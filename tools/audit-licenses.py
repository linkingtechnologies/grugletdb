#!/usr/bin/env python3
"""Mechanical license-text audit against provided source archives; not a legal opinion."""
import hashlib,json,pathlib,sys,zipfile
root=pathlib.Path(__file__).resolve().parents[1]
archives=pathlib.Path(sys.argv[1])
checks=[('Posql-master.zip','Posql-master/LICENSE-MIT','licenses/Posql-MIT.txt'),('sql-master.zip','sql-master/LICENSE','licenses/rqlite-sql-MIT.txt'),('simple-s3-main.zip','simple-s3-main/LICENSE','licenses/simple-s3-MIT.txt'),('bolt-master.zip','bolt-master/LICENSE','licenses/BoltDB-MIT.txt'),('slatedb-main.zip','slatedb-main/LICENSE','licenses/SlateDB-Apache-2.0.txt')]
checks.append(('JDBM3-master.zip','JDBM3-master/LICENSE-2.0.html','licenses/JDBM3-Apache-2.0.html'))
report=[]
for archive,member,local in checks:
 with zipfile.ZipFile(archives/archive) as z: original=z.read(member)
 copied=(root/local).read_bytes(); ok=original==copied
 report.append({'archive':archive,'source':member,'copy':local,'sha256':hashlib.sha256(copied).hexdigest(),'identical':ok}); assert ok,local
# SQLite core and test files carry file-level notices rather than a blanket third-party license.
for p in sorted((root/'reference').glob('**/sqlite/**/*')):
 if p.is_file() and p.suffix in ('.c','.tcl','.test'):
  # Record the observed header; human review is still required for unusual files.
  header=p.read_text(errors='replace')[:4000].lower();notice='disclaims copyright' in header or 'public domain' in header
  report.append({'file':str(p.relative_to(root)),'public_domain_header':notice}); assert notice,p
print(json.dumps(report,indent=2));print(f'{len(report)} mechanical checks PASS',file=sys.stderr)
