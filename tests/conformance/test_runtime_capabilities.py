# SPDX-License-Identifier: LGPL-3.0-only
import json,pathlib,tempfile,unittest
from unittest.mock import patch
from runtime_capabilities import matrix
from adapter_contract import CASES
from runtime_transactions import scenario

class CapabilityTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root=pathlib.Path(self.temp.name)
        self.commit='a'*40
        self.sql={'schema':1,'commit':self.commit,'status':'PASS'}
        self.write('qualification.json',self.sql)
        self.admission={'schema':1,'commit':self.commit,'adapter':'php-original','status':'PASS',
                        'batch':len(CASES),'stream':len(CASES),'fresh_session':2}
        self.write('adapter-contract.json',self.admission)
        self.tx={'schema':1,'commit':self.commit,'adapter':'php-original','status':'PASS','sqlite':'3.40.1',
                 'cases':[{'seed':s,'batch':len(scenario(s)),'stream':len(scenario(s))} for s in (1,17,2026)]}
        self.write('runtime-transactions.json',self.tx)
    def write(self,name,data):
        (self.root/name).write_text(json.dumps(data))
    def run_matrix(self):
        with patch('runtime_capabilities.qualify_sql',return_value=self.sql):
            return matrix(self.root,self.commit)
    def test_complete(self):
        r=self.run_matrix()
        self.assertEqual(r['status'],'PASS')
        self.assertEqual(r['beta_status'],'BLOCKED')
    def test_missing(self):
        (self.root/'adapter-contract.json').unlink()
        self.assertEqual(self.run_matrix()['status'],'FAIL')
    def test_wrong_commit(self):
        self.admission['commit']='b'*40
        self.write('adapter-contract.json',self.admission)
        self.assertEqual(self.run_matrix()['status'],'FAIL')
    def test_incomplete(self):
        self.tx['cases'].pop()
        self.write('runtime-transactions.json',self.tx)
        self.assertEqual(self.run_matrix()['status'],'FAIL')
    def test_wrong_adapter(self):
        self.admission['adapter']='other'
        self.write('adapter-contract.json',self.admission)
        self.assertEqual(self.run_matrix()['status'],'FAIL')
    def test_sql_tampering(self):
        self.write('qualification.json',dict(self.sql,passed=999))
        self.assertEqual(self.run_matrix()['status'],'FAIL')
if __name__=='__main__':unittest.main()
