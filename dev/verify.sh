#!/bin/bash
# ==============================================================================
# 赛博多人股市 2.0 - 发版门禁 (一条命令全绿才允许打包)
#
# 步骤:
#   1. PHP/JS/Python 语法检查
#   2. 静态套件 (php 结构 / SQL 结构 / 前端 DOM / 模拟模型)
#   3. 预览重启 + 迁移幂等 (守恒基线校准必须零差额)
#   4. 端到端验收 (买卖/做空双轨/门禁触发与解冻/暂停拦截)
#   5. 并发折磨测试 (随机乱操作 + 独立 SQL 守恒审计)
#   6. 订单表收敛 + 终检 (系统行清理后 <= 7/标的/方向, 守恒 == 0)
#
# 用法: bash dev/verify.sh [--quick]     (--quick 跳过并发压力, 用于快速自检)
# 退出码: 0 = 全绿; 非 0 = 存在失败 (打包脚本据此拒绝出包)
# ==============================================================================
set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

QUICK=0
[ "${1:-}" = "--quick" ] && QUICK=1

RUNTIME="$ROOT/dev/.runtime"
export LD_LIBRARY_PATH="$RUNTIME/phpx/root/usr/lib/x86_64-linux-gnu${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
PHP="$RUNTIME/phpx/root/usr/bin/php8.3"
[ -x "$PHP" ] || PHP="$(command -v php8.3 || command -v php)"
PHP_ARGS=()
if [ "$PHP" = "$RUNTIME/phpx/root/usr/bin/php8.3" ]; then
    PHP_ARGS=(-d extension_dir="$RUNTIME/phpx/root/usr/lib/php/20230831"
              -d extension=pdo.so -d extension=pdo_pgsql.so -d extension=pgsql.so)
fi

export DB_HOST=127.0.0.1 DB_PORT="${PREVIEW_PG_PORT:-15432}" DB_NAME=cyberstock
export DB_USER=cyberstock_user DB_PASSWORD='CyberStockPass_2026!'

PASS=0; FAIL=0
step() { echo; echo "──── [$1] $2 ────"; }
ok()   { PASS=$((PASS+1)); echo "  ✓ $1"; }
bad()  { FAIL=$((FAIL+1)); echo "  ✗ $1"; }

# ---------------------------------------------------------------- 1. 语法
step 1/6 "语法检查 (php / node / python)"
LINT_FAIL=0
for f in src/api/*.php dev/*.php; do
    "$PHP" "${PHP_ARGS[@]}" -l "$f" >/dev/null 2>&1 || { LINT_FAIL=1; echo "    语法错误: $f"; }
done
node --check src/game.js 2>/dev/null || { LINT_FAIL=1; echo "    语法错误: src/game.js"; }
PYTHONPYCACHEPREFIX=/tmp/opencode/pycache python3 -m py_compile tests/*.py mcp_kurumi.py 2>/dev/null || { LINT_FAIL=1; echo "    语法错误: python 文件"; }
[ "$LINT_FAIL" = "0" ] && ok "全部语法通过" || bad "存在语法错误"

# ---------------------------------------------------------------- 2. 静态套件
step 2/6 "静态套件 (结构/模型/前端)"
for suite in test_php_syntax test_sql test_frontend test_simulation; do
    if python3 "tests/$suite.py" >/dev/null 2>&1; then ok "$suite"; else bad "$suite"; fi
done

# ---------------------------------------------------------------- 3. 预览 + 迁移
step 3/6 "预览重启 + 迁移幂等"
# 2.1 额度兑换验收: 启动本地 mock NewAPI 网关 (仅门禁环境; 真实 .env 不受影响)
NEWAPI_MOCK_PORT="${NEWAPI_MOCK_PORT:-18099}"
mkdir -p /tmp/opencode
python3 "$ROOT/tests/mock_newapi.py" --port "$NEWAPI_MOCK_PORT" >/tmp/opencode/verify_newapi_mock.log 2>&1 &
NEWAPI_MOCK_PID=$!
trap 'kill "$NEWAPI_MOCK_PID" >/dev/null 2>&1 || true' EXIT
sleep 1
export NEWAPI_BASE_URL="http://127.0.0.1:${NEWAPI_MOCK_PORT}"
export NEWAPI_EXCHANGE_TOKEN="verify-mock-token"

bash dev/preview.sh stop >/dev/null 2>&1 || true
bash dev/preview.sh start >/dev/null 2>&1 || true
sleep 3
# 测试专用邀请码额度补充 (验收/压力测试会注册大量随机用户)
docker exec cyberstock-preview-pg psql -U cyberstock_user -d cyberstock -tAc \
    "UPDATE invite_codes SET max_uses = GREATEST(max_uses, used_count + 1000) WHERE code = 'CYBER666';" >/dev/null 2>&1 || true
MIG_OUT=$("$PHP" "${PHP_ARGS[@]}" dev/migrate-2.0.php 2>&1) || true
CD=$(echo "$MIG_OUT" | grep '现金守恒差额' | grep -o '[0-9.-]*' | head -1)
SD=$(echo "$MIG_OUT" | grep '股票守恒差额' | grep -o '[0-9.-]*' | head -1)
if [ "${CD:-x}" = "0" ] && [ "${SD:-x}" = "0" ]; then ok "迁移幂等 (现金差 0 / 股票差 0)"; else bad "迁移差额 现金=${CD:-?} 股票=${SD:-?}"; fi

# 预览库复用命名卷: 上一轮测试若在"制造差额/解冻"之间中断, 会留下冻结状态,
# 导致本轮验收一上来就 503。这里先把市场强制恢复到已知良好状态再开跑。
docker exec cyberstock-preview-pg psql -U cyberstock_user -d cyberstock -c \
    "UPDATE market_state SET is_paused = FALSE, health_state = 'OK', health_detail = '',
     health_checked_at = CURRENT_TIMESTAMP WHERE id = 1;" >/dev/null 2>&1 || true
UNFREEZE=$(docker exec cyberstock-preview-pg psql -U cyberstock_user -d cyberstock -tAc \
    "SELECT is_paused || '/' || health_state FROM market_state WHERE id = 1;" 2>/dev/null | tr -d '[:space:]')
[ "$UNFREEZE" = "false/OK" ] && ok "市场状态复位 (清除历史冻结)" || bad "市场状态复位失败 (${UNFREEZE:-无输出})"

# ---------------------------------------------------------------- 4. 验收
step 4/6 "端到端验收"
if python3 tests/test_acceptance.py >/tmp/opencode/verify_acceptance.log 2>&1; then
    ok "验收通过 ($(grep -c '✓' /tmp/opencode/verify_acceptance.log) 项)"
else
    bad "验收失败 (见 /tmp/opencode/verify_acceptance.log)"
fi

# ---------------------------------------------------------------- 5. 并发折磨
step 5/6 "并发折磨测试"
if [ "$QUICK" = "1" ]; then
    echo "  - 跳过 (--quick)"
else
    if python3 tests/test_concurrency.py --seconds 45 --threads 10 >/tmp/opencode/verify_fuzz.log 2>&1; then
        ok "压力通过 ($(grep -c 'ops/s' /tmp/opencode/verify_fuzz.log) 轮, 守恒零漂移)"
    else
        bad "压力失败 (见 /tmp/opencode/verify_fuzz.log)"
    fi
fi

# ---------------------------------------------------------------- 6. 收敛 + 终检
step 6/6 "订单表收敛 + 终检"
CLEAN_OUT=$("$PHP" "${PHP_ARGS[@]}" -r '
$_SERVER["REQUEST_URI"]="/api/market.php";
require "'"$ROOT"'/src/api/market.php";
$db=DB::getConnection();
$n=engineCleanupTables($db);
$max=(int)$db->query("SELECT COALESCE(MAX(c),0) FROM (SELECT COUNT(*) c FROM orders WHERE is_system=TRUE GROUP BY stock_code,direction) t")->fetchColumn();
echo "max=$max\n";' 2>&1) || true
MAX_SYS=$(echo "$CLEAN_OUT" | grep -o 'max=[0-9]*' | cut -d= -f2)
[ "${MAX_SYS:-99}" -le 7 ] && ok "系统挂单收敛 (每标的每方向 $MAX_SYS <= 7)" || bad "系统挂单未收敛 (max=${MAX_SYS:-?})"

FIN=$(docker exec cyberstock-preview-pg psql -U cyberstock_user -d cyberstock -tAc "
SELECT CASE WHEN ABS(ROUND(((SELECT COALESCE(SUM(balance+locked_margin),0) FROM users)+(SELECT cash FROM market_account WHERE id=1)-(SELECT initial_cash FROM market_account WHERE id=1)-(SELECT COALESCE(SUM(initial_fund),0) FROM users)-(SELECT COALESCE(SUM(reward_amount),0) FROM daily_checkins)-(SELECT COALESCE(SUM(bailout_amount),0) FROM bankruptcy_bailouts)-(SELECT COALESCE(SUM(amount),0) FROM account_ledger WHERE change_type IN ('ADMIN_ADJUST','ACCOUNT_DELETION'))-(SELECT COALESCE(SUM(amount),0) FROM account_ledger WHERE change_type = 'QUOTA_EXCHANGE'))::numeric,4)) < 0.01
        AND COALESCE((SELECT SUM(s.total_shares - COALESCE(mi.quantity,0) - COALESCE(l.lq,0) - COALESCE(l.sb,0)) FROM stocks s LEFT JOIN market_inventory mi ON mi.stock_code=s.code LEFT JOIN (SELECT stock_code, SUM(quantity) FILTER (WHERE position_type='LONG') lq, SUM(borrowed_system) FILTER (WHERE position_type='SHORT') sb FROM positions GROUP BY stock_code) l ON l.stock_code=s.code),0) = 0
        THEN 'OK' ELSE 'BAD' END;")
[ "$FIN" = "OK" ] && ok "终检: 钱/股守恒 == 0" || bad "终检: 守恒漂移"
PAUSED=$(docker exec cyberstock-preview-pg psql -U cyberstock_user -d cyberstock -tAc "SELECT is_paused FROM market_state WHERE id=1")
HEALTH=$(docker exec cyberstock-preview-pg psql -U cyberstock_user -d cyberstock -tAc "SELECT health_state FROM market_state WHERE id=1")
[ "$PAUSED" = "f" ] && [ "$HEALTH" = "OK" ] && ok "市场未被冻结 (health=OK)" || bad "市场状态异常: paused=$PAUSED health=$HEALTH"

# 清场: 停掉 mock 网关, 并以干净环境重启预览 (不带门禁的 NEWAPI_* 临时变量)
unset NEWAPI_BASE_URL NEWAPI_EXCHANGE_TOKEN
bash dev/preview.sh stop >/dev/null 2>&1 || true
bash dev/preview.sh start >/dev/null 2>&1 || true

echo
echo "════════════════════════════════════════════════"
if [ "$FAIL" = "0" ]; then
    echo "  门禁全绿: $PASS 项通过"
    echo "════════════════════════════════════════════════"
    exit 0
else
    echo "  门禁未通过: $PASS 通过 / $FAIL 失败  → 禁止打包"
    echo "════════════════════════════════════════════════"
    exit 1
fi
