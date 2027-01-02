<?php
/**
 * QBCMS 升级迁移脚本：1.14.0 · 栏目承载类型 + 文章角色白名单
 *
 * 作用（幂等补列，不改写既有数据）：
 * 1. categories.carry_type VARCHAR(16) NOT NULL DEFAULT 'list'
 * （list=列表型可承载内容，默认；channel=频道型只聚合子栏目、不可直接发文/投稿）
 * 2. articles.member_roles TEXT/VARCHAR(200) NOT NULL DEFAULT ''
 * （逗号分隔角色 ID，空 = 任意登录会员；仅文章自身 member_only=1 时有意义）
 * 3. stage_def.pay_gate INT NOT NULL DEFAULT 0
 * （收款门槛：1=该办理环节涉及收款，完成/跳过前必须已确认收款；默认关，灰度启用）
 * 4. business_trade.pay_source / channel_trade_no TEXT NOT NULL DEFAULT ''
 * （资金事实来源 online/manual 与在线渠道交易号，仅审计用）
 *
 * 3/4 的两张表由运行期自愈创建，尚未启用业务基线的站点会自动跳过，不判失败。
 *
 * 说明：
 * - install/ 属受保护前缀，只随「全量包」分发，升级包不会携带本脚本；
 * 无法运行脚本的站点可手工执行等价 SQL（先判断列不存在）：
 * SQLite: ALTER TABLE {PREFIX}categories ADD COLUMN carry_type VARCHAR(16) NOT NULL DEFAULT 'list';
 * ALTER TABLE {PREFIX}articles ADD COLUMN member_roles TEXT NOT NULL DEFAULT '';
 * MySQL: ALTER TABLE `{PREFIX}categories` ADD COLUMN `carry_type` VARCHAR(16) NOT NULL DEFAULT 'list';
 * ALTER TABLE `{PREFIX}articles` ADD COLUMN `member_roles` VARCHAR(200) NOT NULL DEFAULT '';
 * - 必须在站点根目录（web/）执行：
 * php install/upgrade/1.14.0_content_roles_carry.php
 * php install/upgrade/1.14.0_content_roles_carry.php --dry-run
 * - 输出 JSON 报告。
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
    'script'   => 'install/upgrade/1.14.0_content_roles_carry.php',
    'version'  => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
    'db_type'  => defined('DB_TYPE') ? DB_TYPE : '',
    'prefix'   => defined('DB_PREFIX') ? DB_PREFIX : '',
    'dry_run'  => $dryRun,
    'actions'  => [],
];

try {
    $db  = \qbcms\Core\Database::getInstance();
    $ddl = new \qbcms\Core\Db\DDL($db);

    if (!$ddl->hasTable('categories') || !$ddl->hasTable('articles')) {
        $report['ok']    = false;
        $report['error'] = '未找到 categories 或 articles 表，无法升级。';
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
        exit(1);
    }

    $columns = [
        'categories' => [
            'carry_type'   => ['sql' => DB_TYPE === 'sqlite' ? "VARCHAR(16) NOT NULL DEFAULT 'list'" : "VARCHAR(16) NOT NULL DEFAULT 'list'"],
        ],
        'articles' => [
            'member_roles' => ['sql' => DB_TYPE === 'sqlite' ? "TEXT NOT NULL DEFAULT ''" : "VARCHAR(200) NOT NULL DEFAULT ''"],
        ],
        'stage_def' => [
            'pay_gate' => ['sql' => DB_TYPE === 'sqlite' ? "INTEGER NOT NULL DEFAULT 0" : "INT NOT NULL DEFAULT 0"],
        ],
        'business_trade' => [
            'pay_source'       => ['sql' => DB_TYPE === 'sqlite' ? "TEXT NOT NULL DEFAULT ''" : "VARCHAR(16) NOT NULL DEFAULT ''"],
            'channel_trade_no' => ['sql' => DB_TYPE === 'sqlite' ? "TEXT NOT NULL DEFAULT ''" : "VARCHAR(64) NOT NULL DEFAULT ''"],
        ],
    ];

    foreach ($columns as $table => $defs) {
        if (!$ddl->hasTable($table)) {
            $report['actions'][] = $table . ' 表不存在，跳过（业务基线未启用）';
            continue;
        }
        foreach ($defs as $col => $def) {
            if ($ddl->hasColumn($table, $col)) {
                $report['actions'][] = $table . '.' . $col . ' 列已存在，跳过';
            } else {
                if (!$dryRun) {
                    $ddl->addColumn($table, $col, $def);
                }
                $report['actions'][] = ($dryRun ? 'would add ' : 'added ') . $table . '.' . $col . ' 列';
            }
        }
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
