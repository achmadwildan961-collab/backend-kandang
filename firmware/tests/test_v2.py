"""Phase B: execute real board headers on host, compare with unchanged Phase A PHP."""
import argparse
import copy
import json
from pathlib import Path
import sys
import unittest
from test_contract import JsonProcess

ROOT = Path(__file__).resolve().parents[2]
NOW = 1796112000
ARGS = None


class FirmwareV2(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.cpp = JsonProcess([ARGS.runner])
        cls.php = JsonProcess([ARGS.php, 'firmware/tests/backend_v2_validate.php'])

    @classmethod
    def tearDownClass(cls):
        cls.cpp.close()
        cls.php.close()

    def fixture(self, name):
        return json.loads((ROOT / 'contracts/firmware/v2/fixtures' / (name + '.json')).read_text())

    def signed(self, payload):
        return self.php.call(dict(mode='canonical', payload=payload))

    def config(self, **settings):
        p = self.fixture('config')
        p['settings'].update(settings)
        return self.signed(p)['wire']

    def call(self, mode, **kw):
        return self.cpp.call(dict(mode=mode, **kw))

    def test_config_hash_and_validity_match_phase_a(self):
        wire = self.config()
        self.assertTrue(self.call('parse', config=wire)['ok'])
        self.assertTrue(self.php.call(dict(mode='validate', schema='config', payload=json.loads(wire)))['ok'])
        self.assertEqual(json.loads(wire)['payload_hash'], self.fixture('config')['payload_hash'])
        for kwargs in [dict(now=NOW-1), dict(now=NOW+3600), dict(device='ESP32_DEVICE_B'), dict(coop=2)]:
            self.assertFalse(self.call('parse', config=wire, **kwargs)['ok'])

    def test_config_schema_unknown_types_units_and_hysteresis(self):
        for fields in [dict(heater_on=28), dict(heater_off=29), dict(cooling_off=28.5), dict(gas_unit='adc'),
                       dict(max_gas_simulated=8), dict(min_lux=150), dict(freshness_seconds=0),
                       dict(physical_outputs_enabled=True), dict(heater_on='27.5'), dict(gas_source='MQ135'), dict(extra=0)]:
            self.assertFalse(self.call('parse', config=self.config(**fields))['ok'], fields)
        for fields in [dict(config_version='1'), dict(config_version=2147483648), dict(coop_id=True),
                       dict(schema_version=1), dict(extra=0), dict(generated_at='2026-02-30T08:00:00Z'),
                       dict(expires_at='2026-12-01T09:00:01Z')]:
            p=self.fixture('config');p.update(fields)
            self.assertFalse(self.call('parse', config=self.signed(p)['wire'])['ok'], fields)
        p=self.fixture('config');p['payload_hash']='0'*64
        self.assertFalse(self.call('parse', config=json.dumps(p))['ok'])
        wire=self.config()
        self.assertFalse(self.call('parse', config=wire.replace('"schema_version":2', '"schema_version":2,"schema_version":2'))['ok'])

    def test_nvs_mock_duplicate_reboot_collision_replay_and_expired_recovery(self):
        one=self.config();p=self.fixture('config');p.update(config_version=2,message_id='00000000-0000-4000-8000-000000000012')
        two=self.signed(p)['wire']
        collision=self.config(lighting_mode='manual')
        r=self.call('config', steps=[dict(raw=one),dict(raw=one),dict(raw=one,reboot=True),dict(raw=collision),dict(raw=two),dict(raw=one)])
        self.assertEqual([x['accepted'] for x in r['results']], [True,True,True,False,True,False])
        self.assertEqual(r['writes'],2)
        recovered=self.call('config',stored=one,now=NOW+3600,steps=[dict(raw=one)])
        self.assertTrue(recovered['recovered'])
        self.assertFalse(recovered['results'][0]['valid'])
        self.assertFalse(recovered['results'][0]['accepted'])
        self.assertEqual(recovered['results'][0]['version'],1)

    def test_nvs_failure_and_corruption_fail_closed(self):
        wire=self.config()
        for fault in ['fail','corrupt']:
            r=self.call('config',steps=[dict(raw=wire,**{fault:True}),dict(raw=wire)])
            self.assertEqual([x['accepted'] for x in r['results']],[False,False])
            self.assertFalse(r['results'][0]['healthy'])
        for kwargs in [dict(stored='broken'),dict(read_fail=True)]:
            r=self.call('config',steps=[dict(raw=wire)],**kwargs)
            self.assertFalse(r['recovered']);self.assertFalse(r['results'][0]['accepted'])

    def compare_controls(self, steps):
        config=json.loads(self.config())
        r=self.call('control',config=self.config(),steps=steps)
        self.assertTrue(r['ok'])
        inputs=[]
        for step in steps:
            stamp=step.get('recorded_at',NOW)
            base=dict(coop_id=1,device_identifier='ESP32_DEVICE_A',recorded_at=stamp)
            readings=[dict(base,sensor_identifier='indoor_dht22_'+str(i+1),value=v,unit='celsius',batch_key='single') for i,v in enumerate(step['temperatures'])]
            inputs.append(dict(now=step.get('now',NOW),boot_id=self.fixture('light-command')['boot_id'],online=step.get('online',True),
                temperatures=readings,reboot=step.get('reboot',False),
                simulated_nh3=dict(base,value=step.get('gas'),recorded_at=step.get('gas_at',NOW),unit='ppm',source='simulated_nh3_ppm' if step.get('simulated',False) else 'MQ135'),
                light=dict(base,device_identifier='ESP32_DEVICE_B',recorded_at=step.get('lux_at',NOW),value=step.get('lux'),unit='lux',source='BH1750',measurement_version='bh1750_lux_v1')))
        expected=self.php.call(dict(mode='control',config=config,inputs=inputs))
        self.assertEqual([x['demand'] for x in r['results']],expected)
        for x in r['results']:
            self.assertFalse(x['enabled'])
            self.assertTrue(all(v is None for v in x['reported'].values()))
            self.assertFalse(x['demand']['heater'] is True and x['demand']['cooling_fan'] is True)
        return r['results']

    def test_threshold_hysteresis_matches_php_in_both_directions(self):
        steps=[dict(temperatures=[t]*5,gas=g,lux=l,simulated=True) for t,g,l in
            [(27.5,10,49),(27.75,9,50),(28,8,150),(28.25,9,151),(28.5,15,150),(28.25,9,50),(28,8,49),(27.75,9,100)]]
        self.compare_controls(steps)

    def test_independent_demands_and_interlock_all_temperature_ranges(self):
        for gas in [0,10]:
            self.compare_controls([dict(temperatures=[i/4]*5,gas=gas,lux=0,simulated=True) for i in range(-160,321)])

    def test_missing_partial_nan_equivalent_stale_out_of_order_and_reboot(self):
        good=dict(temperatures=[27]*5,gas=10,lux=0,simulated=True)
        cases=[dict(temperatures=[27]*4),dict(temperatures=[27]*6),dict(temperatures=[None,27,27,27,27]),
               dict(temperatures=['NaN',27,27,27,27]),dict(temperatures=[True,27,27,27,27]),dict(temperatures=[81]*5),
               dict(online=False),dict(now=NOW+30),dict(recorded_at=NOW+1),dict(recorded_at=NOW-1),dict(simulated=False),
               dict(gas=None),dict(gas=-1),dict(gas_at=NOW-30),dict(lux=-1),dict(lux=65536),dict(lux_at=NOW-30),
               dict(temperatures=[27.75]*5,gas=9,lux=100,reboot=True),dict(now=NOW+3600)]
        for change in cases:
            self.compare_controls([good,dict(good,**change)])

    def test_commands_scope_authority_ttl_mode_replay_and_reconnect(self):
        config=self.config(lighting_mode='manual');p=self.fixture('light-command');wire=json.dumps(p)
        r=self.call('command',config=config,steps=[dict(raw=wire,trusted=True),dict(raw=wire,trusted=True),dict(raw=wire,trusted=True,disconnect=True)])
        self.assertEqual([x['accepted'] for x in r['results']],[True,True,True])
        self.assertEqual([x['demand'] for x in r['results']],[True,True,None])
        for options in [dict(trusted=False),dict(trusted=True,retained=True),dict(trusted=True,now=NOW+30),
                        dict(trusted=True,boot='00000000-0000-4000-8000-000000000099')]:
            self.assertFalse(self.call('command',config=config,steps=[dict(raw=wire,**options)])['results'][0]['accepted'])
        for fields in [dict(coop_id=2),dict(device_identifier='ESP32_DEVICE_B'),dict(config_version=2),dict(actuator='heater'),
                       dict(desired_state=1),dict(retained=True),dict(mode='auto'),dict(expires_at='2026-12-01T08:00:31Z')]:
            self.assertFalse(self.call('command',config=config,steps=[dict(raw=json.dumps(dict(p,**fields)),trusted=True)])['results'][0]['accepted'])
        collision=dict(p,desired_state=False)
        newer=dict(p,request_id='00000000-0000-4000-8000-000000000055',generated_at='2026-12-01T08:00:01Z')
        r=self.call('command',config=config,steps=[dict(raw=wire,trusted=True),dict(raw=json.dumps(collision),trusted=True),
            dict(raw=json.dumps(newer),trusted=True,now=NOW+1),dict(raw=wire,trusted=True,now=NOW+2)])
        self.assertEqual([x['accepted'] for x in r['results']],[True,False,True,False])
        p['mode']='auto'
        self.assertTrue(self.call('command',config=self.config(),steps=[dict(raw=json.dumps(p),trusted=True)])['results'][0]['accepted'])

    def test_generated_feedback_passes_unchanged_php_v2_validator(self):
        for mode in ['ack','report']:
            for sequence in [1,2147483647]:
                r=self.call(mode,config=self.config(),sequence=sequence)
                self.assertTrue(r['ok'])
                self.assertTrue(self.php.call(dict(mode='validate',schema=mode,payload=r['payload']))['ok'])
                if mode=='report':self.assertTrue(all(v is None for v in r['payload']['states'].values()))
            self.assertFalse(self.call(mode,config=self.config(),sequence=0)['ok'])
        for status in ['acknowledged','applied','rejected']:
            self.assertTrue(self.call('ack',config=self.config(),status=status)['ok'])

    def test_lcd_two_temperatures_missing_stale_expiry_and_retained(self):
        p=self.fixture('display');p['temperatures']['outdoor']=dict(p['temperatures']['indoor'],value=27.5)
        raw=json.dumps(p)
        self.assertEqual(self.call('display',raw=raw)['line'],'IN:28.0 OUT:27.5')
        self.assertEqual(self.call('display',raw=raw,render_at=NOW+30)['line'],'IN:-- OUT:--')
        for kwargs in [dict(retained=True),dict(coop=2),dict(device='ESP32_DEVICE_A'),dict(now=NOW+30)]:
            self.assertFalse(self.call('display',raw=raw,**kwargs)['ok'])
        p['temperatures']['indoor'].update(value=None,status='missing',recorded_at=None)
        self.assertEqual(self.call('display',raw=json.dumps(p))['line'],'IN:-- OUT:27.5')
        p=self.fixture('display');p['temperatures']['indoor']['recorded_at']='2026-12-01T07:59:30Z'
        self.assertFalse(self.call('display',raw=json.dumps(p))['ok'])
        for temp in [-40,80]:
            p=self.fixture('display')
            for name in ['indoor','outdoor']:p['temperatures'][name]=dict(value=temp,unit='celsius',status='fresh',recorded_at=p['generated_at'])
            self.assertLessEqual(len(self.call('display',raw=json.dumps(p))['line']),16)

    def test_mq135_bounded_adc_filter_warmup_invalid_and_gap_reset(self):
        steps=[dict(value=100,at=0,ready=False)]+[dict(value=x,at=i*1000) for i,x in enumerate([100,200,300,400,500,600])]
        steps += [dict(value=None,at=6000),dict(value=4095,at=7000),dict(value=0,at=30000)]
        self.assertEqual(self.call('adc',steps=steps)['values'],[None,100,150,200,250,300,400,None,4095,0])

    def test_topics_match_v2_lock_and_default_hardware_remains_blocked(self):
        lock=json.loads((ROOT/'contracts/firmware/v2/contract-lock.json').read_text())
        for spec in lock['topics'].values():
            suffix=spec['suffix'].split('/integration/v2/')[1]
            r=self.call('topic',suffix=suffix)
            self.assertTrue(r['ok']);self.assertTrue(r['topic'].endswith(spec['suffix']))
        for options in [dict(suffix='actuator/set',coop=0),dict(suffix='ack',device='bad/+'),dict(suffix='heater/set')]:
            self.assertFalse(self.call('topic',**options)['ok'])
        defaults=(ROOT/'firmware/shared/PoultriqProtocol/src/PoultriqDefaults.h').read_text()
        for macro in ['FW_NETWORK_ENABLED','FW_PHYSICAL_OUTPUTS_ENABLED','FW_V2_INTEGRATION','FW_V2_AUTHORIZED_SESSION','FW_SIMULATED_NH3_ENABLED']:
            self.assertIn('#define '+macro+' 0',defaults)
        self.assertIn('#if FW_PHYSICAL_OUTPUTS_ENABLED',defaults)


if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--runner',required=True);parser.add_argument('--php',default='php')
    ARGS,rest=parser.parse_known_args();unittest.main(argv=[sys.argv[0]]+rest,verbosity=2)
