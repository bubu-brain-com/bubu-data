"""Real PHP CLI/CGI checks for the optional disposable stdio container.

Run with the PHP executables/extensions configured as in docs/GLAMA.md.
Only temporary synthetic data is used. No listener or external service is started.
"""
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parent.parent
spec = importlib.util.spec_from_file_location('bubu_stdio', ROOT / 'runtime/mcp-stdio.py')
stdio = importlib.util.module_from_spec(spec)
spec.loader.exec_module(stdio)


def rpc(number, method, params=None):
    result = {'jsonrpc': '2.0', 'id': number, 'method': method}
    if params is not None:
        result['params'] = params
    return result


def tool(number, name, arguments):
    return rpc(number, 'tools/call', {'name': name, 'arguments': arguments})


class StdioTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        for variable, default in [('BUBU_PHP_BINARY', 'php'), ('BUBU_PHP_CGI', 'php-cgi')]:
            if not shutil.which(os.environ.get(variable, default)):
                raise unittest.SkipTest('Configured PHP CLI and CGI 8.3+ required')

    def exchange(self, messages, inspect=None):
        incoming = io.BytesIO(b''.join(
            item if isinstance(item, bytes) else json.dumps(item).encode() + b'\n'
            for item in messages
        ))
        outgoing = io.BytesIO()
        old_run = stdio.run_php
        roots = set()

        def checked(command, body, env, cwd, log):
            roots.add(cwd)
            if inspect and 'HTTP_AUTHORIZATION' in env:
                inspect(old_run, command, body, env, cwd, log)
            return old_run(command, body, env, cwd, log)

        with patch.object(stdio.sys, 'stdin', type('Input', (), {'buffer': incoming})()), \
             patch.object(stdio.sys, 'stdout', type('Output', (), {'buffer': outgoing})()), \
             patch.object(stdio, 'run_php', checked):
            stdio.main()
        self.assertTrue(roots)
        self.assertTrue(all(not root.exists() for root in roots), 'Private state must be removed after EOF')
        return [json.loads(line) for line in outgoing.getvalue().splitlines()]

    def test_real_tools_writes_conflicts_and_restart_isolation(self):
        text = 'Exact UTF-8: Grüße / 日本語'
        replies = self.exchange([
            rpc(1, 'initialize', {'protocolVersion': '2025-11-25', 'capabilities': {},
                                 'clientInfo': {'name': 'synthetic-check', 'version': '1'}}),
            {'jsonrpc': '2.0', 'method': 'notifications/initialized'},
            rpc(2, 'tools/list'), tool(3, 'files_write_text', {'path': 'hello.txt', 'content': text}),
            tool(4, 'files_read_text', {'path': 'hello.txt'}),
            tool(5, 'files_write_text', {'path': 'hello.txt', 'content': 'changed',
                                       'overwrite': True, 'expected_hash': '0' * 64}),
            tool(6, 'files_read_text', {'path': 'hello.txt'}),
            tool(7, 'repo_create', {'name': 'Synthetic repository'}),
            tool(8, 'repo_list', {}), rpc(9, 'ping'),
        ])
        self.assertEqual([x['id'] for x in replies], list(range(1, 10)))
        self.assertEqual(replies[0]['result']['serverInfo']['version'], '2.3.6')
        self.assertEqual(len(replies[1]['result']['tools']), 49)
        decoded = lambda item: json.loads(item['result']['content'][0]['text'])
        saved = decoded(replies[3])
        self.assertEqual(saved['text'], text)
        self.assertEqual(saved['hash'], hashlib.sha256(text.encode()).hexdigest())
        self.assertTrue(replies[4]['result']['isError'])
        self.assertEqual(decoded(replies[5])['text'], text)
        self.assertFalse(replies[6]['result'].get('isError', False))
        self.assertEqual(len(decoded(replies[7])['repositories']), 1)
        restarted = self.exchange([tool(1, 'repo_list', {}), tool(2, 'files_read_text', {'path': 'hello.txt'})])
        self.assertEqual(decoded(restarted[0])['repositories'], [])
        self.assertTrue(restarted[1]['result']['isError'])

    def test_real_endpoint_keeps_auth_and_https_checks(self):
        checked = False

        def inspect(run, command, body, env, cwd, log):
            nonlocal checked
            if checked:
                return
            checked = True
            no_auth = dict(env)
            del no_auth['HTTP_AUTHORIZATION']
            denied = run(command, body, no_auth, cwd, log)
            self.assertIn(b'Status: 401', denied)
            invalid = run(command, body, dict(env, HTTP_AUTHORIZATION='Bearer invalid'), cwd, log)
            self.assertIn(b'Status: 401', invalid)
            plain = dict(env)
            del plain['HTTPS']
            redirected = run(command, body, plain, cwd, log)
            self.assertIn(b'Status: 308', redirected)
            self.assertIn(b'Location: https://bubu-data.invalid/mcp.php', redirected)
            self.assertEqual((cwd / 'private/config.php').read_bytes(),
                             (ROOT / 'private/config.example.php').read_bytes())

        reply = self.exchange([rpc(1, 'tools/list')], inspect)[0]
        self.assertTrue(checked)
        self.assertEqual(len(reply['result']['tools']), 49)

    def test_malformed_and_oversized_input_does_not_break_next_request(self):
        replies = self.exchange([b'{bad json}\n', b'x' * (stdio.MAX_FRAME + 10) + b'\n', rpc(3, 'ping')])
        self.assertEqual(replies[0]['error']['code'], -32700)
        self.assertEqual(replies[1]['error']['code'], -32600)
        self.assertEqual(replies[2]['id'], 3)
        self.assertIn('result', replies[2])

    def test_child_timeout_is_killed_and_reaped(self):
        children = []
        original = subprocess.Popen

        def tracked(*args, **kwargs):
            child = original(*args, **kwargs)
            children.append(child)
            return child

        with tempfile.TemporaryDirectory(prefix='bubu-stdio-timeout-') as temporary:
            with patch.object(stdio, 'PHP_TIMEOUT', 0.1), patch.object(stdio.subprocess, 'Popen', tracked):
                with self.assertRaises(subprocess.TimeoutExpired):
                    stdio.run_php([sys.executable, '-c', 'import time; time.sleep(20)'], b'',
                                  os.environ.copy(), temporary, Path(temporary) / 'errors.log')
        self.assertEqual(len(children), 1)
        self.assertIsNotNone(children[0].poll())


if __name__ == '__main__':
    unittest.main()
