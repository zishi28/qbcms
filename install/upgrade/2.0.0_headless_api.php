<?php
/**
 * QBCMS 2.0.0 结构迁移（兼容薄壳）
 *
 * 实现已下沉到 app/Core/Db/Schema2_0_0.php，供安装向导与后台更新器共用；
 * 保留本文件名，兼容既有文档与手工/CLI 调用。
 *
 * CLI: php install/upgrade/2.0.0_headless_api.php
 */

require_once dirname(__DIR__, 2) . '/app/Core/Db/Schema2_0_0.php';

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $root = dirname(__DIR__, 2);
    if (!is_file($root . '/config.php')) {
        fwrite(STDERR, "config.php 不存在，无法升级\n");
        exit(1);
    }
    require $root . '/config.php';
    $type = strtolower(defined('DB_TYPE') ? DB_TYPE : 'sqlite');
    try {
        if ($type === 'mysql') {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
            $pdo = new PDO($dsn, DB_USER, DB_PASS);
        } else {
            $pdo = new PDO('sqlite:' . DB_SQLITE_PATH);
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $report = qbcms_upgrade_schema_2_0_0($pdo, defined('DB_PREFIX') ? DB_PREFIX : '', $type);
        echo json_encode([
            'ok'      => !empty($report['ok']),
            'actions' => count((array)$report['actions']),
            'errors'  => (array)$report['errors'],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
        exit(!empty($report['ok']) ? 0 : 1);
    } catch (Throwable $e) {
        fwrite(STDERR, '升级失败: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
