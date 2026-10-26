<?php
/**
 * 赛博多人股市 2.0.0 - 独立市场后台常驻守护进程 (CLI Daemon)
 *
 * 职责:
 *  1. 每 3 秒推进一个 Tick (撮合驱动价格、挂系统双边盘、巡检做空强平与全服事件)
 *  2. 每 10 分钟抓取一次真实锚价 (A 股实时价 / 汇率), 供定价引擎向锚收敛
 */

if (php_sapi_name() !== 'cli') {
    die("此脚本仅限 CLI 命令行或守护进程运行\n");
}

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/market.php';

echo "[" . date('Y-m-d H:i:s') . "] 赛博股市后台常驻引擎已启动 (2.0 撮合 + 真实锚)...\n";

$interval = max(1, (int)MARKET_TICK_SEC);   // 默认每 3 秒推进一个 Tick
$lastFeed = 0;                              // 上次抓取锚价的时间戳 (0 = 启动即拉一次)

while (true) {
    try {
        $db = DB::getConnection();          // 每轮取连接: 数据库重启后可自动重建
        DB::beginTransaction();
        $res = advanceMarketTick($db, true);
        DB::commit();

        if (!empty($res['updated'])) {
            echo "[" . date('Y-m-d H:i:s') . "] Tick #" . ($res['tick_count'] ?? 0) . " 成功推进\n";
        }
    } catch (Exception $e) {
        DB::rollBack();
        DB::reset();                        // 丢弃可能失效的连接, 下一轮重连
        echo "[" . date('Y-m-d H:i:s') . "] 推进异常: " . $e->getMessage() . "\n";
    }

    // 每 FEED_INTERVAL_SEC 抓取一次真实锚价 (独立于 Tick, 抓取失败不影响行情推进)
    if (time() - $lastFeed >= FEED_INTERVAL_SEC) {
        $lastFeed = time();
        try {
            $db = DB::getConnection();
            $feed = refreshAnchors($db);
            echo "[" . date('Y-m-d H:i:s') . "] 锚价抓取: A股时段=" . ($feed['ashare_open'] ? '开市' : '休市')
               . " 更新={$feed['updated']} 失败={$feed['failed']}\n";
        } catch (Exception $e) {
            DB::reset();
            echo "[" . date('Y-m-d H:i:s') . "] 锚价抓取异常: " . $e->getMessage() . "\n";
        }
    }

    sleep($interval);
}
