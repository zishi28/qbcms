<?php
/**
 * QBCMS 升级迁移脚本：文章别名（slug）数据层
 *
 * 作用（A 批，无行为变化）：
 * 1. 为 articles 幂等补 alias 列（SQLite TEXT / MySQL VARCHAR(80)，均可空），并建立唯一索引；
 * 2. 新建内核历史表 article_alias_history（旧 slug 永久保留供 301 解析，alias 全站唯一）。
 * 本脚本只改表结构，不改任何 URL / 路由 / 出链逻辑，不等价于开启功能。
 * 功能开关 article_alias_enabled 缺省按关闭运行，已有站点无需补设置行。
 *
 * 重要说明：
 * 1. install/ 属受保护前缀，只随「全量包」分发，升级包不会携带本脚本。
 * 无法运行脚本的站点可手工执行等价 SQL（各语句先判断不存在再执行，此处省略判断）：
 * SQLite: ALTER TABLE {PREFIX}articles ADD COLUMN alias TEXT NULL;
 * CREATE UNIQUE INDEX {PREFIX}articles_alias_idx ON {PREFIX}articles(alias);
 * MySQL: ALTER TABLE `{PREFIX}articles` ADD COLUMN `alias` VARCHAR(80) NULL DEFAULT NULL;
 * CREATE UNIQUE INDEX `{PREFIX}articles_alias_idx` ON `{PREFIX}articles`(`alias`);
 * + 建 article_alias_history 表及唯一索引（结构见下方 $historyDdl）。
 * 2. 必须在站点根目录（web/）执行：
 * php install/upgrade/1.12.0_article_alias.php
 * php install/upgrade/1.12.0_article_alias.php --dry-run
 * 3. 幂等：列 / 索引 / 表已存在时跳过，重复执行不报错、不破坏数据。
 * 多个 NULL 别名在 SQLite / MySQL 均可共存，唯一索引只约束非 NULL 值。
 * 4. 输出 JSON 报告。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("本脚本仅允许命令行执行（CLI）。\n");
}

$root   = dirname(dirname(__DIR__));   // web/
$config = $root . '/config.php';

if (!is_file($config)) {
    fwrite(STDERR, "未找到 config.php，请确认在站点根目录执行本脚本。\n");
    exit(1);
}

$dryRun = in_array('--dry-run', array_slice($argv, 1), true);

require $config;
require_once $root . '/app/Core/Manifest.php';
require_once $root . '/app/Core/Database.php';
require_once $root . '/app/Core/Db/DDL.php';

$report = [
    'script'   => 'install/upgrade/1.12.0_article_alias.php',
    'version'  => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
    'db_type'  => defined('DB_TYPE') ? DB_TYPE : '',
    'prefix'   => defined('DB_PREFIX') ? DB_PREFIX : '',
    'dry_run'  => $dryRun,
    'actions'  => [],
];

try {
    $db   = \qbcms\Core\Database::getInstance();
    $ddl  = new \qbcms\Core\Db\DDL($db);
    $pdo  = $db->getPdo();

 // ---- 1. articles.alias 列 + 唯一索引 ----
    if (!$ddl->hasTable('articles')) {
        $report['ok']    = false;
        $report['error'] = '未找到 articles 表，无法升级。';
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
        exit(1);
    }

 // DDL::addColumn 用 sql 逃生口精确控制：SQLite TEXT / MySQL VARCHAR(80)，均可空
    $aliasDef = [
        'sql' => DB_TYPE === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(80) NULL DEFAULT NULL',
    ];
    if ($ddl->hasColumn('articles', 'alias')) {
        $report['actions'][] = 'articles.alias 列已存在，跳过';
    } else {
        if (!$dryRun) {
            $ddl->addColumn('articles', 'alias', $aliasDef);
        }
        $report['actions'][] = $dryRun ? 'would add articles.alias 列' : 'added articles.alias 列';
    }

    $aliasIndex = 'articles_alias_idx'; // DDL::createIndex 会自动补表前缀
    if ($ddl->indexExists('articles', (defined('DB_PREFIX') ? DB_PREFIX : '') . $aliasIndex)
        || $ddl->indexExists('articles', $aliasIndex)) {
        $report['actions'][] = 'articles.alias 唯一索引已存在，跳过';
    } else {
        if (!$dryRun) {
            $ddl->createIndex('articles', 'alias', true, $aliasIndex);
        }
        $report['actions'][] = $dryRun ? 'would create articles.alias 唯一索引' : 'created articles.alias 唯一索引';
    }

 // ---- 2. article_alias_history 历史表 ----
    $historyTable = 'article_alias_history';
    if ($ddl->hasTable($historyTable)) {
        $report['actions'][] = 'article_alias_history 表已存在，跳过';
    } else {
        if (DB_TYPE === 'sqlite') {
            $historyDdl = "CREATE TABLE {$db->table($historyTable)} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                article_id INTEGER NOT NULL,
                alias TEXT NOT NULL,
                create_time INTEGER DEFAULT 0
            )";
        } else {
            $historyDdl = "CREATE TABLE `{$db->table($historyTable)}` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `article_id` INT UNSIGNED NOT NULL,
                `alias` VARCHAR(80) NOT NULL,
                `create_time` INT UNSIGNED DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        }
        if (!$dryRun) {
            $pdo->exec($historyDdl);
            $ddl->createIndex($historyTable, 'alias', true, 'article_alias_history_alias_idx');
            $ddl->createIndex($historyTable, 'article_id', false, 'article_alias_history_article_idx');
        }
        $report['actions'][] = $dryRun ? 'would create article_alias_history 表及索引' : 'created article_alias_history 表及索引';
    }

    $report['ok'] = true;
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
} catch (\Throwable $e) {
    $report['ok']    = false;
    $report['error'] = $e->getMessage();
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(1);
}
