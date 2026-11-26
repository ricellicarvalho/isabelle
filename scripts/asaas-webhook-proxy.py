#!/usr/bin/env python3
"""Expose the local Isabelle invoice webhook to a tunnel on this host."""

from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

WEBHOOK_PATH = "/api/webhooks/asaas/invoices"


class WebhookProxy(BaseHTTPRequestHandler):
    def do_POST(self):
        if self.path != WEBHOOK_PATH:
            self.send_error(404)
            return

        try:
            size = int(self.headers.get("Content-Length", ""))
        except ValueError:
            self.send_error(411)
            return

        if not 0 < size <= 128 * 1024:
            self.send_error(413)
            return

        upstream = HTTPConnection("127.0.0.1", 8006, timeout=8)
        try:
            upstream.request(
                "POST",
                WEBHOOK_PATH,
                body=self.rfile.read(size),
                headers={
                    "Host": "admin.institutoalvesneves.local",
                    "Content-Type": self.headers.get("Content-Type", ""),
                    "Accept": "application/json",
                    "asaas-access-token": self.headers.get("asaas-access-token", ""),
                },
            )
            response = upstream.getresponse()
            status = response.status
        except OSError:
            status = 502
        finally:
            upstream.close()

        self.send_response(status)
        self.send_header("Content-Length", "0")
        self.end_headers()

    def do_GET(self):
        self.send_error(404)


if __name__ == "__main__":
    ThreadingHTTPServer(("127.0.0.1", 18006), WebhookProxy).serve_forever()
