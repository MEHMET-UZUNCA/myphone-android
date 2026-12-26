#!/usr/bin/env python3
"""Answers like Microsoft's login & Graph servers, with test data: fake-graph.py <picture.jpg>"""
import json, sys, urllib.parse
from http.server import BaseHTTPRequestHandler, HTTPServer

PICTURE = open(sys.argv[1], "rb").read()
def user(i, name, phones, enabled=True, **more):
    return {"id": f"id-{i}", "displayName": name, "businessPhones": phones, "accountEnabled": enabled, "mail": None, "jobTitle": None,
            "companyName": None, "department": None, "mobilePhone": None, **more}
PAGES = [[user(1, "Ayşe Şahin", ["+90 392 000 00 00 x202"], mail="ayse@rocks.test", companyName="Casino", department="Kasa", jobTitle="Şef"),
          user(2, "No Extension", []), user(3, "Unknown Extension", ["999"])],
         [user(4, "Old Employee", ["203"], False), user(5, "Old Owner", ["202"], False)]]
busy = {"left": 1}


class Graph(BaseHTTPRequestHandler):
    def answer(self, status, body, kind="application/json", **headers):
        body = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(status)
        for k, v in {"Content-Type": kind, "Content-Length": str(len(body)), **{k.replace("_", "-"): v for k, v in headers.items()}}.items():
            self.send_header(k, v)
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        form = dict(urllib.parse.parse_qsl(self.rfile.read(int(self.headers["Content-Length"])).decode()))
        good = {"grant_type": "client_credentials", "client_id": "app", "client_secret": "se=cr;et~1", "scope": "https://graph.microsoft.com/.default"}
        if self.path == "/tenant/oauth2/v2.0/token" and form == good:
            return self.answer(200, {"access_token": "TOKEN", "token_type": "Bearer", "expires_in": 3599})
        self.answer(401, {"error": "invalid_client", "error_description": "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: 0"})

    def do_GET(self):
        url = urllib.parse.urlparse(self.path)
        query = dict(urllib.parse.parse_qsl(url.query))
        if self.headers.get("Authorization") != "Bearer TOKEN":
            return self.answer(401, {"error": {"message": "Access token is missing"}})
        if url.path == "/v1.0/users" and "businessPhones" in query.get("$select", "") and "accountEnabled" in query["$select"]:
            page = int(query.get("$skiptoken", 0))
            if page and busy["left"]:
                busy["left"] -= 1
                return self.answer(429, {}, Retry_After="1")
            more = {} if page else {"@odata.nextLink": f"http://{self.headers['Host']}/v1.0/users?{url.query}&$skiptoken=1"}
            return self.answer(200, {"value": PAGES[page], **more})
        if url.path == "/v1.0/users/id-1/photo/$value":
            return self.answer(200, PICTURE, "image/jpeg")
        self.answer(404, {"error": {"code": "ImageNotFound", "message": ""}})

    def log_message(self, *a):
        pass


HTTPServer(("127.0.0.1", 5997), Graph).serve_forever()
