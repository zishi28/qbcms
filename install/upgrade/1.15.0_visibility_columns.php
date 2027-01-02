<?php
/**
 * QBCMS 1.15.0 迁移脚本：统一可见性规则列（visibility）
 *
 * 作用（幂等，只加列不改数据）：
 * - categories.visibility JSON/TEXT，空 = 沿用旧列（member_read / member_roles / member_restrict）
 * - articles.visibility JSON/TEXT，空 = 沿用旧列（member_only / member_roles）
 * - 每个自定义内容模型表 visibility（记录级规则；空 = 跟随栏目）
 *
 * 说明：
 * - 运行期 ModelSchema::ensure 也会幂等补齐；本脚本用于无法进入后台/需要显式升级的站点。
 * - 必须在站点根目录执行：php install/upgrade/1.15.0_visibility_columns.php [--dry-run]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("本脚本仅允许命令行执行（CLI）。\n");
}

$root   = dirname(dirname(__DIR__));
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
require_once $root . '/app/Core/Db/ModelSchema.php';
require_once $root . '/app/Core/ContentCapabilities.php';
require_once $root . '/app/Core/Visibility.php';

$report = [
    'script'  => 'install/upgrade/1.15.0_visibility_columns.php',
    'version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
    'db_type' => defined('DB_TYPE') ? DB_TYPE : '',
    'prefix'  => defined('DB_PREFIX') ? DB_PREFIX : '',
    'dry_run' => $dryRun,
    'actions' => [],
];

try {
    $ddl = new \qbcms\Core\Db\DDL();

    if ($dryRun) {
 // 只读：报告缺列情况，不做任何写操作
        $tables = ['categories', 'articles'];
        if (method_exists('\qbcms\Core\Db\ModelSchema', 'tables')) {
 // 自定义内容表：用 models 注册表里的表名（ModelSchema::ensure 内部同一来源）
            $db = \qbcms\Core\Database::getInstance();
 // 只报告本脚本负责的范围：文章表、栏目表、自定义内容模型表；
 // 系统模型（page / topic 等）不在可见性列范围内（它们不承载记录级规则）。
            $models = $db->fetchAll('SELECT `table_name`, `is_system` FROM ' . $db->table('models'));
            foreach ($models as $m) {
                $t = isset($m['table_name']) ? (string)$m['table_name'] : '';
                $sys = !empty($m['is_system']);
                if ($t !== '' && !$sys && $t !== 'articles') {
                    $tables[] = $t;
                }
            }
        }
        foreach (array_unique($tables) as $t) {
            if (!$ddl->hasTable($t)) {
                $report['actions'][] = $t . ' 表不存在，跳过';
                continue;
            }
            $report['actions'][] = $t . '.visibility ' . ($ddl->hasColumn($t, 'visibility') ? '已存在' : '缺失（将补列）');
        }
        $report['ok'] = true;
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
        exit(0);
    }

    $result = \qbcms\Core\Db\ModelSchema::ensure($ddl);
    foreach ((array)$result['added'] as $col) {
        if (strpos($col, '.visibility') !== false) {
            $report['actions'][] = '补列 ' . $col;
        }
    }
    if ($report['actions'] === []) {
        $report['actions'][] = '所有 visibility 列均已存在，无需变更';
    }
 // 存量审计：记录字段规则「宽于模型」的条目清单（B 口径生效后这些记录会被自动收紧）
    $wider = [];
    try {
        $db = \qbcms\Core\Database::getInstance();
        $models = $db->fetchAll('SELECT name, table_name, options, is_system FROM ' . $db->table('models'));
        foreach ($models as $m) {
            if (!empty($m['is_system']) || empty($m['table_name'])) { continue; }
            $opts   = json_decode((string)$m['options'], true);
            $floors = \qbcms\Core\Visibility::fromModel(is_array($opts) ? $opts : []);
            if (empty($floors['fields'])) { continue; }
            $table = (string)$m['table_name'];
            if (!$ddl->hasColumn($table, 'visibility')) { continue; }
            $rows = $db->fetchAll('SELECT id, visibility FROM ' . $table . " WHERE visibility IS NOT NULL AND visibility <> ''");
            foreach ($rows as $row) {
                $pol = \qbcms\Core\Visibility::fromRow($row, 'visibility');
                if ($pol === null) { continue; }
                foreach ($pol['fields'] as $fname => $rule) {
                    if (!isset($floors['fields'][$fname])) { continue; }
                    $tight = \qbcms\Core\Visibility::tighten($floors['fields'][$fname], $rule);
                    if ($tight['audience'] !== $rule['audience'] || array_diff($rule['roles'], $tight['roles']) !== []) {
                        $wider[] = $table . '#' . (int)$row['id'] . '.' . $fname;
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        $report['actions'][] = '存量审计跳过：' . $e->getMessage();
    }
    $report['wider_than_model'] = $wider;
    if ($wider !== []) {
        $report['actions'][] = '发现 ' . count($wider) . ' 处记录规则宽于模型，升级后将被收紧：'
            . implode('、', array_slice($wider, 0, 10));
    }

 // 复核：三处入口表必须可读
    foreach (['categories', 'articles'] as $t) {
        if (!$ddl->hasTable($t) || !$ddl->hasColumn($t, 'visibility')) {
            throw new \RuntimeException($t . '.visibility 仍缺失');
        }
    }
    $report['ok'] = true;
} catch (\Throwable $e) {
    $report['ok']    = false;
    $report['error'] = $e->getMessage();
}

echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit(empty($report['ok']) ? 1 : 0);