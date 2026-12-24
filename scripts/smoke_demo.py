#!/usr/bin/env python3
"""Real loopback HTTP + durable SQLite proof; no external services or data."""
from __future__ import annotations
import base64
import concurrent.futures
import hashlib
import hmac
import json
import os
from pathlib import Path
import secrets
import socket
import sqlite3
import subprocess
import tempfile
import threading
import time
import urllib.error
import urllib.request
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("DISPATCH_DEMO_PHP", "php")


def run(env: dict[str, str], *args: str) -> str:
    result = subprocess.run([PHP, "artisan", *args], cwd=ROOT, env=env,
                            check=True, capture_output=True, text=True)
    return result.stdout.strip()


def send(port: int, secret: str, payload: dict, *, bad=False) -> tuple[int, dict]:
    body = json.dumps(payload, separators=(",", ":")).encode()
    timestamp = str(int(time.time()))
    digest = hmac.new(secret.encode(), timestamp.encode() + b"." + body, hashlib.sha256).hexdigest()
    req = urllib.request.Request(f"http://127.0.0.1:{port}/webhooks/dispatch", data=body, method="POST",
                                 headers={"Content-Type": "application/json", "Accept": "application/json",
                                          "X-Dispatch-Timestamp": timestamp,
                                          "X-Dispatch-Signature": "sha256=" + ("0" * 64 if bad else digest)})
    try:
        with urllib.request.urlopen(req, timeout=10) as res:
            return res.status, json.load(res)
    except urllib.error.HTTPError as error:
        return error.code, json.load(error)


def serve_partner(db_path: Path, token: str):
    with sqlite3.connect(db_path) as db:
        db.execute("CREATE TABLE drafts (key TEXT PRIMARY KEY, request_hash TEXT NOT NULL, draft_id TEXT NOT NULL)")
        db.execute("CREATE TABLE attempts (id INTEGER PRIMARY KEY, key TEXT NOT NULL)")

    class MockPartner(BaseHTTPRequestHandler):
        def log_message(self, *_args):  # no secrets/payloads in logs
            pass

        def do_POST(self):
            if self.path != "/drafts" or self.headers.get("Authorization") != f"Bearer {token}":
                return self.reply(401, {"error": "unauthorized"})

            key = self.headers.get("Idempotency-Key", "")
            if not key or len(key) > 64:
                return self.reply(400, {"error": "missing_key"})

            data = self.rfile.read(int(self.headers.get("Content-Length", "0")))
            body_hash = hashlib.sha256(data).hexdigest()
            with sqlite3.connect(db_path, timeout=10) as db:
                db.execute("BEGIN IMMEDIATE")
                db.execute("INSERT INTO attempts(key) VALUES (?)", (key,))
                row = db.execute("SELECT request_hash, draft_id FROM drafts WHERE key = ?", (key,)).fetchone()
                if row:
                    status, value = (200, {"draft_id": row[1]}) if row[0] == body_hash else (409, {"error": "key_conflict"})
                else:
                    # Model the ambiguous case: downstream accepted the operation
                    # but the caller receives a transient failure response.
                    draft = "DEMO_" + uuid.uuid4().hex[:12]
                    db.execute("INSERT INTO drafts VALUES (?, ?, ?)", (key, body_hash, draft))
                    status, value = 503, {"error": "simulated_failure_after_acceptance"}

            return self.reply(status, value)

        def reply(self, status, value):
            body = json.dumps(value).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)

    server = ThreadingHTTPServer(("127.0.0.1", 0), MockPartner)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    return server, thread


def choose_port() -> int:
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def wait_for_server(port: int, proc: subprocess.Popen) -> None:
    for _ in range(100):
        if proc.poll() is not None:
            raise RuntimeError("Laravel HTTP process exited before becoming ready.")
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=.2):
                return
        except OSError:
            time.sleep(.1)
    raise RuntimeError("Local HTTP server did not start.")


def main() -> None:
    with tempfile.TemporaryDirectory(prefix="dispatchsync-demo-") as temp:
        tmp = Path(temp)
        app_db = tmp / "dispatch.sqlite"
        app_db.touch()
        partner_db = tmp / "partner.sqlite"
        secret, token = secrets.token_hex(32), secrets.token_hex(32)
        event_id = str(uuid.uuid4())
        env = dict(os.environ, APP_ENV="local", APP_DEBUG="false",
                   APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
                   APP_CONFIG_CACHE=str(tmp / "config.php"),
                   DB_CONNECTION="sqlite", DB_DATABASE=str(app_db), DB_URL="",
                   CACHE_STORE="array", SESSION_DRIVER="array",
                   DISPATCH_WEBHOOK_SECRET=secret, DISPATCH_PARTNER_TOKEN=token)
        partner, thread = serve_partner(partner_db, token)
        port = choose_port()
        env["DISPATCH_PARTNER_URL"] = f"http://127.0.0.1:{partner.server_port}/drafts"
        env["APP_URL"] = f"http://127.0.0.1:{port}"
        try:
            run(env, "migrate", "--force", "--no-ansi")
            with (tmp / "http.log").open("w") as output:
                proc = subprocess.Popen([PHP, "-S", f"127.0.0.1:{port}", "-t", "public", "public/index.php"],
                                        cwd=ROOT, env=env, stdout=output, stderr=output)
                try:
                    wait_for_server(port, proc)
                    payload = {"event_id": event_id, "type": "work_order.completed",
                               "work_order_id": "DEMO-WO-001", "customer_ref": "DEMO-CUSTOMER",
                               "completed_at": "2026-12-24T14:00:00Z", "currency": "EUR", "total_minor": 12500}
                    results = {
                        "valid_signature": send(port, secret, payload)[0],
                        "duplicate_event": send(port, secret, payload)[0],
                        "changed_payload": send(port, secret, dict(payload, total_minor=13000))[0],
                        "invalid_signature": send(port, secret, payload, bad=True)[0],
                    }
                    assert results == {"valid_signature": 202, "duplicate_event": 200, "changed_payload": 409, "invalid_signature": 401}, results
                    print("1. Webhook admission:", results, flush=True)

                    # Two independently started worker processes compete for the same record.
                    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                        workers = [pool.submit(run, env, "dispatchsync:work", "--limit=1") for _ in range(2)]
                        messages = [w.result() for w in workers]
                    state = json.loads(run(env, "dispatchsync:status", event_id))
                    assert state["status"] == "pending" and state["attempts"] == 1, state
                    assert state["last_error"] == "partner_http_503", state
                    assert sorted(messages) == ["Processed events: 0", "Processed events: 1"], messages
                    print("2. Competing workers: one claim; partner created draft then returned 503.", flush=True)

                    assert run(env, "dispatchsync:work", "--limit=1") == "Processed events: 0"
                    print("3. Retry is blocked until the real backoff elapses (31 seconds).", flush=True)
                    time.sleep(31)
                    assert run(env, "dispatchsync:work", "--limit=1") == "Processed events: 1"
                    state = json.loads(run(env, "dispatchsync:status", event_id))
                    assert state["status"] == "succeeded" and state["attempts"] == 2, state
                    with sqlite3.connect(partner_db) as db:
                        drafts = db.execute("SELECT COUNT(*), MIN(draft_id) FROM drafts").fetchone()
                        attempts = db.execute("SELECT COUNT(*) FROM attempts").fetchone()[0]
                    assert drafts[0] == 1 and drafts[1] == state["partner_draft_id"] and attempts == 2, (drafts, attempts, state)
                    print(json.dumps({"status": "PASS", "external_http_attempts": attempts, "unique_partner_drafts": drafts[0],
                                      "local_event_status": state["status"], "local_attempt_count": state["attempts"],
                                      "partner_draft_id": state["partner_draft_id"], "admission": results}, indent=2))
                finally:
                    proc.terminate()
                    try:
                        proc.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        proc.kill()
                        proc.wait()
        finally:
            partner.shutdown()
            partner.server_close()
            thread.join(timeout=5)


if __name__ == "__main__":
    main()
