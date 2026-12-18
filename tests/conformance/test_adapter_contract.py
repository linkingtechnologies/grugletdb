# SPDX-License-Identifier: LGPL-3.0-only
import unittest
from adapter_contract import validate

class ContractTests(unittest.TestCase):
    def test_strict_cells(self):
        for bad in (True, 1.0, '1'):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                validate({'columns':['id','v'],'rows':[[bad,'a']]}, [[1,'a']])

    def test_internal_error_not_sql_error(self):
        with self.assertRaises(ValueError):
            validate({'error':'defect','internal':True}, 'error')

    def test_shape_and_labels(self):
        for result in ({'columns':['id'],'rows':[[1,'a']]},
                       {'columns':['ID','v'],'rows':[[1,'a']]},
                       {'columns':['id','v'],'rows':[]}):
            with self.assertRaises(ValueError):
                validate(result, [[1,'a']])

    def test_valid(self):
        validate({'columns':['id','v'],'rows':[[1,'a']]}, [[1,'a']])
        validate({'error':'SQL error'}, 'error')

if __name__ == '__main__':
    unittest.main()
