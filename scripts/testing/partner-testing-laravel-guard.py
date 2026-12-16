#!/usr/bin/env python3
"""C-03b: probe Laravel config in a disposable source snapshot. No migration/PHPUnit."""
import argparse
import hashlib
import io
import ipaddress
import json
import os
from pathlib import Path
import re
import runpy
import stat
import subprocess
import sys
import tarfile
import tempfile
import uuid

BOOT_SHA = '42672fdceebc040d7be09374c68004c5d20c530cbee0a925aeedc69c97e2c5fe'
GUARD_SHA = '503fefc010d64ba8e702295cc47d20f0b524009ef7b4b4b344619f4ba8201163'
PROJECT = 'partner-management-testing'
NETWORK = PROJECT + '_internal'
DEST = Path('scripts/testing-laravel-guard.php')
ROOT = '/work/snapshot'
MAX_BYTES = 512 * 1024**2
PHP = r'''<?php
// Requires testing-safety-guard.php. Intended for the isolated runner only.
function pmTestingMysqlConfig(array $connection): void
{
    foreach (['driver'=>'mysql', 'host'=>'mysql_testing', 'port'=>'3306',
        'database'=>'partner_management_testing', 'username'=>pmTestingEnv('DB_USERNAME'),
        'password'=>pmTestingEnv('DB_PASSWORD')] as $key=>$expected) {
        $actual = $connection[$key] ?? null;
        pmTestingRequire((is_string($actual) || is_int($actual)) && (string)$actual === $expected,
            'CONFIG_DB_' . strtoupper($key));
    }
    foreach (['url','unix_socket','read','write','options'] as $key) {
        pmTestingRequire(empty($connection[$key]), 'CONFIG_DB_' . strtoupper($key));
    }
}
function pmTestingLaravelConfig($app, string $root): void
{
    $config = $app->make('config');
    pmTestingRequire($app->environment('testing') && $config->get('app.env') === 'testing', 'CONFIG_APP_ENV');
    pmTestingRequire($config->get('app.debug') === false, 'CONFIG_APP_DEBUG');
    pmTestingRequire($config->get('database.default') === 'mysql', 'CONFIG_DB_DEFAULT');
    $mysql = $config->get('database.connections.mysql');
    pmTestingRequire(is_array($mysql), 'CONFIG_DB_MISSING');
    pmTestingMysqlConfig($mysql);
    foreach (['cache.default'=>'array','cache.stores.array.driver'=>'array',
        'session.driver'=>'array','queue.default'=>'sync','queue.connections.sync.driver'=>'sync',
        'mail.default'=>'array','mail.mailers.array.transport'=>'array',
        'logging.default'=>'stderr','filesystems.default'=>'local',
        'filesystems.disks.local.driver'=>'local'] as $key=>$expected) {
        pmTestingRequire($config->get($key) === $expected, 'CONFIG_' . strtoupper(str_replace('.','_',$key)));
    }
    pmTestingRequire($app->basePath() === $root && $app->storagePath() === $root.'/storage', 'CONFIG_STORAGE_PATH');
    pmTestingRequire($app->getCachedConfigPath() === $root.'/bootstrap/cache/config.php'
        && !$app->configurationIsCached(), 'CONFIG_CACHE_FILE');
    foreach (['storage/app','storage/framework/cache/data','storage/framework/sessions',
        'storage/framework/views','storage/framework/testing','storage/logs','bootstrap/cache'] as $dir) {
        pmTestingRequire(realpath($root.'/'.$dir) === $root.'/'.$dir && is_writable($root.'/'.$dir), 'STORAGE_WRITABLE');
    }
    foreach ((array)$config->get('filesystems.disks') as $disk) {
        if (($disk['driver'] ?? null) !== 'local') continue;
        $path = $disk['root'] ?? null;
        pmTestingRequire(is_string($path) && str_starts_with($path, $root.'/')
            && !in_array('..', explode('/', $path), true), 'CONFIG_DISK_ROOT');
    }
}
'''
PROBE = r'''<?php
try {
    $root = '/work/snapshot';
    require $root.'/scripts/testing-safety-guard.php';
    require $root.'/scripts/testing-laravel-guard.php';
    $raw = pmTestingGuard();
    pmTestingRequire(!file_exists($root.'/.env') && !file_exists($root.'/.env.testing'), 'SNAPSHOT_ENV');
    pmTestingRequire(!file_exists($root.'/bootstrap/cache/config.php'), 'SNAPSHOT_CACHE');
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $before = false;
    $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        function ($application) use ($root, &$before) {
            pmTestingLaravelConfig($application, $root);
            $before = true;
            echo "PASS: BEFORE_PROVIDERS\n";
        });
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    pmTestingRequire($before, 'BOOTSTRAP_CALLBACK_MISSING');
    pmTestingLaravelConfig($app, $root);
    echo "PASS: AFTER_BOOTSTRAP\n";
    $config = $app->make('config');
    $cases = [
        ['app.env','production','CONFIG_APP_ENV'],
        ['database.default','sqlite','CONFIG_DB_DEFAULT'],
        ['database.connections.mysql.host','shared_mysql','CONFIG_DB_HOST'],
        ['database.connections.mysql.database','partner_management','CONFIG_DB_DATABASE'],
        ['database.connections.mysql.url','mysql://invalid.invalid/db','CONFIG_DB_URL'],
        ['database.connections.mysql.read',['host'=>'shared_mysql'],'CONFIG_DB_READ'],
        ['database.connections.mysql.password','wrong','CONFIG_DB_PASSWORD'],
        ['mail.default','smtp','CONFIG_MAIL_DEFAULT'],
        ['queue.default','redis','CONFIG_QUEUE_DEFAULT'],
        ['cache.default','redis','CONFIG_CACHE_DEFAULT'],
        ['filesystems.disks.local.root','/var/www/html/storage/app','CONFIG_DISK_ROOT'],
    ];
    foreach ($cases as [$key,$bad,$expected]) {
        $old = $config->get($key);
        try {
            $config->set($key,$bad);
            $rejected = false;
            try { pmTestingLaravelConfig($app,$root); }
            catch (RuntimeException $e) { $rejected = $e->getMessage() === $expected; }
            pmTestingRequire($rejected,'NEGATIVE_CONFIG_NOT_REJECTED');
        } finally { $config->set($key,$old); }
        echo 'PASS: REJECTED_'.$expected."\n";
    }
    pmTestingLaravelConfig($app,$root);
    $conn = $app->make('db')->connection('mysql');
    pmTestingMysqlConfig($conn->getConfig());
    $row = (array)$conn->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid');
    pmTestingRequire($row === $raw || ($row['db'] === $raw['db'] && $row['account'] === $raw['account'] && $row['uuid'] === $raw['uuid']), 'LARAVEL_DB_IDENTITY');
    echo "PASS: LARAVEL_DB_IDENTITY\nPASS: C03B_PROBE\n";
} catch (Throwable $e) {
    $reason = $e->getMessage();
    if (!preg_match('/^[A-Z][A-Z0-9_]{1,95}$/D',$reason)) $reason = 'BOOTSTRAP_EXCEPTION';
    echo 'BLOCKED: '.$reason.' ('.get_class($e).')'."\n";
    exit(42);
}
'''
EXPECTED = {'PASS: BEFORE_PROVIDERS','PASS: AFTER_BOOTSTRAP','PASS: LARAVEL_DB_IDENTITY','PASS: C03B_PROBE'} | {'PASS: REJECTED_'+k for k in ('CONFIG_APP_ENV','CONFIG_DB_DEFAULT','CONFIG_DB_HOST','CONFIG_DB_DATABASE','CONFIG_DB_URL','CONFIG_DB_READ','CONFIG_DB_PASSWORD','CONFIG_MAIL_DEFAULT','CONFIG_QUEUE_DEFAULT','CONFIG_CACHE_DEFAULT','CONFIG_DISK_ROOT')}
class Stop(Exception): pass

def need(ok, msg):
    if not ok: raise Stop(msg)

def call(args, timeout=60, env=None):
    p = subprocess.run(args, capture_output=True, timeout=timeout, env=env)
    need(p.returncode == 0, f'{args[0]} failed (exit {p.returncode}); raw output withheld')
    return p.stdout

def d(*args): return call(['docker','--context','default',*args]).decode().strip()
def inspect(kind,name): return json.loads(d(kind,'inspect',name))[0]
def checked(path, sha):
    need(path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest()==sha, f'Missing or changed verified script: {path.name}')
    return path

def verify_boot(boot):
    out=call([sys.executable,str(boot),'--verify'],timeout=180).decode()
    need('PASS: C-02 isolated sandbox verified.' in out,'C-02 verification incomplete')
    print('[PASS] C-02 sandbox verified',flush=True)

def safe_name(name):
    p=Path(name)
    return not p.is_absolute() and '..' not in p.parts and all(not x.startswith('.env') and x not in ('.git','.svn','.hg') for x in p.parts)

def snapshot(root, f, guard):
    # Git archive only from reviewed commit. Vendor from local installation; no host .env, storage or caches.
    tracked=set(call(['git','ls-tree','-r','--name-only','HEAD']).decode().splitlines())
    candidates=['app','config','routes','bootstrap/app.php','composer.json','composer.lock','artisan','resources/lang','lang','resources/views']
    selected=[x for x in candidates if x in tracked or any(y.startswith(x+'/') for y in tracked)]
    need(all(x in selected for x in ('app','config','routes','bootstrap/app.php','composer.json','composer.lock')),'Required tracked source missing')
    total=0; count=0
    with tarfile.open(fileobj=f, mode='w') as dst:
        def add(name, data, size):
            nonlocal total,count
            need(safe_name(name),'Unsafe archive path')
            total += size; count += 1
            need(total <= MAX_BYTES and count <= 100000,'Snapshot size/file limit exceeded')
            info=tarfile.TarInfo(name);info.size=size;info.mode=0o644
            dst.addfile(info,data)
        with tarfile.open(fileobj=io.BytesIO(call(['git','archive','--format=tar','HEAD','--',*selected],timeout=90)),mode='r:') as src:
            for m in src:
                if not safe_name(m.name): continue
                if m.isdir(): continue
                need(m.isfile(),'Non-regular tracked snapshot entry')
                add(m.name,src.extractfile(m),m.size)
        vendor=root/'vendor'
        need(vendor.is_dir() and not vendor.is_symlink() and (vendor/'autoload.php').is_file(),'Local vendor missing')
        for base,dirs,files in os.walk(vendor,followlinks=False):
            dirs[:]=[x for x in dirs if safe_name(x)]
            for name in dirs:
                need(not (Path(base)/name).is_symlink(),'Vendor directory symlink; review required')
            for name in files:
                path=Path(base)/name; rel=path.relative_to(root).as_posix()
                if not safe_name(rel): continue
                st=path.lstat();need(stat.S_ISREG(st.st_mode),'Vendor symlink/special file; review required')
                with path.open('rb') as inp: add(rel,inp,st.st_size)
        for name,content in [('scripts/testing-safety-guard.php',guard), (str(DEST),PHP), ('scripts/c03b-probe.php',PROBE)]:
            need(name not in tracked,'Unexpected tracked probe/guard path')
            data=content.encode();add(name,io.BytesIO(data),len(data))
    print(f'[PASS] Snapshot prepared: {count} files, {total/1024**2:.1f} MiB; no development .env/storage/cache copied',flush=True)
    f.seek(0)

def self_test():
    for p in ('app/Foo.php','vendor/autoload.php'): need(safe_name(p),'valid path rejected')
    for p in ('../a','/etc/passwd','vendor/.env','app/.git/config','app/.env.testing'): need(not safe_name(p),'unsafe path accepted')
    need(len(EXPECTED)==15,'probe count mismatch')
    print('PASS: 8 local harness checks (no Docker/SQL)')

def main():
    p=argparse.ArgumentParser(description=__doc__); g=p.add_mutually_exclusive_group()
    for opt in ('apply','verify','self-test'): g.add_argument('--'+opt,action='store_true')
    a=p.parse_args()
    if a.self_test: self_test();return
    os.umask(0o077)
    root=Path.home()/'projects/partner-management'
    need(os.uname().nodename=='Sindy' and Path.home().name=='irvansindy' and Path.cwd().resolve()==root.resolve(),'Run only on ThinkPad from project root')
    need(call(['git','rev-parse','--short=7','HEAD']).decode().strip()=='6298b0d','Unexpected commit')
    need(call(['git','branch','--show-current']).decode().strip()=='fix/docker-compose-local-development','Unexpected branch')
    need(not call(['git','diff','HEAD','--name-only']).strip(),'Tracked modifications; review before snapshot')
    here=Path(__file__).resolve().parent
    boot=checked(here/'partner-testing-bootstrap.py',BOOT_SHA)
    old=checked(here/'partner-testing-guard.py',GUARD_SHA)
    guard=runpy.run_path(str(old))['GUARD']
    guardpath=root/'scripts/testing-safety-guard.php';dest=root/DEST
    need(not guardpath.is_symlink() and not guardpath.parent.is_symlink() and guardpath.read_text()==guard,'C-03a installed guard differs')
    need(not dest.is_symlink(),'Unsafe target symlink')
    if a.verify: need(dest.is_file() and dest.read_text()==PHP,'Installed C-03b guard differs')
    else: need(not dest.exists(),'C-03b guard exists; use --verify')
    verify_boot(boot)
    found={}
    for cid in d('ps','-aq','--no-trunc','--filter',f'label=com.docker.compose.project={PROJECT}').splitlines():
        c=inspect('container',cid);svc=c['Config']['Labels'].get('com.docker.compose.service')
        need(svc in ('mysql_testing','test_runner') and svc not in found,'Unexpected sandbox service');found[svc]=c
    need(set(found)=={'mysql_testing','test_runner'},'Sandbox services missing')
    db,runner=found['mysql_testing'],found['test_runner']
    ip=str(ipaddress.IPv4Address(db['NetworkSettings']['Networks'][NETWORK]['IPAddress']))
    uid=d('exec',db['Id'],'sh','-c','MYSQL_PWD="$MYSQL_PASSWORD" mysql --protocol=socket -u "$MYSQL_USER" "$MYSQL_DATABASE" -Nse "SELECT @@server_uuid"')
    need(str(uuid.UUID(uid))==uid,'Invalid testing DB UUID')
    raw=dict(x.split('=',1) for x in runner['Config']['Env'] if '=' in x)
    keys=('APP_ENV','APP_KEY','APP_DEBUG','DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','CACHE_DRIVER','SESSION_DRIVER','QUEUE_CONNECTION','MAIL_MAILER','LOG_CHANNEL','TELESCOPE_ENABLED')
    envs={k:raw[k] for k in keys}
    envs.update(PM_TEST_SANDBOX='1',PM_TEST_DB_IP=ip,PM_TEST_SERVER_UUID=uid,FILESYSTEM_DRIVER='local',FILESYSTEM_DISK='local')
    env=os.environ.copy();env.update(envs)
    name='pm-c03b-probe-'+uuid.uuid4().hex[:12]
    shell='set -eu; umask 077; mkdir /work/snapshot; cd /work/snapshot; tar -xf -; mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache; php -d display_errors=0 -d log_errors=0 scripts/c03b-probe.php'
    cmd=['docker','--context','default','run','--rm','-i','--pull','never','--name',name,'--network',NETWORK,'--read-only','--user','82:82','--cap-drop','ALL','--security-opt','no-new-privileges:true','--tmpfs','/work:rw,nosuid,nodev,size=805306368,mode=1777','--tmpfs','/tmp:rw,nosuid,nodev,size=67108864,mode=1777','--entrypoint','sh']
    for k in envs: cmd += ['--env',k]
    cmd += [runner['Image'],'-c',shell]
    with tempfile.TemporaryFile() as f:
        snapshot(root,f,guard)
        # Recheck the dedicated network and baseline after the potentially long archive operation.
        verify_boot(boot)
        need(inspect('container',db['Id'])['NetworkSettings']['Networks'][NETWORK]['IPAddress']==ip,'Testing DB IP changed')
        print(f'Running disposable probe: {name}',flush=True)
        result=subprocess.run(cmd,stdin=f,env=env,capture_output=True,timeout=240)
    out=result.stdout.decode(errors='replace').splitlines()
    for line in out:
        if line in EXPECTED or re.fullmatch(r'BLOCKED: [A-Z][A-Z0-9_]{1,95} \([A-Za-z0-9_\\]+\)',line): print(line)
    verify_boot(boot)
    need(result.returncode==0 and set(out)>=EXPECTED,'Laravel probe incomplete; raw output withheld; do not run migrations')
    print('PASS: C-03b (11 negative config cases; pre/post bootstrap and Laravel SELECT identity)')
    if a.apply:
        with dest.open('x') as f: f.write(PHP)
        print('Installed:',DEST)
    elif a.verify: print('Installed guard matches probe source')
    else: print('PREVIEW: no repository files modified; disposable container automatically removed on normal exit')
    print('PHPUnit and migration remain BLOCKED pending C-03c.')

if __name__=='__main__':
    try: main()
    except (Stop,OSError,ValueError,KeyError,TypeError,subprocess.TimeoutExpired,tarfile.TarError) as e:
        print('STOP:',str(e) if isinstance(e,Stop) else type(e).__name__,file=sys.stderr)
        print('Do not retry blindly. No persistent development container cleanup is performed.',file=sys.stderr)
        sys.exit(2)
