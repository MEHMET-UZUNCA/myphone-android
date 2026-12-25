#!/usr/bin/env python3
"""Company directory like the one of MyPhone module, with test data."""
import hashlib, hmac, json, sys, time
from http.server import BaseHTTPRequestHandler, HTTPServer

CONTACTS = [("201", "Test Kullanıcı", "Otel", "Bilgi İşlem"), ("210", "Ayşe Yılmaz", "Otel", "Resepsiyon"), ("220", "Fatma Kaya", "Otel", "Kat Hizmetleri"),
            ("301", "Mehmet Şahin", "Casino", "Kasa"), ("302", "İpek Aydın", "Casino", "Kasa"), ("310", "Umut Çelik", "Casino", "Güvenlik")]


class Directory(BaseHTTPRequestHandler):
    def do_GET(self):
        ext, ts = self.headers.get("X-MyPhone-Extension", ""), self.headers.get("X-MyPhone-Time", "0")
        good = hmac.new(b"test-only", f"{ext}:{ts}".encode(), hashlib.sha256).hexdigest()
        ok = self.path == "/myphone/directory.php" and ext == "201" and abs(time.time() - int(ts)) < 600 and hmac.compare_digest(good, self.headers.get("X-MyPhone-Signature", ""))
        body = json.dumps({"contacts": [dict(zip(("extension", "name", "company", "department"), c)) for c in CONTACTS]} if ok else {}).encode()
        self.send_response(200 if ok else 401)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)
        sys.stdout.write(f"DIRECTORY {'OK' if ok else 'REFUSED'}\n")
        sys.stdout.flush()

    def log_message(self, *a):
        pass


HTTPServer(("0.0.0.0", 80), Directory).serve_forever()
