<?php
namespace model;

use qbcms\Core\Db\DDL;
use qbcms\Core\Model;

/**
 * 会员模型
 * 管理注册会员的注册、登录、资料、投稿栏目权限等
 */
class MemberModel extends Model
{
    protected $table = 'members';

 /** @var bool 每进程仅执行一次结构迁移 */
    private static $schemaEnsured = false;

    public function __construct()
    {
        parent::__construct();
 // 结构迁移由安装/升级流程显式执行，避免会员相关每个请求都跑 DDL 与全表 UPDATE。
    }

 /**
 * 会员表结构增量迁移（幂等，兼容 SQLite / MySQL）
 */
    public function ensureMemberSchema()
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;
        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';

        try {
            $ddl = new DDL();
            if (!$ddl->hasTable('members')) {
                return; // 安装前尚未建表，跳过迁移
            }
            $memberCols = [
                'auth_version'      => ['type' => 'int', 'nullable' => false, 'default' => 1],
                'email_verified_at' => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'phone_verified_at' => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'pending_email'     => ['type' => 'text', 'nullable' => true, 'default' => null],
                'pending_phone'     => ['type' => 'text', 'nullable' => true, 'default' => null],
                'consent_version'   => ['type' => 'text', 'nullable' => false, 'default' => ''],
                'consent_at'        => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'consent_ip'        => ['type' => 'text', 'nullable' => false, 'default' => ''],
                'deleted_at'        => ['type' => 'int', 'nullable' => false, 'default' => 0],
            ];
            foreach ($memberCols as $name => $def) {
                $ddl->addColumn('members', $name, $def);
            }
            $roleCols = [
                'auth_version' => ['type' => 'int', 'nullable' => false, 'default' => 1],
                'entitlements' => ['type' => 'textarea', 'nullable' => true, 'default' => null],
            ];
            foreach ($roleCols as $name => $def) {
                $ddl->addColumn('member_roles', $name, $def);
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS Member] ensure columns failed: ' . $e->getMessage());
        }

 // 空邮箱/手机统一存 NULL，保证唯一索引可生效
        try {
            $table = $this->getTable();
            $this->db->exec("UPDATE {$table} SET email = NULL WHERE email = ''");
            $this->db->exec("UPDATE {$table} SET phone = NULL WHERE phone = ''");
        } catch (\Throwable $e) {
            error_log('[QBCMS Member] normalize empty identity failed: ' . $e->getMessage());
        }

 // 唯一索引：MySQL 允许多个 NULL；SQLite 建部分唯一索引
        try {
            $table = $this->getTable();
            if ($isMysql) {
 // MySQL 不支持 CREATE UNIQUE INDEX IF NOT EXISTS；索引已存在或存量重复均忽略
                try {
                    $this->db->exec("CREATE UNIQUE INDEX uk_members_email ON {$table} (email)");
                } catch (\Throwable $e) { /* 索引已存在或存在重复值 */ }
                try {
                    $this->db->exec("CREATE UNIQUE INDEX uk_members_phone ON {$table} (phone)");
                } catch (\Throwable $e) { /* 索引已存在或存在重复值 */ }
            } else {
                $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_members_email ON {$table} (email) WHERE email IS NOT NULL AND email != ''");
                $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_members_phone ON {$table} (phone) WHERE phone IS NOT NULL AND phone != ''");
            }
        } catch (\Throwable $e) {
 // 存量重复数据会导致建索引失败：保留应用层唯一校验，不强行改动已有账号
            error_log('[QBCMS Member] create unique index skipped: ' . $e->getMessage());
        }

        try {
            $logs = $this->db->table('member_login_logs');
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$logs} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `member_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `identity` VARCHAR(128) NOT NULL DEFAULT '',
                    `ip` VARCHAR(45) NOT NULL DEFAULT '',
                    `ua` VARCHAR(255) NOT NULL DEFAULT '',
                    `result` VARCHAR(16) NOT NULL DEFAULT '',
                    `reason` VARCHAR(64) NOT NULL DEFAULT '',
                    `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    KEY `idx_login_logs_member` (`member_id`, `created_at`),
                    KEY `idx_login_logs_time` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$logs} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    member_id INTEGER NOT NULL DEFAULT 0,
                    identity TEXT NOT NULL DEFAULT '',
                    ip TEXT NOT NULL DEFAULT '',
                    ua TEXT NOT NULL DEFAULT '',
                    result TEXT NOT NULL DEFAULT '',
                    reason TEXT NOT NULL DEFAULT '',
                    created_at INTEGER NOT NULL DEFAULT 0
                )");
                try {
                    $this->db->exec("CREATE INDEX IF NOT EXISTS idx_login_logs_member ON {$logs} (member_id, created_at)");
                } catch (\Throwable $e) { /* 索引已存在 */ }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS Member] ensure member_login_logs failed: ' . $e->getMessage());
        }
    }

 /**
 * 归一化邮箱：空值返回 null，非空转小写
 * @param mixed $email
 * @return string|null
 */
    public static function normalizeEmail($email)
    {
        $email = strtolower(trim((string)$email));
        return $email === '' ? null : $email;
    }

 /**
 * 归一化手机号：空值返回 null，非空调用 Sms::normalizePhone
 * @param mixed $phone
 * @return string|null
 */
    public static function normalizePhone($phone)
    {
        $phone = trim((string)$phone);
        if ($phone === '') {
            return null;
        }
        if (class_exists('\qbcms\Core\Sms')) {
            $phone = \qbcms\Core\Sms::normalizePhone($phone);
        }
        return $phone === '' ? null : $phone;
    }

 /**
 * 邮箱/手机号格式与唯一性校验
 * @param string|null $email
 * @param string|null $phone
 * @param int $excludeId 排除的会员 ID（编辑自身）
 * @return array [success: bool, message: string]
 */
    public function validateIdentity($email, $phone, $excludeId = 0)
    {
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => '邮箱格式不正确'];
        }
        if ($phone !== null && !preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return ['success' => false, 'message' => '手机号格式不正确'];
        }
        $excludeId = (int)$excludeId;
        if ($email !== null) {
            $sql = 'SELECT id FROM ' . $this->getTable() . ' WHERE email = ?';
            $params = [$email];
            if ($excludeId > 0) {
                $sql .= ' AND id != ?';
                $params[] = $excludeId;
            }
            if ($this->db->fetch($sql, $params)) {
                return ['success' => false, 'message' => '该邮箱已被其他账号使用'];
            }
        }
        if ($phone !== null) {
            $sql = 'SELECT id FROM ' . $this->getTable() . ' WHERE phone = ?';
            $params = [$phone];
            if ($excludeId > 0) {
                $sql .= ' AND id != ?';
                $params[] = $excludeId;
            }
            if ($this->db->fetch($sql, $params)) {
                return ['success' => false, 'message' => '该手机号已被其他账号使用'];
            }
        }
        return ['success' => true, 'message' => ''];
    }

 /**
 * 递增会员认证版本（改角色/状态/密码/换绑后立即失效旧会话与 Token）
 * @param int $memberId
 */
    public function bumpAuthVersion($memberId)
    {
        try {
            $this->db->exec(
                'UPDATE ' . $this->getTable() . ' SET auth_version = auth_version + 1 WHERE id = ?',
                [(int)$memberId]
            );
        } catch (\Throwable $e) {
            error_log('[QBCMS Member] bump auth_version failed: ' . $e->getMessage());
        }
    }

 /**
 * 记录会员登录审计日志
 * @param int $memberId
 * @param string $identity
 * @param string $result success | fail
 * @param string $reason
 */
    public function logLogin($memberId, $identity, $result, $reason = '')
    {
        try {
            $this->db->insert('member_login_logs', [
                'member_id'  => (int)$memberId,
                'identity'   => substr((string)$identity, 0, 128),
                'ip'         => substr((string)(function_exists('get_client_ip') ? get_client_ip() : ''), 0, 45),
                'ua'         => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                'result'     => (string)$result,
                'reason'     => substr((string)$reason, 0, 64),
                'created_at' => time(),
            ]);
        } catch (\Throwable $e) {
            error_log('[QBCMS Member] log login failed: ' . $e->getMessage());
        }
    }

 /**
 * 注册会员
 * @param array $data [username, password(明文), email, phone, display_name]
 * @return array [success: bool, message: string, id: int]
 */
    public function register($data) {
        $username = trim($data['username'] ?? '');
        $password = $data['password'] ?? '';
        $email = self::normalizeEmail($data['email'] ?? '');
        $phone = self::normalizePhone($data['phone'] ?? '');
        $displayName = trim($data['display_name'] ?? '');

        if (empty($username)) {
            return ['success' => false, 'message' => '用户名不能为空'];
        }
        if (mb_strlen($username) < 3 || mb_strlen($username) > 30) {
            return ['success' => false, 'message' => '用户名长度需在 3-30 个字符之间'];
        }
        if (empty($password) || strlen($password) < 6) {
            return ['success' => false, 'message' => '密码至少 6 位'];
        }

 // 检查用户名是否已存在
        $exists = $this->find('username = ?', [$username]);
        if ($exists) {
 // 模糊提示，防止用户名枚举
            return ['success' => false, 'message' => '用户名或邮箱已被使用'];
        }

 // 邮箱/手机号格式与唯一校验（与数据库唯一索引同口径）；注册时邮箱冲突用模糊提示防枚举
        $identityCheck = $this->validateIdentity($email, $phone, 0);
        if (!$identityCheck['success']) {
            $msg = $identityCheck['message'];
            if ($msg === '该邮箱已被其他账号使用') {
                $msg = '用户名或邮箱已被使用';
            }
            return ['success' => false, 'message' => $msg];
        }

        $displayName = $displayName ?: $username;

 // status：1 正常（默认）；2 待人工审核（后台开启注册审核时）
        $status = isset($data['status']) ? (int)$data['status'] : 1;
        if (!in_array($status, [1, 2], true)) {
            $status = 1;
        }
 // 已验证身份的时间戳：注册时通过短信 / 邮件验证码才写入
        $now = time();
        $emailVerifiedAt = (int)($data['email_verified_at'] ?? 0);
        $phoneVerifiedAt = (int)($data['phone_verified_at'] ?? 0);

        $id = $this->insert([
            'username'     => $username,
            'password'     => password_hash($password, PASSWORD_DEFAULT),
            'email'        => $email,
            'phone'        => $phone,
            'display_name' => $displayName,
            'status'       => $status,
            'role_id'      => (int)site_config('member_register_default_role', 1),
            'reg_time'     => $now,
            'login_time'   => 0,
            'login_ip'     => '',
        ]);

 // 只在真的验证过时写 verified_at；旧库缺列时失败也不影响建号
        if ($emailVerifiedAt > 0) {
            try {
                $this->updateById($id, ['email_verified_at' => $emailVerifiedAt]);
            } catch (\Throwable $e) {
                error_log('[QBCMS Member] write email_verified_at failed: ' . $e->getMessage());
            }
        }
        if ($phoneVerifiedAt > 0) {
            try {
                $this->updateById($id, ['phone_verified_at' => $phoneVerifiedAt]);
            } catch (\Throwable $e) {
                error_log('[QBCMS Member] write phone_verified_at failed: ' . $e->getMessage());
            }
        }

        return ['success' => true, 'message' => $status === 2 ? '注册成功，等待管理员审核' : '注册成功', 'id' => $id, 'status' => $status];
    }

 /**
 * 按「用户名 / 手机号 / 邮箱」解析会员
 *
 * 含 @ 视为邮箱，11 位手机号视为手机号，其余按用户名处理。
 * 手机号命中多个账号时返回 ambiguous=true（历史数据可能违反唯一索引），
 * 由调用方拒绝登录并提示改用用户名，避免登错账号。
 *
 * @param string $identity
 * @return array ['member'=>array|null,'channel'=>'username|phone|email','ambiguous'=>bool]
 */
    public function findByIdentity($identity)
    {
        $identity = trim((string)$identity);
        if ($identity === '') {
            return ['member' => null, 'channel' => 'username', 'ambiguous' => false];
        }

 // 邮箱
        if (strpos($identity, '@') !== false) {
            $email = self::normalizeEmail($identity);
            $member = $email === null ? null : $this->find('email = ?', [$email]);
            return ['member' => $member, 'channel' => 'email', 'ambiguous' => false];
        }

 // 手机号（只认规范化的 11 位；其它输入继续按用户名处理）
        if (class_exists('\qbcms\Core\Sms')) {
            $phone = \qbcms\Core\Sms::normalizePhone($identity);
            if ($phone !== '') {
                $count = (int)$this->count('phone = ?', [$phone]);
                return [
                    'member'    => $count === 1 ? $this->find('phone = ?', [$phone]) : null,
                    'channel'   => 'phone',
                    'ambiguous' => $count > 1,
                ];
            }
        }

        return ['member' => $this->find('username = ?', [$identity]), 'channel' => 'username', 'ambiguous' => false];
    }

 /**
 * 会员登录验证（支持用户名 / 手机号 / 邮箱）
 * @param string $username 登录身份：用户名、手机号或邮箱
 * @param string $password 明文密码
 * @return array [success: bool, message: string, member: array|null]
 */
    public function login($username, $password) {
        $username = trim($username);
        if (empty($username) || empty($password)) {
            return ['success' => false, 'message' => '账号和密码不能为空', 'member' => null];
        }

        $lookup = $this->findByIdentity($username);
        if ($lookup['ambiguous']) {
            $this->logLogin(0, $username, 'fail', 'ambiguous_phone');
            return ['success' => false, 'message' => '该手机号关联了多个账号，请改用用户名登录', 'member' => null];
        }

        $member = $lookup['member'];
        if (!$member) {
            $this->logLogin(0, $username, 'fail', 'user_not_found');
            return ['success' => false, 'message' => '账号或密码错误', 'member' => null];
        }

 // status：1 正常；2 待审核；0 禁用
        if ((int)$member['status'] === 2) {
            $this->logLogin((int)$member['id'], $username, 'fail', 'pending_audit');
            return ['success' => false, 'message' => '账号正在审核中，审核通过后即可登录', 'member' => null];
        }
        if ($member['status'] != 1) {
            $this->logLogin((int)$member['id'], $username, 'fail', 'disabled');
            return ['success' => false, 'message' => '账号已被禁用，请联系管理员', 'member' => null];
        }

        if (!password_verify($password, $member['password'])) {
            $this->logLogin((int)$member['id'], $username, 'fail', 'bad_password');
            return ['success' => false, 'message' => '账号或密码错误', 'member' => null];
        }

 // 更新登录信息
        $this->updateById($member['id'], [
            'login_time'  => time(),
            'login_ip'    => get_client_ip(),
            'login_count' => (int)($member['login_count'] ?? 0) + 1,
        ]);

 // 加载角色信息（含权限）
        $memberWithRole = $this->getByIdWithRole($member['id']);
        if ($memberWithRole) {
            $member = $memberWithRole;
        }

 // 不返回密码
        unset($member['password']);
        $this->logLogin((int)$member['id'], $username, 'success', '');
        return ['success' => true, 'message' => '登录成功', 'member' => $member];
    }

 /**
 * 修改会员密码
 * @param int $memberId
 * @param string $oldPassword 旧密码
 * @param string $newPassword 新密码
 * @return array [success: bool, message: string]
 */
    public function changePassword($memberId, $oldPassword, $newPassword) {
        $member = $this->findById($memberId);
        if (!$member) {
            return ['success' => false, 'message' => '会员不存在'];
        }
        if (!password_verify($oldPassword, $member['password'])) {
            return ['success' => false, 'message' => '旧密码错误'];
        }
        if (strlen($newPassword) < 6) {
            return ['success' => false, 'message' => '新密码至少 6 位'];
        }
        $this->updateById($memberId, ['password' => password_hash($newPassword, PASSWORD_DEFAULT)]);
        $this->bumpAuthVersion($memberId);
        return ['success' => true, 'message' => '密码修改成功'];
    }

 /**
 * 后台创建会员（直接设置密码，无需旧密码验证）
 * @param array $data
 * @return array [success, message, id]
 */
    public function adminCreate($data) {
        $username = trim($data['username'] ?? '');
        $password = $data['password'] ?? '';
        $email = self::normalizeEmail($data['email'] ?? '');
        $phone = self::normalizePhone($data['phone'] ?? '');
        $qq = trim($data['qq'] ?? '');
        $wechat = trim($data['wechat'] ?? '');
        $displayName = trim($data['display_name'] ?? '');
        $status = isset($data['status']) ? (int)$data['status'] : 1;
        $gender = isset($data['gender']) ? (int)$data['gender'] : 0;
        $address = trim($data['address'] ?? '');
        $roleId = isset($data['role_id']) ? (int)$data['role_id'] : 0;

        if (empty($username)) {
            return ['success' => false, 'message' => '用户名不能为空'];
        }
        if (empty($password) || strlen($password) < 6) {
            return ['success' => false, 'message' => '密码至少 6 位'];
        }

        $exists = $this->find('username = ?', [$username]);
        if ($exists) {
            return ['success' => false, 'message' => '用户名已存在'];
        }
        $identityCheck = $this->validateIdentity($email, $phone, 0);
        if (!$identityCheck['success']) {
            return ['success' => false, 'message' => $identityCheck['message']];
        }

        $displayName = $displayName ?: $username;
        $id = $this->insert([
            'username'     => $username,
            'password'     => password_hash($password, PASSWORD_DEFAULT),
            'email'        => $email,
            'phone'        => $phone,
            'qq'           => $qq,
            'wechat'       => $wechat,
            'display_name' => $displayName,
            'gender'       => $gender,
            'address'      => $address,
            'role_id'      => $roleId,
            'status'       => $status,
            'reg_time'     => time(),
            'login_time'   => 0,
            'login_ip'     => '',
        ]);

        return ['success' => true, 'message' => '创建成功', 'id' => $id];
    }

 /**
 * 后台更新会员（密码可选更新）
 * @param int $id
 * @param array $data
 * @return array [success, message]
 */
    public function adminUpdate($id, $data) {
        $member = $this->findById($id);
        if (!$member) {
            return ['success' => false, 'message' => '会员不存在'];
        }

        $email = self::normalizeEmail($data['email'] ?? '');
        $phone = self::normalizePhone($data['phone'] ?? '');
        $identityCheck = $this->validateIdentity($email, $phone, (int)$id);
        if (!$identityCheck['success']) {
            return ['success' => false, 'message' => $identityCheck['message']];
        }

        $update = [
            'email'        => $email,
            'phone'        => $phone,
            'qq'           => trim($data['qq'] ?? ''),
            'wechat'       => trim($data['wechat'] ?? ''),
            'display_name' => trim($data['display_name'] ?? ''),
            'status'       => isset($data['status']) ? (int)$data['status'] : 1,
            'gender'       => isset($data['gender']) ? (int)$data['gender'] : 0,
            'address'      => trim($data['address'] ?? ''),
            'role_id'      => isset($data['role_id']) ? (int)$data['role_id'] : 0,
        ];

 // 头像（如果传了新路径）
        if (!empty($data['avatar'])) {
            $update['avatar'] = $data['avatar'];
        }

        if (empty($update['display_name'])) {
            $update['display_name'] = $member['username'];
        }

 // 如果填写了新密码则更新
        $newPassword = $data['password'] ?? '';
        if (!empty($newPassword)) {
            if (strlen($newPassword) < 6) {
                return ['success' => false, 'message' => '新密码至少 6 位'];
            }
            $update['password'] = password_hash($newPassword, PASSWORD_DEFAULT);
        }

        $this->updateById($id, $update);
        $this->bumpAuthVersion($id);
        return ['success' => true, 'message' => '更新成功'];
    }

 /**
 * 按 ID 获取会员（含角色信息）
 */
    public function getByIdWithRole($id) {
        $sql = "SELECT m.*, r.name AS role_name, r.permissions AS role_permissions
                FROM " . $this->getTable() . " m
                LEFT JOIN " . $this->db->table('member_roles') . " r ON m.role_id = r.id
                WHERE m.id = ?";
        return $this->db->fetch($sql, [$id]);
    }

 /**
 * 后台会员列表（含角色名）
 */
    public function getAdminList($page = 1, $pageSize = 15, $statusFilter = 'all', $keyword = '') {
        $where = '1=1';
        $params = [];

 // 状态筛选：pending=待审核(status=2)、normal=正常(1)、disabled=禁用(0)
        $statusFilter = in_array($statusFilter, ['all', 'pending', 'normal', 'disabled'], true) ? $statusFilter : 'all';
        if ($statusFilter === 'pending') {
            $where .= ' AND m.status = 2';
        } elseif ($statusFilter === 'normal') {
            $where .= ' AND m.status = 1';
        } elseif ($statusFilter === 'disabled') {
            $where .= ' AND m.status = 0';
        }

        $keyword = trim((string)$keyword);
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $where .= ' AND (m.username LIKE ? OR m.display_name LIKE ? OR m.phone LIKE ? OR m.email LIKE ?)';
            $params = [$like, $like, $like, $like];
        }

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM " . $this->getTable() . " m WHERE {$where}",
            $params
        );
        $offset = max(0, ($page - 1) * $pageSize);
        $sql = "SELECT m.*, r.name AS role_name
                FROM " . $this->getTable() . " m
                LEFT JOIN " . $this->db->table('member_roles') . " r ON m.role_id = r.id
                WHERE {$where}
                ORDER BY m.id DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        $list = $this->db->fetchAll($sql, $params);

        foreach ($list as &$row) {
            unset($row['password']);
        }
        unset($row);

        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'         => $list,
            'total'        => $total,
            'totalPages'   => $totalPages,
            'page'         => $page,
            'pageSize'     => $pageSize,
            'pendingTotal' => $this->count('status = 2'),
        ];
    }

 /**
 * 获取会员可投稿的栏目 ID 列表（角色授权 ∪ 个人追加）
 *
 * 会员最终可投栏目 = 所属角色的栏目授权（member_role_categories）
 * ∪ 个人追加授权（member_categories）。角色作基线、个人只能加不能减；
 * 收回栏目须改角色授权或调整会员角色归属。实时查库，不写 session，
 * 保证后台改角色/个人授权后会员下次请求立即生效。
 *
 * @param int $memberId
 * @return array [category_id, ...]
 */
    public function getCategories($memberId) {
        $memberId = (int)$memberId;
        $ids = [];

 // 个人追加授权
        $table = $this->db->table('member_categories');
        $rows = $this->db->fetchAll(
            "SELECT category_id FROM {$table} WHERE member_id = ?",
            [$memberId]
        );
        foreach ($rows as $row) {
            $ids[(int)$row['category_id']] = true;
        }

 // 角色授权：先取会员 role_id，再取该角色授权的栏目（表可能尚未升级，异常时安全跳过）
        $roleId = 0;
        $memberRow = $this->db->fetch(
            "SELECT role_id FROM " . $this->getTable() . " WHERE id = ?",
            [$memberId]
        );
        if ($memberRow) {
            $roleId = (int)$memberRow['role_id'];
        }
        if ($roleId > 0) {
            foreach ($this->getCategoriesByRole($roleId) as $cid) {
                $ids[(int)$cid] = true;
            }
        }

        return array_values(array_keys($ids));
    }

 /**
 * 获取某角色授权的投稿栏目 ID 列表
 *
 * 表未升级（已有站点尚未执行 迁移脚本）时返回空数组，安全降级。
 *
 * @param int $roleId
 * @return array [category_id, ...]
 */
    public function getCategoriesByRole($roleId) {
        $roleId = (int)$roleId;
        if ($roleId <= 0) {
            return [];
        }
        try {
 // 已有站点缺表时先运行期幂等补齐，避免「角色已授权但读不到」的假空白
            $this->ensureRoleCategoryTable();
            $table = $this->db->table('member_role_categories');
            $rows = $this->db->fetchAll(
                "SELECT category_id FROM {$table} WHERE role_id = ?",
                [$roleId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row['category_id'];
        }
        return $ids;
    }

 /**
 * 设置某角色的投稿栏目授权（先清空后写入）
 *
 * 已有站点未跑 迁移脚本时 member_role_categories 表可能不存在，
 * 直接对不存在的表 DELETE/INSERT 会抛异常导致后台保存报 500。
 * 这里按项目运行期自愈惯例幂等补表 + 补索引后再写入，并用 try/catch 兜底，
 * 保证自愈/写入异常时也不阻断角色其它字段保存（与读方法缺表降级口径一致）。
 *
 * @param int $roleId
 * @param array $categoryIds
 * @return void
 */
    public function setRoleCategories($roleId, array $categoryIds) {
        $roleId = (int)$roleId;
        if ($roleId <= 0) {
            return;
        }
        try {
            $this->ensureRoleCategoryTable();
            $table = $this->db->table('member_role_categories');
            $this->db->query("DELETE FROM {$table} WHERE role_id = ?", [$roleId]);
            $seen = [];
            foreach ($categoryIds as $cid) {
                $cid = (int)$cid;
                if ($cid > 0 && !isset($seen[$cid])) {
                    $seen[$cid] = true;
                    $this->db->query(
                        "INSERT INTO {$table} (role_id, category_id) VALUES (?, ?)",
                        [$roleId, $cid]
                    );
                }
            }
        } catch (\Throwable $e) {
 // 自愈/写入异常时不阻断角色名称/权限/状态等其它字段保存，但要留痕供排查
            error_log('[qbcms] setRoleCategories failed (role_id=' . $roleId . '): ' . $e->getMessage());
        }
    }

 /**
 * 运行期幂等补齐 member_role_categories 表及索引（双库一致）
 *
 * 新装由 install/index.php 建表，已有站点由 CLI 脚本 install/upgrade/1.12.0_role_post_categories.php 迁移；
 * 此处为运行期兜底：未迁移站点在后台保存「角色投稿栏目」时自动补表，避免写操作因缺表报错。
 * 结构与安装脚本保持一致，仅建表/建索引、不触碰既有数据；重复调用安全。
 *
 * @return void
 */
    private function ensureRoleCategoryTable() {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ddl = new \qbcms\Core\Db\DDL($this->db);
        if (!$ddl->hasTable('member_role_categories')) {
            $ddl->createTable('member_role_categories', [
                'id'          => ['type' => 'int', 'auto_increment' => true],
                'role_id'     => ['type' => 'int', 'default' => 0],
                'category_id' => ['type' => 'int', 'default' => 0],
            ], ['primary_key' => 'id']);
        }
 // 索引名不带前缀，DDL 内部自动补 DB_PREFIX，与安装脚本/迁移脚本命名一致；按名预检幂等
        $ddl->createIndex('member_role_categories', ['role_id', 'category_id'], true, 'member_role_categories_role_cat_idx');
        $ddl->createIndex('member_role_categories', ['role_id'], false, 'member_role_categories_role_idx');
        $ensured = true;
    }

 /**
 * 获取会员「个人追加」投稿栏目 ID（不含角色授权）
 *
 * 后台会员表单回显用：表单勾选的是个人追加授权，不应把角色的批量授权也算进来。
 *
 * @param int $memberId
 * @return array [category_id, ...]
 */
    public function getPersonalCategories($memberId) {
        $memberId = (int)$memberId;
        $table = $this->db->table('member_categories');
        $rows = $this->db->fetchAll(
            "SELECT category_id FROM {$table} WHERE member_id = ?",
            [$memberId]
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row['category_id'];
        }
        return $ids;
    }

 /**
 * 批量统计会员最终可投稿栏目数（后台列表用，避免逐会员查询 N+1）
 *
 * 结果口径与 getCategories 一致：角色授权 ∪ 个人追加。
 *
 * @return array [member_id => 栏目数]
 */
    public function mapCategoryCounts() {
        $map = [];
        $out = [];

 // 角色授权：role_id => 栏目集合
        $roleCats = [];
        try {
            foreach ($this->db->fetchAll("SELECT role_id, category_id FROM " . $this->db->table('member_role_categories')) as $r) {
                $roleCats[(int)$r['role_id']][(int)$r['category_id']] = true;
            }
        } catch (\Throwable $e) {
        }

 // 个人追加：member_id => 栏目集合
        foreach ($this->db->fetchAll("SELECT member_id, category_id FROM " . $this->db->table('member_categories')) as $r) {
            $map[(int)$r['member_id']][(int)$r['category_id']] = true;
        }

 // 会员 role_id
        foreach ($this->db->fetchAll("SELECT id, role_id FROM " . $this->getTable()) as $m) {
            $mid = (int)$m['id'];
            $catSet = isset($map[$mid]) ? $map[$mid] : [];
            $rid = (int)$m['role_id'];
            if ($rid > 0 && isset($roleCats[$rid])) {
                foreach ($roleCats[$rid] as $cid => $_) {
                    $catSet[$cid] = true;
                }
            }
            $out[$mid] = count($catSet);
        }
        return $out;
    }

 /**
 * 设置会员可投稿的栏目
 * @param int $memberId
 * @param array $categoryIds
 */
    public function setCategories($memberId, $categoryIds) {
        $memberId = (int)$memberId;
        $table = $this->db->table('member_categories');

 // 先清空旧权限
        $this->db->query(
            "DELETE FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

 // 写入新权限
        foreach ($categoryIds as $cid) {
            $cid = (int)$cid;
            if ($cid > 0) {
                $this->db->query(
                    "INSERT INTO {$table} (member_id, category_id) VALUES (?, ?)",
                    [$memberId, $cid]
                );
            }
        }
    }

 /**
 * 检查会员是否有权投稿某栏目
 * @param int $memberId
 * @param int $categoryId
 * @return bool
 */
    public function canContribute($memberId, $categoryId) {
        $memberId = (int)$memberId;
        $categoryId = (int)$categoryId;
        $table = $this->db->table('member_categories');
        $row = $this->db->fetch(
            "SELECT COUNT(*) AS cnt FROM {$table} WHERE member_id = ? AND category_id = ?",
            [$memberId, $categoryId]
        );
        return $row && (int)$row['cnt'] > 0;
    }

 /**
 * 获取会员的投稿列表（分页）
 * @param int $memberId
 * @param int $page
 * @param int $pageSize
 * @return array
 */
    public function getMemberArticles($memberId, $page = 1, $pageSize = 10) {
        $memberId = (int)$memberId;
        $table = $this->db->table('articles');
        $catTable = $this->db->table('categories');

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT a.*, c.name AS category_name
                FROM {$table} a
                LEFT JOIN {$catTable} c ON a.category_id = c.id
                WHERE a.member_id = ?
                ORDER BY a.id DESC
                LIMIT {$offset}, {$pageSize}";
        $list = $this->db->fetchAll($sql, [$memberId]);

        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

 /**
 * 获取会员的评论列表（分页，带文章标题）
 */
    public function getMemberComments($memberId, $page = 1, $pageSize = 10) {
        $memberId = (int)$memberId;
        $table = $this->db->table('comments');

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

        $offset = ($page - 1) * $pageSize;
 // 多态互动：不 JOIN articles —— 模型 / 专题 / 留言目标的 article_id 会与同号文章错配，
 // 目标标题与链接统一交由 InteractionTarget 按 (target_type, target_key) 解析。
        $sql = "SELECT c.* FROM {$table} c
                WHERE c.member_id = ?
                ORDER BY c.id DESC
                LIMIT {$offset}, {$pageSize}";

        $list = $this->db->fetchAll($sql, [$memberId]);
        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

 /**
 * 获取会员的留言列表（分页）
 */
    public function getMemberGuestbook($memberId, $page = 1, $pageSize = 10) {
        $memberId = (int)$memberId;
        $table = $this->db->table('guestbook');

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT * FROM {$table} WHERE member_id = ? ORDER BY id DESC LIMIT {$offset}, {$pageSize}";
        $list = $this->db->fetchAll($sql, [$memberId]);

        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }
}
