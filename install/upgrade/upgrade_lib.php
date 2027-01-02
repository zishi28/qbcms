<?php
/**
 * QBCMS 数据库结构升级共享库（安装向导 / CLI / 运行期自愈共用）
 *
 * 只做幂等结构补齐，不改写、不清空既有数据：
 * - articles.alias 列 + 唯一索引
 * - article_alias_history 历史别名表 + 索引
 * - member_role_categories 角色投稿栏目表 + 索引
 *
 * 支持 SQLite / MySQL；每一步先查存在性再执行，重复调用安全。
 * 被 install/index.php 在「覆盖升级」场景调用（解压全量包后直接走安装程序即可升级）。
 */

/** 校验并返回安全的标识符（表名/索引名），非法时抛异常 */
function qbcms_up_ident($name, $kind = 'identifier')
{
    if (!is_string($name) || !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new InvalidArgumentException('非法的' . $kind . '：' . (string)$name);
    }
    return $name;
}

/** 表是否存在 */
function qbcms_up_table_exists(PDO $pdo, $dbType, $table)
{
    try {
        if ($dbType === 'sqlite') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        } else {
            $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        }
        $st->execute([$table]);
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** 列是否存在 */
function qbcms_up_column_exists(PDO $pdo, $dbType, $table, $column)
{
    $t = qbcms_up_ident($table, '表名');
    try {
        if ($dbType === 'sqlite') {
            $rows = $pdo->query('PRAGMA table_info(' . $t . ')')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if (isset($row['name']) && strcasecmp((string)$row['name'], $column) === 0) {
                    return true;
                }
            }
            return false;
        }
        $st = $pdo->prepare('SHOW COLUMNS FROM ' . $t . ' LIKE ?');
        $st->execute([$column]);
        return (bool)$st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
}

/** 索引是否存在（索引名含库前缀，与安装脚本/迁移脚本命名一致） */
function qbcms_up_index_exists(PDO $pdo, $dbType, $table, $index)
{
    $t = qbcms_up_ident($table, '表名');
    try {
        if ($dbType === 'sqlite') {
            $rows = $pdo->query('PRAGMA index_list(' . $t . ')')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if (isset($row['name']) && $row['name'] === $index) {
                    return true;
                }
            }
            return false;
        }
        $st = $pdo->prepare('SHOW INDEX FROM ' . $t . ' WHERE Key_name = ?');
        $st->execute([$index]);
        return (bool)$st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
}

/** 建唯一/普通索引（已存在则跳过） */
function qbcms_up_create_index(PDO $pdo, $dbType, $table, array $columns, $unique, $indexName, array &$report)
{
    $t = qbcms_up_ident($table, '表名');
    $idx = qbcms_up_ident($indexName, '索引名');
    if (qbcms_up_index_exists($pdo, $dbType, $t, $idx)) {
        return;
    }
    $cols = [];
    foreach ($columns as $c) {
        $cols[] = '`' . qbcms_up_ident($c, '列名') . '`';
    }
    $sql = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX `' . $idx . '` ON `' . $t . '` (' . implode(', ', $cols) . ')';
    if ($dbType === 'sqlite') {
        $sql = str_replace('`', '', $sql);
    }
    $pdo->exec($sql);
    $report['actions'][] = 'created index ' . $idx;
}

/**
 * 执行 结构升级
 * @return array ['ok'=>bool, 'actions'=>array, 'errors'=>array]
 */
function qbcms_upgrade_schema_1_12_0(PDO $pdo, $prefix, $dbType)
{
    $report = ['ok' => true, 'actions' => [], 'errors' => []];
    $dbType = $dbType === 'mysql' ? 'mysql' : 'sqlite';
    $prefix = (string)$prefix;
    if ($prefix !== '') {
        qbcms_up_ident($prefix, '表前缀');
    }
    $articles  = $prefix . 'articles';
    $history   = $prefix . 'article_alias_history';
    $roleCat   = $prefix . 'member_role_categories';
    $aliasIdx  = $prefix . 'articles_alias_idx';
    $hisAliasIdx = $prefix . 'article_alias_history_alias_idx';
    $hisArticleIdx = $prefix . 'article_alias_history_article_idx';
    $roleCatUniq = $prefix . 'member_role_categories_role_cat_idx';
    $roleCatIdx  = $prefix . 'member_role_categories_role_idx';

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if (!qbcms_up_table_exists($pdo, $dbType, $articles)) {
        $report['ok'] = false;
        $report['errors'][] = '未找到 ' . $articles . ' 表，按全新安装处理';
        return $report;
    }

 // 1) articles.alias
    try {
        if (qbcms_up_column_exists($pdo, $dbType, $articles, 'alias')) {
            $report['actions'][] = 'articles.alias 已存在，跳过';
        } else {
            $sql = $dbType === 'sqlite'
                ? 'ALTER TABLE ' . $articles . ' ADD COLUMN alias TEXT NULL'
                : 'ALTER TABLE `' . $articles . '` ADD COLUMN `alias` VARCHAR(80) NULL DEFAULT NULL';
            $pdo->exec($sql);
            $report['actions'][] = 'added articles.alias';
        }
        qbcms_up_create_index($pdo, $dbType, $articles, ['alias'], true, $aliasIdx, $report);
    } catch (Throwable $e) {
        $report['errors'][] = 'articles.alias：' . $e->getMessage();
    }

 // 2) article_alias_history
    try {
        if (!qbcms_up_table_exists($pdo, $dbType, $history)) {
            if ($dbType === 'sqlite') {
                $pdo->exec('CREATE TABLE ' . $history . ' (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    article_id INTEGER NOT NULL,
                    alias TEXT NOT NULL,
                    create_time INTEGER DEFAULT 0
                )');
            } else {
                $pdo->exec('CREATE TABLE `' . $history . '` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `article_id` INT UNSIGNED NOT NULL,
                    `alias` VARCHAR(80) NOT NULL,
                    `create_time` INT UNSIGNED DEFAULT 0
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            }
            $report['actions'][] = 'created table ' . $history;
        }
        qbcms_up_create_index($pdo, $dbType, $history, ['alias'], true, $hisAliasIdx, $report);
        qbcms_up_create_index($pdo, $dbType, $history, ['article_id'], false, $hisArticleIdx, $report);
    } catch (Throwable $e) {
        $report['errors'][] = 'article_alias_history：' . $e->getMessage();
    }

 // 3) member_role_categories
    try {
        if (!qbcms_up_table_exists($pdo, $dbType, $roleCat)) {
            if ($dbType === 'sqlite') {
                $pdo->exec('CREATE TABLE ' . $roleCat . ' (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    role_id INTEGER DEFAULT 0,
                    category_id INTEGER DEFAULT 0
                )');
            } else {
                $pdo->exec('CREATE TABLE `' . $roleCat . '` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `role_id` INT UNSIGNED DEFAULT 0,
                    `category_id` INT UNSIGNED DEFAULT 0
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            }
            $report['actions'][] = 'created table ' . $roleCat;
        }
        qbcms_up_create_index($pdo, $dbType, $roleCat, ['role_id', 'category_id'], true, $roleCatUniq, $report);
        qbcms_up_create_index($pdo, $dbType, $roleCat, ['role_id'], false, $roleCatIdx, $report);
    } catch (Throwable $e) {
        $report['errors'][] = 'member_role_categories：' . $e->getMessage();
    }

    if (!empty($report['errors'])) {
        $report['ok'] = false;
    }
    return $report;
}

/**
 * 执行 1.14.0 结构升级（栏目承载类型 + 文章角色白名单）
 *
 * 只做幂等补列，不改写、不清空既有数据：
 * - categories.carry_type VARCHAR(16) NOT NULL DEFAULT 'list'（默认列表型，老站零回归）
 * - articles.member_roles VARCHAR(200)/TEXT NOT NULL DEFAULT ''（空 = 任意登录会员）
 *
 * 支持 SQLite / MySQL；每一步先查存在性再执行，重复调用安全。
 */
function qbcms_upgrade_schema_1_14_0(PDO $pdo, $prefix, $dbType)
{
    $report = ['ok' => true, 'actions' => [], 'errors' => []];
    $dbType = $dbType === 'mysql' ? 'mysql' : 'sqlite';
    $prefix = (string)$prefix;
    if ($prefix !== '') {
        qbcms_up_ident($prefix, '表前缀');
    }
    $categories = $prefix . 'categories';
    $articles   = $prefix . 'articles';

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if (!qbcms_up_table_exists($pdo, $dbType, $categories)
        || !qbcms_up_table_exists($pdo, $dbType, $articles)) {
        $report['ok'] = false;
        $report['errors'][] = '未找到 categories 或 articles 表，按全新安装处理';
        return $report;
    }

 // 1) categories.carry_type
    try {
        if (qbcms_up_column_exists($pdo, $dbType, $categories, 'carry_type')) {
            $report['actions'][] = 'categories.carry_type 已存在，跳过';
        } else {
            $sql = $dbType === 'sqlite'
                ? 'ALTER TABLE ' . $categories . " ADD COLUMN carry_type VARCHAR(16) NOT NULL DEFAULT 'list'"
                : 'ALTER TABLE `' . $categories . "` ADD COLUMN `carry_type` VARCHAR(16) NOT NULL DEFAULT 'list'";
            $pdo->exec($sql);
            $report['actions'][] = 'added categories.carry_type';
        }
    } catch (Throwable $e) {
        $report['errors'][] = 'categories.carry_type：' . $e->getMessage();
    }

 // 2) articles.member_roles
    try {
        if (qbcms_up_column_exists($pdo, $dbType, $articles, 'member_roles')) {
            $report['actions'][] = 'articles.member_roles 已存在，跳过';
        } else {
            $sql = $dbType === 'sqlite'
                ? 'ALTER TABLE ' . $articles . " ADD COLUMN member_roles TEXT NOT NULL DEFAULT ''"
                : 'ALTER TABLE `' . $articles . "` ADD COLUMN `member_roles` VARCHAR(200) NOT NULL DEFAULT ''";
            $pdo->exec($sql);
            $report['actions'][] = 'added articles.member_roles';
        }
    } catch (Throwable $e) {
        $report['errors'][] = 'articles.member_roles：' . $e->getMessage();
    }

 // 3) 业务基线收款门槛：stage_def.pay_gate 与 business_trade 的资金事实标记
 // 两张表都由运行期自愈创建，全新站点可能尚未建表，缺表只跳过、不判失败。
    $extra = [
        'stage_def' => [
            'pay_gate' => ['sqlite' => 'INTEGER NOT NULL DEFAULT 0', 'mysql' => 'INT NOT NULL DEFAULT 0'],
        ],
        'business_trade' => [
            'pay_source'       => ['sqlite' => "TEXT NOT NULL DEFAULT ''", 'mysql' => "VARCHAR(16) NOT NULL DEFAULT ''"],
            'channel_trade_no' => ['sqlite' => "TEXT NOT NULL DEFAULT ''", 'mysql' => "VARCHAR(64) NOT NULL DEFAULT ''"],
        ],
    ];
    foreach ($extra as $short => $cols) {
        $table = $prefix . $short;
        if (!qbcms_up_table_exists($pdo, $dbType, $table)) {
            $report['actions'][] = $table . ' 表不存在，跳过（业务基线未启用）';
            continue;
        }
        foreach ($cols as $col => $defs) {
            try {
                if (qbcms_up_column_exists($pdo, $dbType, $table, $col)) {
                    $report['actions'][] = $table . '.' . $col . ' 已存在，跳过';
                } else {
                    $sql = $dbType === 'sqlite'
                        ? 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $col . ' ' . $defs['sqlite']
                        : 'ALTER TABLE `' . $table . '` ADD COLUMN `' . $col . '` ' . $defs['mysql'];
                    $pdo->exec($sql);
                    $report['actions'][] = 'added ' . $table . '.' . $col;
                }
            } catch (Throwable $e) {
                $report['errors'][] = $table . '.' . $col . '：' . $e->getMessage();
            }
        }
    }

    if (!empty($report['errors'])) {
        $report['ok'] = false;
    }
    return $report;
}
