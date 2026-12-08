"""Optional real PHP/SQLite concurrency and public HTTPS import checks.

Set BUBU_PHP_BINARY and BUBU_PHP_CGI to an existing PHP 8.3+ installation.
No web listener, system installation, real account or Brain service is used.
"""
import concurrent.futures
import hashlib
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import threading
from urllib.parse import urlparse

ROOT = Path(__file__).resolve().parent.parent
FIXTURE = ROOT / 'tests' / 'native-php-fixture'
PHP = Path(os.environ['BUBU_PHP_BINARY']).resolve()
CGI = Path(os.environ['BUBU_PHP_CGI']).resolve()
EXT = PHP.parent / 'ext'
FLAGS = []
if os.name == 'nt':
    FLAGS = ['-n', '-d', f'extension_dir={EXT}']
    for extension in ['pdo_sqlite', 'sqlite3', 'fileinfo', 'mbstring', 'openssl', 'curl']:
        FLAGS += ['-d', f'extension={extension}']
if os.environ.get('BUBU_PHP_CA_FILE'):
    FLAGS += ['-d', 'curl.cainfo=' + os.environ['BUBU_PHP_CA_FILE']]
FLAGS += ['-d', 'display_errors=0', '-d', 'log_errors=1']
FIXTURE.mkdir(exist_ok=True)
shutil.copytree(ROOT / 'bubu-data', FIXTURE / 'bubu-data', dirs_exist_ok=True)
PRIVATE = FIXTURE / 'private'
(PRIVATE / 'data').mkdir(parents=True, exist_ok=True)
ini = ['display_errors=0', 'log_errors=1']
if os.name == 'nt':
    ini.insert(0, f'extension_dir="{EXT.as_posix()}"')
    ini += [f'extension={name}' for name in ['pdo_sqlite','sqlite3','fileinfo','mbstring','openssl','curl']]
if os.environ.get('BUBU_PHP_CA_FILE'):
    ini += ['curl.cainfo="' + Path(os.environ['BUBU_PHP_CA_FILE']).as_posix() + '"']
(PRIVATE / 'native-php.ini').write_text('\n'.join(ini) + '\n', encoding='utf-8')
DB = PRIVATE / 'data' / 'vault.db'
for suffix in ['', '-wal', '-shm']:
    candidate = Path(str(DB) + suffix)
    if candidate.exists():
        candidate.unlink()
config = (ROOT / 'tests/fixtures/config.php').read_text(encoding='utf-8-sig')
config = config.replace("const DB_PATH = '/app/private/data/vault.db';", "const DB_PATH = __DIR__ . '/data/vault.db';")
(PRIVATE / 'config.php').write_text(config, encoding='utf-8')

def cli(code):
    code = "require " + json.dumps(str(FIXTURE / 'bubu-data/bootstrap.php').replace('\\', '/')) + ";" + code
    process = subprocess.run([str(PHP), *FLAGS, '-r', code], capture_output=True, timeout=30)
    assert process.returncode == 0, process.stderr.decode(errors='replace')
    return process.stdout.decode('utf-8')

seed = """
require DATA_DIR . '/../../bubu-data/lib/vault.php';
$db=db();$db->exec("INSERT INTO customers(id,email,activated,storage_limit,created) VALUES('native-owner','native@example.test',1,5368709120,1)");
$v=new Vault('native-owner');$v->createFolder('/','Project');$agent=$v->createAgent('Native synthetic','/Project',true,true,true,true);
echo json_encode(['token'=>$agent['token'],'php'=>PHP_VERSION,'curl'=>curl_version()['ssl_version']]);
"""
identity = json.loads(cli(seed))
sequence = 0

def request(endpoint, method, data=b'', authorization=False):
    u = urlparse(endpoint)
    env = os.environ.copy()
    env['PHPRC'] = str(PRIVATE / 'native-php.ini')
    env.update({'REQUEST_METHOD': method, 'SCRIPT_FILENAME': str(FIXTURE / 'bubu-data' / u.path.lstrip('/')),
                'SCRIPT_NAME': u.path, 'QUERY_STRING': u.query, 'REQUEST_URI': endpoint,
                'CONTENT_LENGTH': str(len(data)), 'CONTENT_TYPE': 'application/json' if method == 'POST' else 'application/octet-stream',
                'HTTP_HOST': 'example.test', 'SERVER_NAME': 'example.test', 'SERVER_PORT': '443',
                'SERVER_PROTOCOL': 'HTTP/1.1', 'HTTPS': 'on', 'REMOTE_ADDR': '127.0.0.95', 'REDIRECT_STATUS': '1'})
    if authorization:
        env['HTTP_AUTHORIZATION'] = 'Bearer ' + identity['token']
    process = subprocess.run([str(CGI), *FLAGS], input=data, capture_output=True, env=env, timeout=45)
    assert process.returncode == 0, process.stderr.decode(errors='replace')
    headers, separator, body = process.stdout.partition(b'\r\n\r\n')
    assert separator, process.stdout[:300]
    parsed = {}
    for row in headers.decode().splitlines():
        k, _, v = row.partition(':')
        parsed[k.lower()] = v.strip()
    status = int(parsed.get('status', '200').split()[0])
    return status, body, process.stderr.decode(errors='replace')

def rpc(name, args):
    global sequence
    sequence += 1
    status, body, errors = request('/mcp.php', 'POST', json.dumps({'jsonrpc':'2.0','id':sequence,'method':'tools/call','params':{'name':name,'arguments':args}}).encode(), True)
    assert status == 200 and not errors, (status, errors, body)
    decoded = json.loads(body)
    assert not decoded.get('error') and not decoded.get('result', {}).get('isError'), decoded
    value = json.loads(decoded['result']['content'][0]['text'])
    assert decoded['result'].get('structuredContent') == value, 'Text/structured output mismatch for ' + name
    return value

results = []
for attempt in range(5):
    data = b'NATIVE RACE EXACT BYTES'
    upload = rpc('files_upload_session', {'name':f'race-{attempt}.bin','size':len(data),'mime':'application/octet-stream'})
    url = upload.get('upload_url') or upload.get('url')
    assert url, upload
    url = urlparse(url)
    barrier = threading.Barrier(2)
    def competing_put():
        barrier.wait(timeout=10)
        return request(url.path + '?' + url.query, 'PUT', data)
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        replies = [future.result() for future in [pool.submit(competing_put), pool.submit(competing_put)]]
    assert sorted(reply[0] for reply in replies) == [204,409], [(r[0],r[1],r[2]) for r in replies]
    assert all(not reply[2] for reply in replies), replies
    saved = rpc('files_upload_finalize', {'artifact_id':upload['artifact_id']})
    with sqlite3.connect(DB) as db:
        stored = db.execute('SELECT bytes FROM files WHERE customer_id=? AND name=?', ('native-owner',f'race-{attempt}.bin')).fetchone()[0]
    if isinstance(stored,str): stored=stored.encode()
    assert stored == data
    results.append({'test':f'Concurrent real PHP CGI PUT pair {attempt+1}: one 204, one 409, exact finalized bytes','status':'pass'})

url = os.environ.get('BUBU_DATA_TEST_PUBLIC_URL', 'https://example.com/')
saved = rpc('files_upload_url', {'name':'external.html','url':url})
with sqlite3.connect(DB) as db:
    row = db.execute('SELECT bytes,blob_hash FROM files WHERE customer_id=? AND name=?', ('native-owner','external.html')).fetchone()
assert row and row[0]
data = row[0].encode() if isinstance(row[0],str) else row[0]
assert hashlib.sha256(data).hexdigest() == row[1] == saved['hash']
results.append({'test':'Actual public HTTPS fetch through MCP stores exact hashed bytes','status':'pass','url':url,'bytes':len(data),'sha256':row[1]})
report = {'php':identity['php'],'ssl':identity['curl'],'sourceCopiesMatch':all((ROOT/'bubu-data'/p.relative_to(FIXTURE/'bubu-data')).read_bytes()==p.read_bytes() for p in (FIXTURE/'bubu-data').rglob('*') if p.is_file()),'results':results}
(ROOT / 'qa-native-php-results.json').write_text(json.dumps(report,indent=2),encoding='utf-8')
print(json.dumps(report))
