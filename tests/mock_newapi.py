#!/usr/bin/env python3
"""
NewAPI 模拟网关 (仅用于发版门禁的额度兑换验收测试)

模拟接口:
  GET  /api/user/search?keyword=xxx  → 模糊检索 (含精确命中的用户; 无命中时返回无关用户以验证精确匹配)
  POST /api/user/manage              → action=add_quota 加额度; id=1002 模拟发放失败
  GET  /__state                      → 查询模拟网关内部状态 (已发放额度记录)
"""
import argparse
import json
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

USERS = [
    {"id": 1001, "username": "mock_alice", "display_name": "Alice", "group": "default", "quota": 0},
    {"id": 1002, "username": "mock_fail", "display_name": "Fail", "group": "default", "quota": 0},
]
STATE = {"granted": {}, "manage_calls": 0, "search_calls": 0}
LOCK = threading.Lock()


class Handler(BaseHTTPRequestHandler):
    def log_message(self, fmt, *args):
        pass

    def _send(self, code, payload):
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        parsed = urlparse(self.path)
        if parsed.path == "/__state":
            with LOCK:
                self._send(200, json.loads(json.dumps(STATE)))
            return
        if parsed.path == "/api/user/search":
            keyword = (parse_qs(parsed.query).get("keyword") or [""])[0].strip().lower()
            with LOCK:
                STATE["search_calls"] += 1
                items = [u for u in USERS if keyword and keyword in u["username"].lower()]
                if not items:
                    # 故意返回无关用户, 验证调用方按 username 精确匹配而不是取第一条
                    items = [dict(USERS[0], username="decoy_other", id=9999)]
            self._send(200, {"success": True, "message": "", "data": {"page": 1, "page_size": 10, "total": len(items), "items": items}})
            return
        self._send(404, {"success": False, "message": "not found"})

    def do_POST(self):
        parsed = urlparse(self.path)
        if parsed.path != "/api/user/manage":
            self._send(404, {"success": False, "message": "not found"})
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
            body = json.loads(self.rfile.read(length) or b"{}")
        except Exception:
            self._send(200, {"success": False, "message": "Invalid parameters"})
            return
        with LOCK:
            STATE["manage_calls"] += 1
            uid = int(body.get("id") or 0)
            mode = body.get("mode")
            quota = int(body.get("value") or 0)
            if body.get("action") != "add_quota" or mode != "add" or uid <= 0 or quota <= 0:
                self._send(200, {"success": False, "message": "Invalid parameters"})
                return
            if uid == 1002:
                # 模拟网关发放失败 (用于验证回滚)
                self._send(200, {"success": False, "message": "mock gateway failure"})
                return
            STATE["granted"][str(uid)] = STATE["granted"].get(str(uid), 0) + quota
        self._send(200, {"success": True, "message": ""})


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=18099)
    args = ap.parse_args()
    ThreadingHTTPServer(("127.0.0.1", args.port), Handler).serve_forever()


if __name__ == "__main__":
    main()
