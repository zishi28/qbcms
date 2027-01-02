<?php
/**
 * ApiGateway - 对外接口统一鉴权、限流与审计网关
 *
 * 定位：站点对外 API 的唯一入口底座。所有对外开放接口都在动作方法里调用
 * `guard($scope)`，由网关集中完成「全局鉴权频控 → 应用识别 → 时间戳窗口 →
 * nonce 去重 → body 摘要 → 签名校验 → scope 默认拒绝 → 分层限流 → 调用审计」。
 *
 * 约定（客户端签名算法，起）：
 * bodySha256 = raw_body === '' ? '' : hash('sha256', raw_body)
 * stringToSign = app_key + "\n" + timestamp + "\n" + METHOD + "\n" + path
 * + "\n" + canonicalQuery + "\n" + bodySha256 + "\n" + nonce
 * X-Sign = hash_hmac('sha256', stringToSign, app_secret) # 小写十六进制
 *
 * - timestamp : Unix 秒级时间戳，允许偏差 ±TIMESTAMP_WINDOW 秒
 * - path : 与 Router 同优先级解析的请求路径（IIS 重写下一致）
 * - canonicalQuery: 业务查询参数按 key 升序排列，逐项拼成 "k=v"，以 "&" 连接；
 * c / _token 等框架保留参数不参与签名，a（动作）必须参与签名。
 * - nonce : 8~64 位 [A-Za-z0-9_-]，在 api_nonces 按 (app_key, nonce) 去重
 * - bodySha256 : 非空请求体须同时提供 X-Body-Sha256 请求头
 *
 * 所需请求头：X-App-Key / X-Timestamp / X-Nonce / X-Sign（非空 body 另需 X-Body-Sha256）
 *
 * 错误码约定（HTTP 状态码即 body.code）：
 * 400 参数错误 | 401 凭证缺失/无效/时间戳超期/签名不符/重放 | 403 应用停用或 scope 不足 | 429 超出频率限制
 *
 * @package qbcms\Core\Api
 */
namespace qbcms\Core\Api;

use qbcms\Core\Database;
use model\ApiAppModel;

class ApiGateway
{
 /** 时间戳允许偏差（秒），同时充当防重放窗口 */
    const TIMESTAMP_WINDOW = 300;

 /** 限流窗口长度（秒） */
    const RATE_WINDOW = 60;

 /** 日配额窗口长度（秒） */
    const DAY_WINDOW = 86400;

 /** 全局鉴权失败频控：单 IP 每分钟次数（防枚举 app_key） */
    const AUTH_FAIL_LIMIT = 20;

 /** 应用级默认主限流（次/分钟） */
    const DEFAULT_APP_RATE_LIMIT = 60;

 /** 应用默认日配额 */
    const DEFAULT_DAILY_QUOTA = 10000;

 /** 公开读匿名 IP 限流（次/分钟），可由 settings.api_public_rate_limit 覆盖 */
    const PUBLIC_READ_IP_LIMIT = 120;

    /** 不参与签名的保留查询参数（a 必须参与签名，绑定动作） */
    // qbcms_api_path 是 Router 在分派前写入 $_GET 的内部路由参数，不属于客户端可见的业务查询串，
    // 必须排除，否则服务端待签串会比客户端多一行，导致所有签名端点恒定 401。
    const SIGN_EXCLUDED_QUERY_KEYS = ['c', '_token', 'qbcms_api_path'];

 /** 允许的 scope 白名单（默认拒绝；新增接口域时在此显式登记） */
    const ALLOWED_SCOPES = ['content.read', 'stats.read', 'member.read', 'guestbook.write', 'business.write'];

 /** 允许的 scope 通配前缀（不含裸 *） */
    const ALLOWED_SCOPE_PREFIXES = ['content.', 'stats.', 'member.', 'guestbook.', 'business.'];

 /** 会员读/登录匿名 IP 限流（次/分钟） */
    const MEMBER_IP_LIMIT = 60;

 /** 写入匿名 IP 限流（次/分钟），可由 settings.api_write_rate_limit 覆盖 */
    const WRITE_IP_LIMIT = 20;

 /** @var ApiAppModel */
    private $model;

 /** @var array|null 当前请求已认证的应用记录 */
    private $app = null;

 /** @var string 客户端 IP */
    private $clientIp = '';

 /** @var string 请求方法（大写） */
    private $method = 'GET';

 /** @var string 请求路径 */
    private $path = '/';

 /** @var string 本次请求唯一标识 */
    private $requestId = '';

 /** @var float 请求起始时间（微秒） */
    private $startedAt = 0;

 /** @var string 本次请求所需 scope（审计用） */
    private $currentScope = '';

 /** @var int 审计日志中的会员 ID（ 会员 Token 接入后注入） */
    private $memberId = 0;

 /** @var string 本次 API 逻辑路由（如 /api/v1/public/articles） */
    private $currentRoute = '';

 /** @var string|null 原始请求体缓存 */
    private $rawBody = null;

 /** @var array|null 已预占、等待完成的幂等请求 */
    private $idemInFlight = null;

 /** @var bool 幂等请求是否已成功写入首响应 */
    private $idemCompleted = false;

    public function __construct()
    {
        $this->model     = new ApiAppModel();
        $this->startedAt = microtime(true);
        $this->requestId = sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff), random_int(0, 0xffff),
            random_int(0, 0xffff), random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
        );
        $this->sendHeader('X-Request-Id: ' . $this->requestId);
    }

 // ================================================================
 // 主入口
 // ================================================================

 /**
 * 统一守卫：鉴权 + 防重放 + scope 默认拒绝 + 分层限流 + 审计
 *
 * @param string $scope 需要的权限范围
 * @param bool $allowNoScope 仅 ping 等连通性动作可设为 true
 * @return array 已认证的应用记录（含 app_id/app_key/scope 等）
 */
    public function guard($scope = '', $allowNoScope = false)
    {
        $this->currentScope = (string)$scope;
        $this->clientIp = function_exists('get_client_ip') ? get_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $this->method   = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->path     = $this->requestPath();

 // 1) 全局鉴权失败频控（只读检查，失败时由 fail 自增；合法请求不消耗该桶）
        $failHits = $this->model->peekBucket('__auth_fail__', $this->clientIp, self::RATE_WINDOW);
        if ($failHits >= self::AUTH_FAIL_LIMIT) {
            $this->sendHeader('Retry-After: ' . (string)(self::RATE_WINDOW - (time() % self::RATE_WINDOW)));
            $this->fail(429, '鉴权失败次数过多，请稍后重试', 'auth_rate_limited');
        }

 // 2) 读取凭证
        $appKey    = trim((string)($this->header('X-App-Key') ?? ''));
        $timestamp = trim((string)($this->header('X-Timestamp') ?? ''));
        $nonce     = trim((string)($this->header('X-Nonce') ?? ''));
        $sign      = strtolower(trim((string)($this->header('X-Sign') ?? '')));

        if ($appKey === '' || $timestamp === '' || $nonce === '' || $sign === '') {
            $this->fail(401, '缺少接口凭证：需提供 X-App-Key、X-Timestamp、X-Nonce、X-Sign', 'missing_credential');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $nonce)) {
            $this->fail(400, 'X-Nonce 格式错误（8~64 位字母、数字、下划线或连字符）', 'bad_nonce');
        }

 // 3) 应用识别
        $app = $this->model->findByKey($appKey);
        if (!$app) {
            $this->fail(401, '无效的接口凭证', 'invalid_app');
        }
        if ((int)($app['status'] ?? 0) !== 1) {
            $this->fail(403, '接口应用已停用', 'app_disabled');
        }
        $secret = (string)($app['app_secret'] ?? '');
        if ($secret === '') {
            $this->fail(401, '接口凭证密钥不可用', 'invalid_app');
        }

 // 4) 时间戳窗口（防重放）
        if (!ctype_digit($timestamp)) {
            $this->fail(400, '时间戳格式错误：应为 Unix 秒级整数', 'bad_timestamp');
        }
        $ts = (int)$timestamp;
        if (abs(time() - $ts) > self::TIMESTAMP_WINDOW) {
            $this->fail(401, '请求时间戳超出允许范围（±' . self::TIMESTAMP_WINDOW . ' 秒）', 'expired_timestamp');
        }

 // 5) 请求体摘要校验
        $actualBodyHash = $this->bodySha256();
        $headerBodyHash = $this->header('X-Body-Sha256');
        if ($headerBodyHash !== null) {
            $headerBodyHash = strtolower(trim($headerBodyHash));
            if (!hash_equals($actualBodyHash, $headerBodyHash)) {
                $this->fail(400, 'X-Body-Sha256 与请求体不一致', 'bad_body_hash');
            }
        } elseif ($actualBodyHash !== '' && !in_array($this->method, ['GET', 'HEAD'], true)) {
            $this->fail(400, '缺少 X-Body-Sha256 请求头', 'missing_body_hash');
        }

 // 6) 签名校验（含 action、body 摘要、nonce）
        $expected = hash_hmac('sha256', $this->stringToSign($appKey, $timestamp, $actualBodyHash, $nonce), $secret);
        if (!hash_equals($expected, $sign)) {
            $this->fail(401, '签名校验失败', 'bad_signature');
        }

 // 7) nonce 去重（签名通过后才落库，避免伪造 nonce 污染表）
        $nonceState = $this->model->consumeNonce($appKey, $nonce, $ts);
        if ($nonceState === false) {
            $this->fail(401, '请求 nonce 已被使用', 'replay_nonce');
        }
        if ($nonceState === null) {
            $this->fail(503, '请求防重放存储暂不可用，请稍后重试', 'nonce_store_unavailable');
        }

        $this->app = $app;

 // 8) scope 授权（默认拒绝；空 scope 应用仅可通过 ping）
        if ($scope === '' && !$allowNoScope) {
            $this->fail(403, '接口未声明所需 scope', 'scope_missing');
        }
        if ($scope !== '' && !$this->hasScope($app, $scope)) {
            $this->fail(403, '应用无权访问该接口：缺少 scope ' . $scope, 'scope_denied');
        }

 // 9) 分层限流：应用主限流 → 应用+IP 限流 → 日配额
        $appRate = (int)($app['app_rate_limit'] ?? self::DEFAULT_APP_RATE_LIMIT);
        if ($appRate <= 0) {
            $appRate = self::DEFAULT_APP_RATE_LIMIT;
        }
        $mainRate = $this->model->hitBucket('app:' . $appKey, '', $appRate, self::RATE_WINDOW);
        $this->sendHeader('X-RateLimit-Limit: ' . $appRate);
        $this->sendHeader('X-RateLimit-Remaining: ' . (int)$mainRate['remaining']);
        if (!$mainRate['allowed']) {
            $this->sendHeader('Retry-After: ' . (int)$mainRate['retry_after']);
            $this->fail(429, '应用请求过于频繁，请稍后重试', 'rate_limited', [
                'limit'       => $appRate,
                'retry_after' => (int)$mainRate['retry_after'],
            ]);
        }

        $legacyLimit = (int)($app['rate_limit'] ?? 0);
        if ($legacyLimit > 0) {
            $rate = $this->model->hitRate($appKey, $this->clientIp, $legacyLimit, self::RATE_WINDOW);
            $this->sendHeader('X-RateLimit-Limit: ' . min($appRate, $legacyLimit));
            $this->sendHeader('X-RateLimit-Remaining: ' . min((int)$mainRate['remaining'], (int)$rate['remaining']));
            if (!$rate['allowed']) {
                $this->sendHeader('Retry-After: ' . (int)$rate['retry_after']);
                $this->fail(429, '请求过于频繁，请稍后重试', 'rate_limited', [
                    'limit'       => $legacyLimit,
                    'retry_after' => (int)$rate['retry_after'],
                ]);
            }
        }

        $dailyQuota = (int)($app['daily_quota'] ?? self::DEFAULT_DAILY_QUOTA);
        if ($dailyQuota > 0) {
            $daily = $this->model->hitBucket('daily:' . $appKey, '', $dailyQuota, self::DAY_WINDOW);
            $this->sendHeader('X-RateLimit-Daily-Remaining: ' . (int)$daily['remaining']);
            if (!$daily['allowed']) {
                $this->fail(429, '今日调用配额已用尽', 'daily_quota_exceeded', [
                    'quota' => $dailyQuota,
                ]);
            }
        }

        $this->model->touchLastUsed($appKey);
        return $app;
    }

 // ================================================================
 // 公开读：免签名，按 IP 限流，可选 app_key 提升配额并开启 CORS
 // ================================================================

 /**
 * 公开读守卫：不要求 app_secret，仅按 IP 限流；可选 X-App-Key 用于统计与更高配额
 *
 * @param string $route 逻辑路由（如 /api/v1/public/articles）
 * @return array|null 已识别的应用记录，匿名返回 null
 */
    public function publicGuard($route = '')
    {
        $this->currentRoute = (string)$route;
        $this->currentScope = 'public.read';
        $this->clientIp = function_exists('get_client_ip') ? get_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $this->method   = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->path     = $this->requestPath();

        if (!in_array($this->method, ['GET', 'HEAD'], true)) {
            $this->fail(405, '公开读接口仅支持 GET / HEAD', 'method_not_allowed');
        }

 // 站点级开关（settings.api_public_read_enabled = 0 时关闭公开读）
        if (trim((string)site_config('api_public_read_enabled', '0')) !== '1') {
            $this->fail(503, '公开读接口已关闭', 'public_read_disabled');
        }

        $appKey = trim((string)($this->header('X-App-Key') ?? ''));
        if ($appKey !== '') {
            $app = $this->model->findByKey($appKey);
            if (!$app) {
                $this->fail(401, '无效的接口凭证', 'invalid_app');
            }
            if ((int)($app['status'] ?? 0) !== 1) {
                $this->fail(403, '接口应用已停用', 'app_disabled');
            }
            $this->app = $app;

            $appRate = (int)($app['app_rate_limit'] ?? self::DEFAULT_APP_RATE_LIMIT);
            if ($appRate <= 0) {
                $appRate = self::DEFAULT_APP_RATE_LIMIT;
            }
            $mainRate = $this->model->hitBucket('app:' . $appKey, '', $appRate, self::RATE_WINDOW);
            $this->sendHeader('X-RateLimit-Limit: ' . $appRate);
            $this->sendHeader('X-RateLimit-Remaining: ' . (int)$mainRate['remaining']);
            if (!$mainRate['allowed']) {
                $this->sendHeader('Retry-After: ' . (int)$mainRate['retry_after']);
                $this->fail(429, '应用请求过于频繁，请稍后重试', 'rate_limited');
            }
            $dailyQuota = (int)($app['daily_quota'] ?? self::DEFAULT_DAILY_QUOTA);
            if ($dailyQuota > 0) {
                $daily = $this->model->hitBucket('daily:' . $appKey, '', $dailyQuota, self::DAY_WINDOW);
                $this->sendHeader('X-RateLimit-Daily-Remaining: ' . (int)$daily['remaining']);
                if (!$daily['allowed']) {
                    $this->fail(429, '今日调用配额已用尽', 'daily_quota_exceeded');
                }
            }
            $this->model->touchLastUsed($appKey);
        } else {
            $ipLimit = (int)site_config('api_public_rate_limit', self::PUBLIC_READ_IP_LIMIT);
            if ($ipLimit <= 0) {
                $ipLimit = self::PUBLIC_READ_IP_LIMIT;
            }
            $bucket = $this->model->hitBucket('__public_read__', $this->clientIp, $ipLimit, self::RATE_WINDOW);
            $this->sendHeader('X-RateLimit-Limit: ' . $ipLimit);
            $this->sendHeader('X-RateLimit-Remaining: ' . (int)$bucket['remaining']);
            if (!$bucket['allowed']) {
                $this->sendHeader('Retry-After: ' . (int)$bucket['retry_after']);
                $this->fail(429, '请求过于频繁，请稍后重试', 'rate_limited');
            }
        }

        $this->sendHeader('Cache-Control: public, max-age=60');
        return $this->app;
    }

 // ================================================================
 // 会员登录 / 会员读 / 写入
 // ================================================================

 /** 会员态守卫公共初始化 */
    private function initGuard($route, $scope)
    {
        $this->currentRoute = (string)$route;
        $this->currentScope = (string)$scope;
        $this->clientIp = function_exists('get_client_ip') ? get_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $this->method   = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->path     = $this->requestPath();
    }

 /**
 * 登录时服务端裁决可签发的会员 Token scope（客户端不可自封）
 *
 * member.read 为身份基线；写入类 scope 仅当本次登录识别的应用已获相应授权时派生，
 * 从而形成「应用 scope → 令牌 scope → 端点强制校验」的完整授权链。
 * @return string[]
 */
    public function grantedTokenScopes()
    {
        $scopes = ['member.read'];
        if ($this->app) {
            foreach (['guestbook.write', 'business.write'] as $s) {
                if ($this->hasScope($this->app, $s)) {
                    $scopes[] = $s;
                }
            }
        }
        return $scopes;
    }

 /** 会员令牌 scope 强制校验（端点授权链最后一环） */
    private function requireTokenScope(array $ctx, $scope)
    {
        if (!in_array((string)$scope, (array)($ctx['scopes'] ?? []), true)) {
            $this->fail(403, '会员令牌无权访问该接口：缺少 scope ' . $scope, 'token_scope_denied');
        }
    }

 /**
 * 可选 X-App-Key 识别 + 分层限流（会员态/写入共用，不要求 app_secret）
 * 有 app_key：按应用主限流；无 app_key：按 IP 限流。
 * @return string 实际 app_key（匿名返回 ''）
 */
    private function optionalAppGuard($bucket, $limit)
    {
        $appKey = trim((string)($this->header('X-App-Key') ?? ''));
        if ($appKey !== '') {
            $app = $this->model->findByKey($appKey);
            if (!$app) {
                $this->fail(401, '无效的接口凭证', 'invalid_app');
            }
            if ((int)($app['status'] ?? 0) !== 1) {
                $this->fail(403, '接口应用已停用', 'app_disabled');
            }
            $this->app = $app;
            $rate = (int)($app['app_rate_limit'] ?? self::DEFAULT_APP_RATE_LIMIT);
            if ($rate <= 0) {
                $rate = self::DEFAULT_APP_RATE_LIMIT;
            }
            $b = $this->model->hitBucket('app:' . $appKey, '', $rate, self::RATE_WINDOW);
            $this->sendHeader('X-RateLimit-Limit: ' . $rate);
            $this->sendHeader('X-RateLimit-Remaining: ' . (int)$b['remaining']);
            if (!$b['allowed']) {
                $this->fail(429, '应用请求过于频繁，请稍后重试', 'rate_limited');
            }
            $this->model->touchLastUsed($appKey);
            return $appKey;
        }
        $b = $this->model->hitBucket($bucket, $this->clientIp, (int)$limit, self::RATE_WINDOW);
        $this->sendHeader('X-RateLimit-Limit: ' . (int)$limit);
        $this->sendHeader('X-RateLimit-Remaining: ' . (int)$b['remaining']);
        if (!$b['allowed']) {
            $this->sendHeader('Retry-After: ' . (int)$b['retry_after']);
            $this->fail(429, '请求过于频繁，请稍后重试', 'rate_limited');
        }
        return '';
    }

 /**
 * 会员登录守卫：仅 POST，站点/API 开关，IP 或应用限流，不要求 Token
 * @param string $route
 * @return string app_key（匿名返回 ''）
 */
    public function loginGuard($route = '')
    {
        $this->initGuard($route, 'member.login');
        if ($this->method !== 'POST') {
            $this->fail(405, '登录接口仅支持 POST', 'method_not_allowed');
        }
        if ((string)site_config('member_login', '1') !== '1') {
            $this->fail(503, '会员登录已关闭', 'login_disabled');
        }
        if (trim((string)site_config('api_member_login_enabled', '0')) !== '1') {
            $this->fail(503, 'API 会员登录已关闭', 'login_disabled');
        }
        $this->sendHeader('Cache-Control: no-store');
        return $this->optionalAppGuard('__member_login__', self::MEMBER_IP_LIMIT);
    }

 /**
 * 会员读守卫：Bearer 不透明令牌 + 实时查库版本校验
 * @param string $route
 * @return array|null 会员上下文（member/member_id/role_id/permissions/scopes 等）
 */
    public function memberGuard($route = '')
    {
        $this->initGuard($route, 'member.read');
        if (!in_array($this->method, ['GET', 'HEAD', 'POST'], true)) {
            $this->fail(405, '会员接口仅支持 GET / HEAD / POST', 'method_not_allowed');
        }
        if (trim((string)site_config('api_member_read_enabled', '0')) !== '1') {
            $this->fail(503, '会员接口已关闭', 'member_api_disabled');
        }
        $appKey = $this->optionalAppGuard('__member_read__', self::MEMBER_IP_LIMIT);
        $ctx    = $this->resolveBearer($appKey);
        if (!$ctx) {
            $this->fail(401, '需要有效的会员令牌', 'invalid_token');
        }
        $this->requireTokenScope($ctx, 'member.read');
        $this->setMemberId($ctx['member_id']);
        $this->sendHeader('Cache-Control: private, no-store');
        return $ctx;
    }

 /** 解析 Authorization: Bearer <64 hex>，实时校验后返回上下文 */
    private function resolveBearer($appKey)
    {
        $auth = trim((string)($this->header('Authorization') ?? ''));
        if ($auth === '' || !preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $auth, $m)) {
            return null;
        }
        try {
            return (new \qbcms\Core\Auth\MemberTokenService())->resolve($m[1], $appKey);
        } catch (\Throwable $e) {
            return null;
        }
    }

 /**
 * 写入守卫：默认关闭、POST、幂等键、端点级开关、会员或匿名代签判定
 *
 * @param string $route
 * @param array $options scope / switch / require_member
 * @return array 幂等上下文：app_key / idempotency_key / route / member_id / ctx / consent_version
 */
    public function writeGuard($route = '', array $options = [])
    {
        $scope = (string)($options['scope'] ?? 'guestbook.write');
        $this->initGuard($route, $scope);
        if ($this->method !== 'POST') {
            $this->fail(405, '写入接口仅支持 POST', 'method_not_allowed');
        }
        if (trim((string)site_config('api_write_enabled', '0')) !== '1') {
            $this->fail(503, 'API 写入接口默认关闭，请先在站点设置中启用', 'api_write_disabled');
        }
        $switch = (string)($options['switch'] ?? '');
        if ($switch !== '' && trim((string)site_config($switch, '0')) !== '1') {
            $this->fail(503, '该写入端点未启用', 'endpoint_disabled');
        }

        $key = trim((string)($this->header('Idempotency-Key') ?? ''));
        if ($key === '' || !preg_match('/^[A-Za-z0-9_-]{8,96}$/', $key)) {
            $this->fail(400, '缺少或非法 Idempotency-Key（8~96 位字母、数字、下划线或连字符）', 'bad_idempotency_key');
        }

        $limit = (int)site_config('api_write_rate_limit', self::WRITE_IP_LIMIT);
        if ($limit <= 0) {
            $limit = self::WRITE_IP_LIMIT;
        }
        $appKey = $this->optionalAppGuard('__api_write__', $limit);
        $ctx    = $this->resolveBearer($appKey);

 // 应用级独立 scope：显式携带 app_key 的应用必须被授予该写入 scope
        if ($this->app && !$this->hasScope($this->app, $scope)) {
            $this->fail(403, '应用无权访问该写入接口：缺少 scope ' . $scope, 'scope_denied');
        }
 // 会员令牌级 scope：写入端点授权链最后一环（匿名服务端代签路径由 guard 独立校验）
        if ($ctx) {
            $this->requireTokenScope($ctx, $scope);
        }

        if (!empty($options['require_member'])) {
            if (!$ctx) {
                $this->fail(401, '该写入端点需要会员令牌', 'invalid_token');
            }
        } elseif (!$ctx) {
 // 匿名写入：必须显式开启应用级 allow_anonymous_write，且由调用方服务端代签。
 // 复用 guard 的完整 HMAC 链（timestamp/nonce/bodySha256/签名/写入 scope），
 // 客户端永不持有 app_secret，避免仅凭公开 app_key + 验证码被批量刷。
            if (!$this->app || (int)($this->app['allow_anonymous_write'] ?? 0) !== 1) {
                $this->fail(403, '匿名写入已关闭，请携带会员令牌或由应用开启代提交', 'anonymous_write_disabled');
            }
            $this->guard($scope);
        }

        $idem = [
            'app_key'         => $appKey,
            'idempotency_key' => $key,
            'route'           => (string)$route,
            'member_id'       => $ctx ? $ctx['member_id'] : 0,
            'ctx'             => $ctx,
            'consent_version' => trim((string)site_config('api_consent_version', '')),
        ];

 // 幂等回放先于内容频控：同一 Idempotency-Key 的合法重复提交应回放首响应，
 // 而不是被「相同内容频控」累计成 429；回放命中即终止，不消耗频控桶。
        $this->replayIdempotency($idem);

 // 内容哈希频控：同 IP + 同请求体 5 分钟内最多 3 次，抑制重复内容刷写
        $contentKey = substr(hash('sha256', $this->clientIp . '|' . $this->rawBody()), 0, 40);
        $contentHit = $this->model->hitBucket('__write_content__', $contentKey, 3, 300);
        if (!$contentHit['allowed']) {
            $this->fail(429, '相同内容提交过于频繁，请稍后重试', 'content_rate_limited');
        }

        if ($ctx) {
            $this->setMemberId($ctx['member_id']);
        }
        $this->sendHeader('Cache-Control: no-store');
        return $idem;
    }

 /** 解析 JSON 请求体（写入端点统一使用 JSON） */
    public function jsonBody()
    {
        $raw = $this->rawBody();
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->fail(400, '请求体必须是 JSON 对象', 'bad_json');
        }
        return $data;
    }

 /** 协议与隐私版本校验（站点配置非空时所有写入端点统一强制） */
    public function assertConsent(array $idem, array $body)
    {
        $version = (string)($idem['consent_version'] ?? '');
        if ($version !== '' && (string)($body['consent_version'] ?? '') !== $version) {
            $this->fail(422, '需要同意当前协议版本：' . $version, 'consent_required');
        }
    }

 /** 检查幂等键：命中则回放首响应（内部会终止请求） */
    public function replayIdempotency(array $idem)
    {
        $row = $this->model->getIdempotency(
            $idem['app_key'],
            $idem['idempotency_key'],
            (string)($idem['route'] ?? ''),
            (int)($idem['member_id'] ?? 0)
        );
        if (!$row || (int)($row['response_code'] ?? 0) === 0) {
            return;
        }
        $this->emitReplay($row);
    }

 /** 原子预占幂等键；已完成则回放，处理中返回 409，避免并发双写。 */
    public function claimIdempotency(array $idem)
    {
        $claim = $this->model->reserveIdempotency([
            'app_key'         => (string)($idem['app_key'] ?? ''),
            'idempotency_key' => (string)($idem['idempotency_key'] ?? ''),
            'route'           => (string)($idem['route'] ?? ''),
            'member_id'       => (int)($idem['member_id'] ?? 0),
            'consent_version' => (string)($idem['consent_version'] ?? ''),
        ]);
        if ($claim['state'] === 'completed') {
            $this->emitReplay($claim['row']);
        }
        if ($claim['state'] === 'pending') {
            $this->sendHeader('Retry-After: 1');
            $this->fail(409, '相同 Idempotency-Key 的请求正在处理中，请稍后重试', 'idempotency_in_progress');
        }
        if ($claim['state'] === 'error') {
            $this->fail(503, '幂等存储暂不可用，请稍后重试', 'idempotency_unavailable');
        }
        $this->idemInFlight = $idem;
        $this->idemCompleted = false;
        register_shutdown_function(function () {
            if ($this->idemInFlight !== null && !$this->idemCompleted) {
                $this->model->releaseIdempotency(
                    (string)($this->idemInFlight['app_key'] ?? ''),
                    (string)($this->idemInFlight['idempotency_key'] ?? ''),
                    (string)($this->idemInFlight['route'] ?? ''),
                    (int)($this->idemInFlight['member_id'] ?? 0)
                );
            }
        });
    }

 /** 输出已完成的首响应（回放与并发完成共用） */
    private function emitReplay(array $row)
    {
        $body = json_decode((string)($row['response_body'] ?? '{}'), true);
        if (!is_array($body)) {
            $body = ['code' => (int)($row['response_code'] ?? 200), 'success' => true, 'data' => []];
        }
        $this->sendHeader('X-Idempotent-Replay: 1');
        $this->writeAudit((int)($row['response_code'] ?? 200));
        $this->sendJson((int)($row['response_code'] ?? 200), $body);
    }

 /** 保存幂等首响应（在 ok 之前调用，ok 会终止请求） */
    public function saveIdempotency(array $idem, array $data, $code = 200)
    {
        $body = [
            'code'    => (int)$code,
            'success' => true,
            'data'    => $data,
            'meta'    => ['request_id' => $this->requestId],
        ];
        $saved = $this->model->saveIdempotency([
            'app_key'         => (string)($idem['app_key'] ?? ''),
            'idempotency_key' => (string)($idem['idempotency_key'] ?? ''),
            'route'           => (string)($idem['route'] ?? ''),
            'member_id'       => (int)($idem['member_id'] ?? 0),
            'consent_version' => (string)($idem['consent_version'] ?? ''),
            'response_code'   => (int)$code,
            'response_body'   => json_encode($body, JSON_UNESCAPED_UNICODE),        ]);
        if ($saved) {
            $this->idemCompleted = true;
            $this->idemInFlight = null;
        }
        return $body;
    }

 /** 输出已构造好的响应体（幂等首响应与回放共用同一形状） */
    public function emit($httpCode, array $body)
    {
        $this->writeAudit((int)$httpCode);
        $this->json((int)$httpCode, $body);
    }

 /** 输出 JSON（供幂等回放复用 json 的出口逻辑） */
    private function sendJson($httpCode, array $body)
    {
        $this->json((int)$httpCode, $body);
    }

 /**
 * OPTIONS 预检：仅对已启用应用的 cors_origins 白名单回允许头，不鉴权、不限流
 * @param string $origin Origin 请求头
 * @return bool 是否命中白名单
 */
    public function corsPreflight($origin)
    {
        $origin = trim((string)$origin);
        if ($origin === '') {
            return false;
        }
        if ($this->corsOriginsAllow($origin)) {
            if (!$this->app) {
                $this->sendHeader('Access-Control-Allow-Origin: ' . $origin);
                $this->sendHeader('Vary: Origin');
            } else {
                $this->applyCors($origin, true);
            }
            $this->sendHeader('Access-Control-Allow-Methods: GET, HEAD, POST, OPTIONS');
            $this->sendHeader('Access-Control-Allow-Headers: Content-Type, X-App-Key, If-None-Match, Authorization, Idempotency-Key, X-Nonce, X-Timestamp, X-Sign, X-Body-Sha256');
            $this->sendHeader('Access-Control-Max-Age: 600');
            return true;
        }
        return false;
    }

 /**
 * 公开读跨域：无 app_key 时按启用应用的 cors_origins 白名单判定（不归属审计应用）
 * @param string $origin
 * @return bool
 */
    public function applyPublicCors($origin)
    {
        $origin = trim((string)$origin);
        if ($origin === '') {
            return false;
        }
        if ($this->app) {
            return $this->applyCors($origin, false);
        }
        if (!$this->corsOriginsAllow($origin)) {
            return false;
        }
        $this->sendHeader('Access-Control-Allow-Origin: ' . $origin);
        $this->sendHeader('Vary: Origin');
        return true;
    }

 /**
 * Origin 是否命中任一启用应用的 cors_origins 白名单
 * @param string $origin
 * @return bool
 */
    private function corsOriginsAllow($origin)
    {
        try {
            foreach ($this->model->getAll() as $app) {
                if ((int)($app['status'] ?? 0) !== 1) {
                    continue;
                }
                if (self::originsMatch((string)($app['cors_origins'] ?? ''), $origin)) {
                    return true;
                }
            }
        } catch (\Throwable $e) { /* 白名单异常一律不放行 */ }
        return false;
    }

 /**
 * 响应 CORS 头（仅当当前应用白名单命中 Origin）
 * @param string $origin
 * @param bool $preflight
 * @return bool
 */
    public function applyCors($origin, $preflight = false)
    {
        $origin = trim((string)$origin);
        if ($origin === '' || !$this->app) {
            return false;
        }
        if (!self::originsMatch((string)($this->app['cors_origins'] ?? ''), $origin)) {
            return false;
        }
        $this->sendHeader('Access-Control-Allow-Origin: ' . $origin);
        $this->sendHeader('Vary: Origin');
        if ($preflight) {
            $this->sendHeader('Access-Control-Allow-Methods: GET, HEAD, POST, OPTIONS');
            $this->sendHeader('Access-Control-Allow-Headers: Content-Type, X-App-Key, If-None-Match, Authorization, Idempotency-Key, X-Nonce, X-Timestamp, X-Sign, X-Body-Sha256');
            $this->sendHeader('Access-Control-Max-Age: 600');
        }
        return true;
    }

 /**
 * Origin 是否命中白名单（支持 * 及逗号/空白分隔的精确 Origin）
 * @param string $raw
 * @param string $origin
 * @return bool
 */
    public static function originsMatch($raw, $origin)
    {
        $raw = trim((string)$raw);
        $origin = trim((string)$origin);
        if ($raw === '' || $origin === '') {
            return false;
        }
        if ($raw === '*') {
            return true;
        }
        foreach (preg_split('/[\s,]+/', $raw) as $item) {
            if (strcasecmp(trim((string)$item), $origin) === 0) {
                return true;
            }
        }
        return false;
    }

 /**
 * 判断 If-None-Match 是否命中给定 ETag
 * @param string $etag
 * @return bool
 */
    public function etagMatches($etag)
    {
        $inm = (string)($this->header('If-None-Match') ?? '');
        if ($inm === '') {
            return false;
        }
        foreach (explode(',', $inm) as $part) {
            $part = trim($part);
            if ($part === '*' || $part === $etag || ltrim($part, 'W/') === ltrim($etag, 'W/')) {
                return true;
            }
        }
        return false;
    }

 /**
 * 输出 ETag 头
 * @param string $etag
 */
    public function sendEtag($etag)
    {
        $this->sendHeader('ETag: ' . (string)$etag);
    }

 /**
 * 输出 304 Not Modified（不写审计、不输出正文）
 * @param string $etag
 */
    public function notModified($etag)
    {
        $this->sendEtag($etag);
        $this->sendHeader('Cache-Control: public, max-age=60');
        http_response_code(304);
        exit;
    }

 /**
 * 计算待签名字符串（供联调工具复现，暴露为公开方法便于自测）
 * @param string $appKey
 * @param string $timestamp
 * @param string|null $bodyHash 为空则按当前请求体计算
 * @param string|null $nonce 为空则读取 X-Nonce
 * @return string
 */
    public function stringToSign($appKey, $timestamp, $bodyHash = null, $nonce = null)
    {
        if ($bodyHash === null) {
            $bodyHash = $this->bodySha256();
        }
        if ($nonce === null) {
            $nonce = trim((string)($this->header('X-Nonce') ?? ''));
        }
        return implode("\n", [
            (string)$appKey,
            (string)$timestamp,
            $this->method,
            $this->path,
            $this->canonicalQuery(),
            (string)$bodyHash,
            (string)$nonce,
        ]);
    }

 /**
 * 业务查询参数的规范化字符串（key 升序、值已由 PHP 解码、以 & 连接）
 * @return string
 */
    public function canonicalQuery()
    {
        $params = [];
        foreach ($_GET as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            if (in_array($k, self::SIGN_EXCLUDED_QUERY_KEYS, true)) {
                continue;
            }
            if ($k !== '' && $k[0] === '_') {
                continue;
            }
            if (is_array($v)) {
                foreach ($v as $item) {
                    $params[] = $k . '[]=' . (string)$item;
                }
                continue;
            }
            $params[] = $k . '=' . (string)$v;
        }
        usort($params, function ($a, $b) {
            $ka = substr($a, 0, strpos($a, '='));
            $kb = substr($b, 0, strpos($b, '='));
            if ($ka === $kb) {
                return strcmp($a, $b);
            }
            return strcmp($ka, $kb);
        });
        return implode('&', $params);
    }

 /**
 * 与 Router::parseUri 同优先级解析请求路径（IIS 重写与 Apache 一致）
 * @return string
 */
    public function requestPath()
    {
        $uri = $_SERVER['HTTP_X_ORIGINAL_URL']
            ?? $_SERVER['UNENCODED_URL']
            ?? $_SERVER['REQUEST_URI']
            ?? '/';
        $path = parse_url((string)$uri, PHP_URL_PATH);
        $path = (string)($path ?: '/');
        $scriptDir = rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($scriptDir !== '' && $scriptDir !== '/' && strpos(ltrim($path, '/'), ltrim($scriptDir, '/')) === 0) {
            $path = '/' . ltrim(substr(ltrim($path, '/'), strlen(ltrim($scriptDir, '/'))), '/');
        }
        return $path === '' ? '/' : $path;
    }

 /**
 * 当前请求唯一标识
 * @return string
 */
    public function requestId()
    {
        return $this->requestId;
    }

 /**
 * 设置当前请求关联的会员 ID（供审计日志使用）
 * @param int $memberId
 */
    public function setMemberId($memberId)
    {
        $this->memberId = max(0, (int)$memberId);
    }

 /**
 * 当前已认证应用（未认证时返回 null）
 * @return array|null
 */
    public function currentApp()
    {
        return $this->app;
    }

 /**
 * 成功响应（业务侧统一出口）
 * @param mixed $data
 * @param array $meta
 */
    public function ok($data, array $meta = [])
    {
        $this->writeAudit(200);
        $this->json(200, [
            'code'    => 0,
            'success' => true,
            'data'    => $data,
            'meta'    => array_merge([
                'time'       => time(),
                'request_id' => $this->requestId,
                'app'        => $this->app['app_key'] ?? '',
            ], $meta),
        ]);
    }

 /**
 * 失败响应（业务侧参数错误等可主动调用）
 * @param int $httpCode
 * @param string $message
 * @param string $error 机器可读错误标识
 * @param array $extra
 */
    public function fail($httpCode, $message, $error = '', array $extra = [])
    {
 // 仅鉴权类失败计入全局失败频控，避免合法请求误伤
        static $authErrors = [
            'missing_credential', 'bad_nonce', 'invalid_app', 'app_disabled',
            'bad_timestamp', 'expired_timestamp', 'bad_body_hash', 'missing_body_hash',
            'bad_signature', 'replay_nonce',
        ];
        if (in_array($error, $authErrors, true)) {
            try {
                $this->model->hitBucket('__auth_fail__', $this->clientIp, self::AUTH_FAIL_LIMIT, self::RATE_WINDOW);
            } catch (\Throwable $e) { /* 频控失败不阻断错误响应 */ }
        }
        $this->writeAudit((int)$httpCode);
        $body = [
            'code'    => (int)$httpCode,
            'success' => false,
            'message' => (string)$message,
            'meta'    => ['request_id' => $this->requestId],
        ];
        if ($error !== '') {
            $body['error'] = $error;
        }
        if (!empty($extra)) {
            $body['details'] = $extra;
        }
        $this->json((int)$httpCode, $body);
    }

 // ================================================================
 // 内部工具
 // ================================================================

 /**
 * 写调用审计日志
 * @param int $httpCode
 */
    private function writeAudit($httpCode)
    {
        $this->model->logCall([
            'request_id' => $this->requestId,
            'app_key'    => (string)($this->app['app_key'] ?? ($this->header('X-App-Key') ?? '')),
            'route'      => $this->currentRoute !== '' ? $this->currentRoute : $this->path,
            'action'     => $this->currentRoute !== '' ? $this->currentRoute : (string)($_GET['a'] ?? ''),
            'scope'      => $this->currentScope,
            'member_id'  => $this->memberId,
            'http_code'  => (int)$httpCode,
            'latency_ms' => (int)round((microtime(true) - $this->startedAt) * 1000),
            'ip'         => $this->clientIp,
            'ua'         => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250),
        ]);
    }

 /**
 * 原始请求体 SHA256（空 body 约定为空串）
 * @return string
 */
    private function bodySha256()
    {
        $raw = $this->rawBody();
        return $raw === '' ? '' : hash('sha256', $raw);
    }

 /**
 * 读取原始请求体（缓存）
 * @return string
 */
    private function rawBody()
    {
        if ($this->rawBody === null) {
            $raw = @file_get_contents('php://input');
            $this->rawBody = $raw === false ? '' : $raw;
        }
        return $this->rawBody;
    }

 /**
 * 发送 HTTP 响应头（CLI 或已输出时静默跳过）
 * @param string $line
 */
    public function sendHeader($line)
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header($line);
        }
    }

 /**
 * 读取请求头（兼容不同 SAPI 的 HTTP_ 前缀与大小写）
 * @param string $name 形如 X-App-Key
 * @return string|null
 */
    private function header($name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$key])) {
            return (string)$_SERVER[$key];
        }
        $redirect = 'REDIRECT_' . $key;
        if (isset($_SERVER[$redirect])) {
            return (string)$_SERVER[$redirect];
        }
        return null;
    }

 /**
 * 解析应用已授权的 scope（白名单过滤，默认拒绝）
 * @param array|string $appOrRaw
 * @return string[]
 */
    public static function parseScopes($appOrRaw)
    {
        $raw = is_array($appOrRaw) ? (string)($appOrRaw['scope'] ?? '') : (string)$appOrRaw;
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        $tokens  = is_array($decoded) ? $decoded : preg_split('/[\s,]+/', $raw);
        $out = [];
        foreach ((array)$tokens as $token) {
            $token = trim((string)$token);
            if ($token === '' || $token === '*') {
                continue;
            }
            $allowed = in_array($token, self::ALLOWED_SCOPES, true);
            if (!$allowed && substr($token, -1) === '*') {
                $prefix = substr($token, 0, -1);
                foreach (self::ALLOWED_SCOPE_PREFIXES as $p) {
                    if ($prefix === $p) {
                        $allowed = true;
                        break;
                    }
                }
            }
            if ($allowed && !in_array($token, $out, true)) {
                $out[] = $token;
            }
        }
        return $out;
    }

 /**
 * scope 判定：默认拒绝；精确匹配，或已登记前缀通配。
 * @param array $app
 * @param string $scope
 * @return bool
 */
    private function hasScope(array $app, $scope)
    {
        $scopes = self::parseScopes($app);
        if ($scopes === []) {
            return false;
        }
        foreach ($scopes as $granted) {
            if ($granted === $scope) {
                return true;
            }
            if (substr($granted, -1) === '*') {
                $prefix = substr($granted, 0, -1);
                if ($prefix !== '' && strpos((string)$scope, $prefix) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

 /**
 * 输出 JSON 并终止
 * @param int $httpCode
 * @param array $body
 */
    private function json($httpCode, array $body)
    {
        if (function_exists('json_output')) {
            json_output($body, (int)$httpCode);
            return;
        }
        http_response_code((int)$httpCode);
        $this->sendHeader('Content-Type: application/json; charset=utf-8');
 // 让浮点按最短形式输出（1.3333 而不是 1.3332999999999999）
        ini_set('serialize_precision', '-1');
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    }

 /**
 * 数据库实例（供业务控制器复用，避免重复取单例）
 * @return Database
 */
    public function db()
    {
        return Database::getInstance();
    }
}
