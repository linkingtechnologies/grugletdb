# Maintainer release runbook — public experimental alpha

Proposed repository: `linkingtechnologies/grugletdb`; proposed Composer package of the same name; tag `v0.1.0-alpha.35`. These are proposals, not claims that the names are available, reserved or owned. The owner must approve and verify them before publishing. Repository existence does not imply authorization of a version tag, release or Packagist submission.

## Prepare privately

1. Review the Source Edition, all source/license notices and historical logs. Scan the entire staged tree and any Git history for secrets, personal data and inappropriate material. The automated preflight is only a narrow structural check, not a secret scanner or legal audit. Review the missing upstream archive evidence, name and trademark clearance.
2. Verify the SHA-256 files through an independent trusted channel and unpack the Source Edition in a new private directory. Use a fresh Git repository only after verifying ownership and destination. Avoid importing personal or unrelated history. Preserve `reference/`, `licenses/`, provenance and manifest. Do not accidentally include local runtime databases, `.env`, keys, Terraform state or raw qualification logs outside the approved corpus.
3. Run the preflight, real CI, and genuine Composer installation in a separate project. The proposed release tag and notes must refer to the exact reviewed commit and artifacts. Do not change files after building; rebuild the manifest and artifacts if anything changes. Retain the results privately until reviewed.
4. Configure private vulnerability reporting in the intended GitHub repository (Settings / Advanced Security, when available). Verify the Security / Advisories reporting path and ensure a maintainer monitors notifications. If unavailable, establish another owner-controlled private reporting channel before opening the repository. See https://docs.github.com/en/code-security/how-tos/report-and-fix-vulnerabilities/configure-vulnerability-reporting/configure-for-a-repository . Do not publish a fake address or a nonfunctional reporting link.
5. Approve an artifact-signing or authenticated distribution process. SHA-256 is integrity, not origin authentication. No signing keys are included. Keep signing keys outside the repository. Verify signed output independently.

Local structural verification (Source Edition):

```sh
python3 tools/public-release-preflight.py \
  --source /tmp/grugletdb-dist/grugletdb-0.1.0-alpha.35-source.zip \
  --php /tmp/grugletdb-dist/grugletdb-0.1.0-alpha.35-php.zip \
  --output /tmp/grugletdb-preflight.json
```

`PASS_LOCAL_PREFLIGHT_PUBLICATION_BLOCKED` means the offline structural checks passed. `--require-public` returns exit 2 even after a local pass because external approvals are not verified. A failed check exits 1. Run `python3 tests/package/preflight.py --dist /tmp/grugletdb-dist` for the local positive and negative controls. This script does not check the actual Composer resolver, scan file contents for secrets, verify signatures or create a release.

## Public launch, only after owner approval

Create a reviewed signed or otherwise authenticated tag and a **prerelease**, not a stable release or beta. Use [release notes](PUBLIC_RELEASE_NOTES.md) and attach the Source ZIP, PHP ZIP and checksum files, plus approved signatures where applicable. Keep previous archives available. No automation in this tree creates tags or pushes or publishes a release. Verify downloaded artifacts match the reviewed local files. Enable issue templates and the private disclosure channel before announcing.

After CI and actual Composer path/ZIP installs pass, optionally register the public repository URL at https://packagist.org/ and test the exact alpha constraint from a new consumer. See https://packagist.org/about . Do not publish a stable version or claim the VCS download is identical to the explicit PHP ZIP. The registry name remains proposed until verified. No auto-publish workflow is included.

## If the public release is wrong

Stop promoting the affected artifact, communicate the issue, preserve its checksums and evidence, and issue a new version instead of silently replacing a published version or force-moving its tag. For a security defect, coordinate private disclosure first. Do not tell operators to roll back mutable HEAD or restore old generations in place. See recovery witness (`experimental/docs/RECOVERY_WITNESS.md`, Source Edition) and portable backup (`experimental/docs/PORTABLE_BACKUP.md`, Source Edition).
