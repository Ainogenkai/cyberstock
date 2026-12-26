<?php
/**
 * 赛博多人股市 2.0 - 行情域 (真实锚抓取 / 市场 tick / 新闻事件)
 *
 * 包含:
 *  - 外部真实行情抓取与跳价调度 (refreshAnchors, feedDispatch)
 *  - 市场 tick 引擎 (撮合推进/开盘补挂/强平巡检/自动策略/周期体检)
 *  - 玩家行为驱动新闻事件系统 (evaluateMarketEvents, eventsDispatch)
 */

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/trading.php';
require_once __DIR__ . '/account.php';

// ==============================================================================
// 外部真实行情抓取器 (腾讯 A股 + 实时汇率; 多源降级)
// ==============================================================================

/** 带超时与降级的 HTTP GET (返回 body 字符串或 null) */
function feedHttpGet(string $url, int $timeout = FEED_HTTP_TIMEOUT): ?string {
    if (!function_exists('curl_init')) {
        // 无 curl 扩展时退回 file_get_contents
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        return ($body === false) ? null : $body;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (CyberStock Feed)',
        // 部分行情源要求 Referer
        CURLOPT_HTTPHEADER     => ['Referer: https://finance.sina.com.cn'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code >= 400) {
        return null;
    }
    return $body;
}

/** 判断股票代码应加的交易所前缀 (6 开头=沪 sh, 其余=深 sz) */
function feedToTencentCode(string $code): string {
    $code = trim($code);
    if (!preg_match('/^\d{6}$/', $code)) {
        return '';
    }
    // 沪市: 60/68 开头; 深市: 00/30 开头
    if (str_starts_with($code, '6')) {
        return 'sh' . $code;
    }
    return 'sz' . $code;
}

/**
 * 抓取一批 A 股实时价, 返回 [code => price]
 * 腾讯返回 GBK 编码, v_sh600519="1~名称~代码~现价~昨收~今开~..."
 */
function feedFetchAshareBatch(array $codes): array {
    $tcodes = [];
    foreach ($codes as $c) {
        $t = feedToTencentCode($c);
        if ($t !== '') {
            $tcodes[] = $t;
        }
    }
    if (empty($tcodes)) {
        return [];
    }
    $body = feedHttpGet(TENCENT_QUOTE_URL . implode(',', $tcodes));
    if ($body === null) {
        return [];
    }
    // GBK → UTF-8
    if (function_exists('mb_convert_encoding')) {
        $body = mb_convert_encoding($body, 'UTF-8', 'GBK');
    }
    $result = [];
    foreach (explode(';', $body) as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '="')) {
            continue;
        }
        $payload = explode('="', $line, 2)[1];
        $payload = rtrim($payload, '"');
        $f = explode('~', $payload);
        if (count($f) < 6) {
            continue;
        }
        $code = $f[2] ?? '';
        $price = (float)($f[3] ?? 0);
        if ($code !== '' && $price > 0) {
            $result[$code] = $price;
        }
    }
    return $result;
}

/** 抓取全部 A 股锚价 (分批, 每批 FEED_BATCH_SIZE) */
function feedFetchAllAshare(array $codes): array {
    $all = [];
    foreach (array_chunk($codes, FEED_BATCH_SIZE) as $chunk) {
        $batch = feedFetchAshareBatch($chunk);
        $all += $batch;
        usleep(200000); // 批间隔 200ms, 降低封禁风险
    }
    return $all;
}

/**
 * 抓取腾讯实时外汇报价 (与 A 股同一数据源, 分钟级实时刷新)
 * 请求 whUSDCNY / whUSDJPY, 返回 ['USD_CNY' => float, 'USD_JPY' => float] 或 null
 * 腾讯返回 GBK: v_whUSDCNY="310~美元人民币~USDCNY~6.6920~0~20261015203138~昨收~..."
 * 字段 [3] = 现价; 中间价口径为"1 美元兑 X 外币"
 */
function feedFetchFxFromTencent(): ?array {
    $body = feedHttpGet(TENCENT_QUOTE_URL . 'whUSDCNY,whUSDJPY');
    if ($body === null) {
        return null;
    }
    if (function_exists('mb_convert_encoding')) {
        $body = mb_convert_encoding($body, 'UTF-8', 'GBK');
    }
    $out = [];
    foreach (explode(';', $body) as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '="')) {
            continue;
        }
        $payload = rtrim(explode('="', $line, 2)[1], '"');
        $f = explode('~', $payload);
        if (count($f) < 4) {
            continue;
        }
        $sym = strtoupper($f[2] ?? '');
        $price = (float)($f[3] ?? 0);
        if ($price <= 0) {
            continue;
        }
        if ($sym === 'USDCNY') {
            $out['USD_CNY'] = $price;
        } elseif ($sym === 'USDJPY') {
            $out['USD_JPY'] = $price;
        }
    }
    return (isset($out['USD_CNY'], $out['USD_JPY'])) ? $out : null;
}

/**
 * 抓取汇率, 返回 ['USD_CNY' => float, 'USD_JPY' => float] 或 null
 * 主源: 腾讯 whUSDCNY/whUSDJPY (实时)
 * 备源: open.er-api.com -> frankfurter (日频, 兜底)
 */
function feedFetchFxRates(): ?array {
    // 主源: 腾讯实时外汇
    $tencent = feedFetchFxFromTencent();
    if ($tencent !== null) {
        return $tencent;
    }
    // 备源 1: open.er-api.com
    $body = feedHttpGet(FX_PRIMARY_URL);
    if ($body !== null) {
        $j = json_decode($body, true);
        if (is_array($j) && isset($j['rates']['CNY'], $j['rates']['JPY'])) {
            return [
                'USD_CNY' => (float)$j['rates']['CNY'],
                'USD_JPY' => (float)$j['rates']['JPY'],
            ];
        }
    }
    // 备源 2: frankfurter
    $body = feedHttpGet(FX_FALLBACK_URL);
    if ($body !== null) {
        $j = json_decode($body, true);
        if (is_array($j) && isset($j['rates']['CNY'], $j['rates']['JPY'])) {
            return [
                'USD_CNY' => (float)$j['rates']['CNY'],
                'USD_JPY' => (float)$j['rates']['JPY'],
            ];
        }
    }
    return null;
}

/** 判断当前是否为 A 股交易时段 (按北京时间) */
function feedIsAshareOpen(?int $ts = null): bool {
    $now = $ts ?? time();
    $hm = (int)date('Hi', $now); // 北京时间 (容器 TZ=Asia/Shanghai)
    $wd = (int)date('N', $now);  // 1..7
    if ($wd >= 6) {
        return false; // 周末
    }
    $m1o = (int)str_replace(':', '', ASHARE_MORNING_OPEN);
    $m1c = (int)str_replace(':', '', ASHARE_MORNING_CLOSE);
    $a1o = (int)str_replace(':', '', ASHARE_AFTERNOON_OPEN);
    $a1c = (int)str_replace(':', '', ASHARE_AFTERNOON_CLOSE);
    return ($hm >= $m1o && $hm <= $m1c) || ($hm >= $a1o && $hm <= $a1c);
}

/** 记录抓取健康度 */
function feedLogStatus(PDO $db, string $source, bool $ok, int $updated, string $msg = ''): void {
    try {
        $stmt = $db->prepare('
            INSERT INTO feed_status (source, success, updated_count, message, checked_at)
            VALUES (:s, :ok, :n, :m, CURRENT_TIMESTAMP)
        ');
        $stmt->execute([
            's'  => $source,
            'ok' => $ok ? 'true' : 'false',
            'n'  => $updated,
            'm'  => mb_substr($msg, 0, 200),
        ]);
    } catch (Exception $e) {
        error_log('feedLogStatus error: ' . $e->getMessage());
    }
}

/**
 * 主入口: 抓取现实价并更新锚, 随后逐标的执行"拉取点跳价"
 * (跳价 = 现价 + (现实-现价)×W, 由系统走订单簿真金白银完成; 抓不到时保留旧锚不跳)
 * @return array 统计结果
 */
function refreshAnchors(PDO $db): array {
    $failed  = 0;
    $nowOpen = feedIsAshareOpen();

    // 0. 跨日日切: 全部标的 prev_close 滚动为上一收盘 (涨跌停/涨跌幅基准归位)
    $today = date('Y-m-d');
    $lastDate = $db->query('SELECT last_anchor_date FROM market_state WHERE id = 1')->fetchColumn();
    if ($lastDate != $today) {
        $db->exec('UPDATE stocks SET prev_close = current_price');
        $db->prepare('UPDATE market_state SET last_anchor_date = :d WHERE id = 1')->execute(['d' => $today]);
    }

    // 事件漂移 (叠加进跳价目标, 事件因子随多次拉取分步释放)
    $eventDrift = [];
    $industryDrift = [];
    foreach ($db->query('SELECT stock_code, industry, impact_factor FROM market_events WHERE is_active = TRUE AND expires_at > CURRENT_TIMESTAMP')->fetchAll() as $ev) {
        if (!empty($ev['stock_code'])) {
            $eventDrift[$ev['stock_code']] = ($eventDrift[$ev['stock_code']] ?? 0) + (float)$ev['impact_factor'];
        }
        if (!empty($ev['industry'])) {
            $industryDrift[$ev['industry']] = ($industryDrift[$ev['industry']] ?? 0) + (float)$ev['impact_factor'];
        }
    }

    // 1. 抓取现实价 → 待跳价清单 changed[code] = 现实价
    $changed = [];

    // 1a. A 股 (仅交易时段, 休市冻结)
    if ($nowOpen) {
        $codes = $db->query("SELECT code FROM stocks WHERE code ~ '^[0-9]{6}$'")->fetchAll(PDO::FETCH_COLUMN);
        $prices = feedFetchAllAshare($codes);
        if (!empty($prices)) {
            $changed += $prices;
            feedLogStatus($db, 'ASHARE', true, count($prices));
        } else {
            $failed++;
            feedLogStatus($db, 'ASHARE', false, 0, '主/备源均失败, 保留上一轮锚价');
        }
    }

    // 1b. 汇率 (24h): 美元=1USD兑CNY; 日元=1CNY兑JPY (避免 0.04 全同小数)
    $fx = feedFetchFxRates();
    if ($fx !== null) {
        $changed['USD'] = round($fx['USD_CNY'], 4);
        $changed['JPY'] = round($fx['USD_JPY'] / max(0.0001, $fx['USD_CNY']), 4);
        feedLogStatus($db, 'FX', true, 2, "USD_CNY={$fx['USD_CNY']} USD_JPY={$fx['USD_JPY']}");
    } else {
        $failed++;
        feedLogStatus($db, 'FX', false, 0, '汇率主/备源均失败, 保留上一轮锚价');
    }

    // 2. 落锚 + 逐标的跳价 (每个标的一个独立事务, 单个失败不影响其余)
    $updated = 0;
    $jumped = 0;
    $stmtAnchor = $db->prepare('UPDATE stocks SET anchor_price = :p, updated_at = CURRENT_TIMESTAMP WHERE code = :c');
    $stmtCur = $db->prepare('SELECT current_price FROM stocks WHERE code = :c');
    foreach ($changed as $code => $real) {
        if ($real <= 0) {
            continue;
        }
        $stmtCur->execute(['c' => $code]);
        $cur = (float)$stmtCur->fetchColumn();
        if ($cur <= 0) {
            continue;
        }
        // 锚变化才跳 (价格未变的标的无需扰动订单簿)
        $stmtAnchor->execute(['p' => $real, 'c' => $code]);
        if (abs($real - $cur) < max(0.000001, $cur * 0.0001)) {
            $updated++;
            continue;
        }
        // 跳价目标 = 现价 + (现实-现价)×W, 叠加事件漂移
        $target = $cur + ($real - $cur) * ANCHOR_JUMP_WEIGHT;
        $drift = (($eventDrift[$code] ?? 0.0) + ($industryDrift[$code] ?? 0.0)) * 0.1;
        if (abs($drift) > 0.0001) {
            $target = $target * (1.0 + $drift);
        }
        DB::beginTransaction();
        try {
            engineRepriceToAnchor($db, $code, $target);
            DB::commit();
            $jumped++;
            $updated++;
        } catch (Exception $e) {
            DB::rollBack();
            error_log("Reprice {$code} error: " . $e->getMessage());
        }
    }

    return [
        'ashare_open' => $nowOpen,
        'updated'     => $updated,
        'jumped'      => $jumped,
        'failed'      => $failed,
    ];
}



// ==============================================================================
// HTTP 入口: 行情抓取管理 (旧网址 /api/feed.php → api.php 路由至此, 仅管理员)
// ==============================================================================
function feedDispatch(): void {
    $user = requireAuth();
    if (($user['role'] ?? '') !== 'admin') {
        errorResponse('仅管理员可操作行情抓取', 403);
    }
    $db = DB::getConnection();
    $action = $_GET['action'] ?? 'status';

    switch ($action) {
        case 'refresh':
            $res = refreshAnchors($db);
            jsonResponse($res, '锚价抓取完成');
            break;

        case 'status':
            $rows = $db->query('
                SELECT source, success, updated_count, message,
                       TO_CHAR(checked_at, \'YYYY-MM-DD HH24:MI:SS\') AS checked_at
                FROM feed_status ORDER BY id DESC LIMIT 10
            ')->fetchAll();
            $anchors = $db->query('
                SELECT code, name, current_price, anchor_price
                FROM stocks WHERE anchor_price IS NOT NULL
                ORDER BY code LIMIT 20
            ')->fetchAll();
            jsonResponse([
                'ashare_open' => feedIsAshareOpen(),
                'recent'      => $rows,
                'sample_anchors' => $anchors,
            ]);
            break;

        default:
            errorResponse('未知的行情抓取操作', 404);
    }
}


// ==============================================================================
// 新闻事件引擎
// ==============================================================================

/**
 * 预置现实关联与系统模拟新闻事件候选池
 */
function getSystemNewsTemplates(): array {
    return [
        [
            'title' => '【宏观要闻】央行释放积极货币政策信号，市场流动性预期充裕',
            'content' => '央行今日表态将综合运用多种货币政策工具，保持流动性合理充裕。大金融与基建板块资金关注度显著上升。',
            'category' => 'POLICY_NEWS',
            'industry' => '商业银行',
            'impact_factor' => 0.025,
            'duration' => 240
        ],
        [
            'title' => '【硬核科技】全自主先进制程半导体产线顺利点亮，芯片自主可控再提速',
            'content' => '国家级科技专项取得阶段性关键成果，本土半导体供应链良品率大幅超出市场预期，芯片及设备龙头全线受益。',
            'category' => 'TECH_BREAKTHROUGH',
            'industry' => '半导体芯片',
            'impact_factor' => 0.035,
            'duration' => 300
        ],
        [
            'title' => '【绿色能源】固态动力电池完成全尺寸实车耐久测试，续航突破新纪录',
            'content' => '头部新能源电池厂商宣布下一代高能量密度固态电池正式进入试产阶段，新能源汽车整车与电池产业链迎来估值重塑。',
            'category' => 'TECH_BREAKTHROUGH',
            'industry' => '新能源电池',
            'impact_factor' => 0.030,
            'duration' => 240
        ],
        [
            'title' => '【消费复苏】传统节日旺季批价企稳回升，高端消费需求韧性彰显',
            'content' => '渠道调研显示高端白酒动销好于悲观预期，回款进度符合旺季节奏，白酒龙头企业现金流充沛展现极高抗周期属性。',
            'category' => 'INDUSTRY_RUMOR',
            'industry' => '白酒消费',
            'impact_factor' => 0.020,
            'duration' => 200
        ],
        [
            'title' => '【医药创新】首创靶向抗癌新药获国家药监局附条件批准上市',
            'content' => '国内药企自主研发的创新药临床三期试验达到主要终点并加速获批，海外授权许可收入有望进入爆发期。',
            'category' => 'TECH_BREAKTHROUGH',
            'industry' => '生物医药',
            'impact_factor' => 0.030,
            'duration' => 240
        ],
        [
            'title' => '【海外扰动】国际地缘摩擦升级引发大宗商品震荡，避险贵金属与能源走高',
            'content' => '受海外地缘局势变化影响，国际原油与黄金期货出现剧烈波动，上游采掘与有色金属板块避险买盘涌现。',
            'category' => 'RANDOM_MACRO',
            'industry' => '有色金属',
            'impact_factor' => 0.025,
            'duration' => 240
        ]
    ];
}

/**
 * 评估玩家群体行为并触发驱动事件
 */
function evaluateMarketEvents(PDO $db): void {
    // 1. 检查最近 120 秒内成交最活跃的股票行为 (2.1.1: 无近期成交时 EXISTS 短路, 跳过聚合查询)
    $hasRecentTrades = (bool)$db->query("SELECT EXISTS(SELECT 1 FROM trades WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '120 seconds')")->fetchColumn();
    if ($hasRecentTrades) {
    $stmtTradeAgg = $db->query('
        SELECT 
            t.stock_code, s.name AS stock_name, s.industry,
            COUNT(*) AS trade_count,
            SUM(CASE WHEN t.direction = \'BUY\' THEN t.quantity ELSE 0 END) AS buy_volume,
            SUM(CASE WHEN t.direction = \'SELL\' THEN t.quantity ELSE 0 END) AS sell_volume,
            SUM(CASE WHEN t.direction = \'SHORT_OPEN\' THEN t.quantity ELSE 0 END) AS short_open_volume
        FROM trades t
        JOIN stocks s ON t.stock_code = s.code
        WHERE t.created_at >= CURRENT_TIMESTAMP - INTERVAL \'120 seconds\'
        GROUP BY t.stock_code, s.name, s.industry
        HAVING COUNT(*) >= 2
    ');
    $activities = $stmtTradeAgg->fetchAll();

    foreach ($activities as $act) {
        $code = $act['stock_code'];
        $name = $act['stock_name'];
        $buyVol = (int)$act['buy_volume'];
        $sellVol = (int)$act['sell_volume'];
        $shortVol = (int)$act['short_open_volume'];

        // 玩家集体狂热做多买入
        if ($buyVol >= 2000 && $buyVol > ($sellVol + $shortVol) * 2) {
            // 防重复触发检查 (过去 5 分钟内同一股票同类事件不重复触发)
            $stmtChk = $db->prepare('
                SELECT id FROM market_events 
                WHERE stock_code = :c AND category = \'MARKET_SURGE\' AND created_at >= CURRENT_TIMESTAMP - INTERVAL \'300 seconds\'
            ');
            $stmtChk->execute(['c' => $code]);
            if (!$stmtChk->fetch()) {
                $stmtIns = $db->prepare('
                    INSERT INTO market_events (title, content, category, source_type, stock_code, industry, impact_factor, duration_sec, expires_at)
                    VALUES (:t, :c, \'MARKET_SURGE\', \'PLAYER_ACTION\', :code, :ind, 0.03, 180, CURRENT_TIMESTAMP + INTERVAL \'180 seconds\')
                ');
                $stmtIns->execute([
                    't' => sprintf('玩家异动：群友集中扫货【%s】！', $name),
                    'c' => sprintf('检测到多名群友短时间内向 %s (%s) 集中注入大量多头买单 (累计 %d 股)，资金合力引发盘面剧烈拉升！', $name, $code, $buyVol),
                    'code' => $code,
                    'ind' => $act['industry']
                ]);
            }
        }

        // 玩家集体开空围猎
        if ($shortVol >= 2000) {
            $stmtChk = $db->prepare('
                SELECT id FROM market_events 
                WHERE stock_code = :c AND category = \'SHORT_SQUEEZE\' AND created_at >= CURRENT_TIMESTAMP - INTERVAL \'300 seconds\'
            ');
            $stmtChk->execute(['c' => $code]);
            if (!$stmtChk->fetch()) {
                $stmtIns = $db->prepare('
                    INSERT INTO market_events (title, content, category, source_type, stock_code, industry, impact_factor, duration_sec, expires_at)
                    VALUES (:t, :c, \'SHORT_SQUEEZE\', \'PLAYER_ACTION\', :code, :ind, -0.03, 180, CURRENT_TIMESTAMP + INTERVAL \'180 seconds\')
                ');
                $stmtIns->execute([
                    't' => sprintf('空头围猎：群友联合开空【%s】！', $name),
                    'c' => sprintf('市场出现大量做空融券盘，累计开空高达 %d 股，%s (%s) 盘中面临强大空头打压压力！', $shortVol, $name, $code),
                    'code' => $code,
                    'ind' => $act['industry']
                ]);
            }
        }
    }
    }

    // 2. 检查是否有熔断股票触发告警
    $stmtCb = $db->query('SELECT code, name, industry FROM stocks WHERE status = \'CIRCUIT_BREAKER\'');
    $cbStocks = $stmtCb->fetchAll();
    foreach ($cbStocks as $cb) {
        $stmtChk = $db->prepare('
            SELECT id FROM market_events 
            WHERE stock_code = :c AND category = \'VOLATILITY_HALT\' AND created_at >= CURRENT_TIMESTAMP - INTERVAL \'180 seconds\'
        ');
        $stmtChk->execute(['c' => $cb['code']]);
        if (!$stmtChk->fetch()) {
            $stmtIns = $db->prepare('
                INSERT INTO market_events (title, content, category, source_type, stock_code, industry, impact_factor, duration_sec, expires_at)
                VALUES (:t, :c, \'VOLATILITY_HALT\', \'SYSTEM_SIM\', :code, :ind, 0.00, 60, CURRENT_TIMESTAMP + INTERVAL \'60 seconds\')
            ');
            $stmtIns->execute([
                't' => sprintf('交易所提示：【%s】触发临时波动熔断！', $cb['name']),
                'c' => sprintf('股票 %s (%s) 单Tick波动达到临界值，自动进入熔断冷静期，暂停撮合交易。', $cb['name'], $cb['code']),
                'code' => $cb['code'],
                'ind' => $cb['industry']
            ]);
        }
    }

    // 3. 低概率触发系统现实关联/宏观资讯 (若当前没有有效系统事件且投掷中)
    $stmtActSys = $db->query('
        SELECT COUNT(*) FROM market_events 
        WHERE is_active = TRUE AND source_type IN (\'SYSTEM_SIM\', \'REAL_MAPPING\') AND expires_at > CURRENT_TIMESTAMP
    ');
    $sysCount = (int)$stmtActSys->fetchColumn();

    if ($sysCount === 0 && mt_rand(1, 100) <= 8) { // 8% 概率生成系统宏观事件
        $templates = getSystemNewsTemplates();
        $item = $templates[array_rand($templates)];

        $stmtIns = $db->prepare('
            INSERT INTO market_events (title, content, category, source_type, industry, impact_factor, duration_sec, expires_at)
            VALUES (:t, :c, :cat, \'REAL_MAPPING\', :ind, :factor, :dur, CURRENT_TIMESTAMP + make_interval(secs => :dur_int))
        ');
        $stmtIns->execute([
            't' => $item['title'],
            'c' => $item['content'],
            'cat' => $item['category'],
            'ind' => $item['industry'],
            'factor' => $item['impact_factor'],
            'dur' => $item['duration'],
            'dur_int' => (int)$item['duration']
        ]);
    }
}

// 路由处理 (仅直接请求本文件时执行)

// ==============================================================================
// HTTP 入口: 事件流 (旧网址 /api/events.php → api.php 路由至此)
// ==============================================================================
function eventsDispatch(): void {
$action = $_GET['action'] ?? 'list';
$db = DB::getConnection();

switch ($action) {
    case 'list':
        $limit = max(5, min(50, (int)($_GET['limit'] ?? 20)));
        jsonResponse(['events' => eventsListPayload($db, $limit)]);
        break;

    case 'create':
        // 管理员发布突发新闻/宏观事件
        $admin = requireAdmin();
        $input = getJsonInput();

        $title = trim($input['title'] ?? '');
        $content = trim($input['content'] ?? '');
        $category = trim($input['category'] ?? 'POLICY_NEWS');
        $stockCode = trim($input['stock_code'] ?? '') ?: null;
        $industry = trim($input['industry'] ?? '') ?: null;
        $impactFactor = (float)($input['impact_factor'] ?? 0.0);
        $durationSec = max(30, min(1800, (int)($input['duration_sec'] ?? 300)));

        if (empty($title) || empty($content)) {
            errorResponse('请输入事件标题和详情正文');
        }

        $stmtIns = $db->prepare('
            INSERT INTO market_events (title, content, category, source_type, stock_code, industry, impact_factor, duration_sec, expires_at)
            VALUES (:t, :c, :cat, \'ADMIN\', :code, :ind, :factor, :dur, CURRENT_TIMESTAMP + make_interval(secs => :dur_int))
            RETURNING id
        ');
        $stmtIns->execute([
            't' => $title,
            'c' => $content,
            'cat' => $category,
            'code' => $stockCode,
            'ind' => $industry,
            'factor' => $impactFactor,
            'dur' => $durationSec,
            'dur_int' => $durationSec
        ]);
        $evId = $stmtIns->fetchColumn();

        // 记录管理操作审计
        $stmtLog = $db->prepare('
            INSERT INTO admin_logs (admin_id, action, target_type, target_id, details_json, ip_address)
            VALUES (:aid, \'CREATE_MARKET_EVENT\', \'EVENT\', :tid, :details, :ip)
        ');
        $stmtLog->execute([
            'aid' => $admin['id'],
            'tid' => (string)$evId,
            'details' => json_encode(['title' => $title, 'factor' => $impactFactor, 'duration' => $durationSec], JSON_UNESCAPED_UNICODE),
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
        ]);

        jsonResponse(['event_id' => (int)$evId], '市场事件已发布并生效');
        break;

    case 'close':
        // 管理员提前关闭事件
        $admin = requireAdmin();
        $input = getJsonInput();
        $eventId = (int)($input['event_id'] ?? 0);

        if ($eventId <= 0) {
            errorResponse('请提供合法的事件 ID');
        }

        $stmtUp = $db->prepare('UPDATE market_events SET is_active = FALSE WHERE id = :id');
        $stmtUp->execute(['id' => $eventId]);

        // 记录审计
        $stmtLog = $db->prepare('
            INSERT INTO admin_logs (admin_id, action, target_type, target_id, details_json, ip_address)
            VALUES (:aid, \'CLOSE_MARKET_EVENT\', \'EVENT\', :tid, :details, :ip)
        ');
        $stmtLog->execute([
            'aid' => $admin['id'],
            'tid' => (string)$eventId,
            'details' => json_encode(['action' => 'close_event'], JSON_UNESCAPED_UNICODE),
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
        ]);

        jsonResponse(null, '事件已成功关闭');
        break;

    case 'broadcast':
        // 登录用户全服跑马灯广播 (供 MCP 操盘手等使用，零市场冲击)
        // 与管理员 create 的区别：无需 admin 权限，但服务端限频且不改变行情因子
        $user = requireAuth();
        $input = getJsonInput();

        $title = trim($input['title'] ?? '');
        $content = trim($input['content'] ?? '');
        $durationSec = max(30, min(1800, (int)($input['duration_sec'] ?? 180)));

        if ($title === '' || $content === '') {
            errorResponse('请输入公告标题与正文');
        }
        if (mb_strlen($title) > 60 || mb_strlen($content) > 200) {
            errorResponse('公告标题最长 60 字，正文最长 200 字');
        }

        DB::beginTransaction();
        try {
            // 服务端限频：同一用户 60 秒内仅允许发布 1 条广播
            $stmtRate = $db->prepare('
                SELECT id FROM bot_broadcasts
                WHERE user_id = :uid AND created_at >= CURRENT_TIMESTAMP - INTERVAL \'60 seconds\'
                FOR UPDATE
            ');
            $stmtRate->execute(['uid' => $user['id']]);
            if ($stmtRate->fetch()) {
                DB::rollBack();
                errorResponse('广播发送太频繁，请稍后再试 (每分钟限 1 条)', 429);
            }

            $stmtRateIns = $db->prepare('INSERT INTO bot_broadcasts (user_id, title) VALUES (:uid, :t)');
            $stmtRateIns->execute(['uid' => $user['id'], 't' => $title]);
            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            error_log('Broadcast throttle error: ' . $e->getMessage());
            errorResponse('广播发布失败', 500);
        }

        // 以跑马灯事件呈现：影响因子固定为 0，纯公告不扰动行情
        $stmtEv = $db->prepare('
            INSERT INTO market_events (title, content, category, source_type, impact_factor, duration_sec, is_active, expires_at)
            VALUES (:t, :c, \'INDUSTRY_RUMOR\', \'BOT_BROADCAST\', 0.00, :dur, TRUE, CURRENT_TIMESTAMP + make_interval(secs => :dur_int))
        ');
        $stmtEv->execute(['t' => $title, 'c' => $content, 'dur' => $durationSec, 'dur_int' => $durationSec]);

        jsonResponse(['title' => $title], '广播已发布到全服跑马灯');
        break;

    default:
        errorResponse('未知的事件请求', 404);
        break;
}
}


// ==============================================================================
// 市场 tick 引擎 (由 worker.php 常驻推进; 或行情接口顺带推进)
// ==============================================================================


/**
 * 推进市场单个 Tick (服务端统一驱动)
 */
/**
 * 2.1 破产救助自动扣还
 * 可用余额 ≥ BAILOUT_REPAY_TRIGGER 的欠款用户, 自动扣款至保留 BAILOUT_REPAY_FLOOR 生活底线, 欠款归零即止。
 * 扣款转入系统做市账户 (玩家→系统内部转移, 不改变全服现金守恒总量), 并记 BAILOUT_REPAY 流水备查。
 */
function processBailoutRepayments(PDO $db): void {
    $stmt = $db->prepare('
        SELECT id, balance, locked_margin, bailout_debt
        FROM users
        WHERE bailout_debt > 0 AND balance >= :trig
        FOR UPDATE
    ');
    $stmt->execute(['trig' => BAILOUT_REPAY_TRIGGER]);
    $rows = $stmt->fetchAll();
    if (!$rows) {
        return;
    }
    $upU = $db->prepare('UPDATE users SET balance = :b, bailout_debt = bailout_debt - :r, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
    $upSys = $db->prepare('UPDATE market_account SET cash = cash + :r, updated_at = CURRENT_TIMESTAMP WHERE id = 1');
    $insL = $db->prepare('
        INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, description)
        VALUES (:uid, \'BAILOUT_REPAY\', :amt, :bal, :lm, \'SYSTEM\', :desc)
    ');
    foreach ($rows as $r) {
        $debt = (float)$r['bailout_debt'];
        $bal = (float)$r['balance'];
        $repay = round(min($debt, $bal - BAILOUT_REPAY_FLOOR), 4);
        if ($repay <= 0) {
            continue;
        }
        $newBal = round($bal - $repay, 4);
        $upU->execute(['b' => $newBal, 'r' => $repay, 'id' => $r['id']]);
        $upSys->execute(['r' => $repay]);
        $insL->execute([
            'uid'  => (int)$r['id'],
            'amt'  => -$repay,
            'bal'  => $newBal,
            'lm'   => (float)$r['locked_margin'],
            'desc' => sprintf('破产救助自动扣还: 扣还 ¥%s (可用余额达到 ¥%s 触发, 保留生活底线 ¥%s)',
                number_format($repay, 2), number_format(BAILOUT_REPAY_TRIGGER, 0), number_format(BAILOUT_REPAY_FLOOR, 0)),
        ]);
    }
}

function advanceMarketTick(PDO $db, bool $force = false): array {
    // 锁定市场状态
    $stmtState = $db->prepare('SELECT * FROM market_state WHERE id = 1 FOR UPDATE');
    $stmtState->execute();
    $state = $stmtState->fetch();

    if (!$state) {
        return ['updated' => false, 'reason' => 'market_state_missing'];
    }

    if (filter_var($state['is_paused'], FILTER_VALIDATE_BOOLEAN)) {
        return ['updated' => false, 'reason' => 'paused', 'tick_count' => (int)$state['tick_count']];
    }

    $lastTick = strtotime($state['last_tick_time']);
    $now = time();
    $interval = 2.5; // 每 2.5 秒允许推进一个 Tick

    if (!$force && ($now - $lastTick) < $interval) {
        return ['updated' => false, 'reason' => 'throttled', 'tick_count' => (int)$state['tick_count']];
    }

    // 1. 获取所有有效市场事件的影响因子
    $stmtEvents = $db->query('
        SELECT stock_code, industry, impact_factor 
        FROM market_events 
        WHERE is_active = TRUE AND expires_at > CURRENT_TIMESTAMP
    ');
    $activeEvents = $stmtEvents->fetchAll();
    $eventDrift = [];
    $industryDrift = [];
    foreach ($activeEvents as $ev) {
        if (!empty($ev['stock_code'])) {
            $eventDrift[$ev['stock_code']] = ($eventDrift[$ev['stock_code']] ?? 0) + (float)$ev['impact_factor'];
        }
        if (!empty($ev['industry'])) {
            $industryDrift[$ev['industry']] = ($industryDrift[$ev['industry']] ?? 0) + (float)$ev['impact_factor'];
        }
    }

    // 单写者锁: tick 为全市场操作, 先取全局锁 (与单标的交易串行化, 杜绝锁顺序死锁)
    TxLock::global($db);

    // 2. 遍历更新股票行情 (2.0: 窗口内价格只由真实成交推动; 回归在拉取点一次完成)
    $stmtStocks = $db->query('SELECT * FROM stocks FOR UPDATE');
    $stocks = $stmtStocks->fetchAll();

    $minuteBucket = date('Y-m-d H:i:00');
    $ashareOpen = feedIsAshareOpen($now);

    // A 股休市冻结: 批量同步 is_frozen (下单/做空/挂单环节据此拦截; 汇率标的 24h 可交易)
    $prevFrozen = (bool)$db->query("SELECT COALESCE(bool_or(is_frozen), FALSE) FROM stocks WHERE code ~ '^[0-9]{6}$'")->fetchColumn();
    $db->prepare("UPDATE stocks SET is_frozen = :f, updated_at = CURRENT_TIMESTAMP WHERE code ~ '^[0-9]{6}$' AND is_frozen <> :f")
       ->execute(['f' => $ashareOpen ? 'false' : 'true']);

    $stmtUpStock = $db->prepare('
        UPDATE stocks SET 
            status = :status,
            circuit_breaker_until = :cb_until,
            updated_at = CURRENT_TIMESTAMP
        WHERE code = :code
    ');

    // 2.1.1 性能: 分钟 K 线由「逐股 N 条 UPSERT」合并为单条批量 SQL;
    // 且仅在 close/high/low 确实变化时才 UPDATE (静默 tick 不产生写放大 / WAL / 死元组)。
    // 与旧逻辑完全等价: open 保留分钟内首值, high/low 累积, close 取最新价;
    // 熔断股(本 tick 仍为 CIRCUIT_BREAKER)与休市 A 股不记 K 线。
    $ashareOpenSql = $ashareOpen ? 'TRUE' : "(code !~ '^[0-9]{6}$')";
    $stmtCandle = $db->prepare("
        INSERT INTO candles (stock_code, period, candle_time, open, high, low, close, volume, amount)
        SELECT code, '1m', :time, current_price, current_price, current_price, current_price, 0, 0
        FROM stocks
        WHERE status <> 'CIRCUIT_BREAKER'
          AND ({$ashareOpenSql})
        ON CONFLICT (stock_code, period, candle_time) DO UPDATE SET
            open = candles.open,
            high = GREATEST(candles.high, EXCLUDED.high),
            low = LEAST(candles.low, EXCLUDED.low),
            close = EXCLUDED.close
        WHERE candles.close IS DISTINCT FROM EXCLUDED.close
           OR candles.high < EXCLUDED.high
           OR candles.low > EXCLUDED.low
    ");
    $stmtCandle->execute(['time' => $minuteBucket]);

    // 熔断到期恢复 (原逐股循环状态恢复保持; 本 tick 不记 K 线, 下 tick 起正常)
    foreach ($stocks as $stock) {
        if ($stock['status'] === 'CIRCUIT_BREAKER') {
            $cbUntil = $stock['circuit_breaker_until'];
            if ($cbUntil && strtotime($cbUntil) <= $now) {
                $stmtUpStock->execute(['status' => 'TRADING', 'cb_until' => null, 'code' => $stock['code']]);
            }
        }
    }

    // A 股开盘瞬间: 为全部 A 股挂出双边阶梯 (仅此一次)
    if ($ashareOpen && $prevFrozen) {
        foreach ($stocks as $stock) {
            if (preg_match('/^\d{6}$/', $stock['code'])) {
                engineRefreshSystemQuotes($db, $stock['code']);
            }
        }
    }

    // 窗口内逐档外推: 被吃光的档不复活, 只在被吃一侧最外侧追加 (卖侧更高/买侧更低),
    // 基点 = 最近一次联系现实的重摆基点 (mm_base_price); 未被吃的一侧纹丝不动
    engineExtendSystemLadder($db);

    // 3. 更新市场状态全局计数
    $newTick = (int)$state['tick_count'] + 1;
    $stmtUpState = $db->prepare('UPDATE market_state SET tick_count = :cnt, last_tick_time = CURRENT_TIMESTAMP WHERE id = 1');
    $stmtUpState->execute(['cnt' => $newTick]);

    // 4. 触发空头持仓维持保证金巡检与自动强平
    executeLiquidationCheck($db);

    // 5. 触发玩家交易异动事件检测
    evaluateMarketEvents($db);

    // 6. 触发自动交易策略引擎
    evaluateAutoStrategies($db);

    // 6.5 破产救助自动扣还 (可用余额达到触发线 → 扣至生活底线归还系统账户)
    processBailoutRepayments($db);

    // 7. 低频清理 (每 ~100 tick ≈ 5 分钟一次): orders 冗余 + candles 保留 2 天, 防表膨胀
    if ($newTick % 100 === 0) {
        engineCleanupTables($db);
    }

    // 8. 周期体检 (每 ~30 tick): 现金/股票守恒 + 行级不变量; 异常则记录并自动冻结市场
    if (HEALTH_AUDIT_EVERY_TICKS > 0 && $newTick % HEALTH_AUDIT_EVERY_TICKS === 0) {
        healthTickAudit($db);
    }

    return ['updated' => true, 'tick_count' => $newTick];
}



// ==============================================================================
// 2.1.1 行情接口共用计算函数 (quotes/poll 复用, 保持旧接口输出结构不变)
// ==============================================================================
function marketQuotesPayload(PDO $db): array {
    // 防饿死 Tick 快速旁路: worker 正常时 last_tick_time 每 3 秒刷新,
    // 无锁读取时间差即可跳过事务, 避免每个行情轮询请求都去抢 market_state 行锁;
    // 仅当 worker 落后 (≥2.5s) 且市场未暂停时才走原 advanceMarketTick (内部仍有锁与节流保护)。
    $stateProbe = $db->query('SELECT is_paused, EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - last_tick_time)) AS tick_age FROM market_state WHERE id = 1')->fetch();
    $needTick = !$stateProbe
        || $stateProbe['tick_age'] === null
        || (!filter_var($stateProbe['is_paused'], FILTER_VALIDATE_BOOLEAN) && (float)$stateProbe['tick_age'] >= 2.5);
    if ($needTick) {
        DB::beginTransaction();
        try {
            advanceMarketTick($db, false);
            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            error_log('Auto tick error: ' . $e->getMessage());
        }
    }

    // 全服玩家人数与资本扩容乘数 (合并为单条聚合查询)
    $agg = $db->query("
        SELECT
            COUNT(*) FILTER (WHERE role = 'user') AS player_count,
            COALESCE(SUM(balance + locked_margin) FILTER (WHERE role <> 'system'), 0) AS total_capital
        FROM users
    ")->fetch();
    $playerCount = max(1, (int)($agg['player_count'] ?? 0));
    $totalCapital = (float)($agg['total_capital'] ?? 0);
    $capitalMultiplier = max(1.0, round(1.0 + ($totalCapital - 2000000.0) / 10000000.0, 2));

    $stmt = $db->query('
        SELECT 
            code, name, industry, current_price, prev_close, open_price, high_price, low_price, 
            volume, amount, status, unlock_required_users, total_shares, max_short_shares, is_frozen,
            (code ~ \'^[0-9]{6}$\') AS is_ashare,
            ROUND((current_price - prev_close), 2) AS change_val,
            ROUND(((current_price - prev_close) / prev_close * 100.0), 2) AS change_percent,
            ROUND((prev_close * (1 + ' . PRICE_LIMIT_RATE . ')), 2) AS limit_up,
            ROUND((prev_close * (1 - ' . PRICE_LIMIT_RATE . ')), 2) AS limit_down
        FROM stocks
        ORDER BY 
            CASE WHEN code = \'999999\' THEN 0 ELSE 1 END,
            amount DESC, code ASC
    ');
    $quotes = $stmt->fetchAll();

    $formatted = array_map(function($item) use ($playerCount, $capitalMultiplier) {
        $isUnlocked = ((int)($item['unlock_required_users'] ?? 1) <= $playerCount);
        $isFrozen = (bool)$item['is_frozen'];
        return [
            'code' => $item['code'],
            'name' => $item['name'],
            'industry' => $item['industry'],
            'current_price' => (float)$item['current_price'],
            'prev_close' => (float)$item['prev_close'],
            'open_price' => (float)$item['open_price'],
            'high_price' => (float)$item['high_price'],
            'low_price' => (float)$item['low_price'],
            'volume' => (int)$item['volume'],
            'amount' => (float)$item['amount'],
            'status' => $item['status'],
            'change' => (float)$item['change_val'],
            'change_percent' => (float)$item['change_percent'],
            'limit_up' => (float)$item['limit_up'],
            'limit_down' => (float)$item['limit_down'],
            'unlock_required_users' => (int)($item['unlock_required_users'] ?? 1),
            'is_unlocked' => $isUnlocked,
            'is_ashare' => (bool)$item['is_ashare'],
            'is_frozen' => $isFrozen,
            'tradable' => ($isUnlocked && !$isFrozen && $item['status'] === 'TRADING'),
            'effective_total_shares' => (int)(($item['total_shares'] ?? 200000) * $capitalMultiplier),
            'effective_max_short' => (int)(($item['max_short_shares'] ?? 60000) * $capitalMultiplier),
        ];
    }, $quotes);

    usort($formatted, function($a, $b) {
        if ($a['tradable'] !== $b['tradable']) {
            return $a['tradable'] ? -1 : 1;
        }
        $ax = ($a['code'] === '999999') ? 0 : 1;
        $bx = ($b['code'] === '999999') ? 0 : 1;
        if ($ax !== $bx) {
            return $ax - $bx;
        }
        return $b['amount'] <=> $a['amount'];
    });

    return [
        'quotes' => $formatted,
        'count' => count($formatted),
        'player_count' => $playerCount,
        'capital_multiplier' => $capitalMultiplier,
        'total_market_capital' => $totalCapital
    ];
}

function marketStockDetailPayload(PDO $db, string $code): array {
    $stmt = $db->prepare('
        SELECT 
            code, name, industry, current_price, prev_close, open_price, high_price, low_price, 
            volume, amount, liquidity_depth, total_shares, max_short_shares, unlock_required_users, status, circuit_breaker_until,
            ROUND((current_price - prev_close), 2) AS change_val,
            ROUND(((current_price - prev_close) / prev_close * 100.0), 2) AS change_percent,
            ROUND((prev_close * (1 + ' . PRICE_LIMIT_RATE . ')), 2) AS limit_up,
            ROUND((prev_close * (1 - ' . PRICE_LIMIT_RATE . ')), 2) AS limit_down
        FROM stocks
        WHERE code = :code
    ');
    $stmt->execute(['code' => $code]);
    $stock = $stmt->fetch();

    if (!$stock) {
        errorResponse('未找到指定的股票: ' . htmlspecialchars($code), 404);
    }

    $cur = (float)$stock['current_price'];
    $prev = (float)$stock['prev_close'];
    $lUp = (float)$stock['limit_up'];
    $lDown = (float)$stock['limit_down'];

    // 真实五档买卖盘 (来自订单簿 orders 表, 2.0 撮合引擎产物)
    $stmtBook = $db->prepare("
        SELECT direction, price, SUM(remaining_quantity) AS vol
        FROM orders
        WHERE stock_code = :c AND status IN ('PENDING','PARTIALLY_FILLED') AND remaining_quantity > 0
        GROUP BY direction, price
        ORDER BY price
    ");
    $stmtBook->execute(['c' => $code]);
    $bookRows = $stmtBook->fetchAll();

    $bids = [];
    $asks = [];
    foreach ($bookRows as $row) {
        if ($row['direction'] === 'BUY') {
            $bids[] = ['price' => (float)$row['price'], 'volume' => (int)$row['vol']];
        } else {
            $asks[] = ['price' => (float)$row['price'], 'volume' => (int)$row['vol']];
        }
    }
    usort($bids, fn($a, $b) => $b['price'] <=> $a['price']);
    usort($asks, fn($a, $b) => $a['price'] <=> $b['price']);
    $bids = array_slice($bids, 0, 5);
    $asks = array_slice($asks, 0, 5);
    foreach ($bids as $i => &$b) { $b['level'] = '买' . ($i + 1); }
    unset($b);
    foreach ($asks as $i => &$a) { $a['level'] = '卖' . ($i + 1); }
    unset($a);

    $stmtEv = $db->prepare('
        SELECT id, title, content, category, impact_factor, created_at, expires_at 
        FROM market_events 
        WHERE is_active = TRUE AND expires_at > CURRENT_TIMESTAMP 
          AND (stock_code = :c OR industry = :ind)
        ORDER BY created_at DESC LIMIT 5
    ');
    $stmtEv->execute(['c' => $code, 'ind' => $stock['industry']]);
    $events = $stmtEv->fetchAll();

    // 持仓统计 (参数化查询，避免拼接)
    $stmtHeld = $db->prepare("SELECT COALESCE(SUM(quantity), 0) FROM positions WHERE stock_code = :c AND position_type = 'LONG'");
    $stmtHeld->execute(['c' => $code]);
    $heldShares = (int)$stmtHeld->fetchColumn();

    $stmtBorrowed = $db->prepare("SELECT COALESCE(SUM(quantity), 0) FROM positions WHERE stock_code = :c AND position_type = 'SHORT'");
    $stmtBorrowed->execute(['c' => $code]);
    $borrowedShortShares = (int)$stmtBorrowed->fetchColumn();

    // 2.1.1: 原实现同一请求内重复 COUNT 了两次, 这里只查一次复用
    $playerCount = max(1, (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'user'")->fetchColumn());
    $isUnlocked = ((int)($stock['unlock_required_users'] ?? 1) <= $playerCount);

    return [
        'code' => $stock['code'],
        'name' => $stock['name'],
        'industry' => $stock['industry'],
        'current_price' => $cur,
        'prev_close' => $prev,
        'open_price' => (float)$stock['open_price'],
        'high_price' => (float)$stock['high_price'],
        'low_price' => (float)$stock['low_price'],
        'volume' => (int)$stock['volume'],
        'amount' => (float)$stock['amount'],
        'status' => $stock['status'],
        'change' => (float)$stock['change_val'],
        'change_percent' => (float)$stock['change_percent'],
        'limit_up' => $lUp,
        'limit_down' => $lDown,
        'order_book' => [
            'bids' => $bids,
            'asks' => array_reverse($asks) // 卖五到卖一呈现
        ],
        'active_events' => $events,
        'total_shares' => (int)($stock['total_shares'] ?? 200000),
        'max_short_shares' => (int)($stock['max_short_shares'] ?? 60000),
        'unlock_required_users' => (int)($stock['unlock_required_users'] ?? 1),
        'is_unlocked' => $isUnlocked,
        'is_ashare' => (bool)preg_match('/^\d{6}$/', $stock['code']),
        'is_frozen' => !empty($stock['is_frozen']),
        'tradable' => ($isUnlocked && empty($stock['is_frozen']) && $stock['status'] === 'TRADING'),
        'held_shares' => $heldShares,
        'borrowed_short_shares' => $borrowedShortShares
    ];
}

function marketCandlesPayload(PDO $db, string $code, string $period, int $limit): array {
    $stmt = $db->prepare('
        SELECT 
            TO_CHAR(candle_time, \'YYYY-MM-DD HH24:MI\') AS time_str,
            open, high, low, close, volume, amount
        FROM candles
        WHERE stock_code = :code AND period = :p
        ORDER BY candle_time DESC
        LIMIT :limit
    ');
    $stmt->bindValue(':code', $code);
    $stmt->bindValue(':p', $period);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = array_reverse($stmt->fetchAll());

    $candles = array_map(function($r) {
        return [
            'time' => $r['time_str'],
            'open' => (float)$r['open'],
            'high' => (float)$r['high'],
            'low' => (float)$r['low'],
            'close' => (float)$r['close'],
            'volume' => (int)$r['volume'],
            'amount' => (float)$r['amount']
        ];
    }, $rows);

    return [
        'stock_code' => $code,
        'period' => $period,
        'candles' => $candles
    ];
}

function eventsListPayload(PDO $db, int $limit): array {
    $limit = max(5, min(50, $limit));
    $stmt = $db->prepare('
        SELECT 
            id, title, content, category, source_type, stock_code, industry, impact_factor, 
            duration_sec, is_active,
            (expires_at > CURRENT_TIMESTAMP AND is_active = TRUE) AS is_currently_active,
            TO_CHAR(created_at, \'YYYY-MM-DD HH24:MI:SS\') AS created_time,
            TO_CHAR(expires_at, \'YYYY-MM-DD HH24:MI:SS\') AS expires_time
        FROM market_events
        ORDER BY created_at DESC
        LIMIT :limit
    ');
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $events = $stmt->fetchAll();

    return array_map(function($ev) {
        return [
            'id' => (int)$ev['id'],
            'title' => $ev['title'],
            'content' => $ev['content'],
            'category' => $ev['category'],
            'source_type' => $ev['source_type'],
            'stock_code' => $ev['stock_code'],
            'industry' => $ev['industry'],
            'impact_factor' => (float)$ev['impact_factor'],
            'duration_sec' => (int)$ev['duration_sec'],
            'is_active' => filter_var($ev['is_currently_active'], FILTER_VALIDATE_BOOLEAN),
            'created_at' => $ev['created_time'],
            'expires_at' => $ev['expires_time']
        ];
    }, $events);
}

// ==============================================================================
// HTTP 入口: 行情/详情/K线 (旧网址 /api/market.php → api.php 路由至此)
// ==============================================================================
function marketDispatch(): void {
$action = $_GET['action'] ?? 'quotes';
$db = DB::getConnection();

switch ($action) {
    case 'poll':
        // 2.1.1 合并轮询: 一次请求返回行情 + 事件 + (可选)选中标的详情/K线, 减少客户端轮询请求数
        $payload = marketQuotesPayload($db);
        $payload['events'] = eventsListPayload($db, 5);
        $code = trim((string)($_GET['code'] ?? ''));
        if ($code !== '') {
            $payload['stock'] = marketStockDetailPayload($db, $code);
            $payload['candles'] = marketCandlesPayload($db, $code, '1m', 60)['candles'];
        }
        jsonResponse($payload);
        break;

    case 'quotes':
        jsonResponse(marketQuotesPayload($db));
        break;

    case 'detail':
        $code = trim($_GET['code'] ?? '');
        if (empty($code)) {
            errorResponse('请提供股票代码');
        }
        jsonResponse(['stock' => marketStockDetailPayload($db, $code)]);
        break;

    case 'sentiment':
        // 全服筹码锁仓与融券多空情绪接口
        $code = trim($_GET['code'] ?? '');
        if (!empty($code)) {
            $stmt = $db->prepare('SELECT code, name, current_price, total_shares, max_short_shares FROM stocks WHERE code = :code');
            $stmt->execute(['code' => $code]);
            $s = $stmt->fetch();
            if (!$s) {
                errorResponse('股票不存在', 404);
            }
            $stocksList = [$s];
        } else {
            $stmt = $db->query('SELECT code, name, current_price, total_shares, max_short_shares FROM stocks ORDER BY amount DESC LIMIT 30');
            $stocksList = $stmt->fetchAll();
        }

        $sentimentData = [];
        foreach ($stocksList as $s) {
            $sc = $s['code'];
            $tot = (int)($s['total_shares'] ?? 200000);
            $maxS = (int)($s['max_short_shares'] ?? 60000);

            $stmtL = $db->prepare("SELECT COALESCE(SUM(quantity), 0) FROM positions WHERE stock_code = :c AND position_type = 'LONG'");
            $stmtL->execute(['c' => $sc]);
            $held = (int)$stmtL->fetchColumn();

            $stmtSh = $db->prepare("SELECT COALESCE(SUM(quantity), 0) FROM positions WHERE stock_code = :c AND position_type = 'SHORT'");
            $stmtSh->execute(['c' => $sc]);
            $borrowed = (int)$stmtSh->fetchColumn();

            $avail = max(0, $tot - $held);
            $availSh = max(0, $maxS - $borrowed);
            $lockup = round(($held / max(1, $tot)) * 100.0, 2);
            $shortUtil = round(($borrowed / max(1, $maxS)) * 100.0, 2);

            $riskLevel = 'NORMAL';
            if ($shortUtil > 70 && $lockup > 60) {
                $riskLevel = 'EXTREME_SQUEEZE'; // 极高逼空爆仓风险
            } elseif ($shortUtil > 50 || $lockup > 50) {
                $riskLevel = 'HIGH_SQUEEZE';
            }

            $sentimentData[] = [
                'code' => $sc,
                'name' => $s['name'],
                'current_price' => (float)$s['current_price'],
                'total_shares' => $tot,
                'held_shares' => $held,
                'available_shares' => $avail,
                'lockup_ratio' => $lockup,
                'max_short_shares' => $maxS,
                'borrowed_short_shares' => $borrowed,
                'available_short_shares' => $availSh,
                'short_utilization' => $shortUtil,
                'is_short_exhausted' => ($availSh <= 0),
                'is_fully_locked' => ($avail <= 0),
                'squeeze_risk' => $riskLevel
            ];
        }

        jsonResponse([
            'sentiment' => empty($code) ? $sentimentData : ($sentimentData[0] ?? null)
        ]);
        break;

    case 'candles':
        $code = trim($_GET['code'] ?? '');
        $period = trim($_GET['period'] ?? '1m');
        $limit = max(10, min(300, (int)($_GET['limit'] ?? 60)));
        if (empty($code)) {
            errorResponse('请提供股票代码');
        }
        jsonResponse(marketCandlesPayload($db, $code, $period, $limit));
        break;

    case 'trades':
        $code = trim($_GET['code'] ?? '');
        $limit = max(5, min(100, (int)($_GET['limit'] ?? 30)));

        if (!empty($code)) {
            $stmt = $db->prepare('
                SELECT t.id, t.stock_code, s.name AS stock_name, t.direction, t.price, t.quantity, t.amount, 
                       TO_CHAR(t.created_at, \'HH24:MI:SS\') AS trade_time,
                       u.username
                FROM trades t
                JOIN stocks s ON t.stock_code = s.code
                JOIN users u ON t.user_id = u.id
                WHERE t.stock_code = :code
                ORDER BY t.created_at DESC LIMIT :limit
            ');
            $stmt->bindValue(':code', $code);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $db->prepare('
                SELECT t.id, t.stock_code, s.name AS stock_name, t.direction, t.price, t.quantity, t.amount, 
                       TO_CHAR(t.created_at, \'HH24:MI:SS\') AS trade_time,
                       u.username
                FROM trades t
                JOIN stocks s ON t.stock_code = s.code
                JOIN users u ON t.user_id = u.id
                ORDER BY t.created_at DESC LIMIT :limit
            ');
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
        }
        $trades = $stmt->fetchAll();

        $formatted = array_map(function($t) {
            // 匿名化玩家名字，例如 "炒股老王" -> "炒**王"
            $un = $t['username'];
            $len = mb_strlen($un);
            $maskedUser = $len > 2 ? mb_substr($un, 0, 1) . '**' . mb_substr($un, -1) : $un;

            return [
                'id' => (int)$t['id'],
                'stock_code' => $t['stock_code'],
                'stock_name' => $t['stock_name'],
                'direction' => $t['direction'],
                'price' => (float)$t['price'],
                'quantity' => (int)$t['quantity'],
                'amount' => (float)$t['amount'],
                'time' => $t['trade_time'],
                'user' => $maskedUser
            ];
        }, $trades);

        jsonResponse(['trades' => $formatted]);
        break;

    case 'overview':
        $stmtState = $db->query('SELECT current_day, tick_count, is_paused, trading_phase, last_tick_time FROM market_state WHERE id = 1');
        $mState = $stmtState->fetch();

        $stmtStat = $db->query('
            SELECT 
                COUNT(*) FILTER (WHERE current_price > prev_close) AS up_count,
                COUNT(*) FILTER (WHERE current_price < prev_close) AS down_count,
                COUNT(*) FILTER (WHERE current_price = prev_close) AS flat_count,
                COALESCE(SUM(amount), 0) AS total_amount,
                COALESCE(SUM(volume), 0) AS total_volume
            FROM stocks
        ');
        $stat = $stmtStat->fetch();

        jsonResponse([
            'market_state' => [
                'day' => (int)$mState['current_day'],
                'tick_count' => (int)$mState['tick_count'],
                'is_paused' => filter_var($mState['is_paused'], FILTER_VALIDATE_BOOLEAN),
                'trading_phase' => $mState['trading_phase'],
                'last_tick_time' => $mState['last_tick_time']
            ],
            'statistics' => [
                'up_count' => (int)$stat['up_count'],
                'down_count' => (int)$stat['down_count'],
                'flat_count' => (int)$stat['flat_count'],
                'total_amount' => (float)$stat['total_amount'],
                'total_volume' => (int)$stat['total_volume']
            ]
        ]);
        break;

    case 'tick':
        // 安全: 强制推进市场属管理操作 (force=true 会绕过节流), 仅管理员可调用
        $admin = requireAdmin();
        DB::beginTransaction();
        try {
            $res = advanceMarketTick($db, true);
            DB::commit();

            // 审计
            $stmtLog = $db->prepare('INSERT INTO admin_logs (admin_id, action, target_type, target_id, details_json) VALUES (:a, \'FORCE_TICK\', \'MARKET\', \'1\', :d)');
            $stmtLog->execute(['a' => $admin['id'], 'd' => json_encode(['tick_count' => $res['tick_count'] ?? 0])]);

            jsonResponse($res, 'Tick executed successfully');
        } catch (Exception $e) {
            DB::rollBack();
            error_log('Tick failed: ' . $e->getMessage());
            errorResponse('市场 Tick 推进失败，请稍后重试', 500);
        }
        break;

    default:
        errorResponse('未知的行情请求', 404);
        break;
}
}
