# Software archaeology at GrugletDB

**Preserving the past. Engineering the future.**

GrugletDB grew from a software-archaeology experiment: can existing open-source engineering become the material for a new serverless relational database? Rather than transplant incompatible engines wholesale, the project selected useful methods, adapted them under a coherent transaction/storage model, and tested the result against independent oracles.

## Method

1. Acquire source archives; record revision identifiers, integrity and hashes. Original full archives remain external; selected original files and license notices are preserved under `reference/`.
2. Inspect file-level permissions. Choose a GPLv3-compatible grant when alternatives exist; exclude uncertain or incompatible code (e.g. Gladius GPLv2-only as observed).
3. Classify each contribution as verbatim recovery, selective algorithm translation/adaptation, recovered tests, design reference, external interoperability, or new code. Do not equate lines of research with reused code.
4. Preserve source/author/license/path and exact changes in `CODE_PROVENANCE.md` and the per-milestone JSON manifests. Test translations and original execution with differential and fault-injection suites.
5. Keep original code separate from the reference runtime and avoid importing historic dependencies or unsafe implementation patterns merely to maximize reuse.

## Timeline

| Phase | Recovery and engineering |
|---|---|
| M0–M4 | Source acquisition; storage feasibility; original immutable storage and transaction prototype, informed by older engines |
| M5–M5.2 | Posql functions, rqlite/sql scanner and parser, SQLite affinity/substring and differential oracle; encryption |
| M6–M8 | SlateDB checkpoint adaptations, simple-s3 signing, Posql pagination and ADOdb interoperability |
| M9a–M9e | SQLite and HC-tree test recovery, SlateDB compaction, metadata, packed blocks and range I/O adaptations |
| M7.1–M7.2 | SlateDB fencing/capacity adaptation, simple-s3 credentials/signing, original distributed queue and cloud operations |
| M9f–M10 | Reliability evidence and release consolidation; GrugletDB name and initial independent wire vectors |

See [Genealogy](GENEALOGY.md), [Donors](DONORS.md), [Code provenance](../../CODE_PROVENANCE.md), [Notices](../../THIRD_PARTY_NOTICES.md) and [M0 acquisition](milestones/M0-acquisition.md). Do not infer that every referenced project is abandoned, or that its entire codebase was incorporated. No new donor code was imported in M10; the original artifacts are unchanged. Mechanical license/hash verification is not legal certification.
