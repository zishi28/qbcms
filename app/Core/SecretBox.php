<?php
/**
 * SecretBox - 站点敏感配置的对称加密工具（ 加固）
 *
 * 职责：
 * 1. 为站点生成并保管一枚本地对称密钥（data/secret.key，32 字节随机数，base64 存储）；
 * 2. 用 AES-256-GCM 加密 / 解密敏感配置值（如 SMTP 密码、授权码）；
 * 3. 通过“密文前缀”区分密文与历史明文，支持平滑迁移。
 *
 * 密文格式（单行、可安全入库与放入文本表单）：
 * qenc1:<base64(iv[12] . tag[16] . ciphertext)>
 *
 * 设计约束：
 * - 密钥只落在 data/ 目录（站点根 web.config 已 hiddenSegments data，
 * 且全局拒绝 .key 扩展名，HTTP 不可达），不进入数据库、不进日志、不进发布包；
 * - 不调用 chmod（部分 Windows 环境下被禁用，会触发 500 并中断写入）；
 * - 解密失败 / 密钥缺失时返回空串而非抛到调用方，避免邮件等业务直接中断；
 * 但“加密”失败会抛异常，由调用方决定回退策略。
 *
 * 兼容性：decrypt 遇到不带前缀的值按历史明文原样返回，
 * 因此升级前已存在的明文配置无需数据迁移即可继续使用。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class SecretBox
{
 /** 密文前缀（版本化，便于以后更换算法） */
    const PREFIX = 'qenc1:';

 /** 对称加密算法（AEAD，自带完整性校验） */
    const CIPHER = 'aes-256-gcm';

 /** 密钥长度（AES-256 = 32 字节） */
    const KEY_BYTES = 32;

 /** GCM IV 长度（推荐 12 字节） */
    const IV_BYTES = 12;

 /** GCM 认证标签长度（字节） */
    const TAG_BYTES = 16;

 /** 相对站点根的密钥文件路径 */
    const KEY_FILE = 'data/secret.key';

 /** 主密钥环境变量名（base64 32 字节或 64 位 hex，优先于密钥文件） */
    const ENV_MASTER_KEY = 'QBCMS_MASTER_KEY';

 /** 轮换宽限期的上一枚主密钥环境变量名（仅用于解密） */
    const ENV_PREVIOUS_KEY = 'QBCMS_MASTER_KEY_PREV';

 /**
 * 站点密钥文件绝对路径
 * @return string
 */
    public static function keyFile()
    {
        $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(dirname(__DIR__));
        return $root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'secret.key';
    }

 /**
 * 是否已存在站点密钥文件
 * @return bool
 */
    public static function hasKey()
    {
        return is_file(self::keyFile());
    }

 /**
 * 判断给定值是否为本类产生的密文
 * @param mixed $value
 * @return bool
 */
    public static function isEncrypted($value)
    {
        return is_string($value) && strpos($value, self::PREFIX) === 0;
    }

 /**
 * 加密明文；空串按“无值”处理，直接返回空串（不产生密文）
 *
 * @param string $plain
 * @return string 密文（带前缀）
 * @throws \RuntimeException 加密失败（openssl 不可用或写密钥失败）
 */
    public static function encrypt($plain)
    {
        $plain = (string)$plain;
        if ($plain === '') {
            return '';
        }
        if (!function_exists('openssl_encrypt')) {
            throw new \RuntimeException('未启用 openssl 扩展，无法加密敏感配置');
        }

        $key = self::key();
        $iv  = random_bytes(self::IV_BYTES);
        $tag = '';
        $cipher = @openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_BYTES);
        if ($cipher === false || strlen($tag) !== self::TAG_BYTES) {
            throw new \RuntimeException('敏感配置加密失败: ' . self::lastError());
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

 /**
 * 解密；对历史明文（无前缀）原样返回，便于平滑迁移
 *
 * @param string $value
 * @return string 明文；解密失败返回空串
 */
    public static function decrypt($value)
    {
        $value = (string)$value;
        if ($value === '') {
            return '';
        }
        if (!self::isEncrypted($value)) {
 // 兼容升级前的历史明文
            return $value;
        }
        if (!function_exists('openssl_decrypt')) {
            return '';
        }

        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= self::IV_BYTES + self::TAG_BYTES) {
            return '';
        }
        try {
            $keys = [self::key(false)];
        } catch (\Throwable $e) {
            return '';
        }
        try {
            $prev = self::previousKey();
            if ($prev !== null && $prev !== $keys[0]) {
                $keys[] = $prev;
            }
        } catch (\Throwable $e) {
 // 上一枚密钥非法时忽略，仅用当前主密钥解密
        }

        $iv     = substr($raw, 0, self::IV_BYTES);
        $tag    = substr($raw, self::IV_BYTES, self::TAG_BYTES);
        $cipher = substr($raw, self::IV_BYTES + self::TAG_BYTES);
        foreach ($keys as $key) {
            $plain = @openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($plain !== false) {
                return $plain;
            }
        }
        return '';
    }

 /**
 * 读取站点密钥；不存在时可选择自动生成
 *
 * @param bool $create 缺失时是否创建
 * @return string 32 字节原始密钥
 * @throws \RuntimeException 密钥缺失且不允许创建，或格式非法
 */
    public static function key($create = true)
    {
        $env = self::envKey(self::ENV_MASTER_KEY);
        if ($env !== null) {
            return $env;
        }

        $path = self::keyFile();
        if (!is_file($path)) {
            if (!$create) {
                throw new \RuntimeException('站点密钥不存在');
            }
            return self::createKey();
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('站点密钥不可读');
        }
        $key = base64_decode(trim($raw), true);
        if ($key === false || strlen($key) !== self::KEY_BYTES) {
            throw new \RuntimeException('站点密钥格式无效（应为 base64 编码的 32 字节随机数）');
        }
        return $key;
    }

 /**
 * 读取轮换宽限期的上一枚主密钥（仅解密使用）
 * @return string|null
 * @throws \RuntimeException 环境变量格式非法
 */
    public static function previousKey()
    {
        return self::envKey(self::ENV_PREVIOUS_KEY);
    }

 /**
 * 解析环境变量形式的 32 字节密钥（base64 或 64 位 hex）
 * @param string $name
 * @return string|null 未设置或空串返回 null
 * @throws \RuntimeException 格式非法
 */
    private static function envKey($name)
    {
        $raw = getenv($name);
        if ($raw === false || trim($raw) === '') {
            return null;
        }
        $raw = trim($raw);
        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) !== self::KEY_BYTES) {
            if (preg_match('/^[0-9a-fA-F]{64}$/', $raw)) {
                $key = hex2bin($raw);
            }
        }
        if ($key === false || strlen($key) !== self::KEY_BYTES) {
            throw new \RuntimeException('环境变量 ' . $name . ' 不是合法的 32 字节密钥（base64 或 64 位 hex）');
        }
        return $key;
    }

 /**
 * 生成并写入新的站点密钥（覆盖已有文件时请谨慎：旧密文将无法解密）
 *
 * @return string 32 字节原始密钥
 * @throws \RuntimeException 目录不可写或写入失败
 */
    public static function createKey()
    {
        $path = self::keyFile();
        $dir  = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('无法创建密钥目录: ' . $dir);
        }

        $key = random_bytes(self::KEY_BYTES);
        if (@file_put_contents($path, base64_encode($key) . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('站点密钥写入失败: ' . $path);
        }
        return $key;
    }

 /**
 * 取最近的 openssl 错误（不含密钥内容，可安全输出到日志/提示）
 * @return string
 */
    private static function lastError()
    {
        if (!function_exists('openssl_error_string')) {
            return 'unknown';
        }
        $msg = '';
        while (($e = openssl_error_string()) !== false) {
            $msg = $e;
        }
        return $msg === '' ? 'unknown' : $msg;
    }
}