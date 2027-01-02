<?php
namespace adminc;

use qbcms\Core\Api\ApiGateway;
use qbcms\Core\Controller;
use qbcms\Core\Log;
use qbcms\Core\SecretBox;
use model\ApiAppModel;

/**
 * 接口应用管理控制器
 *
 * 管理「对外统一鉴权与接口限流」的应用登记：
 * - 列表 / 新建 / 编辑 / 启停 / 删除 / 重新生成密钥
 * - 应用凭据（app_key + app_secret）在此生成，app_secret 用于
 * 调用方计算 HMAC-SHA256 请求签名（见 qbcms\Core\Api\ApiGateway）
 *
 * 权限键：api_app（由 controllerToPermKey('ApiApp') 推导，与角色权限节点一致）
 */
class ApiAppController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
 // 仅后台接口应用页触发一次结构/旧 scope 迁移；API 请求链不做自愈 DDL。
        try {
            (new ApiAppModel())->ensureTable();
        } catch (\Throwable $e) {
 // 迁移失败由安装/升级流程兜底，不阻断后台页面
        }
    }

 /**
 * 应用列表 + 调用说明
 */
    public function index() {
        $error   = input('error', '', 'get');
        $success = (int)input('success', 0, 'get');

        $model = new ApiAppModel();
        $list  = $model->getAll();

 // 入口地址（对外接口统一走前台 index.php 的 Openapi 控制器）
        $base   = defined('SITE_URL') && SITE_URL !== '' ? SITE_URL : rtrim(base_url(), '/');
        $entry  = $base . '/index.php?c=Openapi&a=';

        $this->adminDisplay('api_app_index', [
            'list'    => $list,
            'error'   => $error,
            'success' => $success,
            'entry'   => $entry,
            'scopes'  => $this->knownScopes(),
            'admin'   => $this->getAdmin(),
        ]);
    }

 /**
 * 新建 / 编辑表单
 */
    public function form() {
        $id      = (int)input('id', 0, 'get');
        $error   = input('error', '', 'get');
        $success = (int)input('success', 0, 'get');

        $model   = new ApiAppModel();
        $editApp = null;
        if ($id > 0) {
            $editApp = $model->findById($id);
            if (!$editApp) {
                redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
            }
        }

        $base  = defined('SITE_URL') && SITE_URL !== '' ? SITE_URL : rtrim(base_url(), '/');
        $entry = $base . '/index.php?c=Openapi&a=';

 // 新建/重新生成时一次性展示明文密钥，其余时候只显示脱敏占位
        $plainSecretOnce = '';
        if (!empty($_SESSION['qbcms_api_secret_once'])) {
            $plainSecretOnce = (string)$_SESSION['qbcms_api_secret_once'];
            unset($_SESSION['qbcms_api_secret_once']);
        }

        $this->adminDisplay('api_app_form', [
            'editApp'         => $editApp,
            'error'           => $error,
            'success'         => $success,
            'entry'           => $entry,
            'scopes'          => $this->knownScopes(),
            'admin'           => $this->getAdmin(),
            'plainSecretOnce' => $plainSecretOnce,
        ]);
    }

 /**
 * 保存应用（新建或更新）
 */
    public function save() {
 // 方法级权限校验（与控制器级拦截形成防御纵深）
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id        = (int)input('id', 0, 'post');
        $name      = trim((string)input('name', '', 'post'));
        $scopeRaw  = input('scope', '', 'post');
        $scopeRaw  = is_array($scopeRaw) ? implode(',', $scopeRaw) : trim((string)$scopeRaw);
        $rateLimit = (int)input('rate_limit', 60, 'post');
        $appRateLimit = (int)input('app_rate_limit', 60, 'post');
        $dailyQuota = (int)input('daily_quota', 10000, 'post');
        $corsOrigins = mb_substr(trim((string)input('cors_origins', '', 'post')), 0, 500);
        $allowAnonymousWrite = ((int)input('allow_anonymous_write', 0, 'post') === 1) ? 1 : 0;
        $status    = ((int)input('status', 1, 'post') === 1) ? 1 : 0;
        $remark    = trim((string)input('remark', '', 'post'));

        if ($name === '') {
            redirect(admin_url('ApiApp', 'form', ['id' => $id, 'error' => '应用名称不能为空']));
        }
        if (mb_strlen($name, 'UTF-8') > 50) {
            redirect(admin_url('ApiApp', 'form', ['id' => $id, 'error' => '应用名称最长 50 个字符']));
        }
        if ($rateLimit < 0) {
            $rateLimit = 0;
        }
        if ($rateLimit > 1000000) {
            $rateLimit = 1000000;
        }
        $appRateLimit = max(1, min(1000000, $appRateLimit));
        $dailyQuota = max(0, min(100000000, $dailyQuota));

        $scope = $this->normalizeScope($scopeRaw);
        if ($scope === '') {
            redirect(admin_url('ApiApp', 'form', ['id' => $id, 'error' => '接口范围不能为空，请至少勾选一个授权范围（空范围仅允许 ping 连通性检查）']));
        }
        $model = new ApiAppModel();

        if ($id > 0) {
            $existing = $model->findById($id);
            if (!$existing) {
                redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
            }
            $model->updateApp($id, [
                'name'       => $name,
                'scope'      => $scope,
                'rate_limit' => $rateLimit,
                'app_rate_limit' => $appRateLimit,
                'daily_quota' => $dailyQuota,
                'cors_origins' => $corsOrigins,
                'allow_anonymous_write' => $allowAnonymousWrite,
                'status'     => $status,
                'remark'     => $remark,
                'updated_at' => time(),
            ]);
            Log::record('api_app', 'edit', $id, $name);
            redirect(admin_url('ApiApp', 'form', ['id' => $id, 'success' => 2]));
        }

 // 新建：生成唯一凭据，密钥加密落库，明文仅闪存展示一次
        $creds = ApiAppModel::generateCredentials();
        $newId = $model->createApp([
            'name'            => $name,
            'app_key'         => $creds['app_key'],
            'app_secret'      => '',
            'app_secret_enc'  => SecretBox::encrypt($creds['app_secret']),
            'scope'           => $scope,
            'rate_limit'      => $rateLimit,
            'app_rate_limit'  => $appRateLimit,
            'daily_quota'     => $dailyQuota,
            'cors_origins'    => $corsOrigins,
            'allow_anonymous_write' => $allowAnonymousWrite,
            'status'          => $status,
            'remark'          => $remark,
            'created_at'      => time(),
            'updated_at'      => time(),
            'last_used_at'    => 0,
        ]);
        $_SESSION['qbcms_api_secret_once'] = $creds['app_secret'];
        Log::record('api_app', 'add', $newId, $name);
        redirect(admin_url('ApiApp', 'form', ['id' => $newId, 'success' => 1]));
    }

 /**
 * 启用 / 停用
 */
    public function status() {
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id     = (int)input('id', 0, 'post');
        $status = ((int)input('status', 1, 'post') === 1) ? 1 : 0;
        if ($id <= 0) {
            redirect(admin_url('ApiApp'));
        }

        $model = new ApiAppModel();
        $row   = $model->findById($id);
        if (!$row) {
            redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
        }

        $model->updateApp($id, ['status' => $status, 'updated_at' => time()]);
        Log::record('api_app', $status === 1 ? 'enable' : 'disable', $id, (string)$row['name']);
        redirect(admin_url('ApiApp') . '&success=4');
    }

 /**
 * 重新生成 app_secret（app_key 保持不变）
 */
    public function regenerate() {
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('ApiApp'));
        }

        $model = new ApiAppModel();
        $row   = $model->findById($id);
        if (!$row) {
            redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
        }

        $creds = ApiAppModel::generateCredentials();
        $model->updateApp($id, [
            'app_secret'     => '',
            'app_secret_enc' => SecretBox::encrypt($creds['app_secret']),
            'updated_at'     => time(),
        ]);
        $_SESSION['qbcms_api_secret_once'] = $creds['app_secret'];
        Log::record('api_app', 'edit', $id, (string)$row['name'] . '（重新生成密钥）');
        redirect(admin_url('ApiApp', 'form', ['id' => $id, 'success' => 5]));
    }

 /**
 * 删除应用（同时清理其限流计数）
 */
    public function delete() {
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('ApiApp'));
        }

        $model = new ApiAppModel();
        $row   = $model->findById($id);
        if (!$row) {
            redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
        }

 // 同步清理该应用的限流桶，避免留下无主记录
        try {
            $this->db->delete('api_rate_limits', 'app_key = ?', [(string)$row['app_key']]);
        } catch (\Throwable $e) {
 // 清理失败不影响删除主流程
        }

        $model->deleteApp($id);
        Log::record('api_app', 'delete', $id, (string)$row['name']);
        redirect(admin_url('ApiApp') . '&success=3');
    }

 /**
 * 调用审计日志（按应用筛选）
 */
    public function logs() {
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $appKey   = trim((string)input('app_key', '', 'get'));
        $page     = max(1, (int)input('page', 1, 'get'));
        $pageSize = 30;

        $where  = '1=1';
        $params = [];
        if ($appKey !== '') {
            $where  .= ' AND app_key = ?';
            $params[] = $appKey;
        }
        $table = $this->db->table('api_call_logs');
        $total = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
        $offset = ($page - 1) * $pageSize;
        $rows   = $this->db->fetchAll(
            "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT {$pageSize} OFFSET {$offset}",
            $params
        );
        $apps = (new ApiAppModel())->getAll();

        $this->adminDisplay('api_app_logs', [
            'rows'    => $rows,
            'apps'    => $apps,
            'appKey'  => $appKey,
            'page'    => $page,
            'total'   => $total,
            'pages'   => (int)ceil($total / $pageSize),
            'admin'   => $this->getAdmin(),
        ]);
    }

 // ================================================================
 // 内部工具
 // ================================================================

 /**
 * 内置接口范围清单（与 ApiGateway::ALLOWED_SCOPES 保持同步）
 * @return array
 */
    private function knownScopes() {
        return [
            'content.read'    => '读取文章与栏目',
            'stats.read'      => '读取站点统计',
            'member.read'     => '会员读（/api/v1/me 系列）',
            'guestbook.write' => '留言写入（/api/v1/guestbook，默认关闭）',
            'business.write'  => '业务受理写入（/api/v1/forms，默认关闭）',
        ];
    }

 /**
 * 规范化 scope 文本：仅保留 ApiGateway 白名单范围，默认拒绝
 * @param string $raw
 * @return string 逗号分隔的规范化结果；空串表示未授权（保存时报错）
 */
    private function normalizeScope($raw) {
        return implode(',', ApiGateway::parseScopes($raw));
    }
}