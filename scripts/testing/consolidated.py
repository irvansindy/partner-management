#!/usr/bin/env python3
"""C05e.2a: sequential, fail-closed regression evidence for the explicit reviewed local baseline."""
import argparse, hashlib, json, os, re, subprocess, sys, tempfile
from pathlib import Path
import local_runtime

HERE=Path(__file__).resolve().parent
SUITES=(('unit','partner-testing-unit-committed.py',168,'PASS: C-05e Unit regression'),('feature','partner-testing-feature-committed.py',275,'PASS: C-05e Feature regression'),('integration','partner-testing-integration.py',7,'PASS: C-05c MySQL Integration (7 tests).'),('javascript','partner-testing-javascript.py',None,'PASS: C-05d JavaScript regression (1 script, ID/EN).'))

def require(condition,message):
    if not condition: raise RuntimeError(message)

def manifest():
    entries={}
    for line in (HERE/'SHA256SUMS').read_text().splitlines():
        m=re.fullmatch(r'([0-9a-f]{64})  ([a-z0-9_.-]+\.py)',line)
        require(m is not None,'Malformed manifest')
        digest,name=m.groups();require(name not in entries,'Duplicate manifest entry')
        p=HERE/name;require(p.is_file() and not p.is_symlink(),'Missing/unsafe file: '+name)
        require(hashlib.sha256(p.read_bytes()).hexdigest()==digest,'Checksum mismatch: '+name)
        entries[name]=digest
    require(set(entries)=={p.name for p in HERE.glob('*.py')},'Unexpected manifest inventory')
    print('PASS: bundle manifest',flush=True)

def git(*args):
    return subprocess.check_output(['git',*args],text=True).strip()

def baseline(rt):
    rt.verify_git();rt.check_registry()

def parse(text,rc,expected,marker):
    require(rc==0 and any(line.startswith(marker) for line in text.splitlines()),'Missing successful suite result')
    require('[PASS] C04 ledger/object counts preserved; development baseline verified' in text,'Missing final safety verification')
    if expected is None:
        require('Company export download: ID/EN validation, pending, success, HTML redirect and network failure passed.' in text and 'JavaScript result: PASS exit 0' in text,'Missing JS evidence')
        require('PASS: C05D_RENDERER id' in text and 'PASS: C05D_RENDERER en' in text and '[PASS] JS scratch database still empty' in text,'Missing renderer or empty-schema evidence')
        return {'status':'PASS','scripts':1,'locales':['id','en']}
    results=re.findall(r'^OK \((\d+) tests?, (\d+) assertions?\)$',text,re.M)
    require(len(results)==1,'Expected exactly one PHPUnit summary')
    tests,assertions=map(int,results[0]);require(tests==expected and assertions>0,'Unexpected test count')
    return {'status':'PASS','tests':tests,'assertions':assertions}

def self_test():
    tail='\n[PASS] C04 ledger/object counts preserved; development baseline verified\n'
    good='OK (168 tests, 1821 assertions)\nPASS: C-05e Unit regression (168 tests) on committed baseline.'+tail
    assert parse(good,0,168,SUITES[0][3])['assertions']==1821
    for text,rc in [(good,1),(good.replace('168 tests','167 tests'),0),(good.replace(tail,''),0),('OK (168 tests, 1821 assertions)',0)]:
        try:parse(text,rc,168,SUITES[0][3])
        except RuntimeError:pass
        else:raise AssertionError('Accepted incomplete regression evidence')
    local_runtime.self_test()
    for p in sorted(HERE.glob('partner-testing-*.py')):
        subprocess.run([sys.executable,'-B',str(p),'--self-test'],check=True)
    print('PASS: consolidated evidence parser and all bundled harness self-tests (no Docker)')

def main():
    p=argparse.ArgumentParser(description=__doc__); g=p.add_mutually_exclusive_group();g.add_argument('--self-test',action='store_true');g.add_argument('--run',action='store_true');p.add_argument('--commit',help='reviewed full Git commit (required for preview/run)');a=p.parse_args()
    os.umask(0o077);manifest()
    if a.self_test:self_test();return
    rt=local_runtime.initialize(a.commit)
    baseline(rt)
    reports=Path.home()/'testing-reports';reports.mkdir(mode=0o700,exist_ok=True);require(not reports.is_symlink(),'Unsafe reports path')
    report=Path(tempfile.mkdtemp(prefix='c05e-consolidated-',dir=reports));print('Report directory:',report,flush=True)
    summary={'baseline':rt.head,'docker_context':rt.engine['context'],'docker_engine_id':rt.engine['id'],'registry_fingerprint':rt.fingerprint,'mode':'run' if a.run else 'preview','status':'INCOMPLETE','suites':{}}
    try:
        for name,file,count,marker in SUITES:
            manifest();baseline(rt);print('\n=== '+name.upper()+' ===',flush=True)
            cmd=[sys.executable,'-B',str(HERE/file)]+(['--run'] if a.run else [])
            with (report/(name+'.log')).open('x') as log:
                # Forward merged output and preserve the exact transcript; suite internals keep raw logs private.
                with subprocess.Popen(cmd,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True,bufsize=1,env={**os.environ,'PYTHONUNBUFFERED':'1','PYTHONDONTWRITEBYTECODE':'1','PM_TEST_REVIEWED_HEAD':rt.head,'PM_TEST_REGISTRY_FINGERPRINT':rt.fingerprint}) as child:
                    for line in child.stdout:
                        print(line,end='',flush=True);log.write(line);log.flush()
                    rc=child.wait()
            text=(report/(name+'.log')).read_text()
            require(rc==0,'Suite stopped: '+name)
            if a.run:summary['suites'][name]=parse(text,rc,count,marker)
            else:
                require(any(line.startswith('PREVIEW:') for line in text.splitlines()),'Missing preview confirmation')
                summary['suites'][name]={'status':'PREVIEW'}
            baseline(rt)
        summary['status']='PASS' if a.run else 'PREVIEW'
        if a.run:
            summary['phpunit_tests']=sum(v.get('tests',0) for v in summary['suites'].values())
            summary['phpunit_assertions']=sum(v.get('assertions',0) for v in summary['suites'].values())
            require(summary['phpunit_tests']==450,'Unexpected consolidated total')
            print('PASS: C05e.2a consolidated regression (450 PHPUnit tests + 1 JS script)')
        else:print('PASS: C05e.2a all four previews; no tests executed')
    finally:
        (report/'summary.json').write_text(json.dumps(summary,indent=2)+'\n')
        print(json.dumps(summary,indent=2));print('Summary:',report/'summary.json')

if __name__=='__main__':
    try:main()
    except (RuntimeError,OSError,subprocess.SubprocessError) as e:
        print('STOP:',e,file=sys.stderr);sys.exit(2)
