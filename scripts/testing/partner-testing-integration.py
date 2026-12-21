#!/usr/bin/env python3
"""C-05c: isolated MySQL observability integration pilot. Preview by default; --run creates disposable test-only resources."""
import argparse, base64, fcntl, hashlib, io, ipaddress, json, os, re, runpy, secrets, subprocess, sys, tarfile, tempfile, time, uuid
from pathlib import Path
import local_runtime

MIG_SHA='0e63f3a41545e54b1a76681f30da12dd00513b39fa16660e8588dd422c70c317'
PROJECT='partner-management-testing'
LIMIT=512*1024**2
LABEL='pm.integration.run'
TARGET="tests/Integration/ObservabilityMySqlMigrationTest.php"
BOOTSTRAP=r'''<?php
try {
    require_once __DIR__.'/testing-safety-guard.php';
    require_once __DIR__.'/testing-laravel-guard.php';
    pmTestingGuard();
    pmTestingRequire(!file_exists('/work/snapshot/.env') && !file_exists('/work/snapshot/.env.testing'), 'SNAPSHOT_ENV');
    pmTestingRequire(!file_exists('/work/snapshot/bootstrap/cache/config.php'), 'SNAPSHOT_CACHE');
    require_once '/work/snapshot/vendor/autoload.php';
    echo "PASS: C05_PHPUNIT_BOOTSTRAP\n";
} catch (Throwable $e) { echo "BLOCKED: C05_PHPUNIT_BOOTSTRAP\n"; exit(42); }
'''
TRAIT=r'''<?php
namespace Tests;
use Illuminate\Contracts\Console\Kernel;
trait CreatesApplication
{
    public function createApplication()
    {
        $root = '/work/snapshot';
        $raw = pmTestingGuard();
        pmTestingRequire(!file_exists($root.'/.env') && !file_exists($root.'/.env.testing'), 'SNAPSHOT_ENV');
        pmTestingRequire(!file_exists($root.'/bootstrap/cache/config.php'), 'SNAPSHOT_CACHE');
        $app = require $root.'/bootstrap/app.php';
        $checked = false;
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
            function ($application) use ($root, &$checked) {
                pmTestingLaravelConfig($application, $root);
                $checked = true;
            });
        $app->make(Kernel::class)->bootstrap();
        pmTestingRequire($checked, 'BOOTSTRAP_CALLBACK_MISSING');
        pmTestingLaravelConfig($app, $root);
        $conn = $app->make('db')->connection('mysql');
        pmTestingMysqlConfig($conn->getConfig());
        $row = (array)$conn->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid');
        pmTestingRequire($row['db'] === $raw['db'] && $row['account'] === $raw['account'] && $row['uuid'] === $raw['uuid'], 'LARAVEL_DB_IDENTITY');
        return $app;
    }
}
'''
SHELL='''set -eu
umask 077
mkdir /work/snapshot
cd /work/snapshot
tar -xf -
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
php -d memory_limit=512M -d display_errors=stderr -d log_errors=1 scripts/c05-bootstrap.php
echo 'PASS: C05C_GATE_BEFORE_PHPUNIT'
php -d memory_limit=512M -d display_errors=stderr -d log_errors=1 vendor/bin/phpunit --no-configuration --do-not-cache-result --colors=never --bootstrap scripts/c05-bootstrap.php tests/Integration/ObservabilityMySqlMigrationTest.php
'''
class Stop(Exception): pass

def need(ok, message):
    if not ok: raise Stop(message)

def call(args, timeout=90, env=None):
    p=subprocess.run(args,capture_output=True,timeout=timeout,env=env)
    need(p.returncode==0, f'{args[0]} exit {p.returncode}; output withheld')
    return p.stdout

def d(*args,timeout=90,env=None):
    return call([*local_runtime.docker_prefix(),*args],timeout,env).decode().strip()

def inspect(kind,name): return json.loads(d(kind,'inspect',name))[0]

def checked(path,sha):
    need(path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest()==sha,'Missing or changed dependency: '+path.name)
    return path

def select_extra(name):
    p=Path(name)
    need(not p.is_absolute() and '..' not in p.parts and name==p.as_posix(),'Unsafe archive path')
    # No existing business storage, credentials, cached config, or public/storage link.
    if any(x.startswith('.env') for x in p.parts): return name=='.env.example'
    if any(x in ('.git','.svn','.hg','node_modules','vendor') for x in p.parts): return False
    if p.parts[:1]==('storage',) or p.parts[:2] in [('bootstrap','cache'),('public','storage')]:return False
    return True

def append_extra(f,root,mig,runner):
    # Copy additional tracked source fixtures only. Existing snapshot already contains app/config/vendor.
    tracked=call(['git','ls-tree','-r','--name-only','HEAD']).decode().splitlines()
    candidates=['tests','database','resources/js','resources/css','resources/sass','resources/scss','resources/assets/js','resources/assets/css','public/js','public/css','public/mix-manifest.json','package.json','package-lock.json','webpack.mix.js','phpunit.xml','.env.example','.github','docker','docker-compose.yml','docker-compose.override.example.yml','docker-compose.prod.yml','docs','README.md','AGENTS.md']
    selected=[x for x in candidates if x in tracked or any(y.startswith(x+'/') for y in tracked)]
    need('tests' in selected,'Test source missing')
    names,files=mig['archive_migrations']()
    mig['append'](f,names,files)
    f.seek(0)
    with tarfile.open(fileobj=f,mode='a') as dst:
        existing=set(dst.getnames()); total=sum(x.size for x in dst.getmembers())
        def add(name,data):
            nonlocal total
            need(name not in existing,'Duplicate snapshot entry: '+name)
            total+=len(data);need(total<=LIMIT,'Snapshot exceeds 512 MiB; no execution')
            m=tarfile.TarInfo(name);m.mode=0o644;m.size=len(data);dst.addfile(m,io.BytesIO(data));existing.add(name)
        with tarfile.open(fileobj=io.BytesIO(call(['git','archive','--format=tar','HEAD','--',*selected],timeout=120)),mode='r:') as src:
            for m in src:
                if not select_extra(m.name) or m.isdir() or m.name in existing:continue
                # The C04 migration inventory is authoritative; metadata omitted.
                if m.name.startswith('database/migrations/'):continue
                need(m.type in (tarfile.REGTYPE,tarfile.AREGTYPE),'Unsupported snapshot entry: '+repr(m.name))
                data=src.extractfile(m).read()
                if m.name=='tests/CreatesApplication.php':
                    # Fail if the audited bootstrap trait has changed; patch ONLY the ephemeral copy.
                    text=data.decode()
                    need("$app = require __DIR__.'/../bootstrap/app.php';" in text and '$app->make(Kernel::class)->bootstrap();' in text and 'return $app;' in text,'Unexpected original CreatesApplication')
                    data=TRAIT.encode()
                add(m.name,data)
        need('tests/CreatesApplication.php' in existing and 'tests/TestCase.php' in existing,'Missing test base class')
        add('scripts/c03c-gate.php',runner['ENTRY'].encode())
        add('scripts/c05-bootstrap.php',BOOTSTRAP.encode())
        units=sorted(n for n in existing if n.startswith('tests/Unit/') and n.endswith('Test.php'))
        need(units,'No Unit test files')
    f.seek(0); print(f'[PASS] Snapshot: {total/1024**2:.1f} MiB; no development env/storage/cache',flush=True)
    return names,units

def network_ok(net,run):
    need(net.get('Internal') is True and net.get('EnableIPv6') is False and net.get('Driver')=='bridge' and net.get('Labels',{}).get(LABEL)==run,'Regression network identity/isolation mismatch')

def db_ok(db,net,run,image):
    h=db['HostConfig']; mounts=db.get('Mounts',[])
    need(db['Config'].get('Labels',{}).get(LABEL)==run and db['Image']==image and db['State']['Running'],'Regression DB identity mismatch')
    need(set(db['NetworkSettings']['Networks'])=={net} and not h.get('PortBindings') and not h.get('Privileged') and not h.get('Binds'),'Regression DB network or host access mismatch')
    need(all(m['Type']=='tmpfs' for m in mounts) and ('/var/lib/mysql' in (h.get('Tmpfs') or {}) or any(m['Destination']=='/var/lib/mysql' for m in mounts)),'Regression DB persistent mount detected')
    need('mysql_testing' in (db['NetworkSettings']['Networks'][net].get('Aliases') or []),'Regression DNS alias missing')

def replace_once(text,old,new):
    need(text.count(old)==1,'Integration source anchor mismatch')
    return text.replace(old,new,1)

def integration_source(text):
    text=replace_once(text,"'host' => '127.0.0.1', 'port' => 3306", "'host' => pmTestingEnv('DB_HOST'), 'port' => 3306")
    text=replace_once(text,"'username' => 'root', 'password' => ''", "'username' => pmTestingEnv('DB_USERNAME'), 'password' => pmTestingEnv('DB_PASSWORD')")
    text=replace_once(text,"        $this->scratchReady = true;", "        $this->assertScratchIdentity();\n        $this->scratchReady = true;")
    text=replace_once(text,"            if ($this->scratchReady) Schema::dropAllTables();", "            if ($this->scratchReady) {\n                $this->assertScratchIdentity();\n                Schema::dropAllTables();\n                fwrite(STDERR, \"PASS: C05C_TEARDOWN\\n\");\n            }")
    text=replace_once(text,"        Schema::dropAllTables();\n    }", "        Schema::dropAllTables();\n        fwrite(STDERR, \"PASS: C05C_SETUP\\n\");\n    }")
    text=replace_once(text,"    protected function tearDown(): void", """    private function assertScratchIdentity(): void
    {
        $raw = pmTestingGuard();
        pmTestingRequire(pmTestingEnv('OBSERVABILITY_MYSQL_DISPOSABLE') === '1'
            && pmTestingEnv('OBSERVABILITY_MYSQL_DATABASE') === $raw['db'], 'SCRATCH_ENV');
        pmTestingRequire(config('database.default') === 'observability_mysql', 'SCRATCH_CONNECTION');
        $connection = DB::connection('observability_mysql');
        pmTestingMysqlConfig($connection->getConfig());
        $actual = (array)$connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid');
        pmTestingRequire($actual['db'] === $raw['db'] && $actual['account'] === $raw['account'] && $actual['uuid'] === $raw['uuid'], 'SCRATCH_IDENTITY');
    }

    protected function tearDown(): void""")
    return text

def overlay(f, scratch):
    need(re.fullmatch(r'observability_scratch_[a-f0-9]{12}',scratch),'Invalid scratch name')
    f.seek(0)
    out=tempfile.TemporaryFile()
    found=set()
    with tarfile.open(fileobj=f,mode='r:') as src, tarfile.open(fileobj=out,mode='w') as dst:
        for m in src:
            need(m.isfile(),'Unexpected snapshot member')
            data=src.extractfile(m).read()
            if m.name in ('scripts/c04-migration.php','scripts/c04-expected.json','scripts/c03c-gate.php','scripts/c03b-probe.php'):continue
            if m.name in ('scripts/testing-safety-guard.php','scripts/testing-laravel-guard.php'):
                need(b'partner_management_testing' in data,'Missing guard schema anchor')
                data=data.replace(b'partner_management_testing',scratch.encode());found.add(m.name)
            if m.name==TARGET:
                data=integration_source(data.decode()).encode();found.add(m.name)
            m.size=len(data);dst.addfile(m,io.BytesIO(data))
    need(found=={TARGET,'scripts/testing-safety-guard.php','scripts/testing-laravel-guard.php'},'Missing integration overlay entry')
    out.seek(0);return out

def classify(out,rc,n=7):
    lines=out.splitlines()
    if 'PASS: C05C_GATE_BEFORE_PHPUNIT' not in lines or lines.count('PASS: C05_PHPUNIT_BOOTSTRAP')!=2 or any(x.startswith('BLOCKED:') for x in lines):return 'BLOCKED'
    if rc==0 and lines.count('PASS: C05C_SETUP')==n and lines.count('PASS: C05C_TEARDOWN')==n and any(re.fullmatch(r'OK \(7 tests, [1-9]\d* assertions\)',x.strip()) for x in lines):return 'PASS'
    return 'REVIEW'

def self_test():
    good='PASS: C05_PHPUNIT_BOOTSTRAP\nPASS: C05C_GATE_BEFORE_PHPUNIT\nPASS: C05_PHPUNIT_BOOTSTRAP\n'+('PASS: C05C_SETUP\nPASS: C05C_TEARDOWN\n'*7)+'OK (7 tests, 99 assertions)'
    assert classify(good,0)=='PASS' and classify(good,2)=='REVIEW' and classify(good.replace('7 tests','6 tests'),0)=='REVIEW' and classify(good+'\nBLOCKED: X',0)=='BLOCKED'
    assert classify(good.replace('PASS: C05C_TEARDOWN\n','',1),0)=='REVIEW'
    assert not select_extra('.env') and not select_extra('storage/app/test')
    print('PASS: integration result classification and snapshot exclusion self-tests (no Docker/SQL/PHPUnit)')

def main():
    p=argparse.ArgumentParser(description=__doc__);g=p.add_mutually_exclusive_group();g.add_argument('--self-test',action='store_true');g.add_argument('--run',action='store_true');a=p.parse_args()
    if a.self_test:self_test();return
    os.umask(0o077);rt=local_runtime.initialize_child();root=rt.root
    here=Path(__file__).resolve().parent;migfile=checked(here/'partner-testing-migrations-r1.py',MIG_SHA);mig=runpy.run_path(str(migfile))
    paths={k:checked(here/k,v) for k,v in mig['HASHES'].items()};boot=paths['partner-testing-bootstrap.py'];lar=runpy.run_path(str(paths['partner-testing-laravel-guard.py']));raw=runpy.run_path(str(paths['partner-testing-guard.py']))['GUARD'];runner=runpy.run_path(str(paths['partner-testing-runner.py']))
    state=Path.home()/'.local/state'/PROJECT;need(state.is_dir() and not state.is_symlink(),'Missing sandbox state')
    # Use original C02 verifier function, not the old CLI entrypoint pinned to 6298b0d.
    bootmod=runpy.run_path(str(boot))
    def verify_existing():
        rt.verify()
        bootmod['verify'](root/'docker-compose.test.yml',state/'sandbox.env',state)
    for name,body in {'testing-safety-guard.php':raw.encode(),'testing-laravel-guard.php':lar['PHP'].encode(),'testing-runner.py':paths['partner-testing-runner.py'].read_bytes(),**{k:v.encode() for k,v in runner['WRAPPERS'].items()}}.items():
        path=root/'scripts'/name;need(path.is_file() and not path.is_symlink() and path.read_bytes()==body,'Installed C03 source mismatch: '+name)
    fd=os.open(state/'migration-c04.lock',os.O_RDWR|os.O_CREAT|os.O_NOFOLLOW,0o600)
    with os.fdopen(fd,'w') as lock:
        try:fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:raise Stop('Another C04/C05 command is running')
        verify_existing()
        meta=json.loads((state/'baseline.json').read_text());mi=meta['mysql_image'];pi=meta['php_image']
        need(re.fullmatch(r'sha256:[a-f0-9]{64}',mi) and re.fullmatch(r'sha256:[a-f0-9]{64}',pi),'Image identity invalid')
        original=inspect('container','partner-management-testing-mysql_testing-1')
        before=mig['ledger'](original);before_counts=mig['counts'](original)
        run=uuid.uuid4().hex[:12];scratch='observability_scratch_'+run
        with tempfile.TemporaryFile() as base:
            lar['snapshot'](root,base,raw);names,units=append_extra(base,root,mig,runner);mig['check_complete'](before,names)
            need(len(names)==122 and before_counts==(65,0,0,0),'Unexpected C04 migration inventory or object counts')
            f=overlay(base,scratch)
            print('[PASS] Integration snapshot: exact scratch name, non-root credentials, identity checks before setup/teardown; original contract unchanged')
        with f:
            if not a.run:
                print('PREVIEW: 7 integration tests; scratch schema '+scratch+'; no Docker mutations or SQL writes. --run executes only Integration.');return
            net='pm-c05c-net-'+run;dbname='pm-c05c-db-'+run;job='pm-c05c-integration-'+run
            netid=None;dbid=None;jobid=None;result=None
            # Always use generated, independent credentials; no existing DB passwords copied.
            user='pm_test_'+secrets.token_hex(6);password=secrets.token_hex(32)
            db_env={'MYSQL_DATABASE':scratch,'MYSQL_USER':user,'MYSQL_PASSWORD':password,'MYSQL_ROOT_PASSWORD':secrets.token_hex(32)}
            env=os.environ.copy();env.update(db_env)
            try:
                netid=d('network','create','--driver','bridge','--internal','--ipv6=false','--label',LABEL+'='+run,net)
                network_ok(inspect('network',netid),run)
                cmd=['create','--pull','never','--name',dbname,'--label',LABEL+'='+run,'--network',net,'--network-alias','mysql_testing','--tmpfs','/var/lib/mysql:size=1073741824','--restart','no']
                for k in db_env:cmd+=['--env',k]
                dbid=d(*cmd,mi,env=env);d('start',dbid)
                db=inspect('container',dbid);db_ok(db,net,run,mi)
                ip=str(ipaddress.IPv4Address(db['NetworkSettings']['Networks'][net]['IPAddress']))
                for _ in range(90):
                    try:
                        # Official image starts a temporary socket server for initialization; wait for TCP readiness too.
                        uid=d('exec',dbid,'sh','-c','MYSQL_PWD="$MYSQL_PASSWORD" mysql --protocol=tcp -h 127.0.0.1 -u "$MYSQL_USER" "$MYSQL_DATABASE" -Nse "SELECT @@server_uuid"',timeout=5)
                        if str(uuid.UUID(uid))==uid:break
                    except (Stop,ValueError,subprocess.TimeoutExpired):pass
                    time.sleep(2)
                else:raise Stop('Fresh regression MySQL not ready')
                need(mig['sql'](db,'SELECT DATABASE()')==scratch and mig['counts'](db)==(0,0,0,0),'Scratch DB identity or empty check failed')
                need(uid!=mig['sql'](original,'SELECT @@server_uuid'),'Scratch UUID equals C04')
                network_ok(inspect('network',netid),run);db_ok(inspect('container',dbid),net,run,mi)
                need(set(inspect('network',netid).get('Containers',{}))=={dbid},'Unexpected regression network member')
                envs={'APP_ENV':'testing','APP_KEY':'base64:'+base64.b64encode(secrets.token_bytes(32)).decode(),'APP_DEBUG':'false','DB_CONNECTION':'mysql','DB_HOST':'mysql_testing','DB_PORT':'3306','DB_DATABASE':scratch,'OBSERVABILITY_MYSQL_DATABASE':scratch,'OBSERVABILITY_MYSQL_DISPOSABLE':'1','DB_USERNAME':user,'DB_PASSWORD':password,'CACHE_DRIVER':'array','SESSION_DRIVER':'array','QUEUE_CONNECTION':'sync','MAIL_MAILER':'array','LOG_CHANNEL':'stderr','TELESCOPE_ENABLED':'false','BCRYPT_ROUNDS':'4','PM_TEST_SANDBOX':'1','PM_TEST_DB_IP':ip,'PM_TEST_SERVER_UUID':uid,'FILESYSTEM_DRIVER':'local','FILESYSTEM_DISK':'local'}
                env=os.environ.copy();env.update(envs)
                cmd=['create','-i','--pull','never','--name',job,'--label',LABEL+'='+run,'--network',net,'--read-only','--user','82:82','--cap-drop','ALL','--security-opt','no-new-privileges:true','--tmpfs','/work:rw,nosuid,nodev,size=805306368,mode=1777','--tmpfs','/tmp:rw,nosuid,nodev,size=67108864,mode=1777','--entrypoint','sh']
                for k in envs:cmd+=['--env',k]
                jobid=d(*cmd,pi,'-c',SHELL,env=env)
                c=inspect('container',jobid);h=c['HostConfig'];need(c['Image']==pi and c['Config']['Labels'].get(LABEL)==run and h['ReadonlyRootfs'] and c['Config']['User']=='82:82' and 'ALL' in h['CapDrop'] and not h.get('Binds') and not h.get('PortBindings') and not h.get('Privileged') and set(c['NetworkSettings']['Networks'])=={net} and all(m['Type']=='tmpfs' for m in c['Mounts']),'Regression runner isolation mismatch')
                print('[PASS] Independent regression network, credentials, and empty tmpfs database',flush=True)
                print('Running MySQL Integration:',job,flush=True)
                f.seek(0);result=subprocess.run([*local_runtime.docker_prefix(),'start','-a','-i',jobid],stdin=f,capture_output=True,timeout=1200)
                out=result.stdout.decode(errors='replace');report=Path.home()/'testing-reports';report.mkdir(mode=0o700,exist_ok=True);need(not report.is_symlink(),'Unsafe report directory');log=report/('partner-integration-'+run+'.log')
                with log.open('xb') as lf:lf.write(result.stdout+b'\n--- STDERR ---\n'+result.stderr)
                print('Private raw report:',log)
                for line in (out+'\n'+result.stderr.decode(errors='replace')).splitlines():
                    if re.fullmatch(r'PASS: (C05C_SETUP|C05C_TEARDOWN|C05C_GATE_BEFORE_PHPUNIT|C05_PHPUNIT_BOOTSTRAP)',line) or re.fullmatch(r'OK \(\d+ tests?, \d+ assertions?\)',line.strip()) or re.fullmatch(r'Tests: [0-9, A-Za-z:.]+',line.strip()):print(line)
                verdict=classify(out+'\n'+result.stderr.decode(errors='replace'),result.returncode);print('Integration result:',verdict,'exit',result.returncode)
                need(mig['counts'](db)==(0,0,0,0),'Scratch teardown left database objects; review report')
                print('[PASS] Scratch schema empty after tests')
            finally:
                # Only remove objects created in this invocation, with exact run label and IDs.
                for cid in (jobid,dbid):
                    if cid:
                        c=inspect('container',cid);need(c['Config']['Labels'].get(LABEL)==run,'Cleanup identity mismatch; stop manually')
                        if c['State']['Running']:d('stop','-t','15',cid,timeout=30)
                        d('rm',cid)
                if netid:
                    network_ok(inspect('network',netid),run);d('network','rm',netid)
                verify_existing();need(mig['ledger'](original)==before and mig['counts'](original)==before_counts,'Original C04 ledger/object counts changed')
                print('[PASS] C04 ledger/object counts preserved; development baseline verified')
            need(result is not None and verdict=='PASS','Integration regression not fully green; review private report, do not change tests blindly')
            print('PASS: C-05c MySQL Integration (7 tests). Separate release and JavaScript tests not executed.')

if __name__=='__main__':
    try:main()
    except Exception as e:
        print('STOP:',str(e) if isinstance(e,(Stop,local_runtime.Stop)) else type(e).__name__,file=sys.stderr);sys.exit(2)
