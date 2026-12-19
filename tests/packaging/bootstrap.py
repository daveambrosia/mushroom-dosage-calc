"""Ensure a non-CLI request stops before loading any WordPress test code."""
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError
from urllib.request import urlopen

bootstrap = Path(__file__).resolve().parents[1] / 'bootstrap.php'
with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp)
    (root / 'includes').mkdir()
    (root / 'includes/functions.php').write_text(
        "<?php file_put_contents(__DIR__.'/marker', 'loaded'); exit;"
    )
    (root / 'index.php').write_text("<?php require getenv('ADC_BOOTSTRAP');")
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        address = '127.0.0.1:%d' % sock.getsockname()[1]
    server = subprocess.Popen(
        ['php', '-S', address, '-t', tmp],
        env=dict(os.environ, WP_TESTS_DIR=tmp, ADC_BOOTSTRAP=str(bootstrap)),
        stderr=subprocess.DEVNULL,
    )
    try:
        for _ in range(100):
            if server.poll() is not None:
                raise SystemExit('PHP fixture failed to start')
            try:
                with urlopen('http://' + address, timeout=2) as response:
                    status, body = response.status, response.read()
            except HTTPError as error:
                status, body = error.code, error.read()
            except OSError:
                time.sleep(0.05)
                continue
            if (root / 'includes/marker').exists():
                raise SystemExit('HTTP request loaded the test library')
            if status != 403 or body:
                raise SystemExit('Expected an empty 403 response')
            break
        else:
            raise SystemExit('PHP fixture timed out')
    finally:
        server.terminate()
        server.wait()
