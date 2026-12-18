#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Compatibility entry point; use release-readiness.py for new invocations."""
import runpy
from pathlib import Path
if __name__ == '__main__':
    runpy.run_path(str(Path(__file__).with_name('release-readiness.py')), run_name='__main__')
