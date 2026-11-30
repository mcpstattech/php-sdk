#!/usr/bin/env python3
"""Isolated PHP-FPM + fake Metrix: no CRM requests, credentials or databases."""
import json
import os
from pathlib import Path
import socket
import ssl
import struct
import sys
import subprocess
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = Path(__file__).resolve().parents[1]
fpm = os.environ.get("MCPSTAT_SDK_TEST_FPM")
autoload = os.environ.get("MCPSTAT_SDK_TEST_AUTOLOAD")
if not fpm or not Path(fpm).is_file() or not autoload or not Path(autoload).is_file():
    raise SystemExit("Set MCPSTAT_SDK_TEST_FPM and MCPSTAT_SDK_TEST_AUTOLOAD (with Yii2)")
received = []
gate = threading.Event()


class Collector(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def handle(self):
        try:
            super().handle()
        except ConnectionResetError:
            pass  # Expected when the client rejects the synthetic TLS certificate.

    def do_POST(self):
        payload = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        received.append((self.path, payload))
        assert self.headers["Authorization"] == "Bearer " + "k" * 32
        assert payload["schema_version"] == 2
        assert "server_id" not in payload and "counter_id" not in payload
        assert len(payload["events"]) == 1
        assert payload["events"][0]["tool_name"] == "search"
        if self.path == "/slow":
            gate.wait(3)
        if self.path == "/delayed_ack":
            time.sleep(2.2)
        code = {"/unavailable": 503, "/rate": 429, "/unauthorized": 401,
                "/forbidden": 403, "/redirect": 302, "/invalid": 422, "/wrong_status": 200}.get(self.path, 202)
        body = json.dumps({"batch_id": "1-0", "accepted": 1}).encode()
        if self.path == "/bad_ack":
            body = b'{"batch_id":"1-0","accepted":2}'
        if self.path == "/bad_json":
            body = b"not JSON"
        if self.path == "/oversized":
            body = b"x" * 20000
        self.send_response(code)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Retry-After", "60")
        if code == 302:
            self.send_header("Location", "/accepted")
        self.end_headers()
        try:
            self.wfile.write(body)
        except (BrokenPipeError, ConnectionResetError):
            pass


def free_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def record(kind, data):
    padding = (-len(data)) % 8
    return struct.pack("!BBHHBB", 1, kind, 1, len(data), padding, 0) + data + b"\0" * padding


def field(value):
    return bytes([value]) if value < 128 else struct.pack("!I", value | 0x80000000)


def fcgi(port, mode):
    pairs = {"SCRIPT_FILENAME": str(ROOT / "tests/http_fixture.php"), "REQUEST_METHOD": "GET",
             "SCRIPT_NAME": "/fixture.php", "REQUEST_URI": "/fixture.php?mode=" + mode,
             "QUERY_STRING": "mode=" + mode, "REMOTE_ADDR": "127.0.0.1",
             "SERVER_NAME": "localhost", "SERVER_PORT": "80", "SERVER_PROTOCOL": "HTTP/1.1"}
    params = b"".join(field(len(k.encode())) + field(len(v.encode())) + k.encode() + v.encode()
                      for k, v in pairs.items())
    output = b""
    with socket.create_connection(("127.0.0.1", port), timeout=4) as sock:
        sock.sendall(record(1, struct.pack("!HB5x", 1, 0)) + record(4, params) + record(4, b"") + record(5, b""))

        def read(size):
            result = b""
            while len(result) < size:
                chunk = sock.recv(size - len(result))
                assert chunk, "FastCGI closed unexpectedly"
                result += chunk
            return result

        while True:
            _, kind, _, length, padding, _ = struct.unpack("!BBHHBB", read(8))
            content = read(length)
            read(padding)
            if kind == 6:
                output += content
            if kind == 7:
                assert not content, "PHP wrote to FastCGI STDERR"
            if kind == 3:
                break
    return output.split(b"\r\n\r\n", 1)[1]


with tempfile.TemporaryDirectory(prefix="mcpstat-sdk-http-") as directory:
    work = Path(directory)
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes",
                    "-keyout", str(work / "key"), "-out", str(work / "cert"),
                    "-subj", "/CN=wrong.test", "-days", "1"], check=True, capture_output=True)
    collector = ThreadingHTTPServer(("127.0.0.1", 0), Collector)
    tls = ThreadingHTTPServer(("127.0.0.1", 0), Collector)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(work / "cert", work / "key")
    tls.socket = context.wrap_socket(tls.socket, server_side=True)
    for service in (collector, tls):
        threading.Thread(target=service.serve_forever, daemon=True).start()
    port = free_port()
    config = work / "fpm.conf"
    config.write_text(f"""[global]
error_log = {work}/fpm.log
daemonize = no
[test]
listen = 127.0.0.1:{port}
pm = static
pm.max_children = 2
clear_env = no
catch_workers_output = yes
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[error_log] = {work}/php.log
""")
    report = work / "report.json"
    env = {**os.environ, "MCPSTAT_SDK_HTTP_TEST": "1", "MCPSTAT_SDK_TEST_REPORT": str(report),
           "MCPSTAT_SDK_TEST_ENDPOINT": f"http://127.0.0.1:{collector.server_port}",
           "MCPSTAT_SDK_TEST_TLS_ENDPOINT": f"https://127.0.0.1:{tls.server_port}"}
    process = subprocess.Popen([fpm, "-F", "-y", str(config)], env=env, stdout=subprocess.DEVNULL,
                               stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            assert process.poll() is None, "PHP-FPM failed: " + (work / "fpm.log").read_text()
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=.05):
                    break
            except OSError:
                time.sleep(.05)
        for mode, reason in {"accepted": "accepted", "delayed_ack": "accepted",
                             "unavailable": "unavailable", "rate": "rate_limited",
                             "unauthorized": "unauthorized", "forbidden": "forbidden",
                             "redirect": "redirect_rejected", "invalid": "rejected", "wrong_status": "rejected",
                             "bad_ack": "invalid_acknowledgement", "bad_json": "invalid_acknowledgement",
                             "oversized": "response_too_large", "tls": "network_error",
                             "slow": "network_error"}.items():
            report.unlink(missing_ok=True)
            before = len(received)
            started = time.monotonic()
            response = fcgi(port, mode)
            assert response == b'{"ok":true}', (mode, response)
            response_elapsed = time.monotonic() - started
            if mode in ("slow", "delayed_ack"):
                assert response_elapsed < .5, "Telemetry delayed the MCP response"
            deadline = time.monotonic() + 3
            while not report.exists() and time.monotonic() < deadline:
                time.sleep(.01)
            result = json.loads(report.read_text())
            assert result["reason"] == reason, (mode, result)
            assert result["stats"]["queued"] == 0
            assert result["stats"]["dropped"]["invalid_event"] == 1
            assert result["accepted"] == (1 if reason == "accepted" else 0)
            assert len(received) - before == (0 if mode == "tls" else 1), "Retry or redirect was followed"
            elapsed = time.monotonic() - started
            assert elapsed < (5.5 if mode == "delayed_ack" else 1.5), "SDK exceeded its HTTP timeout budget"
            if mode == "delayed_ack":
                assert elapsed >= 2.2, "Delayed acknowledgement was not exercised"
        gate.set()
        assert not (work / "php.log").exists(), "PHP emitted errors"
        print("PHP-FPM: response before delivery; 202, 4xx/5xx, 429, redirect, malformed ACK, body cap, TLS and timeout passed")
    finally:
        if sys.exc_info()[0] is not None:
            for name in ("php.log", "fpm.log"):
                if (work / name).exists():
                    print((work / name).read_text()[-3000:])
        gate.set()
        process.terminate()
        try:
            process.wait(timeout=3)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait()
        collector.shutdown()
        tls.shutdown()
