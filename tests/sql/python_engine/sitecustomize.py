# SPDX-License-Identifier: LGPL-3.0-only
"""Run the PHP-driven SQL tests against the Python engine, unchanged.

Put this directory first on PYTHONPATH and set GRUGLETDB_SQL_ENGINE=python: every subprocess the tests start for
tests/sql/runner.php or tests/sql/case_runner.php is replaced by the Python runner with the same interface
(tests/sql/runner.py, tests/sql/case_runner.py), whatever PHP flags it carried. See tools/run-sql-on-python.py.
"""
import os
import subprocess
import sys

if os.environ.get('GRUGLETDB_SQL_ENGINE') == 'python':
    _popen = subprocess.Popen.__init__

    def _swap(args):
        if not isinstance(args, (list, tuple)):
            return args
        for i, a in enumerate(args):
            name = os.path.basename(str(a))
            if name in ('runner.php', 'case_runner.php') and os.path.basename(str(args[0])).lower().startswith('php'):
                script = os.path.join(os.path.dirname(str(a)), name[:-4] + '.py')
                return [sys.executable, script, *args[i + 1:]]
        return args

    def _init(self, args, *a, **kw):
        new = _swap(args)
        if new is not args:
            zone = next((str(x).split('=', 1)[1] for x in args if str(x).startswith('date.timezone=')), None)
            if zone:
                kw['env'] = dict(kw.get('env') or os.environ, GRUGLETDB_DATE_TIMEZONE=zone)
        _popen(self, new, *a, **kw)

    subprocess.Popen.__init__ = _init
