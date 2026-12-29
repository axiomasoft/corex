#!/usr/bin/env python3
"""Validate PHP platform, Laravel compatibility, vendored ecosystem purity, and monorepo lockstep constraints.

Exit 0 = all rules hold; exit 1 = violations listed one per line. Run from repository root; stdlib only.
"""
from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path.cwd()
COREX_VERSION = '2.0.0'
COREX_CONSTRAINT = '^2.0'
PRODUCT_ALIASES = {'flex/crm': '1.0.x-dev'}
PRODUCT_CONSTRAINTS = {'flex/crm': '^1.0@dev'}
POLICY_PATH = ROOT / 'scripts/distribution/release-2.0-policy.json'
VENDOR_MANIFEST_PATH = ROOT / 'extra/vendors/manifest.json'
PHP = '>=8.5 <8.7'
ILLUMINATE = '^13.0'
FORBIDDEN_PREFIXES = ('axiomasoft/', 'axioma-studio/')


def load(path: Path) -> dict:
    return json.loads(path.read_text(encoding='utf-8'))


def main() -> int:
    policy = load(POLICY_PATH)
    vendor_manifest = load(VENDOR_MANIFEST_PATH)
    vendored_versions: dict[str, str] = {}
    for spec in vendor_manifest.get('vendors', {}).values():
        ver = spec['version']
        for canonical in spec['packages'].values():
            vendored_versions[canonical] = ver

    packages: dict[str, tuple[str, dict]] = {}
    for manifest in sorted([*ROOT.glob('packages/*/composer.json'), *ROOT.glob('products/*/composer.json')]):
        data = load(manifest)
        packages[data['name']] = (manifest.parent.name, data)

    mono = set(packages)
    corex = {channel['name'] for channel in policy['channels'].values()}
    mono_constraints = {**dict.fromkeys(corex, COREX_CONSTRAINT), **PRODUCT_CONSTRAINTS}
    violations: list[str] = []

    if set(mono_constraints) != mono:
        violations.append(
            f'ROOT: cohort: missing={sorted(mono - set(mono_constraints))}, extra={sorted(set(mono_constraints) - mono)}'
        )

    roots = [('ROOT', load(ROOT / 'composer.json'), True)]
    roots += [(packages[n][0], packages[n][1], False) for n in sorted(packages)]

    for label, data, is_root in roots:
        def bad(code: str, detail: str) -> None:
            violations.append(f'{label}: {code}: {detail}')

        name_self = data.get('name', '')
        if any(name_self.startswith(p) for p in FORBIDDEN_PREFIXES):
            bad('forbidden-vendor', f'package name {name_self!r} uses forbidden prefix')

        if data.get('require', {}).get('php') != PHP:
            bad('php', f"require.php={data.get('require', {}).get('php')!r}, expected {PHP!r}")

        if data.get('minimum-stability') != 'stable':
            bad('stability', f"minimum-stability={data.get('minimum-stability')!r}")
        if data.get('prefer-stable') is not True:
            bad('stability', 'prefer-stable must be true')

        for section in ('require', 'require-dev', 'suggest', 'conflict', 'replace'):
            entries = data.get(section, {})
            if not isinstance(entries, dict):
                continue
            for dep, constraint in sorted(entries.items()):
                if any(dep.startswith(p) for p in FORBIDDEN_PREFIXES):
                    bad('forbidden-vendor', f'{section}.{dep} uses forbidden vendor prefix')
                if section in ('require', 'require-dev'):
                    if dep in mono and constraint != mono_constraints[dep]:
                        bad('mono-constraint', f'{dep}={constraint!r}, expected {mono_constraints[dep]!r}')
                    elif dep.startswith('illuminate/') and constraint != ILLUMINATE:
                        bad('illuminate', f'{dep}={constraint!r}, expected {ILLUMINATE!r}')
                    elif dep not in mono and isinstance(constraint, str) and re.search(r'@(dev|alpha|beta|RC)|dev-|-alpha|-beta', constraint):
                        bad('prerelease', f'{dep}={constraint!r}')

    lock = load(ROOT / 'composer.lock')
    locked_packages = {p['name']: p for p in lock.get('packages', []) + lock.get('packages-dev', [])}

    for name in sorted(locked_packages):
        if any(name.startswith(p) for p in FORBIDDEN_PREFIXES):
            violations.append(f'ROOT: locked-forbidden-vendor: {name} must not exist in composer.lock')

    for name in sorted(corex):
        locked = locked_packages.get(name, {})
        if locked.get('version') != COREX_VERSION or locked.get('dist', {}).get('type') != 'path':
            violations.append(f'ROOT: locked-cohort: {name} must resolve at {COREX_VERSION!r} from a path repository')

    for name, expected_ver in sorted(vendored_versions.items()):
        locked = locked_packages.get(name, {})
        if locked.get('version') != expected_ver or locked.get('dist', {}).get('type') != 'path':
            violations.append(
                f'ROOT: vendored-pin: {name} must resolve at {expected_ver!r} from extra/vendors/ path repo (got {locked.get("version")!r}, dist={locked.get("dist", {}).get("type")!r})'
            )

    for line in violations:
        print(line)
    if violations:
        print(f'manifests FAIL: {len(violations)} violations', file=sys.stderr)
        return 1
    print(f'manifests OK: {len(roots)} roots, {len(vendored_versions)} vendored packages, 0 axiomasoft/axioma-studio entries')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
