#!/usr/bin/env python3
"""C-04 ThinkPad pilot r1. Exact metadata exclusion; --apply migrates EMPTY sandbox only."""
import local_runtime
import argparse, fcntl, hashlib, io, ipaddress, json, os, re, runpy, subprocess, sys, tarfile, tempfile, uuid
from pathlib import Path

HASHES = {
    'partner-testing-bootstrap.py': '54a0a5a62593c2d2c754700d3c04ef4b76faa52a843d710a93838f3c60ff5ccf',
    'partner-testing-guard.py': '503fefc010d64ba8e702295cc47d20f0b524009ef7b4b4b344619f4ba8201163',
    'partner-testing-laravel-guard.py': 'c72d04b8c55df3489c931c3ba1a184d08d94d2bf09539583edb318f8687695f2',
    'partner-testing-runner.py': '8685cf59512fa2159126057722952ddc7335521305af4cd70613cf01716ececa',
}
PROJECT = 'partner-management-testing'
NETWORK = PROJECT + '_internal'
DB = 'partner_management_testing'
PAT = re.compile(r'[A-Za-z0-9_]+\Z')
COUNTS = "SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()), (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()), (SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()), (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE())"
LEDGER = 'SELECT migration,batch FROM migrations ORDER BY migration,batch'
PHP = r'''<?php
// Runs only inside a disposable, network-isolated snapshot.
$phase = 'GUARD';
try {
    $root = '/work/snapshot';
    require_once $root.'/scripts/testing-safety-guard.php';
    require_once $root.'/scripts/testing-laravel-guard.php';
    $raw = pmTestingGuard();
    pmTestingRequire(!file_exists($root.'/.env') && !file_exists($root.'/.env.testing'), 'SNAPSHOT_ENV');
    pmTestingRequire(!file_exists($root.'/bootstrap/cache/config.php'), 'SNAPSHOT_CACHE');
    $counts = "SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()), (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()), (SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()), (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE())";
    $pdo = new PDO('mysql:host='.pmTestingEnv('PM_TEST_DB_IP').';port=3306;dbname=partner_management_testing', pmTestingEnv('DB_USERNAME'), pmTestingEnv('DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    pmTestingRequire(array_map('intval',$pdo->query($counts)->fetch(PDO::FETCH_NUM)) === [0,0,0,0], 'DATABASE_NOT_EMPTY');
    $pdo = null;
    require_once $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $checked = false;
    $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        function ($application) use ($root, &$checked) {
            pmTestingLaravelConfig($application, $root);
            $checked = true;
        });
    $kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    pmTestingRequire($checked, 'BOOTSTRAP_CALLBACK_MISSING');
    $validate = function () use ($app,$root,$raw) {
        pmTestingLaravelConfig($app,$root);
        pmTestingRequire($app['config']->get('database.migrations') === 'migrations', 'MIGRATION_TABLE');
        $conn = $app->make('db')->connection('mysql');
        pmTestingMysqlConfig($conn->getConfig());
        $row = (array)$conn->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid');
        pmTestingRequire($row['db'] === $raw['db'] && $row['account'] === $raw['account'] && $row['uuid'] === $raw['uuid'], 'LARAVEL_DB_IDENTITY');
        return $conn;
    };
    $conn = $validate();
    pmTestingRequire(array_map('intval',$conn->getPdo()->query($counts)->fetch(PDO::FETCH_NUM)) === [0,0,0,0], 'DATABASE_NOT_EMPTY_AFTER_BOOTSTRAP');
    $expected = json_decode(file_get_contents($root.'/scripts/c04-expected.json'),true,512,JSON_THROW_ON_ERROR);
    pmTestingRequire(is_array($expected) && count($expected)>0, 'MIGRATION_INVENTORY');
    $ledger = function () use ($validate, $expected) {
        $conn = $validate();
        $rows = $conn->select('SELECT migration,batch FROM migrations ORDER BY migration,batch');
        $names = []; $batches = [];
        foreach ($rows as $row) { $names[]=$row->migration; $batches[]=(int)$row->batch; }
        sort($names,SORT_STRING);
        pmTestingRequire($names === $expected && min($batches)>0, 'LEDGER_MISMATCH');
        return $rows;
    };
    echo "PASS: MIGRATION_GATE_EMPTY_SANDBOX\n";
    $phase = 'MIGRATE_FIRST';
    $args = ['--database'=>'mysql','--path'=>['database/migrations'],'--force'=>true,'--no-interaction'=>true];
    $output = new \Symfony\Component\Console\Output\BufferedOutput();
    $exit = $kernel->call('migrate',$args,$output);
    // Do not emit raw Laravel output: exceptions may include SQL and credentials.
    pmTestingRequire($exit === 0,'MIGRATE_FIRST_EXIT');
    $rows = $ledger();
    echo 'PASS: MIGRATE_FIRST '.count($rows)."\n";
    $phase = 'MIGRATE_SECOND';
    $before = $validate()->getPdo()->query($counts)->fetch(PDO::FETCH_NUM);
    $output2 = new \Symfony\Component\Console\Output\BufferedOutput();
    $exit = $kernel->call('migrate',$args,$output2);
    pmTestingRequire($exit === 0,'MIGRATE_SECOND_EXIT');
    pmTestingRequire(json_encode($rows) === json_encode($ledger()),'LEDGER_CHANGED');
    pmTestingRequire($before === $validate()->getPdo()->query($counts)->fetch(PDO::FETCH_NUM),'OBJECT_COUNTS_CHANGED');
    echo "PASS: MIGRATE_SECOND_LEDGER_UNCHANGED\nPASS: C04_MIGRATIONS\n";
} catch (Throwable $e) {
    $reason = $e->getMessage();
    if (!preg_match('/^[A-Z][A-Z0-9_]{1,95}$/D',$reason)) $reason='EXCEPTION';
    $extra = '';
    for ($x=$e; $x !== null; $x=$x->getPrevious()) {
        if (preg_match('/SQLSTATE\[([A-Z0-9]{5})\]/',$x->getMessage(),$m)) { $extra=' SQLSTATE='.$m[1]; break; }
    }
    echo 'BLOCKED: '.$phase.' '.$reason.$extra."\n";
    exit(42);
}
'''
SHELL = '''set -eu
umask 077
mkdir /work/snapshot
cd /work/snapshot
tar -xf -
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
exec php -d display_errors=0 -d log_errors=0 scripts/c04-migration.php
'''
class Stop(Exception): pass
def need(ok,msg):
    if not ok: raise Stop(msg)
def call(args,timeout=60):
    p=subprocess.run(args,capture_output=True,timeout=timeout)
    need(p.returncode==0, f'{args[0]} exit {p.returncode}; raw output withheld')
    return p.stdout

def d(*args): return call([*local_runtime.docker_prefix(),*args]).decode().strip()
def inspect(kind,name): return json.loads(d(kind,'inspect',name))[0]
def checked(path,sha):
    need(path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest()==sha, 'Missing/changed dependency: '+path.name)
    return path

def archive_migrations():
    data=call(['git','archive','--format=tar','HEAD','--','database/migrations'],timeout=90)
    with tarfile.open(fileobj=io.BytesIO(data),mode='r:') as t:
        return read_migrations(t)

def read_migrations(t):
    names=[]; files={}; total=0; seen=set()
    # Exact, non-executable repository metadata only. Never copy these to runner.
    metadata={'database/migrations/.gitignore','database/migrations/.gitkeep'}
    for m in t:
        p=Path(m.name)
        detail=f'{m.name!r} (tar type={m.type!r})'
        need(not p.is_absolute() and '..' not in p.parts and m.name==p.as_posix()
             and (m.name=='database' or p.parts[:2]==('database','migrations')),
             'Unsafe migration archive path: '+detail)
        need(m.name not in seen,'Duplicate migration archive entry: '+detail)
        seen.add(m.name)
        if m.name in metadata:
            need(m.type in (tarfile.REGTYPE,tarfile.AREGTYPE),
                 'Unsupported migration metadata entry: '+detail)
            print('[PASS] Skipped repository metadata:',m.name)
            continue
        need(not any(x.startswith('.') for x in p.parts),
             'Unsupported hidden migration archive entry: '+detail)
        if m.isdir(): continue
        need(m.type in (tarfile.REGTYPE,tarfile.AREGTYPE) and len(p.parts)>=3,
             'Unsupported migration archive entry: '+detail)
        total+=m.size;need(total<=32*1024**2,'Migration archive too large')
        stream=t.extractfile(m)
        need(stream is not None,'Unreadable migration archive entry: '+detail)
        files[m.name]=stream.read()
        if len(p.parts)==3 and p.suffix=='.php' and '_' in p.stem:
            need(PAT.fullmatch(p.stem),'Unexpected migration filename: '+detail);names.append(p.stem)
    need(names and len(set(names))==len(names),'Missing/duplicate migration inventory')
    return sorted(names),files

def sql(db,query):
    # Always connect over the exact inspected sandbox container's own socket.
    return d('exec',db['Id'],'sh','-c','MYSQL_PWD="$MYSQL_PASSWORD" mysql --protocol=socket -u "$MYSQL_USER" "$MYSQL_DATABASE" -N -B -e "$1"','c04',query)

def counts(db):
    vals=sql(db,COUNTS).split('\t');need(len(vals)==4 and all(x.isdecimal() for x in vals),'Invalid object count')
    return tuple(map(int,vals))

def parse_ledger(text):
    rows=[]
    for line in text.splitlines():
        cols=line.split('\t');need(len(cols)==2 and PAT.fullmatch(cols[0]) and cols[1].isdecimal() and int(cols[1])>0,'Unexpected migration ledger')
        rows.append((cols[0],int(cols[1])))
    need(len({x[0] for x in rows})==len(rows),'Duplicate migration records')
    return sorted(rows)

def ledger(db):
    if sql(db,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='migrations'")=='0': return []
    return parse_ledger(sql(db,LEDGER))

def check_complete(rows,expected):
    need([r[0] for r in rows]==expected,'Migration ledger differs from Git inventory')

def append(f,names,files):
    f.seek(0)
    with tarfile.open(fileobj=f,mode='a') as t:
        existing={m.name for m in t.getmembers()}; size=sum(m.size for m in t.getmembers())
        extra={**files,'scripts/c04-migration.php':PHP.encode(),'scripts/c04-expected.json':json.dumps(names).encode()}
        need(not existing.intersection(extra),'Duplicate snapshot entry')
        need(size+sum(map(len,extra.values()))<=512*1024**2,'Snapshot exceeds 512 MiB')
        for name,data in extra.items():
            m=tarfile.TarInfo(name);m.mode=0o644;m.size=len(data);t.addfile(m,io.BytesIO(data))
    f.seek(0)

def check_output(out,rc,n):
    expected={'PASS: MIGRATION_GATE_EMPTY_SANDBOX',f'PASS: MIGRATE_FIRST {n}','PASS: MIGRATE_SECOND_LEDGER_UNCHANGED','PASS: C04_MIGRATIONS'}
    need(rc==0 and expected.issubset(out.splitlines()) and not any(x.startswith('BLOCKED:') for x in out.splitlines()),'Migration execution incomplete; review sanitized evidence')

def self_test():
    # Eight synthetic checks; no Docker, Laravel or SQL invoked.
    def reject(fn):
        try: fn()
        except Stop: return
        raise AssertionError('Unsafe fixture accepted')
    def fixture(name):
        f=io.BytesIO()
        with tarfile.open(fileobj=f,mode='w') as t:
            m=tarfile.TarInfo(name);m.size=1;t.addfile(m,io.BytesIO(b'x'))
        f.seek(0)
        with tarfile.open(fileobj=f) as t:return read_migrations(t)
    names,files=fixture('database/migrations/2026_01_01_000000_create_a.php');need(len(names)==1,'Inventory')
    reject(lambda:fixture('database/migrations/../../.env'))
    reject(lambda:fixture('database/migrations/.env.php'))
    rows=parse_ledger(names[0]+'\t1');check_complete(rows,names)
    reject(lambda:parse_ledger(names[0]+'\t1\n'+names[0]+'\t1'))
    reject(lambda:check_complete([],names))
    out='PASS: MIGRATION_GATE_EMPTY_SANDBOX\nPASS: MIGRATE_FIRST 1\nPASS: MIGRATE_SECOND_LEDGER_UNCHANGED\nPASS: C04_MIGRATIONS'
    check_output(out,0,1);reject(lambda:check_output(out,42,1))
    with tempfile.TemporaryFile() as f:
        with tarfile.open(fileobj=f,mode='w'):pass
        append(f,names,files)
        with tarfile.open(fileobj=f) as t:need('scripts/c04-migration.php' in t.getnames(),'Missing migration gate')
    print('PASS: 8 local migration harness checks (no Docker/SQL/Laravel)')
    # Regression coverage: metadata is skipped; all other hidden and special
    # entries remain fail-closed. No repository, Docker, SQL or PHP calls.
    base='database/migrations/2026_01_01_000000_create_a.php'
    def archive_fixture(entries):
        f=io.BytesIO()
        with tarfile.open(fileobj=f,mode='w') as t:
            for name,kind in [(base,tarfile.REGTYPE),*entries]:
                m=tarfile.TarInfo(name);m.type=kind
                if kind==tarfile.REGTYPE:
                    m.size=1;t.addfile(m,io.BytesIO(b'x'))
                else:
                    if kind in (tarfile.SYMTYPE,tarfile.LNKTYPE):m.linkname=base
                    t.addfile(m)
        f.seek(0)
        with tarfile.open(fileobj=f) as t:return read_migrations(t)
    for meta in ('.gitignore','.gitkeep'):
        n,fs=archive_fixture([('database/migrations/'+meta,tarfile.REGTYPE)])
        need(n==names and set(fs)=={base},'Metadata was not excluded')
    reject(lambda:archive_fixture([('database/migrations/.env',tarfile.REGTYPE)]))
    reject(lambda:archive_fixture([('database/migrations/.hidden',tarfile.DIRTYPE)]))
    reject(lambda:archive_fixture([('database/migrations/.gitignore',tarfile.SYMTYPE)]))
    reject(lambda:archive_fixture([('database/migrations/linked.php',tarfile.LNKTYPE)]))
    reject(lambda:archive_fixture([(base,tarfile.REGTYPE)]))
    reject(lambda:archive_fixture([('database/migrations/../outside.php',tarfile.REGTYPE)]))
    print('PASS: 8 archive regression checks (exact metadata skip; unsafe entries rejected)')

if __name__=='__main__':
    if sys.argv[1:]==['--self-test']: self_test()
    else: sys.exit('STOP: helper only; use consolidated.py')
