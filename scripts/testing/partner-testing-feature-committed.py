#!/usr/bin/env python3
"""C-05b diagnostic r5: retain verified R4 runtime; complete Approval Setting fixtures and inspect evaluation view contract. Preview by default."""
import argparse, difflib, base64, fcntl, hashlib, io, ipaddress, json, os, re, runpy, secrets, subprocess, sys, tarfile, tempfile, time, uuid
from pathlib import Path
import local_runtime

MIG_SHA='0e63f3a41545e54b1a76681f30da12dd00513b39fa16660e8588dd422c70c317'
PROJECT='partner-management-testing'
LIMIT=512*1024**2
LABEL='pm.regression.run'
WORK_TMPFS='/work:rw,exec,nosuid,nodev,size=805306368,mode=1777'
# Linux exposes executable mounts by absence of noexec, not necessarily presence of exec.
MOUNT_CHECK=r'''$2 == "/work" && $3 == "tmpfs" {
    n++; flags="," $4 ",";
    if (flags ~ /,rw,/ && flags ~ /,nosuid,/ && flags ~ /,nodev,/ && flags !~ /,noexec,/) ok++;
} END { exit !(n == 1 && ok == 1) }'''
NODE_GATE=r'''awk '$2 == "/work" {print "DIAG: WORK_MOUNT fs=" $3 " options=" $4}' /proc/mounts
awk '__MOUNT_CHECK__' /proc/mounts || { echo 'BLOCKED: WORK_MOUNT_FLAGS'; exit 42; }
NODE_BIN=/work/snapshot/.pm-tools/bin/node
[ -f "$NODE_BIN" ] && [ ! -L "$NODE_BIN" ] || { echo 'BLOCKED: NODE_FILE'; exit 42; }
# Only this copied, image-pinned binary; no recursive chmod or host mount changes.
chmod 0700 "$NODE_BIN" || { echo 'BLOCKED: NODE_CHMOD'; exit 42; }
ls -ld "$NODE_BIN" | awk '{print "DIAG: NODE_FILE_MODE=" $1 " owner=" $3 " group=" $4}'
[ -x "$NODE_BIN" ] || { echo 'BLOCKED: NODE_EXEC_PERMISSION'; exit 42; }
export PATH="/work/snapshot/.pm-tools/bin:$PATH"
[ "$(command -v node)" = "$NODE_BIN" ] || { echo 'BLOCKED: NODE_PATH'; exit 42; }
node_version=$("$NODE_BIN" --version) || { echo 'BLOCKED: NODE_RUNTIME'; exit 42; }
case "$node_version" in v20.*) ;; *) echo 'BLOCKED: NODE_VERSION'; exit 42;; esac
printf 'const value = 1;\n' | "$NODE_BIN" --check || { echo 'BLOCKED: NODE_SYNTAX'; exit 42; }
echo "PASS: NODE_RUNTIME $node_version"
'''.replace('__MOUNT_CHECK__', MOUNT_CHECK)
BOOTSTRAP=r'''<?php
// Diagnostic only: retain the original guard and record fatal shutdowns.
register_shutdown_function(static function () {
    $last = error_get_last();
    fwrite(STDERR, sprintf("\nDIAG: PHP_MEMORY limit=%s peak_bytes=%d allocated_peak_bytes=%d\n",
        ini_get('memory_limit'), memory_get_peak_usage(false), memory_get_peak_usage(true)));
    $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    if ($last !== null && in_array($last['type'], $fatal, true)) {
        fwrite(STDERR, sprintf("\nDIAG: PHP_FATAL type=%d file=%s line=%d message=%s\n",
            $last['type'], $last['file'], $last['line'], $last['message']));
    } else {
        fwrite(STDERR, "\nDIAG: PHP_SHUTDOWN no fatal error recorded\n");
    }
});
try {
    require_once __DIR__.'/testing-safety-guard.php';
    require_once __DIR__.'/testing-laravel-guard.php';
    pmTestingGuard();
    pmTestingRequire(ini_get('memory_limit') === '512M', 'PHPUNIT_MEMORY_LIMIT');
    echo "DIAG: PHPUNIT_MEMORY_LIMIT=512M\n";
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
''' + NODE_GATE + '''php -d display_errors=0 -d log_errors=0 scripts/c04-migration.php
php -d display_errors=0 -d log_errors=0 scripts/c03c-gate.php
echo 'PASS: C05_GATE_BEFORE_PHPUNIT'
php -d memory_limit=512M -d display_errors=stderr -d log_errors=1 -d error_log=/dev/stderr vendor/bin/phpunit --no-configuration --do-not-cache-result --colors=never --debug --verbose --bootstrap scripts/c05-bootstrap.php tests/Feature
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
        features=sorted(n for n in existing if n.startswith('tests/Feature/') and n.endswith('Test.php'))
        need(features,'No Feature test files')
        expected=sorted(n for n in tracked if n.startswith('tests/Feature/') and n.endswith('Test.php'))
        need(features==expected,'Feature test inventory mismatch; no execution')
    f.seek(0); print(f'[PASS] Snapshot: {len(features)} Feature test files; {total/1024**2:.1f} MiB; no development env/storage/cache',flush=True)
    return names,features


# Exact source anchors from the user's diagnostic. Nothing is written to the repo.
APPROVAL='tests/Feature/ApprovalLocalizationTest.php'
DASHBOARD='tests/Feature/DashboardPartnerLocalizationTest.php'
MULTI='tests/Feature/MultilanguageAuditTest.php'
LOGOS=tuple('resources/views/vendor/adminlte/partials/common/brand-logo-'+n+'.blade.php' for n in ('xs','xl'))
FIX_FILES=(APPROVAL,DASHBOARD,MULTI,*LOGOS)
SUMMARY="['count' => 0, 'final_count' => 0, 'scored_count' => 0, 'unscored_count' => 0, 'distribution' => [], 'groups' => []]"
FLOW="'admin.approval_setting.index' => []"
FLOW_NEW="'admin.approval_setting.index' => ['evaluationFlows' => collect(), 'evaluationUsers' => collect()]"
DASH_OLD="view('admin.dashboard.index_live', ['user' => $user, 'isSuperAdmin' => true])"
MULTI_OLD="'admin.dashboard.index_live' => ['filterOffices' => collect(), 'filterDepartments' => collect(), 'canFilterDashboard' => true]"
LOGO_PATTERN=r"    }\s*\n@endphp\s*\n@if \(config\('adminlte\.use_route_url', false\)\)\s*\n[ \t]*@php\(\s*\$dashboard_url = \$dashboard_url \? route\(\$dashboard_url\) : ''\s*\)\s*\n@else\s*\n[ \t]*@php\(\s*\$dashboard_url = \$dashboard_url \? url\(\$dashboard_url\) : ''\s*\)\s*\n@endif"
LOGO_NEW="""    } elseif (config('adminlte.use_route_url', false)) {
        $dashboard_url = route($dashboard_url);
    } else {
        $dashboard_url = url($dashboard_url);
    }
@endphp"""

def once(text,old,new):
    need(text.count(old)==1,'Unexpected source anchor: '+old[:100])
    return text.replace(old,new,1)

def patch_candidate(path,text):
    if path==APPROVAL:return once(text,FLOW,FLOW_NEW)
    if path==DASHBOARD:return once(text,DASH_OLD,DASH_OLD[:-2]+", 'vendorEvaluationSummary' => "+SUMMARY+"])")
    if path==MULTI:
        text=once(text,FLOW,FLOW_NEW)
        return once(text,MULTI_OLD,MULTI_OLD[:-1]+", 'vendorEvaluationSummary' => "+SUMMARY+"]")
    need(path in LOGOS,'Unexpected candidate path')
    need(text.count("? route('dashboard')")==1 and text.count(": route('home');")==1,'Unexpected role fallback in '+path)
    fixed,n=re.subn(LOGO_PATTERN,lambda _: LOGO_NEW,text)
    need(n==1,'Unexpected brand-logo URL resolver in '+path)
    return fixed

def evaluation_contract(controller, views):
    # Check the controller-provided evaluation keys against references in Approval Setting views.
    # Static audit only; local Blade variables that are not controller keys are not inferred as fixtures.
    keys=set(re.findall(r"['\"](evaluation[A-Z]\w*)['\"]\s*=>",controller))
    refs=set(re.findall(r"\$(evaluation[A-Z]\w*)\b", "\n".join(views)))
    expected={'evaluationFlows','evaluationUsers'}
    need(expected <= keys and expected <= refs, 'Approval Setting contract differs: controller keys='+str(sorted(keys))+'; view references='+str(sorted(refs)))
    extra=(keys & refs)-expected
    need(not extra,'Additional controller-provided evaluation view keys require fixture review: '+', '.join(sorted(extra)))
    return sorted(keys & refs)

def check_evaluation_contract():
    controller=call(['git','show','HEAD:app/Http/Controllers/ApprovalSettingController.php']).decode()
    paths=call(['git','ls-tree','-r','--name-only','HEAD','--','resources/views/admin/approval_setting']).decode().splitlines()
    views=[call(['git','show','HEAD:'+path]).decode() for path in paths if path.endswith('.blade.php')]
    need(views,'Approval Setting views not found')
    print('=== APPROVAL SETTING EVALUATION CONTRACT (static) ===')
    for line in controller.splitlines():
        if re.search(r"['\"]evaluation[A-Z]\w*['\"]\s*=>",line):print(line.strip())
    print('[PASS] Controller/view evaluation keys:', ', '.join(evaluation_contract(controller,views)))

def candidates():
    fixes={}; diffs=[]
    for path in FIX_FILES:
        before=call(['git','show','HEAD:'+path]).decode()
        after=patch_candidate(path,before)
        need(after!=before,'Candidate patch empty: '+path)
        fixes[path]=after.encode()
        diffs.extend(difflib.unified_diff(before.splitlines(keepends=True),after.splitlines(keepends=True),fromfile='a/'+path,tofile='b/'+path))
    return fixes,''.join(diffs)

def node_source():
    node=inspect('image','node:20-alpine')
    identity=node['Id']
    need(re.fullmatch(r'sha256:[a-f0-9]{64}',identity) and identity.startswith('sha256:fb4cd12c85ee'),'Node image identity differs from reviewed local image')
    need(node.get('Os')=='linux' and not node.get('Config',{}).get('Volumes'),'Unexpected Node image configuration')
    return identity

def get_node(identity):
    # Only extract the executable from the existing image, no package downloads.
    data=call([*local_runtime.docker_prefix(),'run','--rm','--pull','never','--network','none','--read-only','--user','82:82','--cap-drop','ALL','--security-opt','no-new-privileges:true','--entrypoint','/bin/cat',identity,'/usr/local/bin/node'],timeout=120)
    need(data.startswith(b'\x7fELF') and 1_000_000<len(data)<200*1024**2,'Invalid or oversized Node binary')
    return data

def overlay(src,dst,fixes,node):
    seen=set();total=0
    src.seek(0)
    with tarfile.open(fileobj=src,mode='r:') as inp, tarfile.open(fileobj=dst,mode='w') as out:
        for m in inp:
            need(m.isfile() and m.name not in seen,'Unsupported or duplicate snapshot member: '+m.name)
            seen.add(m.name)
            if m.name in fixes:
                data=fixes[m.name];m.size=len(data);total+=m.size;out.addfile(m,io.BytesIO(data))
            else:
                total+=m.size;out.addfile(m,inp.extractfile(m))
            need(total<=LIMIT,'Snapshot size limit exceeded')
        need(set(fixes).issubset(seen),'Candidate file missing from snapshot')
        name='.pm-tools/bin/node';need(name not in seen,'Unexpected tool path collision')
        total+=len(node);need(total<=LIMIT,'Snapshot with Node exceeds 512 MiB')
        m=tarfile.TarInfo(name);m.mode=0o755;m.size=len(node);out.addfile(m,io.BytesIO(node))
    dst.seek(0)
    print(f'[PASS] Candidate overlay: {len(fixes)} source files; {total/1024**2:.1f} MiB incl. Node; no repository writes')

def network_ok(net,run):
    need(net.get('Internal') is True and net.get('EnableIPv6') is False and net.get('Driver')=='bridge' and net.get('Labels',{}).get(LABEL)==run,'Regression network identity/isolation mismatch')

def db_ok(db,net,run,image):
    h=db['HostConfig']; mounts=db.get('Mounts',[])
    need(db['Config'].get('Labels',{}).get(LABEL)==run and db['Image']==image and db['State']['Running'],'Regression DB identity mismatch')
    need(set(db['NetworkSettings']['Networks'])=={net} and not h.get('PortBindings') and not h.get('Privileged') and not h.get('Binds'),'Regression DB network or host access mismatch')
    need(all(m['Type']=='tmpfs' for m in mounts) and ('/var/lib/mysql' in (h.get('Tmpfs') or {}) or any(m['Destination']=='/var/lib/mysql' for m in mounts)),'Regression DB persistent mount detected')
    need('mysql_testing' in (db['NetworkSettings']['Networks'][net].get('Aliases') or []),'Regression DNS alias missing')

def classify(out,rc,n):
    lines=out.splitlines(); marks={'PASS: MIGRATION_GATE_EMPTY_SANDBOX',f'PASS: MIGRATE_FIRST {n}','PASS: MIGRATE_SECOND_LEDGER_UNCHANGED','PASS: C04_MIGRATIONS','PASS: RUNNER_GATE','PASS: C05_GATE_BEFORE_PHPUNIT','PASS: C05_PHPUNIT_BOOTSTRAP'}
    if not marks.issubset(lines) or any(x.startswith('BLOCKED:') for x in lines):return 'BLOCKED'
    if rc==0 and any(re.fullmatch(r'OK \(275 tests, \d+ assertions?\)',x.strip()) for x in lines) and any(re.fullmatch(r'PASS: NODE_RUNTIME v20\..+',x) for x in lines):return 'PASS'
    return 'REVIEW'

def self_test():
    assert select_extra('.env.example') and not select_extra('.env') and not select_extra('storage/app/file') and not select_extra('public/storage/x') and not select_extra('bootstrap/cache/config.php') and select_extra('tests/Feature/A.php')
    try:select_extra('../bad')
    except Stop:pass
    else:raise AssertionError('Traversal accepted')
    good='PASS: MIGRATION_GATE_EMPTY_SANDBOX\nPASS: MIGRATE_FIRST 122\nPASS: MIGRATE_SECOND_LEDGER_UNCHANGED\nPASS: C04_MIGRATIONS\nPASS: RUNNER_GATE\nPASS: C05_GATE_BEFORE_PHPUNIT\nPASS: C05_PHPUNIT_BOOTSTRAP\nPASS: NODE_RUNTIME v20.19.0\nOK (275 tests, 20 assertions)'
    assert classify(good,0,122)=='PASS' and classify(good,1,122)=='REVIEW' and classify(good.replace('PASS: RUNNER_GATE',''),0,122)=='BLOCKED' and classify(good+'\nBLOCKED: TEST',0,122)=='BLOCKED' and classify(good.replace('275 tests','0 tests'),0,122)=='REVIEW'
    assert '--debug --verbose' in SHELL and 'display_errors=stderr' in SHELL and 'log_errors=1' in SHELL
    assert 'register_shutdown_function' in BOOTSTRAP and 'pmTestingGuard();' in BOOTSTRAP
    assert SHELL.count('-d memory_limit=512M') == 1 and '-d memory_limit=-1' not in SHELL
    assert 'PHPUNIT_MEMORY_LIMIT' in BOOTSTRAP and 'memory_get_peak_usage(true)' in BOOTSTRAP
    assert FLOW_NEW in patch_candidate(APPROVAL,FLOW)
    assert SUMMARY in patch_candidate(DASHBOARD,DASH_OLD)
    assert SUMMARY in patch_candidate(MULTI,FLOW+'\n'+MULTI_OLD)
    for path in LOGOS:
        source="    if (!$dashboard_url) {\n        $dashboard_url = $user ? route('dashboard') : route('home');\n    }\n@endphp\n\n@if (config('adminlte.use_route_url', false))\n    @php( $dashboard_url = $dashboard_url ? route($dashboard_url) : '' )\n@else\n    @php( $dashboard_url = $dashboard_url ? url($dashboard_url) : '' )\n@endif"
        fixed=patch_candidate(path,source)
        assert fixed.count("route('home')")==1 and "} elseif (config(" in fixed and '@if' not in fixed
    try:patch_candidate(APPROVAL,'unrelated')
    except Stop:pass
    else:raise AssertionError('Missing anchor accepted')
    with tempfile.TemporaryFile() as src,tempfile.TemporaryFile() as dst:
        with tarfile.open(fileobj=src,mode='w') as t:
            m=tarfile.TarInfo('test.php');m.size=3;t.addfile(m,io.BytesIO(b'old'))
        overlay(src,dst,{'test.php':b'new'},b'node')
        with tarfile.open(fileobj=dst,mode='r:') as t:
            assert t.extractfile('test.php').read()==b'new' and t.getmember('.pm-tools/bin/node').mode==0o755
    assert classify(good.replace('PASS: NODE_RUNTIME v20.19.0',''),0,122)=='REVIEW'
    # Validate mount parser against both allowed and unsafe fixtures, independent of Docker.
    mounts = [
        ('tmpfs /work tmpfs rw,nosuid,nodev,relatime 0 0\n', True),
        ('tmpfs /work tmpfs rw,nosuid,nodev,noexec 0 0\n', False),
        ('tmpfs /work tmpfs rw,nodev 0 0\n', False),
        ('tmpfs /work tmpfs rw,nosuid 0 0\n', False),
        ('tmpfs /work tmpfs ro,nosuid,nodev 0 0\n', False),
        ('/dev/sda /work ext4 rw,nosuid,nodev 0 0\n', False),
        ('tmpfs /tmp tmpfs rw,nosuid,nodev 0 0\n', False),
        ('tmpfs /work tmpfs rw,nosuid,nodev 0 0\n'*2, False),
    ]
    for fixture,expected in mounts:
        result=subprocess.run(['awk',MOUNT_CHECK],input=fixture,text=True,capture_output=True)
        assert (result.returncode==0)==expected, fixture
    assert WORK_TMPFS=='/work:rw,exec,nosuid,nodev,size=805306368,mode=1777'
    assert MOUNT_CHECK in NODE_GATE and '__MOUNT_CHECK__' not in NODE_GATE
    assert SHELL.index('BLOCKED: WORK_MOUNT_FLAGS') < SHELL.index('scripts/c04-migration.php')
    assert SHELL.index('BLOCKED: NODE_RUNTIME') < SHELL.index('scripts/c04-migration.php')
    assert subprocess.run(['sh','-n'],input=SHELL,text=True,capture_output=True).returncode==0
    for path,fixture in ((APPROVAL,FLOW),(MULTI,FLOW+'\n'+MULTI_OLD)):
        fixed=patch_candidate(path,fixture)
        assert fixed.count("'evaluationFlows' => collect()") == 1
        assert fixed.count("'evaluationUsers' => collect()") == 1
    ctrl="'evaluationFlows' => $flows, 'evaluationUsers' => $users,"
    refs=['@json($evaluationFlows)','@json($evaluationUsers)']
    assert evaluation_contract(ctrl,refs)==['evaluationFlows','evaluationUsers']
    for badctrl,badrefs in [(ctrl.replace('evaluationUsers','otherUsers'),refs),(ctrl,refs[:1]),(ctrl+"'evaluationOffices' => $offices,",refs+['@json($evaluationOffices)'])]:
        try:evaluation_contract(badctrl,badrefs)
        except Stop:pass
        else:raise AssertionError('Unexpected evaluation contract accepted')
    print('PASS: original harness + 8 mount flag fixtures + shell syntax + R5 fixture/contract checks (no Docker/SQL/PHPUnit)')

def main():
    p=argparse.ArgumentParser(description=__doc__);g=p.add_mutually_exclusive_group();g.add_argument('--self-test',action='store_true');g.add_argument('--run',action='store_true');a=p.parse_args()
    if a.self_test:self_test();return
    os.umask(0o077);rt=local_runtime.initialize_child();root=rt.root
    here=Path(__file__).resolve().parent;migfile=checked(here/'partner-testing-migrations-r1.py',MIG_SHA);mig=runpy.run_path(str(migfile))
    paths={k:checked(here/k,v) for k,v in mig['HASHES'].items()};boot=paths['partner-testing-bootstrap.py'];lar=runpy.run_path(str(paths['partner-testing-laravel-guard.py']));raw=runpy.run_path(str(paths['partner-testing-guard.py']))['GUARD'];runner=runpy.run_path(str(paths['partner-testing-runner.py']))
    for rel,expected in [('scripts/testing-safety-guard.php',raw),('scripts/testing-laravel-guard.php',lar['PHP'])]:
        path=root/rel
        need(path.is_file() and not path.is_symlink() and not path.parent.is_symlink() and path.read_text()==expected,'Installed guard mismatch: '+rel)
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
        with tempfile.TemporaryFile() as f, tempfile.TemporaryFile() as patched:
            lar['snapshot'](root,f,raw);names,features=append_extra(f,root,mig,runner);mig['check_complete'](before,names)
            need(len(names)==122 and before_counts==(65,0,0,0),'Unexpected C04 migration inventory or object counts')
            need(len(features)==70,'Unexpected Feature test file count')
            nodeid=node_source()
            need(nodeid=='sha256:fb4cd12c85ee03686f6af5362a0b0d56d50c58a04632e6c0fb8363f609372293','Unexpected Node image ID')
            print('[PASS] Local Node image identity:',nodeid)
            print('[PASS] Committed Feature source; no candidate source overlay')
            if not a.run:
                print('PREVIEW: committed Feature suite; no Docker mutations or SQL writes.');return
            overlay(f,patched,{},get_node(nodeid))
            run=uuid.uuid4().hex[:12];net='pm-c05-net-'+run;dbname='pm-c05-db-'+run;job='pm-c05-feature-'+run
            netid=None;dbid=None;jobid=None;result=None
            # Always use generated, independent credentials; no existing DB passwords copied.
            user='pm_test_'+secrets.token_hex(6);password=secrets.token_hex(32)
            db_env={'MYSQL_DATABASE':'partner_management_testing','MYSQL_USER':user,'MYSQL_PASSWORD':password,'MYSQL_ROOT_PASSWORD':secrets.token_hex(32)}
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
                need(mig['counts'](db)==(0,0,0,0) and mig['sql'](db,'SELECT DATABASE()')=='partner_management_testing','Regression DB is not empty or identity mismatch')
                need(uid!=mig['sql'](original,'SELECT @@server_uuid'),'Scratch UUID equals C04')
                network_ok(inspect('network',netid),run);db_ok(inspect('container',dbid),net,run,mi)
                need(set(inspect('network',netid).get('Containers',{}))=={dbid},'Unexpected regression network member')
                envs={'APP_ENV':'testing','APP_KEY':'base64:'+base64.b64encode(secrets.token_bytes(32)).decode(),'APP_DEBUG':'false','DB_CONNECTION':'mysql','DB_HOST':'mysql_testing','DB_PORT':'3306','DB_DATABASE':'partner_management_testing','DB_USERNAME':user,'DB_PASSWORD':password,'CACHE_DRIVER':'array','SESSION_DRIVER':'array','QUEUE_CONNECTION':'sync','MAIL_MAILER':'array','LOG_CHANNEL':'stderr','TELESCOPE_ENABLED':'false','BCRYPT_ROUNDS':'4','PM_TEST_SANDBOX':'1','PM_TEST_DB_IP':ip,'PM_TEST_SERVER_UUID':uid,'FILESYSTEM_DRIVER':'local','FILESYSTEM_DISK':'local'}
                env=os.environ.copy();env.update(envs)
                cmd=['create','-i','--pull','never','--name',job,'--label',LABEL+'='+run,'--network',net,'--read-only','--user','82:82','--cap-drop','ALL','--security-opt','no-new-privileges:true','--tmpfs',WORK_TMPFS,'--tmpfs','/tmp:rw,nosuid,nodev,size=67108864,mode=1777','--entrypoint','sh']
                for k in envs:cmd+=['--env',k]
                jobid=d(*cmd,pi,'-c',SHELL,env=env)
                c=inspect('container',jobid);h=c['HostConfig'];need(c['Image']==pi and c['Config']['Labels'].get(LABEL)==run and h['ReadonlyRootfs'] and c['Config']['User']=='82:82' and 'ALL' in h['CapDrop'] and not h.get('Binds') and not h.get('PortBindings') and not h.get('Privileged') and set(c['NetworkSettings']['Networks'])=={net} and all(m['Type']=='tmpfs' for m in c['Mounts']),'Regression runner isolation mismatch')
                need(set((h.get('Tmpfs') or {}).get('/work','').split(','))==set(WORK_TMPFS.split(':',1)[1].split(',')), 'Requested workspace mount options differ')
                print('[PASS] Independent regression network, credentials, and empty tmpfs database',flush=True)
                print('Running Feature regression:',job,flush=True)
                patched.seek(0);result=subprocess.run([*local_runtime.docker_prefix(),'start','-a','-i',jobid],stdin=patched,capture_output=True,timeout=1800)
                out=result.stdout.decode(errors='replace');report=Path.home()/'testing-reports';report.mkdir(mode=0o700,exist_ok=True);need(not report.is_symlink(),'Unsafe report directory');log=report/('partner-feature-committed-'+run+'.log')
                with log.open('xb') as lf:lf.write(result.stdout+b'\n--- STDERR ---\n'+result.stderr)
                print('Private raw diagnostic report:',log)
                print('Review this report for Test ... started/ended, PHP_FATAL, and PHPUnit summary; redact secrets before sharing.')
                for line in out.splitlines():
                    if line.startswith(('DIAG: WORK_MOUNT ', 'DIAG: NODE_FILE_MODE=', 'BLOCKED:')) or re.fullmatch(r'PASS: (MIGRATION_GATE_EMPTY_SANDBOX|MIGRATE_FIRST \d+|MIGRATE_SECOND_LEDGER_UNCHANGED|C04_MIGRATIONS|RUNNER_GATE|C05_GATE_BEFORE_PHPUNIT|C05_PHPUNIT_BOOTSTRAP)',line) or re.fullmatch(r'PASS: NODE_RUNTIME v20\..+',line) or re.fullmatch(r'OK \(\d+ tests?, \d+ assertions?\)',line.strip()) or re.fullmatch(r'Tests: [0-9, A-Za-z:.]+',line.strip()):print(line)
                verdict=classify(out,result.returncode,len(names))
                stderr=result.stderr.decode(errors='replace')
                if verdict=='PASS' and ('DIAG: PHP_FATAL' in stderr or 'PHP Fatal error:' in stderr):verdict='REVIEW'
                for line in (out+'\n'+stderr).splitlines():
                    if re.fullmatch(r'DIAG: PHPUNIT_MEMORY_LIMIT=512M|DIAG: PHP_MEMORY limit=\S+ peak_bytes=\d+ allocated_peak_bytes=\d+',line):print(line)
                print('Feature regression result:',verdict,'exit',result.returncode)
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
            need(result is not None and verdict=='PASS','Feature regression not fully green; review private report, do not change tests blindly')
            print('PASS: C-05e Feature regression (275 tests) on committed baseline.')

if __name__=='__main__':
    try:main()
    except (Stop,local_runtime.Stop,OSError,ValueError,KeyError,TypeError,subprocess.TimeoutExpired,tarfile.TarError) as e:
        print('STOP:',str(e) if isinstance(e,(Stop,local_runtime.Stop)) else type(e).__name__,file=sys.stderr);sys.exit(2)
