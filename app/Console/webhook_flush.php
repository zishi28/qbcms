<?php
/**
 * Webhook 投递队列 worker。
 *
 * 用法：
 * php app/Console/webhook_flush.php            处理一批（最多 20 条 / 15 秒）
 * php app/Console/webhook_flush.php --limit=5
 * php app/Console/webhook_flush.php --status   只看队列状态
 *
 * 为什么需要它：IIS/CGI 环境没有 fastcgi_finish_request，请求结束时投递会占着
 * 响应不放，订阅方慢就拖慢后台保存。这类环境把 webhook_shutdown_flush 关掉，
 * 用计划任务每分钟跑一次本脚本，投递就完全不占用户请求时间。
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$root = dirname(dirname(__DIR__));
define('QBCMS', true);
define('IN_QBCMS', true);
if (!file_exists($root . '/config.php')) {
    fwrite(STDERR, "QBCMS 尚未安装：缺少 config.php\n");
    exit(1);
}
require $root . '/config.php';
spl_autoload_register(function ($class) use ($root) {
    $class = ltrim(str_replace('\\', '/', $class), '/');
    $map = [
        'qbcms/Core/' => APP_PATH . '/Core/',
        'model/'      => $root . '/model/',
    ];
    foreach ($map as $prefix => $dir) {
        if (strpos($class, $prefix) === 0) {
            $file = $dir . substr($class, strlen($prefix)) . '.php';
            if (file_exists($file)) {
                require $file;
                return;
            }
        }
    }
});
require APP_PATH . '/Core/Helper.php';

use qbcms\Core\Api\Webhook;
use qbcms\Core\Database;

$limit = 20;
$stats = false;
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(1, min(200, (int)substr($arg, 8)));
    } elseif ($arg === '--status') {
        $stats = true;
    }
}

$db    = Database::getInstance();
$queue = $db->table('webhook_queue');

if ($stats) {
    foreach (['pending', 'done', 'skipped', 'failed'] as $status) {
        $count = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $queue . ' WHERE status = ?', [$status]);
        echo str_pad($status, 9), $count, "\n";
    }
    exit(0);
}

if (!Webhook::enabled()) {
    echo "webhook_enabled 为 0，未投递（先到 网站设置 → 内容事件通知 打开）\n";
    exit(0);
}

$start  = microtime(true);
$result = Webhook::flush($limit, 15.0);
$cost   = round(microtime(true) - $start, 2);
echo "本次 sent={$result['sent']} failed={$result['failed']} left={$result['left']}，耗时 {$cost}s\n";
