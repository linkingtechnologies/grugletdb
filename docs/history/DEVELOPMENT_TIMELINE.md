# Development history and baseline evidence

The pre-consolidation PHP reference tree is identified by [91c9c0f](https://github.com/linkingtechnologies/grugletdb/tree/91c9c0f1477ba0e4b3652306362888cbe936e919). The earlier documentation and source preserve the exact historical context. Historical reports are not normative descriptions of the current implementation.

## Historical records

- [Selected early milestones](milestones/)
- [Architecture decisions](../adr/)
- [Archaeology](ARCHAEOLOGY.md), [genealogy](GENEALOGY.md), [donors](DONORS.md)
- [SQL baseline audit](audits/SQL_BASELINE.md)
- [Application workloads audit](audits/APPLICATION_WORKLOADS.md)
- [CRUD API audit](audits/CAMILA_FRAMEWORK_CRUD_API.md)
- [Ordered indexes and subsequent milestones](audits/ORDERED_INDEX_AND_DEVELOPMENT.md)
- [Archaeological refactoring proposals](audits/ARCHAEOLOGICAL_REFACTORING.md)
- [Previous release readiness](https://github.com/linkingtechnologies/grugletdb/blob/91c9c0f1477ba0e4b3652306362888cbe936e919/docs/RELEASE_READINESS.md) and [checklist](https://github.com/linkingtechnologies/grugletdb/blob/91c9c0f1477ba0e4b3652306362888cbe936e919/docs/RELEASE_CHECKLIST.md)

## Qualification checkpoints

| Scope | Commit | Evidence |
|---|---|---|
| Local reliability and durability | 27f263b | Alpha 49094929305; distribution 49094929371 |
| Scalability and independent format fixtures | 07dbc52 | Alpha 49100332215; distribution 49100332273; SQL 49100332229 |
| Shared runtime capability evidence | 8b00044 | Alpha 49103065889; distribution 49103065873; application 49103065870; SQL 49103065879 |
| Local beta-entry evidence | 434c289 | Alpha 49103855497; distribution 49103855442 |
| SQL frontend equivalence | 91c9c0f | Alpha 49115182085; distribution 49115182063; application 49115182006; SQL 49115182003 |

All listed runs passed at the specified commits. This does not certify external backends, physical power loss, independent implementations or beta readiness. Current qualification requirements are in [release readiness](../RELEASE_READINESS.md) and [conformance](../CONFORMANCE.md).

## Documentation baseline consolidation

The first documentation consolidation passed Alpha (49117213762) and Distribution (49117213755) at ebba742. Active source terminology is being separated from historical milestone labels. Cryptographic domain-separation constants, persisted identifiers, donor attribution and licenses remain unchanged. Historical audits are preserved byte-for-byte in the history/audits directory; paths and claims inside those documents describe their original context.

## Qualification naming consolidation

Core 49121519915, Distribution 49121519939, SQL 49121519883, Storage performance 49121519898 and Camila Framework performance 49121519944 passed at ea68255. Application conformance was not triggered at that commit; it passed at 15344b3 (49120230065).

## Historical archive consolidation

Core 49123133247, Distribution 49123133326, SQL 49123133363 and Application 49123133312 passed at a5f8391. The archived audit bodies are preserved unchanged. The implementation contract and support matrix distinguish portable obligations from unstandardized behavior; the baseline checker validates structural requirements and reports residual milestone references for review.
