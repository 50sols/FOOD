"""Offline regression tests for the three-app store release guard."""
import importlib.util
import json
import tempfile
import unittest
from pathlib import Path

src = Path(__file__).resolve().parents[1] / 'check-three-app-store-release.py'
spec = importlib.util.spec_from_file_location('foodex_store_guard', src)
guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guard)


class StoreReleaseTests(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        (self.root / 'VERSION').write_text('1.0.128\n')
        lanes = []
        for app, package in guard.APPS.items():
            folder = self.root / 'apps' / f'{app}_app'
            folder.mkdir(parents=True)
            (folder / 'pubspec.yaml').write_text(f'name: foodex_{app}_app\nversion: 1.0.128+128\n')
            for platform in ('android', 'ios'):
                lanes.append({'app': app, 'platform': platform, 'identifier': package,
                              'version': '1.0.128', 'build': '128'})
        folder = self.root / 'store' / 'submission'
        folder.mkdir(parents=True)
        self.metadata = folder / 'metadata.json'
        self.write({'release': {'version': '1.0.128', 'build': 128},
                    'production_base_url': 'https://foodex.50sols.com', 'lanes': lanes})

    def write(self, value):
        self.metadata.write_text(json.dumps(value))

    def test_all_apps_and_separate_signing_secrets(self):
        version, build, matrix = guard.validate(self.root, 'all')
        self.assertEqual((version, build), ('1.0.128', 128))
        self.assertEqual([item['app'] for item in matrix], ['customer', 'driver', 'van'])
        self.assertEqual(len({item['keystore'] for item in matrix}), 3)

    def test_single_app(self):
        self.assertEqual(guard.validate(self.root, 'van')[2][0]['package'], 'com.foodex.van')

    def test_stale_store_metadata_blocks(self):
        data = json.loads(self.metadata.read_text())
        data['lanes'][0]['version'] = '1.0.95'
        self.write(data)
        with self.assertRaisesRegex(ValueError, 'Stale'):
            guard.validate(self.root, 'all')

    def test_wrong_bundle_id_blocks(self):
        data = json.loads(self.metadata.read_text())
        data['lanes'][0]['identifier'] = 'com.example.changed'
        self.write(data)
        with self.assertRaisesRegex(ValueError, 'package ID mismatch'):
            guard.validate(self.root, 'customer')

    def test_desynchronized_pubspec_blocks(self):
        (self.root / 'apps' / 'driver_app' / 'pubspec.yaml').write_text('version: 1.0.129+129\n')
        with self.assertRaises(ValueError):
            guard.validate(self.root, 'all')

    def test_unsupported_app_blocks(self):
        with self.assertRaisesRegex(ValueError, 'Unsupported'):
            guard.validate(self.root, 'another')


if __name__ == '__main__':
    unittest.main()
