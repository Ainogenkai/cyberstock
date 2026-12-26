<?php
/**
 * 赛博多人股市 2.0 - 核心底座 (配置 / 数据库 / 认证 / 工具 / 记账守护 / 系统体检)
 *
 * 本文件是唯一公共底座: 常量配置、数据库连接与 schema 自愈、会话认证、
 * 通用响应工具、现金/股票守恒体检引擎 (提交门禁 + 周期巡检 + 自动冻结)。
 * 所有业务模块 (trading/account/market/admin) 只允许依赖本文件, 不得反向依赖。
 */


error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// 强制北京时区 (A股时段/日切/签到都以北京时间为准; 不依赖 php.ini/.htaccess/环境变量, CLI/预览/生产一律生效)
date_default_timezone_set('Asia/Shanghai');

// 设置响应头 (JSON、防嗅探、防点击劫持、跨域)
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 1; mode=block');

// 数据库配置 (优先读取环境变量)
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '5432');
define('DB_NAME', getenv('DB_NAME') ?: 'cyberstock');
define('DB_USER', getenv('DB_USER') ?: 'cyberstock_user');
define('DB_PASSWORD', getenv('DB_PASSWORD') ?: 'CyberStockPass_2026!');
define('APP_SECRET', getenv('APP_SECRET') ?: 'CyberStock_Super_Secret_Key_Change_Me_2026');
define('INITIAL_FUND', (float)(getenv('INITIAL_FUND') ?: 1000000.0));
define('DEFAULT_INVITE_CODE', getenv('DEFAULT_INVITE_CODE') ?: 'CYBER666');

// 交易与市场参数默认值
define('BUY_FEE_RATE', 0.001);           // 买入手续费 0.1% (2.0: 归系统账户)
define('SELL_FEE_RATE', 0.001);          // 卖出手续费 0.1% (2.0: 归系统账户)
define('DAILY_CHECKIN_REWARD', 50000.0); // 每日签到扶持金 50,000 元
define('BANKRUPTCY_THRESHOLD', 10000.0); // 破产救助判定阈值：总资产低于 10,000 元
define('BANKRUPTCY_BAILOUT_AMOUNT', 200000.0); // 破产重组低保资金 200,000 元
define('PRICE_LIMIT_RATE', 0.10);        // 涨跌停限制 ±10%
define('CIRCUIT_THRESHOLD', 0.05);       // 单Tick异动熔断阈值 ±5%
define('SHORT_MARGIN_RATE', 1.00);       // 初始做空保证金比例 100%
define('MAINTENANCE_MARGIN_RATE', 0.30); // 维持保证金比例 30% (净资产/名义市值低于30%触发强平)
define('MARKET_SENSITIVITY', 0.05);      // 订单对价格的冲击敏感度系数 (2.0 起由撮合引擎取代, 保留兼容)

// ==============================================================
// 2.0.0 新市场引擎参数 (真实锚 + 订单簿撮合 + 系统做市 + 守恒)
// ==============================================================
// 外部行情抓取
define('FEED_INTERVAL_SEC', (int)(getenv('FEED_INTERVAL_SEC') ?: 600));  // 锚更新间隔: 10 分钟
define('FEED_BATCH_SIZE', 200);            // 腾讯接口单次批量上限 (实测 200 稳妥)
define('TENCENT_QUOTE_URL', 'https://qt.gtimg.cn/q=');
define('FX_PRIMARY_URL', 'https://open.er-api.com/v6/latest/USD');        // 汇率主源
define('FX_FALLBACK_URL', 'https://api.frankfurter.app/latest?from=USD&to=CNY,JPY'); // 汇率备源
define('FEED_HTTP_TIMEOUT', 8);            // 抓取超时 (秒)
define('MARKET_TICK_SEC', (int)(getenv('MARKET_TICK_SEC') ?: 3));        // 常驻引擎 Tick 间隔 (秒)

// A 股交易时段 (北京时间) 9:30-11:30, 13:00-15:00; 其余时间 A 股锚冻结
define('ASHARE_MORNING_OPEN', '09:30');
define('ASHARE_MORNING_CLOSE', '11:30');
define('ASHARE_AFTERNOON_OPEN', '13:00');
define('ASHARE_AFTERNOON_CLOSE', '15:00');

// 系统做市商账户
define('MARKET_MAKER_INIT_CASH', (float)(getenv('MARKET_MAKER_INIT_CASH') ?: 1000000000.0)); // 系统启动资金 10 亿
define('MARKET_MAKER_USERNAME', '__MARKET_MAKER__');  // 系统账户标识
// 围绕锚的双边盘口: 每侧挂 N 档, 档位为"消耗型"(窗口内被吃不补充, 直到下次拉取)
define('MM_LEVELS_PER_SIDE', 5);           // 每侧挂单档数
define('MM_LEVEL_SPREAD_RATE', 0.002);     // 第一档价差比例 (0.2%)
define('MM_SPREAD_CONVEXITY', 1.5);        // 价差凸性: 第 i 档价差 = base × i^1.5 (越外档越贵, 大单必付滑点)
define('MM_LEVEL_DEPTH_RATIO', 0.005);     // 每档数量 = 总股本 × 1/200 (单边合计约 2.5% 流通盘)
// 拉取点跳价: 每 FEED_INTERVAL_SEC 拉取现实价后, 目标价 = 现价 + (现实-现价) × W
define('ANCHOR_JUMP_WEIGHT', 0.8);         // W=0.8: 游戏90/现实100 → 跳到98 (留20%空间给游戏内博弈)

// 手续费 (2.0 起征收, 归系统账户)
define('TRADE_FEE_RATE', 0.001);           // 买卖各 0.1%
define('TRADE_FEE_MIN', 5.0);              // 每笔最低 5 元

// 做空借券双轨费率 (按天)
define('SHORT_BORROW_FEE_PLAYER', 0.0002); // 借玩家券: 0.02%/天 (收益归出借玩家)
define('SHORT_BORROW_FEE_SYSTEM', 0.001);  // 借系统券: 0.1%/天 (收益归系统)

// 自动交易风控参数 (风险控制 tab 展示, 服务端强制执行)
define('AUTO_MAX_STRATEGIES', 5);          // 每人活跃策略数上限
define('AUTO_COOLDOWN_SECONDS', 5);        // 同策略触发冷却 (秒)
define('AUTO_TIME_COOLDOWN_SECONDS', 30);  // 定时条件(time)的触发间隔 (秒)
define('AUTO_DRAWDOWN_HALT', 0.50);        // 总资产跌破初始资金此比例时熔断暂停全部策略
define('AUTO_MAX_LOGS_RETURN', 50);        // 交易记录最多返回条数

// ==============================================================
// 2.0 系统自检 (守恒不变量: 提交前门禁 + 周期体检 + 自动冻结)
// ==============================================================
define('HEALTH_GATE_ENABLED', (getenv('HEALTH_GATE_ENABLED') ?: '1') !== '0'); // 每笔写事务提交前自动体检
define('HEALTH_CASH_TOLERANCE', (float)(getenv('HEALTH_CASH_TOLERANCE') ?: 0.01)); // 现金守恒允许误差 (元)
define('HEALTH_AUDIT_EVERY_TICKS', (int)(getenv('HEALTH_AUDIT_EVERY_TICKS') ?: 30)); // 周期全身体检间隔 (tick)

// ==============================================================
// 2.1 NewAPI 额度兑换 & 破产救助约束
// ==============================================================
// NewAPI 网关配置 (仅服务器 .env; 未配置时兑换功能自动禁用, 不影响其他功能)
define('NEWAPI_BASE_URL', rtrim((string)(getenv('NEWAPI_BASE_URL') ?: ''), '/'));      // 如 https://api.example.com
define('NEWAPI_EXCHANGE_TOKEN', (string)(getenv('NEWAPI_EXCHANGE_TOKEN') ?: ''));     // 具备 user:read + 用户管理权限的访问令牌
define('QUOTA_CNY_PER_USD', 50000.0);        // 兑换比例: ¥50,000 = $1
define('QUOTA_POINTS_PER_USD', 500000);      // NewAPI 额度点: 1 USD = 500,000 点
define('QUOTA_EXCHANGE_MIN_CNY', 50000.0);   // 单笔最低兑换额 (元)
define('QUOTA_HTTP_TIMEOUT', 10);            // 调用 NewAPI 的超时 (秒)
// 破产救助约束
define('BAILOUT_MONTHLY_LIMIT', 1);          // 每自然月可领取次数
define('BAILOUT_REPAY_TRIGGER', 250000.0);   // 自动扣还触发线: 可用余额 ≥ 该值时
define('BAILOUT_REPAY_FLOOR', 50000.0);      // 自动扣还后保留的生活底线

/**
 * 成功 JSON 响应
 */
function jsonResponse($data = [], $message = 'ok', $code = 200) {
    http_response_code($code);
    echo json_encode([
        'code' => $code,
        'message' => $message,
        'data' => $data,
        'server_time' => date('c')
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 错误 JSON 响应
 */
function errorResponse($message = '操作失败', $code = 400, $extra = []) {
    http_response_code($code);
    echo json_encode(array_merge([
        'code' => $code,
        'message' => $message,
        'data' => null,
        'server_time' => date('c')
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 获取请求体 JSON
 */
function getJsonInput() {
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return $_POST ?: [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

// mbstring 扩展兜底 (精简/便携 PHP 环境可能未启用 mbstring, 成交昵称脱敏与广播校验依赖它)
if (!function_exists('mb_strlen')) {
    function mb_strlen($s) {
        return (int)preg_match_all('/./us', (string)$s);
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $length = null) {
        $chars = preg_split('//u', (string)$s, -1, PREG_SPLIT_NO_EMPTY);
        return implode('', array_slice($chars, $start, $length));
    }
}

/**
 * 市场暂停/健康冻结拦截: 所有交易入口 (买卖/做空/平仓/自动策略) 调用, 行情查看不受影响
 */
function assertMarketOpen(PDO $db): void {
    $row = $db->query('SELECT is_paused, health_state FROM market_state WHERE id = 1')->fetch();
    if (!$row) {
        return;
    }
    if (($row['health_state'] ?? 'OK') === 'FROZEN') {
        errorResponse('系统体检发现数据异常，市场已自动冻结以保护资产，请等待管理员处理', 503);
    }
    if (filter_var($row['is_paused'], FILTER_VALIDATE_BOOLEAN)) {
        errorResponse('市场当前处于暂停状态，暂不可交易', 400);
    }
}

/**
 * 获取客户端认证 Token
 */
function getBearerToken() {
    $headers = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
    } elseif (isset($_SERVER['Authorization'])) {
        $headers = trim($_SERVER['Authorization']);
    } elseif (function_exists('apache_request_headers')) {
        $requestHeaders = apache_request_headers();
        if (isset($requestHeaders['Authorization'])) {
            $headers = trim($requestHeaders['Authorization']);
        }
    }
    if (!empty($headers) && preg_match('/Bearer\s(\S+)/i', $headers, $matches)) {
        return $matches[1];
    }
    // 兼容 Cookie 方式
    return $_COOKIE['cyberstock_token'] ?? null;
}

/**
 * 判断当前文件是否为直接请求入口 (而非被其他脚本 require/include 引入)
 * 用于隔离「公共函数库」与「路由分发」：被引入时仅加载函数，绝不执行路由，
 * 否则会因共享 $_GET['action'] 而误触发本文件路由并 errorResponse 退出。
 */
function isApiEntryPoint(string $currentFile): bool {
    $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if ($script === '') {
        return false;
    }
    $scriptPath = realpath($script);
    $currentPath = realpath($currentFile);
    return $scriptPath !== false && $currentPath !== false && $scriptPath === $currentPath;
}

// ==============================================================================
// 系统体检引擎 (守恒不变量: 提交前门禁 + 周期体检 + 自动冻结)
// ==============================================================================

/**
 * 现金守恒报告
 */
function healthCashReport(PDO $db): array {
    $row = $db->query("
        SELECT
            COALESCE((SELECT SUM(balance + locked_margin) FROM users), 0) AS player_cash,
            COALESCE((SELECT SUM(initial_fund) FROM users), 0) AS initial_fund,
            COALESCE((SELECT SUM(reward_amount) FROM daily_checkins), 0) AS checkin,
            COALESCE((SELECT SUM(bailout_amount) FROM bankruptcy_bailouts), 0) AS bailout,
            COALESCE((SELECT SUM(amount) FROM account_ledger WHERE change_type IN ('ADMIN_ADJUST','ACCOUNT_DELETION')), 0) AS admin_adjust,
            COALESCE((SELECT SUM(amount) FROM account_ledger WHERE change_type = 'QUOTA_EXCHANGE'), 0) AS quota_out,
            COALESCE((SELECT cash FROM market_account WHERE id = 1), 0) AS sys_cash,
            COALESCE((SELECT initial_cash FROM market_account WHERE id = 1), 0) AS initial_cash
    ")->fetch();

    // quota_out 为负值台账 (兑换扣款, 虚拟资金流出游戏系统 → NewAPI 额度), 直接加进应计侧
    $expected = (float)$row['initial_cash'] + (float)$row['initial_fund']
              + (float)$row['checkin'] + (float)$row['bailout'] + (float)$row['admin_adjust']
              + (float)$row['quota_out'];
    $actual   = (float)$row['player_cash'] + (float)$row['sys_cash'];
    $diff     = round($actual - $expected, 4);

    return [
        'ok'           => abs($diff) < HEALTH_CASH_TOLERANCE,
        'diff'         => $diff,
        'actual'       => round($actual, 2),
        'expected'     => round($expected, 2),
        'player_cash'  => round((float)$row['player_cash'], 2),
        'sys_cash'     => round((float)$row['sys_cash'], 2),
        'initial_cash' => round((float)$row['initial_cash'], 2),
        'injections'   => [
            'initial_fund' => round((float)$row['initial_fund'], 2),
            'checkin'      => round((float)$row['checkin'], 2),
            'bailout'      => round((float)$row['bailout'], 2),
            'admin_adjust' => round((float)$row['admin_adjust'], 2),
            'quota_out'    => round((float)$row['quota_out'], 2),
        ],
    ];
}

/**
 * 股票守恒报告 (逐标的; 只对偏差 != 0 的标的列出明细)
 */
function healthShareReport(PDO $db): array {
    $rows = $db->query("
        SELECT s.code, s.total_shares,
               COALESCE(mi.quantity, 0) AS inventory,
               COALESCE(p.lq, 0) AS player_long,
               COALESCE(p.sys_borrowed, 0) AS sys_borrowed
        FROM stocks s
        LEFT JOIN market_inventory mi ON mi.stock_code = s.code
        LEFT JOIN (
            SELECT stock_code,
                   SUM(quantity) FILTER (WHERE position_type = 'LONG') AS lq,
                   SUM(borrowed_system) FILTER (WHERE position_type = 'SHORT') AS sys_borrowed
            FROM positions GROUP BY stock_code
        ) p ON p.stock_code = s.code
    ")->fetchAll();

    $violations = [];
    $gap = 0;
    foreach ($rows as $r) {
        $diff = (int)$r['total_shares'] - (int)$r['inventory'] - (int)$r['player_long'] - (int)$r['sys_borrowed'];
        if ($diff !== 0) {
            $gap += $diff;
            $violations[] = [
                'code'          => $r['code'],
                'diff'          => $diff,
                'total_shares'  => (int)$r['total_shares'],
                'inventory'     => (int)$r['inventory'],
                'player_long'   => (int)$r['player_long'],
                'sys_borrowed'  => (int)$r['sys_borrowed'],
            ];
        }
    }
    return ['ok' => empty($violations), 'gap' => $gap, 'violations' => $violations];
}

/**
 * 行级不变量扫描 (非负 / 订单自洽 / 借券计数自洽)
 */
function healthRowScan(PDO $db): array {
    $checks = [
        ['用户余额或保证金为负',   "SELECT COUNT(*) FROM users WHERE balance < 0 OR locked_margin < 0"],
        ['系统现金为负',           "SELECT COUNT(*) FROM market_account WHERE cash < 0"],
        ['系统库存为负',           "SELECT COUNT(*) FROM market_inventory WHERE quantity < 0"],
        ['持仓数量为负',           "SELECT COUNT(*) FROM positions WHERE quantity < 0 OR available_quantity < 0 OR locked_margin < 0"],
        ['持仓可用数超过持有数',   "SELECT COUNT(*) FROM positions WHERE available_quantity > quantity"],
        ['借券计数为负或超持仓',   "SELECT COUNT(*) FROM positions WHERE borrowed_system < 0 OR borrowed_player < 0 OR borrowed_system + borrowed_player > quantity"],
        ['订单数量为负',           "SELECT COUNT(*) FROM orders WHERE remaining_quantity < 0 OR filled_quantity < 0"],
        ['活动限价单数量不自洽',   "SELECT COUNT(*) FROM orders WHERE status IN ('PENDING','PARTIALLY_FILLED') AND order_type = 'LIMIT' AND (remaining_quantity > quantity OR filled_quantity + remaining_quantity <> quantity)"],
        ['活动市价单残量非零',     "SELECT COUNT(*) FROM orders WHERE status = 'PARTIALLY_FILLED' AND order_type = 'MARKET' AND remaining_quantity <> 0"],
        ['空头持仓保证金为负',     "SELECT COUNT(*) FROM positions WHERE position_type = 'SHORT' AND locked_margin < 0"],
    ];

    $violations = [];
    foreach ($checks as [$name, $sql]) {
        try {
            $n = (int)$db->query($sql)->fetchColumn();
            if ($n > 0) {
                $violations[] = ['check' => $name, 'count' => $n];
            }
        } catch (Throwable $e) {
            $violations[] = ['check' => $name, 'error' => $e->getMessage()];
        }
    }
    return ['ok' => empty($violations), 'violations' => $violations];
}

/**
 * 全身检: 现金 + 股票 + 行级
 */
function healthCheck(PDO $db): array {
    $cash   = healthCashReport($db);
    $shares = healthShareReport($db);
    $rows   = healthRowScan($db);

    return [
        'ok'         => $cash['ok'] && $shares['ok'] && $rows['ok'],
        'cash'       => $cash,
        'shares'     => $shares,
        'rows'       => $rows,
        'checked_at' => date('c'),
    ];
}

/**
 * 报告压缩成一行人类可读文本 (用于日志/管理面板/自动冻结原因)
 */
function healthFormatReport(array $report): string {
    $parts = [];
    if (!($report['cash']['ok'] ?? true)) {
        $c = $report['cash'];
        $parts[] = sprintf('现金不平 差 %.4f (实际 %.2f / 应计 %.2f)', $c['diff'], $c['actual'], $c['expected']);
    }
    if (!($report['shares']['ok'] ?? true)) {
        foreach (array_slice($report['shares']['violations'] ?? [], 0, 3) as $v) {
            $parts[] = sprintf('股票不平 %s 差 %d 股', $v['code'], $v['diff']);
        }
    }
    if (!($report['rows']['ok'] ?? true)) {
        foreach (array_slice($report['rows']['violations'] ?? [], 0, 3) as $v) {
            $parts[] = sprintf('%s x%s', $v['check'], $v['count'] ?? '?');
        }
    }
    return $parts ? implode('; ', $parts) : '正常';
}

/**
 * 自动冻结: 记录管理日志 + 暂停市场 + 标注冻结原因 (幂等)
 */
function healthFreeze(PDO $db, array $report, string $source): void {
    $detail = mb_substr(healthFormatReport($report), 0, 1000);

    $sysId = (int)$db->query("SELECT id FROM users WHERE role = 'system' ORDER BY id LIMIT 1")->fetchColumn();

    $db->prepare("
        UPDATE market_state
        SET is_paused = TRUE, health_state = 'FROZEN', health_detail = :d, health_checked_at = CURRENT_TIMESTAMP
        WHERE id = 1
    ")->execute(['d' => $detail]);

    try {
        $db->prepare("
            INSERT INTO admin_logs (admin_id, action, target_type, target_id, details_json)
            VALUES (:aid, 'AUTO_FREEZE_HEALTH', 'MARKET', '1', :dj)
        ")->execute([
            'aid' => $sysId > 0 ? $sysId : 1,
            'dj'  => json_encode(['source' => $source, 'detail' => $detail, 'report' => $report], JSON_UNESCAPED_UNICODE),
        ]);
    } catch (Throwable $e) {
        error_log('[health] 冻结日志写入失败: ' . $e->getMessage());
    }

    error_log('[health] 市场已自动冻结 (' . $source . '): ' . $detail);
}

/**
 * 提交前门禁: 返回 null 表示通过; 不通过返回体检报告 (由 DB::commit 撤销并冻结)
 */
function healthGateCheck(PDO $db): ?array {
    $report = healthCheck($db);
    return $report['ok'] ? null : $report;
}

/**
 * 周期体检 (tick 内调用): 正常则刷新体检时间戳; 异常则冻结市场 (不打断本次事务)
 */
function healthTickAudit(PDO $db): void {
    $report = healthCheck($db);
    if ($report['ok']) {
        $db->exec("UPDATE market_state SET health_checked_at = CURRENT_TIMESTAMP, health_state = 'OK' WHERE id = 1 AND health_state = 'OK'");
        return;
    }
    healthFreeze($db, $report, 'TICK_AUDIT');
}


// ==============================================================================
// 认证与会话 (requireAuth / requireAdmin 等)
// ==============================================================================

/**
 * 判断当前请求是否走 HTTPS (含反向代理透传场景)
 */
function isHttpsRequest(): bool {
    if (($_SERVER['HTTPS'] ?? '') === 'on') {
        return true;
    }
    return ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/**
 * 获取当前登录用户
 */
function getCurrentUser(): ?array {
    $token = getBearerToken();
    if (!$token) {
        return null;
    }
    $db = DB::getConnection();
    $stmt = $db->prepare('
        SELECT u.id, u.username, u.role, u.balance, u.locked_margin, u.initial_fund, u.status,
               TO_CHAR(u.created_at, \'YYYY-MM-DD\') AS created_date,
               s.expires_at 
        FROM user_sessions s
        JOIN users u ON s.user_id = u.id
        WHERE s.token = :token AND s.expires_at > CURRENT_TIMESTAMP
    ');
    $stmt->execute(['token' => $token]);
    $user = $stmt->fetch();
    if ($user && $user['status'] === 'banned') {
        return null;
    }
    return $user ?: null;
}

/**
 * 必须认证拦截器
 */
function requireAuth(): array {
    $user = getCurrentUser();
    if (!$user) {
        errorResponse('未登录或登录状态已失效，请重新登录', 401);
    }
    return $user;
}

/**
 * 必须管理员拦截器
 */
function requireAdmin(): array {
    $user = requireAuth();
    if ($user['role'] !== 'admin') {
        errorResponse('权限不足，仅管理员可执行此操作', 403);
    }
    return $user;
}



// ==============================================================================
// 数据库连接与 schema 自愈
// ==============================================================================
/**
 * 事务级单写者锁 (PostgreSQL advisory lock)
 *
 * 设计规则: 全市场共用一把写锁 —— 任何会改动市场数据 (行情/订单/资金/持仓/库存)
 * 的事务, 在开始写入前必须取锁; 事务结束自动释放。
 *  - worker tick / 全量重摆 / 清理 / 玩家买卖 / 做空开平 全部串行;
 *  - 单锁模型下不存在锁顺序, ABBA 死锁结构性不可能;
 *  - 游戏量级 (每秒几笔操作 + 每 3 秒一个 tick) 完全无感。
 */
final class TxLock {
    private static bool $held = false;

    /** 新事务开始: 清空持有状态 (连接复用进程内的兜底) */
    public static function reset(): void {
        self::$held = false;
    }

    /** 取全市场写锁 (同一事务重复调用为 no-op) */
    public static function global(PDO $db): void {
        if (self::$held) {
            return;
        }
        $db->query("SELECT pg_advisory_xact_lock(hashtext('cyberstock:write'))");
        self::$held = true;
    }

    /** 兼容旧调用点: 单标的写操作同样并入全市场写锁 */
    public static function stock(PDO $db, string $code): void {
        self::global($db);
    }
}

class DB {
    /** 当前 schema 版本 (DDL 集合变更时 +1); 库内标记一致即跳过全部 DDL */
    private const SCHEMA_VERSION = 202;

    private static ?PDO $instance = null;

    public static function getConnection(): PDO {
        if (self::$instance === null) {
            $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;', DB_HOST, DB_PORT, DB_NAME);
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            try {
                self::$instance = new PDO($dsn, DB_USER, DB_PASSWORD, $options);
                // 自愈机制：若数据库尚未建表或股票池为空，自动执行初始化脚本
                self::ensureSchema(self::$instance);
            } catch (PDOException $e) {
                // 安全脱敏: 原始异常含内网主机/端口/驱动细节, 仅写入日志, 不向前端泄露
                error_log('Database Connection Error: ' . $e->getMessage());
                errorResponse('数据库连接失败，请稍后重试 (若持续失败请联系管理员检查数据库服务)', 500);
            }
        }
        return self::$instance;
    }

    private static function ensureSchema(PDO $pdo): void {
        try {
            // 已是当前 schema: 完全跳过 DDL (稳态零 DDL, 不与交易事务抢锁)
            if (self::schemaIsCurrent($pdo)) {
                return;
            }

            // DDL 与交易事务互锁防护: 建表/改列需要 AccessExclusiveLock, 而撮合事务持有
            // stocks 行锁 (FOR UPDATE), 两者相遇即死锁 (多进程 Apache 下每个 worker 建连都会触发)。
            // 办法: 全程持有全市场写锁, 与所有写事务串行, 再执行 DDL。
            $pdo->beginTransaction();
            $pdo->query("SELECT pg_advisory_xact_lock(hashtext('cyberstock:write'))");
            try {
                // 排队期间可能已被别的进程迁移完成, 复查一次避免重复 DDL
                if (!self::schemaIsCurrent($pdo)) {
                    $tableCheck = $pdo->query("SELECT to_regclass('public.stocks')")->fetchColumn();
                    $needInit = false;
                    if (!$tableCheck) {
                        $needInit = true;
                    } else {
                        $count = (int)$pdo->query("SELECT COUNT(*) FROM stocks")->fetchColumn();
                        if ($count === 0) {
                            $needInit = true;
                        }
                    }
                    if ($needInit && file_exists(__DIR__ . '/init.sql')) {
                        $sql = file_get_contents(__DIR__ . '/init.sql');
                        $pdo->exec($sql);
                    }

                    // 增量热更新机制：保证流通盘、融券池、签到低保及久留美账号就绪
                    self::runIncrementalDdl($pdo);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } catch (Exception $e) {
            error_log("Schema auto-init notice: " . $e->getMessage());
        }
    }

    private static function runIncrementalDdl(PDO $pdo): void {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS schema_meta (
                    id INT PRIMARY KEY DEFAULT 1,
                    version INT NOT NULL,
                    applied_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
            ");

            $pdo->exec("
                ALTER TABLE stocks ADD COLUMN IF NOT EXISTS total_shares BIGINT NOT NULL DEFAULT 200000;
                ALTER TABLE stocks ADD COLUMN IF NOT EXISTS max_short_shares BIGINT NOT NULL DEFAULT 60000;
                ALTER TABLE stocks ADD COLUMN IF NOT EXISTS unlock_required_users INT NOT NULL DEFAULT 1;

                -- 初始化人数梯队解锁门槛 (汇率标的 USD/JPY 恒定 1 人解禁, 排除在梯队规则外)
                UPDATE stocks SET unlock_required_users = 1 WHERE code IN ('000001', '600036', '601398', '600519', '002594', '999999', 'USD', 'JPY');
                UPDATE stocks SET unlock_required_users = 3 WHERE code IN ('688981', '688256', '300308', '002230', '300059');
                UPDATE stocks SET unlock_required_users = 4 WHERE code IN ('300750', '002466', '000063', '601127', '002085', '600115');
                UPDATE stocks SET unlock_required_users = 5 WHERE code IN ('601899', '601857', '002475', '300014', '002709', '002460', '300274', '600438');
                UPDATE stocks SET unlock_required_users = 6 WHERE unlock_required_users = 1 AND code NOT IN ('000001', '600036', '601398', '600519', '002594', '999999', 'USD', 'JPY');
                
                CREATE TABLE IF NOT EXISTS daily_checkins (
                    id SERIAL PRIMARY KEY,
                    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    checkin_date DATE NOT NULL,
                    reward_amount NUMERIC(18, 4) NOT NULL DEFAULT 50000.0000,
                    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT uq_user_checkin_date UNIQUE (user_id, checkin_date)
                );
                CREATE INDEX IF NOT EXISTS idx_daily_checkins_user_date ON daily_checkins (user_id, checkin_date);

                CREATE TABLE IF NOT EXISTS bankruptcy_bailouts (
                    id SERIAL PRIMARY KEY,
                    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    bailout_amount NUMERIC(18, 4) NOT NULL DEFAULT 200000.0000,
                    total_assets_before NUMERIC(18, 4) NOT NULL,
                    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_bankruptcy_bailouts_user ON bankruptcy_bailouts (user_id, created_at DESC);

                -- 约束演进: 旧库的 source_type CHECK 白名单缺少 BOT_BROADCAST (跑马灯广播), 按需升级
                DO \$\$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'market_events_source_type_check')
                       AND NOT EXISTS (
                           SELECT 1 FROM pg_constraint
                           WHERE conname = 'market_events_source_type_check'
                             AND pg_get_constraintdef(oid) LIKE '%BOT_BROADCAST%'
                       ) THEN
                        ALTER TABLE market_events DROP CONSTRAINT market_events_source_type_check;
                        ALTER TABLE market_events ADD CONSTRAINT market_events_source_type_check
                            CHECK (source_type = ANY (ARRAY['PLAYER_ACTION', 'SYSTEM_SIM', 'REAL_MAPPING', 'ADMIN', 'BOT_BROADCAST']::varchar[]));
                    END IF;
                END \$\$;

                -- 跑马灯广播限频记录 (MCP 操盘手等登录用户全服广播)
                CREATE TABLE IF NOT EXISTS bot_broadcasts (
                    id SERIAL PRIMARY KEY,
                    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    title VARCHAR(200) NOT NULL,
                    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_bot_broadcasts_user_time ON bot_broadcasts (user_id, created_at DESC);

                -- 登录暴力破解防护: 失败尝试记录 (按用户名+IP 节流)
                CREATE TABLE IF NOT EXISTS login_failures (
                    id BIGSERIAL PRIMARY KEY,
                    username VARCHAR(64) NOT NULL,
                    ip_address VARCHAR(64) NOT NULL DEFAULT '',
                    failed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_login_failures_lookup ON login_failures (username, ip_address, failed_at DESC);

                -- 自动交易策略表 (服务器端引擎, 关网页不丢失)
                CREATE TABLE IF NOT EXISTS auto_strategies (
                    id BIGSERIAL PRIMARY KEY,
                    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    stock_code VARCHAR(16) NOT NULL REFERENCES stocks(code),
                    name VARCHAR(40) NOT NULL DEFAULT '',
                    direction VARCHAR(8) NOT NULL CHECK (direction IN ('buy', 'sell')),
                    condition_type VARCHAR(16) NOT NULL CHECK (condition_type IN ('price', 'percentage', 'profit', 'time')),
                    condition_operator VARCHAR(8) NOT NULL CHECK (condition_operator IN ('above', 'below', 'equal')),
                    condition_value NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    quantity INT NOT NULL CHECK (quantity > 0),
                    price_type VARCHAR(8) NOT NULL DEFAULT 'MARKET' CHECK (price_type IN ('MARKET', 'LIMIT')),
                    limit_price NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    stop_loss NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    take_profit NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    max_amount NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    is_active BOOLEAN NOT NULL DEFAULT TRUE,
                    max_trigger_count INT NOT NULL DEFAULT 1,
                    triggered_count INT NOT NULL DEFAULT 0,
                    last_triggered_at TIMESTAMPTZ,
                    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_auto_strategies_user ON auto_strategies (user_id);
                CREATE INDEX IF NOT EXISTS idx_auto_strategies_active ON auto_strategies (is_active);

                -- 自动交易触发记录表
                CREATE TABLE IF NOT EXISTS auto_trade_logs (
                    id BIGSERIAL PRIMARY KEY,
                    strategy_id BIGINT NOT NULL REFERENCES auto_strategies(id) ON DELETE CASCADE,
                    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    stock_code VARCHAR(16) NOT NULL,
                    direction VARCHAR(8) NOT NULL,
                    quantity INT NOT NULL,
                    price NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    success BOOLEAN NOT NULL DEFAULT FALSE,
                    message VARCHAR(200) NOT NULL DEFAULT '',
                    pnl NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_auto_logs_user_time ON auto_trade_logs (user_id, created_at DESC);
                CREATE INDEX IF NOT EXISTS idx_auto_logs_fail_time ON auto_trade_logs (created_at) WHERE success = FALSE;
                CREATE INDEX IF NOT EXISTS idx_auto_logs_ok_time ON auto_trade_logs (created_at) WHERE success = TRUE;

                -- 自动交易账户级总开关 (旧库补列)
                ALTER TABLE users ADD COLUMN IF NOT EXISTS auto_trading_enabled BOOLEAN NOT NULL DEFAULT FALSE;

                -- 用户级风控设置 (止损/止盈/单次限额, 对所有卖出策略生效)
                CREATE TABLE IF NOT EXISTS user_auto_settings (
                    user_id INT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                    stop_loss NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    take_profit NUMERIC(18, 4) NOT NULL DEFAULT 0,
                    max_amount NUMERIC(18, 4) NOT NULL DEFAULT 0
                );

                -- ==========================================================
                -- 2.0.0 新市场引擎 (真实锚 + 订单簿撮合 + 系统做市 + 守恒)
                -- ==========================================================
                -- 真实锚价 (隐藏列, 绝不出现在任何前端接口)
                ALTER TABLE stocks ADD COLUMN IF NOT EXISTS anchor_price NUMERIC(18, 6);
                -- 系统盘口重摆基点 (窗口内凸性外推的基准, 每次联系现实重摆时刷新)
                ALTER TABLE stocks ADD COLUMN IF NOT EXISTS mm_base_price NUMERIC(18, 6);
                -- 价格列拓宽精度 (支持日元等小价格标的的多档盘口)
                ALTER TABLE stocks ALTER COLUMN current_price TYPE NUMERIC(18, 6);
                ALTER TABLE stocks ALTER COLUMN prev_close TYPE NUMERIC(18, 6);
                ALTER TABLE stocks ALTER COLUMN open_price TYPE NUMERIC(18, 6);
                ALTER TABLE stocks ALTER COLUMN high_price TYPE NUMERIC(18, 6);
                ALTER TABLE stocks ALTER COLUMN low_price TYPE NUMERIC(18, 6);
                ALTER TABLE stocks ADD COLUMN IF NOT EXISTS is_frozen BOOLEAN NOT NULL DEFAULT FALSE;
                -- 拉取日切标记 (跨日时把 prev_close 滚动为上一收盘)
                ALTER TABLE market_state ADD COLUMN IF NOT EXISTS last_anchor_date DATE;

                -- 外部行情抓取健康度
                CREATE TABLE IF NOT EXISTS feed_status (
                    id BIGSERIAL PRIMARY KEY,
                    source VARCHAR(16) NOT NULL,
                    success BOOLEAN NOT NULL DEFAULT FALSE,
                    updated_count INT NOT NULL DEFAULT 0,
                    message VARCHAR(200) NOT NULL DEFAULT '',
                    checked_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_feed_status_time ON feed_status (checked_at DESC);

                -- K 线保留期清理专用索引 (period + candle_time, 使按时间批量删除高效)
                CREATE INDEX IF NOT EXISTS idx_candles_time_cleanup ON candles (period, candle_time);

                -- 订单幂等硬约束: 同一用户同一 client_req_id 只能有一条 (防并发双写)
                CREATE UNIQUE INDEX IF NOT EXISTS uq_orders_client_req ON orders (user_id, client_req_id) WHERE client_req_id IS NOT NULL;
                -- 订单剩余量非负约束
                ALTER TABLE orders DROP CONSTRAINT IF EXISTS chk_orders_remaining_nonneg;
                ALTER TABLE orders ADD CONSTRAINT chk_orders_remaining_nonneg CHECK (remaining_quantity >= 0);

                -- ==========================================================
                -- 2.0 系统体检基建: 做空借券来源计数 + 健康状态
                -- ==========================================================
                -- 空头持仓按借券来源拆分计数 (股票守恒: 库存 + 多头 + 借自系统券池 == 总股本)
                ALTER TABLE positions ADD COLUMN IF NOT EXISTS borrowed_system BIGINT NOT NULL DEFAULT 0;
                ALTER TABLE positions ADD COLUMN IF NOT EXISTS borrowed_player BIGINT NOT NULL DEFAULT 0;
                DO $$
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_positions_borrowed_nonneg') THEN
                        ALTER TABLE positions ADD CONSTRAINT chk_positions_borrowed_nonneg
                            CHECK (borrowed_system >= 0 AND borrowed_player >= 0);
                    END IF;
                END $$;

                -- 市场健康状态 (OK / FROZEN=体检异常自动冻结)
                ALTER TABLE market_state ADD COLUMN IF NOT EXISTS health_state VARCHAR(16) NOT NULL DEFAULT 'OK';
                ALTER TABLE market_state ADD COLUMN IF NOT EXISTS health_detail TEXT NOT NULL DEFAULT '';
                ALTER TABLE market_state ADD COLUMN IF NOT EXISTS health_checked_at TIMESTAMPTZ;

                -- 现金守恒外部注入项专用索引 (管理员调整 / 账户注销清算)
                CREATE INDEX IF NOT EXISTS idx_account_ledger_admin_adjust
                    ON account_ledger (change_type) WHERE change_type IN ('ADMIN_ADJUST', 'ACCOUNT_DELETION');
                -- 额度兑换流出项索引 (2.1)
                CREATE INDEX IF NOT EXISTS idx_account_ledger_quota_exchange
                    ON account_ledger (change_type) WHERE change_type = 'QUOTA_EXCHANGE';

                -- 系统做市商账户 (守恒基准: 10 亿现金 + 全部初始股票)
                CREATE TABLE IF NOT EXISTS market_account (
                    id INT PRIMARY KEY DEFAULT 1 CHECK (id = 1),
                    cash NUMERIC(20, 4) NOT NULL DEFAULT 0,
                    initial_cash NUMERIC(20, 4) NOT NULL DEFAULT 0,
                    initial_stock_value NUMERIC(20, 4) NOT NULL DEFAULT 0,
                    fee_income NUMERIC(20, 4) NOT NULL DEFAULT 0,
                    short_fee_income NUMERIC(20, 4) NOT NULL DEFAULT 0,
                    realized_pnl NUMERIC(20, 4) NOT NULL DEFAULT 0,
                    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );

                -- 系统做市持仓 (每股库存)
                CREATE TABLE IF NOT EXISTS market_inventory (
                    stock_code VARCHAR(16) PRIMARY KEY REFERENCES stocks(code) ON DELETE CASCADE,
                    quantity BIGINT NOT NULL DEFAULT 0 CHECK (quantity >= 0),
                    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );

                -- 订单簿扩展: 区分系统挂单 + 剩余未成交量 + 借券来源
                ALTER TABLE orders ADD COLUMN IF NOT EXISTS remaining_quantity BIGINT NOT NULL DEFAULT 0;
                ALTER TABLE orders ADD COLUMN IF NOT EXISTS is_system BOOLEAN NOT NULL DEFAULT FALSE;
                ALTER TABLE orders ADD COLUMN IF NOT EXISTS borrow_source VARCHAR(8);
                CREATE INDEX IF NOT EXISTS idx_orders_book ON orders (stock_code, direction, status, price);

                -- role 约束扩展 (新增 system 角色, 供系统做市账户使用)
                ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check;
                ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('user', 'admin', 'system'));

                -- 序列自愈: 若种子数据显式插入过 id, 校准序列避免主键冲突
                SELECT setval('users_id_seq', GREATEST((SELECT COALESCE(MAX(id), 1) FROM users), 1));
            ");

            // 自动就绪 AI 交易对手福贺久留美账号
            // 安全: 密码不再使用源码内置哈希 (防源码泄露后被网页直接登录), 由 KURUMI_PASSWORD 环境变量运行时派生 bcrypt
            $kurumiPassword = getenv('KURUMI_PASSWORD') ?: 'KurumiFX2026!';
            $stmtKurumi = $pdo->prepare("
                INSERT INTO users (username, password_hash, role, balance, locked_margin, initial_fund)
                VALUES (:u, :hash, 'user', 20000000.0000, 0, 20000000.0000)
                ON CONFLICT (username) DO NOTHING
            ");
            $stmtKurumi->execute([
                'u' => '福贺久留美',
                'hash' => password_hash($kurumiPassword, PASSWORD_BCRYPT)
            ]);

            // ==========================================================
            // 2.0 汇率标的 (人民币/美元、人民币/日元), 24h 有真实锚
            //    价格口径: USD = 1美元兑人民币; JPY = 1日元兑人民币
            // ==========================================================
            $pdo->exec("
                INSERT INTO stocks (code, name, industry, current_price, prev_close, open_price, high_price, low_price, liquidity_depth, total_shares, max_short_shares, unlock_required_users)
                VALUES
                  ('USD', '人民币/美元', '外汇', 7.2000, 7.2000, 7.2000, 7.2000, 7.2000, 1000000, 5000000, 500000, 1),
                  ('JPY', '人民币/日元', '外汇', 23.6000, 23.6000, 23.6000, 23.6000, 23.6000, 1000000, 5000000, 500000, 1)
                ON CONFLICT (code) DO NOTHING
            ");
            // 系统持有汇率标的初始库存
            $pdo->exec("
                INSERT INTO market_inventory (stock_code, quantity)
                SELECT code, COALESCE(total_shares, 5000000) FROM stocks WHERE code IN ('USD','JPY')
                ON CONFLICT (stock_code) DO NOTHING
            ");
            // v1 遗留库修正: 汇率标的的价格基准字段若与现价量级严重不符 (如 JPY 旧值 0.047 vs 现价 23.6),
            // 归位到现价, 使涨跌幅/涨跌停基准正确 (幂等: 仅当偏差 >50% 时才修)
            $pdo->exec("
                UPDATE stocks SET
                    prev_close = current_price, open_price = current_price,
                    high_price = GREATEST(high_price, current_price), low_price = LEAST(low_price, current_price),
                    updated_at = CURRENT_TIMESTAMP
                WHERE code IN ('USD','JPY')
                  AND current_price > 0
                  AND (prev_close <= 0 OR prev_close < current_price * 0.5 OR prev_close > current_price * 2)
            ");

            // ==========================================================
            // 系统做市商账户初始化 (幂等: 仅首次注入 10 亿现金 + 全部初始股票)
            // 守恒基准: 系统初始现金 + 初始股票市值 = 全服资金起点
            // ==========================================================
            // 系统做市专用用户 (承载系统挂单的 user_id, 不计入玩家列表)
            $pdo->prepare("
                INSERT INTO users (username, password_hash, role, balance, locked_margin, initial_fund, status)
                VALUES (:u, :hash, 'system', 0, 0, 0, 'active')
                ON CONFLICT (username) DO NOTHING
            ")->execute([
                'u' => '__MARKET_MAKER__',
                'hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
            ]);
            $mmUserId = (int)$pdo->query("SELECT id FROM users WHERE username = '__MARKET_MAKER__'")->fetchColumn();

            $mmExists = $pdo->query('SELECT id FROM market_account WHERE id = 1')->fetchColumn();
            if (!$mmExists) {
                $initCash = (float)(getenv('MARKET_MAKER_INIT_CASH') ?: 1000000000.0);
                // 初始股票市值 = Σ(现价 × 基础股本)
                $initStockValue = (float)$pdo->query('
                    SELECT COALESCE(SUM(current_price * COALESCE(total_shares, 200000)), 0) FROM stocks
                ')->fetchColumn();

                $pdo->prepare('
                    INSERT INTO market_account (id, cash, initial_cash, initial_stock_value)
                    VALUES (1, :c, :c, :sv)
                ')->execute(['c' => $initCash, 'sv' => round($initStockValue, 2)]);

                // 系统持有全部初始股票
                $pdo->exec('
                    INSERT INTO market_inventory (stock_code, quantity)
                    SELECT code, COALESCE(total_shares, 200000) FROM stocks
                    ON CONFLICT (stock_code) DO NOTHING
                ');

                error_log(sprintf('[2.0] 系统做市账户已初始化: 现金 %.2f, 初始股票市值 %.2f', $initCash, $initStockValue));
            }

            // ==========================================================
            // 2.1 NewAPI 额度兑换 & 破产救助约束
            // ==========================================================
            $pdo->exec("
                -- NewAPI 账号绑定 (个人中心自助绑定; 仅存用户名与数字 ID)
                ALTER TABLE users ADD COLUMN IF NOT EXISTS newapi_username VARCHAR(50);
                ALTER TABLE users ADD COLUMN IF NOT EXISTS newapi_user_id INT;
                -- 破产救助未还欠款 (领取救助时累加, 自动扣还时递减)
                ALTER TABLE users ADD COLUMN IF NOT EXISTS bailout_debt NUMERIC(18, 4) NOT NULL DEFAULT 0;
                DO \$\$
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_users_bailout_debt_nonneg') THEN
                        ALTER TABLE users ADD CONSTRAINT chk_users_bailout_debt_nonneg CHECK (bailout_debt >= 0);
                    END IF;
                END \$\$;

                -- 额度兑换流水 (成功记录; client_req_id 幂等去重)
                CREATE TABLE IF NOT EXISTS quota_exchanges (
                    id SERIAL PRIMARY KEY,
                    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    client_req_id VARCHAR(64) NOT NULL UNIQUE,
                    amount_cny NUMERIC(18, 4) NOT NULL CHECK (amount_cny > 0),
                    usd_amount NUMERIC(18, 6) NOT NULL,
                    quota_points BIGINT NOT NULL CHECK (quota_points > 0),
                    newapi_user_id INT NOT NULL,
                    newapi_username VARCHAR(50) NOT NULL DEFAULT '',
                    status VARCHAR(16) NOT NULL DEFAULT 'SUCCESS' CHECK (status IN ('SUCCESS', 'FAILED')),
                    error_message TEXT NOT NULL DEFAULT '',
                    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_quota_exchanges_user ON quota_exchanges (user_id, created_at DESC);
            ");

            // ==========================================================
            // 2.1.1 性能优化索引 (热查询覆盖; 全部 IF NOT EXISTS 幂等)
            // ==========================================================
            $pdo->exec("
                -- 订单簿/撮合/五档盘口: 只索引未成交挂单
                CREATE INDEX IF NOT EXISTS idx_orders_open_book
                    ON orders (stock_code, direction, price)
                    WHERE status IN ('PENDING', 'PARTIALLY_FILLED') AND remaining_quantity > 0;
                -- 系统做市档位计数 (engineExtendSystemLadder 每 tick 调用)
                CREATE INDEX IF NOT EXISTS idx_orders_system_open
                    ON orders (stock_code, direction)
                    WHERE is_system = TRUE AND status IN ('PENDING', 'PARTIALLY_FILLED') AND remaining_quantity > 0;
                -- 按标的+持仓方向聚合 (详情页锁仓/借券统计、强平巡检)
                CREATE INDEX IF NOT EXISTS idx_positions_stock_type
                    ON positions (stock_code, position_type);
                -- 用户资金流水按时间倒序查询
                CREATE INDEX IF NOT EXISTS idx_account_ledger_user_time
                    ON account_ledger (user_id, created_at DESC);
                -- 按标的查询最近成交
                CREATE INDEX IF NOT EXISTS idx_trades_stock_time
                    ON trades (stock_code, created_at DESC);
            ");

            // 打版本标记: 之后所有连接直接跳过 DDL (避免多进程 Apache 反复执行 DDL 抢锁)
            $pdo->prepare('
                INSERT INTO schema_meta (id, version, applied_at) VALUES (1, :v, CURRENT_TIMESTAMP)
                ON CONFLICT (id) DO UPDATE SET version = EXCLUDED.version, applied_at = CURRENT_TIMESTAMP
            ')->execute(['v' => self::SCHEMA_VERSION]);
        } catch (Exception $e) {
            error_log('Incremental DDL failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /** schema 是否已是当前版本 (是则完全跳过 DDL); 用 to_regclass 探测避免在事务内触发异常导致事务 abort */
    private static function schemaIsCurrent(PDO $pdo): bool {
        try {
            $exists = $pdo->query("SELECT to_regclass('public.schema_meta')")->fetchColumn();
            if (!$exists) {
                return false;
            }
            $version = $pdo->query("SELECT version FROM schema_meta WHERE id = 1")->fetchColumn();
            return $version !== false && (int)$version >= self::SCHEMA_VERSION;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function beginTransaction(): void {
        TxLock::reset();
        self::getConnection()->beginTransaction();
    }

    public static function commit(): void {
        $pdo = self::getConnection();
        if (!$pdo->inTransaction()) {
            return;
        }

        // 提交前门禁: 每笔写事务先体检"钱/股守恒 + 行级不变量", 不通过 → 整笔撤销 + 自动冻结
        if (HEALTH_GATE_ENABLED) {
            $violation = healthGateCheck($pdo);
            if ($violation !== null) {
                $pdo->rollBack();
                TxLock::reset();
                try {
                    healthFreeze($pdo, $violation, 'COMMIT_GATE');
                } catch (Throwable $e) {
                    error_log('[health] 自动冻结失败: ' . $e->getMessage());
                }
                $msg = '系统体检发现数据异常，本笔操作已撤销并自动冻结市场: ' . healthFormatReport($violation);
                if (php_sapi_name() === 'cli') {
                    throw new RuntimeException($msg);
                }
                errorResponse('系统体检发现数据异常，本笔操作已撤销并自动冻结市场，请等待管理员处理', 500);
            }
        }

        $pdo->commit();
        TxLock::reset();
    }

    public static function rollBack(): void {
        if (self::getConnection()->inTransaction()) {
            self::getConnection()->rollBack();
        }
        TxLock::reset();
    }

    /** 丢弃当前连接 (数据库重启/网络中断后的守护进程自愈) */
    public static function reset(): void {
        self::$instance = null;
        TxLock::reset();
    }
}
