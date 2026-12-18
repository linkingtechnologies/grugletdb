#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Compatibility entry point for the shared SQL corpus. Prefer sql_corpus.py."""
from sql_corpus import *
if __name__ == '__main__':
    import runpy
    runpy.run_module('sql_corpus', run_name='__main__')
