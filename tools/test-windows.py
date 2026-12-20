#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Run the local test scripts on Windows, one command at a time.

    python tools/test-windows.py [--adodb FILE] [--camila DIR --autoload FILE [--camila-adodb FILE]] [--only TEXT]

The commands of tools/test-core.sh, test-storage.sh and test-operations.sh are read from those files, so a test added
there runs here too; the other tests are listed in EXTRA. Every command runs even after another failed. A command is
left out only if SKIP names it, with the reason, or if something it needs was not given.
`php -n` on Windows loads no extension at all, so OpenSSL is added back with -d; nothing else is.
"""
import argparse, json, os, pathlib, re, shlex, sqlite3, subprocess, sys, tempfile, time

ROOT = pathlib.Path(__file__).resolve().parents[1]
SCRIPTS = ['test-core.sh', 'test-storage.sh', 'test-operations.sh']

# Command text -> why it cannot run on Windows. Only limits of the platform or of the product on it, never a failure
# that has not been explained.
SKIP = {
    'tests/security/key_cli.sh': 'key envelopes need POSIX file permissions',
    'spec/conformance/s3_cross.py': 'experimental S3 backend; needs botocore, run by hand',
    'tests/security/cli.sh': 'key envelopes and the GCM budget ledger need POSIX file permissions',
    'tests/security/key_multiprocess.py': 'the GCM budget ledger needs POSIX file permissions',
    'grugletdb.php health': 'reads a key file named by the environment, which needs POSIX file permissions',
    'tests/storage/group_multiprocess.py': 'tests the local group queue, which Windows does not have',
    'tests/storage/packed_budget_multiprocess.py': 'the GCM budget ledger needs POSIX file permissions',
    'tests/storage/io_faults.py': 'injects faults with LD_PRELOAD (Linux)',
    'tests/storage/direct_commit_crash.py': 'kills at system calls with LD_PRELOAD (Linux)',
    'tests/storage/write_limit.py': 'needs a POSIX file size limit',
    'tests/storage/disk_full.sh': 'fills a Linux tmpfs; the Windows workflow fills a volume of its own',
    'tests/storage/power_loss_host.py': 'cuts the power of a virtual machine, by hand',
    'tests/storage/soak_matrix.py': 'endurance run of hours, not a test of one commit',
}

# Tests that none of the three scripts run, written like their lines. $C is the commit, $DIST a distribution built
# from this tree, $CAMILA a Camila Framework checkout and $AUTOLOAD the Composer autoloader that goes with it.
EXTRA = r"""
python3 tools/verify-reference.py
python3 spec/conformance/vectors.py
python3 spec/conformance/s3_cross.py
python3 spec/conformance/phpcompat_cross.py
python3 spec/conformance/awscloud_cross.py
python3 tests/conformance/test_adapter_contract.py
python3 tests/conformance/test_sqllogictest.py
python3 tests/conformance/test_qualify_sql.py
python3 tests/conformance/test_runtime_capabilities.py
python3 tests/conformance/adapter_contract.py --commit $C --report "$D/adapter-contract.json"
python3 tests/conformance/runtime_transactions.py --commit $C --report "$D/runtime-transactions.json"
python3 tests/conformance/sql_corpus.py --commit $C --report "$D/sql.json"
python3 tests/conformance/join_regressions.py --commit $C --report "$D/join-regressions.json"
python3 tests/conformance/qa0.py --report "$D/qa0.json"
python3 tests/conformance/sqllogictest.py --report "$D/sqllogictest.json"
php -n tests/sql/lexer.php
php -n tests/sql/wide_join_limits.php
php -n tests/sql/constraints.php "$D/constraints"
php -n tests/sql/indexes.php "$D/indexes"
php -n tests/sql/savepoints.php "$D/savepoints"
php -n tests/sql/statistics.php "$D/statistics"
php -n tests/sql/transactions.php "$D/transactions"
php -n tests/sql/planner.php "$D/planner"
python3 tests/sql/planner_differential.py
python3 tests/sql/affinity.py
php -n tests/sql/strict_tables.php "$D/strict"
python3 tests/sql/strict_differential.py
python3 tests/sql/outer_joins.py
python3 tests/sql/updatable_views.py
python3 tests/sql/fk_keys.py
python3 tests/sql/time_travel.py
python3 tests/sql/multiprocess.py
python3 tests/sql/index_multiprocess.py
python3 tests/sql/alter_differential.py
python3 tests/sql/alter_multiprocess.py
python3 tests/sql/constraints_differential.py
python3 tests/sql/constraints_multiprocess.py
python3 tests/sql/frozen_reference_packed.py
php -n -d memory_limit=256M tests/security/malicious_input.php
php -n -d memory_limit=128M tests/security/sql_fuzz.php 11201 2000
php -n tests/storage/binary.php "$D/binary"
php -n tests/storage/compaction.php "$D/compaction"
php -n tests/storage/compaction_rolling.php "$PWD/src/GrugletDB.php" "$D/compaction-rolling"
php -n tests/storage/direct_commit.php "$D/direct"
php -n tests/storage/faults.php "$D/faults"
php -n tests/storage/maintenance.php "$D/maintenance"
python3 tests/storage/crash.py
python3 tests/storage/ledger.py --workers 8 --ops 80 --output "$D/ledger.json"
python3 tests/storage/history_differential_long.py --seeds 5
php -n -d memory_limit=128M tests/storage/scale_history.php "$D/scale-plain" lsm-o1 plain 10000
php -n -d memory_limit=128M tests/storage/scale_history.php "$D/scale-encrypted" lsm-o1 encrypted 10000
php -n tests/adodb/factory.php "$1"
php -n tests/adodb/planner.php "$1"
php -n tests/adodb/statistics.php "$1"
php -n tests/adodb/constraints.php "$1"
php -n tests/adodb/camila_api.php "$1"
php tests/adodb/camila_api.php "$CA"
php tests/adodb/camila_adapter.php "$CA" "$CAMILA" "$AUTOLOAD"
php tests/adodb/camila_rest.php "$CA" "$CAMILA" "$AUTOLOAD" sqlite "$D/camila-rest-sqlite" > "$D/camila-rest-sqlite/result.json"
php tests/adodb/camila_rest.php "$CA" "$CAMILA" "$AUTOLOAD" local "$D/camila-rest-local" > "$D/camila-rest-local/result.json"
php tests/adodb/camila_rest.php "$CA" "$CAMILA" "$AUTOLOAD" encrypted "$D/camila-rest-encrypted" > "$D/camila-rest-encrypted/result.json"
python3 tests/adodb/compare_camila_rest.py "$D/camila-rest-sqlite/result.json" "$D/camila-rest-local/result.json" "$D/camila-rest-encrypted/result.json"  # results of $CAMILA
python3 tests/adodb/camila_http.py "$CA" "$CAMILA" "$AUTOLOAD" "$D"
python3 tools/build-distribution.py --output "$DIST"
python3 tools/public-release-preflight.py --source "$DIST/grugletdb-$V-source.zip" --php "$DIST/grugletdb-$V-php.zip" --output "$D/preflight.json"
python3 tests/package/preflight.py --dist "$DIST"
python3 tests/package/packaging.py --dist "$DIST/grugletdb-$V-php.zip" --adodb "$1"
python3 tests/storage/packed_budget_multiprocess.py
python3 tests/storage/io_faults.py
python3 tests/storage/direct_commit_crash.py
python3 tests/storage/write_limit.py
sh tests/storage/disk_full.sh
python3 tests/storage/power_loss_host.py
python3 tests/storage/soak_matrix.py
php -n examples/quickstart.php
php -n tests/storage/concurrent_writers.php "$D/writers" 1 50
php -n tests/storage/concurrent_writers.php "$D/writers" 4 50
php -n tests/storage/concurrent_writers.php "$D/writers" 16 50
python3 tests/storage/held_files.py
python3 tests/storage/soak.py --work "$D/soak" --mode plain --engine lsm-o1 --seconds 120 --workers 4 --ops 50
"""

# Files under tests/ and spec/ that are not run from here: workers, runners and helpers that tests start, the gates
# that only gather the reports of the SQL workflow, and the Composer test, which the Windows workflow runs itself.
HELPERS = re.compile(r'(cross_generate|cross_sql_generate|cross_write_apply|sqlengine_dump|mixed_(worker|verify)|gc_php|encryption_php|keyenvelope_php|time_travel_runner|awscloud_php|backup_php|phpcompat_php|s3_php|integrity_php|csv_php|journal_(php|py)|exportfix_php|compaction_php|moto_shim|sqldialect_cases|sql92_runner|spec/conformance/\w+_cases\.php|worker|_check\.php|/domains/|portable\.py|oracle\.py|case_runner|/runner\.(php|py)|py_adapter|python_engine/|subset_runner|'
                     r'strict\.php|contract-double|consumer\.php|camila_http_(bootstrap|router)|stream_adapter|'
                     r'adodb/differential\.php|compaction_crash\.php|storage/crash\.php|direct_commit_crash\.php|'
                     r'disk_full(_late)?\.(php|py)|write_limit\.php|power_loss_guest|soak_verify|composer\.php|'
                     r'qualify_(application|sql)\.py|runtime_capabilities\.py)')

# Comparisons that accept only the reference SQLite; Python on Windows brings a newer release.
if sqlite3.sqlite_version != '3.40.1':
    for name in ('runtime_transactions', 'sql_corpus', 'join_regressions', 'qa0', 'sqllogictest'):
        SKIP[f'tests/conformance/{name}.py --'] = 'compares with SQLite 3.40.1 only, which Python does not bring here'

# Added to the subprocesses that Python tests start as `php -n ...`.
HOOK = '''import json, os, subprocess
_flags = json.loads(os.environ['GRUGLETDB_PHP_FLAGS'])
_start = subprocess.Popen.__init__
def _with_flags(self, args, *rest, **named):
    if isinstance(args, (list, tuple)) and args and os.path.basename(str(args[0])).lower() in ('php', 'php.exe'):
        args = list(args)
        if '-n' in args:
            at = args.index('-n') + 1
            args[at:at] = _flags
    _start(self, args, *rest, **named)
subprocess.Popen.__init__ = _with_flags
'''

COMMAND = re.compile(r'^\s*(?P<env>(?:[A-Z_0-9]+=\S+\s+)*)(?P<program>php|python3|sh)\s+(?P<rest>.+?)\s*$')


def php_flags():
    where = subprocess.check_output(
        ['php', '-r', 'echo PHP_BINARY, "\\n", (int) extension_loaded("openssl");'], text=True).split('\n')
    binary = pathlib.Path(where[0])
    flags = ['-d', 'extension_dir=' + (binary.parent / 'ext').as_posix(), '-d', 'extension=openssl']
    loaded = subprocess.check_output(['php', '-n', *flags, '-r', 'echo (int) extension_loaded("openssl");'], text=True)
    if loaded != '1':
        raise SystemExit('OpenSSL cannot be loaded from ' + str(binary.parent / 'ext'))
    return flags


def commands(lines, variables):
    """Yield (text, environment, arguments) for every command line; arguments is None if a value is missing."""
    for line in lines:
        match = COMMAND.match(line)
        if not match:
            continue
        text = line.strip()
        missing = [name for name in re.findall(r'\$([A-Z]+|1)', text) if variables.get(name) is None]
        if missing:
            yield text, None, 'needs ' + {'1': '--adodb', 'CA': '--camila-adodb'}.get(missing[0], '--' + missing[0].lower())
            continue

        def expand(value):
            return re.sub(r'\$([A-Z]+|1)', lambda found: variables[found[1]], value)

        environment = dict(part.split('=', 1) for part in shlex.split(expand(match['env'])))
        yield text, environment, [match['program'], *shlex.split(expand(match['rest']), comments=True)]


def uncovered(listed):
    """Tests that no script, EXTRA or HELPERS accounts for: a new test must not be left out without anyone noticing."""
    found = []
    for folder in ('tests', 'spec'):
        for path in sorted((ROOT / folder).rglob('*')):
            name = path.relative_to(ROOT).as_posix()
            if path.suffix in ('.py', '.php', '.sh') and not HELPERS.search(name) and name not in listed \
                    and not name.startswith('tests/remote/'):
                found.append(name)
    return found


def main():
    parser = argparse.ArgumentParser(description=__doc__.split('\n')[0])
    parser.add_argument('--adodb', type=pathlib.Path)
    parser.add_argument('--camila', type=pathlib.Path, help='Camila Framework checkout, its camila folder')
    parser.add_argument('--autoload', type=pathlib.Path, help='Composer autoloader used with --camila')
    parser.add_argument('--camila-adodb', type=pathlib.Path, help='ADOdb used with --camila; default --adodb')
    parser.add_argument('--only', help='run only the commands that contain this text')
    options = parser.parse_args()
    if os.name != 'nt':
        raise SystemExit('This runner is for Windows; use tools/test-core.sh and the other scripts elsewhere.')
    def given(path):
        return path.resolve().as_posix() if path else None

    commit = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
    version = (ROOT / 'VERSION').read_text(encoding='utf-8').strip()
    flags = php_flags()
    results = []

    with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as scratch:
        scratch = pathlib.Path(scratch)
        (scratch / 'hook').mkdir()
        (scratch / 'hook' / 'sitecustomize.py').write_text(HOOK, encoding='utf-8')
        base = dict(os.environ, PYTHONUTF8='1', PYTHONDONTWRITEBYTECODE='1', TZ='UTC',
                    PYTHONPATH=str(scratch / 'hook'), GRUGLETDB_PHP_FLAGS=json.dumps(flags),
                    TEMP=str(scratch), TMP=str(scratch))
        for name in ('GRUGLETDB_TEST_KEY_FILE', 'GRUGLETDB_TEST_ENGINE', 'GDB_ADAPTIVE_TEST', 'GDB_BYTE_TEST'):
            base.pop(name, None)

        def run(text, environment, arguments):
            if options.only and options.only not in text:
                return
            reason = next((why for part, why in SKIP.items() if part in text), None)
            if environment is None:
                reason = reason or arguments
            if reason:
                results.append(('SKIP', text, 0, reason))
                print(f'SKIP {text} -- {reason}', flush=True)
                return
            target = None
            if len(arguments) > 2 and arguments[-2] == '>':
                target = pathlib.Path(arguments[-1])
                target.parent.mkdir(parents=True, exist_ok=True)
                arguments = arguments[:-2]
            program = arguments[0]
            if program == 'php':
                arguments = ['php', *arguments[1:]]
                if '-n' in arguments:
                    at = arguments.index('-n') + 1
                    arguments[at:at] = flags
            elif program == 'python3':
                arguments = [sys.executable, *arguments[1:]]
            started = time.monotonic()
            try:
                done = subprocess.run(arguments, cwd=ROOT, env=dict(base, **environment), stdin=subprocess.DEVNULL,
                                      stdout=subprocess.PIPE,
                                      stderr=subprocess.PIPE if target else subprocess.STDOUT, timeout=900)
                if target:
                    target.write_bytes(done.stdout)
                status = done.returncode
                output = (done.stderr if target else done.stdout).decode('utf-8', 'replace')
            except subprocess.TimeoutExpired as expired:
                status, output = 'timeout', (expired.output or b'').decode('utf-8', 'replace')
            seconds = time.monotonic() - started
            outcome = 'PASS' if status == 0 else 'FAIL'
            results.append((outcome, text, seconds, ''))
            print(f'{outcome} {seconds:6.1f}s {text}', flush=True)
            # A test says so itself when it leaves a part of its checks out.
            for part in sorted({line for line in output.splitlines() if line.startswith('SKIP ')}):
                results.append(('PART', text, 0, part.removeprefix('SKIP ')))
                print('  ' + part, flush=True)
            if status != 0:
                print(f'  exit {status}', *('  | ' + line[:300] for line in output.splitlines()[-15:]),
                      sep='\n', flush=True)

        # php -l over every source file, the first step of test-core.sh.
        for folder in ('src', 'bin', 'drivers', 'tools/remote', 'tests/remote', 'examples'):
            for path in sorted((ROOT / folder).rglob('*.php')):
                checked = subprocess.run(['php', '-n', '-l', str(path)], stdout=subprocess.DEVNULL)
                if checked.returncode != 0:
                    results.append(('FAIL', f'php -l {path.relative_to(ROOT)}', 0, ''))

        listed = set()
        sources = [(script.removesuffix('.sh'), (ROOT / 'tools' / script).read_text(encoding='utf-8').splitlines())
                   for script in SCRIPTS]
        for name, lines in [*sources, ('extra', EXTRA.splitlines())]:
            directory = scratch / name
            directory.mkdir()
            if name == 'test-storage':
                (directory / 'key').write_bytes(os.urandom(32))
            variables = {'PWD': ROOT.as_posix(), 'D': directory.as_posix(), '1': given(options.adodb),
                         'C': commit, 'V': version, 'DIST': (scratch / 'dist').as_posix(),
                         'CAMILA': given(options.camila), 'AUTOLOAD': given(options.autoload),
                         'CA': given(options.camila_adodb or options.adodb)}
            listed.update(word for line in lines for word in re.findall(r'(?:tests|spec)/[\w./-]+', line))
            for text, environment, arguments in commands(lines, variables):
                run(text, environment, arguments)

        for name in uncovered(listed):
            results.append(('FAIL', name, 0, 'a test that nothing here runs or excludes'))
            print(f'FAIL {name}: not run and not excluded', flush=True)

    counts = {kind: sum(1 for result in results if result[0] == kind) for kind in ('PASS', 'FAIL', 'SKIP', 'PART')}
    print('TOTAL', ', '.join(f'{number} {kind}' for kind, number in counts.items()))
    summary = os.environ.get('GITHUB_STEP_SUMMARY')
    if summary:
        with open(summary, 'a', encoding='utf-8') as out:
            out.write('## Windows tests\n\n' + ', '.join(f'{n} {k}' for k, n in counts.items()) + '\n\n')
            out.write('| Result | Command | Seconds | Reason |\n|---|---|---:|---|\n')
            for outcome, text, seconds, reason in results:
                out.write(f'| {outcome} | `{text.replace("|", "/")}` | {seconds:.1f} | {reason} |\n')
    return 1 if counts['FAIL'] else 0


if __name__ == '__main__':
    sys.exit(main())
