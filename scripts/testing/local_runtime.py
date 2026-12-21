#!/usr/bin/env python3
"""Local-only, fail-closed runtime selection. No registry or Docker mutation."""
import hashlib,json,os,re,subprocess,sys
from pathlib import Path

OVERRIDES=('DOCKER_HOST','DOCKER_CONTEXT','DOCKER_CONFIG','DOCKER_TLS_VERIFY','DOCKER_CERT_PATH','DOCKER_API_VERSION')
ACTIVE=None
class Stop(RuntimeError): pass

def need(ok,message):
    if not ok: raise Stop(message)

def run(*args,timeout=45):
    p=subprocess.run(args,text=True,capture_output=True,timeout=timeout)
    need(p.returncode==0, f'{args[0]} command failed (exit {p.returncode}); raw output withheld')
    return p.stdout.strip()

def read_regular(path):
    need(path.is_file() and not path.is_symlink(), 'Missing or unsafe local safety file: '+path.name)
    return path.read_bytes()

def validate_engine(data):
    need(data['environment'] in ('windows-wsl2','linux-desktop'), 'Only local Docker Desktop development is supported')
    e=data['engine']
    need(e.get('allow_native_dockerd') is False and isinstance(e.get('require_wsl'),bool),'Unsupported daemon policy')
    need(e['require_wsl']==(data['environment']=='windows-wsl2'),'Environment/WSL policy mismatch')
    need(isinstance(e['context'],str) and re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_.-]*',e['context']) is not None,'Invalid registered Docker context')
    need(isinstance(e['endpoint'],str) and e['endpoint'].startswith('unix:///'),'Only local Unix Docker socket supported')
    need(isinstance(e['id'],str) and bool(e['id']) and isinstance(e['name'],str) and bool(e['name']),'Missing registered engine identity')
    return e

class Runtime:
    def __init__(self,reviewed_head):
        need(isinstance(reviewed_head,str) and re.fullmatch(r'[a-f0-9]{40}',reviewed_head) is not None,'Explicit reviewed full Git commit required')
        self.head=reviewed_head
        self.root=Path(run('git','rev-parse','--show-toplevel')).resolve()
        self.branch=run('git','branch','--show-current')
        need(self.branch and self.branch not in ('master','main'),'Use a non-production development branch')
        self.verify_git()
        home=Path.home()/'.codex'
        self.guard=home/'hooks/docker-preflight.py'
        self.files=(home/'docker/engine.json',home/'docker/projects.json',self.guard)
        self.original=tuple(read_regular(p) for p in self.files)
        self.fingerprint=hashlib.sha256(b'\0'.join(self.original)).hexdigest()
        self.engine=validate_engine(json.loads(self.original[0]))
        project=json.loads(self.original[1])['projects']['partner-management']
        need(Path(project['directory']).resolve()==self.root,'Repository differs from registered Partner Management project')
        need(project.get('compose_project_name')=='partner-management','Unexpected registered Compose project')
        self.check_registry()
    def verify_git(self):
        need(Path.cwd().resolve()==self.root,'Run from registered Git root')
        need(run('git','rev-parse','HEAD')==self.head and run('git','branch','--show-current')==self.branch,'Reviewed Git baseline or branch changed')
        need(not run('git','status','--porcelain','--untracked-files=no'),'Tracked working tree must be clean')
    def check_registry(self):
        need(not any(os.environ.get(k) for k in OVERRIDES),'Docker environment override detected')
        need(tuple(read_regular(p) for p in self.files)==self.original,'Docker Safety registry or preflight changed; stop')
    def prefix(self):
        self.check_registry()
        context=self.engine['context']; prefix=['docker','--context',context]
        need(run('docker','context','show')==context,'Docker context changed')
        need(run('docker','context','inspect',context,'--format','{{.Endpoints.docker.Host}}')==self.engine['endpoint'],'Docker socket endpoint changed')
        need(run(*prefix,'info','--format','{{.ID}}')==self.engine['id'],'Docker engine ID changed')
        return prefix
    def verify(self):
        self.verify_git();self.check_registry()
        out=run(sys.executable,str(self.guard),'--project','partner-management',timeout=120)
        need('PASS: All configured preflight checks passed' in out.splitlines(),'Incomplete Docker Safety preflight')
        print(out,flush=True);self.prefix()

def initialize(reviewed_head,expected_fingerprint=None):
    global ACTIVE
    need(ACTIVE is None,'Runtime already initialized')
    rt=Runtime(reviewed_head)
    if expected_fingerprint is not None:
        need(rt.fingerprint==expected_fingerprint,'Registry differs from consolidated baseline')
    rt.verify();ACTIVE=rt
    print('[PASS] Reviewed Git baseline:',rt.head,'; registered Docker context:',rt.engine['context'],flush=True)
    return rt

def initialize_child():
    expected=os.environ.get('PM_TEST_REGISTRY_FINGERPRINT','')
    need(re.fullmatch(r'[a-f0-9]{64}',expected) is not None,'Use consolidated.py with --commit; direct suite execution blocked')
    return initialize(os.environ.get('PM_TEST_REVIEWED_HEAD',''),expected)

def docker_prefix():
    need(ACTIVE is not None,'Docker operation blocked before runtime initialization')
    return ACTIVE.prefix()

def self_test():
    import copy,tempfile
    from unittest.mock import patch
    good={'environment':'windows-wsl2','engine':{'context':'default','endpoint':'unix:///var/run/docker.sock','id':'engine-id','name':'docker-desktop','require_wsl':True,'allow_native_dockerd':False}}
    assert validate_engine(good)['context']=='default'
    hp=copy.deepcopy(good);hp['environment']='linux-desktop';hp['engine'].update(context='desktop-linux',require_wsl=False)
    assert validate_engine(hp)['context']=='desktop-linux'
    def rejects(fn):
        try:fn()
        except Stop:return
        raise AssertionError('Unsafe runtime accepted')
    for field,value in [('environment','linux-native-production'),('environment','linux-native-development')]:
        b=copy.deepcopy(good);b[field]=value;rejects(lambda:validate_engine(b))
    for field,value in [('endpoint','tcp://localhost:2375'),('allow_native_dockerd',True),('context','--host'),('require_wsl',False),('id','')]:
        b=copy.deepcopy(good);b['engine'][field]=value
        rejects(lambda:validate_engine(b))
    rejects(docker_prefix);rejects(lambda:Runtime('bad'))
    with tempfile.TemporaryDirectory() as tmp:
        root=Path(tmp);f=root/'engine.json';f.write_text('original');rt=object.__new__(Runtime);rt.files=(f,);rt.original=(b'original',);rt.engine=good['engine']
        with patch.dict(os.environ,{k:'' for k in OVERRIDES}):
            with patch(__name__+'.run',side_effect=['default','unix:///var/run/docker.sock','engine-id']):
                assert rt.prefix()==['docker','--context','default']
            for outputs in [('other',),('default','unix:///other.sock'),('default','unix:///var/run/docker.sock','wrong-id')]:
                with patch(__name__+'.run',side_effect=outputs):rejects(rt.prefix)
            f.write_text('changed');rejects(rt.check_registry);f.write_text('original')
            with patch.dict(os.environ,{'DOCKER_HOST':'tcp://other:2375'}):rejects(rt.check_registry)
    # Exercise real Git with two distinct commits, without contacting Docker.
    with tempfile.TemporaryDirectory() as tmp:
        base=Path(tmp);repo=base/'repo';repo.mkdir();home=base/'home';home.mkdir()
        codex=home/'.codex';(codex/'docker').mkdir(parents=True);(codex/'hooks').mkdir()
        (codex/'docker/engine.json').write_text(json.dumps(good))
        project={'projects':{'partner-management':{'directory':str(repo),'compose_project_name':'partner-management'}}}
        projects=codex/'docker/projects.json';projects.write_text(json.dumps(project))
        (codex/'hooks/docker-preflight.py').write_text('# synthetic fixture, not executed')
        original_cwd=Path.cwd()
        try:
            os.chdir(repo)
            run('git','init','-q','-b','testing-fixture')
            run('git','-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','--allow-empty','-qm','one')
            first=run('git','rev-parse','HEAD')
            with patch.object(Path,'home',return_value=home),patch.dict(os.environ,{k:'' for k in OVERRIDES}):
                rt=Runtime(first);assert rt.head==first and rt.root==repo.resolve()
                run('git','-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','--allow-empty','-qm','two')
                second=run('git','rev-parse','HEAD');assert first!=second
                rejects(rt.verify_git);assert Runtime(second).head==second
                run('git','switch','-qc','master');rejects(lambda:Runtime(second))
                run('git','switch','-q','testing-fixture')
                project['projects']['partner-management']['directory']=str(base)
                projects.write_text(json.dumps(project));rejects(lambda:Runtime(second))
        finally:os.chdir(original_cwd)
    print('PASS: local runtime profile, context/endpoint/engine drift, registry mutation, override, real Git baseline/branch/root, and pre-initialization self-tests (mocked Docker)')
