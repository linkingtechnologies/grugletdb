# reference/

Preserved parts of the original works GrugletDB was derived from or compared with. Nothing here is GrugletDB code and nothing here is loaded at run time.

- One folder per project (`bolt/`, `hctree/`, `jdbm3/`, `posql/`, `rqlite-sql/`, `simple-s3/`, `slatedb/`, `sqlite/`). Inside it, each file is a byte-identical copy and keeps its path in the original archive.
- `provenance.json` records, for each project, the archive, its SHA-256 and the revision; for each file, the member path, the SHA-256 and the size; and, under `uses`, which milestone used which files, under what licence and in what way. `external_dependencies` records the unmodified ADOdb distribution used only for tests; nothing from it is kept.
- `manifest.json`, `storage-manifest.json` and `cross-language-manifest.json` list the archives that were studied, with their SHA-256 and number of entries.

The records are checked by `tools/verify-reference.py`. Without arguments it compares every preserved file with its record and refuses files that no record lists. With `--archives DIR`, where DIR holds the original `.zip` files, it also checks that each archive has the recorded SHA-256 and that every preserved file is equal to its member in the archive. The archives are not distributed with this repository and the tool never downloads anything.
