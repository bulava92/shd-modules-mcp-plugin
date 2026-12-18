"""Test only with bwrap's separate /run, network and unprivileged user namespace."""
import json
import os
from pathlib import Path
import socket
import subprocess
import threading
import time

root = Path('/run')
uid, mapped_uid, slots = map(int, Path('/proc/self/uid_map').read_text().split())
# Refuse to create or alter anything outside a fresh, synthetic namespaced /run.
assert (uid, os.getuid(), slots) == (0, 0, 1) and mapped_uid > 0
assert not list(root.iterdir())
run = root / 'preview-ingress'
run.mkdir(mode=0o1750)
run.chmod(0o1770)
mode = os.getenv('SHD_PREVIEW_CONTRACT_SOCKET_KIND', 'catalog')
assert mode in ('catalog','fixture')
endpoint = run / ('mcp-fixture-smoke-state.sock' if mode == 'fixture' else 'mcp-catalog-state.sock')
fixture = Path(__file__).with_name('headless_transport_contract.php')
generation = 'a' * 32

for name, response, expected, delay in (
    ('active', b'{"active":true}\n', '1', 0),
    ('inactive', b'{"active":false}\n', '0', 0),
    ('malformed', b'bad\n', '0', 0),
    ('trailing frame', b'{"active":true}\nextra\n', '0', 0),
    ('timeout', b'{"active":true}\n', '0', 1.7),
):
    observed = []
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as listener:
        listener.bind(str(endpoint))
        endpoint.chmod(0o660)
        listener.listen(1)
        listener.settimeout(2)

        def serve():
            with listener.accept()[0] as conn:
                conn.settimeout(1)
                with conn.makefile('rb') as request:
                    observed.append(json.loads(request.readline(96)))
                if delay:
                    time.sleep(delay)
                try:
                    conn.sendall(response)
                except BrokenPipeError:
                    if not delay:
                        raise

        worker = threading.Thread(target=serve)
        worker.start()
        started = time.monotonic()
        process = subprocess.run(
            ['php', '-n', str(fixture)],
            capture_output=True, text=True, timeout=3,
            env={**os.environ, 'SHD_PREVIEW_CONTRACT_SOCKET_EXPECT': expected},
        )
        elapsed = time.monotonic() - started
        worker.join(timeout=4)
        assert not worker.is_alive(), name
        assert process.returncode == 0, (name, process.stdout, process.stderr)
        assert process.stderr == '', (name, process.stderr)
        assert observed == [{'generation': generation}], name
        if delay:
            assert elapsed < 1.4, (name, elapsed)
    endpoint.unlink()
print('PASS 5 synthetic real Unix socket cases; request contains generation only')
