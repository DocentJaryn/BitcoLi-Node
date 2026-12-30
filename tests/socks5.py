#!/usr/bin/env python3
"""Minimal SOCKS5 proxy that stands in for Tor in the tests. Usage: socks5.py PORT"""
import select
import socket
import socketserver
import struct
import sys


class Handler(socketserver.BaseRequestHandler):
    def handle(self):
        c = self.request
        c.recv(1 + 1 + 255)
        c.sendall(b"\x05\x00")
        kind = c.recv(4)[3]
        host = socket.inet_ntoa(c.recv(4)) if kind == 1 else c.recv(c.recv(1)[0]).decode()
        port = struct.unpack("!H", c.recv(2))[0]
        with socket.create_connection((host, port)) as s:
            c.sendall(b"\x05\x00\x00\x01" + bytes(6))
            while True:
                for ready in select.select([c, s], [], [])[0]:
                    data = ready.recv(65536)
                    if not data:
                        return
                    (s if ready is c else c).sendall(data)


socketserver.ThreadingTCPServer.allow_reuse_address = True
socketserver.ThreadingTCPServer.daemon_threads = True
socketserver.ThreadingTCPServer(("127.0.0.1", int(sys.argv[1])), Handler).serve_forever()
