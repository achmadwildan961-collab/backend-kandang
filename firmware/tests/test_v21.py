import argparse, copy, json, unittest
from pathlib import Path
from test_contract import JsonProcess
ROOT=Path(__file__).resolve().parents[2]
NOW=1796119200
class V21(unittest.TestCase):
 @classmethod
 def setUpClass(cls):
  cls.cpp=JsonProcess([ARGS.runner]);cls.php=JsonProcess(['php','firmware/tests/backend_v21_validate.php'])
 @classmethod
 def tearDownClass(cls):cls.cpp.close();cls.php.close()
 def fixture(self,name):return json.loads((ROOT/'contracts/firmware/v2_1/fixtures'/f'{name}.json').read_text())
 def both(self,name,p,expected,now=NOW):
  a=self.cpp.call(dict(raw=json.dumps(p),kind=p['kind'],now=now))['ok']
  b=self.php.call(dict(schema=name,payload=p,now=now))['ok']
  self.assertEqual((a,b),(expected,expected),p)
 def test_mapping_and_lock_off(self):
  r=self.cpp.call(dict(mode='mapping'));self.assertEqual(r['pins'],dict(heater=25,light=32,cooling_fan=26,exhaust_fan=27));self.assertEqual((r['sda'],r['scl']),(5,4));self.assertFalse(r['physical'])
 def test_all_fixtures_strict_schema_and_times(self):
  for name in ['session-hello','session-ready','actuator-ack']:
   p=self.fixture(name);self.both(name,p,True)
   for change in [dict(extra=1),dict(sequence=0),dict(sequence=True),dict(sequence=2147483648),dict(contract='phase8_4_demo_v2'),dict(boot_id='bad'),dict(sent_at='2026-02-30T10:00:00Z'),dict(expires_at=p['sent_at']),dict(coop_id=True)]:
    self.both(name,{**p,**change},False)
   self.both(name,p,False,NOW-1);self.both(name,p,False,NOW+(120 if name=='session-ready' else 30))
 def test_ack_semantics_no_fabricated_gpio(self):
  p=self.fixture('actuator-ack')
  for status,reason,gpio,valid in [('accepted',None,None,True),('accepted',None,True,False),('applied',None,False,True),('applied',None,None,False),('rejected','physical_outputs_disabled',True,False),('rejected',None,None,False)]:
   self.both('actuator-ack',{**p,'status':status,'reason':reason,'gpio_state':gpio},valid)
 def test_ready_requires_challenge_trusted_transport_and_survives_no_replay_after_disconnect(self):
  p=self.fixture('session-ready');raw=json.dumps(p)
  steps=[dict(raw=raw,trusted=False),dict(raw=raw,retained=True),dict(raw=raw),dict(raw=raw),dict(raw=json.dumps({**p,'expires_at':'2026-12-01T10:01:59Z'})),dict(raw=raw,disconnect=True)]
  r=self.cpp.call(dict(mode='session',raw=raw,hello_id=p['hello_message_id'],steps=steps))
  self.assertEqual([s['accepted'] for s in r['results']],[False,False,True,True,False,False]);self.assertFalse(r['results'][-1]['valid'])
 def test_ready_wrong_boot_sequence_hello_and_expiry(self):
  p=self.fixture('session-ready')
  for changes in [dict(boot_id='00000000-0000-4000-8000-000000000022'),dict(sequence=2),dict(hello_message_id='00000000-0000-4000-8000-000000000022')]:
   r=self.cpp.call(dict(mode='session',hello_id=p['hello_message_id'],steps=[dict(raw=json.dumps({**p,**changes}))]));self.assertFalse(r['results'][0]['accepted'])
  r=self.cpp.call(dict(mode='session',hello_id=p['hello_message_id'],steps=[dict(raw=json.dumps(p)),dict(raw=json.dumps(p),now=NOW+120)]));self.assertFalse(r['results'][-1]['valid'])
 def test_cpp_hello_is_php_valid(self):
  p=self.cpp.call(dict(mode='hello'))['payload'];self.both('session-hello',p,True)
 def test_duplicate_json_keys_are_rejected(self):
  p=self.fixture('session-hello');raw=json.dumps(p).replace('"sequence": 1','"sequence": 1, "sequence": 1')
  self.assertFalse(self.cpp.call(dict(raw=raw))['ok'])
if __name__=='__main__':
 parser=argparse.ArgumentParser();parser.add_argument('--runner',required=True);ARGS,rest=parser.parse_known_args();unittest.main(argv=['v21']+rest)
