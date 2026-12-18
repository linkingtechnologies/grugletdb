#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Regression tests for the SQLLogicTest normalization used in select1–5."""
import hashlib
import unittest
from sqllogictest import parse, verify


class Rendering(unittest.TestCase):
    def check(self, types, rows, expected, sort='nosort'):
        record = ('query', 'SELECT fixture', types, expected, sort, None)
        self.assertTrue(verify(record, {'rows': rows}))

    def test_text_directive_converts_integer(self):
        self.check('T', [[2], [10], [None]], ['10', '2', 'NULL'], 'valuesort')

    def test_text_rendering_bytes(self):
        self.check('T', [[''], ['é'], ['a\0b'], ['a\nb']], ['(empty)', '@@', 'a', 'a@b'])

    def test_compound_query_hash(self):
        digest = hashlib.md5(b'10\n2\n', usedforsecurity=False).hexdigest()
        record = next(parse(f'query T valuesort\nSELECT 2 UNION SELECT 10\n----\n2 values hashing to {digest}'))
        self.assertTrue(verify(record, {'rows': [[2], [10]]}))
        self.assertFalse(verify(record, {'rows': [[3], [10]]}))

    def test_rowsort_preserves_rows(self):
        self.check('IT', [[2, 'a'], [10, 'b']], ['10', 'b', '2', 'a'], 'rowsort')

    def test_integer_type_remains_strict(self):
        record = ('query', 'SELECT fixture', 'I', ['2'], 'nosort', None)
        self.assertFalse(verify(record, {'rows': [['2']]}))


if __name__ == '__main__':
    unittest.main()
