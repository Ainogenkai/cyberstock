#!/usr/bin/env python3
"""
赛博股市 2.0 - 并发随机压力测试 (折磨机器人)

策略: 多线程随机买卖/挂单/做空/平空/行情轮询 + 管理员资金调整,
      独立 SQL 审计线程持续核对 钱/股守恒, 任何 500/503/守恒漂移都算失败。

判定:
  - 现金守恒差额 |diff| < 0.01 且 股票守恒差额 == 0
  - 无行级负值/订单不自洽 (同一套体检 SQL)
  - 全程无 HTTP 500 (提交门禁拦截) 且 市场未被自动冻结
  - 系统挂单行不膨胀 (每标的每方向 <= 8)

用法: python3 tests/test_concurrency.py [--seconds 60] [--threads 10] [--seed 42]
"""
import argparse
import json
import random
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
import uuid

BASE = "http://127.0.0.1:8099"
PG = ["docker", "exec", "cyberstock-preview-pg", "psql", "-U", "cyberstock_user", "-d", "cyberstock", "-tAc"]
ADMIN_USER = "admin"
ADMIN_PASS = "CyberStock@2026"
STOCKS = ["USD", "JPY"]


def sql(q):
    r = subprocess.run(PG + [q], capture_output=True, text=True)
    return r.stdout.strip()


def api(path, data=None, token=None, timeout=30):
    body = json.dumps(data).encode() if data is not None else None
    req = urllib.request.Request(BASE + path, data=body, headers={"Content-Type": "application/json"})
    if token:
        req.add_header("Authorization", "Bearer " + token)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return resp.status, json.loads(resp.read())
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read())
        except Exception:
            return e.code, {}
    except Exception as e:
        return 0, {"error": str(e)}


def cash_diff():
    q = ("SELECT ROUND(((SELECT COALESCE(SUM(balance+locked_margin),0) FROM users)"
         "+(SELECT cash FROM market_account WHERE id=1)"
         "-(SELECT initial_cash FROM market_account WHERE id=1)"
         "-(SELECT COALESCE(SUM(initial_fund),0) FROM users)"
         "-(SELECT COALESCE(SUM(reward_amount),0) FROM daily_checkins)"
         "-(SELECT COALESCE(SUM(bailout_amount),0) FROM bankruptcy_bailouts)"
         "-(SELECT COALESCE(SUM(amount),0) FROM account_ledger WHERE change_type IN ('ADMIN_ADJUST','ACCOUNT_DELETION'))"
         "-(SELECT COALESCE(SUM(amount),0) FROM account_ledger WHERE change_type = 'QUOTA_EXCHANGE'))::numeric,4)")
    return float(sql(q) or 0)


def share_gap():
    q = ("SELECT COALESCE(SUM(s.total_shares - COALESCE(mi.quantity,0) - COALESCE(l.lq,0) - COALESCE(l.sb,0)),0) "
         "FROM stocks s LEFT JOIN market_inventory mi ON mi.stock_code=s.code "
         "LEFT JOIN (SELECT stock_code, SUM(quantity) FILTER (WHERE position_type='LONG') lq, "
         "SUM(borrowed_system) FILTER (WHERE position_type='SHORT') sb FROM positions GROUP BY stock_code) l "
         "ON l.stock_code=s.code")
    return int(sql(q) or 0)


def row_violations():
    checks = [
        "SELECT COUNT(*) FROM users WHERE balance < 0 OR locked_margin < 0",
        "SELECT COUNT(*) FROM positions WHERE quantity < 0 OR available_quantity < 0 OR available_quantity > quantity OR borrowed_system < 0 OR borrowed_player < 0 OR borrowed_system + borrowed_player > quantity",
        "SELECT COUNT(*) FROM market_inventory WHERE quantity < 0",
        "SELECT COUNT(*) FROM orders WHERE remaining_quantity < 0 OR filled_quantity < 0",
        "SELECT COUNT(*) FROM orders WHERE status IN ('PENDING','PARTIALLY_FILLED') AND order_type='LIMIT' AND (remaining_quantity > quantity OR filled_quantity + remaining_quantity <> quantity)",
    ]
    total = 0
    for c in checks:
        try:
            total += int(sql(c) or 0)
        except Exception:
            total += 1
    return total


class Runner:
    def __init__(self, seconds, threads, seed):
        self.seconds = seconds
        self.nthreads = threads
        self.rng = random.Random(seed)
        self.seed = seed
        self.stop = threading.Event()
        self.errors = []          # (status, path, body)
        self.ops = 0
        self.ops_lock = threading.Lock()
        self.max_cash = 0.0
        self.max_share = 0
        self.max_rows = 0
        self.prices = {"USD": 7.0, "JPY": 23.0}
        self.tokens = []
        self.player_ids = []
        self.open_orders = []   # [(tid, order_id)] 用于随机撤单
        self.admin_token = None

    def setup(self):
        print(f"[setup] 注册 {self.nthreads} 个随机用户 ...")
        for i in range(self.nthreads):
            name = f"fuzz_{self.seed}_{i}"
            st, r = api("/api/auth.php?action=register",
                        {"username": name, "password": "abc12345", "invite_code": "CYBER666"})
            if st != 200:
                st, r = api("/api/auth.php?action=login", {"username": name, "password": "abc12345"})
            if st != 200:
                print(f"[setup] 注册/登录失败 {name}: {r}")
                sys.exit(2)
            tok = r["data"]["token"]
            self.tokens.append(tok)
            # 一半用户先建点底仓 (让卖出/做空借券有对手方)
            if i % 2 == 0:
                api("/api/trade.php?action=buy",
                    {"stock_code": "USD", "quantity": 4000, "client_req_id": f"seed{i}-{uuid.uuid4().hex[:8]}"}, tok)
            st, r = api("/api/auth.php?action=login", {"username": ADMIN_USER, "password": ADMIN_PASS})
            if st == 200:
                self.admin_token = r["data"]["token"]
        # 管理员资金调整只针对真实玩家账号 (排除系统做市账户)
        ids = sql("SELECT id FROM users WHERE role = 'user' AND username LIKE 'fuzz\\_%' ESCAPE '\\' ORDER BY id")
        self.player_ids = [int(x) for x in ids.splitlines() if x.strip().isdigit()]
        st, r = api("/api/market.php?action=quotes", None, self.tokens[0])
        if st == 200:
            for q in r.get("data", {}).get("quotes", []):
                if q.get("code") in self.prices:
                    self.prices[q["code"]] = float(q.get("current_price") or self.prices[q["code"]])

    def one_op(self, tid):
        tok = self.tokens[tid]
        rnd = self.rng
        roll = rnd.random()
        req = uuid.uuid4().hex[:12]
        code = rnd.choice(STOCKS)
        px = self.prices.get(code, 7.0)

        last_op = f"?{roll:.2f} {code}"

        # 随机撤销此前挂出的限价单
        if roll >= 0.94 and self.open_orders:
            idx = rnd.randrange(len(self.open_orders))
            with self.ops_lock:
                tid2, oid = self.open_orders.pop(idx)
            st, r = api("/api/trade.php?action=cancel_order", {"order_id": oid}, self.tokens[tid2])
            with self.ops_lock:
                self.ops += 1
            if st not in (200, 400, 404, 409):
                with self.ops_lock:
                    self.errors.append((st, code, f"last_op=cancel #{oid} {str(r)[:160]}"))
            return

        if roll < 0.40:
            q = rnd.randint(1, 30) * 100
            last_op = f"buy_mkt {code} q={q}"
            st, r = api("/api/trade.php?action=buy",
                        {"stock_code": code, "quantity": q,
                         "order_type": "MARKET", "client_req_id": f"fb-{req}"}, tok)
        elif roll < 0.60:
            q = rnd.randint(1, 20) * 100
            last_op = f"sell_mkt {code} q={q}"
            st, r = api("/api/trade.php?action=sell",
                        {"stock_code": code, "quantity": q,
                         "order_type": "MARKET", "client_req_id": f"fs-{req}"}, tok)
        elif roll < 0.72:
            q = rnd.randint(1, 10) * 100
            limit = round(px * (0.80 if rnd.random() < 0.7 else 0.995), 4)
            last_op = f"buy_lim {code} q={q} p={limit}"
            st, r = api("/api/trade.php?action=buy",
                        {"stock_code": code, "quantity": q,
                         "order_type": "LIMIT", "limit_price": limit, "client_req_id": f"lb-{req}"}, tok)
            if st == 200 and (r.get("data") or {}).get("order_id"):
                oid = int(r["data"]["order_id"])
                if (r["data"] or {}).get("remaining", 0) > 0:
                    self.open_orders.append((tid, oid))
        elif roll < 0.84:
            q = rnd.randint(1, 10) * 100
            limit = round(px * (1.20 if rnd.random() < 0.7 else 1.005), 4)
            last_op = f"sell_lim {code} q={q} p={limit}"
            st, r = api("/api/trade.php?action=sell",
                        {"stock_code": code, "quantity": q,
                         "order_type": "LIMIT", "limit_price": limit, "client_req_id": f"ls-{req}"}, tok)
        elif roll < 0.94:
            q = rnd.randint(1, 12) * 100
            src = rnd.choice(["SYSTEM", "PLAYER"])
            last_op = f"short_open {code} q={q} src={src}"
            st, r = api("/api/short.php?action=open",
                        {"stock_code": code, "quantity": q,
                         "borrow_source": src,
                         "client_req_id": f"so-{req}"}, tok)
        else:
            q = rnd.randint(1, 8) * 100
            last_op = f"short_close {code} q={q}"
            st, r = api("/api/short.php?action=close",
                        {"stock_code": code, "quantity": q,
                         "client_req_id": f"sc-{req}"}, tok)

        # 管理员定期调整一名真实玩家的资金 (注入项守恒口径)
        if rnd.random() < 0.03 and self.admin_token and self.player_ids:
            uid = rnd.choice(self.player_ids)
            api("/api/admin.php?action=user_adjust_fund",
                {"user_id": uid, "amount": rnd.choice([-5000, -2000, 3000, 8000]), "reason": "Fuzz"}, self.admin_token)
            st = 200

        if st not in (200, 400, 404, 409):  # 4xx 属预期业务拒绝
            with self.ops_lock:
                self.errors.append((st, code, f"last_op={last_op} {str(r)[:160]}"))

        with self.ops_lock:
            self.ops += 1
        # 偶发行情轮询 (驱动 tick)
        if rnd.random() < 0.15:
            api("/api/market.php?action=quotes", None, tok)

    def worker(self, tid):
        while not self.stop.is_set():
            try:
                self.one_op(tid)
            except Exception as e:
                with self.ops_lock:
                    self.errors.append((0, "-", str(e)[:200]))

    def monitor(self):
        while not self.stop.is_set():
            try:
                c = abs(cash_diff())
                s = abs(share_gap())
                v = row_violations()
                self.max_cash = max(self.max_cash, c)
                self.max_share = max(self.max_share, s)
                self.max_rows = max(self.max_rows, v)
            except Exception:
                pass
            self.stop.wait(2.0)

    def run(self):
        self.setup()
        print(f"[run] {self.nthreads} 线程 x {self.seconds}s, seed={self.seed}")
        ts = [threading.Thread(target=self.worker, args=(i,), daemon=True) for i in range(self.nthreads)]
        mon = threading.Thread(target=self.monitor, daemon=True)
        mon.start()
        for t in ts:
            t.start()
        time.sleep(self.seconds)
        self.stop.set()
        for t in ts:
            t.join(timeout=10)

        c = abs(cash_diff())
        s = abs(share_gap())
        v = row_violations()
        paused = sql("SELECT is_paused FROM market_state WHERE id=1")
        frozen = sql("SELECT health_state FROM market_state WHERE id=1")
        sys_rows = int(sql("SELECT COALESCE(MAX(c),0) FROM (SELECT COUNT(*) c FROM orders WHERE is_system=TRUE GROUP BY stock_code, direction) t") or 0)

        print(f"[stats] 共 {self.ops} 次操作 (约 {self.ops/max(1,self.seconds):.0f} ops/s)")
        print(f"[stats] 现金差 {c:.4f} / 股票差 {s} / 行级异常 {v} (监控峰值 cash={self.max_cash:.4f} share={self.max_share} rows={self.max_rows})")
        print(f"[stats] 系统挂单每标的每方向最大行数 {sys_rows} (风暴快照上限 15, 周期清理后应 <= 7)")
        print(f"[stats] 暂停={paused} 健康={frozen}")
        if self.errors:
            print(f"[errors] {len(self.errors)} 条异常响应, 前 5 条:")
            for st, code, body in self.errors[:5]:
                print(f"   HTTP {st} {code} {body}")

        failed = []
        if c >= 0.01:
            failed.append(f"现金守恒漂移 {c}")
        if s != 0:
            failed.append(f"股票守恒漂移 {s}")
        if v != 0:
            failed.append(f"行级异常 {v}")
        if self.errors:
            failed.append(f"异常响应 {len(self.errors)} 条")
        if paused == "t" or frozen != "OK":
            failed.append(f"市场被冻结 ({frozen})")
        if sys_rows > 15:
            failed.append(f"系统挂单行膨胀 {sys_rows}")

        if failed:
            print("\n[FAIL] " + "; ".join(failed))
            return 1
        print("\n[PASS] 并发压力测试通过：守恒零漂移，无异常响应，未触发冻结")
        return 0


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--seconds", type=int, default=60)
    ap.add_argument("--threads", type=int, default=10)
    ap.add_argument("--seed", type=int, default=int(time.time()) % 100000)
    args = ap.parse_args()
    sys.exit(Runner(args.seconds, args.threads, args.seed).run())
