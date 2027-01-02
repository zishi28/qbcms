<?php
/**
 * PreviewToken - 未发布内容的预览令牌
 *
 * 无头前端要渲染草稿/待审内容，但不能带着后台会话去访问公开接口，
 * 于是用「站点私钥签名的短期令牌」把授权范围压到「某个模型里的某一篇」：
 *
 *   token = base64url(payload) . "." . base64url(hmac_sha256(payload, secret))
 *   payload = {"m":"article","i":20,"e":1767225600,"a":1}
 *
 * - 令牌只能在 public 详情接口当 preview_token 传，命中后跳过「已发布」校验，
 * 但仍限定 m/i 必须与请求的内容一致，落不到别的条目上；
 * - 私钥存 qbcms_settings.api_preview_secret，首次签发时自动生成；
 *   后台「重置私钥」即等于让所有历史预览链接立即失效；
 * - 令牌是 bearer 凭证：拿到链接就能看，别外发、别贴进公开页面；
 * - 令牌不落库、不可续期，过期即失效，默认 30 分钟、最长 1 天；
 * - 载荷带签发管理员 id（a），该管理员被删除后令牌即失效，便于回收。
 *
 * @package qbcms\Core\Api
 */
namespace qbcms\Core\Api;

class PreviewToken
{
    /** 默认有效期（秒）：30 分钟 */
    const DEFAULT_TTL = 1800;

    /** 有效期上限（秒）：1 天 */
    const MAX_TTL = 86400;

    /**
     * 取签名私钥，不存在则生成并写入设置
     *
     * @return string
     */
    public static function secret()
    {
        $secret = (string)site_config('api_preview_secret', '');
        if ($secret !== '' && strlen($secret) >= 32) {
            return $secret;
        }
        $secret = bin2hex(random_bytes(24));
        save_site_configs(['api_preview_secret' => $secret]);
        return $secret;
    }

    /**
     * 重置私钥（历史预览链接全部失效）
     *
     * @return string 新私钥
     */
    public static function rotate()
    {
        $secret = bin2hex(random_bytes(24));
        save_site_configs(['api_preview_secret' => $secret]);
        return $secret;
    }

    /**
     * 签发令牌
     *
     * @param string $model 模型名（article/page/topic 或自定义模型名）
     * @param int    $id    内容 ID
     * @param int    $ttl   有效期秒数
     * @param int    $adminId 签发管理员 id（写入载荷，用于追溯与回收）
     * @return array ['token'=>string,'expires_at'=>int]
     */
    public static function issue($model, $id, $ttl = self::DEFAULT_TTL, $adminId = 0)
    {
        $ttl = (int)$ttl;
        if ($ttl <= 0) {
            $ttl = self::DEFAULT_TTL;
        }
        if ($ttl > self::MAX_TTL) {
            $ttl = self::MAX_TTL;
        }
        $expires = time() + $ttl;
        $payload = json_encode([
            'm' => (string)$model,
            'i' => (int)$id,
            'e' => $expires,
            'a' => (int)$adminId,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return [
            'token'      => self::encode($payload) . '.' . self::encode(self::sign($payload)),
            'expires_at' => $expires,
        ];
    }

    /**
     * 校验令牌，返回载荷或错误
     *
     * @param string $token
     * @return array ['ok'=>bool,'payload'=>array,'error'=>string]
     */
    public static function verify($token)
    {
        $token = trim((string)$token);
        if ($token === '') {
            return ['ok' => false, 'payload' => [], 'error' => 'preview_token_missing'];
        }
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return ['ok' => false, 'payload' => [], 'error' => 'preview_token_bad'];
        }
        $payload = self::decode($parts[0]);
        $sig     = self::decode($parts[1]);
        if ($payload === '' || $sig === '') {
            return ['ok' => false, 'payload' => [], 'error' => 'preview_token_bad'];
        }
        if (!hash_equals(self::sign($payload), $sig)) {
            return ['ok' => false, 'payload' => [], 'error' => 'preview_token_bad'];
        }
        $data = json_decode($payload, true);
        if (!is_array($data) || !isset($data['m'], $data['i'], $data['e'])) {
            return ['ok' => false, 'payload' => [], 'error' => 'preview_token_bad'];
        }
        if ((int)$data['e'] < time()) {
            return ['ok' => false, 'payload' => $data, 'error' => 'preview_token_expired'];
        }
 // 签发人已被删除：令牌一并失效，避免离职账号签出的链接长期可用
        $adminId = (int)($data['a'] ?? 0);
        if ($adminId > 0 && !self::issuerAlive($adminId)) {
            return ['ok' => false, 'payload' => $data, 'error' => 'preview_token_revoked'];
        }
        return ['ok' => true, 'payload' => $data, 'error' => ''];
    }

    /**
     * 签发管理员是否仍存在
     *
     * @param int $adminId
     * @return bool
     */
    private static function issuerAlive($adminId)
    {
        try {
            $db = \qbcms\Core\Database::getInstance();
            return (bool)$db->fetch(
                'SELECT id FROM ' . $db->table('admins') . ' WHERE id = ?',
                [(int)$adminId]
            );
        } catch (\Throwable $e) {
 // 查库失败不阻断预览，宁可放过也不误杀
            return true;
        }
    }

    /**
     * 当前是否开启预览令牌（站点开关 api_preview_enabled，默认开）
     *
     * @return bool
     */
    public static function enabled()
    {
        return (string)site_config('api_preview_enabled', '1') === '1';
    }

    /**
     * 生成站点侧可点的预览链接（后台复制用）
     *
     * @param string $model
     * @param int    $id
     * @param int    $ttl
     * @param int    $adminId
     * @return string
     */
    public static function previewUrl($model, $id, $ttl = self::DEFAULT_TTL, $adminId = 0)
    {
        $issued = self::issue($model, $id, $ttl, $adminId);
        $base   = function_exists('base_url') ? rtrim((string)base_url(), '/') : '';
        return $base . '/api/v1/public/content/' . rawurlencode((string)$model) . '/' . (int)$id
            . '?preview_token=' . rawurlencode($issued['token']);
    }

    private static function sign($payload)
    {
        return hash_hmac('sha256', $payload, self::secret(), true);
    }

    private static function encode($raw)
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function decode($raw)
    {
        $raw = strtr((string)$raw, '-_', '+/');
        $pad = strlen($raw) % 4;
        if ($pad > 0) {
            $raw .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($raw, true);
        return $out === false ? '' : $out;
    }
}
