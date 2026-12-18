# GrugletDB documentation

## Using the library (local profile)

- [Quickstart](QUICKSTART.md)
- [PHP API](API.md)
- [SQL compatibility with SQLite](SQL_COMPATIBILITY.md)
- [Operations and backups](OPERATIONS.md)

## Format and guarantees

- [Implementation contract](IMPLEMENTATION_CONTRACT.md), [support matrix](SUPPORT_MATRIX.md)

- [Specification](SPECIFICATION.md), [storage format](STORAGE_FORMAT.md), [transaction protocol](TRANSACTION_PROTOCOL.md), [conformance](CONFORMANCE.md)
- [Threat model](THREAT_MODEL.md)
- [Local filesystem qualification](LOCAL_QUALIFICATION.md), [power-loss protocol](POWER_LOSS_TEST.md)

## Releasing

- [Release readiness](RELEASE_READINESS.md), [checklist](RELEASE_CHECKLIST.md), [notes](PUBLIC_RELEASE_NOTES.md)
- [Distribution](DISTRIBUTION.md), [maintainer runbook](MAINTAINER_RELEASE.md)

## Background

These record decisions and results as they stood when written, so they can mention paths that have since moved.

- Architecture decisions: [adr/](adr/)
- [Development history and qualification checkpoints](history/DEVELOPMENT_TIMELINE.md)
- Historical audits: [history/audits/](history/audits/)
- Milestone reports and earlier READMEs: [history/](history/)
- Origins of the code: [archaeology](history/ARCHAEOLOGY.md), [genealogy](history/GENEALOGY.md), [donors](history/DONORS.md); legal detail in [code provenance](../CODE_PROVENANCE.md) and [third-party notices](../THIRD_PARTY_NOTICES.md)

The distributed backends have their own guides in `experimental/docs/`, present in the Source Edition only.
