<?php
/**
 * MemberTokenService - 不透明会员 Bearer Token
 *
 * 设计约束：
 * - Token 明文只在签发时返回一次，库中仅存 hash('sha256', $plain)；
 * - 角色、禁用状态、权限每次请求实时查库，不从 Token 载荷读取；
 * - 三重版本校验：members.auth_version、member_roles.auth_version、
 * 全局 member_security_epoch，任一不一致即令牌失效；
 * - 改密 / 禁用 / 改角色 / 改角色权限均复用 已落地的
 * MemberModel::bumpAuthVersion 与 member_security_epoch_bump，无需额外挂钩。
 *
 * @package qbcms\Core\Auth
 */
namespace qbcms\Core\Auth;

use qbcms\Core\Database;

class MemberTokenService
{
    const TABLE       = 'member_tokens';
    const DEFAULT_TTL = 7200;     // 2 小时
    const MAX_TTL     = 604800;   // 7 天

 /** @var Database */
    private $db;

 /** @var bool 进程内幂等标记 */
    private static $ensured = false;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->ensureTable();
    }

 /** 明文令牌 → 哈希（唯一落库形态） */
    public static function hashToken($plain)
    {
        return hash('sha256', (string)$plain);
    }

 /** 幂等建表（兼容 SQLite / MySQL，沿用 ApiAppModel 的建表风格） */
    public function ensureTable()
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';
        $table   = $this->db->table(self::TABLE);
        try {
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$table} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `member_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `token_hash` CHAR(64) NOT NULL DEFAULT '',
                    `scopes` VARCHAR(255) NOT NULL DEFAULT '',
                    `auth_version` INT NOT NULL DEFAULT 1,
                    `security_epoch` INT NOT NULL DEFAULT 1,
                    `role_auth_version` INT NOT NULL DEFAULT 1,
                    `issued_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `expires_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `last_used_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `revoked_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `device_hint` VARCHAR(128) NOT NULL DEFAULT '',
                    UNIQUE KEY `uk_member_tokens_hash` (`token_hash`),
                    KEY `idx_member_tokens_member` (`member_id`, `revoked_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$table} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    member_id INTEGER NOT NULL DEFAULT 0,
                    app_key TEXT NOT NULL DEFAULT '',
                    token_hash TEXT NOT NULL DEFAULT '',
                    scopes TEXT NOT NULL DEFAULT '',
                    auth_version INTEGER NOT NULL DEFAULT 1,
                    security_epoch INTEGER NOT NULL DEFAULT 1,
                    role_auth_version INTEGER NOT NULL DEFAULT 1,
                    issued_at INTEGER NOT NULL DEFAULT 0,
                    expires_at INTEGER NOT NULL DEFAULT 0,
                    last_used_at INTEGER NOT NULL DEFAULT 0,
                    revoked_at INTEGER NOT NULL DEFAULT 0,
                    device_hint TEXT NOT NULL DEFAULT ''
                )");
                $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_member_tokens_hash ON {$table} (token_hash)");
                $this->db->exec("CREATE INDEX IF NOT EXISTS idx_member_tokens_member ON {$table} (member_id, revoked_at)");
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS MemberToken] ensure table failed: ' . $e->getMessage());
        }
    }

 /**
 * 当前令牌应绑定的版本上下文（签发时冻结，校验时逐项比对实时值）
 * @param int $memberId
 * @return array{auth_version:int,security_epoch:int,role_auth_version:int,role_id:int}
 */
    public function versionContext($memberId)
    {
        $memberId = (int)$memberId;
        $member   = $this->db->fetch(
            'SELECT id, auth_version, role_id FROM ' . $this->db->table('members') . ' WHERE id = ?',
            [$memberId]
        );
        if (!$member) {
            return ['auth_version' => 0, 'security_epoch' => 0, 'role_auth_version' => 0, 'role_id' => 0];
        }
        $roleVersion = 0;
        $roleId      = (int)($member['role_id'] ?? 0);
        if ($roleId > 0) {
            try {
                $roleVersion = (int)$this->db->fetchColumn(
                    'SELECT auth_version FROM ' . $this->db->table('member_roles') . ' WHERE id = ?',
                    [$roleId]
                );
            } catch (\Throwable $e) {
                $roleVersion = 0;
            }
        }
        $epoch = function_exists('member_security_epoch') ? (int)member_security_epoch() : 1;
        return [
            'auth_version'      => (int)($member['auth_version'] ?? 1),
            'security_epoch'    => $epoch,
            'role_auth_version' => $roleVersion,
            'role_id'           => $roleId,
        ];
    }

 /**
 * 签发票据
 * @param int $memberId
 * @param string $appKey 公开 app_key（客户端凭据，不加密、不参与签名）
 * @param array $options ttl / scopes / device_hint
 * @return array{token:string,expires_at:int,issued_at:int}
 */
    public function issue($memberId, $appKey = '', array $options = [])
    {
        $memberId = (int)$memberId;
        $ctx      = $this->versionContext($memberId);
        if ($ctx['auth_version'] <= 0) {
            return ['token' => '', 'expires_at' => 0, 'issued_at' => 0];
        }
        $now  = time();
        $ttl  = (int)($options['ttl'] ?? self::DEFAULT_TTL);
        $ttl  = max(60, min(self::MAX_TTL, $ttl));
        $plain = bin2hex(random_bytes(32));
        $scopes = isset($options['scopes']) ? (array)$options['scopes'] : ['member.read'];

        $this->db->insert(self::TABLE, [
            'member_id'        => $memberId,
            'app_key'          => substr((string)$appKey, 0, 64),
            'token_hash'       => self::hashToken($plain),
            'scopes'           => substr(implode(',', $scopes), 0, 255),
            'auth_version'     => $ctx['auth_version'],
            'security_epoch'   => $ctx['security_epoch'],
            'role_auth_version'=> $ctx['role_auth_version'],
            'issued_at'        => $now,
            'expires_at'       => $now + $ttl,
            'last_used_at'     => 0,
            'revoked_at'       => 0,
            'device_hint'      => substr((string)($options['device_hint'] ?? ''), 0, 128),
        ]);

 // 概率惰性清理：避免每次签发都 DELETE 全表
        if (random_int(1, 50) === 1) {
            try {
                $this->db->exec(
                    'DELETE FROM ' . $this->db->table(self::TABLE) . ' WHERE expires_at < ? AND expires_at > 0',
                    [$now - 86400]
                );
            } catch (\Throwable $e) { /* 清理失败不影响签发 */ }
        }

        return ['token' => $plain, 'expires_at' => $now + $ttl, 'issued_at' => $now];
    }

 /**
 * 校验令牌并返回实时会员上下文
 *
 * 依次比对：哈希命中 → 未撤销 → 未过期 → app_key 一致 → 会员 status=1 且未注销
 * → members.auth_version → member_security_epoch → member_roles.auth_version。
 *
 * @param string $plain 明文令牌
 * @param string $appKey 请求附带的 X-App-Key；空串表示不校验绑定
 * @return array|null 失败返回 null；成功返回 member / role_id / permissions / scopes 等
 */
    public function resolve($plain, $appKey = '')
    {
        $plain = (string)$plain;
        if (!preg_match('/^[a-f0-9]{64}$/', $plain)) {
            return null;
        }
        $table = $this->db->table(self::TABLE);
        $row   = $this->db->fetch('SELECT * FROM ' . $table . ' WHERE token_hash = ? LIMIT 1', [self::hashToken($plain)]);
        if (!$row) {
            return null;
        }
        $now = time();
        if ((int)($row['revoked_at'] ?? 0) > 0 || (int)($row['expires_at'] ?? 0) <= $now) {
            return null;
        }
        if ($appKey !== '' && (string)$row['app_key'] !== (string)$appKey) {
            return null;
        }

        $memberId = (int)$row['member_id'];
        $member   = $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('members') . ' WHERE id = ? LIMIT 1',
            [$memberId]
        );
        if (!$member || (int)($member['status'] ?? 0) !== 1 || (int)($member['deleted_at'] ?? 0) > 0) {
            return null;
        }
        if ((int)$row['auth_version'] !== (int)($member['auth_version'] ?? 1)) {
            return null;
        }
        $epoch = function_exists('member_security_epoch') ? (int)member_security_epoch() : 1;
        if ((int)$row['security_epoch'] !== $epoch) {
            return null;
        }

        $roleId      = (int)($member['role_id'] ?? 0);
        $roleVersion = 0;
        $permissions = [];
        $roleName    = '';
        if ($roleId > 0) {
            $role = $this->db->fetch(
                'SELECT * FROM ' . $this->db->table('member_roles') . ' WHERE id = ? LIMIT 1',
                [$roleId]
            );
            if ($role) {
                $roleVersion = (int)($role['auth_version'] ?? 0);
                $roleName    = (string)($role['name'] ?? '');
                if (class_exists('\model\MemberRoleModel')) {
                    $permissions = \model\MemberRoleModel::parsePermissions($role['permissions'] ?? '');
                }
            }
        }
        if ((int)$row['role_auth_version'] !== $roleVersion) {
            return null;
        }

 // 惰性更新 last_used_at（1/10 概率，降低 SQLite 写压力）
        if (random_int(1, 10) === 1) {
            try {
                $this->db->exec('UPDATE ' . $table . ' SET last_used_at = ? WHERE id = ?', [$now, (int)$row['id']]);
            } catch (\Throwable $e) { /* 审计字段失败不阻断 */ }
        }

        unset($member['password']);
        return [
            'member'      => $member,
            'member_id'   => $memberId,
            'role_id'     => $roleId,
            'role_name'   => $roleName,
            'permissions' => $permissions,
            'scopes'      => array_values(array_filter(explode(',', (string)($row['scopes'] ?? '')), 'strlen')),
            'app_key'     => (string)$row['app_key'],
            'token_id'    => (int)$row['id'],
            'expires_at'  => (int)$row['expires_at'],
        ];
    }

 /** 吊销单个令牌（入参为明文；明文本身也是 64 位 hex，不可与哈希混淆） */
    public function revoke($plain)
    {
        $hash = self::hashToken($plain);
        try {
            $this->db->exec(
                'UPDATE ' . $this->db->table(self::TABLE) . ' SET revoked_at = ? WHERE token_hash = ? AND revoked_at = 0',
                [time(), $hash]
            );
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

 /** 吊销某会员全部令牌（改密、禁用、注销时可用） */
    public function revokeMember($memberId)
    {
        try {
            $this->db->exec(
                'UPDATE ' . $this->db->table(self::TABLE) . ' SET revoked_at = ? WHERE member_id = ? AND revoked_at = 0',
                [time(), (int)$memberId]
            );
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
