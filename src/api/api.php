<?php
/**
 * 赛博多人股市 2.0 - 统一入口路由
 *
 * 兼容旧网址: /api/trade.php、/api/short.php、/api/auth.php、/api/portfolio.php、
 * /api/auto.php、/api/market.php、/api/events.php、/api/feed.php、/api/admin.php
 * 经 .htaccess (生产 Apache) 或 dev/router.php (预览 php -S) 改写至本文件,
 * 由域名映射分发到各模块的入口函数。
 */

require_once __DIR__ . '/core.php';

$__ep = strtolower(preg_replace('/[^a-zA-Z_]/', '', $_GET['__ep'] ?? ''));

$__routes = [
    'auth'      => ['account.php', 'authDispatch'],
    'portfolio' => ['account.php', 'portfolioDispatch'],
    'auto'      => ['account.php', 'autoDispatch'],
    'trade'     => ['trading.php', 'tradeDispatch'],
    'short'     => ['trading.php', 'shortDispatch'],
    'market'    => ['market.php', 'marketDispatch'],
    'events'    => ['market.php', 'eventsDispatch'],
    'feed'      => ['market.php', 'feedDispatch'],
    'admin'     => ['admin.php', 'adminDispatch'],
];

if (!isset($__routes[$__ep])) {
    errorResponse('接口不存在', 404);
}

require_once __DIR__ . '/' . $__routes[$__ep][0];
$__fn = $__routes[$__ep][1];
if (function_exists($__fn)) {
    $__fn();
} else {
    errorResponse('接口未就绪', 500);
}
errorResponse('接口异常终止', 500);
