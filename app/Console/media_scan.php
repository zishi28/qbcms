<?php
/**
 * 媒体（附件）索引 worker。
 *
 * 用法：
 * php app/Console/media_scan.php           补登 uploads 下尚未登记的文件（单次最多 500 个）
 * php app/Console/media_scan.php --limit=2000
 * php app/Console/media_scan.php --stats   只看统计，不写入
 *
 * 何时用：历史文件是直接拷进 uploads/ 的、或换过服务器后想重建索引。
 * 日常上传会自动登记，无需手工跑。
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

$limit = 500;
$stats = false;
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(1, (int)substr($arg, 8));
    } elseif ($arg === '--stats') {
        $stats = true;
    }
}

use qbcms\Core\Media;

if ($stats) {
    $s = Media::stats();
    echo "合计 {$s['total']} 个文件，共 " . round($s['bytes'] / 1048576, 2) . " MB\n";
    foreach ($s['kinds'] as $kind => $item) {
        echo "  {$kind}: {$item['count']} 个，" . round($item['bytes'] / 1048576, 2) . " MB\n";
    }
    exit(0);
}

$start = microtime(true);
$added = Media::scan($limit);
$cost  = round(microtime(true) - $start, 2);
echo "本次新登记 {$added} 个文件，耗时 {$cost}s\n";
$s = Media::stats();
echo "索引现有 {$s['total']} 个文件，共 " . round($s['bytes'] / 1048576, 2) . " MB\n";
