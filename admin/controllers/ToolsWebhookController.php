<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use qbcms\Core\Api\Webhook;
use qbcms\Core\Db\WebhookSchema;

/**
 * Webhook 订阅
 *
 * 定位：无头前端 / 第三方系统的「内容变了」通知配置台。
 * 一页管三件事：订阅（地址、密钥、事件、重试）、待发队列、投递日志。
 *
 * 权限：独立权限键 tools_webhook（与 API 调试台分开，避免只给调试权顺手拿到外发权）。
 * 安全约定：订阅密钥只在生成时完整显示一次，之后只回显前后各 4 位；
 * 留空提交 = 保留原密钥，避免编辑其他字段时把密钥冲掉。
 */
class ToolsWebhookController extends Controller
{
 /** 日志每页条数 */
    const LOG_PAGE_SIZE = 20;

    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
    }

 /**
 * 首页：订阅列表 + 队列 + 日志 + 表单
 */
    public function index()
    {
        if (!$this->hasPermission('tools_webhook')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $created = [];
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $created = $this->save();
        } else {
 // 首次打开即补表结构，老库升级后无需手动执行 SQL
            $created = WebhookSchema::ensure()['created'];
        }

        $db     = \qbcms\Core\Database::getInstance();
        $tables = $this->tablesReady();

        $hooks = [];
        $pending = 0;
        $failed  = 0;
        $done    = 0;
        $logs    = [];
        $page    = max(1, (int)input('page', 1, 'get'));
        $totalLogs = 0;
        if ($tables) {
            $hooks = $db->fetchAll('SELECT * FROM ' . $db->table(WebhookSchema::TABLE_HOOKS) . ' ORDER BY id ASC');
            foreach ($hooks as &$h) {
                $h['events_arr'] = array_values(array_filter(array_map('trim', explode(',', (string)$h['events']))));
                $h['secret_mask'] = $this->maskSecret((string)$h['secret']);
            }
            unset($h);
            $queue = $db->table(WebhookSchema::TABLE_QUEUE);
            $pending = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $queue . " WHERE status = 'pending'");
            $failed  = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $queue . " WHERE status = 'failed'");
            $done    = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $queue . " WHERE status = 'done'");
            $totalLogs = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $db->table(WebhookSchema::TABLE_LOGS));
            $offset = ($page - 1) * self::LOG_PAGE_SIZE;
            $logs = $db->fetchAll(
                'SELECT l.*, h.name AS hook_name FROM ' . $db->table(WebhookSchema::TABLE_LOGS) . ' l'
                . ' LEFT JOIN ' . $db->table(WebhookSchema::TABLE_HOOKS) . ' h ON h.id = l.webhook_id'
                . ' ORDER BY l.id DESC LIMIT ' . self::LOG_PAGE_SIZE . ' OFFSET ' . $offset
            );
        }

        $this->adminDisplay('tools_webhook_index', [
            'admin'      => $this->getAdmin(),
            'tables'     => $tables,
            'created'    => $created,
            'enabled'    => (string)site_config('webhook_enabled', '0') === '1',
            'hooks'      => $hooks,
            'events'     => Webhook::EVENTS,
            'pending'    => $pending,
            'failed'     => $failed,
            'done'       => $done,
            'logs'       => $logs,
            'page'       => $page,
            'pageSize'   => self::LOG_PAGE_SIZE,
            'totalLogs'  => $totalLogs,
            'baseUrl'    => rtrim((string)base_url(), '/'),
            'queuePage'  => (int)input('queue_left', 0, 'get'),
            'flash'      => (string)input('flash', '', 'get'),
        ]);
    }

 /**
 * 保存订阅（新建或更新）
 *
 * @return array 新建/补表结果，供页面顶部提示
 */
    private function save()
    {
        $this->requireWrite();
        $id      = (int)input('id', 0, 'post');
        $name    = mb_substr(trim((string)input('name', '', 'post')), 0, 60);
        $url     = trim((string)input('url', '', 'post'));
        $secret  = trim((string)input('secret', '', 'post'));
        $events  = (array)($_POST['events'] ?? []);
        $enabled = (string)input('enabled', '', 'post') === '1' ? 1 : 0;
        $timeout = (int)input('timeout', Webhook::DEFAULT_TIMEOUT, 'post');
        $retry   = (int)input('retry_max', Webhook::DEFAULT_RETRY, 'post');

        $clean = [];
        foreach ($events as $ev) {
            $ev = trim((string)$ev);
            if (isset(Webhook::EVENTS[$ev])) {
                $clean[] = $ev;
            }
        }
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('订阅地址必须是 http(s) 开头的完整 URL'));
        }
 // 防 SSRF：回环/内网/保留地址与解析到这些地址的域名一律拦下
        $problem = Webhook::urlProblem($url);
        if ($problem !== null) {
            redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('订阅地址不可用：' . $problem . '。接收端确实在内网时，请到「网站设置 → 内容事件通知」勾选允许内网地址'));
        }
        if ($name === '') {
            $name = '订阅 #' . ($id > 0 ? $id : time());
        }
        if ($clean === []) {
            redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('至少要勾选一个事件'));
        }
        $timeout = max(1, min(30, $timeout));
        $retry   = max(0, min(10, $retry));

        $db    = \qbcms\Core\Database::getInstance();
        $table = $db->table(WebhookSchema::TABLE_HOOKS);
        $data  = [
            'name'        => $name,
            'url'         => mb_substr($url, 0, 500),
            'events'      => implode(',', $clean),
            'enabled'     => $enabled,
            'timeout'     => $timeout,
            'retry_max'   => $retry,
            'update_time' => time(),
        ];
        if ($secret !== '') {
            $data['secret'] = mb_substr($secret, 0, 100);
        }
        if ($id > 0) {
            if (!isset($data['secret'])) {
 // 留空 = 保留原密钥；新建时必须生成一个，否则无法签名
                $row = $db->fetch('SELECT secret FROM ' . $table . ' WHERE id = ?', [$id]);
                if ($row && (string)$row['secret'] === '') {
                    $data['secret'] = bin2hex(random_bytes(16));
                }
            }
            $db->update(WebhookSchema::TABLE_HOOKS, $data, 'id = ?', [$id]);
            Log::record('tools_webhook', 'edit', $id, $name);
            redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('已保存订阅「' . $name . '」'));
        }
        $data['secret']      = $secret !== '' ? $data['secret'] : bin2hex(random_bytes(16));
        $data['create_time'] = time();
        $data['fail_count']  = 0;
        $data['last_time']   = 0;
        $newId = $db->insert(WebhookSchema::TABLE_HOOKS, $data);
        Log::record('tools_webhook', 'add', (int)$newId, $name);
        redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('已新增订阅「' . $name . '」，密钥为 ' . $data['secret'] . '（请立即保存，页面刷新后不再完整显示）'));
    }

 /**
 * 删除订阅（连带其队列与日志）
 */
    public function delete()
    {
        $this->requireWrite();
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('ToolsWebhook'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('缺少订阅 ID'));
        }
        $db = \qbcms\Core\Database::getInstance();
        $db->delete(WebhookSchema::TABLE_HOOKS, 'id = ?', [$id]);
        $db->delete(WebhookSchema::TABLE_QUEUE, 'webhook_id = ?', [$id]);
        Log::record('tools_webhook', 'delete', $id, '');
        redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('已删除订阅及其待发队列（历史投递日志保留以备追溯）'));
    }

 /**
 * 试发一条测试事件（同步投递，立即看结果）
 */
    public function test()
    {
        $this->requireWrite();
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('ToolsWebhook'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('缺少订阅 ID'));
        }
        $db   = \qbcms\Core\Database::getInstance();
        $hook = $db->fetch('SELECT * FROM ' . $db->table(WebhookSchema::TABLE_HOOKS) . ' WHERE id = ?', [$id]);
        if (!$hook) {
            redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('订阅不存在'));
        }
        $payload = json_encode([
            'event' => 'content.published',
            'time'  => date('c'),
            'site'  => [
                'name' => (string)site_config('site_name', ''),
                'url'  => rtrim((string)base_url(), '/'),
            ],
            'data'  => [
                'model'  => 'article',
                'id'     => 0,
                'status' => 1,
                'url'    => '',
                'test'   => true,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $row = [
            'id'      => 0,
            'event'   => 'content.published',
            'payload' => $payload,
            'attempts' => 0,
        ];
        $result = Webhook::deliver($hook, $row);
        Log::record('tools_webhook', 'test', $id, 'HTTP ' . (int)$result['code']);
        $msg = $result['ok']
            ? '测试投递成功：HTTP ' . (int)$result['code'] . '，耗时 ' . (int)$result['cost'] . ' ms'
            : '测试投递失败：' . ((int)$result['code'] > 0
                ? 'HTTP ' . (int)$result['code'] . '（详情见下方投递日志）'
                : ((string)($result['error'] ?? '') !== '' ? (string)$result['error'] : '连接失败或超时'));
        redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode($msg));
    }

 /**
 * 立即处理待发队列
 */
    public function flush()
    {
        $this->requireWrite();
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('ToolsWebhook'));
        }
        $result = Webhook::flush(20, 8.0);
        Log::record('tools_webhook', 'flush', 0, 'sent=' . $result['sent'] . ' failed=' . $result['failed']);
        $msg = '已处理：成功 ' . (int)$result['sent'] . ' 条，失败 ' . (int)$result['failed']
            . ' 条，仍待发 ' . (int)$result['left'] . ' 条';
        redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode($msg) . '&queue_left=' . (int)$result['left']);
    }

 /**
 * 重置预览令牌私钥（让历史预览链接立即失效）
 */
    public function rotatePreview()
    {
        $this->requireWrite();
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('ToolsWebhook'));
        }
        \qbcms\Core\Api\PreviewToken::rotate();
        Log::record('tools_webhook', 'rotate_preview', 0, '');
        redirect(admin_url('ToolsWebhook') . '&flash=' . urlencode('预览令牌私钥已重置，此前签发的所有预览链接立即失效'));
    }

    private function requireWrite()
    {
        if (!$this->hasPermission('tools_webhook')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            exit;
        }
    }

    private function tablesReady()
    {
        try {
            $ddl = new \qbcms\Core\Db\DDL();
            return $ddl->hasTable(WebhookSchema::TABLE_HOOKS)
                && $ddl->hasTable(WebhookSchema::TABLE_QUEUE)
                && $ddl->hasTable(WebhookSchema::TABLE_LOGS);
        } catch (\Throwable $e) {
            return false;
        }
    }

 /**
 * 密钥只显示前后各 4 位
 */
    private function maskSecret($secret)
    {
        $secret = (string)$secret;
        if ($secret === '') {
            return '（未设置）';
        }
        if (strlen($secret) <= 8) {
            return str_repeat('*', strlen($secret));
        }
        return substr($secret, 0, 4) . str_repeat('*', 8) . substr($secret, -4);
    }
}
