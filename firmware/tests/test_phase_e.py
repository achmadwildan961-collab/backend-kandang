import argparse
import hashlib
import hmac
import json
from pathlib import Path
import unittest
from test_contract import JsonProcess


class SignedTransport(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.cpp = JsonProcess([ARGS.runner])

    @classmethod
    def tearDownClass(cls):
        cls.cpp.close()

    def call(self, **changes):
        case = dict(mode='signed', topic='smart-kandang/coops/1/devices/ESP32_DEVICE_A/integration/v2/session/hello',
                    key='a' * 64, direction='up', raw='{"message_id":"test"}')
        case.update(changes)
        return case, self.cpp.call(case)

    def test_hmac_cross_language_and_topic_roundtrip(self):
        for direction, suffix, policy in [('up', 'session/hello', '0'), ('down', 'config/threshold', '1'), ('down', 'actuator/set', '0')]:
            topic = 'smart-kandang/coops/1/devices/ESP32_DEVICE_A/integration/v2/' + suffix
            case, result = self.call(topic=topic, direction=direction)
            data = f'poultriq-e1\n{direction}\n{topic}\n{policy}\n{case["raw"]}'.encode()
            expected = hmac.new(case['key'].encode(), data, hashlib.sha256).hexdigest() + '\n' + case['raw']
            self.assertEqual(result['frame'], expected)
            self.assertEqual(result['logical'], topic)
            self.assertEqual(result['topic'], topic.replace('/v2/', '/v2/signed/'))
            self.assertTrue(result['verified'])

    def test_tamper_reflection_wrong_key_and_scope_are_rejected(self):
        case, good = self.call()
        for changes in [dict(verify=good['frame'] + ' '), dict(key='b' * 64), dict(direction='down'),
                        dict(topic=case['topic'].replace('DEVICE_A', 'DEVICE_B'))]:
            args = dict(verify=good['frame'])
            args.update(changes)
            _, result = self.call(**args)
            self.assertFalse(result['verified'])

    def test_unsigned_oversize_and_missing_key_fail_closed(self):
        self.assertFalse(self.call(verify='{}')[1]['verified'])
        self.assertFalse(self.call(verify='a' * 2049)[1]['verified'])
        self.assertFalse(self.call(key='')[1]['ok'])

    def test_locked_vectors(self):
        root = Path(__file__).resolve().parents[2] / 'contracts/firmware/signed_e1'
        lock = json.loads((root / 'contract-lock.json').read_text())
        self.assertEqual(hashlib.sha256((root / 'vectors.json').read_bytes()).hexdigest(), lock['vectors_sha256'])
        for v in json.loads((root / 'vectors.json').read_text()):
            _, actual = self.call(topic=v['logical_topic'], direction=v['direction'], key=v['test_only_key'], raw=v['raw_json'])
            self.assertEqual(actual['frame'], v['frame'])


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--runner', required=True)
    ARGS, rest = parser.parse_known_args()
    unittest.main(argv=['phase-e'] + rest)
