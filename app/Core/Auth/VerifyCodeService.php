<?php
/**
 * VerifyCodeService - 会员场景验证码（短信 / 邮件）统一收发
 *
 * 职责：
 * 1. 生成 6 位数字验证码，只存 sha256 摘要，不存明文；
 * 2. 按「场景 + 通道 + 目标」做频控：60 秒一条、每目标每日 5 条、每 IP 每日 20 条；
 * 3. 校验失败累计 5 次即作废，验证码 5 分钟过期；
 * 4. 通道就绪判定复用现有 Sms::isCodeReady() 与 Mailer 配置，不另建一套。
 *
 * 场景常量：
 * - register：注册时验证手机号 / 邮箱归属；
 * - login：手机验证码登录；
 * - bind：会员中心换绑手机号 / 邮箱。
 *
 * 与「找回密码」的关系：找回密码使用历史表 password_resets，链路已验证稳定，
 * 本服务只服务新增场景，两者互不影响。
 *
 * @package qbcms\Core\Auth
 */
namespace qbcms\Core\Auth;

use qbcms\Core\Database;
use qbcms\Core\Sms;
use qbcms\Core\Mailer;
use qbcms\Core\Log;

class VerifyCodeService
{
 /** 注册验证 */
    const SCENE_REGISTER = 'register';
 /** 手机验证码登录 */
    const SCENE_LOGIN = 'login';
 /** 换绑手机号 / 邮箱 */
    const SCENE_BIND = 'bind';

 /** 验证码有效期（秒） */
    const TTL = 300;
 /** 单个验证码允许的错误次数 */
    const MAX_FAIL = 5;
 /** 同一目标重发间隔（秒） */
    const RESEND_SECONDS = 60;
 /** 同一目标每日条数 */
    const DAILY_PER_TARGET = 5;
 /** 同一 IP 每日条数 */
    const DAILY_PER_IP = 20;

 /** @var Database */
    private $db;

 /** 建表只做一次（同请求内多次调用不重复 DDL） */
    private static $tableReady = false;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->ensureTable();
    }

 /**
 * 通道是否可用（未配置时前端不展示对应入口，避免注定收不到）
 * @param string $channel phone|email
 * @return bool
 */
    public static function channelReady($channel)
    {
        if ($channel === 'phone') {
            return class_exists('\qbcms\Core\Sms') && Sms::isCodeReady();
        }
        if ($channel === 'email') {
            try {
                return Mailer::fromSettings()->isConfigured();
            } catch (\Throwable $e) {
                return false;
            }
        }
        return false;
    }

 /**
 * 归一化目标：手机统一 11 位，邮箱统一小写
 * @return string 空串表示不合法
 */
    public static function normalizeTarget($channel, $target)
    {
        $target = trim((string)$target);
        if ($target === '') {
            return '';
        }
        if ($channel === 'phone') {
            return class_exists('\qbcms\Core\Sms') ? Sms::normalizePhone($target) : '';
        }
        if ($channel === 'email') {
            $target = strtolower($target);
            return filter_var($target, FILTER_VALIDATE_EMAIL) ? $target : '';
        }
        return '';
    }

 /**
 * 发送验证码
 * @param string $scene
 * @param string $channel phone|email
 * @param string $target
 * @param string $ip
 * @return array ['ok'=>bool,'message'=>string,'cooldown'=>int]
 */
    public function send($scene, $channel, $target, $ip = '')
    {
        $scene = (string)$scene;
        $channel = $channel === 'email' ? 'email' : 'phone';
        $target = self::normalizeTarget($channel, $target);
        if ($target === '') {
            return $this->result(false, $channel === 'phone' ? '请填写正确的 11 位手机号' : '请填写正确的邮箱地址');
        }
        if (!self::channelReady($channel)) {
            return $this->result(false, $channel === 'phone'
                ? '站点短信通道未配置完成，暂时无法发送短信验证码'
                : '站点邮件通道未配置完成，暂时无法发送邮件验证码');
        }

        $now = time();
        $startOfDay = strtotime(date('Y-m-d 00:00:00'));
        $table = $this->table();

        try {
            $todayCount = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM {$table} WHERE scene = ? AND channel = ? AND target = ? AND created_at >= ?",
                [$scene, $channel, $target, $startOfDay]
            );
            if ($todayCount >= self::DAILY_PER_TARGET) {
                return $this->result(false, '今日验证码发送次数已达上限（' . self::DAILY_PER_TARGET . ' 次），请明天再试');
            }

            $lastAt = (int)$this->db->fetchColumn(
                "SELECT created_at FROM {$table} WHERE scene = ? AND channel = ? AND target = ? ORDER BY id DESC LIMIT 1",
                [$scene, $channel, $target]
            );
            if ($lastAt > 0 && ($now - $lastAt) < self::RESEND_SECONDS) {
                $wait = self::RESEND_SECONDS - ($now - $lastAt);
                return $this->result(false, '发送过于频繁，请 ' . $wait . ' 秒后再试', $wait);
            }

            if ($ip !== '') {
                $ipCount = (int)$this->db->fetchColumn(
                    "SELECT COUNT(*) FROM {$table} WHERE ip = ? AND created_at >= ?",
                    [substr($ip, 0, 45), $startOfDay]
                );
                if ($ipCount >= self::DAILY_PER_IP) {
                    return $this->result(false, '当前网络今日发送次数过多，请稍后再试');
                }
            }
        } catch (\Throwable $e) {
            return $this->result(false, '验证码服务异常，请稍后重试');
        }

        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        if ($channel === 'phone') {
            $sent = Sms::sendCode($target, $code);
            if (empty($sent['ok'])) {
                Log::record('member', 'verify_code', 0, '验证码短信发送失败（' . $scene . '）：' . (string)($sent['message'] ?? '未知原因'));
                return $this->result(false, '验证码短信发送失败，请稍后重试');
            }
        } else {
            if (!$this->sendMailCode($target, $code)) {
                Log::record('member', 'verify_code', 0, '验证码邮件发送失败（' . $scene . '）');
                return $this->result(false, '验证码邮件发送失败，请稍后重试');
            }
        }

        try {
 // 新码生效即作废旧码，避免同时存在多条可用验证码
            $this->db->exec(
                "UPDATE {$table} SET used = 1 WHERE scene = ? AND channel = ? AND target = ? AND used = 0",
                [$scene, $channel, $target]
            );
            $this->db->insert('verify_codes', [
                'scene'      => substr($scene, 0, 16),
                'channel'    => $channel,
                'target'     => substr($target, 0, 191),
                'code_hash'  => self::hashCode($code, $scene, $target),
                'ip'         => substr((string)$ip, 0, 45),
                'created_at' => $now,
                'expires_at' => $now + self::TTL,
                'used'       => 0,
                'fail_count' => 0,
            ]);
        } catch (\Throwable $e) {
            Log::record('member', 'verify_code', 0, '验证码入库失败：' . $e->getMessage());
            return $this->result(false, '验证码保存失败，请稍后重试');
        }

        return $this->result(true, $channel === 'phone' ? '验证码已发送到手机，5 分钟内有效' : '验证码已发送到邮箱，5 分钟内有效');
    }

 /**
 * 校验验证码（通过即消费，不能重复使用）
 * @param string $scene
 * @param string $channel
 * @param string $target
 * @param string $code
 * @return array ['ok'=>bool,'message'=>string]
 */
    public function verify($scene, $channel, $target, $code)
    {
        $channel = $channel === 'email' ? 'email' : 'phone';
        $target = self::normalizeTarget($channel, $target);
        $code = trim((string)$code);
        if ($target === '' || $code === '') {
            return $this->result(false, '请填写验证码');
        }

        $table = $this->table();
        try {
            $row = $this->db->fetch(
                "SELECT * FROM {$table} WHERE scene = ? AND channel = ? AND target = ? AND used = 0
                 AND fail_count < ? AND expires_at >= ? ORDER BY id DESC LIMIT 1",
                [$scene, $channel, $target, self::MAX_FAIL, time()]
            );
            if (!$row) {
                return $this->result(false, '验证码已过期或已使用，请重新获取');
            }
            if (!hash_equals((string)$row['code_hash'], self::hashCode($code, $scene, $target))) {
                $fail = (int)$row['fail_count'] + 1;
                $this->db->exec(
                    "UPDATE {$table} SET fail_count = ?, used = ? WHERE id = ?",
                    [$fail, $fail >= self::MAX_FAIL ? 1 : 0, (int)$row['id']]
                );
                return $this->result(false, $fail >= self::MAX_FAIL
                    ? '验证码错误次数过多，已作废，请重新获取'
                    : '验证码错误，还可尝试 ' . (self::MAX_FAIL - $fail) . ' 次');
            }
            $this->db->exec("UPDATE {$table} SET used = 1 WHERE id = ?", [(int)$row['id']]);
            return $this->result(true, '验证通过');
        } catch (\Throwable $e) {
            return $this->result(false, '验证码校验失败，请稍后重试');
        }
    }

 // ================================================================
 // 内部实现
 // ================================================================

    private function result($ok, $message, $cooldown = 0)
    {
        return ['ok' => (bool)$ok, 'message' => (string)$message, 'cooldown' => (int)$cooldown];
    }

    private static function hashCode($code, $scene, $target)
    {
        return hash('sha256', $code . '|' . $scene . '|' . $target);
    }

    private function table()
    {
        return $this->db->table('verify_codes');
    }

    private function sendMailCode($email, $code)
    {
        try {
            $map = [
                '{code}'      => $code,
                '{expire}'    => (string)(int)(self::TTL / 60),
                '{email}'     => $email,
            ];
 // 优先用后台可维护的模板；模板缺失时用内联兜底，保证功能可用
            if (Mailer::sendTemplate('verify_code', $email, $map)) {
                return true;
            }
            $siteName = function_exists('site_config') ? (string)site_config('site_name', '本站') : '本站';
            $body = '<div style="max-width:600px;margin:0 auto;font-family:Arial,微软雅黑,sans-serif;color:#333;line-height:1.8">'
                . '<h2 style="color:#1a73e8">' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . ' 验证码</h2>'
                . '<p>本次验证码为：</p>'
                . '<p style="font-size:28px;font-weight:bold;color:#e64340;letter-spacing:4px;background:#f5f5f5;padding:12px 20px;text-align:center">' . $code . '</p>'
                . '<p>验证码 ' . (int)(self::TTL / 60) . ' 分钟内有效，请勿泄露给他人。如非本人操作，请忽略本邮件。</p>'
                . '</div>';
            return Mailer::fromSettings()->send($email, $siteName . ' 验证码', $body, true);
        } catch (\Throwable $e) {
            return false;
        }
    }

 /**
 * 建表（幂等，兼容 SQLite / MySQL）
 */
    private function ensureTable()
    {
        if (self::$tableReady) {
            return;
        }
        self::$tableReady = true;

        $table = $this->db->table('verify_codes');
        try {
            if (defined('DB_TYPE') && strtolower((string)DB_TYPE) === 'mysql') {
                $this->db->exec(
                    "CREATE TABLE IF NOT EXISTS {$table} (
                        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        `scene` VARCHAR(16) NOT NULL DEFAULT '',
                        `channel` VARCHAR(8) NOT NULL DEFAULT '',
                        `target` VARCHAR(191) NOT NULL DEFAULT '',
                        `code_hash` CHAR(64) NOT NULL DEFAULT '',
                        `ip` VARCHAR(45) NOT NULL DEFAULT '',
                        `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                        `expires_at` INT UNSIGNED NOT NULL DEFAULT 0,
                        `used` TINYINT NOT NULL DEFAULT 0,
                        `fail_count` INT NOT NULL DEFAULT 0,
                        KEY `idx_verify_target` (`scene`, `channel`, `target`, `used`),
                        KEY `idx_verify_time` (`created_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
                );
            } else {
                $this->db->exec(
                    "CREATE TABLE IF NOT EXISTS {$table} (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        scene TEXT NOT NULL DEFAULT '',
                        channel TEXT NOT NULL DEFAULT '',
                        target TEXT NOT NULL DEFAULT '',
                        code_hash TEXT NOT NULL DEFAULT '',
                        ip TEXT NOT NULL DEFAULT '',
                        created_at INTEGER NOT NULL DEFAULT 0,
                        expires_at INTEGER NOT NULL DEFAULT 0,
                        used INTEGER NOT NULL DEFAULT 0,
                        fail_count INTEGER NOT NULL DEFAULT 0
                    )"
                );
                $this->db->exec("CREATE INDEX IF NOT EXISTS idx_verify_target ON {$table} (scene, channel, target, used)");
                $this->db->exec("CREATE INDEX IF NOT EXISTS idx_verify_time ON {$table} (created_at)");
            }
        } catch (\Throwable $e) {
            Log::record('member', 'verify_code', 0, 'verify_codes 建表失败：' . $e->getMessage());
        }
    }
}
