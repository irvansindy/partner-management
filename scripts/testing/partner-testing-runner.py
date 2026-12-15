#!/usr/bin/env python3
"""C-03c ThinkPad pilot: gated PHPUnit safety canary, NOT the business test suite."""
import argparse
import hashlib
import io
import ipaddress
import json
import os
from pathlib import Path
import re
import runpy
import subprocess
import sys
import tarfile
import tempfile
import uuid

HASHES = {
 'partner-testing-bootstrap.py':'42672fdceebc040d7be09374c68004c5d20c530cbee0a925aeedc69c97e2c5fe',
 'partner-testing-guard.py':'503fefc010d64ba8e702295cc47d20f0b524009ef7b4b4b344619f4ba8201163',
 'partner-testing-laravel-guard.py':'c72d04b8c55df3489c931c3ba1a184d08d94d2bf09539583edb318f8687695f2',
}
PROJECT='partner-management-testing'
NETWORK=PROJECT+'_internal'
ROOT='/work/snapshot'
DEFAULT_TOOLS='/mnt/c/Users/ThinkPad/Downloads'
ENTRY=r'''<?php
// Gate runs both before launching PHPUnit and again as its bootstrap.
try {
    $root = '/work/snapshot';
    require_once $root.'/scripts/testing-safety-guard.php';
    require_once $root.'/scripts/testing-laravel-guard.php';
    $raw = pmTestingGuard();
    pmTestingRequire(!file_exists($root.'/.env') && !file_exists($root.'/.env.testing'), 'SNAPSHOT_ENV');
    pmTestingRequire(!file_exists($root.'/bootstrap/cache/config.php'), 'SNAPSHOT_CACHE');
    require_once $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $checked = false;
    $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        function ($application) use ($root, &$checked) {
            pmTestingLaravelConfig($application, $root);
            $checked = true;
        });
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    pmTestingRequire($checked, 'BOOTSTRAP_CALLBACK_MISSING');
    pmTestingLaravelConfig($app, $root);
    $conn = $app->make('db')->connection('mysql');
    pmTestingMysqlConfig($conn->getConfig());
    $row = (array)$conn->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid');
    pmTestingRequire($row['db'] === $raw['db'] && $row['account'] === $raw['account'] && $row['uuid'] === $raw['uuid'], 'LARAVEL_DB_IDENTITY');
    $GLOBALS['pm_canary_app'] = $app;
    $GLOBALS['pm_canary_identity'] = $raw;
    echo "PASS: RUNNER_GATE\n";
} catch (Throwable $e) {
    $reason = $e->getMessage();
    if (!preg_match('/^[A-Z][A-Z0-9_]{1,95}$/D', $reason)) $reason = 'BOOTSTRAP_EXCEPTION';
    echo 'BLOCKED: '.$reason."\n";
    exit(42);
}
'''
CANARY=r'''<?php
final class TestingSafetyCanaryTest extends \PHPUnit\Framework\TestCase
{
    public function testEffectiveConfiguration(): void
    {
        $app = $GLOBALS['pm_canary_app'];
        pmTestingLaravelConfig($app, '/work/snapshot');
        $this->assertTrue($app->environment('testing'));
        $this->assertSame('array', $app['config']->get('mail.default'));
        $this->assertSame('sync', $app['config']->get('queue.default'));
        $this->assertSame('array', $app['config']->get('cache.default'));
    }
    public function testDatabaseIdentity(): void
    {
        $app = $GLOBALS['pm_canary_app'];
        $conn = $app->make('db')->connection('mysql');
        pmTestingMysqlConfig($conn->getConfig());
        $row = (array)$conn->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid');
        $raw = $GLOBALS['pm_canary_identity'];
        $this->assertTrue($row['db'] === $raw['db'] && $row['account'] === $raw['account'] && $row['uuid'] === $raw['uuid']);
    }
    public function testStorageCanary(): void
    {
        $app = $GLOBALS['pm_canary_app'];
        pmTestingLaravelConfig($app, '/work/snapshot');
        $disk = $app->make('filesystem')->disk('local');
        $name = 'pm-safety-canary-'.bin2hex(random_bytes(12)).'.txt';
        $token = bin2hex(random_bytes(16));
        try {
            $this->assertTrue($disk->put($name, $token));
            $path = realpath($disk->path($name));
            $this->assertTrue(is_string($path) && str_starts_with($path, '/work/snapshot/storage/'));
            $this->assertSame($token, $disk->get($name));
        } finally {
            $disk->delete($name);
        }
        $this->assertFalse($disk->exists($name));
    }
}
'''
SHELL=r'''set -eu
umask 077
mkdir /work/snapshot
cd /work/snapshot
tar -xf -
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
[ -f vendor/bin/phpunit ] || { echo 'BLOCKED: PHPUNIT_DEPENDENCY_MISSING'; exit 42; }
# Explicit return is essential: shell errexit is disabled in conditional contexts.
gate() {
    php -d display_errors=0 -d log_errors=0 scripts/c03c-gate.php || return "$?"
    echo 'PASS: GATE_BEFORE_LAUNCH'
}
launch() {
    gate || return "$?"
    echo 'PASS: PHPUNIT_LAUNCH'
    php -d display_errors=0 -d log_errors=0 vendor/bin/phpunit --no-configuration --do-not-cache-result --colors=never --bootstrap scripts/c03c-gate.php scripts/TestingSafetyCanaryTest.php || return "$?"
}
reject() {
    key="$1"; val="$2"; reason="$3"
    rc=0
    (export "$key=$val"; launch) > /tmp/c03c-negative.log 2>&1 || rc=$?
    [ "$rc" = 42 ] || { echo 'BLOCKED: NEGATIVE_EXIT'; exit 42; }
    grep -Fxq "BLOCKED: $reason" /tmp/c03c-negative.log || { echo 'BLOCKED: NEGATIVE_REASON'; exit 42; }
    if grep -Eq 'PHPUNIT_LAUNCH|GATE_BEFORE_LAUNCH' /tmp/c03c-negative.log; then echo 'BLOCKED: NEGATIVE_LAUNCHED'; exit 42; fi
    echo "PASS: REJECTED_$reason"
}
reject PM_TEST_SANDBOX '' ENV_PM_TEST_SANDBOX
reject APP_ENV production ENV_APP_ENV
reject DB_HOST shared_mysql ENV_DB_HOST
reject DB_DATABASE partner_management ENV_DB_DATABASE
reject MAIL_MAILER smtp ENV_MAIL_MAILER
reject APP_CONFIG_CACHE /tmp/config.php ENV_APP_CONFIG_CACHE
# Deliberately create a harmless cache file only in disposable tmpfs.
printf '%s\n' '<?php return [];' > bootstrap/cache/config.php
rc=0
launch > /tmp/c03c-negative.log 2>&1 || rc=$?
rm bootstrap/cache/config.php
[ "$rc" = 42 ] && grep -Fxq 'BLOCKED: SNAPSHOT_CACHE' /tmp/c03c-negative.log || { echo 'BLOCKED: CACHE_NEGATIVE'; exit 42; }
if grep -Eq 'PHPUNIT_LAUNCH|GATE_BEFORE_LAUNCH' /tmp/c03c-negative.log; then echo 'BLOCKED: NEGATIVE_LAUNCHED'; exit 42; fi
echo 'PASS: REJECTED_SNAPSHOT_CACHE'
if [ "$1" = preflight ]; then
    gate
    echo 'PASS: C03C_PREFLIGHT'
else
    launch
    echo 'PASS: C03C_CANARY'
fi
'''
EXPECTED={'PASS: REJECTED_'+x for x in ('ENV_PM_TEST_SANDBOX','ENV_APP_ENV','ENV_DB_HOST','ENV_DB_DATABASE','ENV_MAIL_MAILER','ENV_APP_CONFIG_CACHE','SNAPSHOT_CACHE')}
WRAPPERS={
 'test.sh':'#!/usr/bin/env bash\nset -euo pipefail\ncd "$(dirname "${BASH_SOURCE[0]}")/.."\nexec python3 scripts/testing-runner.py --verify\n',
 'test-preflight.sh':'#!/usr/bin/env bash\nset -euo pipefail\ncd "$(dirname "${BASH_SOURCE[0]}")/.."\nexec python3 scripts/testing-runner.py --preflight\n',
}
class Stop(Exception): pass
def need(ok,msg):
    if not ok: raise Stop(msg)
def call(args, timeout=60):
    p=subprocess.run(args,capture_output=True,timeout=timeout)
    need(p.returncode==0,f'{args[0]} exited {p.returncode}; raw output withheld')
    return p.stdout
def d(*args):return call(['docker','--context','default',*args]).decode().strip()
def inspect(kind,name):return json.loads(d(kind,'inspect',name))[0]
def checked(path,sha):
    need(path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest()==sha,f'Missing/changed verified dependency: {path.name}')
    return path

def append_canary(f):
    f.seek(0)
    with tarfile.open(fileobj=f,mode='a') as tar:
        names=set(tar.getnames())
        for name,body in [('scripts/c03c-gate.php',ENTRY),('scripts/TestingSafetyCanaryTest.php',CANARY)]:
            need(name not in names,'Duplicate snapshot entry')
            data=body.encode(); item=tarfile.TarInfo(name);item.size=len(data);item.mode=0o644
            tar.addfile(item,io.BytesIO(data))
    f.seek(0)

def check_result(out,rc,preflight):
    lines=out.splitlines()
    expected=EXPECTED|{'PASS: RUNNER_GATE','PASS: GATE_BEFORE_LAUNCH','PASS: C03C_PREFLIGHT' if preflight else 'PASS: C03C_CANARY'}
    need(rc==0 and expected.issubset(lines),'Gate/canary incomplete; raw output withheld')
    if preflight:
        need('PASS: PHPUNIT_LAUNCH' not in lines,'Preflight unexpectedly launched PHPUnit')
    else:
        need(lines.count('PASS: PHPUNIT_LAUNCH')==1 and lines.count('PASS: RUNNER_GATE')==2,'Unexpected launch/bootstrap count')
        need(any(re.fullmatch(r'OK \(3 tests?, \d+ assertions?\)',x.strip()) for x in lines),'Expected exactly three successful PHPUnit canaries')
    need(not any(x.startswith('BLOCKED:') for x in lines),'Unexpected blocked result')

def self_test():
    # Archive append and result classifier; no Docker or SQL.
    with tempfile.TemporaryFile() as f:
        with tarfile.open(fileobj=f,mode='w') as t:
            a=tarfile.TarInfo('app/Example.php');a.size=1;t.addfile(a,io.BytesIO(b'x'))
        append_canary(f)
        with tarfile.open(fileobj=f,mode='r') as t:
            need(set(t.getnames())=={'app/Example.php','scripts/c03c-gate.php','scripts/TestingSafetyCanaryTest.php'},'Archive mismatch')
    base='\n'.join(sorted(EXPECTED))+'\nPASS: RUNNER_GATE\nPASS: GATE_BEFORE_LAUNCH\n'
    good=base+'PASS: PHPUNIT_LAUNCH\nPASS: RUNNER_GATE\nOK (3 tests, 9 assertions)\nPASS: C03C_CANARY\n'
    check_result(good,0,False);check_result(base+'PASS: C03C_PREFLIGHT\n',0,True)
    for output,rc,pre in [(good,1,False),(good.replace('PASS: PHPUNIT_LAUNCH',''),0,False),(good.replace('3 tests','4 tests'),0,False),(good.replace('PASS: REJECTED_ENV_DB_HOST',''),0,False),(good,0,True),(good+'BLOCKED: X\n',0,False)]:
        try:check_result(output,rc,pre)
        except Stop:continue
        raise AssertionError('Unsafe result accepted')
    print('PASS: 9 local harness checks (no Docker/SQL/PHPUnit)')

def main():
    p=argparse.ArgumentParser(description=__doc__);g=p.add_mutually_exclusive_group()
    for opt in ('self-test','apply','verify','preflight'):g.add_argument('--'+opt,action='store_true')
    p.add_argument('--tools-dir',type=Path,default=Path(DEFAULT_TOOLS))
    a=p.parse_args()
    if a.self_test:self_test();return
    os.umask(0o077)
    root=Path.home()/'projects/partner-management'
    need(os.uname().nodename=='Sindy' and Path.home().name=='irvansindy' and Path.cwd().resolve()==root.resolve(),'Run on ThinkPad from project root')
    need(call(['git','rev-parse','--short=7','HEAD']).decode().strip()=='6298b0d','Unexpected commit')
    need(call(['git','branch','--show-current']).decode().strip()=='fix/docker-compose-local-development','Unexpected branch')
    need(not call(['git','diff','HEAD','--name-only']).strip(),'Tracked modifications require review')
    tools=a.tools_dir.resolve()
    paths={k:checked(tools/k,v) for k,v in HASHES.items()}
    boot=paths['partner-testing-bootstrap.py']
    raw=runpy.run_path(str(paths['partner-testing-guard.py']))['GUARD']
    lar=runpy.run_path(str(paths['partner-testing-laravel-guard.py']))
    scripts=root/'scripts';need(scripts.is_dir() and not scripts.is_symlink(),'Unsafe scripts path')
    for name,source in [('testing-safety-guard.php',raw),('testing-laravel-guard.php',lar['PHP'])]:
        dest=scripts/name;need(dest.is_file() and not dest.is_symlink() and dest.read_text()==source,'Installed guard mismatch: '+name)
    install={'testing-runner.py':Path(__file__).read_bytes(),**{k:v.encode() for k,v in WRAPPERS.items()}}
    for name,data in install.items():
        dest=scripts/name
        need(not dest.is_symlink(),'Unsafe runner path')
        if a.verify or a.preflight:need(dest.is_file() and dest.read_bytes()==data,'Installed runner differs: '+name)
        else:need(not dest.exists(),'Runner file exists; use --verify')
    lar['verify_boot'](boot)
    found={}
    for cid in d('ps','-aq','--no-trunc','--filter',f'label=com.docker.compose.project={PROJECT}').splitlines():
        c=inspect('container',cid);svc=c['Config']['Labels'].get('com.docker.compose.service')
        need(svc in ('mysql_testing','test_runner') and svc not in found,'Unexpected sandbox service');found[svc]=c
    need(set(found)=={'mysql_testing','test_runner'},'Sandbox services missing')
    db,runner=found['mysql_testing'],found['test_runner']
    ip=str(ipaddress.IPv4Address(db['NetworkSettings']['Networks'][NETWORK]['IPAddress']))
    uid=d('exec',db['Id'],'sh','-c','MYSQL_PWD="$MYSQL_PASSWORD" mysql --protocol=socket -u "$MYSQL_USER" "$MYSQL_DATABASE" -Nse "SELECT @@server_uuid"')
    need(str(uuid.UUID(uid))==uid,'Invalid testing DB UUID')
    rawenv=dict(x.split('=',1) for x in runner['Config']['Env'] if '=' in x)
    keys=('APP_ENV','APP_KEY','APP_DEBUG','DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','CACHE_DRIVER','SESSION_DRIVER','QUEUE_CONNECTION','MAIL_MAILER','LOG_CHANNEL','TELESCOPE_ENABLED')
    envs={k:rawenv[k] for k in keys};envs.update(PM_TEST_SANDBOX='1',PM_TEST_DB_IP=ip,PM_TEST_SERVER_UUID=uid,FILESYSTEM_DRIVER='local',FILESYSTEM_DISK='local')
    env=os.environ.copy();env.update(envs)
    name='pm-c03c-canary-'+uuid.uuid4().hex[:12]
    cmd=['docker','--context','default','run','--rm','-i','--pull','never','--name',name,'--network',NETWORK,'--read-only','--user','82:82','--cap-drop','ALL','--security-opt','no-new-privileges:true','--tmpfs','/work:rw,nosuid,nodev,size=805306368,mode=1777','--tmpfs','/tmp:rw,nosuid,nodev,size=67108864,mode=1777','--entrypoint','sh']
    for k in envs:cmd+=['--env',k]
    cmd += [runner['Image'],'-c',SHELL,'c03c','preflight' if a.preflight else 'canary']
    with tempfile.TemporaryFile() as f:
        lar['snapshot'](root,f,raw);append_canary(f)
        lar['verify_boot'](boot)
        need(inspect('container',db['Id'])['NetworkSettings']['Networks'][NETWORK]['IPAddress']==ip,'Testing DB IP changed')
        print('Running disposable runner:',name,flush=True)
        result=subprocess.run(cmd,stdin=f,env=env,capture_output=True,timeout=300)
    out=result.stdout.decode(errors='replace')
    for line in out.splitlines():
        if line in EXPECTED or line in ('PASS: RUNNER_GATE','PASS: GATE_BEFORE_LAUNCH','PASS: PHPUNIT_LAUNCH','PASS: C03C_CANARY','PASS: C03C_PREFLIGHT') or re.fullmatch(r'OK \(3 tests?, \d+ assertions?\)',line.strip()) or re.fullmatch(r'BLOCKED: [A-Z][A-Z0-9_]{1,95}',line):print(line)
    lar['verify_boot'](boot)
    check_result(out,result.returncode,a.preflight)
    print('PASS: 7/7 negative cases blocked before PHPUnit launch')
    if a.preflight: print('PASS: C-03c preflight; PHPUnit not executed')
    else: print('PASS: C-03c PHPUnit safety canary (3 tests)')
    if a.apply:
        created=[]
        try:
            for n,data in install.items():
                dest=scripts/n
                with dest.open('xb') as f:
                    created.append(dest);f.write(data)
                dest.chmod(0o700 if n.endswith('.sh') else 0o600)
        except BaseException:
            for dest in created:dest.unlink(missing_ok=True)
            raise
        print('Installed: scripts/testing-runner.py, scripts/test.sh, scripts/test-preflight.sh')
    elif not a.verify and not a.preflight:print('PREVIEW: no repository files modified')
    else:print('Installed runner source verified')
    print('Business PHPUnit suite and migrations remain BLOCKED pending C-04 review.')

if __name__=='__main__':
    try:main()
    except (Stop,OSError,ValueError,KeyError,TypeError,subprocess.TimeoutExpired,tarfile.TarError) as e:
        print('STOP:',str(e) if isinstance(e,Stop) else type(e).__name__,file=sys.stderr)
        print('Do not retry blindly; no development objects removed.',file=sys.stderr);sys.exit(2)
