<?php
/**
 * 预览环境 (php -S) 路由脚本: 仿真生产 Apache 对 /api/旧网址.php 的统一入口改写。
 * 用法: php -S 127.0.0.1:8099 -t src dev/router.php
 */
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
if (preg_match('#^/api/([a-zA-Z_]+)\.php$#', $uri, $m) && strtolower($m[1]) !== 'api') {
    $_GET['__ep'] = strtolower($m[1]);
    require __DIR__ . '/../src/api/api.php';
    return true;
}
return false;
