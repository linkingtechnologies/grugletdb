# Quickstart — experimental PHP alpha

Use disposable synthetic data only. Extract the PHP Edition into a trusted private directory, not into a document root. PHP 8.4.24 and 8.3.31 on 64-bit Linux are the locally tested runtimes; CI installs the package on 8.3, 8.4 and 8.5. For Windows, see [below](#on-windows). The library requires neither a database server nor a database extension. Use `umask 077`, private storage and an existing trusted parent.

## Native SQL and CLI

From the extracted package root:

```sh
php -n examples/quickstart.php
```

Expected `status: demo_ok`, two rows and a fresh `database` path. The example creates a new private directory every time and refuses arguments; it never deletes or opens an existing user's database. Inspect the returned path using:

```sh
php -n bin/grugletdb integrity_check /path/printed/by/example/db
```

This should report `ok: true`. Remove the **specific disposable directory** manually when done, after closing all clients. Never run other historical examples against existing data without reading them first; `examples/sql.php` deletes rows from its demo table.

## Reading the past and recovering data

```sh
php -n bin/grugletdb history /path/to/db 10          # last commits, with snapshot ids
php -n bin/grugletdb export /path/to/db /path/to/csv   # CSV export (see EXPORT_AND_SALVAGE.md)
php -n bin/grugletdb salvage /path/to/damaged-db /path/to/csv   # recover what can be read
php -n bin/grugletdb import /path/to/csv /path/to/new-db        # rebuild a database from an export
```

```sql
SELECT * FROM customers FOR SYSTEM_TIME AS OF TIMESTAMP '2026-12-20T10:00:00Z';
```

See [time travel](API.md#time-travel-reading-a-past-snapshot), [export, import and salvage](EXPORT_AND_SALVAGE.md) and the optional [CSV journal](JOURNAL.md). Garbage collection limits how far back history reaches; see [operations](OPERATIONS.md).

## ADOdb 5.22.12

Install official ADOdb separately. Load its entry point first, then the registration file in GrugletDB. Use a new private destination:

```php
<?php
require_once '/path/to/adodb/adodb.inc.php';
require_once '/path/to/grugletdb/drivers/adodb/register.php';
$db = ADONewConnection('grugletdb');
if (!$db->Connect('/private/new-demo-db')) throw new RuntimeException($db->ErrorMsg());
if (!$db->Execute('CREATE TABLE demo(id INTEGER PRIMARY KEY)')) throw new RuntimeException($db->ErrorMsg());
if (!$db->Execute('INSERT INTO demo VALUES(?)', [42])) throw new RuntimeException($db->ErrorMsg());
print_r($db->GetAll('SELECT * FROM demo'));
$db->Close();
```

For an existing Composer consumer, `vendor/autoload.php` can load installed packages; explicitly register the driver as above. The proposed public GrugletDB package has not been published; see [distribution](DISTRIBUTION.md) for local installs. Default ADOdb storage is plaintext; encryption must be configured explicitly.

## On Windows

Read first what [Windows support](SUPPORT_MATRIX.md#windows) does and does not cover. Use 64-bit PHP 8.3–8.5. The commands above work as written from the package root in PowerShell; give `bin/grugletdb` to `php` rather than running it. Replace paths such as `/private/new-demo-db` with Windows paths. OpenSSL is needed only for encryption: enable `extension=openssl` in `php.ini`, which `php -n` does not read.

**Choose the database folder with care.** PHP on Windows ignores the permissions GrugletDB asks for when it creates a folder, so a database gets those of the folder around it. A folder under your user profile, such as `%LOCALAPPDATA%`, is private to your account. A folder created directly under `C:\` can be read and changed by every account on the computer. To restrict one, do this before creating the database in it:

```powershell
New-Item -ItemType Directory C:\myapp\data
icacls C:\myapp\data /inheritance:r /grant:r "${env:USERNAME}:(OI)(CI)F" "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F"
```

That leaves your account, the system and the administrators. If a web server runs PHP under another account, grant that account in place of yours.

Keep the database out of folders that a synchronisation tool watches (on many computers OneDrive covers Desktop and Documents), off network shares and outside the web server's document root.

## Writing many rows

Each commit creates new files and waits for them to reach the disk, so one commit per row is the slowest way to load data. Put related writes in one transaction:

```php
$db->transaction(function ($db) use ($rows) {
    foreach ($rows as $row) $db->execute('INSERT INTO demo VALUES(?)', [$row]);
});
```

`$db` is here the native connection returned by `openSql`; after a conflict `transaction()` runs the callback again, so keep other side effects out of it. With ADOdb use `BeginTrans()` and `CommitTrans()`, or `StartTrans()` and `CompleteTrans()`.

This matters most on Windows. On one desktop PC with real-time antivirus protection, single-row inserts reached 16 rows per second, 10 rows per transaction 170 and 100 rows per transaction 1,354. These are spot measurements of one machine, not a promise. See what [Windows support](SUPPORT_MATRIX.md#windows) does and does not cover.

## Before experimenting with other profiles

Read [SECURITY](../SECURITY.md), [operations](OPERATIONS.md), [release readiness](RELEASE_READINESS.md) and the relevant isolated lab runbook. Do not mix incompatible storage formats or restore HEAD in place. No cloud credentials are required for this quickstart. Do not use any experimental backend for production, personal, regulated or irreplaceable data. Snapshot backup and restore, key-envelope operations and distributed recovery are separate procedures, not automatic services. Unknown commit outcomes require reconciliation, never blind retry.
