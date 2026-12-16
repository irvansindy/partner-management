#!/usr/bin/env python3
"""C-03a: verify and install a standalone pre-bootstrap testing guard.
No Laravel bootstrap, PHPUnit, migration, seeder, container mutation or DB writes.
"""
import argparse
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import subprocess
import sys
import uuid

BOOT_SHA = '42672fdceebc040d7be09374c68004c5d20c530cbee0a925aeedc69c97e2c5fe'
PROJECT = 'partner-management-testing'
NETWORK = PROJECT + '_internal'
DEST = Path('scripts/testing-safety-guard.php')
GUARD = r'''<?php
// Standalone pre-bootstrap guard. No Laravel dependency or application side effects.
// The host verifier must supply the sandbox marker, inspected DB IP and server UUID.
function pmTestingRequire(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function pmTestingEnv(string $key): string
{
    $raw = getenv($key);
    $value = $raw === false ? '' : $raw;
    foreach ([$_ENV, $_SERVER] as $bag) {
        pmTestingRequire(!array_key_exists($key, $bag) || $bag[$key] === $value, 'ENV_MISMATCH');
    }
    return $value;
}

function pmTestingGuard(): array
{
    $required = [
        'PM_TEST_SANDBOX' => '1',
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
        'DB_CONNECTION' => 'mysql', 'DB_HOST' => 'mysql_testing',
        'DB_PORT' => '3306', 'DB_DATABASE' => 'partner_management_testing',
        'CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'TELESCOPE_ENABLED' => 'false',
    ];
    foreach ($required as $key => $value) {
        pmTestingRequire(pmTestingEnv($key) === $value, 'ENV_' . $key);
    }
    foreach (['DB_URL', 'DATABASE_URL', 'MYSQL_ROOT_PASSWORD', 'DB_SOCKET',
              'APP_CONFIG_CACHE', 'APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE',
              'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE', 'APP_STORAGE_PATH'] as $key) {
        pmTestingRequire(pmTestingEnv($key) === '', 'ENV_' . $key);
    }
    $user = pmTestingEnv('DB_USERNAME');
    $password = pmTestingEnv('DB_PASSWORD');
    $ip = pmTestingEnv('PM_TEST_DB_IP');
    $uuid = pmTestingEnv('PM_TEST_SERVER_UUID');
    pmTestingRequire(preg_match('/^pm_test_[a-f0-9]{12}$/D', $user) === 1, 'ENV_DB_USERNAME');
    pmTestingRequire(preg_match('/^[a-f0-9]{64}$/D', $password) === 1, 'ENV_DB_PASSWORD');
    pmTestingRequire(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, 'ENV_PM_TEST_DB_IP');
    pmTestingRequire(preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $uuid) === 1, 'ENV_PM_TEST_SERVER_UUID');
    // All environment rejection checks above run before opening a connection.
    $routes = @file('/proc/net/route', FILE_IGNORE_NEW_LINES);
    pmTestingRequire(is_array($routes) && count($routes) > 1, 'NETWORK_ROUTES');
    foreach (array_slice($routes, 1) as $line) {
        $fields = preg_split('/\s+/', trim($line));
        pmTestingRequire(($fields[1] ?? '') !== '00000000', 'NETWORK_DEFAULT_ROUTE');
    }
    pmTestingRequire(gethostbyname('mysql_testing') === $ip, 'NETWORK_DNS');
    try {
        // Connect to the exact IP independently inspected by the host verifier.
        $pdo = new PDO('mysql:host=' . $ip . ';port=3306;dbname=partner_management_testing', $user, $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3, PDO::ATTR_EMULATE_PREPARES => false]);
        $row = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid')->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        throw new RuntimeException('DATABASE_PROBE'); // Never expose credentials or DSN.
    }
    pmTestingRequire(is_array($row) && $row['db'] === 'partner_management_testing'
        && explode('@', $row['account'], 2)[0] === $user && $row['uuid'] === $uuid, 'DATABASE_IDENTITY');
    return $row;
}
'''
ENTRY = r'''
try {
    pmTestingGuard();
    echo "PASS: GUARD_ALLOWED\n";
    exit(0);
} catch (Throwable $e) {
    $reason = $e->getMessage();
    if (!preg_match('/^[A-Z][A-Z0-9_]{1,63}$/D', $reason)) $reason = 'INTERNAL';
    echo 'BLOCKED: ' . $reason . "\n";
    exit(42);
}
'''
# No invalid case below can reach PDO except the deliberate wrong server UUID case.
NEGATIVE = [
    ('marker missing', 'PM_TEST_SANDBOX', '', 'ENV_PM_TEST_SANDBOX'),
    ('production environment', 'APP_ENV', 'production', 'ENV_APP_ENV'),
    ('wrong driver', 'DB_CONNECTION', 'sqlite', 'ENV_DB_CONNECTION'),
    ('development host', 'DB_HOST', 'shared_mysql', 'ENV_DB_HOST'),
    ('wrong port', 'DB_PORT', '3307', 'ENV_DB_PORT'),
    ('development database', 'DB_DATABASE', 'partner_management', 'ENV_DB_DATABASE'),
    ('root account', 'DB_USERNAME', 'root', 'ENV_DB_USERNAME'),
    ('missing password', 'DB_PASSWORD', '', 'ENV_DB_PASSWORD'),
    ('database URL override', 'DATABASE_URL', 'mysql://invalid.invalid/db', 'ENV_DATABASE_URL'),
    ('DB URL override', 'DB_URL', 'mysql://invalid.invalid/db', 'ENV_DB_URL'),
    ('socket override', 'DB_SOCKET', '/var/run/mysqld/mysqld.sock', 'ENV_DB_SOCKET'),
    ('config cache override', 'APP_CONFIG_CACHE', '/tmp/config.php', 'ENV_APP_CONFIG_CACHE'),
    ('external mail driver', 'MAIL_MAILER', 'smtp', 'ENV_MAIL_MAILER'),
    ('external queue driver', 'QUEUE_CONNECTION', 'redis', 'ENV_QUEUE_CONNECTION'),
    ('external cache driver', 'CACHE_DRIVER', 'redis', 'ENV_CACHE_DRIVER'),
    ('storage path override', 'APP_STORAGE_PATH', '/tmp/other', 'ENV_APP_STORAGE_PATH'),
]

class Stop(Exception): pass

def need(ok, msg):
    if not ok: raise Stop(msg)

def run(args, *, data=None, timeout=45, expected=0):
    try:
        p = subprocess.run(args, input=data, text=True, capture_output=True, timeout=timeout)
    except (OSError, subprocess.TimeoutExpired):
        raise Stop('Command unavailable or timed out; raw output withheld') from None
    need(p.returncode == expected, f'Unexpected command exit: {p.returncode}, expected {expected}; raw output withheld')
    return p.stdout.strip()

def d(*args, **kwargs): return run(['docker', *args], **kwargs)
def inspect(kind, name): return json.loads(d(kind, 'inspect', name))[0]

def verify_bootstrap(path):
    need(path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest() == BOOT_SHA, 'C-02 bootstrap file missing or checksum differs')
    output = run([sys.executable, str(path), '--verify'], timeout=180)
    need('PASS: C-02 isolated sandbox verified.' in output, 'C-02 verification did not complete')
    print('[PASS] C-02 verified again (network, mounts, images, credentials, protected development containers)')

def result_ok(output, expected):
    return output == expected

def self_test():
    assert len({x[0] for x in NEGATIVE}) == len(NEGATIVE)
    assert all(x[3].startswith('ENV_') for x in NEGATIVE)
    assert result_ok('PASS: GUARD_ALLOWED', 'PASS: GUARD_ALLOWED')
    assert not result_ok('BLOCKED: ENV_DB_HOST', 'PASS: GUARD_ALLOWED')
    assert not result_ok('PASS: GUARD_ALLOWED\nextra', 'PASS: GUARD_ALLOWED')
    print('PASS: 5 harness checks (no Docker/SQL; live guard checks are separate)')

def main():
    p = argparse.ArgumentParser(description=__doc__)
    g = p.add_mutually_exclusive_group()
    g.add_argument('--apply', action='store_true'); g.add_argument('--verify', action='store_true'); g.add_argument('--self-test', action='store_true')
    p.add_argument('--bootstrap', type=Path)
    a = p.parse_args()
    if a.self_test: self_test(); return
    os.umask(0o077)
    need(os.uname().nodename == 'Sindy' and Path.home().name == 'irvansindy', 'Wrong host/user')
    root = Path.home()/'projects/partner-management'
    need(Path.cwd().resolve() == root.resolve(), 'Run from ~/projects/partner-management')
    need(run(['git','rev-parse','--short=7','HEAD']) == '6298b0d', 'Unexpected Git commit')
    need(run(['git','branch','--show-current']) == 'fix/docker-compose-local-development', 'Unexpected Git branch')
    boot = (a.bootstrap or Path(__file__).resolve().with_name('partner-testing-bootstrap.py')).resolve()
    dest = root/DEST
    need(not dest.is_symlink() and not dest.parent.is_symlink(), 'Unsafe guard file/directory symlink')
    if a.verify:
        need(dest.is_file() and dest.read_text() == GUARD, 'Installed guard differs or is missing')
    else:
        need(not dest.exists(), 'Guard already exists; use --verify, do not overwrite')
    verify_bootstrap(boot)
    containers = {}
    for cid in d('ps','-aq','--no-trunc','--filter',f'label=com.docker.compose.project={PROJECT}').splitlines():
        c = inspect('container',cid)
        svc = c['Config']['Labels'].get('com.docker.compose.service')
        need(svc in ('mysql_testing','test_runner') and svc not in containers, 'Unexpected testing container')
        containers[svc] = c
    need(set(containers) == {'mysql_testing','test_runner'}, 'Testing containers missing')
    db, runner = containers['mysql_testing'], containers['test_runner']
    dbip = str(ipaddress.IPv4Address(db['NetworkSettings']['Networks'][NETWORK]['IPAddress']))
    # Read the UUID independently from the dedicated DB via its local socket.
    server_uuid = d('exec',db['Id'],'sh','-c','MYSQL_PWD="$MYSQL_PASSWORD" mysql --protocol=socket -u "$MYSQL_USER" "$MYSQL_DATABASE" -Nse "SELECT @@server_uuid"')
    need(str(uuid.UUID(server_uuid)) == server_uuid, 'Invalid sandbox UUID')
    env = {'PM_TEST_SANDBOX':'1','PM_TEST_DB_IP':dbip,'PM_TEST_SERVER_UUID':server_uuid}
    code = GUARD + ENTRY
    def probe(overrides, rc, marker):
        opts = []
        for k,v in (env | overrides).items(): opts.extend(['--env',f'{k}={v}'])
        out = d('exec','-i',*opts,runner['Id'],'php',data=code,expected=rc,timeout=25)
        need(result_ok(out,marker),'Unexpected guard result; raw output withheld')
    probe({},0,'PASS: GUARD_ALLOWED')
    print('[PASS] Valid environment and PDO identity accepted')
    for label,k,v,reason in NEGATIVE:
        probe({k:v},42,'BLOCKED: '+reason)
        print('[PASS] Rejected:',label,'(exit 42)')
    wrong_uuid = ('1' if server_uuid[0]=='0' else '0') + server_uuid[1:]
    probe({'PM_TEST_SERVER_UUID':wrong_uuid},42,'BLOCKED: DATABASE_IDENTITY')
    print('[PASS] Rejected: wrong database server UUID (exit 42; read-only sandbox SELECT)')
    verify_bootstrap(boot)
    print('PASS: 18/18 live guard cases (1 valid, 17 rejected)')
    if a.apply:
        dest.parent.mkdir(parents=True,exist_ok=True)
        with dest.open('x') as f: f.write(GUARD)
        print('Installed:',DEST)
    elif a.verify:
        print('Installed guard source matches verified probe.')
    else:
        print('PREVIEW ONLY: no repository files modified.')
    print('C-03a complete for raw environment and PDO identity only.')
    print('Laravel effective configuration, storage isolation, PHPUnit bootstrap and migration remain BLOCKED.')

if __name__ == '__main__':
    try: main()
    except (Stop,OSError,ValueError,KeyError,TypeError,IndexError) as e:
        print('STOP:', str(e) if isinstance(e,Stop) else type(e).__name__, file=sys.stderr)
        sys.exit(2)
