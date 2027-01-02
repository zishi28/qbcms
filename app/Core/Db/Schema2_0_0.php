<?php
/**
 * QBCMS 2.0.0 结构迁移（app 层实现）
 *
 * 由 install/upgrade/2.0.0_headless_api.php（薄壳）与后台更新器 Updater 共用。
 * 放在 app/ 下是为了让升级包能随包覆盖，不依赖 install/ 目录（安装完成后会被删除）。
 * 幂等，兼容 SQLite / MySQL。
 */

if (!function_exists('qbcms_up_ident')) {
    function qbcms_up_ident($name, $kind = 'identifier')
    {
        if (!is_string($name) || !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new InvalidArgumentException('非法的' . $kind . '：' . (string)$name);
        }
        return $name;
    }
}

if (!function_exists('qbcms_up_table_exists')) {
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
}

if (!function_exists('qbcms_up_column_exists')) {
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
}

if (!function_exists('qbcms_up_index_exists')) {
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
}

function qbcms_upgrade_schema_2_0_0(PDO $pdo, $prefix, $dbType)
{
    $report = ['ok' => true, 'actions' => [], 'errors' => []];
    $dbType = $dbType === 'mysql' ? 'mysql' : 'sqlite';
    $prefix = (string)$prefix;
    if ($prefix !== '') {
        qbcms_up_ident($prefix, '表前缀');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t = function ($name) use ($prefix) {
        return $prefix . $name;
    };

    $createTable = function ($name, $sqliteSql, $mysqlSql) use ($pdo, $dbType, $t, &$report) {
        $table = $t($name);
        if (qbcms_up_table_exists($pdo, $dbType, $table)) {
            return;
        }
 // DDL 文本内置的是无前缀表名，执行前必须按站点前缀替换。
 // 注意：MySQL 分支的 DDL 里表名不带反引号；旧写法按「CREATE TABLE `name`」精确匹配，
 // MySQL 下永远匹配不上，于是表被建成无前缀裸表（api_apps、member_tokens…），
 // 随后的存在性自检再按前缀找表却找不到，安装页才会报「member_tokens 表缺失」。
 // 这里改成容忍带/不带引号，并在执行前校验替换结果、执行后校验表确实按前缀建出。
        $sql = $dbType === 'sqlite' ? $sqliteSql : $mysqlSql;
        $quoted = $dbType === 'sqlite' ? $table : '`' . $table . '`';
        $sql = preg_replace(
            '/^(CREATE\s+TABLE\s+)(?:`|")?' . preg_quote($name, '/') . '(?:`|")?/i',
            '${1}' . $quoted,
            $sql,
            1
        );
        if ($sql === null || strpos($sql, $table) === false) {
            $report['errors'][] = 'create ' . $table . ': DDL 表名前缀替换失败，已跳过（避免建出无前缀裸表）';
            return;
        }
        try {
            $pdo->exec($sql);
            if (!qbcms_up_table_exists($pdo, $dbType, $table)) {
                $report['errors'][] = 'create ' . $table . ': 执行后仍未按前缀建出该表';
                return;
            }
            $report['actions'][] = 'created table ' . $table;
        } catch (Throwable $e) {
            $report['errors'][] = 'create ' . $table . ': ' . $e->getMessage();
        }
    };

    $addColumn = function ($name, $column, $sqliteSql, $mysqlSql) use ($pdo, $dbType, $t, &$report) {
        $table = $t($name);
        if (!qbcms_up_table_exists($pdo, $dbType, $table)
            || qbcms_up_column_exists($pdo, $dbType, $table, $column)) {
            return;
        }
        try {
            $pdo->exec($dbType === 'sqlite' ? $sqliteSql : $mysqlSql);
            $report['actions'][] = 'added ' . $table . '.' . $column;
        } catch (Throwable $e) {
            $report['errors'][] = 'add ' . $table . '.' . $column . ': ' . $e->getMessage();
        }
    };

    $addColumn('members', 'auth_version',
        'ALTER TABLE ' . $t('members') . ' ADD COLUMN auth_version INTEGER NOT NULL DEFAULT 1',
        'ALTER TABLE `' . $t('members') . '` ADD COLUMN `auth_version` INT NOT NULL DEFAULT 1');
    $addColumn('members', 'email_verified_at',
        'ALTER TABLE ' . $t('members') . ' ADD COLUMN email_verified_at INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE `' . $t('members') . '` ADD COLUMN `email_verified_at` INT NOT NULL DEFAULT 0');
    $addColumn('members', 'phone_verified_at',
        'ALTER TABLE ' . $t('members') . ' ADD COLUMN phone_verified_at INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE `' . $t('members') . '` ADD COLUMN `phone_verified_at` INT NOT NULL DEFAULT 0');
    $addColumn('members', 'pending_email',
        'ALTER TABLE ' . $t('members') . ' ADD COLUMN pending_email TEXT NULL',
        'ALTER TABLE `' . $t('members') . '` ADD COLUMN `pending_email` VARCHAR(191) NULL');
    $addColumn('members', 'pending_phone',
        'ALTER TABLE ' . $t('members') . ' ADD COLUMN pending_phone TEXT NULL',
        'ALTER TABLE `' . $t('members') . '` ADD COLUMN `pending_phone` VARCHAR(32) NULL');
    $addColumn('members', 'consent_version',
        "ALTER TABLE " . $t('members') . " ADD COLUMN consent_version TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE `" . $t('members') . "` ADD COLUMN `consent_version` VARCHAR(32) NOT NULL DEFAULT ''");
    $addColumn('members', 'consent_at',
        'ALTER TABLE ' . $t('members') . ' ADD COLUMN consent_at INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE `' . $t('members') . '` ADD COLUMN `consent_at` INT NOT NULL DEFAULT 0');
    $addColumn('members', 'consent_ip',
        "ALTER TABLE " . $t('members') . " ADD COLUMN consent_ip TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE `" . $t('members') . "` ADD COLUMN `consent_ip` VARCHAR(45) NOT NULL DEFAULT ''");
    $addColumn('members', 'deleted_at',
        'ALTER TABLE ' . $t('members') . ' ADD COLUMN deleted_at INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE `' . $t('members') . '` ADD COLUMN `deleted_at` INT NOT NULL DEFAULT 0');
    $addColumn('member_roles', 'auth_version',
        'ALTER TABLE ' . $t('member_roles') . ' ADD COLUMN auth_version INTEGER NOT NULL DEFAULT 1',
        'ALTER TABLE `' . $t('member_roles') . '` ADD COLUMN `auth_version` INT NOT NULL DEFAULT 1');
    $addColumn('member_roles', 'entitlements',
        'ALTER TABLE ' . $t('member_roles') . ' ADD COLUMN entitlements TEXT NULL',
        'ALTER TABLE `' . $t('member_roles') . '` ADD COLUMN `entitlements` TEXT NULL');
    $addColumn('categories', 'update_time',
        'ALTER TABLE ' . $t('categories') . ' ADD COLUMN update_time INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE `' . $t('categories') . '` ADD COLUMN `update_time` INT NOT NULL DEFAULT 0');

    try {
        if (qbcms_up_table_exists($pdo, $dbType, $t('categories'))
            && qbcms_up_column_exists($pdo, $dbType, $t('categories'), 'update_time')) {
            $pdo->exec('UPDATE ' . $t('categories') . ' SET update_time = create_time WHERE update_time = 0');
            $report['actions'][] = 'backfilled categories.update_time';
        }
    } catch (Throwable $e) {
        $report['errors'][] = 'backfill categories.update_time: ' . $e->getMessage();
    }

    $createTable('api_apps',
        'CREATE TABLE api_apps (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT \'\',
            app_key TEXT NOT NULL DEFAULT \'\',
            app_secret TEXT NOT NULL DEFAULT \'\',
            scope TEXT,
            rate_limit INTEGER NOT NULL DEFAULT 60,
            status INTEGER NOT NULL DEFAULT 1,
            remark TEXT NOT NULL DEFAULT \'\',
            created_at INTEGER NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL DEFAULT 0,
            last_used_at INTEGER NOT NULL DEFAULT 0,
            app_secret_enc TEXT NULL,
            daily_quota INTEGER NOT NULL DEFAULT 10000,
            app_rate_limit INTEGER NOT NULL DEFAULT 60,
            cors_origins TEXT NOT NULL DEFAULT \'\',
            public_read_enabled INTEGER NOT NULL DEFAULT 0,
            allow_anonymous_write INTEGER NOT NULL DEFAULT 0
        )',
        'CREATE TABLE api_apps (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL DEFAULT \'\',
            `app_key` VARCHAR(64) NOT NULL DEFAULT \'\',
            `app_secret` VARCHAR(128) NOT NULL DEFAULT \'\',
            `scope` TEXT,
            `rate_limit` INT NOT NULL DEFAULT 60,
            `status` TINYINT NOT NULL DEFAULT 1,
            `remark` VARCHAR(255) NOT NULL DEFAULT \'\',
            `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `last_used_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `app_secret_enc` TEXT NULL,
            `daily_quota` INT NOT NULL DEFAULT 10000,
            `app_rate_limit` INT NOT NULL DEFAULT 60,
            `cors_origins` VARCHAR(500) NOT NULL DEFAULT \'\',
            `public_read_enabled` TINYINT NOT NULL DEFAULT 0,
            `allow_anonymous_write` TINYINT NOT NULL DEFAULT 0,
            UNIQUE KEY `uk_api_apps_key` (`app_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $addColumn('api_apps', 'app_secret_enc',
        'ALTER TABLE ' . $t('api_apps') . ' ADD COLUMN app_secret_enc TEXT NULL',
        'ALTER TABLE `' . $t('api_apps') . '` ADD COLUMN `app_secret_enc` TEXT NULL');
    $addColumn('api_apps', 'daily_quota',
        'ALTER TABLE ' . $t('api_apps') . ' ADD COLUMN daily_quota INTEGER NOT NULL DEFAULT 10000',
        'ALTER TABLE `' . $t('api_apps') . '` ADD COLUMN `daily_quota` INT NOT NULL DEFAULT 10000');
    $addColumn('api_apps', 'app_rate_limit',
        'ALTER TABLE ' . $t('api_apps') . ' ADD COLUMN app_rate_limit INTEGER NOT NULL DEFAULT 60',
        'ALTER TABLE `' . $t('api_apps') . '` ADD COLUMN `app_rate_limit` INT NOT NULL DEFAULT 60');
    $addColumn('api_apps', 'cors_origins',
        "ALTER TABLE " . $t('api_apps') . " ADD COLUMN cors_origins TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE `" . $t('api_apps') . "` ADD COLUMN `cors_origins` VARCHAR(500) NOT NULL DEFAULT ''");
    $addColumn('api_apps', 'public_read_enabled',
        'ALTER TABLE ' . $t('api_apps') . ' ADD COLUMN public_read_enabled INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE `' . $t('api_apps') . '` ADD COLUMN `public_read_enabled` TINYINT NOT NULL DEFAULT 0');
    $addColumn('api_apps', 'allow_anonymous_write',
        'ALTER TABLE ' . $t('api_apps') . ' ADD COLUMN allow_anonymous_write INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE `' . $t('api_apps') . '` ADD COLUMN `allow_anonymous_write` TINYINT NOT NULL DEFAULT 0');

    $createTable('api_nonces',
        'CREATE TABLE api_nonces (app_key TEXT NOT NULL DEFAULT \'\', nonce TEXT NOT NULL DEFAULT \'\', ts INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (app_key, nonce))',
        'CREATE TABLE api_nonces (`app_key` VARCHAR(64) NOT NULL DEFAULT \'\', `nonce` VARCHAR(64) NOT NULL DEFAULT \'\', `ts` INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`app_key`, `nonce`), KEY `idx_api_nonces_ts` (`ts`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $createTable('api_call_logs',
        'CREATE TABLE api_call_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, request_id TEXT NOT NULL DEFAULT \'\', app_key TEXT NOT NULL DEFAULT \'\', route TEXT NOT NULL DEFAULT \'\', action TEXT NOT NULL DEFAULT \'\', scope TEXT NOT NULL DEFAULT \'\', member_id INTEGER NOT NULL DEFAULT 0, http_code INTEGER NOT NULL DEFAULT 0, latency_ms INTEGER NOT NULL DEFAULT 0, ip TEXT NOT NULL DEFAULT \'\', ua TEXT NOT NULL DEFAULT \'\', created_at INTEGER NOT NULL DEFAULT 0)',
        'CREATE TABLE api_call_logs (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `request_id` VARCHAR(36) NOT NULL DEFAULT \'\', `app_key` VARCHAR(64) NOT NULL DEFAULT \'\', `route` VARCHAR(255) NOT NULL DEFAULT \'\', `action` VARCHAR(64) NOT NULL DEFAULT \'\', `scope` VARCHAR(64) NOT NULL DEFAULT \'\', `member_id` INT UNSIGNED NOT NULL DEFAULT 0, `http_code` INT NOT NULL DEFAULT 0, `latency_ms` INT NOT NULL DEFAULT 0, `ip` VARCHAR(45) NOT NULL DEFAULT \'\', `ua` VARCHAR(255) NOT NULL DEFAULT \'\', `created_at` INT UNSIGNED NOT NULL DEFAULT 0, KEY `idx_api_call_logs_app` (`app_key`, `created_at`), KEY `idx_api_call_logs_time` (`created_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $createTable('member_login_logs',
        'CREATE TABLE member_login_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER NOT NULL DEFAULT 0, identity TEXT NOT NULL DEFAULT \'\', ip TEXT NOT NULL DEFAULT \'\', ua TEXT NOT NULL DEFAULT \'\', result TEXT NOT NULL DEFAULT \'\', reason TEXT NOT NULL DEFAULT \'\', created_at INTEGER NOT NULL DEFAULT 0)',
        'CREATE TABLE member_login_logs (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `member_id` INT UNSIGNED NOT NULL DEFAULT 0, `identity` VARCHAR(128) NOT NULL DEFAULT \'\', `ip` VARCHAR(45) NOT NULL DEFAULT \'\', `ua` VARCHAR(255) NOT NULL DEFAULT \'\', `result` VARCHAR(16) NOT NULL DEFAULT \'\', `reason` VARCHAR(64) NOT NULL DEFAULT \'\', `created_at` INT UNSIGNED NOT NULL DEFAULT 0, KEY `idx_login_logs_member` (`member_id`, `created_at`), KEY `idx_login_logs_time` (`created_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $createTable('member_tokens',
        'CREATE TABLE member_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER NOT NULL DEFAULT 0, app_key TEXT NOT NULL DEFAULT \'\', token_hash TEXT NOT NULL DEFAULT \'\', scopes TEXT NOT NULL DEFAULT \'\', auth_version INTEGER NOT NULL DEFAULT 1, security_epoch INTEGER NOT NULL DEFAULT 1, role_auth_version INTEGER NOT NULL DEFAULT 1, issued_at INTEGER NOT NULL DEFAULT 0, expires_at INTEGER NOT NULL DEFAULT 0, last_used_at INTEGER NOT NULL DEFAULT 0, revoked_at INTEGER NOT NULL DEFAULT 0, device_hint TEXT NOT NULL DEFAULT \'\')',
        'CREATE TABLE member_tokens (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `member_id` INT UNSIGNED NOT NULL DEFAULT 0, `app_key` VARCHAR(64) NOT NULL DEFAULT \'\', `token_hash` CHAR(64) NOT NULL DEFAULT \'\', `scopes` VARCHAR(255) NOT NULL DEFAULT \'\', `auth_version` INT NOT NULL DEFAULT 1, `security_epoch` INT NOT NULL DEFAULT 1, `role_auth_version` INT NOT NULL DEFAULT 1, `issued_at` INT UNSIGNED NOT NULL DEFAULT 0, `expires_at` INT UNSIGNED NOT NULL DEFAULT 0, `last_used_at` INT UNSIGNED NOT NULL DEFAULT 0, `revoked_at` INT UNSIGNED NOT NULL DEFAULT 0, `device_hint` VARCHAR(128) NOT NULL DEFAULT \'\', UNIQUE KEY `uk_member_tokens_hash` (`token_hash`), KEY `idx_member_tokens_member` (`member_id`, `revoked_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $createTable('api_idempotency',
        'CREATE TABLE api_idempotency (app_key TEXT NOT NULL DEFAULT \'\', idempotency_key TEXT NOT NULL DEFAULT \'\', scope_hash TEXT NOT NULL DEFAULT \'\', route TEXT NOT NULL DEFAULT \'\', member_id INTEGER NOT NULL DEFAULT 0, consent_version TEXT NOT NULL DEFAULT \'\', response_code INTEGER NOT NULL DEFAULT 200, response_body TEXT, created_at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (app_key, idempotency_key, scope_hash))',
        'CREATE TABLE api_idempotency (`app_key` VARCHAR(64) NOT NULL DEFAULT \'\', `idempotency_key` VARCHAR(96) NOT NULL DEFAULT \'\', `scope_hash` CHAR(40) NOT NULL DEFAULT \'\', `route` VARCHAR(250) NOT NULL DEFAULT \'\', `member_id` INT NOT NULL DEFAULT 0, `consent_version` VARCHAR(32) NOT NULL DEFAULT \'\', `response_code` INT NOT NULL DEFAULT 200, `response_body` TEXT, `created_at` INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`app_key`, `idempotency_key`, `scope_hash`), KEY `idx_api_idem_created` (`created_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $createTable('member_wechat_bindings',
        'CREATE TABLE member_wechat_bindings (id INTEGER PRIMARY KEY AUTOINCREMENT, channel TEXT NOT NULL DEFAULT \'\', openid TEXT NOT NULL DEFAULT \'\', unionid TEXT NOT NULL DEFAULT \'\', member_id INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0)',
        'CREATE TABLE member_wechat_bindings (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `channel` VARCHAR(16) NOT NULL DEFAULT \'\', `openid` VARCHAR(128) NOT NULL DEFAULT \'\', `unionid` VARCHAR(128) NOT NULL DEFAULT \'\', `member_id` INT UNSIGNED NOT NULL DEFAULT 0, `created_at` INT UNSIGNED NOT NULL DEFAULT 0, UNIQUE KEY `uk_wechat_channel_openid` (`channel`, `openid`), KEY `idx_wechat_unionid` (`unionid`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

 // 索引单独容错创建，旧库已有同名索引时跳过。
    $indexes = [
        ['api_apps', 'uk_api_apps_key', ['app_key'], true],
        ['member_tokens', 'uk_member_tokens_hash', ['token_hash'], true],
        ['member_tokens', 'idx_member_tokens_member', ['member_id', 'revoked_at'], false],
        ['member_wechat_bindings', 'uk_wechat_channel_openid', ['channel', 'openid'], true],
        ['member_wechat_bindings', 'idx_wechat_unionid', ['unionid'], false],
        ['api_nonces', 'idx_api_nonces_ts', ['ts'], false],
        ['api_call_logs', 'idx_api_call_logs_app', ['app_key', 'created_at'], false],
        ['api_call_logs', 'idx_api_call_logs_time', ['created_at'], false],
        ['api_idempotency', 'idx_api_idem_created', ['created_at'], false],
        ['member_login_logs', 'idx_login_logs_member', ['member_id', 'created_at'], false],
    ];
    foreach ($indexes as $idx) {
        $table = $t($idx[0]);
        if (!qbcms_up_table_exists($pdo, $dbType, $table)
            || qbcms_up_index_exists($pdo, $dbType, $table, $idx[1])) {
            continue;
        }
        try {
            $cols = [];
            foreach ($idx[2] as $col) {
                if (!qbcms_up_column_exists($pdo, $dbType, $table, $col)) {
                    continue 2;
                }
                $cols[] = $dbType === 'sqlite' ? $col : '`' . $col . '`';
            }
            $sql = 'CREATE ' . ($idx[3] ? 'UNIQUE ' : '') . 'INDEX '
                . ($dbType === 'sqlite' ? $idx[1] : '`' . $idx[1] . '`')
                . ' ON ' . ($dbType === 'sqlite' ? $table : '`' . $table . '`')
                . ' (' . implode(', ', $cols) . ')';
            $pdo->exec($sql);
            $report['actions'][] = 'created index ' . $idx[1];
        } catch (Throwable $e) {
 // 索引冲突/重复数据不阻断结构升级
        }
    }

 // 会员安全 epoch
    try {
        if (qbcms_up_table_exists($pdo, $dbType, $t('settings'))) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM ' . $t('settings') . ' WHERE name = ?');
            $st->execute(['member_security_epoch']);
            if ((int)$st->fetchColumn() === 0) {
                $st = $pdo->prepare('INSERT INTO ' . $t('settings') . ' (name, value, description) VALUES (?, ?, ?)');
                $st->execute(['member_security_epoch', '1', '会员会话与令牌全局安全版本']);
                $report['actions'][] = 'seeded settings.member_security_epoch';
            }
        }
    } catch (Throwable $e) {
        $report['errors'][] = 'seed member_security_epoch: ' . $e->getMessage();
    }

 // 发布自检：只覆盖代码不执行本脚本时，会员中心会因缺列 500。
    try {
        if (qbcms_up_table_exists($pdo, $dbType, $t('members'))
            && !qbcms_up_column_exists($pdo, $dbType, $t('members'), 'auth_version')) {
            $report['errors'][] = 'members.auth_version 缺失：必须先执行 2.0.0 结构升级，否则会员功能不可用';
        }
        if (!qbcms_up_table_exists($pdo, $dbType, $t('member_tokens'))) {
            $report['errors'][] = 'member_tokens 表缺失：必须先执行 2.0.0 结构升级';
        }
    } catch (Throwable $e) {
        $report['errors'][] = '2.0.0 结构自检失败: ' . $e->getMessage();
    }

    if (!empty($report['errors'])) {
        $report['ok'] = false;
    }
    return $report;
}
