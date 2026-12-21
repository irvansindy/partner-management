#!/usr/bin/env python3
"""GitHub-hosted CI only; never invoke the Docker execution path locally."""
from collections import Counter
import base64
import hashlib
import io
import json
import os
import platform
from pathlib import Path
import re
import runpy
import secrets
import subprocess
import sys
import tarfile
import tempfile
import time
import uuid
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[2]
LEGACY = ROOT / 'scripts/testing'
sys.path.insert(0, str(LEGACY))
LABEL = 'pm.integration.run'
BASELINES = {'Unit': (168, 1821), 'Feature': (275, 6827), 'Integration': (7, 132)}
SUITES = ('Unit', 'Feature', 'Integration', 'JavaScript')
ENGINE = None
BLOCKED = False
PHASE = 'hosted_preflight'
IMAGE_TAGS = {'node': 'node:22-bookworm-slim', 'composer': 'composer:2.7',
              'php': 'php:8.2-cli-bookworm', 'mysql': 'mysql:8.0'}
PLATFORM = 'linux/amd64'
PHASES = frozenset(('hosted_preflight', 'checkout', 'engine_preflight', 'legacy_manifest',
                    'snapshot', 'image_resolution', 'image_build', 'network_create',
                    'database_create', 'database_start', 'database_readiness', 'runner_create',
                    'suite_execution', 'snapshot_copy', 'runtime_probe', 'bootstrap', 'migration',
                    'runner_gate', 'scratch_before', 'phpunit', 'javascript', 'scratch_after',
                    'suite_evidence', 'post_suite_isolation', 'database_stop'))
REASONS = {
    'Engine identity drift': 'ENGINE_DRIFT', 'Docker environment override rejected': 'DOCKER_OVERRIDE',
    'Network isolation mismatch': 'NETWORK_ISOLATION', 'Container identity/state mismatch': 'CONTAINER_IDENTITY',
    'Container network membership mismatch': 'CONTAINER_NETWORK', 'Container network ID mismatch': 'CONTAINER_NETWORK',
    'Container host access mismatch': 'CONTAINER_HOST_ACCESS', 'Container tmpfs mismatch': 'CONTAINER_TMPFS',
    'Unexpected mount': 'CONTAINER_MOUNT', 'Runner security mismatch': 'RUNNER_SECURITY',
    'MySQL startup profile mismatch': 'MYSQL_PROFILE', 'Database alias missing': 'MYSQL_ALIAS',
    'Disposable MySQL readiness timed out': 'MYSQL_READINESS_TIMEOUT',
    'Missing/duplicate/unexpected safety evidence': 'SAFETY_EVIDENCE',
    'Reviewed baseline reduction rejected': 'BASELINE_REDUCTION', 'Missing/duplicate JUnit report': 'JUNIT_MISSING',
    'Empty/skipped/failing JUnit suite': 'JUNIT_PROBLEM', 'Nonzero JUnit problem count': 'JUNIT_PROBLEM',
    'Invalid JUnit counts': 'JUNIT_COUNTS', 'Runtime evidence mismatch': 'RUNTIME_EVIDENCE',
    'MySQL runtime mismatch': 'MYSQL_VERSION', 'Image digest resolution mismatch': 'IMAGE_DIGEST',
    'Image platform mismatch': 'IMAGE_PLATFORM', 'Hosted checkout must be clean': 'CHECKOUT_DIRTY',
    'Hosted checkout identity mismatch': 'CHECKOUT_SHA', 'Hosted engine is not empty': 'ENGINE_NOT_EMPTY',
    'Runtime version drift': 'RUNTIME_DRIFT', 'Unsupported hosted architecture': 'HOST_ARCH', 'Unexpected context': 'CONTEXT_MISMATCH',
    'Unexpected endpoint/TLS configuration': 'ENDPOINT_MISMATCH', 'Invalid engine identity': 'ENGINE_IDENTITY',
}


class CommandFailure(RuntimeError):
    def __init__(self, exit_code, reason_code='COMMAND_FAILED'):
        super().__init__(reason_code)
        self.exit_code = exit_code
        self.reason_code = reason_code


def phase(name):
    global PHASE
    if name not in PHASES:
        raise RuntimeError('Invalid internal phase')
    PHASE = name


def failure_evidence(error, started):
    # Never serialize exception strings, external output, arguments or environment.
    code, exit_code = 'UNEXPECTED_ERROR', None
    if isinstance(error, CommandFailure):
        code = error.reason_code if error.reason_code in ('COMMAND_FAILED', 'SUITE_EXIT', 'SUITE_BLOCKED') else 'COMMAND_FAILED'
        exit_code = error.exit_code if type(error.exit_code) is int and -255 <= error.exit_code <= 255 else None
    elif isinstance(error, subprocess.TimeoutExpired):
        code = 'COMMAND_TIMEOUT'
    elif isinstance(error, (ET.ParseError, ValueError, KeyError, TypeError)):
        code = 'INVALID_EVIDENCE'
    elif isinstance(error, OSError):
        code = 'IO_FAILURE'
    elif isinstance(error, RuntimeError):
        code = REASONS.get(str(error), 'CHECK_REJECTED')
    return {'phase': PHASE if PHASE in PHASES else 'hosted_preflight', 'reason_code': code,
            'exit_code': exit_code, 'runtime_seconds': round(max(0, time.monotonic() - started), 3)}


def write_evidence(path, evidence):
    # Reports directory is freshly created by the controller, never mounted into a job.
    tmp = path.with_suffix('.tmp')
    tmp.write_text(json.dumps(evidence, indent=2) + '\n')
    tmp.replace(path)
DB_TMPFS = {'/var/lib/mysql': 'rw,nosuid,nodev,size=1073741824'}
JOB_TMPFS = {'/work/snapshot': 'rw,exec,nosuid,nodev,size=1610612736,mode=1777',
             '/tmp': 'rw,nosuid,nodev,size=268435456,mode=1777'}


def require(ok, reason):
    global BLOCKED
    if not ok:
        BLOCKED = True
        raise RuntimeError(reason)


def docker_environment(env):
    require(not any(k.startswith(('DOCKER_', 'COMPOSE_', 'BUILDX_', 'BUILDKIT_'))
                    for k in env), 'Docker environment override rejected')


def engine_identity():
    docker_environment(os.environ)
    context = call(['docker', 'context', 'show']).stdout.decode().strip()
    require(context == 'default', 'Unexpected context')
    config = json.loads(call(['docker', 'context', 'inspect', context]).stdout)[0]
    endpoint = config['Endpoints']['docker']['Host']
    require(endpoint == 'unix:///var/run/docker.sock'
            and not config['Endpoints']['docker'].get('SkipTLSVerify')
            and not config.get('TLSMaterial'), 'Unexpected endpoint/TLS configuration')
    info = json.loads(call(['docker', '--context', 'default', 'info', '--format', '{{json .}}']).stdout)
    require(info.get('ID') and info.get('OSType') == 'linux', 'Invalid engine identity')
    return (context, endpoint, info['ID'], info['OSType'])


def docker_call(*args, **kwargs):
    global BLOCKED
    try:
        require(not BLOCKED and ENGINE is not None, 'Runtime stopped or preflight missing')
        docker_environment(kwargs.get('env') or os.environ)
        require(engine_identity() == ENGINE, 'Engine identity drift')
        return call(['docker', '--context', ENGINE[0], *args], **kwargs)
    except Exception:
        BLOCKED = True
        raise


def network_ok(actual, identity, owner, members):
    require(actual['Id'] == identity and actual.get('Labels', {}).get(LABEL) == owner
            and actual['Internal'] is True and actual['Driver'] == 'bridge'
            and actual['EnableIPv6'] is False
            and set(actual.get('Containers') or {}) == set(members), 'Network isolation mismatch')


def container_ok(actual, identity, image, owner, network, network_id, role, state):
    h, c = actual['HostConfig'], actual['Config']
    require(actual['Id'] == identity and actual['Image'] == image
            and c.get('Labels', {}).get(LABEL) == owner
            and actual['State']['Status'] == state, 'Container identity/state mismatch')
    networks = actual['NetworkSettings']['Networks']
    require(set(networks) == {network} and h['NetworkMode'] == network_id,
            'Container network membership mismatch')
    require(networks[network].get('NetworkID') in ({network_id} if state == 'running' else {'', network_id}),
            'Container network ID mismatch')
    require(not h.get('Binds') and not h.get('Mounts') and not h.get('VolumesFrom')
            and not h.get('PortBindings') and not h.get('PublishAllPorts')
            and not any((actual['NetworkSettings'].get('Ports') or {}).values())
            and h['Privileged'] is False and not h.get('CapAdd')
            and not h.get('Devices') and not h.get('DeviceRequests') and not h.get('Links')
            and not h.get('DeviceCgroupRules')
            and h.get('PidMode', '') == '' and h.get('IpcMode') in ('private', '')
            and h.get('UTSMode', '') == '' and h.get('UsernsMode', '') == ''
            and h.get('CgroupnsMode') == 'private'
            and h['RestartPolicy'] == {'Name': 'no', 'MaximumRetryCount': 0},
            'Container host access mismatch')
    expected = JOB_TMPFS if role == 'runner' else DB_TMPFS
    require(h.get('Tmpfs') == expected, 'Container tmpfs mismatch')
    mounts = actual.get('Mounts', [])
    require(all(m['Type'] == 'tmpfs' and m['Destination'] in expected for m in mounts)
            and len({m['Destination'] for m in mounts}) == len(mounts), 'Unexpected mount')
    if role == 'runner':
        require(h['ReadonlyRootfs'] is True and c['User'] == '65534:65534'
                and h.get('CapDrop') == ['ALL']
                and h.get('SecurityOpt') == ['no-new-privileges:true'], 'Runner security mismatch')
    else:
        require(role == 'mysql' and h['ReadonlyRootfs'] is False and c['User'] in ('', '0', 'root')
                and not h.get('CapDrop') and not h.get('SecurityOpt'), 'MySQL startup profile mismatch')
        require('mysql_testing' in (networks[network].get('Aliases') or []), 'Database alias missing')


def modules():
    # Import definitions only; legacy local entrypoints are never invoked.
    for line in (LEGACY / 'SHA256SUMS').read_text().splitlines():
        digest, name = line.split()
        require(hashlib.sha256((LEGACY / name).read_bytes()).hexdigest() == digest,
                'Legacy source integrity mismatch: ' + name)
    return {key: runpy.run_path(str(LEGACY / ('partner-testing-' + name + '.py')))
            for key, name in {'raw': 'guard', 'lar': 'laravel-guard',
                              'mig': 'migrations-r1', 'runner': 'runner', 'unit': 'unit-committed',
                              'integration': 'integration', 'js': 'javascript'}.items()}


def hosted_gate(env):
    require(env.get('GITHUB_ACTIONS') == 'true' and env.get('RUNNER_ENVIRONMENT') == 'github-hosted'
            and env.get('RUNNER_OS') == 'Linux'
            and env.get('GITHUB_EVENT_NAME') in ('pull_request', 'workflow_dispatch'),
            'GitHub-hosted pull_request/workflow_dispatch required')
    require(env.get('GITHUB_WORKSPACE') == str(ROOT) and str(ROOT).startswith('/home/runner/work/'),
            'Unexpected hosted workspace')
    require(not any(env.get(k) for k in ('DOCKER_CONFIG', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_TLS_VERIFY',
                                        'DOCKER_CERT_PATH', 'COMPOSE_FILE', 'COMPOSE_PROJECT_NAME')),
            'Docker environment override rejected')


def call(args, *, env=None, timeout=180, data=None, check=True):
    p = subprocess.run(args, input=data, capture_output=True, env=env, timeout=timeout)
    if check and p.returncode != 0:
        global BLOCKED
        BLOCKED = True
        raise CommandFailure(p.returncode)
    return p


def docker(*args, **kwargs):
    return docker_call(*args, **kwargs).stdout.decode().strip()


def inspect(kind, identity):
    return json.loads(docker(kind, 'inspect', identity))[0]


def image_id(actual):
    identity = actual.get('Id', '')
    require(re.fullmatch(r'sha256:[a-f0-9]{64}', identity) is not None, 'Image digest resolution mismatch')
    require(actual.get('Os') == 'linux' and actual.get('Architecture') == 'amd64', 'Image platform mismatch')
    return identity


def resolve_image(key):
    tag = IMAGE_TAGS[key]
    repo = tag.split(':', 1)[0]
    canonical = 'docker.io/library/' + repo
    docker('pull', '--platform', PLATFORM, 'docker.io/library/' + tag, timeout=300)
    actual = inspect('image', 'docker.io/library/' + tag)
    identity = image_id(actual)
    digests = set()
    for value in actual.get('RepoDigests') or []:
        name, _, digest = value.partition('@')
        if name in (repo, 'library/' + repo, canonical) and re.fullmatch(r'sha256:[a-f0-9]{64}', digest):
            digests.add(digest)
    require(len(digests) == 1, 'Image digest resolution mismatch')
    pinned = canonical + '@' + next(iter(digests))
    require(image_id(inspect('image', pinned)) == identity, 'Image digest resolution mismatch')
    return {'tag': 'docker.io/library/' + tag, 'reference': pinned, 'id': identity}


def runtime_versions(output):
    patterns = {'php': r'8\.2\.[0-9]+', 'node': r'22\.[0-9]+\.[0-9]+',
                'composer': r'2\.7\.[0-9]+'}
    result = {}
    for key, pattern in patterns.items():
        values = re.findall(r'^CI_RUNTIME_' + key.upper() + r':(.*)$', output, re.M)
        require(len(values) == 1 and re.fullmatch(pattern, values[0]) is not None, 'Runtime evidence mismatch')
        result[key] = values[0]
    return result


def mysql_readiness(output):
    fields = output.decode('ascii').strip().split('\t')
    require(len(fields) == 2 and re.fullmatch(r'8\.0\.[0-9]+', fields[1]) is not None, 'MySQL runtime mismatch')
    return str(uuid.UUID(fields[0])), fields[1]


def select_snapshot(name, mods):
    # The legacy selector is intentionally strict for extra local archive inputs.
    # Hosted CI archives tracked application views, translations and public assets.
    select = mods['unit']['select_extra']
    if select(name):
        return True
    # These are the reviewed tracked application namespaces, not installed
    # dependencies. The original path has already passed legacy normalization.
    # Remove exactly one approved vendor component for the exclusion decision;
    # any nested vendor/node_modules, environment or VCS metadata stays excluded.
    for prefix in ('resources/views/vendor/', 'resources/views/admin/tenders/vendor/',
                   'resources/lang/vendor/', 'public/vendor/'):
        if name.startswith(prefix):
            return select(prefix[:-len('vendor/')] + name[len(prefix):])
    return False


def prepare(destination, mods):
    # Only tracked files; never read local .env, root vendor, storage or generated compatibility files.
    archive = call(['git', 'archive', '--format=tar', 'HEAD'], timeout=120).stdout
    with tarfile.open(fileobj=io.BytesIO(archive)) as src:
        for member in src:
            if not select_snapshot(member.name, mods) or member.isdir():
                continue
            require(member.isfile(), 'Unsupported tracked archive member')
            target = destination / member.name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(src.extractfile(member).read())
    # Candidate CI files may be untracked during static validation, never during hosted execution.
    (destination / 'Dockerfile').write_text((ROOT / 'scripts/ci/Dockerfile').read_text())
    # Selection above is authoritative; development image exclusions must not remove test fixtures.
    (destination / '.dockerignore').write_text('# CI snapshot already filtered by prepare()\n')


def overlay(mods, suite, database):
    files = {
        'scripts/testing-safety-guard.php': mods['raw']['GUARD'],
        'scripts/testing-laravel-guard.php': mods['lar']['PHP'],
        'scripts/c05-bootstrap.php': mods['unit']['BOOTSTRAP'].replace(
            '    pmTestingGuard();',
            "    pmTestingGuard();\n    pmTestingRequire(ini_get('memory_limit') === '512M', 'PHPUNIT_MEMORY_LIMIT');"),
        'tests/CreatesApplication.php': mods['unit']['TRAIT'],
        'scripts/c04-migration.php': mods['mig']['PHP'],
        'scripts/c03c-gate.php': mods['runner']['ENTRY'],
        'scripts/ci-empty.php': empty_gate(mods),
    }
    migrations = sorted(p.stem for p in (ROOT / 'database/migrations').glob('*.php'))
    require(migrations and len(migrations) == len(set(migrations)), 'Migration inventory empty/duplicate')
    files['scripts/c04-expected.json'] = json.dumps(migrations)
    if suite == 'Integration':
        target = mods['integration']['TARGET']
        files[target] = mods['integration']['integration_source']((ROOT / target).read_text())
    if suite == 'JavaScript':
        for key, transform in [('TARGET', 'js_source'), ('RENDERER', 'renderer_source')]:
            target = mods['js'][key]
            files[target] = mods['js'][transform]((ROOT / target).read_text())
    result = io.BytesIO()
    with tarfile.open(fileobj=result, mode='w') as out:
        for name, content in files.items():
            # This is the same schema substitution as the verified Integration overlay.
            content = content.replace('partner_management_testing', database).encode()
            item = tarfile.TarInfo(name)
            item.mode = 0o644
            item.size = len(content)
            out.addfile(item, io.BytesIO(content))
    return result.getvalue()


def empty_gate(mods):
    # Raw guard checks exact inspected IP/account/database/server UUID before PDO.
    return r"""<?php
try {
    require_once __DIR__.'/testing-safety-guard.php';
    $raw = pmTestingGuard();
    $phase = $argv[1] ?? '';
    pmTestingRequire(in_array($phase, ['C05C_BEFORE_EMPTY', 'C05C_AFTER_EMPTY', 'C05D_BEFORE_EMPTY', 'C05D_AFTER_EMPTY'], true), 'EMPTY_PHASE');
    $pdo = new PDO('mysql:host='.pmTestingEnv('PM_TEST_DB_IP').';port=3306;dbname=partner_management_testing', pmTestingEnv('DB_USERNAME'), pmTestingEnv('DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $row = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid')->fetch(PDO::FETCH_ASSOC);
    pmTestingRequire($row === $raw, 'SCRATCH_IDENTITY');
    $counts = __COUNTS__;
    pmTestingRequire(array_map('intval', $pdo->query($counts)->fetch(PDO::FETCH_NUM)) === [0,0,0,0], 'SCRATCH_NOT_EMPTY');
    echo 'PASS: '.$phase."\n";
} catch (Throwable $e) { echo "BLOCKED: SCRATCH_VERIFICATION\n"; exit(42); }
""".replace('__COUNTS__', json.dumps(mods['mig']['COUNTS']))


def safety_evidence(output, suite, tests=0):
    expected = Counter({'PASS: C05_PHPUNIT_BOOTSTRAP': 1 if suite == 'JavaScript' else 2})
    if suite in ('Unit', 'Feature'):
        for marker in ('MIGRATION_GATE_EMPTY_SANDBOX', 'MIGRATE_SECOND_LEDGER_UNCHANGED',
                       'C04_MIGRATIONS', 'RUNNER_GATE', 'C05_GATE_BEFORE_PHPUNIT'):
            expected['PASS: ' + marker] = 1
        expected['PASS: MIGRATE_FIRST ' + str(len(list((ROOT / 'database/migrations').glob('*.php'))))] = 1
    elif suite == 'Integration':
        for marker in ('C05C_BEFORE_EMPTY', 'C05C_AFTER_EMPTY', 'C05C_GATE_BEFORE_PHPUNIT'):
            expected['PASS: ' + marker] = 1
        expected['PASS: C05C_SETUP'] = tests
        expected['PASS: C05C_TEARDOWN'] = tests
    else:
        for marker in ('C05D_BEFORE_EMPTY', 'C05D_AFTER_EMPTY', 'C05D_BEFORE_JS',
                       'C05D_AFTER_JS', 'C05D_RENDERER id', 'C05D_RENDERER en'):
            expected['PASS: ' + marker] = 1
    # Compare exact complete lines, including multiplicity; unknown PASS evidence fails closed.
    actual = Counter(line.strip() for line in output.splitlines() if 'PASS:' in line)
    require(actual == expected, 'Missing/duplicate/unexpected safety evidence')


def node_gate():
    # CI binary lives in the image; the writable snapshot must remain executable.
    return r'''awk '$2 == "/work/snapshot" && $3 == "tmpfs" { n++; f="," $4 ","; if (f ~ /,rw,/ && f ~ /,nosuid,/ && f ~ /,nodev,/ && f !~ /,noexec,/) ok++ } END { exit !(n == 1 && ok == 1) }' /proc/mounts
[ "$(command -v node)" = /usr/local/bin/node ]
[ -f /usr/local/bin/node ] && [ ! -L /usr/local/bin/node ] && [ -x /usr/local/bin/node ]
node -e 'if (process.versions.node.split(".")[0] !== "22") process.exit(42)'
printf 'const value = 1;\n' | node --check
'''


def shell(suite):
    prelude = '''set -eu
umask 077
echo 'CI_PHASE:snapshot_copy'
cp -R /source/. /work/snapshot/
cd /work/snapshot
tar -xf -
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
echo 'CI_PHASE:runtime_probe'
php -r 'if (PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 2) exit(42); echo "CI_RUNTIME_PHP:".PHP_VERSION."\\n";'
node -e 'if (process.versions.node.split(".")[0] !== "22") process.exit(42); console.log("CI_RUNTIME_NODE:" + process.versions.node);'
composer_version=$(HOME=/tmp COMPOSER_HOME=/tmp/pm-composer composer --no-plugins --no-scripts --no-ansi --no-interaction --version)
composer_version=${composer_version#Composer version }
composer_version=${composer_version%% *}
printf '%s\\n' "$composer_version" | grep -Eq '^2[.]7[.][0-9]+$'
printf 'CI_RUNTIME_COMPOSER:%s\\n' "$composer_version"
echo 'CI_PHASE:bootstrap'
php -d memory_limit=512M -d display_errors=0 -d log_errors=0 scripts/c05-bootstrap.php
'''
    if suite in ('Feature', 'JavaScript'):
        prelude += "echo 'CI_PHASE:runtime_probe'\n" + node_gate()
    if suite in ('Unit', 'Feature'):
        prelude += "echo 'CI_PHASE:migration'\nphp -d memory_limit=512M -d display_errors=0 -d log_errors=0 scripts/c04-migration.php\n"
        prelude += "echo 'CI_PHASE:runner_gate'\nphp -d display_errors=0 -d log_errors=0 scripts/c03c-gate.php\necho 'PASS: C05_GATE_BEFORE_PHPUNIT'\n"
    if suite == 'JavaScript':
        return prelude + """echo 'CI_PHASE:scratch_before'
php -d display_errors=0 -d log_errors=0 scripts/ci-empty.php C05D_BEFORE_EMPTY
echo 'PASS: C05D_BEFORE_JS'
echo 'CI_PHASE:javascript'
node tests/js/company-export-download.test.cjs
echo 'CI_PHASE:scratch_after'
php -d display_errors=0 -d log_errors=0 scripts/ci-empty.php C05D_AFTER_EMPTY
echo 'PASS: C05D_AFTER_JS'
"""
    if suite == 'Integration':
        prelude += "echo 'CI_PHASE:scratch_before'\nphp -d display_errors=0 -d log_errors=0 scripts/ci-empty.php C05C_BEFORE_EMPTY\necho 'PASS: C05C_GATE_BEFORE_PHPUNIT'\n"
    return prelude + '''set +e
echo 'CI_PHASE:phpunit'
php -d memory_limit=512M -d display_errors=0 -d log_errors=0 vendor/bin/phpunit --no-configuration --do-not-cache-result --colors=never --fail-on-warning --fail-on-risky --bootstrap scripts/c05-bootstrap.php --log-junit /tmp/junit.xml tests/''' + suite + '''
result=$?
''' + ('''if [ "$result" -eq 0 ]; then
  echo 'CI_PHASE:scratch_after'
  php -d display_errors=0 -d log_errors=0 scripts/ci-empty.php C05C_AFTER_EMPTY
  result=$?
fi
''' if suite == 'Integration' else '') + '''if [ -f /tmp/junit.xml ]; then
  printf '\\nPM_JUNIT:'
  base64 -w 0 /tmp/junit.xml
  printf '\\n'
fi
exit "$result"
'''


# Diagnostics are strictly observational. They never substitute for report() acceptance.
DIAG_MAX_JUNIT = 8 * 1024 * 1024
DIAG_MAX_CASES = 100000
DIAG_MAX_FAILED = 50
DIAG_PROBLEMS = {'failure': 'failures', 'error': 'errors', 'warning': 'warnings',
                 'risky': 'risky', 'skipped': 'skipped'}
DIAG_TYPES = frozenset(('PHPUnit\\Framework\\AssertionFailedError',
                        'PHPUnit\\Framework\\ExpectationFailedException',
                        'PHPUnit\\Framework\\Warning', 'PHPUnit\\Framework\\RiskyTestError',
                        'Error', 'ErrorException', 'TypeError', 'RuntimeException',
                        'InvalidArgumentException', 'PDOException', 'Illuminate\\Database\\QueryException'))


def test_inventory(snapshot):
    # Snapshot is populated from git archive of the verified checkout, not XML paths.
    inventory = {}
    for suite in BASELINES:
        for path in sorted((snapshot / 'tests' / suite).rglob('*.php')):
            rel = path.relative_to(snapshot).as_posix()
            if not re.fullmatch(r'tests/(?:Unit|Feature|Integration)/(?:[A-Za-z0-9_]+/)*[A-Za-z0-9_]+[.]php', rel) or len(rel) > 256:
                continue
            if not path.is_file() or path.is_symlink() or path.stat().st_size > 1024 * 1024:
                continue
            methods = re.findall(r'(?m)^\s*(?:(?:public|protected|private|static|final)\s+)*function\s+([A-Za-z_][A-Za-z0-9_]{0,127})\s*\(', path.read_text(encoding='utf-8', errors='replace'))
            inventory[rel] = frozenset(methods)
    return inventory


def diagnostic_integer(value):
    if not re.fullmatch(r'[0-9]{1,10}', value):
        raise ValueError('invalid diagnostic counter')
    return int(value)


def junit_diagnostics(output, suite, inventory):
    if suite == 'JavaScript':
        return {'junit_status': 'not_applicable'}
    # Do not retain or emit any raw XML, testcase names, paths or messages.
    lines = [line[9:] for line in output.splitlines() if line.startswith('PM_JUNIT:')]
    if not lines:
        return {'junit_status': 'missing'}
    if len(lines) != 1:
        return {'junit_status': 'duplicate'}
    if len(lines[0]) > (DIAG_MAX_JUNIT + 2) // 3 * 4:
        return {'junit_status': 'oversized'}
    try:
        raw = base64.b64decode(lines[0], validate=True)
        if len(raw) > DIAG_MAX_JUNIT:
            return {'junit_status': 'oversized'}
        # PHPunit writes UTF-8 XML; exclude DTD/entity declarations and other encodings.
        decoded = raw.decode('utf-8')
        if '\x00' in decoded or re.search(r'<!\s*(?:DOCTYPE|ENTITY)\b', decoded, re.I):
            return {'junit_status': 'malformed'}
        xml = ET.fromstring(decoded)
        if xml.tag not in ('testsuite', 'testsuites'):
            return {'junit_status': 'malformed'}
        cases = list(xml.iter('testcase'))
        if len(cases) > DIAG_MAX_CASES:
            return {'junit_status': 'oversized'}
        assertions = sum(diagnostic_integer(c.get('assertions', '0')) for c in cases)
        # XML may repeat aggregate counters in parent suites. Do not sum them twice.
        # Observed elements and declared aggregate maxima are reported separately.
        observed = {key: 0 for key in DIAG_PROBLEMS.values()}
        aggregate = dict(observed)
        for element in xml.iter():
            if element.tag in ('testsuite', 'testsuites', 'testcase'):
                for key in aggregate:
                    aggregate[key] = max(aggregate[key], diagnostic_integer(element.get(key, '0')))
            if element.tag in DIAG_PROBLEMS:
                observed[DIAG_PROBLEMS[element.tag]] += 1
        failed = []
        unidentified = 0
        for case in cases:
            problems = [child for child in case if child.tag in DIAG_PROBLEMS]
            if not problems:
                continue
            name = case.get('name', '').split(' with data set ', 1)[0]
            path = case.get('file', '')
            if path.startswith('/work/snapshot/'):
                path = path[len('/work/snapshot/'):]
            # Emit only source-verified static identifiers, never data-provider labels.
            if not path.startswith('tests/' + suite + '/') or name not in inventory.get(path, ()):
                unidentified += 1
                continue
            if len(failed) >= DIAG_MAX_FAILED:
                unidentified += 1
                continue
            kinds = sorted({DIAG_PROBLEMS[e.tag] for e in problems})
            types = sorted({e.get('type') if e.get('type') in DIAG_TYPES else 'other' for e in problems})
            failed.append({'file': path, 'method': name, 'problems': kinds, 'types': types})
        return {'junit_status': 'parsed', 'tests': len(cases), 'assertions': assertions,
                'observed_problem_elements': observed, 'max_declared_problem_counters': aggregate,
                'identified_cases': failed, 'unidentified_or_truncated_cases': unidentified}
    except (ValueError, TypeError, ET.ParseError, OverflowError):
        return {'junit_status': 'malformed'}


def suite_diagnostics(output, suite, inventory):
    # These counts describe observed markers only, not a new PASS verdict.
    markers = ('C05_PHPUNIT_BOOTSTRAP', 'MIGRATION_GATE_EMPTY_SANDBOX',
               'MIGRATE_SECOND_LEDGER_UNCHANGED', 'C04_MIGRATIONS', 'RUNNER_GATE',
               'C05_GATE_BEFORE_PHPUNIT', 'C05C_BEFORE_EMPTY', 'C05C_AFTER_EMPTY',
               'C05C_GATE_BEFORE_PHPUNIT', 'C05C_SETUP', 'C05C_TEARDOWN',
               'C05D_BEFORE_EMPTY', 'C05D_AFTER_EMPTY', 'C05D_BEFORE_JS',
               'C05D_AFTER_JS', 'C05D_RENDERER id', 'C05D_RENDERER en')
    lines = Counter(output.splitlines())
    gates = {marker: lines['PASS: ' + marker] for marker in markers if lines['PASS: ' + marker]}
    versions = {}
    patterns = {'php': r'8\.2\.[0-9]{1,5}', 'node': r'22\.[0-9]{1,5}\.[0-9]{1,5}',
                'composer': r'2\.7\.[0-9]{1,5}'}
    for key, pattern in patterns.items():
        values = re.findall(r'^CI_RUNTIME_' + key.upper() + r':(.*)$', output, re.M)
        if len(values) == 1 and re.fullmatch(pattern, values[0]):
            versions[key] = values[0]
    count = len(list((ROOT / 'database/migrations').glob('*.php')))
    if count and lines['PASS: MIGRATE_FIRST ' + str(count)] == 1:
        gates['MIGRATE_FIRST'] = count
    return {'junit': junit_diagnostics(output, suite, inventory), 'observed_gate_markers': gates,
            'runtime_markers': versions, 'blocked_marker_seen': 'BLOCKED:' in output}


def report(output, code, suite):
    if code != 0 or 'BLOCKED:' in output:
        global BLOCKED
        BLOCKED = True
        stages = re.findall(r'^CI_PHASE:([a-z_]+)$', output, re.M)
        shell_phases = {'snapshot_copy', 'runtime_probe', 'bootstrap', 'migration', 'runner_gate',
                        'scratch_before', 'phpunit', 'javascript', 'scratch_after'}
        if stages and stages[-1] in shell_phases:
            phase(stages[-1])
        raise CommandFailure(code, 'SUITE_EXIT' if code else 'SUITE_BLOCKED')
    if suite == 'JavaScript':
        safety_evidence(output, suite)
        require('Company export download: ID/EN validation, pending, success, HTML redirect and network failure passed.' in output,
                'JS success evidence missing')
        require('PASS: C05D_RENDERER id' in output and 'PASS: C05D_RENDERER en' in output,
                'JS guarded renderer evidence missing')
        return {'suite': suite, 'status': 'passed'}
    matches = re.findall(r'^PM_JUNIT:([A-Za-z0-9+/=]+)$', output, re.M)
    require(len(matches) == 1, 'Missing/duplicate JUnit report')
    xml = ET.fromstring(base64.b64decode(matches[0], validate=True))
    cases = list(xml.iter('testcase'))
    require(cases and not any(e.tag in {'skipped', 'failure', 'error', 'risky', 'warning'} for e in xml.iter()), 'Empty/skipped/failing JUnit suite')
    for element in xml.iter():
        for key in ('failures', 'errors', 'skipped', 'risky', 'warnings'):
            require(int(element.get(key, '0')) == 0, 'Nonzero JUnit problem count')
    counts = [int(c.get('assertions', '0')) for c in cases]
    require(xml.tag in ('testsuite', 'testsuites') and all(n >= 0 for n in counts), 'Invalid JUnit counts')
    tests, assertions = len(cases), sum(counts)
    safety_evidence(output, suite, tests)
    minimum_tests, minimum_assertions = BASELINES[suite]
    require(tests >= minimum_tests and assertions >= minimum_assertions, 'Reviewed baseline reduction rejected')
    if suite in ('Unit', 'Feature'):
        require('PASS: MIGRATE_SECOND_LEDGER_UNCHANGED' in output and 'PASS: C04_MIGRATIONS' in output,
                'Migration evidence missing')
    if suite == 'Integration':
        require(output.count('PASS: C05C_SETUP') == tests and output.count('PASS: C05C_TEARDOWN') == tests,
                'Integration identity/teardown evidence incomplete')
    # Deliberately omit raw test names, messages, SQL, environment and stdout from artifacts.
    summary = {'suite': suite, 'status': 'passed', 'tests': tests, 'assertions': assertions}
    if suite in ('Unit', 'Feature'):
        counts = re.findall(r'^PASS: MIGRATE_FIRST ([1-9][0-9]*)$', output, re.M)
        require(len(counts) == 1, 'Migration count evidence missing')
        summary.update(migrations=int(counts[0]), second_migration_pass='unchanged')
    return summary


def run_suite(mods, suite, image, mysql_image, inventory, diagnostics):
    run = secrets.token_hex(6)
    net = 'pm-ci-' + run
    user, password = 'pm_test_' + secrets.token_hex(6), secrets.token_hex(32)
    database = 'observability_scratch_' + run if suite == 'Integration' else 'partner_management_testing'
    db_env = {'MYSQL_DATABASE': database, 'MYSQL_USER': user, 'MYSQL_PASSWORD': password,
              'MYSQL_ROOT_PASSWORD': secrets.token_hex(32)}
    env = dict(os.environ, **db_env)
    phase('network_create')
    netid = docker('network', 'create', '--internal', '--driver', 'bridge', '--ipv6=false', '--label', LABEL + '=' + run, net)
    network_ok(inspect('network', netid), netid, run, set())
    # Resources remain VM-owned; only an accepted suite's verified database is stopped.
    args = ['create', '--pull', 'never', '--network', netid, '--network-alias', 'mysql_testing', '--cgroupns', 'private',
            '--label', LABEL + '=' + run, '--tmpfs', '/var/lib/mysql:rw,nosuid,nodev,size=1073741824', '--restart', 'no']
    for key in db_env:
        args += ['--env', key]
    phase('database_create')
    dbid = docker(*args, mysql_image, env=env)
    container_ok(inspect('container', dbid), dbid, mysql_image, run, net, netid, 'mysql', 'created')
    network_ok(inspect('network', netid), netid, run, set())
    phase('database_start')
    docker('start', dbid)
    db = inspect('container', dbid)
    container_ok(db, dbid, mysql_image, run, net, netid, 'mysql', 'running')
    network_ok(inspect('network', netid), netid, run, {dbid})
    ip = db['NetworkSettings']['Networks'][net]['IPAddress']
    phase('database_readiness')
    uid = None
    mysql_version = None
    for _ in range(60):
        container_ok(inspect('container', dbid), dbid, mysql_image, run, net, netid, 'mysql', 'running')
        network_ok(inspect('network', netid), netid, run, {dbid})
        p = docker_call('exec', dbid, 'sh', '-c',
                  'MYSQL_PWD="$MYSQL_PASSWORD" mysql --protocol=tcp -h 127.0.0.1 -u "$MYSQL_USER" "$MYSQL_DATABASE" -Nse "SELECT @@server_uuid, VERSION()"',
                 timeout=10, check=False)
        if p.returncode == 0:
            uid, mysql_version = mysql_readiness(p.stdout)
            break
        time.sleep(2)
    require(uid is not None, 'Disposable MySQL readiness timed out')
    diagnostics['mysql_version'] = mysql_version
    values = {'APP_ENV': 'testing', 'APP_DEBUG': 'false', 'APP_KEY': 'base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
              'DB_CONNECTION': 'mysql', 'DB_HOST': 'mysql_testing', 'DB_PORT': '3306', 'DB_DATABASE': database,
              'DB_USERNAME': user, 'DB_PASSWORD': password, 'CACHE_DRIVER': 'array', 'SESSION_DRIVER': 'array',
              'QUEUE_CONNECTION': 'sync', 'MAIL_MAILER': 'array', 'LOG_CHANNEL': 'stderr', 'TELESCOPE_ENABLED': 'false',
              'BCRYPT_ROUNDS': '4', 'PM_TEST_SANDBOX': '1', 'PM_TEST_DB_IP': ip, 'PM_TEST_SERVER_UUID': uid,
              'FILESYSTEM_DRIVER': 'local', 'FILESYSTEM_DISK': 'local'}
    if suite == 'Integration':
        values.update(OBSERVABILITY_MYSQL_DISPOSABLE='1', OBSERVABILITY_MYSQL_DATABASE=database)
    args = ['create', '-i', '--pull', 'never', '--network', netid, '--label', LABEL + '=' + run,
            '--restart', 'no', '--cgroupns', 'private',
            '--read-only', '--user', '65534:65534', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges:true',
            '--tmpfs', '/work/snapshot:rw,exec,nosuid,nodev,size=1610612736,mode=1777',
            '--tmpfs', '/tmp:rw,nosuid,nodev,size=268435456,mode=1777', '--entrypoint', 'sh']
    for key in values:
        args += ['--env', key]
    phase('runner_create')
    job = docker(*args, image, '-c', shell(suite), env=dict(os.environ, **values))
    actual = inspect('container', job)
    container_ok(actual, job, image, run, net, netid, 'runner', 'created')
    container_ok(inspect('container', dbid), dbid, mysql_image, run, net, netid, 'mysql', 'running')
    network_ok(inspect('network', netid), netid, run, {dbid})
    phase('suite_execution')
    result = docker_call('start', '-a', '-i', job, data=overlay(mods, suite, database), timeout=1200, check=False)
    phase('suite_evidence')
    output = (result.stdout + b'\n' + result.stderr).decode(errors='replace')
    # Capture only allowlisted evidence before report() can reject a suite.
    # Diagnostic collection must not override or weaken the original verdict.
    try:
        diagnostics.update(suite_diagnostics(output, suite, inventory))
    except Exception:
        diagnostics['diagnostic_status'] = 'unavailable'
    summary = report(output, result.returncode, suite)
    summary['runtime'] = dict(runtime_versions(output), mysql=mysql_version)
    phase('post_suite_isolation')
    container_ok(inspect('container', job), job, image, run, net, netid, 'runner', 'exited')
    container_ok(inspect('container', dbid), dbid, mysql_image, run, net, netid, 'mysql', 'running')
    network_ok(inspect('network', netid), netid, run, {dbid})
    # Stop only this verified database after successful acceptance. Never clean up on failure.
    phase('database_stop')
    docker('stop', '--time', '30', dbid)
    container_ok(inspect('container', dbid), dbid, mysql_image, run, net, netid, 'mysql', 'exited')
    network_ok(inspect('network', netid), netid, run, set())
    return summary


def main():
    global ENGINE, BLOCKED
    started = time.monotonic()
    hosted_gate(os.environ)  # Local rejection precedes all writes and Docker operations.
    phase('checkout')
    require(not call(['git', 'status', '--porcelain', '--untracked-files=all']).stdout, 'Hosted checkout must be clean')
    reports = ROOT / 'ci-reports'
    reports.mkdir(mode=0o700, exist_ok=False)
    evidence = {'status': 'incomplete', 'baseline_evidence': {'tests': 450, 'assertions': 8780}, 'suites': []}
    path = reports / 'summary.json'
    write_evidence(path, evidence)
    try:
        commit = call(['git', 'rev-parse', 'HEAD']).stdout.decode().strip()
        require(re.fullmatch(r'[a-f0-9]{40}', commit) is not None and commit == os.environ.get('GITHUB_SHA'), 'Hosted checkout identity mismatch')
        evidence['commit'] = commit
        require(platform.machine() == 'x86_64', 'Unsupported hosted architecture')
        phase('engine_preflight')
        ENGINE = engine_identity()
        require(not docker('ps', '-aq') and not docker('volume', 'ls', '-q'), 'Hosted engine is not empty')
        phase('legacy_manifest')
        mods = modules()
        with tempfile.TemporaryDirectory(prefix='pm-ci-') as folder:
            phase('snapshot')
            prepare(Path(folder), mods)
            inventory = test_inventory(Path(folder))
            evidence['lockfiles'] = {name: hashlib.sha256((Path(folder) / name).read_bytes()).hexdigest()
                                     for name in ('composer.lock', 'package-lock.json')}
            phase('image_resolution')
            images = {}
            evidence['base_images'] = images
            for key in IMAGE_TAGS:
                images[key] = resolve_image(key)
                write_evidence(path, evidence)
            phase('image_build')
            args = ['build', '--platform', PLATFORM, '--tag', 'pm-ci:run']
            for key in ('node', 'composer', 'php'):
                args += ['--build-arg', key.upper() + '_IMAGE=' + images[key]['reference']]
            docker(*args, folder, timeout=900)
        image = image_id(inspect('image', 'pm-ci:run'))
        mysql_image = images['mysql']['id']
        evidence['images'] = {'runner': image, 'mysql': mysql_image}
        write_evidence(path, evidence)
        for suite in SUITES:
            suite_started = time.monotonic()
            diagnostics = {}
            try:
                result = run_suite(mods, suite, image, mysql_image, inventory, diagnostics)
                phase('suite_evidence')
                require(not evidence['suites'] or result['runtime'] == evidence['suites'][0]['runtime'], 'Runtime version drift')
                result['runtime_seconds'] = round(time.monotonic() - suite_started, 3)
                evidence['suites'].append(result)
            except Exception as error:
                BLOCKED = True
                evidence['suites'].append(dict(failure_evidence(error, suite_started), suite=suite, status='failed',
                                               diagnostics=diagnostics))
                raise
            finally:
                write_evidence(path, evidence)
        evidence['status'] = 'passed'
        print('PASS: hosted CI suites completed')
    except Exception as error:
        BLOCKED = True
        evidence['status'] = 'failed'
        evidence['failure'] = failure_evidence(error, started)
        raise
    finally:
        evidence['runtime_seconds'] = round(time.monotonic() - started, 3)
        write_evidence(path, evidence)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        # Never print external command exceptions, credentials, SQL, or application diagnostics.
        diagnostic = failure_evidence(error, time.monotonic())
        print('BLOCKED: CI execution incomplete [' + diagnostic['phase'] + '/' + diagnostic['reason_code'] + ']', file=sys.stderr)
        sys.exit(1)
