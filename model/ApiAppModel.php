<?php
namespace model;

use qbcms\Core\Api\ApiGateway;
use qbcms\Core\Db\DDL;
use qbcms\Core\Model;
use qbcms\Core\Database;
use qbcms\Core\Log;
use qbcms\Core\SecretBox;

/**
 * 对外接口应用模型
 *
 * 承载「对外统一鉴权与接口限流」的两张自有表：
 * - {PREFIX}api_apps : 接口应用登记（app_key / app_secret / scope / rate_limit / status）
 * - {PREFIX}api_rate_limits : 限流计数（app_key + ip + 分钟桶 唯一）
 *
 * 设计约束（沿用框架既有约定）：
 * 1. 只增表、不改既有表结构，不引入按版本号执行的迁移脚本；
 * 2. 建表 DDL 内联双语法（SQLite / MySQL），由 ensureTable 幂等执行，
 * 与 Helper/Security.php 的 ensure_sensitive_word_hits_table 同构；
 * 3. 表名 / 列名一律走框架白名单校验（Database::insert/update 已内置）。
 */
class ApiAppModel extends Model
{
 /** @var string 不含前缀的表名 */
    protected $table = 'api_apps';

 /** @var bool 建表只在本进程内做一次 */
    private static $tableEnsured = false;

 // ================================================================
 // 建表（幂等）
 // ================================================================

 /**
 * 确保 interface 相关表存在（双语法内联 DDL，失败不抛出以免阻断站点）
 */
    public function ensureTable()
    {
        if (self::$tableEnsured) {
            return;
        }
        self::$tableEnsured = true;

        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';

        try {
            $apps = $this->db->table('api_apps');
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$apps} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `name` VARCHAR(100) NOT NULL DEFAULT '',
                    `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `app_secret` VARCHAR(128) NOT NULL DEFAULT '',
                    `scope` TEXT,
                    `rate_limit` INT NOT NULL DEFAULT 60,
                    `status` TINYINT NOT NULL DEFAULT 1,
                    `remark` VARCHAR(255) NOT NULL DEFAULT '',
                    `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `last_used_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    UNIQUE KEY `uk_api_apps_key` (`app_key`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$apps} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL DEFAULT '',
                    app_key TEXT NOT NULL DEFAULT '',
                    app_secret TEXT NOT NULL DEFAULT '',
                    scope TEXT,
                    rate_limit INTEGER NOT NULL DEFAULT 60,
                    status INTEGER NOT NULL DEFAULT 1,
                    remark TEXT NOT NULL DEFAULT '',
                    created_at INTEGER NOT NULL DEFAULT 0,
                    updated_at INTEGER NOT NULL DEFAULT 0,
                    last_used_at INTEGER NOT NULL DEFAULT 0
                )");
                try {
                    $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_api_apps_key ON {$apps} (app_key)");
                } catch (\Throwable $e) { /* 索引已存在可忽略 */ }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_apps failed: ' . $e->getMessage());
        }

        try {
            $limits = $this->db->table('api_rate_limits');
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$limits} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `ip` VARCHAR(45) NOT NULL DEFAULT '',
                    `window_start` INT UNSIGNED NOT NULL DEFAULT 0,
                    `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                    `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    UNIQUE KEY `uk_api_rate_bucket` (`app_key`, `ip`, `window_start`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$limits} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    app_key TEXT NOT NULL DEFAULT '',
                    ip TEXT NOT NULL DEFAULT '',
                    window_start INTEGER NOT NULL DEFAULT 0,
                    hits INTEGER NOT NULL DEFAULT 0,
                    updated_at INTEGER NOT NULL DEFAULT 0
                )");
                try {
                    $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_api_rate_bucket ON {$limits} (app_key, ip, window_start)");
                } catch (\Throwable $e) { /* 索引已存在可忽略 */ }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_rate_limits failed: ' . $e->getMessage());
        }

 // 增列、新建审计/nonce 表、存量密钥加密迁移、scope 默认拒绝迁移
        $this->ensureP0Schema();
        $this->migrateEmptyScopes();
 // 写入幂等表
        $this->ensureP2Schema();
    }

 /**
 * 幂等表（写入端点首响应落库，重复请求直接回放）
 *
 * 隔离维度：scope_hash = sha256(route|member_id) 前 40 位，参与主键与查询，
 * 保证同一 app_key（含空串）下不同端点、不同会员使用相同 Idempotency-Key
 * 时不会互相回放。route / member_id 仍保留明文列供审计排查，并做二次比对。
 */
    private function ensureP2Schema()
    {
        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';
        $table   = $this->db->table('api_idempotency');
        try {
            $this->migrateIdempotencyScope();
            $this->createIdempotencyTable($table, $isMysql);
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_idempotency failed: ' . $e->getMessage());
        }
    }

 /** 幂等隔离键：服务端计算的固定长度摘要（route + member_id） */
    public static function idempotencyScopeHash($route, $memberId)
    {
        return substr(hash('sha256', (string)$route . '|' . (int)$memberId), 0, 40);
    }

 /** 幂等表建表（新结构，幂等） */
    private function createIdempotencyTable($table, $isMysql)
    {
        if ($isMysql) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS {$table} (
                `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                `idempotency_key` VARCHAR(96) NOT NULL DEFAULT '',
                `scope_hash` CHAR(40) NOT NULL DEFAULT '',
                `route` VARCHAR(250) NOT NULL DEFAULT '',
                `member_id` INT NOT NULL DEFAULT 0,
                `consent_version` VARCHAR(32) NOT NULL DEFAULT '',
                `response_code` INT NOT NULL DEFAULT 200,
                `response_body` TEXT,
                `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`app_key`, `idempotency_key`, `scope_hash`),
                KEY `idx_api_idem_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $this->db->exec("CREATE TABLE IF NOT EXISTS {$table} (
                app_key TEXT NOT NULL DEFAULT '',
                idempotency_key TEXT NOT NULL DEFAULT '',
                scope_hash TEXT NOT NULL DEFAULT '',
                route TEXT NOT NULL DEFAULT '',
                member_id INTEGER NOT NULL DEFAULT 0,
                consent_version TEXT NOT NULL DEFAULT '',
                response_code INTEGER NOT NULL DEFAULT 200,
                response_body TEXT,
                created_at INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (app_key, idempotency_key, scope_hash)
            )");
            $this->db->exec("CREATE INDEX IF NOT EXISTS idx_api_idem_created ON {$table} (created_at)");
        }
    }

 /**
 * 旧幂等表（主键仅 app_key + idempotency_key）就地迁移为带 scope_hash 的新结构。
 * 逐行回插并补齐 scope_hash，保证迁移前后的幂等窗口不中断。
 */
    private function migrateIdempotencyScope()
    {
        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';
        $table   = $this->db->table('api_idempotency');
        $legacy  = $table . '_legacy';
        try {
            $cols = [];
            if ($isMysql) {
                foreach ($this->db->fetchAll("SHOW COLUMNS FROM {$table}") as $r) {
                    $cols[] = (string)($r['Field'] ?? '');
                }
            } else {
                foreach ($this->db->fetchAll('PRAGMA table_info(' . $table . ')') as $r) {
                    $cols[] = (string)($r['name'] ?? $r[1] ?? '');
                }
            }
            if ($cols === [] || in_array('scope_hash', $cols, true)) {
                return;
            }
            $rows = $this->db->fetchAll("SELECT * FROM {$table}");
 // 清理上次中断遗留的临时表
            $this->db->exec("DROP TABLE IF EXISTS {$legacy}");
            if ($isMysql) {
                $this->db->exec("RENAME TABLE {$table} TO {$legacy}");
            } else {
                $this->db->exec("ALTER TABLE {$table} RENAME TO {$legacy}");
            }
            $this->createIdempotencyTable($table, $isMysql);
            foreach ($rows as $r) {
                $route    = substr((string)($r['route'] ?? ''), 0, 250);
                $memberId = (int)($r['member_id'] ?? 0);
                $this->db->exec(
                    "INSERT INTO {$table} (app_key, idempotency_key, scope_hash, route, member_id, consent_version, response_code, response_body, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        (string)($r['app_key'] ?? ''),
                        (string)($r['idempotency_key'] ?? ''),
                        self::idempotencyScopeHash($route, $memberId),
                        $route,
                        $memberId,
                        substr((string)($r['consent_version'] ?? ''), 0, 32),
                        (int)($r['response_code'] ?? 200),
                        (string)($r['response_body'] ?? '{}'),
                        (int)($r['created_at'] ?? 0),
                    ]
                );
            }
            $this->db->exec("DROP TABLE IF EXISTS {$legacy}");
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] migrate api_idempotency scope failed: ' . $e->getMessage());
        }
    }

 /**
 * 增量表结构（幂等，兼容 SQLite / MySQL）
 */
    private function ensureP0Schema()
    {
        try {
            $ddl = new DDL();
            $cols = [
                'app_secret_enc'       => ['type' => 'textarea', 'nullable' => true, 'default' => null],
                'daily_quota'          => ['type' => 'int', 'nullable' => false, 'default' => 10000],
                'app_rate_limit'       => ['type' => 'int', 'nullable' => false, 'default' => 60],
                'cors_origins'         => ['type' => 'text', 'length' => 500, 'nullable' => false, 'default' => ''],
                'allow_anonymous_write'=> ['type' => 'int', 'nullable' => false, 'default' => 0],
            ];
            foreach ($cols as $name => $def) {
                $ddl->addColumn('api_apps', $name, $def);
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_apps columns failed: ' . $e->getMessage());
        }

        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';
        try {
            $nonces = $this->db->table('api_nonces');
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$nonces} (
                    `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `nonce` VARCHAR(64) NOT NULL DEFAULT '',
                    `ts` INT UNSIGNED NOT NULL DEFAULT 0,
                    PRIMARY KEY (`app_key`, `nonce`),
                    KEY `idx_api_nonces_ts` (`ts`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$nonces} (
                    app_key TEXT NOT NULL DEFAULT '',
                    nonce TEXT NOT NULL DEFAULT '',
                    ts INTEGER NOT NULL DEFAULT 0,
                    PRIMARY KEY (app_key, nonce)
                )");
                try {
                    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_api_nonces_ts ON {$nonces} (ts)");
                } catch (\Throwable $e) { /* 索引已存在可忽略 */ }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_nonces failed: ' . $e->getMessage());
        }

        try {
            $logs = $this->db->table('api_call_logs');
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$logs} (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `request_id` VARCHAR(36) NOT NULL DEFAULT '',
                    `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `route` VARCHAR(255) NOT NULL DEFAULT '',
                    `action` VARCHAR(64) NOT NULL DEFAULT '',
                    `scope` VARCHAR(64) NOT NULL DEFAULT '',
                    `member_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `http_code` INT NOT NULL DEFAULT 0,
                    `latency_ms` INT NOT NULL DEFAULT 0,
                    `ip` VARCHAR(45) NOT NULL DEFAULT '',
                    `ua` VARCHAR(255) NOT NULL DEFAULT '',
                    `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    KEY `idx_api_call_logs_app` (`app_key`, `created_at`),
                    KEY `idx_api_call_logs_time` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$logs} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    request_id TEXT NOT NULL DEFAULT '',
                    app_key TEXT NOT NULL DEFAULT '',
                    route TEXT NOT NULL DEFAULT '',
                    action TEXT NOT NULL DEFAULT '',
                    scope TEXT NOT NULL DEFAULT '',
                    member_id INTEGER NOT NULL DEFAULT 0,
                    http_code INTEGER NOT NULL DEFAULT 0,
                    latency_ms INTEGER NOT NULL DEFAULT 0,
                    ip TEXT NOT NULL DEFAULT '',
                    ua TEXT NOT NULL DEFAULT '',
                    created_at INTEGER NOT NULL DEFAULT 0
                )");
                try {
                    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_api_call_logs_app ON {$logs} (app_key, created_at)");
                } catch (\Throwable $e) { /* 索引已存在可忽略 */ }
                try {
                    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_api_call_logs_time ON {$logs} (created_at)");
                } catch (\Throwable $e) { /* 索引已存在可忽略 */ }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_call_logs failed: ' . $e->getMessage());
        }

        $this->migratePlainSecrets();
    }

 /**
 * 存量明文 app_secret 加密迁移（幂等）
 */
    private function migratePlainSecrets()
    {
        try {
            $rows = $this->db->fetchAll('SELECT id, app_secret, app_secret_enc FROM ' . $this->getTable());
            foreach ($rows as $row) {
                if ((string)($row['app_secret_enc'] ?? '') !== '') {
                    continue;
                }
                $plain = (string)($row['app_secret'] ?? '');
                if ($plain === '') {
                    continue;
                }
                $enc = SecretBox::encrypt($plain);
                $this->db->update('api_apps', [
                    'app_secret_enc' => $enc,
                    'app_secret'     => '',
                ], 'id = ?', [(int)$row['id']]);
                Log::record('api_app', 'secret_encrypt', (int)$row['id'], 'app_secret 加密落库');
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] migrate plain secrets failed: ' . $e->getMessage());
        }
    }

 /**
 * 存量应用 scope 默认拒绝迁移（幂等）
 *
 * 空 scope 或仅含裸 * 的旧应用，迁移为既有只读范围 content.read,stats.read；
 * 混合了合法 scope 与 * 的记录剥离 *。每次改动记录后台审计日志。
 */
    public function migrateEmptyScopes()
    {
        try {
            $rows = $this->db->fetchAll('SELECT id, name, scope FROM ' . $this->getTable());
 // 旧空 scope/裸 * 只回填只读范围，绝不因迁移自动获得写权限
            $fallback = 'content.read,stats.read';
            $legacyAll = implode(',', ApiGateway::ALLOWED_SCOPES);
            foreach ($rows as $row) {
                $raw = (string)($row['scope'] ?? '');
                $scopes = ApiGateway::parseScopes($raw);
 // 兼容既有版本自动迁移产生的全量 scope 串；只回退这一精确历史值。
                $dirty = (trim($raw) === '' || strpos($raw, '*') !== false || $raw === $legacyAll);
                if (!$dirty) {
                    continue;
                }
                $new = ($raw === $legacyAll || $scopes === []) ? $fallback : implode(',', $scopes);
                $this->db->update('api_apps', ['scope' => $new, 'updated_at' => time()], 'id = ?', [(int)$row['id']]);
                try {
                    Log::record('api_app', 'scope_migrate', (int)$row['id'], (string)$row['name'],
                        ['from' => $raw, 'to' => $new]);
                } catch (\Throwable $e) {
 // 审计写入失败不阻断迁移
                }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] migrate empty scopes failed: ' . $e->getMessage());
        }
    }

 // ================================================================
 // 应用登记 CRUD
 // ================================================================

 /**
 * 全部应用（按 id 倒序）
 * @return array
 */
    public function getAll()
    {
        
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->getTable() . ' ORDER BY id DESC'
        );
    }

 /**
 * 按主键查询（签名与基类 Model::findById($id, $fields = '*') 保持兼容）
 * @param int $id
 * @param string $fields
 * @return array|null
 */
    public function findById($id, $fields = '*')
    {
        
        $row = $this->find('id = ?', [(int)$id], $fields);
        return is_array($row) ? $this->decryptApp($row) : null;
    }

 /**
 * 按 app_key 查询（鉴权用）
 * @param string $appKey
 * @return array|null
 */
    public function findByKey($appKey)
    {
        
        $row = $this->db->fetch(
            'SELECT * FROM ' . $this->getTable() . ' WHERE app_key = ? LIMIT 1',
            [(string)$appKey]
        );
        return is_array($row) ? $this->decryptApp($row) : null;
    }

 /**
 * 解密应用密钥（兼容历史明文列）
 * @param array $row
 * @return array
 */
    public function decryptApp(array $row)
    {
        $enc = (string)($row['app_secret_enc'] ?? '');
        if ($enc !== '') {
            $row['app_secret'] = SecretBox::decrypt($enc);
        }
        return $row;
    }

 /**
 * 新增应用
 * @param array $data
 * @return int 新记录 id
 */
    public function createApp(array $data)
    {
        
        return (int)$this->db->insert('api_apps', $data);
    }

 /**
 * 更新应用
 * @param int $id
 * @param array $data
 * @return int 影响行数
 */
    public function updateApp($id, array $data)
    {
        
        return (int)$this->db->update('api_apps', $data, 'id = ?', [(int)$id]);
    }

 /**
 * 删除应用
 * @param int $id
 * @return int 影响行数
 */
    public function deleteApp($id)
    {
        
        return (int)$this->db->delete('api_apps', 'id = ?', [(int)$id]);
    }

 /**
 * 记录最近调用时间
 * @param string $appKey
 */
    public function touchLastUsed($appKey)
    {
        try {
            $this->db->update('api_apps', ['last_used_at' => time()], 'app_key = ?', [(string)$appKey]);
        } catch (\Throwable $e) {
 // 统计信息失败不影响主流程
        }
    }

 /**
 * 生成随机 app_key / app_secret 对
 * @return array ['app_key' => string, 'app_secret' => string]
 */
    public static function generateCredentials()
    {
        return [
            'app_key'    => 'qb' . bin2hex(random_bytes(8)),
            'app_secret' => bin2hex(random_bytes(24)),
        ];
    }

 // ================================================================
 // 限流（分钟桶计数）
 // ================================================================

 /**
 * 命中一次限流桶并返回判定结果
 *
 * 并发策略：先 UPDATE 自增，影响行数为 0 说明桶不存在，则 INSERT；
 * INSERT 撞唯一索引（并发）时退化为再次 UPDATE，保证计数不丢。
 *
 * @param string $appKey 应用 key
 * @param string $ip 客户端 IP
 * @param int $limit 每窗口允许次数
 * @param int $window 窗口长度（秒），默认 60
 * @return array ['allowed' => bool, 'hits' => int, 'limit' => int, 'remaining' => int, 'retry_after' => int]
 */
    public function hitRate($appKey, $ip, $limit, $window = 60)
    {
        return $this->hitBucket((string)$appKey, $ip, $limit, $window);
    }

 /**
 * 只读查询当前窗口命中次数（不自增）
 * @param string $bucketKey
 * @param string $ip
 * @param int $window
 * @return int
 */
    public function peekBucket($bucketKey, $ip, $window = 60)
    {
        
        $bucket = intdiv(time(), max(1, (int)$window)) * max(1, (int)$window);
        $row = $this->db->fetch(
            'SELECT hits FROM ' . $this->db->table('api_rate_limits')
            . ' WHERE app_key = ? AND ip = ? AND window_start = ? LIMIT 1',
            [(string)$bucketKey, (string)$ip, $bucket]
        );
        return $row ? (int)$row['hits'] : 0;
    }

 /**
 * 通用限流桶（复用 api_rate_limits，按 bucketKey + ip + 时间窗唯一）
 *
 * @param string $bucketKey 如 app_key、'__auth_fail__'
 * @param string $ip 客户端 IP；按应用全局维度时传空串
 * @param int $limit 窗口内允许次数
 * @param int $window 窗口长度（秒）
 * @return array
 */
    public function hitBucket($bucketKey, $ip, $limit, $window = 60)
    {
        
        $table  = $this->db->table('api_rate_limits');
        $appKey = (string)$bucketKey;
        $now    = time();
        $window = max(1, (int)$window);
        $limit  = max(0, (int)$limit);
        $bucket = intdiv($now, $window) * $window;

        $affected = (int)$this->db->exec(
            "UPDATE {$table} SET hits = hits + 1, updated_at = ? WHERE app_key = ? AND ip = ? AND window_start = ?",
            [$now, (string)$appKey, (string)$ip, $bucket]
        );
        if ($affected === 0) {
            try {
                $this->db->exec(
                    "INSERT INTO {$table} (app_key, ip, window_start, hits, updated_at) VALUES (?, ?, ?, 1, ?)",
                    [(string)$appKey, (string)$ip, $bucket, $now]
                );
            } catch (\Throwable $e) {
 // 并发下唯一约束冲突：退化为自增
                $this->db->exec(
                    "UPDATE {$table} SET hits = hits + 1, updated_at = ? WHERE app_key = ? AND ip = ? AND window_start = ?",
                    [$now, (string)$appKey, (string)$ip, $bucket]
                );
            }
        }

        $row   = $this->db->fetch(
            "SELECT hits FROM {$table} WHERE app_key = ? AND ip = ? AND window_start = ? LIMIT 1",
            [(string)$appKey, (string)$ip, $bucket]
        );
        $hits  = $row ? (int)$row['hits'] : 1;
        $retry = max(0, ($bucket + $window) - $now);

 // 概率性清理过期桶（1/50 请求触发一次），避免表无限增长
        if (random_int(1, 50) === 1) {
            try {
                $this->db->exec("DELETE FROM {$table} WHERE window_start < ?", [$now - ($window * 10)]);
            } catch (\Throwable $e) { /* 清理失败可忽略 */ }
        }

        return [
            'allowed'     => $hits <= $limit,
            'hits'        => $hits,
            'limit'       => $limit,
            'remaining'   => max(0, $limit - $hits),
            'retry_after' => $retry,
        ];
    }

 /**
 * 消费一次性 nonce（防重放）
 *
 * @param string $appKey
 * @param string $nonce
 * @param int $ts
 * @return bool|null true=首次使用；false=重复；null=存储异常
 */
    public function consumeNonce($appKey, $nonce, $ts)
    {
        
        $table = $this->db->table('api_nonces');
        try {
            $this->db->exec(
                "INSERT INTO {$table} (app_key, nonce, ts) VALUES (?, ?, ?)",
                [(string)$appKey, (string)$nonce, (int)$ts]
            );
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                return false;
            }
            error_log('[QBCMS ApiApp] nonce store failed: ' . $e->getMessage());
            return null;
        }
 // 概率惰性清理（1/50），避免每次请求全表 DELETE
        if (random_int(1, 50) === 1) {
            try {
                $this->db->exec("DELETE FROM {$table} WHERE ts < ?", [time() - 600]);
            } catch (\Throwable $e) { /* 清理失败可忽略 */ }
        }
        return true;
    }

 /** 判断异常是否为唯一键冲突（兼容 SQLite / MySQL） */
    private function isDuplicateKey(\Throwable $e)
    {
        $code = (string)$e->getCode();
        $driverCode = 0;
        if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
            $driverCode = (int)$e->errorInfo[1];
        }
        if ($code === '23000' || $driverCode === 1062 || $driverCode === 19) {
            return true;
        }
        $msg = strtolower($e->getMessage());
        return strpos($msg, 'unique') !== false || strpos($msg, 'duplicate') !== false;
    }

 /**
 * 写入 API 调用审计日志
 * @param array $data
 */
    public function logCall(array $data)
    {
        try {
            
            $row = [
                'request_id' => (string)($data['request_id'] ?? ''),
                'app_key'    => (string)($data['app_key'] ?? ''),
                'route'      => substr((string)($data['route'] ?? ''), 0, 250),
                'action'     => substr((string)($data['action'] ?? ''), 0, 60),
                'scope'      => substr((string)($data['scope'] ?? ''), 0, 60),
                'member_id'  => (int)($data['member_id'] ?? 0),
                'http_code'  => (int)($data['http_code'] ?? 0),
                'latency_ms' => (int)($data['latency_ms'] ?? 0),
                'ip'         => substr((string)($data['ip'] ?? ''), 0, 45),
                'ua'         => substr((string)($data['ua'] ?? ''), 0, 250),
                'created_at' => time(),
            ];
            $this->db->insert('api_call_logs', $row);
            if (random_int(1, 200) === 1) {
                $this->db->exec('DELETE FROM ' . $this->db->table('api_call_logs') . ' WHERE created_at < ?', [time() - 90 * 86400]);
            }
        } catch (\Throwable $e) {
 // 审计失败不影响主流程
        }
    }

 /**
 * 读取幂等首响应（按 app_key + key + 端点/会员隔离维度）
 *
 * @param string $appKey
 * @param string $key
 * @param string|null $route 传入时按隔离键精确查询；null 保持旧口径（仅兼容内部工具）
 * @param int $memberId 会员 ID，0=匿名
 * @return array|null
 */
    public function getIdempotency($appKey, $key, $route = null, $memberId = 0)
    {
        
        $table = $this->db->table('api_idempotency');
        try {
            $where  = 'app_key = ? AND idempotency_key = ?';
            $params = [(string)$appKey, (string)$key];
            if ($route !== null) {
                $where .= ' AND scope_hash = ?';
                $params[] = self::idempotencyScopeHash((string)$route, (int)$memberId);
            }
            $row = $this->db->fetch("SELECT * FROM {$table} WHERE {$where} LIMIT 1", $params);
 // 二次比对明文维度，杜绝哈希碰撞或旧数据导致的跨端点/跨会员回放
            if ($row && $route !== null
                && ((string)($row['route'] ?? '') !== (string)$route
                    || (int)($row['member_id'] ?? 0) !== (int)$memberId)) {
                return null;
            }
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

 /**
 * 原子预占幂等键：先写 response_code=0 的占位行，完成后再更新首响应。
 * 并发请求撞主键时返回 pending，避免两个请求都执行业务。
 *
 * @return array{state:string,row?:array}
 */
    public function reserveIdempotency(array $data)
    {
        
        $route    = substr((string)($data['route'] ?? ''), 0, 250);
        $memberId = (int)($data['member_id'] ?? 0);
        $appKey   = substr((string)($data['app_key'] ?? ''), 0, 64);
        $key      = substr((string)($data['idempotency_key'] ?? ''), 0, 96);
        try {
            $this->db->insert('api_idempotency', [
                'app_key'          => $appKey,
                'idempotency_key'  => $key,
                'scope_hash'       => self::idempotencyScopeHash($route, $memberId),
                'route'            => $route,
                'member_id'        => $memberId,
                'consent_version'  => substr((string)($data['consent_version'] ?? ''), 0, 32),
                'response_code'    => 0,
                'response_body'    => '',
                'created_at'       => time(),
            ]);
            return ['state' => 'reserved'];
        } catch (\Throwable $e) {
            if (!$this->isDuplicateKey($e)) {
                error_log('[QBCMS ApiApp] idempotency reserve failed: ' . $e->getMessage());
                return ['state' => 'error'];
            }
            $row = $this->getIdempotency($appKey, $key, $route, $memberId);
            if (!$row) {
                return ['state' => 'error'];
            }
            if ((int)($row['response_code'] ?? 0) === 0) {
                return ['state' => 'pending'];
            }
            return ['state' => 'completed', 'row' => $row];
        }
    }

 /** 释放未完成的幂等占位（业务失败/请求中断时） */
    public function releaseIdempotency($appKey, $key, $route, $memberId)
    {
        try {
            $this->db->exec(
                'DELETE FROM ' . $this->db->table('api_idempotency')
                . ' WHERE app_key = ? AND idempotency_key = ? AND scope_hash = ? AND response_code = 0',
                [
                    (string)$appKey,
                    (string)$key,
                    self::idempotencyScopeHash((string)$route, (int)$memberId),
                ]
            );
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

 /**
 * 保存幂等首响应；先 UPDATE 已预占行，旧调用/迁移场景再回退 INSERT。
 * @param array $data
 * @return bool
 */
    public function saveIdempotency(array $data)
    {
        
        $route    = substr((string)($data['route'] ?? ''), 0, 250);
        $memberId = (int)($data['member_id'] ?? 0);
        $appKey   = substr((string)($data['app_key'] ?? ''), 0, 64);
        $key      = substr((string)($data['idempotency_key'] ?? ''), 0, 96);
        $hash     = self::idempotencyScopeHash($route, $memberId);
        $code     = (int)($data['response_code'] ?? 200);
        $body     = (string)($data['response_body'] ?? '{}');
        try {
            $affected = (int)$this->db->exec(
                'UPDATE ' . $this->db->table('api_idempotency')
                . ' SET consent_version = ?, response_code = ?, response_body = ?, created_at = ?'
                . ' WHERE app_key = ? AND idempotency_key = ? AND scope_hash = ?',
                [
                    substr((string)($data['consent_version'] ?? ''), 0, 32),
                    $code,
                    $body,
                    time(),
                    $appKey,
                    $key,
                    $hash,
                ]
            );
            if ($affected === 0) {
                $this->db->insert('api_idempotency', [
                    'app_key'         => $appKey,
                    'idempotency_key' => $key,
                    'scope_hash'      => $hash,
                    'route'           => $route,
                    'member_id'       => $memberId,
                    'consent_version' => substr((string)($data['consent_version'] ?? ''), 0, 32),
                    'response_code'   => $code,
                    'response_body'   => $body,
                    'created_at'      => time(),
                ]);
            }
        } catch (\Throwable $e) {
            return false;
        }
 // 概率惰性清理（1/100），保留 7 天
        if (random_int(1, 100) === 1) {
            try {
                $this->db->exec(
                    'DELETE FROM ' . $this->db->table('api_idempotency') . ' WHERE created_at < ?',
                    [time() - 7 * 86400]
                );
            } catch (\Throwable $e) { /* 清理失败可忽略 */ }
        }
        return true;
    }
}