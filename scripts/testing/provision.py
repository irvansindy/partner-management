#!/usr/bin/env python3
"""C05e.2b.1: verify an existing sandbox or provision a new local one. No reset path."""
import argparse, fcntl, ipaddress, json, os, re, runpy, stat, subprocess, sys, tempfile, uuid
from pathlib import Path
import consolidated
import local_runtime

HERE=Path(__file__).resolve().parent
PROJECT='partner-management-testing'
NETWORK=PROJECT+'_internal'
NODE_ID='sha256:fb4cd12c85ee03686f6af5362a0b0d56d50c58a04632e6c0fb8363f609372293'
LABEL='pm.provision.run'
EXPECTED_COUNTS=(65,0,0,0)

class Stop(RuntimeError): pass

def need(ok,msg):
    if not ok: raise Stop(msg)

def present(p): return p.exists() or p.is_symlink()

def private_file(p):
    s=p.lstat();need(stat.S_ISREG(s.st_mode) and s.st_uid==os.getuid() and not s.st_mode&0o077,'Unsafe private state: '+p.name)

def private_dir(p):
    s=p.lstat();need(stat.S_ISDIR(s.st_mode) and s.st_uid==os.getuid() and not s.st_mode&0o077,'Unsafe state directory')

def legacy_files(raw,lar,runner):
    return {'testing-safety-guard.php':raw.encode(),'testing-laravel-guard.php':lar['PHP'].encode(),'testing-runner.py':(HERE/'partner-testing-runner.py').read_bytes(),**{k:v.encode() for k,v in runner['WRAPPERS'].items()}}

def state_kind(file,state,legacy,containers,network,volumes):
    # Partial or orphaned installations are never repaired automatically.
    flags=[present(file),present(state),*(present(p) for p in legacy)]
    if not any(flags) and not containers and not network and not volumes:return 'fresh'
    need(all(flags) and bool(containers) and network and not volumes,'Partial or conflicting sandbox; preserve it, do not reset')
    return 'existing'

def verify_legacy(scripts,expected):
    need(scripts.is_dir() and not scripts.is_symlink(),'Unsafe scripts directory')
    for name,body in expected.items():
        path=scripts/name
        need(path.is_file() and not path.is_symlink() and path.read_bytes()==body,'Legacy C03 source mismatch: '+name)

def container_inventory(boot):
    d=boot['d'];ids=boot['ids']()
    names=set(d('ps','-a','--format','{{.Names}}').splitlines())
    expected={PROJECT+'-mysql_testing-1',PROJECT+'-test_runner-1'}
    # A foreign container using a reserved Compose name must also block provisioning.
    actual={boot['inspect']('container',cid)['Name'].lstrip('/') for cid in ids}
    need(actual==names.intersection(expected) and actual.issubset(expected),'Unexpected testing container name or label')
    network=NETWORK in d('network','ls','--format','{{.Name}}').splitlines()
    volumes=d('volume','ls','-q','--filter','label=com.docker.compose.project='+PROJECT).splitlines()
    return ids,network,volumes

def verify_complete(boot,mig,file,state,names):
    private_dir(state)
    for name in ('sandbox.env','baseline.json'):private_file(state/name)
    need(file.is_file() and not file.is_symlink(),'Unsafe test Compose file')
    boot['verify'](file,state/'sandbox.env',state)
    db=boot['inspect']('container',PROJECT+'-mysql_testing-1')
    mig['check_complete'](mig['ledger'](db),names)
    need(mig['counts'](db)==EXPECTED_COUNTS,'C04 object counts differ')
    print('PASS: Existing sandbox C02/C04 verified (122 migrations, 65 tables); no schema writes')

def migration(boot,mig,file,state,names,archive,rt):
    d=boot['d'];inspect=boot['inspect']
    boot['verify'](file,state/'sandbox.env',state)
    db=inspect('container',PROJECT+'-mysql_testing-1');r=inspect('container',PROJECT+'-test_runner-1')
    ip=str(ipaddress.IPv4Address(db['NetworkSettings']['Networks'][NETWORK]['IPAddress']))
    uid=mig['sql'](db,'SELECT @@server_uuid');need(str(uuid.UUID(uid))==uid,'Invalid sandbox UUID')
    need(mig['sql'](db,'SELECT DATABASE()')==boot['DATABASE'] and mig['counts'](db)==(0,0,0,0),'Sandbox not empty or incorrect database')
    rawenv=dict(x.split('=',1) for x in r['Config']['Env'] if '=' in x)
    keys=('APP_ENV','APP_KEY','APP_DEBUG','DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','CACHE_DRIVER','SESSION_DRIVER','QUEUE_CONNECTION','MAIL_MAILER','LOG_CHANNEL','TELESCOPE_ENABLED')
    envs={k:rawenv[k] for k in keys};envs.update(PM_TEST_SANDBOX='1',PM_TEST_DB_IP=ip,PM_TEST_SERVER_UUID=uid,FILESYSTEM_DRIVER='local',FILESYSTEM_DISK='local')
    env={**os.environ,**envs};run=uuid.uuid4().hex[:12];name='pm-c04-provision-'+run
    cmd=['create','-i','--pull','never','--name',name,'--label',LABEL+'='+run,'--network',NETWORK,'--read-only','--user','82:82','--cap-drop','ALL','--security-opt','no-new-privileges:true','--tmpfs','/work:rw,nosuid,nodev,size=805306368,mode=1777','--tmpfs','/tmp:rw,nosuid,nodev,size=67108864,mode=1777','--entrypoint','sh']
    for k in envs:cmd+=['--env',k]
    rt.verify();boot['verify'](file,state/'sandbox.env',state)
    need(mig['sql'](db,'SELECT @@server_uuid')==uid and mig['counts'](db)==(0,0,0,0),'Sandbox changed before launch')
    cid=boot['call']([*local_runtime.docker_prefix(),*cmd,r['Image'],'-c',mig['SHELL']],env=env,timeout=60).strip()
    need(re.fullmatch(r'[a-f0-9]{64}',cid) is not None,'Invalid migration container ID')
    try:
        c=inspect('container',cid);h=c['HostConfig']
        need(c['Image']==r['Image'] and c['Config']['Labels'].get(LABEL)==run and not c['State']['Running'] and h['ReadonlyRootfs'] and c['Config']['User']=='82:82' and 'ALL' in h['CapDrop'] and not h.get('Binds') and not h.get('PortBindings') and not h.get('Privileged') and set(c['NetworkSettings']['Networks'])=={NETWORK} and all(m['Type']=='tmpfs' for m in c['Mounts']),'Migration runner isolation mismatch')
        need(set(inspect('network',NETWORK).get('Containers') or {})=={db['Id'],r['Id']},'Unexpected active network member before migration')
        archive.seek(0);result=subprocess.run([*local_runtime.docker_prefix(),'start','-a','-i',cid],stdin=archive,capture_output=True,timeout=900)
        reports=Path.home()/'testing-reports';reports.mkdir(mode=0o700,exist_ok=True);need(not reports.is_symlink(),'Unsafe report directory')
        log=reports/('partner-c04-provision-'+run+'.log')
        with log.open('xb') as f:f.write(result.stdout+b'\n--- STDERR ---\n'+result.stderr)
        print('Private migration report:',log)
        out=result.stdout.decode(errors='replace')
        for line in out.splitlines():
            if re.fullmatch(r'PASS: (MIGRATION_GATE_EMPTY_SANDBOX|MIGRATE_FIRST [0-9]+|MIGRATE_SECOND_LEDGER_UNCHANGED|C04_MIGRATIONS)',line) or re.fullmatch(r'BLOCKED: [A-Z_]+ [A-Z_]+(?: SQLSTATE=[A-Z0-9]{5})?',line):print(line)
        mig['check_output'](out,result.returncode,len(names))
    finally:
        c=inspect('container',cid);need(c['Config']['Labels'].get(LABEL)==run,'Migration cleanup identity mismatch; preserve container')
        if c['State']['Running']:d('stop','-t','15',cid,timeout=30)
        d('rm',cid)
    verify_complete(boot,mig,file,state,names)
    rt.verify()

def self_test():
    with tempfile.TemporaryDirectory() as tmp:
        p=Path(tmp);f=p/'compose';s=p/'state';legacy=[p/'guard']
        assert state_kind(f,s,legacy,[],False,[])=='fresh'
        def rejects(fn):
            try:fn()
            except Stop:return
            raise AssertionError('Unsafe state accepted')
        rejects(lambda:state_kind(f,s,legacy,['foreign'],False,[]))
        rejects(lambda:state_kind(f,s,legacy,[],True,[]))
        rejects(lambda:state_kind(f,s,legacy,[],False,['volume']))
        f.write_text('file');rejects(lambda:state_kind(f,s,legacy,[],False,[]))
        s.mkdir(mode=0o700);legacy[0].write_bytes(b'guard')
        assert state_kind(f,s,legacy,['db','runner'],True,[])=='existing'
        rejects(lambda:state_kind(f,s,legacy,['db','runner'],True,['volume']))
        private_dir(s);f.chmod(0o600);private_file(f);f.chmod(0o644);rejects(lambda:private_file(f))
        f.unlink();f.symlink_to(legacy[0]);rejects(lambda:private_file(f))
        verify_legacy(p,{'guard':b'guard'});rejects(lambda:verify_legacy(p,{'guard':b'different'}))
    print('PASS: provisioning state, partial install, reserved resources, private permissions and legacy identity checks (no Docker)')

def main():
    p=argparse.ArgumentParser(description=__doc__);g=p.add_mutually_exclusive_group();g.add_argument('--self-test',action='store_true');g.add_argument('--apply',action='store_true');p.add_argument('--commit');a=p.parse_args()
    os.umask(0o077);consolidated.manifest()
    if a.self_test:self_test();return
    rt=local_runtime.initialize(a.commit);root=rt.root
    need(HERE==root/'scripts/testing','Use repository-local provisioning entry point')
    boot=runpy.run_path(str(HERE/'partner-testing-bootstrap.py'));mig=runpy.run_path(str(HERE/'partner-testing-migrations-r1.py'));lar=runpy.run_path(str(HERE/'partner-testing-laravel-guard.py'));raw=runpy.run_path(str(HERE/'partner-testing-guard.py'))['GUARD'];runner=runpy.run_path(str(HERE/'partner-testing-runner.py'))
    for name,digest in mig['HASHES'].items():mig['checked'](HERE/name,digest)
    scripts=root/'scripts';expected=legacy_files(raw,lar,runner);file=root/'docker-compose.test.yml';state=Path.home()/'.local/state'/PROJECT
    need(scripts.is_dir() and not scripts.is_symlink(),'Unsafe scripts directory')
    names,files=mig['archive_migrations']();need(len(names)==122,'Unexpected migration inventory')
    need(not mig['call'](['git','ls-tree','-r','--name-only','HEAD','--','database/schema']).strip(),'Tracked schema dump requires review')
    kind=state_kind(file,state,[scripts/n for n in expected],*container_inventory(boot))
    if kind=='existing':
        need(not a.apply,'Existing sandbox: --apply is forbidden; use preview/verify')
        verify_legacy(scripts,expected);private_dir(state)
        fd=os.open(state/'migration-c04.lock',os.O_RDWR|os.O_CREAT|os.O_NOFOLLOW,0o600)
        with os.fdopen(fd,'w') as lock:
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB);verify_complete(boot,mig,file,state,names)
        print('PASS: C05e.2b.1 existing sandbox verification; no provisioning required');return
    b=boot['baseline']();mi=boot['image_id']('mysql:8.0');pi=boot['image_id']('partner-management-partner_php:latest')
    need(mi==boot['inspect']('container','shared_mysql')['Image'] and pi==boot['inspect']('container','partner_php')['Image'],'Local image tag differs from development runtime')
    node=boot['inspect']('image','node:20-alpine');need(node['Id']==NODE_ID and node.get('Os')=='linux' and not node.get('Config',{}).get('Volumes'),'Approved Node image missing or different; no automatic pull')
    print('PASS: Reviewed local PHP/MySQL tags and approved Node image')
    with tempfile.TemporaryDirectory(prefix='pm-provision-preview-') as t:
        f=Path(t)/'compose.yml';e=Path(t)/'sandbox.env';boot['write_new'](f,boot['COMPOSE']);boot['write_new'](e,boot['secrets_text']());boot['check_config'](json.loads(boot['compose'](f,e,'config','--format','json')))
    with tempfile.TemporaryFile() as archive:
        lar['snapshot'](root,archive,raw);mig['append'](archive,names,files)
        print('PASS: Fresh sandbox and migration snapshot preview; 122 migrations, no application .env')
        if not a.apply:
            print('PREVIEW: C05e.2b.1 fresh provision; no persistent files, containers or SQL writes');return
        rt.verify();consolidated.manifest()
        need(state_kind(file,state,[scripts/n for n in expected],*container_inventory(boot))=='fresh','Sandbox appeared before provisioning')
        need(boot['baseline']()==b and boot['image_id']('mysql:8.0')==mi and boot['image_id']('partner-management-partner_php:latest')==pi,'Runtime changed before provisioning')
        state.parent.mkdir(parents=True,exist_ok=True);need(not state.parent.is_symlink(),'Unsafe state parent');state.mkdir(mode=0o700)
        fd=os.open(state/'migration-c04.lock',os.O_RDWR|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600)
        with os.fdopen(fd,'w') as lock:
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            boot['write_new'](state/'sandbox.env',boot['secrets_text']());boot['write_new'](state/'baseline.json',json.dumps({'development':b,'mysql_image':mi,'php_image':pi},indent=2)+'\n');boot['write_new'](file,boot['COMPOSE'])
            for n,body in expected.items():
                boot['write_new'](scripts/n,body.decode());(scripts/n).chmod(0o700 if n.endswith(('.py','.sh')) else 0o600)
            verify_legacy(scripts,expected)
            boot['check_config'](json.loads(boot['compose'](file,state/'sandbox.env','config','--format','json')))
            ids,net,vols=container_inventory(boot);need(not ids and not net and not vols,'Testing resources appeared before startup')
            need(boot['image_id']('mysql:8.0')==mi and boot['image_id']('partner-management-partner_php:latest')==pi,'Image tag changed before startup')
            boot['compose'](file,state/'sandbox.env','up','-d','--no-build','--pull','never','--no-recreate',timeout=120)
            migration(boot,mig,file,state,names,archive,rt)
    print('PASS: C05e.2b.1 fresh local sandbox provisioned; original development unchanged')

if __name__=='__main__':
    try:main()
    except Exception as e:
        print('STOP:',str(e) if isinstance(e,(Stop,local_runtime.Stop)) else type(e).__name__,file=sys.stderr)
        print('No reset or automatic retry. Preserve existing state and reports.',file=sys.stderr);sys.exit(2)
