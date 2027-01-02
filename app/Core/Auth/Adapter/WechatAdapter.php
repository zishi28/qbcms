<?php
/**
 * 第三方登录门面
 *
 * 核心只依赖本类：配置判定 → 适配器换取身份 → 绑定或创建会员 → 返回 member_id，
 * 由 ApiV1Controller 统一签发 QBCMS Bearer Token。核心不出现微信 SDK / 域名 / 参数硬编码。
 *
 * 安全约束：
 * - 出站域名固定 api.weixin.qq.com，不接受调用方传入 URL（防 SSRF）；
 * - 优先按 unionid 关联同一主体，命中多个不同会员时拒绝，禁止自动合并实名主体；
 * - 不按手机号/姓名等模糊字段匹配已有会员。
 *
 * @package qbcms\Core\Auth\Adapter
 */
namespace qbcms\Core\Auth\Adapter;

use qbcms\Core\Database;

class WechatAdapter
{
    const TABLE = 'member_wechat_bindings';
    const ALLOWED_HOST = 'api.weixin.qq.com';

 /** @var bool 进程内幂等建表标记 */
    private static $ensured = false;

 /** 渠道是否可用（适配器已注册且配置齐全） */
    public static function enabled($channel)
    {
        $adapter = self::adapter($channel);
        return $adapter ? $adapter->isEnabled() : false;
    }

 /**
 * code → 绑定或创建会员
 * @param string $channel mini | oa
 * @param string $code
 * @return array{ok:bool,message:string,member_id:int,is_new:bool}
 */
    public static function exchange($channel, $code)
    {
        $adapter = self::adapter($channel);
        if (!$adapter || !$adapter->isEnabled()) {
            return self::error('该登录渠道未启用或未配置');
        }
        $identity = $adapter->exchange($code);
        if (empty($identity['ok']) || (string)$identity['openid'] === '') {
            return self::error((string)($identity['message'] ?? '第三方登录失败'));
        }
        return self::bindOrCreate((string)$channel, (string)$identity['openid'], (string)($identity['unionid'] ?? ''));
    }

 /** 适配器注册（新增渠道时在此登记，核心无需改动） */
    private static function adapter($channel)
    {
        switch ((string)$channel) {
            case 'mini':
                return new WechatMiniProgram();
            case 'oa':
                return new WechatOfficialAccount();
            default:
                return null;
        }
    }

 /** 绑定表幂等建表 */
    private static function ensureTable()
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        $db      = Database::getInstance();
        $table   = $db->table(self::TABLE);
        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';
        try {
            if ($isMysql) {
                $db->exec("CREATE TABLE IF NOT EXISTS {$table} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `channel` VARCHAR(16) NOT NULL DEFAULT '',
                    `openid` VARCHAR(128) NOT NULL DEFAULT '',
                    `unionid` VARCHAR(128) NOT NULL DEFAULT '',
                    `member_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    UNIQUE KEY `uk_wechat_channel_openid` (`channel`, `openid`),
                    KEY `idx_wechat_unionid` (`unionid`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $db->exec("CREATE TABLE IF NOT EXISTS {$table} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    channel TEXT NOT NULL DEFAULT '',
                    openid TEXT NOT NULL DEFAULT '',
                    unionid TEXT NOT NULL DEFAULT '',
                    member_id INTEGER NOT NULL DEFAULT 0,
                    created_at INTEGER NOT NULL DEFAULT 0
                )");
                $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_wechat_channel_openid ON {$table} (channel, openid)");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_wechat_unionid ON {$table} (unionid)");
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS WechatAdapter] ensure table failed: ' . $e->getMessage());
        }
    }

 /**
 * 绑定或创建：只按 (channel,openid) 精确命中与 unionid 精确关联，绝不模糊合并
 * @return array{ok:bool,message:string,member_id:int,is_new:bool}
 */
    private static function bindOrCreate($channel, $openid, $unionid)
    {
        self::ensureTable();
        $db    = Database::getInstance();
        $table = $db->table(self::TABLE);

 // 1) 已有本渠道绑定
        $row = $db->fetch("SELECT * FROM {$table} WHERE channel = ? AND openid = ? LIMIT 1", [$channel, $openid]);
        if ($row && (int)$row['member_id'] > 0) {
            return ['ok' => true, 'message' => '', 'member_id' => (int)$row['member_id'], 'is_new' => false];
        }

 // 2) 优先 unionid 关联同一主体；命中多个不同会员则拒绝，禁止自动合并
        $memberId = 0;
        if ($unionid !== '') {
            $rows = $db->fetchAll("SELECT DISTINCT member_id FROM {$table} WHERE unionid = ? AND member_id > 0", [$unionid]);
            $ids  = array_values(array_unique(array_map(function ($r) { return (int)$r['member_id']; }, $rows)));
            if (count($ids) > 1) {
                return self::error('该微信主体已关联多个会员，请联系管理员处理，禁止自动合并');
            }
            if (count($ids) === 1) {
                $memberId = $ids[0];
            }
        }

 // 3) 无关联则创建新会员（不按手机号/姓名等模糊字段匹配存量账号）
        $isNew = false;
        if ($memberId <= 0) {
            $seed     = $unionid !== '' ? $unionid : ($channel . ':' . $openid);
            $username = 'wx_' . substr(hash('sha256', $seed), 0, 16);
            $res      = (new \model\MemberModel())->register([
                'username'     => $username,
                'password'     => bin2hex(random_bytes(16)),
                'display_name' => '微信用户',
            ]);
            if (empty($res['success'])) {
                return self::error((string)($res['message'] ?? '会员创建失败'));
            }
            $memberId = (int)$res['id'];
            $isNew    = true;
        }

        try {
            $db->insert(self::TABLE, [
                'channel'    => $channel,
                'openid'     => $openid,
                'unionid'    => $unionid,
                'member_id'  => $memberId,
                'created_at' => time(),
            ]);
        } catch (\Throwable $e) {
            return self::error('绑定关系写入失败');
        }
        return ['ok' => true, 'message' => '', 'member_id' => $memberId, 'is_new' => $isNew];
    }

 /**
 * 受控出站请求：域名固定，超时 5 秒，仅接受 JSON 对象
 * @return array{ok:bool,message:string,data:array}
 */
    public static function httpGet($url)
    {
        $parts = parse_url((string)$url);
        if (!is_array($parts) || strcasecmp((string)($parts['host'] ?? ''), self::ALLOWED_HOST) !== 0
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            return ['ok' => false, 'message' => '非法的第三方接口地址', 'data' => []];
        }
        $raw = '';
        try {
            if (function_exists('curl_init')) {
                $ch = curl_init((string)$url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 5,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $raw = (string)curl_exec($ch);
                curl_close($ch);
            } else {
                $ctx = stream_context_create(['http' => ['timeout' => 5, 'header' => "Accept: application/json\r\n"]]);
                $raw = (string)@file_get_contents((string)$url, false, $ctx);
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => '第三方接口请求失败', 'data' => []];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'message' => '第三方接口返回异常', 'data' => []];
        }
        return ['ok' => true, 'message' => '', 'data' => $data];
    }

    private static function error($message)
    {
        return ['ok' => false, 'message' => (string)$message, 'member_id' => 0, 'is_new' => false];
    }
}
