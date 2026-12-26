#!/usr/bin/env python3
"""
赛博股市 2.0 - HTTP 端到端验收测试

覆盖:
  1. 注册/登录/买卖/限价挂单与超挂防护
  2. 做空双轨 (借系统券/借玩家券) + 借券计数 + 平仓归还
  3. 签到/管理员资金调整/注销账户 的守恒口径
  4. 健康门禁: 人为破坏守恒 → 交易被撤销 + 自动冻结 → 修复 → 管理员解冻
  5. 每阶段用独立 SQL 审计(不依赖应用自身逻辑)校验 钱/股守恒 == 0

运行: python3 tests/test_acceptance.py   (预览需已启动: bash dev/preview.sh start)
"""
import json
import os
import random
import subprocess
import sys
import time
import urllib.error
import urllib.request

BASE = "http://127.0.0.1:8099"
PG = ["docker", "exec", "cyberstock-preview-pg", "psql", "-U", "cyberstock_user", "-d", "cyberstock", "-tAc"]
ADMIN_USER = "admin"
ADMIN_PASS = "CyberStock@2026"

ok = 0
fail = 0


def check(name, cond, extra=""):
    global ok, fail
    if cond:
        ok += 1
        print(f"  ✓ {name}")
    else:
        fail += 1
        print(f"  ✗ {name}  {extra}")


def sql(q):
    r = subprocess.run(PG + [q], capture_output=True, text=True)
    return r.stdout.strip()


def api(path, data=None, token=None, method=None):
    body = json.dumps(data).encode() if data is not None else None
    req = urllib.request.Request(BASE + path, data=body, method=method,
                                 headers={"Content-Type": "application/json"})
    if token:
        req.add_header("Authorization", "Bearer " + token)
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            return resp.status, json.loads(resp.read())
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read())
        except Exception:
            return e.code, {}


def register(name):
    st, r = api("/api/auth.php?action=register",
                {"username": name, "password": "abc12345", "invite_code": "CYBER666"})
    if st != 200:
        st, r = api("/api/auth.php?action=login", {"username": name, "password": "abc12345"})
    return r["data"]["token"]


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


def conservation(name):
    c = cash_diff()
    s = share_gap()
    check(f"{name} 时守恒", abs(c) < 0.01 and s == 0, f"cash={c} shares={s}")


sfx = str(random.randint(100000, 999999))
print("=== [1] 基础买卖 ===")
seller = f"e2e_sell_{sfx}"
buyer = f"e2e_buy_{sfx}"
ts = register(seller)
tb = register(buyer)

st, r = api("/api/trade.php?action=buy",
            {"stock_code": "USD", "quantity": 1000, "order_type": "MARKET", "client_req_id": f"b1{sfx}"}, ts)
check("市价买入 1000 股", st == 200 and r.get("data", {}).get("quantity") == 1000, r)

st, r = api("/api/trade.php?action=buy",
            {"stock_code": "USD", "quantity": 500, "order_type": "LIMIT", "limit_price": 0.5,
             "client_req_id": f"b2{sfx}"}, ts)
check("限价买单挂单成功", st == 200, r)

st, r = api("/api/trade.php?action=sell",
            {"stock_code": "USD", "quantity": 1000, "order_type": "LIMIT", "limit_price": 99.0,
             "client_req_id": f"s1{sfx}"}, ts)
check("限价卖单挂单成功", st == 200, r)

st, r = api("/api/trade.php?action=sell",
            {"stock_code": "USD", "quantity": 1000, "order_type": "LIMIT", "limit_price": 99.0,
             "client_req_id": f"s2{sfx}"}, ts)
check("超持仓挂卖单被拒 (防超卖)", st != 200, r)

st, r = api("/api/trade.php?action=buy",
            {"stock_code": "USD", "quantity": 100, "client_req_id": f"b1{sfx}"}, ts)
check("重复 client_req_id 被拒 (幂等)", st != 200, r)

st, r = api("/api/trade.php?action=sell",
            {"stock_code": "USD", "quantity": 200, "order_type": "MARKET", "client_req_id": f"s3{sfx}"}, ts)
check("市价卖出 200 股", st == 200, r)
conservation("基础买卖后")

print("=== [1.5] 自成交防护 (自己不能吃自己的挂单) ===")
self_u = f"e2e_self_{sfx}"
t_self = register(self_u)
st, r = api("/api/trade.php?action=buy", {"stock_code": "USD", "quantity": 500, "client_req_id": f"st0{sfx}"}, t_self)
check("自成交测试: 建仓", st == 200, r)
px = float(sql("SELECT current_price FROM stocks WHERE code='USD'"))
own_limit = round(px * 1.001, 4)
st, r = api("/api/trade.php?action=sell",
            {"stock_code": "USD", "quantity": 500, "order_type": "LIMIT", "limit_price": own_limit,
             "client_req_id": f"st1{sfx}"}, t_self)
check("自成交测试: 挂出略高于现价的自家卖单", st == 200 and r.get("data", {}).get("remaining", 0) == 500, r)
st, r = api("/api/trade.php?action=buy", {"stock_code": "USD", "quantity": 500, "client_req_id": f"st2{sfx}"}, t_self)
check("自成交测试: 市价买入撮合到系统单而非自家卖单", st == 200, r)
own_status = sql(f"SELECT status FROM orders WHERE client_req_id='st1{sfx}'")
check("自家卖单未被自己吃掉 (仍挂单)", own_status in ("PENDING", "PARTIALLY_FILLED"), own_status)
conservation("自成交防护后")

st, r = api("/api/portfolio.php?action=my_orders", None, t_self)
ids = [int(o["id"]) for o in r.get("data", {}).get("orders", [])]
oid = int(sql(f"SELECT id FROM orders WHERE client_req_id='st1{sfx}'"))
check("挂单列表包含自家卖单", oid in ids, f"{oid} in {ids}")
st, r = api("/api/trade.php?action=cancel_order", {"order_id": oid}, t_self)
check("撤单成功", st == 200, r)
check("撤单后状态=CANCELLED", sql(f"SELECT status FROM orders WHERE client_req_id='st1{sfx}'") == "CANCELLED")
st, r = api("/api/trade.php?action=cancel_order", {"order_id": oid}, t_self)
check("重复撤单被拒", st != 200, r)
st, r = api("/api/trade.php?action=sell",
            {"stock_code": "USD", "quantity": 500, "order_type": "MARKET", "client_req_id": f"st3{sfx}"}, t_self)
check("撤单后可正常卖出原先被占用的持仓", st == 200, r)
conservation("撤单后")

print("=== [2] 做空双轨 (借玩家券 + 借系统券) ===")
shorter = f"e2e_short_{sfx}"
t2 = register(shorter)
uid_lender = int(sql(f"SELECT id FROM users WHERE username='{seller}'"))

inv0 = int(sql("SELECT quantity FROM market_inventory WHERE stock_code='USD'") or 0)
st, r = api("/api/short.php?action=open",
            {"stock_code": "USD", "quantity": 600, "borrow_source": "PLAYER", "client_req_id": f"o1{sfx}"}, t2)
inv1 = int(sql("SELECT quantity FROM market_inventory WHERE stock_code='USD'") or 0)
check("借玩家券开空 600 股", st == 200, r)
check("借玩家券不动系统库存", inv1 == inv0, f"{inv0}->{inv1}")
bs, bp = sql(f"SELECT borrowed_system, borrowed_player FROM positions WHERE user_id=(SELECT id FROM users WHERE username='{shorter}') AND position_type='SHORT'").split("|")
check("借券计数=玩家600", (bs, bp) == ("0", "600"), f"{bs}/{bp}")

st, r = api("/api/short.php?action=open",
            {"stock_code": "USD", "quantity": 400, "borrow_source": "SYSTEM", "client_req_id": f"o2{sfx}"}, t2)
inv2 = int(sql("SELECT quantity FROM market_inventory WHERE stock_code='USD'") or 0)
bs, bp = sql(f"SELECT borrowed_system, borrowed_player FROM positions WHERE user_id=(SELECT id FROM users WHERE username='{shorter}') AND position_type='SHORT'").split("|")
check("借系统券开空 400 股", st == 200, r)
check("系统库存扣减 400", inv2 == inv1 - 400, f"{inv1}->{inv2}")
check("借券计数=系400/玩600", (bs, bp) == ("400", "600"), f"{bs}/{bp}")
conservation("做空开仓后")

st, r = api("/api/short.php?action=close",
            {"stock_code": "USD", "quantity": 500, "client_req_id": f"c1{sfx}"}, t2)
inv3 = int(sql("SELECT quantity FROM market_inventory WHERE stock_code='USD'") or 0)
bs, bp = sql(f"SELECT borrowed_system, borrowed_player FROM positions WHERE user_id=(SELECT id FROM users WHERE username='{shorter}') AND position_type='SHORT'").split("|")
check("混合来源平仓 500 股 (先还系统券)", st == 200, r)
check("系统券归还 400", inv3 == inv2 + 400, f"{inv2}->{inv3}")
check("剩余计数=系0/玩500 (600玩家券被平100)", (bs, bp) == ("0", "500"), f"{bs}/{bp}")

st, r = api("/api/short.php?action=close",
            {"stock_code": "USD", "quantity": 500, "client_req_id": f"c2{sfx}"}, t2)
n = int(sql(f"SELECT COUNT(*) FROM positions WHERE user_id=(SELECT id FROM users WHERE username='{shorter}') AND position_type='SHORT'") or 0)
check("全部平掉空头持仓删除", st == 200 and n == 0, f"{st} rows={n}")
conservation("平空后")

print("=== [3] 签到 / 管理员调整 / 注销 守恒口径 ===")
st, r = api("/api/portfolio.php?action=checkin", {}, t2)
check("签到", st == 200, r)
conservation("签到后")

tb_admin = register(f"e2e_adm_{sfx}")
tok_admin, _, _ = None, None, None
st, r = api("/api/auth.php?action=login", {"username": ADMIN_USER, "password": ADMIN_PASS})
tok_admin = r["data"]["token"] if st == 200 else None
check("管理员登录", tok_admin is not None, r)

uid2 = int(sql(f"SELECT id FROM users WHERE username='{shorter}'"))
st, r = api("/api/admin.php?action=user_adjust_fund",
            {"user_id": uid2, "amount": 50000, "reason": "E2E 测试调整"}, tok_admin)
check("管理员资金调整 +50000", st == 200, r)
conservation("管理员调整后")

u3 = f"e2e_del_{sfx}"
t3 = register(u3)
st, r = api("/api/auth.php?action=delete_account", {"password": "abc12345"}, t3)
check("注销账户 (无持仓)", st == 200, r)
conservation("注销后")

print("=== [4] 健康门禁: 破坏守恒 → 自动冻结 → 修复 → 解冻 ===")
st, r = api("/api/auth.php?action=login", {"username": ADMIN_USER, "password": ADMIN_PASS})
tok_admin = r["data"]["token"] if st == 200 else tok_admin
sql(f"UPDATE users SET balance = balance + 100 WHERE username='{buyer}'")
check("人为制造 +100 现金差额", abs(cash_diff() - 100) < 0.01, cash_diff())

st, r = api("/api/trade.php?action=buy",
            {"stock_code": "USD", "quantity": 100, "client_req_id": f"gate{sfx}"}, tb)
frozen = sql("SELECT health_state FROM market_state WHERE id=1")
paused = sql("SELECT is_paused FROM market_state WHERE id=1")
check("门禁拦截交易并撤销", st != 200, r)
check("市场自动冻结", frozen == "FROZEN" and paused == "t", f"{frozen}/{paused}")

st, r = api("/api/trade.php?action=buy",
            {"stock_code": "USD", "quantity": 100, "client_req_id": f"gate2{sfx}"}, tb)
check("冻结后交易被拒 (503)", st == 503, f"{st} {r}")

st, r = api("/api/admin.php?action=health_check", {}, tok_admin)
check("管理员体检复检 = 异常", st == 200 and r.get("data", {}).get("report", {}).get("ok") is False, r)

st, r = api("/api/admin.php?action=health_unfreeze", {}, tok_admin)
check("异常未修复时拒绝解冻", st == 409, r)

sql(f"UPDATE users SET balance = balance - 100 WHERE username='{buyer}'")
check("修复守恒", abs(cash_diff()) < 0.01, cash_diff())

st, r = api("/api/admin.php?action=health_unfreeze", {}, tok_admin)
paused2 = sql("SELECT is_paused FROM market_state WHERE id=1")
check("解冻成功", st == 200 and paused2 == "f", f"{st} {paused2}")

st, r = api("/api/trade.php?action=buy",
            {"stock_code": "USD", "quantity": 100, "client_req_id": f"gate3{sfx}"}, tb)
check("解冻后交易恢复", st == 200, r)
conservation("全流程结束")

print("=== [5] 市场暂停拦截 ===")
sql("UPDATE market_state SET is_paused = TRUE WHERE id=1")
st, r = api("/api/trade.php?action=buy",
            {"stock_code": "USD", "quantity": 100, "client_req_id": f"pz{sfx}"}, tb)
check("暂停时买入被拒", st == 400, f"{st} {r}")
st, r = api("/api/market.php?action=quotes", None, tb)
check("暂停时行情仍可查", st == 200, st)
sql("UPDATE market_state SET is_paused = FALSE WHERE id=1")

print("=== [6] 破产救助约束: 月限 + 欠款 + 自动扣还 ===")
st, r = api("/api/auth.php?action=login", {"username": ADMIN_USER, "password": ADMIN_PASS})
tok_admin = r["data"]["token"] if st == 200 else tok_admin

u_b = f"e2e_bail_{sfx}"
t_b = register(u_b)
uid_b = int(sql(f"SELECT id FROM users WHERE username='{u_b}'"))
st, r = api("/api/portfolio.php?action=overview", None, t_b)
check("概览含 bailout_debt 字段 (初始 0)", st == 200 and float(r["data"]["summary"].get("bailout_debt", -1)) == 0, r)

st, r = api("/api/admin.php?action=user_adjust_fund",
            {"user_id": uid_b, "amount": -995000, "reason": "E2E 造破产"}, tok_admin)
check("管理员扣减至破产线以下", st == 200, r)

st, r = api("/api/portfolio.php?action=bailout", {}, t_b)
check("首次救助成功并记等额欠款 20 万", st == 200 and abs(float(r["data"].get("bailout_debt", 0)) - 200000) < 0.01, r)
dbt = float(sql(f"SELECT bailout_debt FROM users WHERE id={uid_b}") or 0)
check("DB bailout_debt = 200000", abs(dbt - 200000) < 0.01, dbt)
conservation("救助发放后")

st, r = api("/api/portfolio.php?action=bailout", {}, t_b)
check("同月第二次救助被拒 (月限 1 次)", st == 400 and ("上限" in (r.get("message") or "") or "已领" in (r.get("message") or "")), r)
st, r = api("/api/portfolio.php?action=overview", None, t_b)
summ_b = r["data"]["summary"]
check("概览标记本月已领 / 不可再领",
      bool(summ_b.get("bailout_used_this_month")) is True and summ_b.get("can_claim_bailout") is False, summ_b)

st, r = api("/api/admin.php?action=user_adjust_fund",
            {"user_id": uid_b, "amount": 50000, "reason": "E2E 触发自动扣还"}, tok_admin)
check("余额调至 25.5 万 (高于触发线)", st == 200, r)
repaid = False
dbt = -1.0
for _ in range(20):
    time.sleep(1)
    dbt = float(sql(f"SELECT bailout_debt FROM users WHERE id={uid_b}") or 0)
    if abs(dbt) < 0.01:
        repaid = True
        break
check("worker 自动扣还: 欠款归零", repaid, dbt)
bal = float(sql(f"SELECT balance FROM users WHERE id={uid_b}") or 0)
check("扣还 20 万后余额 = 55000", abs(bal - 55000) < 0.01, bal)
rl = sql(f"SELECT COALESCE(SUM(amount),0) FROM account_ledger WHERE user_id={uid_b} AND change_type='BAILOUT_REPAY'")
check("BAILOUT_REPAY 台账金额 = -200000", abs(float(rl or 0) + 200000) < 0.01, rl)
conservation("自动扣还后")

print("=== [7] NewAPI 额度兑换 (mock 网关) ===")
st, r = api("/api/portfolio.php?action=overview", None, t_b)
summ = r["data"]["summary"] if st == 200 else {}
if not summ.get("newapi_configured"):
    print("  - 未配置 NEWAPI_* 环境变量, 跳过兑换联调 (dev/verify.sh 会自动启动 mock 网关)")
else:
    st, r = api("/api/portfolio.php?action=newapi_bind", {"newapi_username": "nobody_zzz_xyz"}, t_b)
    check("绑定不存在用户被拒 (404)", st == 404, r)
    st, r = api("/api/portfolio.php?action=newapi_bind", {"newapi_username": "mock_alice"}, t_b)
    check("绑定 mock_alice 成功", st == 200 and r["data"].get("newapi_bound") is True, r)
    st, r = api("/api/portfolio.php?action=quota_exchange", {"amount": 49999, "client_req_id": f"qlow{sfx}"}, t_b)
    check("低于门槛 ¥50,000 被拒", st == 400, r)
    st, r = api("/api/portfolio.php?action=quota_exchange", {"amount": 60000, "client_req_id": f"qnof{sfx}"}, t_b)
    check("余额不足被拒", st == 400, r)

    cid = f"qok{sfx}"
    st, r = api("/api/portfolio.php?action=quota_exchange", {"amount": 50000, "client_req_id": cid}, t_b)
    check("兑换 ¥50,000 → $1 (500,000 点)", st == 200 and int(r["data"].get("quota_points", 0)) == 500000, r)
    bal_after = float(sql(f"SELECT balance FROM users WHERE id={uid_b}") or 0)
    check("兑换后余额 = 5000", abs(bal_after - 5000) < 0.01, bal_after)

    st2, r2 = api("/api/portfolio.php?action=quota_exchange", {"amount": 50000, "client_req_id": cid}, t_b)
    check("同 client_req_id 幂等 (不重复扣款)", st2 == 200 and r2["data"].get("idempotent") is True, r2)
    bal_dup = float(sql(f"SELECT balance FROM users WHERE id={uid_b}") or 0)
    check("幂等后余额仍为 5000", abs(bal_dup - 5000) < 0.01, bal_dup)
    qn = int(sql(f"SELECT COUNT(*) FROM quota_exchanges WHERE user_id={uid_b}") or 0)
    check("兑换流水仅 1 条", qn == 1, qn)
    conservation("额度兑换后")

    st, r = api("/api/admin.php?action=user_adjust_fund",
                {"user_id": uid_b, "amount": 100000, "reason": "E2E 兑换回滚测试"}, tok_admin)
    st, r = api("/api/portfolio.php?action=newapi_bind", {"newapi_username": "mock_fail"}, t_b)
    check("改绑 mock_fail 成功", st == 200, r)
    bal_before_fail = float(sql(f"SELECT balance FROM users WHERE id={uid_b}") or 0)
    st, r = api("/api/portfolio.php?action=quota_exchange", {"amount": 50000, "client_req_id": f"qf{sfx}"}, t_b)
    check("网关发放失败 → 兑换取消 (502)", st == 502, r)
    bal_fail = float(sql(f"SELECT balance FROM users WHERE id={uid_b}") or 0)
    check("失败后余额不变 (虚拟资金未扣 / 已退回)", abs(bal_fail - bal_before_fail) < 0.01, bal_fail)
    qcount = int(sql(f"SELECT COUNT(*) FROM account_ledger WHERE user_id={uid_b} AND change_type='QUOTA_EXCHANGE'") or 0)
    check("失败未留下兑换台账 (仍 1 条)", qcount == 1, qcount)
    conservation("兑换失败回滚后")

    st, r = api("/api/portfolio.php?action=quota_history", None, t_b)
    check("兑换历史返回 1 条成功记录", st == 200 and len(r["data"].get("history", [])) == 1, r)

    mock_base = os.environ.get("NEWAPI_BASE_URL", "")
    if mock_base:
        try:
            with urllib.request.urlopen(mock_base.rstrip("/") + "/__state", timeout=5) as resp:
                stt = json.loads(resp.read())
            check("mock 网关实际收到 500000 点发放 (1001)", stt.get("granted", {}).get("1001") == 500000, stt)
        except Exception as e:
            check("mock 网关状态查询", False, str(e))

    st, r = api("/api/portfolio.php?action=newapi_unbind", {}, t_b)
    check("解绑成功", st == 200 and r["data"].get("newapi_bound") is False, r)
    st, r = api("/api/portfolio.php?action=quota_exchange", {"amount": 50000, "client_req_id": f"qu{sfx}"}, t_b)
    check("解绑后兑换被拒 (需先绑定)", st == 400, r)

print("=== [8] 合并轮询接口 (poll) ===")
st, r = api("/api/market.php?action=poll")
poll_ok = (st == 200 and isinstance(r.get("data"), dict)
           and isinstance(r["data"].get("quotes"), list) and len(r["data"]["quotes"]) > 0
           and isinstance(r["data"].get("events"), list))
check("poll 返回行情与事件 (兼容旧接口)", poll_ok,
      r if st != 200 else {"quotes": len(r["data"].get("quotes", [])), "events": len(r["data"].get("events", []))})
code0 = r["data"]["quotes"][0]["code"] if st == 200 and r["data"].get("quotes") else "USD"
st, r = api(f"/api/market.php?action=poll&code={code0}")
poll_ok2 = (st == 200 and isinstance(r.get("data"), dict)
            and isinstance(r["data"].get("stock"), dict) and r["data"]["stock"].get("code") == code0
            and isinstance(r["data"].get("candles"), list))
check("poll 带 code 返回详情与 K 线", poll_ok2,
      r if st != 200 else {"stock": (r["data"].get("stock") or {}).get("code"), "candles": len(r["data"].get("candles", []))})

print(f"\n{'='*54}\n通过: {ok}  失败: {fail}")
sys.exit(1 if fail else 0)
