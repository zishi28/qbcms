<?php
/**
 * Webhook - 内容事件出站订阅
 *
 * 定位：无头前端的「内容变了」通知通道。后台任何内容变更（发布/更新/下线/删除）
 * 都落到一行队列记录，再由本类按订阅配置签名投递；失败按退避重试，逐次留日志。
 *
 * 事件
 * content.published   发布（新建即发布、草稿转发布、单页/专题/自定义模型同一口径）
 * content.updated     已发布内容的正文/字段更新
 * content.unpublished 下线（发布 → 草稿）
 * content.deleted     删除
 *
 * 投递
 * POST 订阅地址，JSON 体，头：
 * X-QBCMS-Event: 事件名
 * X-QBCMS-Delivery: 投递 ID（同一队列行多次重试保持不变）
 * X-QBCMS-Attempt: 第几次尝试（从 1 起）
 * X-QBCMS-Signature: sha256=<hex hmac_sha256(raw_body, 订阅密钥)>
 * User-Agent: QBCMS-Webhook/2.0
 *
 * 共享主机降级：不做常驻进程、不依赖 cron。请求结束（shutdown）时顺手处理队列，
 * 单次最多 $MAX_PER_RUN 条、总耗时不超过 $BUDGET 秒；剩余的下次请求继续发，
 * 后台「Webhook 订阅」页也有「立即处理队列」按钮兜底。
 *
 * @package qbcms\Core\Api
 */
namespace qbcms\Core\Api;

use qbcms\Core\Database;
use qbcms\Core\Db\WebhookSchema;

class Webhook
{
 /** 支持的事件（键 = 事件名，值 = 显示名） */
    const EVENTS = [
        'content.published'   => '内容发布',
        'content.updated'     => '内容更新',
        'content.unpublished' => '内容下线',
        'content.deleted'     => '内容删除',
    ];

 /** 单次请求结束时可处理的最大投递条数 */
    const MAX_PER_RUN = 4;

 /** 单次请求结束时的投递时间预算（秒） */
    const BUDGET = 2.0;

 /** 默认超时（秒） */
    const DEFAULT_TIMEOUT = 5;

 /** 默认最大重试次数 */
    const DEFAULT_RETRY = 3;

 /** @var bool 开关与队列状态的一次性判定 */
    private static $armed = null;

    /**
     * 请求期初始化：仅登记 shutdown 钩子，不做任何 IO
     *
     * @return void
     */
    public static function boot()
    {
        if (self::$armed !== null) {
            return;
        }
        self::$armed = false;
        if (!self::enabled()) {
            return;
        }
        self::$armed = true;
        register_shutdown_function([__CLASS__, 'flushOnShutdown']);
    }

 /**
 * 开关（站点设置 webhook_enabled，默认关）
 *
 * @return bool
 */
    public static function enabled()
    {
        return (string)site_config('webhook_enabled', '0') === '1';
    }

 /**
 * 请求结束时是否顺带投递（站点设置 webhook_shutdown_flush，默认开）
 *
 * 没有 fastcgi_finish_request 的环境（IIS/CGI）里，这段投递会占着请求不结束，
 * 订阅方慢就会拖慢后台保存；这类环境可关掉它，改由计划任务跑
 * php app/Console/webhook_flush.php 定时清队列。
 *
 * @return bool
 */
    public static function shutdownFlushEnabled()
    {
        return (string)site_config('webhook_shutdown_flush', '1') === '1';
    }

 /**
 * 是否允许订阅内网地址（站点设置 webhook_allow_private_network，默认禁）
 *
 * 只给「接收端在同一台机器/同一内网」的自建场景开；对外站点不要开。
 *
 * @return bool
 */
    public static function allowPrivateNetwork()
    {
        return (string)site_config('webhook_allow_private_network', '0') === '1';
    }

 /**
 * 订阅地址安全校验（防 SSRF）
 *
 * 拦的不是"有人乱填"，而是"后台权限被误用/被利用去请求内网服务"：
 * 回环、内网、链路本地、保留地址、以及域名解析到这些地址的情况，一律拒绝。
 *
 * @param string $url
 * @return string|null 有问题返回原因，可用返回 null
 */
    public static function urlProblem($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '订阅地址为空';
        }
        if (!preg_match('#^https?://#i', $url)) {
            return '订阅地址必须以 http:// 或 https:// 开头';
        }
        $host = parse_url($url, PHP_URL_HOST);
        $host = is_string($host) ? strtolower(trim($host, '[]')) : '';
        if ($host === '') {
            return '订阅地址缺少主机名';
        }
        if (self::allowPrivateNetwork()) {
            return null;
        }
        foreach (['localhost', 'localhost.localdomain', 'ip6-localhost', 'ip6-loopback'] as $name) {
            if ($host === $name) {
                return '订阅地址不能指向本机（' . $host . '）';
            }
        }
        foreach (['.local', '.localdomain', '.internal', '.lan', '.home', '.intranet'] as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return '订阅地址不能指向内网域名（' . $host . '）';
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::ipProblem($host);
        }
        if (strpos($host, '.') === false && $host !== '::1') {
 // 单标签主机名（如 intranet、web）基本只在内网解析
            return '订阅地址不能用内网单标签主机名（' . $host . '）';
        }
 // 域名：解析出来的每个地址都要过一遍，避免 A 记录指到内网
        $ips = [];
        $v4  = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        if (function_exists('dns_get_record')) {
            $v6 = @dns_get_record($host, DNS_AAAA);
            if (is_array($v6)) {
                foreach ($v6 as $rec) {
                    if (!empty($rec['ipv6'])) {
                        $ips[] = (string)$rec['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
 // 解析不出来就不发，避免运行期再解析到意料之外的地址
            return '订阅地址的域名无法解析（' . $host . '）';
        }
        foreach (array_unique($ips) as $ip) {
            $problem = self::ipProblem($ip);
            if ($problem !== null) {
                return '订阅地址解析到' . $problem . '（' . $host . ' → ' . $ip . '）';
            }
        }
        return null;
    }

 /**
 * 单个 IP 是否属于不可访问的地址段
 *
 * @param string $ip
 * @return string|null
 */
    private static function ipProblem($ip)
    {
        $ip = trim((string)$ip, '[]');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return '非法 IP';
        }
 // PHP 的 NO_PRIV_RANGE/NO_RES_RANGE 覆盖 10/8、172.16/12、192.168/16、127/8、169.254/16、0/8、组播、保留段
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return '内网或保留地址';
        }
 // IPv4 运营商级 NAT（100.64/10）与 PHP 判定口径不同，单独拦
        if (strpos($ip, ':') === false) {
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === ip2long('100.64.0.0')) {
                return '内网或保留地址';
            }
        } else {
            $bin = @inet_pton($ip);
            if ($bin !== false && strlen($bin) === 16) {
                $b0 = ord($bin[0]);
 // fc00::/7 唯一本地、fe80::/10 链路本地、::ffff:v4 映射
                if (($b0 & 0xFE) === 0xFC) {
                    return '内网或保留地址';
                }
                if ($b0 === 0xFE && (ord($bin[1]) & 0xC0) === 0x80) {
                    return '内网或保留地址';
                }
            }
        }
        return null;
    }

 /**
 * 内容变更统一入口（由 StaticHtml::trigger 与各控制器调用）
 *
 * @param string $type article|page|topic|model
 * @param mixed  $key 目标标识（int 或 ['id'=>int,...]）
 * @param string $action publish|edit|draft|delete
 * @return void
 */
    public static function onContentChange($type, $key, $action)
    {
        if (!self::enabled()) {
            return;
        }
        $action = (string)$action;
        if ($action === 'delete') {
            self::contentEvent((string)$type, $key, 'deleted');
            return;
        }
 // publish 原样透传（新建即发布 / 草稿转发布），edit 归为普通保存（发布中更新）
        $intent = ($action === 'publish') ? 'publish' : ($action === 'draft' ? 'draft' : 'save');
        self::contentEvent((string)$type, $key, $intent);
    }

 /**
 * 构造并投递一条内容事件
 *
 * @param string $model  模型名（article/page/topic/自定义模型名）
 * @param mixed  $key    int 或 ['id'=>int,'name'=>string]
 * @param string $intent save|draft|deleted|publish|unpublish
 * @return void
 */
    public static function contentEvent($model, $key, $intent)
    {
        if (!self::enabled()) {
            return;
        }
        $id = 0;
        if (is_array($key)) {
            $id = (int)($key['id'] ?? 0);
            if ($model === 'model' && !empty($key['name'])) {
                $model = (string)$key['name'];
            }
        } else {
            $id = (int)$key;
        }
        if ($id <= 0) {
            return;
        }
        if ($model === 'model') {
            return;
        }
        if ($intent === 'deleted') {
            self::emit('content.deleted', [
                'model' => (string)$model,
                'id'    => $id,
                'url'   => '',
            ]);
            return;
        }

 // 状态以库里为准：调用点不各自推断，避免「保存了但没发布」被判成发布
        $status = self::readStatus((string)$model, $id);
        if ($status === null) {
            return;
        }
        if ($status !== 1) {
            self::emit('content.unpublished', [
                'model'  => (string)$model,
                'id'     => $id,
                'status' => $status,
                'url'    => self::contentUrl((string)$model, $id),
            ]);
            return;
        }
        $event = ($intent === 'save') ? 'content.updated' : 'content.published';
        self::emit($event, [
            'model'  => (string)$model,
            'id'     => $id,
            'status' => $status,
            'url'    => self::contentUrl((string)$model, $id),
        ]);
    }

 /**
 * 发布/下线明确切换时的事件（后台状态开关走这条，避免整篇再读一遍）
 *
 * @param string $model
 * @param int    $id
 * @param int    $status 1=发布 0=草稿
 * @return void
 */
    public static function statusEvent($model, $id, $status)
    {
        if (!self::enabled()) {
            return;
        }
        $id = (int)$id;
        if ($id <= 0) {
            return;
        }
        self::emit((int)$status === 1 ? 'content.published' : 'content.unpublished', [
            'model'  => (string)$model,
            'id'     => $id,
            'status' => (int)$status,
            'url'    => self::contentUrl((string)$model, $id),
        ]);
    }

 /**
 * 写队列（事件 × 每个开启该事件的订阅 = 一行）
 *
 * @param string $event
 * @param array  $data
 * @return int 入队行数
 */
    public static function emit($event, array $data)
    {
        $event = (string)$event;
        if (!isset(self::EVENTS[$event])) {
            return 0;
        }
        $hooks = self::hooksFor($event);
        if ($hooks === []) {
            return 0;
        }
        $db    = Database::getInstance();
        $queue = $db->table(WebhookSchema::TABLE_QUEUE);
        $site  = function_exists('base_url') ? rtrim((string)base_url(), '/') : '';
        $body  = [
            'event' => $event,
            'time'  => date('c'),
            'site'  => ['name' => (string)site_config('site_name', ''), 'url' => $site],
            'data'  => $data,
        ];
        $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return 0;
        }
        $now = time();
        $n   = 0;
        foreach ($hooks as $h) {
            $db->insert(WebhookSchema::TABLE_QUEUE, [
                'webhook_id'  => (int)$h['id'],
                'event'       => $event,
                'payload'     => $payload,
                'attempts'    => 0,
                'next_try'    => $now,
                'status'      => 'pending',
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $n++;
        }
        return $n;
    }

 /**
 * 处理队列（同步投递，最多 $max 条、$budget 秒）
 *
 * @param int   $max
 * @param float $budget
 * @return array ['sent'=>int,'failed'=>int,'left'=>int]
 */
    public static function flush($max = self::MAX_PER_RUN, $budget = self::BUDGET)
    {
        $out = ['sent' => 0, 'failed' => 0, 'left' => 0];
        if (!self::enabled() || !self::tableReady()) {
            return $out;
        }
        $db     = Database::getInstance();
        $queue  = $db->table(WebhookSchema::TABLE_QUEUE);
        $hooks  = $db->table(WebhookSchema::TABLE_HOOKS);
        $deadline = microtime(true) + max(0.5, (float)$budget);
        $rows = $db->fetchAll(
            'SELECT * FROM ' . $queue . " WHERE status = 'pending' AND next_try <= ? ORDER BY id ASC LIMIT " . max(1, (int)$max),
            [time()]
        );
        foreach ($rows as $row) {
            if (microtime(true) > $deadline) {
                break;
            }
            $hook = $db->fetch('SELECT * FROM ' . $hooks . ' WHERE id = ?', [(int)$row['webhook_id']]);
            if (!$hook || (int)$hook['enabled'] !== 1) {
                $db->update(WebhookSchema::TABLE_QUEUE, [
                    'status'      => 'skipped',
                    'update_time' => time(),
                ], 'id = ?', [(int)$row['id']]);
                continue;
            }
            $result = self::deliver($hook, $row);
            $attempt = (int)$row['attempts'] + 1;
            if ($result['ok']) {
                $db->update(WebhookSchema::TABLE_QUEUE, [
                    'attempts'    => $attempt,
                    'status'      => 'done',
                    'update_time' => time(),
                ], 'id = ?', [(int)$row['id']]);
                $db->update(WebhookSchema::TABLE_HOOKS, [
                    'last_status' => (int)$result['code'],
                    'last_time'   => time(),
                    'update_time' => time(),
                ], 'id = ?', [(int)$hook['id']]);
                $out['sent']++;
                continue;
            }
            $maxRetry = max(0, (int)$hook['retry_max']);
            if ($attempt > $maxRetry) {
                $db->update(WebhookSchema::TABLE_QUEUE, [
                    'attempts'    => $attempt,
                    'status'      => 'failed',
                    'update_time' => time(),
                ], 'id = ?', [(int)$row['id']]);
                $db->exec(
                    'UPDATE ' . $hooks . ' SET fail_count = fail_count + 1, last_status = ?, last_time = ?, update_time = ? WHERE id = ?',
                    [(int)$result['code'], time(), time(), (int)$hook['id']]
                );
                $out['failed']++;
                continue;
            }
 // 退避：1 分钟起，按次数指数增长，最长 1 小时
            $delay = min(3600, 60 * (int)pow(2, max(0, $attempt - 1)));
            $db->update(WebhookSchema::TABLE_QUEUE, [
                'attempts'    => $attempt,
                'next_try'    => time() + $delay,
                'update_time' => time(),
            ], 'id = ?', [(int)$row['id']]);
            $db->exec(
                'UPDATE ' . $hooks . ' SET fail_count = fail_count + 1, last_status = ?, last_time = ?, update_time = ? WHERE id = ?',
                [(int)$result['code'], time(), time(), (int)$hook['id']]
            );
            $out['failed']++;
        }
        $out['left'] = (int)$db->fetchColumn(
            'SELECT COUNT(*) FROM ' . $queue . " WHERE status = 'pending'"
        );
        return $out;
    }

 /**
 * 请求结束时的队列处理
 *
 * @return void
 */
    public static function flushOnShutdown()
    {
        try {
            if (!self::enabled() || !self::tableReady()) {
                return;
            }
            if (!self::shutdownFlushEnabled()) {
 // 交给计划任务处理（app/Console/webhook_flush.php），不让后台请求替它等
                return;
            }
            $db = Database::getInstance();
            $pending = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table(WebhookSchema::TABLE_QUEUE) . " WHERE status = 'pending' AND next_try <= ?",
                [time()]
            );
            if ($pending <= 0) {
                return;
            }
 // 先把响应交给 Web：PHP-FPM 下可直接结束请求；IIS/CGI 下没有该函数，退化为
 // 在 shutdown 阶段投递，仍受 MAX_PER_RUN 与 BUDGET 约束
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            self::flush(self::MAX_PER_RUN, self::BUDGET);
        } catch (\Throwable $e) {
 // 后台通知失败不得影响正常请求
        }
    }

 /**
 * 单条投递：签名 POST，写日志
 *
 * @param array $hook 订阅行
 * @param array $row  队列行
 * @return array ['ok'=>bool,'code'=>int,'cost'=>int]
 */
    public static function deliver(array $hook, array $row)
    {
        $url = trim((string)$hook['url']);
        $body = (string)$row['payload'];
        $attempt = (int)$row['attempts'] + 1;
        $delivery = 'd-' . (int)$row['id'] . '-' . substr(hash('sha256', $body . '|' . $attempt), 0, 12);
        $timeout = (int)$hook['timeout'];
        if ($timeout < 1 || $timeout > 30) {
            $timeout = self::DEFAULT_TIMEOUT;
        }
        $headers = [
            'Content-Type: application/json; charset=utf-8',
            'User-Agent: QBCMS-Webhook/2.0',
            'X-QBCMS-Event: ' . (string)$row['event'],
            'X-QBCMS-Delivery: ' . $delivery,
            'X-QBCMS-Attempt: ' . $attempt,
            'X-QBCMS-Signature: sha256=' . self::sign($body, (string)$hook['secret']),
        ];
        $start = microtime(true);
        $code  = 0;
        $resp  = '';
 // 地址安全：保存时已校验，这里再挡一次，防止绕过控制器直接写库或 DNS 变更
        $problem = self::urlProblem($url);
        if ($url === '' || $problem !== null) {
            $resp = $problem !== null ? $problem : '订阅地址不是 http(s) URL';
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => implode("\r\n", $headers),
                    'content'       => $body,
                    'timeout'       => $timeout,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
 // 用流元数据读响应头：PHP 8.5 已弃用 $http_response_header，且这里必须老版本也能用
            $fp = @fopen($url, 'rb', false, $ctx);
            $raw = '';
            if (is_resource($fp)) {
                $meta = stream_get_meta_data($fp);
                foreach ((array)($meta['wrapper_data'] ?? []) as $line) {
                    if (preg_match('#^HTTP/\d\.\d\s+(\d{3})#', (string)$line, $m)) {
                        $code = (int)$m[1];
                    }
                }
                $raw = (string)stream_get_contents($fp);
                fclose($fp);
            }
            $resp = is_string($raw) ? $raw : '';
        }
        $cost = (int)round((microtime(true) - $start) * 1000);
        $ok   = ($code >= 200 && $code < 300);
        self::logAttempt($hook, $row, $attempt, $ok, $code, $cost, $resp);
        return [
            'ok'    => $ok,
            'code'  => $code,
            'cost'  => $cost,
            'error' => $code === 0 ? mb_substr(trim((string)$resp), 0, 120) : '',
        ];
    }

 /**
 * 写投递日志（响应体只留前 500 字，避免日志表膨胀）
 *
 * @return void
 */
    private static function logAttempt(array $hook, array $row, $attempt, $ok, $code, $cost, $resp)
    {
        try {
            $db = Database::getInstance();
            $db->insert(WebhookSchema::TABLE_LOGS, [
                'webhook_id'  => (int)$hook['id'],
                'event'       => (string)$row['event'],
                'url'         => (string)$hook['url'],
                'attempt'     => (int)$attempt,
                'success'     => $ok ? 1 : 0,
                'status_code' => (int)$code,
                'cost_ms'     => (int)$cost,
                'response'    => mb_substr(trim((string)$resp), 0, 500),
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
 // 日志写失败不影响投递结论
        }
    }

 /**
 * 签名：sha256=<hex hmac>
 *
 * @param string $body
 * @param string $secret
 * @return string
 */
    public static function sign($body, $secret)
    {
        return hash_hmac('sha256', (string)$body, (string)$secret);
    }

 /**
 * 开启某事件的订阅
 *
 * @param string $event
 * @return array
 */
    private static function hooksFor($event)
    {
        if (!self::tableReady()) {
            return [];
        }
        $db    = Database::getInstance();
        $table = $db->table(WebhookSchema::TABLE_HOOKS);
        $rows  = $db->fetchAll('SELECT * FROM ' . $table . ' WHERE enabled = 1 ORDER BY id ASC');
        $out   = [];
        foreach ($rows as $r) {
            $list = array_filter(array_map('trim', explode(',', (string)$r['events'])));
            if (in_array($event, $list, true) || in_array('*', $list, true)) {
                $out[] = $r;
            }
        }
        return $out;
    }

 /**
 * 表是否已就绪（老库未建表时静默返回 false，不抛错）
 *
 * @return bool
 */
    private static function tableReady()
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $ddl = new \qbcms\Core\Db\DDL();
            $ready = $ddl->hasTable(WebhookSchema::TABLE_HOOKS)
                && $ddl->hasTable(WebhookSchema::TABLE_QUEUE)
                && $ddl->hasTable(WebhookSchema::TABLE_LOGS);
        } catch (\Throwable $e) {
            $ready = false;
        }
        return $ready;
    }

 /**
 * 读内容状态：模型 → 表 → status 列；无 status 列视为已发布
 *
 * @param string $model
 * @param int    $id
 * @return int|null null 表示记录不存在
 */
    private static function readStatus($model, $id)
    {
        $db = Database::getInstance();
        try {
            if ($model === 'article') {
                $table = $db->table('articles');
            } elseif ($model === 'page') {
                $table = $db->table('pages');
            } elseif ($model === 'topic') {
                $table = $db->table('topics');
            } else {
                $dm = \qbcms\Core\DynamicModel::of($model);
                $table = $dm->fullTable();
            }
            $row = $db->fetch('SELECT * FROM ' . $table . ' WHERE id = ?', [(int)$id]);
            if (!$row) {
                return null;
            }
            return array_key_exists('status', $row) ? (int)$row['status'] : 1;
        } catch (\Throwable $e) {
            return null;
        }
    }

 /**
 * 内容前台地址（通知里带上，前端可直接抓取）
 *
 * @param string $model
 * @param int    $id
 * @return string
 */
    private static function contentUrl($model, $id)
    {
        $url = '';
        try {
            if ($model === 'article' && function_exists('article_url')) {
                $db  = Database::getInstance();
                $row = $db->fetch('SELECT * FROM ' . $db->table('articles') . ' WHERE id = ?', [(int)$id]);
                $url = $row ? (string)article_url($row) : '';
            } elseif ($model === 'page' && function_exists('page_url')) {
                $db  = Database::getInstance();
                $row = $db->fetch('SELECT * FROM ' . $db->table('pages') . ' WHERE id = ?', [(int)$id]);
                $url = $row ? (string)page_url($row) : '';
            } elseif (function_exists('content_url')) {
                $url = (string)content_url($model, (int)$id);
            }
        } catch (\Throwable $e) {
 // 地址生成失败不影响事件本身
            return '';
        }
        if ($url === '') {
            return '';
        }
 // 订阅方通常在别的域名下抓取，统一给绝对地址
        if (strpos($url, 'http://') !== 0 && strpos($url, 'https://') !== 0) {
            $base = function_exists('base_url') ? rtrim((string)base_url(), '/') : '';
            $url  = $base . '/' . ltrim($url, '/');
        }
        return $url;
    }
}
