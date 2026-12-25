<?php
/**
 * 赛博多人股市 2.0.0 - 一次性数据迁移脚本
 *
 * 作用:
 *  1. 触发 2.0 schema 自愈 (anchor_price / feed_status / market_account /
 *     market_inventory / orders 扩展列 / role 约束扩展 / 系统用户)
 *  2. 校准守恒基线: 将当前 1.0 遗留状态设为 2.0 起点, 使"钱守恒等式"在迁移时刻成立
 *  3. 输出迁移前后的守恒报告
 *
 * 运行 (容器内, 上传完整包后执行一次; 脚本未挂载进容器, 先 docker cp 再执行):
 *   docker cp /opt/1panel/docker/compose/cyberstock/dev/migrate-2.0.php cyberstock-app:/tmp/migrate-2.0.php
 *   docker exec -it cyberstock-app php /tmp/migrate-2.0.php
 * 或本地预览:
 *   php dev/migrate-2.0.php
 *
 * 幂等: 重复执行安全 (第二次基线已对齐, 差额为 0)。
 */

// 兼容多种部署布局, 定位 api/ 目录:
//  - 本地仓库:         dev/migrate-2.0.php        -> ../src/api
//  - 容器内 webroot:   /var/www/html/dev/...      -> ../api
//  - 容器内 /tmp:      /tmp/migrate-2.0.php       -> 绝对路径 /var/www/html/api
//  - 任意位置:         环境变量 CYBERSTOCK_API_DIR 显式指定
$__apiDir = null;
$__cands = [];
if (getenv('CYBERSTOCK_API_DIR')) {
    $__cands[] = rtrim(getenv('CYBERSTOCK_API_DIR'), '/');
}
$__cands = array_merge($__cands, [
    __DIR__ . '/../src/api',   // 本地仓库 (dev/ 与 src/ 同级)
    __DIR__ . '/../api',       // 容器 webroot 下 (webroot 根即 src 内容)
    __DIR__ . '/api',
    '/var/www/html/src/api',   // 容器: src 作为子目录被复制时
    '/var/www/html/api',       // 容器: webroot 根即 API 内容 (标准挂载)
    '/var/www/html/dev/../src/api',
]);
foreach ($__cands as $__cand) {
    if (is_file($__cand . '/core.php')) { $__apiDir = $__cand; break; }
}
if ($__apiDir === null) {
    fwrite(STDERR, "[error] 未能定位 api/core.php。可用 CYBERSTOCK_API_DIR=/var/www/html/api 显式指定后重试\n");
    exit(1);
}
require_once $__apiDir . '/core.php';

$db = DB::getConnection();
echo "=== 赛博股市 2.0.0 数据迁移 ===\n";

// 1. 触发自愈 (DB::getConnection 已执行增量迁移)
echo "[1/3] 触发 schema 自愈 ... ";
$db->query('SELECT 1');
echo "完成\n";

// 2. 校验 2.0 关键对象
$need = [
    'market_account'   => 'SELECT COUNT(*) FROM market_account',
    'market_inventory' => 'SELECT COUNT(*) FROM market_inventory',
    'feed_status'      => 'SELECT COUNT(*) FROM feed_status',
];
foreach ($need as $name => $sql) {
    try {
        $db->query($sql);
        echo "  ✓ {$name} 就绪\n";
    } catch (Exception $e) {
        echo "  ✗ {$name} 缺失: " . $e->getMessage() . "\n";
        exit(1);
    }
}

// 3. 校准守恒基线
echo "[2/3] 校准守恒基线 ...\n";

$ma = $db->query('SELECT * FROM market_account WHERE id = 1')->fetch();
if (!$ma) {
    echo "  ✗ market_account 未初始化\n";
    exit(1);
}

// 当前真实状态
$playerCash   = (float)$db->query("SELECT COALESCE(SUM(balance + locked_margin), 0) FROM users")->fetchColumn();
$sysCash      = (float)$ma['cash'];
$sysStockVal  = (float)$db->query("SELECT COALESCE(SUM(mi.quantity * s.current_price), 0) FROM market_inventory mi JOIN stocks s ON s.code = mi.stock_code")->fetchColumn();
$initFundSum  = (float)$db->query("SELECT COALESCE(SUM(initial_fund), 0) FROM users")->fetchColumn();
$inject       = (float)$db->query("SELECT COALESCE(SUM(reward_amount), 0) FROM daily_checkins")->fetchColumn();
$bailout      = (float)$db->query("SELECT COALESCE(SUM(bailout_amount), 0) FROM bankruptcy_bailouts")->fetchColumn();
// 外部注入项: 管理员资金调整 + 账户注销清算 (与健康体检 healthCashReport 口径一致)
$adminAdj     = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM account_ledger WHERE change_type IN ('ADMIN_ADJUST','ACCOUNT_DELETION')")->fetchColumn();
// 2.1 额度兑换流出项 (负值台账): 与 healthCashReport 口径保持一致
$quotaOut     = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM account_ledger WHERE change_type = 'QUOTA_EXCHANGE'")->fetchColumn();

// 现金守恒目标: playerCash + sysCash = initial_cash + initFund + inject + bailout + adminAdj + quotaOut
// => 反推 initial_cash 使其成立 (把 1.0 遗留差异吸收进初始现金基线)
$targetInitialCash = round($playerCash + $sysCash - $initFundSum - $inject - $bailout - $adminAdj - $quotaOut, 2);

// 股票守恒: 系统库存 + 玩家多头 == 初始总股本
// 1.0 遗留的持仓差异, 通过调整 market_inventory 使等式成立
$sysInv      = (int)$db->query("SELECT COALESCE(SUM(quantity), 0) FROM market_inventory")->fetchColumn();
$playerLong  = (int)$db->query("SELECT COALESCE(SUM(p.quantity), 0) FROM positions p JOIN users u ON u.id = p.user_id WHERE p.position_type = 'LONG' AND u.role IN ('user','admin')")->fetchColumn();
$sysBorrowed = (int)$db->query("SELECT COALESCE(SUM(borrowed_system), 0) FROM positions WHERE position_type = 'SHORT'")->fetchColumn();
$totalShares = (int)$db->query("SELECT COALESCE(SUM(total_shares), 0) FROM stocks")->fetchColumn();
$invGap = $totalShares - ($sysInv + $playerLong + $sysBorrowed);

// 把差额摊到系统库存 (系统兜底吸收历史差异)
if ($invGap !== 0) {
    // 简单策略: 按总股本比例调整各股票系统库存, 使总量对齐 (仅调整系统侧)
    $stocks = $db->query("SELECT code, COALESCE(total_shares, 200000) AS ts FROM stocks")->fetchAll();
    $db->beginTransaction();
    $adjust = $db->prepare('UPDATE market_inventory SET quantity = GREATEST(0, quantity + :d), updated_at = CURRENT_TIMESTAMP WHERE stock_code = :c');
    // 按比例分配 invGap (取第一只股票吸收余数, 避免零碎)
    $assign = 0;
    foreach ($stocks as $i => $st) {
        if ($i === count($stocks) - 1) {
            $d = $invGap - $assign;
        } else {
            $d = (int)round($invGap * ($st['ts'] / max(1, $totalShares)));
        }
        if ($d !== 0) {
            $adjust->execute(['d' => $d, 'c' => $st['code']]);
            $assign += $d;
        }
    }
    $db->commit();
    echo "  股票库存差额 {$invGap} 股已摊入系统库存\n";
}

// 写回基线
$db->prepare('UPDATE market_account SET initial_cash = :ic, initial_stock_value = :isv, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
   ->execute([
       'ic'  => $targetInitialCash,
       'isv' => round((float)$db->query("SELECT COALESCE(SUM(mi.quantity * s.current_price), 0) FROM market_inventory mi JOIN stocks s ON s.code = mi.stock_code")->fetchColumn(), 2),
   ]);

echo "  初始系统现金基线 → " . number_format($targetInitialCash, 2) . "\n";

// 4. 迁移后守恒报告
echo "[3/3] 守恒校验 ...\n";
$ma2 = $db->query('SELECT * FROM market_account WHERE id = 1')->fetch();
$playerCash2  = (float)$db->query("SELECT COALESCE(SUM(balance + locked_margin), 0) FROM users")->fetchColumn();
$sysCash2     = (float)$ma2['cash'];
$expected = (float)$ma2['initial_cash'] + $initFundSum + $inject + $bailout + $adminAdj + $quotaOut;
$actual   = $playerCash2 + $sysCash2;
$cashDiff = round($actual - $expected, 2);

$sysInv2     = (int)$db->query("SELECT COALESCE(SUM(quantity), 0) FROM market_inventory")->fetchColumn();
$playerLong2 = (int)$db->query("SELECT COALESCE(SUM(p.quantity), 0) FROM positions p JOIN users u ON u.id = p.user_id WHERE p.position_type = 'LONG' AND u.role IN ('user','admin')")->fetchColumn();
$sysBorrowed2 = (int)$db->query("SELECT COALESCE(SUM(borrowed_system), 0) FROM positions WHERE position_type = 'SHORT'")->fetchColumn();
$sharesDiff  = $totalShares - ($sysInv2 + $playerLong2 + $sysBorrowed2);

echo "  现金守恒差额: {$cashDiff} " . ($cashDiff == 0 ? '✅' : '⚠️') . "\n";
echo "  股票守恒差额: {$sharesDiff} 股 " . ($sharesDiff == 0 ? '✅' : '⚠️') . " (含借出系统券 {$sysBorrowed2} 股)\n";
echo "=== 迁移完成 ===\n";
