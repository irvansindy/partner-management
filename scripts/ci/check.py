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
