#!/usr/bin/env python3
"""Static and synthetic checks only: no Docker, network, Laravel or SQL execution."""
import ast
import base64
import io
import json
import tempfile
import time
from pathlib import Path
import re
import subprocess
import tarfile
import unittest
from unittest.mock import patch
from copy import deepcopy

import run


def evidence(suite, count):
    lines = ['PASS: C05_PHPUNIT_BOOTSTRAP'] * (1 if suite == 'JavaScript' else 2)
    if suite in ('Unit', 'Feature'):
        lines += ['PASS: ' + name for name in ('MIGRATION_GATE_EMPTY_SANDBOX',
                  'MIGRATE_SECOND_LEDGER_UNCHANGED', 'C04_MIGRATIONS', 'RUNNER_GATE',
                  'C05_GATE_BEFORE_PHPUNIT')]
        lines += ['PASS: MIGRATE_FIRST ' + str(len(list((run.ROOT / 'database/migrations').glob('*.php'))))]
    elif suite == 'Integration':
        lines += ['PASS: C05C_BEFORE_EMPTY', 'PASS: C05C_GATE_BEFORE_PHPUNIT', 'PASS: C05C_AFTER_EMPTY']
        lines += ['PASS: C05C_SETUP', 'PASS: C05C_TEARDOWN'] * count
    else:
        lines += ['PASS: ' + name for name in ('C05D_BEFORE_EMPTY', 'C05D_AFTER_EMPTY',
                  'C05D_BEFORE_JS', 'C05D_AFTER_JS', 'C05D_RENDERER id', 'C05D_RENDERER en')]
    return '\n'.join(lines) + '\n'


def complete(suite):
    if suite == 'JavaScript':
        return evidence(suite, 0) + 'Company export download: ID/EN validation, pending, success, HTML redirect and network failure passed.'
    count = run.BASELINES[suite][0]
    xml = '<testsuites><testsuite>' + '<testcase assertions="1000"/>' * count + '</testsuite></testsuites>'
    return evidence(suite, count) + 'PM_JUNIT:' + base64.b64encode(xml.encode()).decode()


class SafetyTests(unittest.TestCase):
    def test_engine_identity_and_override_rejection(self):
        identity = ('default', 'unix:///var/run/docker.sock', 'engine-a', 'linux')
        for current in (identity, ('other', *identity[1:]),
                        (identity[0], 'unix:///other.sock', *identity[2:]),
                        (*identity[:2], 'engine-b', 'linux')):
            with patch.object(run, 'ENGINE', identity), patch.object(run, 'BLOCKED', False), \
                    patch.object(run, 'engine_identity', return_value=current) as probe, \
                    patch.object(run, 'call') as execute, patch.dict(run.os.environ, {}, clear=True):
                if current == identity:
                    run.docker_call('start', 'exact-id')
                    run.docker_call('exec', 'exact-id', 'probe')
                    self.assertEqual(probe.call_count, 2)
                    self.assertEqual(execute.call_count, 2)
                else:
                    with self.assertRaises(RuntimeError):
                        run.docker_call('start', 'exact-id')
                    with self.assertRaises(RuntimeError):
                        run.docker_call('stop', 'exact-id')
                    execute.assert_not_called()
        for key in ('DOCKER_CONFIG', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_TLS',
                    'DOCKER_TLS_VERIFY', 'DOCKER_CERT_PATH', 'DOCKER_API_VERSION', 'BUILDX_BUILDER'):
            with self.assertRaises(RuntimeError):
                run.docker_environment({key: ''})

    def test_engine_capture(self):
        import json
        from types import SimpleNamespace
        values = ['default', json.dumps([{'Endpoints': {'docker': {
            'Host': 'unix:///var/run/docker.sock', 'SkipTLSVerify': False}}, 'TLSMaterial': {}}]),
            json.dumps({'ID': 'engine-a', 'OSType': 'linux'})]
        with patch.dict(run.os.environ, {}, clear=True), patch.object(run, 'call',
                side_effect=[SimpleNamespace(stdout=v.encode()) for v in values]):
            self.assertEqual(run.engine_identity(), ('default', 'unix:///var/run/docker.sock', 'engine-a', 'linux'))

    def test_network_membership_and_identity(self):
        good = {'Id': 'netid', 'Labels': {run.LABEL: 'owner'}, 'Internal': True,
                'Driver': 'bridge', 'EnableIPv6': False, 'Containers': {'dbid': {}}}
        run.network_ok(good, 'netid', 'owner', {'dbid'})
        for key, value in [('Id', 'other'), ('Labels', {}), ('Internal', False),
                           ('Driver', 'host'), ('EnableIPv6', True), ('Containers', {'intruder': {}})]:
            bad = dict(good, **{key: value})
            with self.assertRaises(RuntimeError):
                run.network_ok(bad, 'netid', 'owner', {'dbid'})

    def test_container_profiles(self):
        for role in ('mysql', 'runner'):
            runner = role == 'runner'
            good = {'Id': 'cid', 'Image': 'imageid', 'State': {'Status': 'running'},
                    'Config': {'Labels': {run.LABEL: 'owner'}, 'User': '65534:65534' if runner else ''},
                    'NetworkSettings': {'Networks': {'net': {'NetworkID': 'netid', 'Aliases': ['mysql_testing']}}, 'Ports': {}},
                    'Mounts': [], 'HostConfig': {'NetworkMode': 'netid', 'Privileged': False,
                    'IpcMode': 'private', 'CgroupnsMode': 'private', 'RestartPolicy': {'Name': 'no', 'MaximumRetryCount': 0},
                    'Tmpfs': run.JOB_TMPFS if runner else run.DB_TMPFS, 'ReadonlyRootfs': runner,
                    'CapDrop': ['ALL'] if runner else [], 'SecurityOpt': ['no-new-privileges:true'] if runner else []}}
            def verify(value):
                run.container_ok(value, 'cid', 'imageid', 'owner', 'net', 'netid', role, 'running')
            verify(good)
            for key, value in [('Binds', ['/host:/tmp']), ('PortBindings', {'80/tcp': [{}]}),
                               ('Tmpfs', {}), ('Privileged', True), ('CapAdd', ['SYS_ADMIN']),
                               ('Devices', [{}]), ('PidMode', 'host'), ('IpcMode', 'host'),
                               ('CgroupnsMode', 'host'), ('RestartPolicy', {'Name': 'always'})]:
                bad = deepcopy(good)
                bad['HostConfig'][key] = value
                with self.subTest(role=role, key=key), self.assertRaises(RuntimeError):
                    verify(bad)
            for key, value in [('Id', 'other'), ('Image', 'other'),
                               ('Mounts', [{'Type': 'volume', 'Destination': '/tmp'}])]:
                with self.assertRaises(RuntimeError):
                    verify(dict(good, **{key: value}))
            bad = deepcopy(good)
            bad['Config']['Labels'] = {}
            with self.assertRaises(RuntimeError):
                verify(bad)
            if runner:
                for key, value in [('SecurityOpt', []), ('CapDrop', []), ('ReadonlyRootfs', False)]:
                    bad = deepcopy(good)
                    bad['HostConfig'][key] = value
                    with self.assertRaises(RuntimeError):
                        verify(bad)
                bad = deepcopy(good)
                bad['Config']['User'] = '0'
                with self.assertRaises(RuntimeError):
                    verify(bad)
            bad = deepcopy(good)
            bad['NetworkSettings']['Networks']['unexpected'] = {}
            with self.assertRaises(RuntimeError):
                verify(bad)
            bad = deepcopy(good)
            bad['HostConfig']['Tmpfs'] = dict(bad['HostConfig']['Tmpfs'])
            first = next(iter(bad['HostConfig']['Tmpfs']))
            bad['HostConfig']['Tmpfs'][first] = 'rw,size=1'
            with self.assertRaises(RuntimeError):
                verify(bad)

    def test_safety_failure_latches_mutations(self):
        with patch.object(run, 'BLOCKED', False), patch.object(run, 'ENGINE', ('default', '', '', '')), \
                patch.object(run, 'call') as execute:
            with self.assertRaises(RuntimeError):
                run.require(False, 'Synthetic safety failure')
            with self.assertRaises(RuntimeError):
                run.docker_call('start', 'exact-id')
            execute.assert_not_called()

    @classmethod
    def setUpClass(cls):
        cls.mods = run.modules()

    def test_local_execution_rejected(self):
        for environment in ({}, {'GITHUB_ACTIONS': 'true'},
                            {'GITHUB_ACTIONS': 'true', 'RUNNER_ENVIRONMENT': 'self-hosted'}):
            with self.assertRaises(RuntimeError):
                run.hosted_gate(environment)

    def test_snapshot_exclusions(self):
        select = self.mods['unit']['select_extra']
        for name in ('.env', '.env.testing', 'storage/app/business.pdf', 'vendor/autoload.php',
                     'bootstrap/cache/config.php', 'public/storage/file', '.git/config'):
            self.assertFalse(select(name), name)
        self.assertTrue(select('.env.example'))
        with self.assertRaises(Exception):
            select('../secret')

    def test_prepare_preserves_tracked_vendor_views(self):
        from types import SimpleNamespace
        included = (
            'resources/views/vendor/adminlte/partials/navbar/locale-switch.blade.php',
            'resources/views/vendor/adminlte/page.blade.php',
            'resources/views/vendor/scramble/docs.blade.php',
            'resources/views/vendor/translation-manager/index.php',
            'resources/views/vendor/scramble/.gitkeep',
            'resources/views/admin/example.blade.php', '.env.example',
        )
        excluded = (
            'vendor/autoload.php', 'resources/vendor/autoload.php',
            'node_modules/pkg/index.js', 'storage/app/business.pdf',
            'bootstrap/cache/config.php', 'public/storage/file', '.git/config',
            '.env', '.env.testing',
            'resources/views/vendor/adminlte/.env',
            'resources/views/vendor/adminlte/.env.example',
            'resources/views/vendor/adminlte/.git/config',
            'resources/views/vendor/adminlte/vendor/autoload.php',
            'resources/views/vendor/adminlte/node_modules/pkg/index.js',
        )
        payload = io.BytesIO()
        with tarfile.open(fileobj=payload, mode='w') as archive:
            for name in included + excluded:
                body = name.encode()
                member = tarfile.TarInfo(name)
                member.size = len(body)
                archive.addfile(member, io.BytesIO(body))
        with tempfile.TemporaryDirectory() as folder, patch.object(
                run, 'call', return_value=SimpleNamespace(stdout=payload.getvalue())) as execute:
            destination = Path(folder)
            run.prepare(destination, self.mods)
            execute.assert_called_once_with(['git', 'archive', '--format=tar', 'HEAD'], timeout=120)
            for name in included:
                self.assertEqual((destination / name).read_bytes(), name.encode(), name)
            for name in excluded:
                self.assertFalse((destination / name).exists(), name)
            self.assertFalse((destination / 'vendor').exists())
            self.assertTrue((destination / 'Dockerfile').is_file())
            self.assertEqual((destination / '.dockerignore').read_text(),
                             '# CI snapshot already filtered by prepare()\n')
        # The checksum-verified local/archive-extras selector is unchanged.
        self.assertFalse(self.mods['unit']['select_extra'](included[0]))

    def test_prepare_rejects_unsafe_vendor_view_entries(self):
        from types import SimpleNamespace
        for name, kind in (
            ('resources/views/vendor/adminlte/link.blade.php', tarfile.SYMTYPE),
            ('resources/views/vendor/adminlte/../escape.blade.php', tarfile.REGTYPE),
            ('resources/views/vendor/adminlte/../../../../outside', tarfile.REGTYPE),
        ):
            with self.subTest(name=name), tempfile.TemporaryDirectory() as folder:
                payload = io.BytesIO()
                with tarfile.open(fileobj=payload, mode='w') as archive:
                    member = tarfile.TarInfo(name)
                    member.type = kind
                    if kind == tarfile.SYMTYPE:
                        member.linkname = '/etc/passwd'
                    archive.addfile(member)
                with patch.object(run, 'BLOCKED', False), patch.object(
                        run, 'call', return_value=SimpleNamespace(stdout=payload.getvalue())):
                    with self.assertRaises(Exception):
                        run.prepare(Path(folder), self.mods)

    def test_prepare_preserves_tender_translation_and_asset_sources(self):
        from types import SimpleNamespace
        included = (
            'resources/views/admin/tenders/vendor/index.blade.php',
            'resources/views/admin/tenders/vendor/modal_create_tender_vendor.blade.php',
            'resources/views/admin/tenders/vendor/tenders_vendor_js.blade.php',
            'resources/lang/vendor/adminlte/id/adminlte.php',
            'public/vendor/summernote/lang/summernote-id-ID.min.js',
        )
        payload = io.BytesIO()
        with tarfile.open(fileobj=payload, mode='w') as archive:
            for name in included:
                body = name.encode()
                member = tarfile.TarInfo(name)
                member.size = len(body)
                archive.addfile(member, io.BytesIO(body))
        with tempfile.TemporaryDirectory() as folder, patch.object(
                run, 'call', return_value=SimpleNamespace(stdout=payload.getvalue())):
            destination = Path(folder)
            run.prepare(destination, self.mods)
            for name in included:
                self.assertEqual((destination / name).read_bytes(), name.encode(), name)
                self.assertFalse(self.mods['unit']['select_extra'](name))

    def test_vendor_namespace_exceptions_remain_narrow(self):
        from types import SimpleNamespace
        prefixes = ('resources/views/vendor/', 'resources/views/admin/tenders/vendor/',
                    'resources/lang/vendor/', 'public/vendor/')
        for prefix in prefixes:
            for suffix in ('.env', '.env.example', 'package/.git/config',
                           'package/vendor/autoload.php', 'package/node_modules/index.js'):
                with self.subTest(prefix=prefix, suffix=suffix):
                    self.assertFalse(run.select_snapshot(prefix + suffix, self.mods))
            with self.subTest(prefix=prefix), tempfile.TemporaryDirectory() as folder:
                payload = io.BytesIO()
                with tarfile.open(fileobj=payload, mode='w') as archive:
                    member = tarfile.TarInfo(prefix + 'unsafe-link')
                    member.type = tarfile.SYMTYPE
                    member.linkname = '/etc/passwd'
                    archive.addfile(member)
                with patch.object(run, 'BLOCKED', False), patch.object(
                        run, 'call', return_value=SimpleNamespace(stdout=payload.getvalue())):
                    with self.assertRaises(RuntimeError):
                        run.prepare(Path(folder), self.mods)
                    self.assertTrue(run.BLOCKED)
        for name in ('vendor/autoload.php', 'app/vendor/file.php',
                     'resources/views/other/vendor/index.blade.php',
                     'public/other/vendor/file.js'):
            self.assertFalse(run.select_snapshot(name, self.mods))

    def test_guards_preserved_and_assertions_unchanged(self):
        for suite in run.SUITES:
            database = 'observability_scratch_abcdef123456' if suite == 'Integration' else 'partner_management_testing'
            with tarfile.open(fileobj=io.BytesIO(run.overlay(self.mods, suite, database))) as archive:
                raw = archive.extractfile('scripts/testing-safety-guard.php').read().decode()
                lar = archive.extractfile('scripts/testing-laravel-guard.php').read().decode()
                self.assertEqual(raw, self.mods['raw']['GUARD'].replace('partner_management_testing', database))
                self.assertEqual(lar, self.mods['lar']['PHP'].replace('partner_management_testing', database))
                if suite == 'Integration':
                    target = self.mods['integration']['TARGET']
                    before = (run.ROOT / target).read_text()
                    after = archive.extractfile(target).read().decode()
                    self.assertEqual(re.findall(r'\$this->assert\w+\([^;]+;', before),
                                     re.findall(r'\$this->assert(?!ScratchIdentity)\w+\([^;]+;', after))
                if suite == 'JavaScript':
                    target = self.mods['js']['TARGET']
                    before = (run.ROOT / target).read_text()
                    after = archive.extractfile(target).read().decode()
                    self.assertEqual([x for x in before.splitlines() if 'assert' in x],
                                     [x for x in after.splitlines() if 'assert' in x])

    def test_shell_syntax(self):
        for suite in run.SUITES:
            result = subprocess.run(['sh', '-n'], input=run.shell(suite), text=True, capture_output=True)
            self.assertEqual(result.returncode, 0, result.stderr)

    def test_report_requires_evidence_without_maximum(self):
        def fixture(count, child=''):
            xml = '<testsuites><testsuite>' + ('<testcase assertions="30">' + child + '</testcase>') * count + '</testsuite></testsuites>'
            return (evidence('Unit', count) + 'PM_JUNIT:'
                    + base64.b64encode(xml.encode()).decode())
        for count in (168, 451, 900):
            self.assertEqual(run.report(fixture(count), 0, 'Unit')['tests'], count)
        for output, code in [(fixture(1), 1), (fixture(0), 0), (fixture(1, '<skipped/>'), 0),
                             (fixture(1, '<failure/>'), 0), (fixture(167), 0), ('', 0), (fixture(1) + '\nBLOCKED: X', 0)]:
            with self.assertRaises(RuntimeError):
                run.report(output, code, 'Unit')

    def test_junit_children_and_baselines(self):
        for suite, (tests, assertions) in run.BASELINES.items():
            for child in ('', '<system-out>output</system-out><system-err>output</system-err>',
                          '<skipped/>', '<failure/>', '<error/>', '<risky/>', '<warning/>'):
                for count in (0, tests - 1, tests, tests + 1):
                    xml = '<testsuites><testsuite>' + ('<testcase assertions="1000">' + child + '</testcase>') * count + '</testsuite></testsuites>'
                    output = evidence(suite, count)
                    output += 'PM_JUNIT:' + base64.b64encode(xml.encode()).decode()
                    if count >= tests and child in ('', '<system-out>output</system-out><system-err>output</system-err>'):
                        self.assertEqual(run.report(output, 0, suite)['tests'], count)
                    else:
                        with self.assertRaises(RuntimeError):
                            run.report(output, 0, suite)

    def test_integration_and_js_evidence(self):
        xml = '<testsuites><testsuite><testcase assertions="9"/></testsuite></testsuites>'
        fixture = 'PM_JUNIT:' + base64.b64encode(xml.encode()).decode()
        with self.assertRaises(RuntimeError):
            run.report(fixture, 0, 'Integration')
        with self.assertRaises(RuntimeError):
            run.report(fixture + '\nPASS: C05C_SETUP\nPASS: C05C_TEARDOWN', 0, 'Integration')
        with self.assertRaises(RuntimeError):
            run.report(self.mods['js']['SUCCESS'], 0, 'JavaScript')

    def test_complete_and_missing_duplicate_invalid_gates(self):
        for suite in run.SUITES:
            output = complete(suite)
            self.assertEqual(run.report(output, 0, suite)['status'], 'passed')
            for marker in set(evidence(suite, run.BASELINES.get(suite, (0, 0))[0]).splitlines()):
                for bad in (output.replace(marker + '\n', '', 1),
                            output + '\n' + marker,
                            output.replace(marker, marker + ' INVALID', 1)):
                    with self.subTest(suite=suite, marker=marker):
                        with self.assertRaises(RuntimeError):
                            run.report(bad, 0, suite)
            for reason in ('DATABASE_IDENTITY', 'LEDGER_MISMATCH', 'SCRATCH_NOT_EMPTY',
                           'SCRATCH_IDENTITY', 'SCRATCH_VERIFICATION'):
                with self.assertRaises(RuntimeError):
                    run.report(output + '\nBLOCKED: ' + reason, 0, suite)
            with self.assertRaises(RuntimeError):
                run.report(output, 42, suite)
            with self.assertRaises(RuntimeError):
                run.report(output + '\nPASS: UNKNOWN_GATE', 0, suite)

    def test_gate_producers_and_post_suite_order(self):
        for suite in run.SUITES:
            shell = run.shell(suite)
            with tarfile.open(fileobj=io.BytesIO(run.overlay(self.mods, suite, 'partner_management_testing'))) as archive:
                self.assertEqual(archive.extractfile('scripts/c03c-gate.php').read().decode(), self.mods['runner']['ENTRY'])
                self.assertEqual(archive.extractfile('scripts/c04-migration.php').read().decode(), self.mods['mig']['PHP'])
                empty = archive.extractfile('scripts/ci-empty.php').read().decode()
                for check in ('pmTestingGuard()', '$row === $raw', '[0,0,0,0]', self.mods['mig']['COUNTS']):
                    self.assertIn(check, empty)
                self.assertLess(empty.index('$row === $raw'), empty.index("echo 'PASS:"))
                self.assertLess(empty.index('[0,0,0,0]'), empty.index("echo 'PASS:"))
            if suite in ('Integration', 'JavaScript'):
                prefix = 'C05C' if suite == 'Integration' else 'C05D'
                command = 'vendor/bin/phpunit' if suite == 'Integration' else 'node tests/js/'
                self.assertLess(shell.index(prefix + '_BEFORE_EMPTY'), shell.index(command))
                self.assertGreater(shell.index(prefix + '_AFTER_EMPTY'), shell.index(command))
            else:
                self.assertLess(shell.index('scripts/c03c-gate.php'), shell.index('PASS: C05_GATE_BEFORE_PHPUNIT'))

    def test_post_gate_failure_propagates_in_generated_shell(self):
        # Execute only the generated tail with mocked PHP/Node, no runtime or database.
        tail = run.shell('Integration').split('result=$?\n', 1)[1]
        tail = tail.replace('/tmp/junit.xml', '/nonexistent-ci-fixture/junit.xml')
        for status in (0, 42):
            result = subprocess.run(['sh'], input='result=0\nphp() { return ' + str(status) + '; }\n' + tail,
                                    text=True, capture_output=True)
            self.assertEqual(result.returncode, status)
        tail = run.shell('JavaScript').split('node tests/js/', 1)[1]
        tail = 'node tests/js/' + tail
        for status in (0, 42):
            result = subprocess.run(['sh'], input='set -eu\nnode() { return 0; }\nphp() { return ' + str(status) + '; }\n' + tail,
                                    text=True, capture_output=True)
            self.assertEqual(result.returncode, status)
            self.assertEqual('PASS: C05D_AFTER_JS' in result.stdout, status == 0)

    def test_junit_assertion_minimum_and_negative_counts(self):
        count, minimum = run.BASELINES['Unit']
        def fixture(values):
            xml = '<testsuites><testsuite>' + ''.join('<testcase assertions="%d"/>' % n for n in values) + '</testsuite></testsuites>'
            return evidence('Unit', len(values)) + 'PM_JUNIT:' + base64.b64encode(xml.encode()).decode()
        good = [1] * (count - 1) + [minimum - count + 1]
        self.assertEqual(run.report(fixture(good), 0, 'Unit')['assertions'], minimum)
        for bad in ([1] * count, [-1] + [100] * (count - 1)):
            with self.assertRaises(RuntimeError):
                run.report(fixture(bad), 0, 'Unit')

    def test_runtime_versions_and_mysql_readiness(self):
        good = 'CI_RUNTIME_PHP:8.2.36\nCI_RUNTIME_NODE:22.12.0\nCI_RUNTIME_COMPOSER:2.7.9\n'
        self.assertEqual(run.runtime_versions(good), {'php': '8.2.36', 'node': '22.12.0', 'composer': '2.7.9'})
        for bad in (good.replace('8.2.36', '8.4.0'), good.replace('22.12.0', '20.20.2'),
                    good.replace('2.7.9', 'secret-value'), good + 'CI_RUNTIME_NODE:22.12.0\n', ''):
            with self.assertRaises(RuntimeError):
                run.runtime_versions(bad)
        uid = '00000000-0000-4000-8000-000000000001'
        self.assertEqual(run.mysql_readiness((uid + '\t8.0.46\n').encode()), (uid, '8.0.46'))
        for value in (uid + '\t8.4.0', uid, uid + '\t8.0.46 secret'):
            with self.assertRaises(RuntimeError):
                run.mysql_readiness(value.encode())

    def test_image_resolution(self):
        digest = 'sha256:' + 'a' * 64
        identity = 'sha256:' + 'b' * 64
        actual = {'Id': identity, 'Os': 'linux', 'Architecture': 'amd64', 'RepoDigests': ['node@' + digest]}
        with patch.object(run, 'docker') as command, patch.object(run, 'inspect', return_value=actual) as inspect:
            result = run.resolve_image('node')
            command.assert_called_once_with('pull', '--platform', 'linux/amd64', 'docker.io/library/node:22-bookworm-slim', timeout=300)
            self.assertEqual(inspect.call_args.args, ('image', 'docker.io/library/node@' + digest))
            self.assertEqual(result['reference'], 'docker.io/library/node@' + digest)
            self.assertEqual(result['id'], identity)
        for bad in (dict(actual, RepoDigests=[]), dict(actual, RepoDigests=['other@' + digest]),
                    dict(actual, RepoDigests=['node@' + digest, 'node@sha256:' + 'c' * 64]),
                    dict(actual, Architecture='arm64'), dict(actual, Id='untrusted')):
            with patch.object(run, 'docker'), patch.object(run, 'inspect', return_value=bad):
                with self.assertRaises(RuntimeError):
                    run.resolve_image('node')
        with patch.object(run, 'docker'), patch.object(run, 'inspect', side_effect=[actual, dict(actual, Id='sha256:' + 'd' * 64)]):
            with self.assertRaises(RuntimeError):
                run.resolve_image('node')

    def test_sanitized_diagnostics(self):
        started = time.monotonic()
        secret = 'sensitive-token-must-not-be-serialized'
        with patch.object(run, 'PHASE', 'image_build'):
            for error, code, exit_code in (
                    (run.CommandFailure(42), 'COMMAND_FAILED', 42),
                    (RuntimeError('Engine identity drift'), 'ENGINE_DRIFT', None),
                    (RuntimeError(secret), 'CHECK_REJECTED', None),
                    (subprocess.TimeoutExpired([secret], 1, output=secret), 'COMMAND_TIMEOUT', None),
                    (ValueError(secret), 'INVALID_EVIDENCE', None),
                    (OSError(secret), 'IO_FAILURE', None),
                    (run.CommandFailure(1, secret), 'COMMAND_FAILED', 1)):
                record = run.failure_evidence(error, started)
                self.assertEqual((record['phase'], record['reason_code'], record['exit_code']), ('image_build', code, exit_code))
                self.assertNotIn(secret, json.dumps(record))
                self.assertGreaterEqual(record['runtime_seconds'], 0)
        with patch.object(run, 'PHASE', 'suite_evidence'):
            with self.assertRaises(run.CommandFailure) as raised:
                run.report('CI_PHASE:migration\nBLOCKED: ' + secret, 42, 'Unit')
            result = run.failure_evidence(raised.exception, started)
            self.assertEqual((result['phase'], result['reason_code'], result['exit_code']), ('migration', 'SUITE_EXIT', 42))
            self.assertNotIn(secret, json.dumps(result))

    def test_preparation_failure_artifact_and_latch(self):
        from types import SimpleNamespace
        with tempfile.TemporaryDirectory() as directory, patch.object(run, 'ROOT', Path(directory)), \
                patch.object(run, 'hosted_gate'), patch.object(run, 'BLOCKED', False), \
                patch.object(run, 'call', side_effect=[SimpleNamespace(stdout=b''), SimpleNamespace(stdout=b'a'*40)]), \
                patch.dict(run.os.environ, {'GITHUB_SHA': 'a'*40}, clear=True), \
                patch.object(run.platform, 'machine', return_value='x86_64'), \
                patch.object(run, 'engine_identity', side_effect=RuntimeError('Engine identity drift')), \
                patch.object(run, 'docker') as docker:
            with self.assertRaises(RuntimeError):
                run.main()
            record = json.loads((Path(directory) / 'ci-reports/summary.json').read_text())
            self.assertEqual(record['status'], 'failed')
            self.assertEqual(record['failure']['reason_code'], 'ENGINE_DRIFT')
            self.assertEqual(record['failure']['phase'], 'engine_preflight')
            self.assertTrue(run.BLOCKED)
            docker.assert_not_called()

    def test_failed_junit_diagnostics_and_source_allowlist(self):
        secret = 'SECRET_NEVER_SERIALIZE'
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            rel = 'tests/Unit/ExampleTest.php'
            path = root / rel
            path.parent.mkdir(parents=True)
            path.write_text('<?php\n public function testExample(): void {}\n')
            inventory = run.test_inventory(root)
        xml = ('<testsuites><testsuite failures="1" errors="1" warnings="1" skipped="1" risky="1">'
               '<testcase name="testExample with data set &quot;' + secret + '&quot;" '
               'file="/work/snapshot/' + rel + '" assertions="3"><failure type="PHPUnit\\Framework\\ExpectationFailedException">' + secret + '</failure></testcase>'
               '<testcase name="' + secret + '" file="/tmp/' + secret + '" assertions="0"><error type="' + secret + '"/></testcase>'
               '<testcase assertions="0"><warning/></testcase><testcase><skipped/></testcase>'
               '<testcase><risky/></testcase><testcase assertions="2"><system-out>' + secret + '</system-out></testcase>'
               '</testsuite></testsuites>')
        out = 'PM_JUNIT:' + base64.b64encode(xml.encode()).decode()
        diagnostic = run.junit_diagnostics(out, 'Unit', inventory)
        self.assertEqual(diagnostic['junit_status'], 'parsed')
        self.assertEqual((diagnostic['tests'], diagnostic['assertions']), (6, 5))
        self.assertEqual(diagnostic['observed_problem_elements'], dict.fromkeys(run.DIAG_PROBLEMS.values(), 1))
        self.assertEqual(diagnostic['max_declared_problem_counters'], dict.fromkeys(run.DIAG_PROBLEMS.values(), 1))
        self.assertEqual(diagnostic['identified_cases'], [{'file': rel, 'method': 'testExample', 'problems': ['failures'], 'types': ['PHPUnit\\Framework\\ExpectationFailedException']}])
        self.assertEqual(diagnostic['unidentified_or_truncated_cases'], 4)
        self.assertNotIn(secret, json.dumps(diagnostic))
        self.assertEqual(run.junit_diagnostics(out, 'Feature', inventory)['identified_cases'], [])

    def test_junit_diagnostic_invalid_inputs(self):
        def payload(xml):
            return 'PM_JUNIT:' + base64.b64encode(xml.encode()).decode()
        valid = payload('<testsuite><testcase assertions="1"/></testsuite>')
        for out, status in (('', 'missing'), (valid + '\n' + valid, 'duplicate'),
                            ('PM_JUNIT:!', 'malformed'), ('PM_JUNIT:', 'malformed'),
                            (payload('<testsuite>'), 'malformed'), (payload('<invalid/>'), 'malformed'),
                            (payload('<testsuite><testcase assertions="-1"/></testsuite>'), 'malformed'),
                            (payload('<testsuite errors="-1"/>'), 'malformed'),
                            (payload('<!DOCTYPE testsuite [<!ENTITY x "secret">]><testsuite>&x;</testsuite>'), 'malformed')):
            self.assertEqual(run.junit_diagnostics(out, 'Unit', {})['junit_status'], status)
        with patch.object(run, 'DIAG_MAX_JUNIT', 8):
            self.assertEqual(run.junit_diagnostics(valid, 'Unit', {})['junit_status'], 'oversized')
        self.assertEqual(run.junit_diagnostics(valid, 'JavaScript', {})['junit_status'], 'not_applicable')

    def test_diagnostic_markers_are_allowlisted_not_acceptance(self):
        output = ('CI_RUNTIME_PHP:8.2.36\nCI_RUNTIME_NODE:22.12.0\n'
                  'CI_RUNTIME_COMPOSER:secret\nPASS: C05_GATE_BEFORE_PHPUNIT\n'
                  'PASS: C05_GATE_BEFORE_PHPUNIT\nPASS: secret\nBLOCKED: secret')
        result = run.suite_diagnostics(output, 'Unit', {})
        self.assertEqual(result['runtime_markers'], {'php': '8.2.36', 'node': '22.12.0'})
        self.assertEqual(result['observed_gate_markers'], {'C05_GATE_BEFORE_PHPUNIT': 2})
        self.assertTrue(result['blocked_marker_seen'])
        self.assertNotIn('secret', json.dumps(result))
        with patch.object(run, 'BLOCKED', False), self.assertRaises(run.CommandFailure):
            run.report(output, 0, 'Unit')

    def test_failed_suite_captures_diagnostics_without_stopping_database(self):
        from types import SimpleNamespace
        uid = '00000000-0000-4000-8000-000000000001'
        diagnostics = {}
        xml = '<testsuite errors="1"><testcase assertions="0"><error>secret</error></testcase></testsuite>'
        out = 'CI_PHASE:phpunit\nCI_RUNTIME_PHP:8.2.36\nPM_JUNIT:' + base64.b64encode(xml.encode()).decode()
        # Mock every Docker interaction: no subprocess runs, no network or SQL.
        def fake_inspect(kind, identity):
            # net uses the random suite owner; only IP lookup needs real shape here.
            return {'NetworkSettings': {'Networks': {fake_docker.call_args_list[0].args[-1]: {'IPAddress': '192.0.2.1'}}}}
        with patch.object(run, 'docker', side_effect=['network-id', 'db-id', '', 'runner-id']) as fake_docker, \
                patch.object(run, 'inspect', side_effect=fake_inspect), patch.object(run, 'container_ok'), \
                patch.object(run, 'network_ok'), patch.object(run, 'overlay', return_value=b''), \
                patch.object(run, 'docker_call', side_effect=[SimpleNamespace(returncode=0, stdout=(uid+'\t8.0.46\n').encode()),
                                                            SimpleNamespace(returncode=1, stdout=out.encode(), stderr=b'')]), \
                patch.object(run, 'BLOCKED', False), patch.object(run, 'PHASE', 'hosted_preflight'):
            with self.assertRaises(run.CommandFailure) as error:
                run.run_suite({}, 'Unit', 'runner-image', 'mysql-image', {}, diagnostics)
            self.assertTrue(run.BLOCKED)
            self.assertEqual(error.exception.exit_code, 1)
            self.assertEqual(run.PHASE, 'phpunit')
            self.assertFalse(any(c.args[0] == 'stop' for c in fake_docker.call_args_list))
        self.assertEqual(diagnostics['mysql_version'], '8.0.46')
        self.assertEqual(diagnostics['junit']['observed_problem_elements']['errors'], 1)
        self.assertNotIn('secret', json.dumps(diagnostics))

    def test_failed_suite_diagnostics_reach_artifact_and_next_suite_is_not_started(self):
        from types import SimpleNamespace
        def snapshot(path, mods):
            for name in ('composer.lock', 'package-lock.json'):
                (path / name).write_text('{}')
        def fail(mods, suite, image, mysql_image, inventory, diagnostics):
            diagnostics.update({'junit': {'junit_status': 'missing'}})
            run.phase('phpunit')
            raise run.CommandFailure(1, 'SUITE_EXIT')
        with tempfile.TemporaryDirectory() as folder, patch.object(run, 'ROOT', Path(folder)), \
                patch.object(run, 'hosted_gate'), patch.object(run, 'BLOCKED', False), \
                patch.object(run, 'ENGINE', None), patch.object(run, 'PHASE', 'hosted_preflight'), \
                patch.object(run, 'call', side_effect=[SimpleNamespace(stdout=b''), SimpleNamespace(stdout=b'a'*40)]), \
                patch.dict(run.os.environ, {'GITHUB_SHA': 'a'*40}, clear=True), \
                patch.object(run.platform, 'machine', return_value='x86_64'), patch.object(run, 'engine_identity', return_value=('default', '', 'engine', 'linux')), \
                patch.object(run, 'docker', return_value=''), patch.object(run, 'modules', return_value={}), \
                patch.object(run, 'prepare', side_effect=snapshot), \
                patch.object(run, 'resolve_image', return_value={'reference': 'fixture', 'id': 'fixture'}), \
                patch.object(run, 'inspect', return_value={'Id': 'sha256:'+'b'*64, 'Os': 'linux', 'Architecture': 'amd64'}), \
                patch.object(run, 'run_suite', side_effect=fail) as execute:
            with self.assertRaises(run.CommandFailure):
                run.main()
            record = json.loads((Path(folder) / 'ci-reports/summary.json').read_text())
            self.assertEqual(record['status'], 'failed')
            self.assertEqual(len(record['suites']), 1)
            self.assertEqual(record['suites'][0]['diagnostics'], {'junit': {'junit_status': 'missing'}})
            self.assertEqual(record['suites'][0]['reason_code'], 'SUITE_EXIT')
            self.assertTrue(run.BLOCKED)
            execute.assert_called_once()

    def test_dockerfile_immutable_inputs_and_dependency_checks(self):
        dockerfile = (run.ROOT / 'scripts/ci/Dockerfile').read_text()
        for line in ('FROM ${NODE_IMAGE} AS node', 'FROM ${COMPOSER_IMAGE} AS composer', 'FROM ${PHP_IMAGE}',
                     'composer install --no-autoloader', '--no-scripts --no-plugins',
                     'npm ci --ignore-scripts', 'check-platform-reqs', 'sha256sum -c /tmp/pm-locks.sha256'):
            self.assertIn(line, dockerfile)
        self.assertEqual(dockerfile.count('sha256sum -c /tmp/pm-locks.sha256'), 2)

    def test_workflow_security(self):
        workflow = (run.ROOT / '.github/workflows/ci.yml').read_text()
        self.assertEqual(len(re.findall(r'uses: [\w/-]+@[a-f0-9]{40}\b', workflow)), 2)
        for forbidden in ('secrets.', 'pull_request_target', 'self-hosted', 'write-all', 'push:', 'environment:'):
            self.assertNotIn(forbidden, workflow)
        for required in ('pull_request:', 'workflow_dispatch:', 'contents: read', 'persist-credentials: false',
                         'timeout-minutes:', 'concurrency:', 'if: always()', 'ci-reports/*.json'):
            self.assertIn(required, workflow)


if __name__ == '__main__':
    for source in Path(__file__).parent.glob('*.py'):
        ast.parse(source.read_text(), filename=str(source))
    unittest.main(verbosity=2)
