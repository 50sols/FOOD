#!/usr/bin/env python3
"""FOODEX Play Store preflight: exact identities and synchronized mobile release."""
import argparse
import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
APPS = {
    'customer': 'com.fiftysolution.foodex.customer',
    'driver': 'com.fiftysolution.foodex.driver',
    'van': 'com.foodex.van',
}
SEMVER = re.compile(r'^[0-9]+\.[0-9]+\.[0-9]+$')
PUBSPEC = re.compile(r'(?m)^version:\s*([0-9]+\.[0-9]+\.[0-9]+)\+([1-9][0-9]*)\s*$')


def validate(root: Path, app: str):
    if app not in ('all', *APPS):
        raise ValueError('Unsupported app: ' + app)
    version = (root / 'VERSION').read_text(encoding='utf-8').strip()
    if not SEMVER.fullmatch(version):
        raise ValueError('Invalid VERSION')
    meta = json.loads((root / 'store/submission/metadata.json').read_text(encoding='utf-8'))
    if meta.get('production_base_url') != 'https://foodex.50sols.com':
        raise ValueError('Unexpected production API origin')
    versions = set()
    for name, package in APPS.items():
        source = (root / f'apps/{name}_app/pubspec.yaml').read_text(encoding='utf-8')
        match = PUBSPEC.search(source)
        if not match:
            raise ValueError('Missing version for ' + name)
        actual = (match.group(1), int(match.group(2)))
        versions.add(actual)
        lanes = [row for row in meta.get('lanes', []) if row.get('app') == name]
        if sorted(row.get('platform') for row in lanes) != ['android', 'ios']:
            raise ValueError('Missing store lanes for ' + name)
        for lane in lanes:
            if lane.get('identifier') != package:
                raise ValueError('Store package ID mismatch: ' + name)
            if lane.get('version') != actual[0] or str(lane.get('build')) != str(actual[1]):
                raise ValueError('Stale store metadata: ' + name)
    if len(versions) != 1:
        raise ValueError('Unsynchronized application versions')
    mobile_version, build = next(iter(versions))
    if mobile_version != version or meta.get('release') != {'version': version, 'build': build}:
        raise ValueError('VERSION and metadata release differ')
    matrix = []
    for name in (APPS if app == 'all' else [app]):
        upper = name.upper()
        matrix.append({
            'app': name,
            'package': APPS[name],
            'keystore': f'FOODEX_{upper}_UPLOAD_KEYSTORE_BASE64',
            'store_password': f'FOODEX_{upper}_KEYSTORE_PASSWORD',
            'alias': f'FOODEX_{upper}_KEY_ALIAS',
            'key_password': f'FOODEX_{upper}_KEY_PASSWORD',
        })
    return version, build, matrix


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--app', choices=['all', *APPS], default='all')
    parser.add_argument('--output', type=Path)
    args = parser.parse_args()
    version, build, matrix = validate(ROOT, args.app)
    if args.output:
        with args.output.open('a', encoding='utf-8') as out:
            out.write(f'version={version}\nbuild={build}\n')
            out.write('matrix=' + json.dumps({'include': matrix}, separators=(',', ':')) + '\n')
    print(f'FOODEX Play contract verified: {version}+{build}, selection {args.app}')


if __name__ == '__main__':
    main()
