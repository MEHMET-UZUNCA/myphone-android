#!/usr/bin/env python3
"""Company directory like the one of MyPhone module, with test data."""
import hashlib, hmac, json, sys, time
from http.server import BaseHTTPRequestHandler, HTTPServer

CONTACTS = [("201", "Test Kullanıcı", "Otel", "Bilgi İşlem"), ("210", "Ayşe Yılmaz", "Otel", "Resepsiyon"), ("220", "Fatma Kaya", "Otel", "Kat Hizmetleri"),
            ("301", "Mehmet Şahin", "Casino", "Kasa"), ("302", "İpek Aydın", "Casino", "Kasa"), ("310", "Umut Çelik", "Casino", "Güvenlik")]
PHOTOS = {"210": open(__file__.replace("directory.py", "photo.jpg"), "rb").read()}
MORE = {"210": {"mobile": "+90 532 000 00 10", "email": "ayse@example.com", "photo": hashlib.md5(PHOTOS["210"]).hexdigest()[:12]}}


class Directory(BaseHTTPRequestHandler):
    def do_GET(self):
        ext, ts = self.headers.get("X-MyPhone-Extension", ""), self.headers.get("X-MyPhone-Time", "0")
        page, _, number = self.path.partition("?number=")
        message = f"photo:{ext}:{ts}:{number}" if number else f"{ext}:{ts}"
        good = hmac.new(b"test-only", message.encode(), hashlib.sha256).hexdigest()
        ok = page == "/myphone/" + ("photo.php" if number else "directory.php") and number in ("", *PHOTOS) and ext == "201" and abs(time.time() - int(ts)) < 600 and hmac.compare_digest(good, self.headers.get("X-MyPhone-Signature", ""))
        body = json.dumps({"contacts": [{**dict(zip(("extension", "name", "company", "department"), c)), "mobile": "", "email": "", "photo": "", **MORE.get(c[0], {})} for c in CONTACTS]} if ok else {}).encode()
        if ok and number:
            body = PHOTOS[number]
        self.send_response(200 if ok else 401)
        self.send_header("Content-Type", "image/jpeg" if ok and number else "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)
        sys.stdout.write(f"{'PHOTO' if number else 'DIRECTORY'} {'OK' if ok else 'REFUSED'}\n")
        sys.stdout.flush()

    def log_message(self, *a):
        pass


HTTPServer(("0.0.0.0", 80), Directory).serve_forever()
