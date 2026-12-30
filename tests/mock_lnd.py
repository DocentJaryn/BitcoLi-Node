#!/usr/bin/env python3
"""Fake LND REST API for the tests.

Usage: mock_lnd.py PORT WORKDIR   (WORKDIR holds cert.pem, key.pem, settled.jsonl)

The behaviour is encoded in the invoice: lnx<payment hash>x<amount msat>x<mode>
  ok        paid at once                    failed    LND reports FAILED
  reject    refused before it starts        inflight  stays in flight
  exists    LND says it was already paid    drop      connection closed without an answer
  fee       paid with a routing fee of 1500 msat
"""
import base64
import json
import os
import re
import ssl
import sys
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT, WORKDIR = int(sys.argv[1]), sys.argv[2]
PREIMAGE = "00" * 32
modes = {}
sent = []


def result(status, **kw):
    return {"result": {"status": status, "fee_msat": "0", **kw}}


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, *messages, code=200):
        body = b"".join(json.dumps(m).encode() + b"\n" for m in messages)
        self.send_response(code)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        path = self.path.split("?")[0]
        if path == "/sent":
            return self.reply(sent)
        if path.startswith("/v1/payreq/"):
            m = re.fullmatch(r"lnx([0-9a-f]{64})x(\d+)x(\w+)", path.split("/")[-1])
            if not m:
                return self.reply({"code": 2, "message": "invalid invoice"}, code=500)
            modes[m[1]] = m[3]
            return self.reply({"payment_hash": m[1], "num_msat": m[2],
                               "timestamp": str(int(time.time())), "expiry": "3600"})
        if path.startswith("/v2/router/track/"):
            mode = modes.get(base64.urlsafe_b64decode(path.split("/")[-1]).hex())
            if mode == "ok":
                return self.reply(result("SUCCEEDED", payment_preimage=PREIMAGE))
            if mode == "fee":
                return self.reply(result("SUCCEEDED", payment_preimage=PREIMAGE, fee_msat="1500"))
            if mode == "failed":
                return self.reply(result("FAILED", failure_reason="FAILURE_REASON_NO_ROUTE"))
            if mode in ("inflight", "drop"):
                # LND keeps the stream open until the payment ends
                self.send_response(200)
                self.end_headers()
                self.wfile.write(json.dumps(result("IN_FLIGHT")).encode() + b"\n")
                self.wfile.flush()
                return time.sleep(10)
            return self.reply({"error": {"code": 5, "message": "payment isn't initiated"}}, code=404)
        if path == "/v1/invoices/subscribe":
            index = int(re.search(r"settle_index=(\d+)", self.path)[1])
            with open(os.path.join(WORKDIR, "settled.jsonl")) as f:
                items = [json.loads(line) for line in f]
            time.sleep(0.5)
            return self.reply(*[i for i in items if int(i["result"]["settle_index"]) > index])
        if path == "/v1/payments":
            return self.reply({"payments": [
                {"payment_hash": "ab" * 32, "value_msat": "5000", "fee_msat": "1",
                 "status": "SUCCEEDED", "creation_date": str(int(time.time()))}]})
        if path == "/v1/invoices":
            return self.reply({"invoices": []})
        self.reply({"code": 12, "message": "unknown path"}, code=501)

    def do_POST(self):
        data = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        if self.path == "/v1/invoices":
            h = os.urandom(32)
            return self.reply({"payment_request": f"lnx{h.hex()}x{data['value_msat']}xok",
                               "r_hash": base64.b64encode(h).decode()})
        if self.path == "/v2/router/send":
            sent.append(data)
            _, h, _, mode = re.fullmatch(r"(lnx)([0-9a-f]{64})x(\d+)x(\w+)", data["payment_request"]).groups()
            if mode == "ok":
                return self.reply(result("IN_FLIGHT"), result("SUCCEEDED", payment_preimage=PREIMAGE))
            if mode == "fee":
                return self.reply(result("IN_FLIGHT"), result("SUCCEEDED", payment_preimage=PREIMAGE, fee_msat="1500"))
            if mode == "failed":
                return self.reply(result("IN_FLIGHT"), result("FAILED", failure_reason="FAILURE_REASON_NO_ROUTE"))
            if mode == "exists":
                return self.reply({"error": {"code": 6, "message": "invoice is already paid"}}, code=409)
            if mode == "reject":
                return self.reply({"error": {"code": 2, "message": "rejected"}}, code=500)
            return self.close_connection
        self.reply({"code": 12, "message": "unknown path"}, code=501)


server = ThreadingHTTPServer(("127.0.0.1", PORT), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(os.path.join(WORKDIR, "cert.pem"), os.path.join(WORKDIR, "key.pem"))
server.socket = context.wrap_socket(server.socket, server_side=True)
server.serve_forever()
