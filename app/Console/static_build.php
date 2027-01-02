<?php
/**
 * 静态 HTML 后台任务 worker。
 *
 * 用法：
 * php app/Console/static_build.php --queue
 * php app/Console/static_build.php --task=123
 * php app/Console/static_build.php --queue --batch=200
 * php app/Console/static_build.php --queue --once
 *
 * 计划任务可每分钟执行 --queue --once；--once 只处理一个批次，便于控制单次运行时间。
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
require_once APP_PATH . '/Core/PluginClassLoader.php';
spl_autoload_register(function ($class) use ($root) {
    $class = ltrim(str_replace('\\', '/', $class), '/');
    $map = [
        'qbcms/Core/' => APP_PATH . '/Core/',
        'model/' => $root . '/model/',
        'controller/' => $root . '/controller/',
        'adminc/' => $root . '/' . (defined('ADMIN_DIR') ? ADMIN_DIR : 'admin') . '/controllers/',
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
    $pluginFile = \qbcms\Core\PluginClassLoader::resolve($class);
    if ($pluginFile !== null) {
        require $pluginFile;
    }
});
require APP_PATH . '/Core/Helper.php';

if (DEBUG_MODE) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
}

// CLI 没有 HTTP 上下文；补齐 URL 生成所需的最小服务器变量。
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';

$options = getopt('', ['task:', 'queue', 'batch::', 'once']);
$batch = isset($options['batch']) ? max(1, min(1000, (int)$options['batch'])) : 100;
$once = isset($options['once']);
$taskId = isset($options['task']) ? (int)$options['task'] : 0;
$singleTask = $taskId > 0 && !isset($options['queue']);
$queue = !$singleTask;
$service = new \qbcms\Core\StaticBuildService();
$service->ensureTable();

$processedTasks = 0;
do {
    if ($taskId <= 0) {
        if ($singleTask) {
            break;
        }
        $taskId = $service->nextTaskId();
    }
    if ($taskId <= 0) {
        if ($processedTasks === 0) {
            echo "没有待执行的静态生成任务\n";
        }
        break;
    }
    $owner = 'cli:' . gethostname() . ':' . getmypid();
    $task = $service->process($taskId, $batch, true, $owner);
    if ($task === false) {
        echo "任务 #{$taskId} 正在由其他 worker 执行\n";
        break;
    }
    echo sprintf(
        "任务 #%d [%s/%s] 阶段=%s 游标=%d 已处理=%d 成功=%d 失败=%d\n",
        $taskId, $task['mode'], $task['status'], $task['stage'], (int)$task['cursor_id'],
        (int)$task['processed'], (int)$task['ok_count'], (int)$task['fail_count']
    );
    $processedTasks++;
    if (in_array($task['status'], ['done', 'failed'], true)) {
        $taskId = 0;
    }
    if (!$queue && $taskId > 0) {
 // 指定任务模式默认持续执行到完成；--once 仍只跑一批。
        continue;
    }
} while (!$once);

exit(0);
