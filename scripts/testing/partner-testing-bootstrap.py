#!/usr/bin/env python3
"""C-02: prepare an isolated MySQL/PHP sandbox; never bootstrap Laravel or run PHPUnit."""
import local_runtime
import argparse
import base64
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
import time

PROJECT = 'partner-management-testing'
NETWORK = PROJECT + '_internal'
DB = 'mysql_testing'
RUNNER = 'test_runner'
DATABASE = 'partner_management_testing'
COMPOSE = '''name: partner-management-testing
services:
  mysql_testing:
    image: mysql:8.0
    environment:
      MYSQL_DATABASE: partner_management_testing
      MYSQL_USER: ${TEST_DB_USER:?testing user required}
      MYSQL_PASSWORD: ${TEST_DB_PASSWORD:?testing password required}
      MYSQL_ROOT_PASSWORD: ${TEST_ROOT_PASSWORD:?testing root password required}
    tmpfs:
      - /var/lib/mysql:size=1073741824
    networks: [internal]
    restart: 'no'
  test_runner:
    image: partner-management-partner_php:latest
    entrypoint: [sh, -c, 'exec tail -f /dev/null']
    user: '82:82'
    read_only: true
    cap_drop: [ALL]
    security_opt: ['no-new-privileges:true']
    environment:
      APP_ENV: testing
      APP_KEY: ${TEST_APP_KEY:?testing key required}
      APP_DEBUG: 'false'
      DB_CONNECTION: mysql
      DB_HOST: mysql_testing
      DB_PORT: '3306'
      DB_DATABASE: partner_management_testing
      DB_USERNAME: ${TEST_DB_USER:?testing user required}
      DB_PASSWORD: ${TEST_DB_PASSWORD:?testing password required}
      CACHE_DRIVER: array
      SESSION_DRIVER: array
      QUEUE_CONNECTION: sync
      MAIL_MAILER: array
      LOG_CHANNEL: stderr
      TELESCOPE_ENABLED: 'false'
    tmpfs:
      - /tmp:size=67108864,mode=1777
    networks: [internal]
    restart: 'no'
networks:
  internal:
    driver: bridge
    internal: true
    enable_ipv6: false
'''
PROBE = r'''
try {
    if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== 'mysql_testing' ||
        getenv('DB_DATABASE') !== 'partner_management_testing' ||
        !preg_match('/^pm_test_[a-f0-9]{12}$/D', getenv('DB_USERNAME'))) exit(10);
    $pdo = new PDO('mysql:host=mysql_testing;port=3306;dbname=partner_management_testing', getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_TIMEOUT=>3, PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $row = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@server_uuid AS uuid, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
    echo json_encode($row, JSON_THROW_ON_ERROR);
} catch (Throwable $e) { exit(11); }
'''
NET_PROBE = r'''
$routes = @file('/proc/net/route', FILE_IGNORE_NEW_LINES);
if (!$routes) exit(10);
foreach (array_slice($routes, 1) as $line) {
    $parts = preg_split('/\s+/', trim($line));
    if (($parts[1] ?? '') === '00000000') exit(11);
}
// No connection attempt to an existing database: only inspect the route table.
if (gethostbyname('mysql_testing') !== ($argv[1] ?? '')) exit(12);
echo 'No IPv4 default route; MySQL DNS matches inspected test container IP.';
'''

class Stop(Exception): pass

def require(condition, message):
    if not condition: raise Stop(message)

def call(args, *, timeout=40, env=None):
    try:
        p = subprocess.run(args, text=True, capture_output=True, timeout=timeout, env=env)
    except (OSError, subprocess.TimeoutExpired):
        raise Stop(f'Command unavailable/timed out: {args[0]}') from None
    if p.returncode:
        # Deliberately omit command arguments, stderr and raw config; may contain secrets.
        raise Stop(f'Command failed: {args[0]} (exit {p.returncode}); raw output withheld')
    return p.stdout

def d(*args, timeout=40): return call([*local_runtime.docker_prefix(), *args], timeout=timeout)
def inspect(kind, name): return json.loads(d(kind, 'inspect', name))[0]
def image_id(name): return inspect('image',name)['Id']
def ids(): return d('ps','-aq','--no-trunc','--filter',f'label=com.docker.compose.project={PROJECT}').split()
def compose(file, envfile, *args, timeout=40):
    env = os.environ.copy()
    # Prevent host variables from overriding generated credentials or Compose settings.
    for k in list(env):
        if k.startswith(('TEST_', 'COMPOSE_')): env.pop(k)
    env['COMPOSE_REMOVE_ORPHANS']='0'
    return call([*local_runtime.docker_prefix(),'compose','--project-directory',str(Path.cwd()),'-p',PROJECT,'--env-file',str(envfile),'-f',str(file),*args],timeout=timeout,env=env)

def check_config(c):
    require(c.get('name') == PROJECT, 'Unexpected Compose project')
    services=c.get('services',{})
    require(set(services)=={DB,RUNNER},'Unexpected testing services')
    nets=c.get('networks',{})
    require(set(nets)=={'internal'} and nets['internal'].get('internal') is True and not nets['internal'].get('external') and not nets['internal'].get('enable_ipv6') and nets['internal'].get('driver')=='bridge' and nets['internal'].get('name')==NETWORK,'Network contract mismatch')
    require(not c.get('volumes') and not c.get('secrets') and not c.get('configs'),'Unexpected shared resources')
    for s in services.values():
        require(set(s.get('networks') or {})=={'internal'},'Unexpected service network')
        require(not any(s.get(x) for x in ('ports','network_mode','extra_hosts','privileged','devices','volumes_from','pid','ipc','build','volumes','cap_add','links','external_links','env_file','container_name')),'Unsafe service option')
    db,r=services[DB],services[RUNNER]
    require(db.get('image')=='mysql:8.0' and r.get('image')=='partner-management-partner_php:latest','Unexpected images')
    require(any(str(x).split(':')[0]=='/var/lib/mysql' for x in db.get('tmpfs',[])),'MySQL tmpfs missing')
    require(r.get('read_only') is True and r.get('user')=='82:82' and 'ALL' in r.get('cap_drop',[]),'Runner isolation missing')
    re,de=r['environment'],db['environment']
    require(all(re.get(k)==v for k,v in {'APP_ENV':'testing','DB_CONNECTION':'mysql','DB_HOST':DB,'DB_DATABASE':DATABASE,'CACHE_DRIVER':'array','SESSION_DRIVER':'array','QUEUE_CONNECTION':'sync','MAIL_MAILER':'array'}.items()),'Testing environment mismatch')
    require(de.get('MYSQL_DATABASE')==DATABASE and re.get('DB_USERNAME')==de.get('MYSQL_USER') and re.get('DB_PASSWORD')==de.get('MYSQL_PASSWORD') and re.get('DB_PASSWORD') and de.get('MYSQL_ROOT_PASSWORD') and re['DB_PASSWORD']!=de['MYSQL_ROOT_PASSWORD'] and 'MYSQL_ROOT_PASSWORD' not in re,'Credential contract mismatch')

def check_runtime(db,r,n):
    expected={db['Id'],r['Id']}
    require(n.get('Internal') is True and n.get('Driver')=='bridge' and not n.get('EnableIPv6') and set(n.get('Containers') or {})==expected,'Network runtime membership mismatch')
    for c,service in ((db,DB),(r,RUNNER)):
        label=c['Config']['Labels']; h=c['HostConfig']
        require(label.get('com.docker.compose.project')==PROJECT and label.get('com.docker.compose.service')==service and c['State']['Running'],'Unexpected container identity/state')
        require(set(c['NetworkSettings']['Networks'])=={NETWORK},'Unexpected runtime network')
        require(not h.get('Privileged') and not h.get('PortBindings') and not h.get('ExtraHosts') and not h.get('Binds') and not h.get('Devices') and not h.get('VolumesFrom') and all(m.get('Type')=='tmpfs' for m in c.get('Mounts',[])),'Unsafe runtime mount/access')
    require('/var/lib/mysql' in (db['HostConfig'].get('Tmpfs') or {}) or any(m.get('Type')=='tmpfs' and m.get('Destination')=='/var/lib/mysql' for m in db.get('Mounts',[])),'Runtime MySQL tmpfs missing')
    require(r['HostConfig'].get('ReadonlyRootfs') is True and 'ALL' in (r['HostConfig'].get('CapDrop') or []) and r['Config'].get('User')=='82:82','Runner runtime isolation mismatch')

def baseline():
    out={}
    for name in ('shared_mysql','partner_php','partner_nginx'):
        c=inspect('container',name)
        require(c['State']['Running'],f'{name} not running')
        out[name]=[c['Id'],c['State']['StartedAt']]
        if name=='shared_mysql':
            require(c['State'].get('Health',{}).get('Status')=='healthy','Development MySQL unhealthy')
            require(any(m.get('Name')=='shared-infra_mysql_data' and m.get('Destination')=='/var/lib/mysql' for m in c['Mounts']),'Development volume mismatch')
    return out

def secrets_text():
    return '\n'.join([f'TEST_DB_USER=pm_test_{secrets.token_hex(6)}',f'TEST_DB_PASSWORD={secrets.token_hex(32)}',f'TEST_ROOT_PASSWORD={secrets.token_hex(32)}','TEST_APP_KEY=base64:'+base64.b64encode(secrets.token_bytes(32)).decode()])+'\n'

def write_new(path,text):
    fd=os.open(path,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
    with os.fdopen(fd,'w') as f: f.write(text)

def verify(file,envfile,state):
    require(file.read_text()==COMPOSE,'Testing Compose has changed; review required')
    cfg=json.loads(compose(file,envfile,'config','--format','json'));check_config(cfg)
    meta=json.loads((state/'baseline.json').read_text())
    found={}
    for cid in ids():
        c=inspect('container',cid);s=c['Config']['Labels'].get('com.docker.compose.service')
        require(s in (DB,RUNNER) and s not in found,'Unexpected/duplicate testing container')
        found[s]=c
    require(set(found)=={DB,RUNNER},'Testing containers missing')
    db,r=found[DB],found[RUNNER]
    require(db['Image']==meta['mysql_image'] and r['Image']==meta['php_image'],'Testing image identity mismatch')
    require(db['Id']!=meta['development']['shared_mysql'][0],'Testing DB equals development DB')
    check_runtime(db,r,inspect('network',NETWORK))
    for service, c in ((DB,db),(RUNNER,r)):
        actual=dict(x.split('=',1) for x in c['Config'].get('Env',[]) if '=' in x)
        expected=cfg['services'][service]['environment']
        require(all(actual.get(k)==v for k,v in expected.items()),'Runtime environment differs from isolated Compose')
        if service==RUNNER:
            require(not any(actual.get(k) for k in ('MYSQL_ROOT_PASSWORD','DB_URL','DATABASE_URL')),'Unexpected runner credentials/URL')
    require(not r['NetworkSettings']['Networks'][NETWORK].get('GlobalIPv6Address'),'Unexpected IPv6 address')
    ip=db['NetworkSettings']['Networks'][NETWORK].get('IPAddress')
    require(bool(ip),'Testing MySQL IP missing')
    print('[PASS] Testing network and runtime isolation; no host bind, named volume or published port')
    print('[PASS]',d('exec',r['Id'],'php','-r',NET_PROBE,'--',ip).strip())
    # The only SQL is a read-only identity probe on the sandbox, after checking runtime membership.
    result=None
    for _ in range(40):
        try:
            result=json.loads(d('exec',r['Id'],'php','-r',PROBE,timeout=8));break
        except (Stop,ValueError): time.sleep(2)
    require(result is not None,'Testing MySQL not ready or PDO identity probe failed')
    uuid=d('exec',db['Id'],'sh','-c','MYSQL_PWD="$MYSQL_PASSWORD" mysql --protocol=socket -u "$MYSQL_USER" "$MYSQL_DATABASE" -Nse "SELECT @@server_uuid"').strip()
    require(result.get('db')==DATABASE and result.get('uuid')==uuid and uuid and result.get('account','').split('@',1)[0]==cfg['services'][RUNNER]['environment']['DB_USERNAME'],'MySQL identity mismatch')
    print('[PASS] PDO SELECT identity matches dedicated MySQL container:',result['db'],result['version'])
    require(baseline()==meta['development'],'Development container identity/start time changed; investigate')
    print('[PASS] Development PHP, Nginx and MySQL IDs/start times unchanged; MySQL healthy')
    print('PASS: C-02 isolated sandbox verified. Laravel / PHPUnit / migration remain BLOCKED.')

def self_test():
    # Tests for rejecting unsafe normalized Compose and runtime shapes. No Docker.
    env={'APP_ENV':'testing','DB_CONNECTION':'mysql','DB_HOST':DB,'DB_DATABASE':DATABASE,'DB_USERNAME':'pm_test_123456abcdef','DB_PASSWORD':'a','CACHE_DRIVER':'array','SESSION_DRIVER':'array','QUEUE_CONNECTION':'sync','MAIL_MAILER':'array'}
    cfg={'name':PROJECT,'networks':{'internal':{'internal':True,'driver':'bridge','name':NETWORK}},'services':{DB:{'image':'mysql:8.0','networks':{'internal':None},'tmpfs':['/var/lib/mysql:size=1073741824'],'environment':{'MYSQL_DATABASE':DATABASE,'MYSQL_USER':env['DB_USERNAME'],'MYSQL_PASSWORD':'a','MYSQL_ROOT_PASSWORD':'b'}},RUNNER:{'image':'partner-management-partner_php:latest','networks':{'internal':None},'read_only':True,'user':'82:82','cap_drop':['ALL'],'environment':env}}}
    import copy
    check_config(cfg)
    cases=[lambda c:c['networks']['internal'].update(internal=False),lambda c:c['services'][DB].update(ports=['3306:3306']),lambda c:c['services'][RUNNER].update(volumes=[{'type':'bind'}]),lambda c:c['services'][RUNNER]['environment'].update(DB_HOST='shared_mysql'),lambda c:c['services'][DB].update(tmpfs=[]),lambda c:c['services'][RUNNER]['environment'].update(DB_PASSWORD='b'),lambda c:c['services'][RUNNER].update(privileged=True)]
    for f in cases:
        a=copy.deepcopy(cfg);f(a)
        try:check_config(a)
        except Stop:continue
        raise AssertionError('unsafe config accepted')
    print('PASS: 8 synthetic configuration checks (no Docker/SQL)')

if __name__=='__main__':
    if sys.argv[1:]==['--self-test']: self_test()
    else: sys.exit('STOP: helper only; use consolidated.py')
