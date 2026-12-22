# Experimental distribution

GrugletDB is LGPL-3.0-only (`LICENSE`, with `COPYING`) with retained donor notices. Neither edition is production-qualified. The Composer package is `linkingtechnologies/grugletdb`: `composer require linkingtechnologies/grugletdb:0.1.0-alpha.36`. PHP >=8.3 <9, 64-bit Linux; tested locally on 8.4.24 and 8.3.31, and installed by CI on 8.3, 8.4 and 8.5. OpenSSL is optional for unencrypted use and required for encrypted databases. ADOdb 5.22.12 is optional and separately installed. No Composer plugins or mandatory external PHP libraries.

## Editions

- **source**: complete release tree with the preserved archaeological corpus, tests, benchmarks, qualification tooling and CI.
- **php**: PHP implementation, CLI, optional driver, examples, docs, specification, original reference files and all license/provenance notices. Excludes `.github`, `benchmarks`, `tests`, `tools`; consult the source edition for developer tooling and historical evidence linked by docs. Neither archive bundles ADOdb. The PHP archive has its own `DISTRIBUTION_MANIFEST.json` rather than the full source manifest.

From the full source tree run `python3 tools/build-distribution.py --output /tmp/grugletdb-dist` (new directory outside the tree). ZIP members and SHA-256 checksums are generated from the exact source manifest; deterministic timestamps, executable modes recorded in the manifest, fixed order, no runtime databases or untracked files. Byte-for-byte reproducibility is tested with the same Python/zlib implementation, not promised across tool versions. SHA-256 detects accidental alteration; it is not a signature/authentication mechanism. Verify downloaded checksums through a trusted channel, then `sha256sum -c ...zip.sha256`.

## Local install without a public registry

Extract the PHP archive outside the application's public document root (e.g. `/opt/grugletdb`). PHP code may directly require `/opt/grugletdb/src/GrugletDB.php`. For Composer, configure a path repository in a separate consumer project's `composer.json` (adjust path/version):

```json
{
  "name": "example/grugletdb-consumer",
  "repositories": [
    {"type": "path", "url": "/opt/grugletdb", "options": {"symlink": false, "versions": {"linkingtechnologies/grugletdb": "0.1.0-alpha.36"}}},
    {"packagist.org": false}
  ],
  "require": {"linkingtechnologies/grugletdb": "0.1.0-alpha.36"}
}
```

Run `composer install --no-plugins --no-scripts`. In application code require `vendor/autoload.php`; the public API is available as `GrugletDB\\openSql`, etc. The launcher is `vendor/bin/grugletdb`. Store databases outside web roots and outside vendor directories; do not use irreplaceable data. For ADOdb, separately install/load its official library first and explicitly require `vendor/linkingtechnologies/grugletdb/drivers/adodb/register.php`. No vendor modifications are required.

A download from Packagist is the Git archive of the tag: `export-ignore` in `.gitattributes` leaves out `.github`, `benchmarks`, `python`, `tests` and `tools`. Composer's own `archive.exclude` does not apply to it. Its members are not identical to those of the explicit PHP ZIP. The version is taken from the Git tag on a published VCS repository; it is not hardcoded in the package manifest. The test ZIP repository supplies the version explicitly.

## Qualification

`python3 tests/package/packaging.py --dist /tmp/grugletdb-dist/grugletdb-0.1.0-alpha.36-php.zip --adodb /path/to/adodb.inc.php` validates the extracted distribution without Composer. Add `--composer` to exercise real path and ZIP installs in fresh consumer projects with no registry/network access, generated autoloaders (including authoritative classmap), and vendor binary proxies. The GitHub workflow `distribution.yml` is a PHP 8.3/8.4/8.5 matrix. It fetches ADOdb only for tests. The older `ci.yml` and manual `release-qualification.yml` cover engine regressions. None of these workflows were executed on GitHub in this session. ADOdb is not embedded in either archive.

## Publication gates

Repository, tag, Composer namespace availability, security contact and public distribution must be approved and verified by the owner. A published version tag is never moved: fix a mistake with a new version. No beta or production promotion; real storage, endurance and independent review remain open.
