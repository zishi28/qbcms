<?php
/**
 * QBCMS 升级迁移脚本：1.12.0 · 会员投稿栏目「按角色批量授权」
 *
 * 作用：
 *   1. 新建 member_role_categories 表（role_id, category_id），并对 (role_id, category_id) 建唯一索引；
 *      会员最终可投栏目 = 本表的角色授权栏目 ∪ member_categories 的个人追加栏目。
 *   2. 不改既有 member_categories 数据（继续作为个人追加授权），不改 member_roles 表结构。
 *
 * 重要说明：
 *   1. install/ 属受保护前缀，只随「全量包」分发，升级包不会携带本脚本。
 *      无法运行脚本的站点可手工执行等价 SQL（各语句先判断不存在再执行，此处省略判断）：
 *       SQLite:  CREATE TABLE {PREFIX}member_role_categories (
 *                   id INTEGER PRIMARY KEY AUTOINCREMENT,
 *                   role_id INTEGER DEFAULT 0,
 *                   category_id INTEGER DEFAULT 0
 *                );
 *                CREATE UNIQUE INDEX {PREFIX}member_role_categories_role_cat_idx
 *                   ON {PREFIX}member_role_categories(role_id, category_id);
 *                CREATE INDEX {PREFIX}member_role_categories_role_idx
 *                   ON {PREFIX}member_role_categories(role_id);
 *       MySQL:   CREATE TABLE `{PREFIX}member_role_categories` (
 *                   `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 *                   `role_id` INT UNSIGNED DEFAULT 0,
 *                   `category_id` INT UNSIGNED DEFAULT 0,
 *                   UNIQUE KEY `{PREFIX}member_role_categories_role_cat_idx` (`role_id`, `category_id`),
 *                   INDEX `{PREFIX}member_role_categories_role_idx` (`role_id`)
 *                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
 *   2. 必须在站点根目录（web/）执行：
 *        php install/upgrade/1.12.0_role_post_categories.php
 *        php install/upgrade/1.12.0_role_post_categories.php --dry-run
 *   3. 幂等：表 / 索引已存在时跳过，重复执行不报错、不破坏数据。
 *   4. 输出 JSON 报告。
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
    'script'   => 'install/upgrade/1.12.0_role_post_categories.php',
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

    // ---- 1. member_role_categories 表 ----
    $table = 'member_role_categories';
    if ($ddl->hasTable($table)) {
        $report['actions'][] = 'member_role_categories 表已存在，跳过';
    } else {
        if (DB_TYPE === 'sqlite') {
            $createDdl = "CREATE TABLE {$db->table($table)} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                role_id INTEGER DEFAULT 0,
                category_id INTEGER DEFAULT 0
            )";
        } else {
            $createDdl = "CREATE TABLE `{$db->table($table)}` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `role_id` INT UNSIGNED DEFAULT 0,
                `category_id` INT UNSIGNED DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        }
        if (!$dryRun) {
            $pdo->exec($createDdl);
        }
        $report['actions'][] = $dryRun ? 'would create member_role_categories 表' : 'created member_role_categories 表';
    }

    // ---- 2. 唯一索引 (role_id, category_id) ----
    $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
    $ukeyName = $prefix . 'member_role_categories_role_cat_idx';
    if ($ddl->indexExists($table, $ukeyName)) {
        $report['actions'][] = 'member_role_categories (role_id, category_id) 唯一索引已存在，跳过';
    } else {
        if (!$dryRun) {
            $ddl->createIndex($table, ['role_id', 'category_id'], true, 'member_role_categories_role_cat_idx');
        }
        $report['actions'][] = $dryRun ? 'would create (role_id, category_id) 唯一索引' : 'created (role_id, category_id) 唯一索引';
    }

    // ---- 3. 普通索引 (role_id) ----
    $roleIdxName = $prefix . 'member_role_categories_role_idx';
    if ($ddl->indexExists($table, $roleIdxName)) {
        $report['actions'][] = 'member_role_categories (role_id) 索引已存在，跳过';
    } else {
        if (!$dryRun) {
            $ddl->createIndex($table, 'role_id', false, 'member_role_categories_role_idx');
        }
        $report['actions'][] = $dryRun ? 'would create (role_id) 索引' : 'created (role_id) 索引';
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
