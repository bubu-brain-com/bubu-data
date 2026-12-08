"""Optional, disposable MCP stdio instance using the real PHP CGI endpoint.

No listener, existing installation, shared credentials or persistent data.
See docs/GLAMA.md for the scope and limitations of this sandbox.
"""
import json
import os
from pathlib import Path
import secrets
import shutil
import signal
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parent.parent
MAX_FRAME = 8 * 1024 * 1024
MAX_RESPONSE = 16 * 1024 * 1024
PHP_TIMEOUT = 35


def terminate(_signum, _frame):
    raise SystemExit(0)


def run_php(command, body, env, cwd, log):
    with log.open('ab') as errors:
        process = subprocess.Popen(
            command, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
            stderr=errors, cwd=cwd, env=env,
        )
        try:
            output, _ = process.communicate(body, timeout=PHP_TIMEOUT)
            if process.returncode or len(output) > MAX_RESPONSE:
                raise RuntimeError('PHP request failed; reconcile any write before retrying')
            return output
        finally:
            if process.poll() is None:
                process.kill()
            process.wait()


def copy_source(source, destination):
    def reject_links(directory, names):
        if any((Path(directory) / name).is_symlink() for name in names):
            raise RuntimeError('Application source must not contain symbolic links')
        return []
    shutil.copytree(source, destination, ignore=reject_links)


def reply(value):
    sys.stdout.buffer.write(json.dumps(value, ensure_ascii=True, separators=(',', ':')).encode() + b'\n')
    sys.stdout.buffer.flush()


def error(message, request_id=None, code=-32603):
    return {'jsonrpc': '2.0', 'id': request_id, 'error': {'code': code, 'message': message}}


def serve(cgi, sandbox, env, log):
    protocol = ''
    command = [cgi, '-d', 'display_errors=0', '-d', 'log_errors=1',
               '-d', 'error_log=' + str(log), '-d', 'memory_limit=128M',
               '-d', 'max_execution_time=30',
               '-d', 'session.save_path=' + str(sandbox / 'private/sessions')]
    while True:
        line = sys.stdin.buffer.readline(MAX_FRAME + 2)
        if not line:
            return
        if len(line.rstrip(b'\r\n')) > MAX_FRAME:
            while line and not line.endswith(b'\n'):
                line = sys.stdin.buffer.readline(65536)
            reply(error('MCP request exceeds 8 MiB limit', code=-32600))
            continue
        request = None
        try:
            request = json.loads(line)
        except (ValueError, UnicodeError):
            pass
        request_id = request.get('id') if isinstance(request, dict) else None
        if not isinstance(request_id, (str, int)) or isinstance(request_id, bool):
            request_id = None
        request_env = dict(env, CONTENT_LENGTH=str(len(line)))
        if protocol:
            request_env['HTTP_MCP_PROTOCOL_VERSION'] = protocol
        try:
            output = run_php(command, line, request_env, sandbox, log)
            headers, separator, body = output.partition(b'\r\n\r\n')
            if not separator:
                headers, separator, body = output.partition(b'\n\n')
            if not separator:
                raise RuntimeError('Invalid PHP CGI response')
            if not body.strip():
                if isinstance(request, dict) and 'id' not in request:
                    continue
                raise RuntimeError('Missing PHP CGI response')
            response = json.loads(body)
            if not isinstance(response, dict) or response.get('jsonrpc') != '2.0':
                raise RuntimeError('Invalid MCP response')
            if isinstance(request, dict) and request.get('method') == 'initialize':
                protocol = response.get('result', {}).get('protocolVersion', protocol)
            reply(response)
        except (RuntimeError, ValueError, UnicodeError, subprocess.TimeoutExpired):
            # A timed-out write may have committed; never replay it automatically.
            reply(error('PHP request failed; inspect state and reconcile writes before retrying', request_id))


def main():
    if hasattr(os, 'umask'):
        os.umask(0o077)
    signal.signal(signal.SIGTERM, terminate)
    cli = shutil.which(os.environ.get('BUBU_PHP_BINARY', 'php'))
    cgi = shutil.which(os.environ.get('BUBU_PHP_CGI', 'php-cgi'))
    if not cli or not cgi:
        raise RuntimeError('PHP CLI and CGI 8.3+ required')
    with tempfile.TemporaryDirectory(prefix='bubu-data-mcp-') as temporary:
        sandbox = Path(temporary)
        (sandbox / 'private/data').mkdir(parents=True, mode=0o700)
        (sandbox / 'private/sessions').mkdir(mode=0o700)
        copy_source(ROOT / 'bubu-data', sandbox / 'bubu-data')
        shutil.copyfile(ROOT / 'private/config.example.php', sandbox / 'private/config.php')
        log = sandbox / 'private/php-errors.log'
        env = {name: os.environ[name] for name in (
            'PATH', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'PHPRC', 'PHP_INI_SCAN_DIR',
        ) if name in os.environ}
        env.update({
            'BUBU_MCP_SANDBOX_ROOT': str(sandbox),
            'BUBU_DATA_DOMAIN': 'bubu-data.invalid',
            'BUBU_DATA_URL': 'https://bubu-data.invalid',
            'BUBU_DATA_APP_SECRET': secrets.token_hex(32),
        })
        seed = run_php([cli, '-d', 'display_errors=0', '-d', 'log_errors=1',
                        '-d', 'error_log=' + str(log), str(ROOT / 'runtime/mcp-sandbox.php')],
                       b'', env, sandbox, log)
        identity = json.loads(seed)
        env.update({
            'BUBU_DATA_ADMIN_PASSWORD_HASH': identity['admin_hash'],
            'HTTP_AUTHORIZATION': 'Bearer ' + identity['token'],
            'REQUEST_METHOD': 'POST', 'SCRIPT_FILENAME': str(sandbox / 'bubu-data/mcp.php'),
            'SCRIPT_NAME': '/mcp.php', 'REQUEST_URI': '/mcp.php', 'QUERY_STRING': '',
            'CONTENT_TYPE': 'application/json', 'HTTP_ACCEPT': 'application/json, text/event-stream',
            'HTTP_HOST': 'bubu-data.invalid', 'SERVER_NAME': 'bubu-data.invalid',
            'SERVER_PORT': '443', 'SERVER_PROTOCOL': 'HTTP/1.1',
            'GATEWAY_INTERFACE': 'CGI/1.1', 'HTTPS': 'on',
            'REMOTE_ADDR': '127.0.0.1', 'REDIRECT_STATUS': '1',
        })
        serve(cgi, sandbox, env, log)


if __name__ == '__main__':
    try:
        main()
    except (Exception, KeyboardInterrupt):
        print('BUBU DATA stdio sandbox stopped: check PHP CLI/CGI and required extensions.', file=sys.stderr)
        sys.exit(1)
