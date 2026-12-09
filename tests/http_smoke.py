"""Local HTTP/session smoke checks; no SQL Server or real credentials are used."""
import argparse
import http.cookiejar
from pathlib import Path
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--frankenphp', action='store_true', help='Run the standalone runtime through php-cli')
args = parser.parse_args()
root = Path(__file__).resolve().parents[1]
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
base = f'http://127.0.0.1:{port}'
command = [args.php] + (['php-cli'] if args.frankenphp else [])
command += ['-S', f'127.0.0.1:{port}', '-t', str(root / 'public')]
jar = http.cookiejar.CookieJar()
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def request(path, data=None):
    payload = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        response = client.open(base + path, data=payload, timeout=5)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.headers, response.read().decode()

with tempfile.TemporaryFile() as logs:
    process = subprocess.Popen(command, cwd=root, stdout=logs, stderr=logs)
    try:
        for _ in range(60):
            if process.poll() is not None:
                raise RuntimeError('PHP server exited before startup')
            try:
                status, headers, body = request('/index.php?page=login')
                break
            except (urllib.error.URLError, ConnectionError):
                time.sleep(0.1)
        else:
            raise RuntimeError('PHP server did not start')
        assert status == 200 and 'Welcome back' in body
        assert 'default-src' in headers['Content-Security-Policy']
        assert headers['Cache-Control'] == 'no-store'
        cookie = next(cookie for cookie in jar if cookie.name == 'dataresq_session')
        assert cookie.has_nonstandard_attr('HttpOnly')
        assert cookie.get_nonstandard_attr('SameSite') == 'Strict'
        token = re.search(r'name="csrf" value="([a-f0-9]+)"', body).group(1)
        for page in ['dashboard', 'databases', 'backup', 'history', 'settings', 'restore', 'reports']:
            status, _, body = request('/index.php?page=' + page)
            assert status == 200 and 'Welcome back' in body, page
            assert 'backup_path' not in body
        status, _, body = request('/index.php?page=status')
        assert status == 401 and 'Session expired' in body
        status, _, body = request('/index.php?page=login', {'action': 'login', 'email': 'test@example.com', 'password': 'example'})
        assert status == 403 and 'form expired' in body
        status, _, body = request('/index.php?page=backup', {'action': 'backup', 'csrf': token, 'database': 'master', 'request_key': 'invalid'})
        assert status == 401 and 'Sign in' in body
        status, _, body = request('/index.php?page=restore', {'action': 'restore', 'csrf': token, 'target': 'demo'})
        assert status == 401 and 'Sign in' in body
        status, headers, body = request('/index.php?page=reports&format=csv')
        assert status == 200 and 'Welcome back' in body and 'text/html' in headers['Content-Type']
        status, _, body = request('/index.php?page=settings', {'action': 'save-settings', 'csrf': token})
        assert status == 401 and 'Sign in' in body
        for path in ['/.env', '/src/Config.php', '/database/schema.sql', '/storage/app.log']:
            status, _, body = request(path)
            assert 'DB_PASSWORD=' not in body and 'CREATE TABLE' not in body and '<?php' not in body, path
        status, _, body = request('/index.php?page=not-a-page')
        assert status == 404
        status, _, body = request('/assets/app.css')
        assert status == 200 and '--accent' in body
        print('PASS: HTTP login, session cookies, security headers, route protection, CSRF, private-file isolation, and static assets')
    except BaseException:
        logs.seek(0)
        print(logs.read().decode(errors='replace'))
        raise
    finally:
        process.terminate()
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait()
