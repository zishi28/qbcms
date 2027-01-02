<?php
namespace controller;

use qbcms\Core\Api\ApiGateway;
use qbcms\Core\Api\PreviewToken;
use qbcms\Core\Api\Webhook;
use qbcms\Core\Auth\Adapter\WechatAdapter;
use qbcms\Core\Auth\MemberTokenService;
use qbcms\Core\BizGate;
use qbcms\Core\BizRegistry;
use qbcms\Core\BusinessGuard;
use qbcms\Core\ContentAccess;
use qbcms\Core\ContentCapabilities;
use qbcms\Core\Database;
use qbcms\Core\DynamicModel;
use qbcms\Core\FormService;
use qbcms\Core\GuestbookService;
use qbcms\Core\Router;
use model\CategoryModel;
use model\MemberModel;

/**
 * 无头 API v1 · 公开读
 *
 * 边界：只读 GET/HEAD，免 app_secret；可选 X-App-Key 仅用于统计、更高配额与 CORS。
 * 所有内容读取统一走 ContentAccess::forRow / forCategory / forTaxonomy，不混入会员内容。
 *
 * 端点：
 * GET /api/v1/public/ping
 * GET /api/v1/public/content/{model} 列表（article / 自定义模型）
 * GET /api/v1/public/content/{model}/{id|alias} 详情
 * GET /api/v1/public/categories[/{id|alias}]
 * GET /api/v1/public/tags
 * GET /api/v1/public/topics[/{id|alias}]
 * GET /api/v1/public/pages[/{id|alias}]
 *
 * 通用参数：limit(1~100) / cursor / updated_since / fields / include
 * 响应：{code, success, data, meta:{time,request_id,app,...}}，ETag + 304
 */
class ApiV1Controller
{
 /** @var ApiGateway */
    private $gateway;

 /** @var Database */
    private $db;

    private $limit = 20;
    private $cursor = 0;
    private $updatedSince = 0;
    private $fields = [];
    private $include = [];
 /** @var int 列表扫描到的最后一个原始行 ID，用于 fields 裁剪时仍可生成 next_cursor */
    private $lastScannedId = 0;

 /** @var int 列表扫描到的最后一行的排序值（sort != id 时用于复合游标） */
    private $lastScannedSort = 0;

 /** 过滤参数（v1 统一口径，见 openapi.json） */
    private $q = '';
    private $categoryId = 0;
    private $categoryAlias = '';
    private $tag = '';
    private $topicId = 0;
    private $pubFrom = 0;
    private $pubTo = 0;
    private $format = '';
 /** @var string 排序键（id|published_at|updated_at|hits），默认 id */
    private $sort = 'id';
 /** @var string 排序方向（desc|asc），默认 desc */
    private $order = 'desc';
 /** @var string 原始 cursor 字符串（sort != id 时为 "排序值:id" 复合游标） */
    private $cursorRaw = '';
 /** @var array|null 复合游标解析结果 [排序值, id] */
    private $cursorPair = null;

 /** @var int 显式角色上下文：0=游客，>0=会员角色（Token 实时查库，不改写 $_SESSION） */
    private $roleId = 0;

 /** @var bool 是否允许 ETag / 公开缓存；会员读与写入为 false */
    private $cacheable = true;

 /** 文章输出白名单（详情按需追加 content） */
    const ARTICLE_FIELDS = [
        'id', 'category_id', 'topic_id', 'title', 'subtitle', 'description', 'thumb',
        'author', 'source', 'keywords', 'hits', 'type', 'sort_order', 'is_top',
        'is_recommend', 'alias',
    ];

    const CATEGORY_FIELDS = [
        'id', 'parent_id', 'name', 'alias', 'description', 'image', 'model',
        'sort_order', 'is_visible', 'seo_title', 'keywords', 'link_type', 'link_url', 'link_target',
    ];

    const TOPIC_FIELDS = ['id', 'title', 'alias', 'description', 'image', 'seo_title', 'keywords', 'sort'];
    const PAGE_FIELDS  = ['id', 'name', 'alias', 'description', 'content', 'image', 'seo_title', 'keywords', 'category_id'];
    const TAG_FIELDS   = ['id', 'name', 'count'];

    public function dispatch()
    {
        $this->gateway = new ApiGateway();
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

 // OPTIONS 预检：不鉴权、不限流、不写审计
        if ($method === 'OPTIONS') {
            $this->gateway->corsPreflight($origin);
            http_response_code(204);
            exit;
        }

        $path = trim((string)($_GET['qbcms_api_path'] ?? Router::apiV1Path()), '/');
        $segments = $path === '' ? [] : explode('/', $path);
        $head = $segments[0] ?? '';

 // OpenAPI 契约：自带结构（不是 {code,data} 包体），故在统一分发前单独输出
        if ($path === 'openapi.json') {
            $this->gateway->publicGuard('/api/v1/openapi.json');
            $this->gateway->applyPublicCors($origin);
            $this->db = Database::getInstance();
            $this->parseQuery();
            $this->openapi();
        }

 // 公开读走免签名网关；登录 / 会员读 / 写入由各自分支调用专用守卫
        if ($head === 'public' || $head === '') {
            $this->gateway->publicGuard('/api/v1/' . $path);
            $this->gateway->applyPublicCors($origin);
        } else {
 // 会员读/登录/写入也按已启用应用的 CORS 白名单回实际响应头
            $this->gateway->applyPublicCors($origin);
        }
        $this->db = Database::getInstance();
        $this->parseQuery();

        if ($head === 'public' || $head === '') {
            $this->routePublic(array_slice($segments, 1));
        }
        if ($head === 'auth') {
            $this->routeAuth(array_slice($segments, 1));
        }
        if ($head === 'preview-token' && count($segments) === 1) {
            $this->issuePreviewToken();
        }
        if ($head === 'me') {
            $this->routeMe(array_slice($segments, 1));
        }
        if ($head === 'guestbook' && count($segments) === 1) {
            $this->writeGuestbook();
        }
        if ($head === 'forms' && count($segments) === 3 && strtolower((string)($segments[2] ?? '')) === 'submissions') {
            $this->writeFormSubmission(rawurldecode((string)$segments[1]));
        }
        $this->gateway->fail(404, '接口不存在', 'not_found');
    }

 // ================================================================
 // 路由分发
 // ================================================================

    private function routePublic(array $parts)
    {
        $resource = strtolower((string)($parts[0] ?? ''));
        $ident    = isset($parts[1]) ? rawurldecode((string)$parts[1]) : '';

        if ($resource === 'ping' && $ident === '') {
            $this->respond(['pong' => true]);
        }
        if ($resource === 'content') {
            if (count($parts) > 3) {
                $this->gateway->fail(404, '接口不存在', 'not_found');
            }
            $model = strtolower((string)($parts[1] ?? ''));
            $this->readContent($model, (string)($parts[2] ?? ''), count($parts) >= 3);
        }
        if ($resource === 'categories') {
            $this->readCategories($ident);
        }
        if ($resource === 'tags') {
            if ($ident !== '') {
                $this->gateway->fail(404, '接口不存在', 'not_found');
            }
            $this->readTags();
        }
        if ($resource === 'topics') {
            $this->readTopics($ident);
        }
        if ($resource === 'pages') {
            $this->readPages($ident);
        }
        if ($resource === 'site' && $ident === '') {
            $this->readSite();
        }
        if ($resource === 'media') {
            if (count($parts) > 2) {
                $this->gateway->fail(404, '接口不存在', 'not_found');
            }
            $this->readMedia($ident);
        }
        if ($resource === 'models') {
            if (count($parts) > 2) {
                $this->gateway->fail(404, '接口不存在', 'not_found');
            }
            $this->readModels($ident);
        }
        $this->gateway->fail(404, '接口不存在', 'not_found');
    }

 // ================================================================
 // 站点信息 / 模型 schema / OpenAPI 契约
 // ================================================================

 /**
 * GET /api/v1/preview-token?model=article&id=20[&ttl=3600]
 * 后台签发给无头前端的短期预览令牌：只对「这一篇」生效，跳过「已发布」校验
 * 需要后台登录态，避免令牌生成入口本身被外部滥用
 */
    private function issuePreviewToken()
    {
        $this->cacheable = false;
        ensure_session();
        if ((int)($_SESSION['admin_id'] ?? 0) <= 0) {
            $this->gateway->fail(401, '需要后台登录后签发预览令牌', 'unauthorized');
        }
        if (!PreviewToken::enabled()) {
            $this->gateway->fail(503, '站点已关闭预览令牌', 'preview_disabled');
        }
        $model = strtolower(trim((string)($_GET['model'] ?? 'article')));
        if ($model === 'articles') {
            $model = 'article';
        }
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $model)) {
            $this->gateway->fail(400, '模型标识格式错误', 'bad_request');
        }
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            $this->gateway->fail(400, '缺少内容 id', 'bad_request');
        }
        $table = $this->modelTable($model);
        if ($table === '') {
            $this->gateway->fail(404, '模型不存在', 'not_found');
        }
        $exists = $this->db->fetch('SELECT id FROM ' . $table . ' WHERE id = ?', [$id]);
        if (!$exists) {
            $this->gateway->fail(404, '内容不存在', 'not_found');
        }
        $ttl = (int)($_GET['ttl'] ?? PreviewToken::DEFAULT_TTL);
        if ($ttl <= 0 || $ttl > PreviewToken::MAX_TTL) {
            $ttl = PreviewToken::DEFAULT_TTL;
        }
        $issued = PreviewToken::issue($model, $id, $ttl, (int)($_SESSION['admin_id'] ?? 0));
        $base   = function_exists('base_url') ? rtrim((string)base_url(), '/') : '';
        $this->respond([
            'model'      => $model,
            'id'         => $id,
            'token'      => $issued['token'],
            'expires_at' => date('c', $issued['expires_at']),
            'url'        => $base . '/api/v1/public/content/' . rawurlencode($model) . '/' . $id
                . '?preview_token=' . rawurlencode($issued['token']),
        ]);
    }

 /**
 * 预读并校验请求携带的预览令牌
 *
 * @param string $model 期望的模型名
 * @return array|null 命中返回载荷，未携带返回 null
 */
    private function previewPayload($model)
    {
        $token = trim((string)($_GET['preview_token'] ?? ''));
        if ($token === '') {
            return null;
        }
        if (!PreviewToken::enabled()) {
            return null;
        }
        $verdict = PreviewToken::verify($token);
        if (!$verdict['ok']) {
            $this->gateway->fail(403, '预览令牌无效或已过期', $verdict['error']);
        }
        if ((string)($verdict['payload']['m'] ?? '') !== (string)$model) {
            $this->gateway->fail(403, '预览令牌与请求的模型不匹配', 'preview_token_model');
        }
        $this->cacheable = false;
        return $verdict['payload'];
    }

 /**
 * 模型名 → 物理表名（仅系统模型与已启用自定义模型）
 *
 * @param string $model
 * @return string 空串表示模型不受支持
 */
    private function modelTable($model)
    {
        if ($model === 'article') {
            return $this->db->table('articles');
        }
        if ($model === 'page') {
            return $this->db->table('pages');
        }
        if ($model === 'topic') {
            return $this->db->table('topics');
        }
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $model)) {
            return '';
        }
        try {
            $m = DynamicModel::of($model);
        } catch (\Throwable $e) {
            return '';
        }
        if ($m->isSystem() || (int)($m->definition()['status'] ?? 1) !== 1) {
            return '';
        }
        return $m->fullTable();
    }

 /**
 * GET /api/v1/public/site
 * 多端接入所需的站点身份：名称、Logo、域名、联系方式、备案、默认 SEO、已启用模型与功能
 */
    private function readSite()
    {
        $cfg = function ($key, $default = '') {
            return (string)site_config($key, $default);
        };
        $base = '';
        if (class_exists('\qbcms\Core\Sitemap')) {
            $base = rtrim((string)\qbcms\Core\Sitemap::baseUrl(), '/');
        }
        if ($base === '') {
            $base = rtrim($this->absoluteUrl('/'), '/');
        }

        $site = [
            'name'        => $cfg('site_name'),
            'url'         => $base,
            'logo'        => $this->absoluteUrl($cfg('site_logo')),
            'description' => $cfg('site_description'),
            'keywords'    => $cfg('site_keywords'),
            'copyright'   => $cfg('site_copyright'),
            'contact'     => [
                'email'   => $cfg('site_email'),
                'phone'   => $cfg('contact_phone'),
                'qq'      => $cfg('site_qq'),
                'wechat'  => $cfg('site_wechat'),
                'address' => $cfg('contact_address'),
                'icp'     => $cfg('site_icp'),
                'beian'   => $cfg('site_beian'),
            ],
        ];

 // 已启用内容模型（多端据此决定要拉哪些资源）
        $modelsTable = $this->db->table('models');
        $models = $this->db->fetchAll(
            'SELECT name, title, is_system FROM ' . $modelsTable . ' WHERE status = 1 ORDER BY sort_order ASC, id ASC'
        );
        $content = [];
        foreach ($models as $m) {
            $content[] = [
                'name'   => (string)$m['name'],
                'title'  => (string)$m['title'],
                'system' => (int)$m['is_system'] === 1,
            ];
        }

        $formsCount = (int)$this->db->fetch(
            'SELECT COUNT(*) AS c FROM ' . $this->db->table('form_def') . ' WHERE status = 1'
        )['c'];
        $bizCount = (int)$this->db->fetch(
            'SELECT COUNT(*) AS c FROM ' . $this->db->table('business_type') . ' WHERE enabled = 1'
        )['c'];

        $site['modules'] = [
            'content'  => $content,
            'features' => [
                'member_login'    => $cfg('member_login') === '1',
                'member_register' => $cfg('member_register') === '1',
                'search'          => $cfg('search_article') === '1',
                'forms'           => $formsCount > 0,
                'business'        => $bizCount > 0,
            ],
        ];
        $site['api'] = [
            'version'          => 'v1',
            'public_read'      => $cfg('api_public_read_enabled') === '1',
            'member_login'     => $cfg('api_member_login_enabled') === '1',
            'member_read'      => $cfg('api_member_read_enabled') === '1',
            'write'            => $cfg('api_write_enabled') === '1',
            'rate_limit'       => (int)$cfg('api_public_rate_limit', '120'),
            'cache_max_age'    => 60,
        ];

        $this->respond($this->filterTop($site));
    }

 /**
 * GET /api/v1/public/models[/{name}]
 * 内容模型 schema：模型名、标题、字段类型、必填、可搜索、枚举值，供前端 codegen 与动态表单
 */
    private function readModels($ident)
    {
        $modelsTable = $this->db->table('models');
        $fieldsTable = $this->db->table('model_fields');

        $sql    = 'SELECT id, name, title, is_system, table_name, description FROM ' . $modelsTable . ' WHERE status = 1';
        $params = [];
        if ($ident !== '') {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $ident)) {
                $this->gateway->fail(400, '模型标识格式错误', 'bad_request');
            }
            $sql .= ' AND name = ?';
            $params[] = $ident;
        }
        $sql .= ' ORDER BY sort_order ASC, id ASC';
        $models = $this->db->fetchAll($sql, $params);
        if ($ident !== '' && $models === []) {
            $this->gateway->fail(404, '模型不存在', 'not_found');
        }

        $items = [];
        foreach ($models as $m) {
            $rows = $this->db->fetchAll(
                'SELECT name, title, type, length, required, searchable, index_type, options'
                . ' FROM ' . $fieldsTable . ' WHERE model_id = ? AND status = 1 ORDER BY sort_order ASC, id ASC',
                [(int)$m['id']]
            );
            $fields = [];
            foreach ($rows as $f) {
                $options = [];
                if (trim((string)$f['options']) !== '') {
                    $decoded = json_decode((string)$f['options'], true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $opt) {
                            $options[] = is_array($opt)
                                ? (string)($opt['value'] ?? $opt['label'] ?? reset($opt))
                                : (string)$opt;
                        }
                    }
                }
                $fields[] = [
                    'name'       => (string)$f['name'],
                    'title'      => (string)$f['title'],
                    'type'       => (string)$f['type'],
                    'max_length' => (int)$f['length'],
                    'required'   => (int)$f['required'] === 1,
                    'searchable' => (int)$f['searchable'] === 1,
                    'unique'     => strtolower((string)$f['index_type']) === 'unique',
                    'options'    => $options,
                ];
            }
            $item = [
                'name'        => (string)$m['name'],
                'title'       => (string)$m['title'],
                'system'      => (int)$m['is_system'] === 1,
                'table'       => (string)$m['table_name'],
                'description' => (string)$m['description'],
                'fields'      => $fields,
            ];
            if ($ident !== '') {
                $this->respond($item);
            }
            $items[] = $item;
        }

        $this->respond(['items' => $items]);
    }

 /**
 * GET /api/v1/public/media?kind=image&q=&limit=&cursor=
 * GET /api/v1/public/media?path=/uploads/2026/11/04/a.jpg  → 单条按路径查（正文里的图片地址直接查宽高）
 * GET /api/v1/public/media/{id}
 * 供无头前端做图片占位、封面选择、资源清单
 */
    private function readMedia($ident)
    {
        if (!class_exists('\\qbcms\\Core\\Media')) {
            $this->gateway->fail(503, '媒体元数据不可用', 'media_unavailable');
        }
        if ($ident !== '') {
            if (!ctype_digit($ident)) {
                $this->gateway->fail(400, '媒体 id 必须是数字', 'bad_request');
            }
            $item = \qbcms\Core\Media::findById((int)$ident, true);
            if (!$item) {
                $this->gateway->fail(404, '媒体不存在', 'not_found');
            }
            $this->respond($item);
        }
        $ref = trim((string)input('path', '', 'get'));
        if ($ref !== '') {
            $item = \qbcms\Core\Media::byRef($ref, true);
            if (!$item) {
                $this->gateway->fail(404, '媒体不存在', 'not_found');
            }
            $this->respond($item);
        }
        $this->parseQuery();
 // 索引为空说明历史文件还没登记：顺手补一批（幂等、限量），避免第一次调用返回空列表
        $stats = \qbcms\Core\Media::stats(['public_only' => true]);
        if ($stats['total'] === 0) {
            if (\qbcms\Core\Media::scan(200) > 0) {
                $stats = \qbcms\Core\Media::stats(['public_only' => true]);
            }
        }
        $res = \qbcms\Core\Media::paginate([
            'kind'        => (string)input('kind', '', 'get'),
            'q'           => $this->cleanKeyword(input('q', '', 'get')),
            'limit'       => $this->limit,
            'cursor'      => $this->cursor,
            'from'        => $this->parseTimeParam('created_from'),
            'to'          => $this->parseTimeParam('created_to'),
            'public_only' => true,
        ]);
        $this->respond([
            'items'       => $res['items'],
            'next_cursor' => $res['next_cursor'],
        ], [
            'limit'  => $this->limit,
            'stats'  => \qbcms\Core\Media::stats(['public_only' => true]),
        ]);
    }

 /**
 * GET /api/v1/openapi.json
 * 动态生成契约，避免"代码改了文档没改"；参数与错误码与实现同源维护在本文件内
 */
    private function openapi()
    {
        $body = json_encode($this->openapiSpec(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($body === false) {
            $this->gateway->fail(500, '契约生成失败', 'spec_failed');
        }
        $etag = '"' . hash('sha256', $body) . '"';
        if ($this->gateway->etagMatches($etag)) {
            $this->gateway->notModified($etag);
        }
        $this->gateway->sendEtag($etag);
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: public, max-age=300');
        }
        echo $body;
        exit;
    }

    private function openapiSpec()
    {
        $base = rtrim($this->absoluteUrl('/'), '/');

        $listParams = [
            ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20], 'description' => '每页条数'],
            ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '游标；sort=id 时为上一页末条 id，其它排序为「排序值:id」复合游标'],
            ['name' => 'updated_since', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '增量拉取起点（ISO8601 或 Unix 秒）；仅返回更新过的内容，删除不进增量'],
            ['name' => 'fields', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '逗号分隔的输出字段白名单'],
            ['name' => 'include', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '附加关联：category,tags'],
            ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 100], 'description' => '关键词（标题/副标题/摘要/关键词 LIKE 匹配）'],
            ['name' => 'category_id', 'in' => 'query', 'schema' => ['type' => 'integer']],
            ['name' => 'category', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '栏目别名，优先级低于 category_id'],
            ['name' => 'tag', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '标签名或标签 id（内容模型 article 专用）'],
            ['name' => 'topic_id', 'in' => 'query', 'schema' => ['type' => 'integer']],
            ['name' => 'published_from', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '发布时间下界（含）'],
            ['name' => 'published_to', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '发布时间上界（含）'],
            ['name' => 'sort', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['id', 'published_at', 'updated_at', 'hits'], 'default' => 'id']],
            ['name' => 'order', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['desc', 'asc'], 'default' => 'desc']],
            ['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['html', 'text']], 'description' => '详情正文输出形态；text 时去掉标签只留可读文本'],
        ];

        $envelope = [
            'type' => 'object',
            'properties' => [
                'code'    => ['type' => 'integer', 'example' => 0],
                'success' => ['type' => 'boolean'],
                'data'    => ['type' => 'object'],
                'meta'    => ['type' => 'object', 'properties' => [
                    'time'       => ['type' => 'integer'],
                    'request_id' => ['type' => 'string'],
                    'app'        => ['type' => 'string'],
                    'limit'      => ['type' => 'integer'],
                    'updated_since' => ['type' => 'string', 'nullable' => true],
                ]],
            ],
        ];

        $errorResponses = [
            '400' => ['description' => '参数错误（bad_request / bad_sort / bad_format）'],
            '403' => ['description' => '内容需登录或会员角色（deny_login / deny_role）'],
            '404' => ['description' => '资源不存在（not_found）'],
            '429' => ['description' => '超出限流或日配额（rate_limited / daily_quota_exceeded）'],
            '503' => ['description' => '站点关闭公开读（public_read_disabled）'],
        ];

        $paths = [];

        $paths['/api/v1/public/site'] = [
            'get' => [
                'summary' => '站点信息（名称/域名/联系方式/备案/默认 SEO/已启用模型）',
                'parameters' => [['name' => 'fields', 'in' => 'query', 'schema' => ['type' => 'string']]],
                'responses' => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $envelope]]]] + $errorResponses,
            ],
        ];
        $paths['/api/v1/public/models'] = [
            'get' => [
                'summary' => '内容模型 schema 列表（字段类型/必填/可搜索/枚举）',
                'responses' => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $envelope]]]] + $errorResponses,
            ],
        ];
        $paths['/api/v1/public/models/{name}'] = [
            'get' => [
                'summary' => '单个内容模型 schema',
                'parameters' => [['name' => 'name', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
            ],
        ];
        $paths['/api/v1/public/content/{model}'] = [
            'get' => [
                'summary' => '内容列表（model=article 或自定义模型名）',
                'parameters' => array_merge(
                    [['name' => 'model', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                    $listParams
                ),
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
            ],
        ];
        $paths['/api/v1/public/content/{model}/{ident}'] = [
            'get' => [
                'summary' => '内容详情（id 或别名）',
                'parameters' => [
                    ['name' => 'model', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ['name' => 'ident', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ['name' => 'fields', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '可用 content_html / content_text 取正文的 HTML 与纯文本形态'],
                    ['name' => 'include', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['html', 'text']]],
                    ['name' => 'preview_token', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '后台签发的预览令牌；命中后跳过「已发布」与受众校验，仅对签发时的这一条内容生效'],
                ],
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses + [
                    '403' => ['description' => '令牌非法/过期/与内容不匹配（preview_token_bad / preview_token_model / preview_token_expired）'],
                ],
            ],
        ];
        $paths['/api/v1/public/media'] = [
            'get' => [
                'summary' => '媒体（附件）元数据列表：类型/宽高/MIME/大小/摘要',
                'parameters' => [
                    ['name' => 'kind', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['image', 'video', 'audio', 'doc', 'pack']]],
                    ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 100], 'description' => '路径或文件名关键词'],
                    ['name' => 'path', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '按 URL 或相对路径直接查单条（正文图片地址可直查宽高）；给此参数时返回单条而非列表'],
                    ['name' => 'created_from', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '登记时间下界'],
                    ['name' => 'created_to', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => '登记时间上界'],
                    ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 100]],
                    ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'integer']],
                ],
                'description' => '只返回对外可见的媒体资产。业务材料（uploads/business）、会员私有（uploads/member）'
                    . '与「网站设置 → 媒体库排除目录」里配置的目录一律不进列表，按 id 或 path 查也返回 404 not_found。',
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
            ],
        ];
        $paths['/api/v1/public/media/{id}'] = [
            'get' => [
                'summary' => '媒体元数据详情',
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
            ],
        ];
        foreach ([['categories', '栏目'], ['tags', '标签'], ['topics', '专题'], ['pages', '单页']] as $pair) {
            $paths['/api/v1/public/' . $pair[0]] = [
                'get' => [
                    'summary' => $pair[1] . '列表',
                    'parameters' => [
                        ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 100]],
                        ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'integer']],
                        ['name' => 'fields', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'include', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
                ],
            ];
            $paths['/api/v1/public/' . $pair[0] . '/{ident}'] = [
                'get' => [
                    'summary' => $pair[1] . '详情（id 或别名）',
                    'parameters' => [['name' => 'ident', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                    'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
                ],
            ];
        }
        $paths['/api/v1/forms/{form_key}/submissions'] = [
            'post' => [
                'summary' => '表单提交（需站点开启写入并配好表单定义）',
                'parameters' => [['name' => 'form_key', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
            ],
        ];
        $paths['/api/v1/auth/login'] = [
            'post' => [
                'summary' => '会员登录（账号+密码 / 验证码），返回会员令牌',
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses,
            ],
        ];
        $paths['/api/v1/preview-token'] = [
            'get' => [
                'summary' => '签发内容预览令牌（需后台登录态）',
                'parameters' => [
                    ['name' => 'model', 'in' => 'query', 'schema' => ['type' => 'string', 'default' => 'article'], 'description' => 'article 或自定义模型名'],
                    ['name' => 'id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['name' => 'ttl', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 86400, 'default' => 1800], 'description' => '有效期（秒），默认 30 分钟、最长 1 天'],
                ],
                'responses' => ['200' => ['description' => 'OK']] + $errorResponses + [
                    '401' => ['description' => '未登录后台（unauthorized）'],
                    '503' => ['description' => '站点关闭预览令牌（preview_disabled）'],
                ],
            ],
        ];

        return [
            'openapi' => '3.0.3',
            'info' => [
                'title'       => 'QBCMS 无头内容 API',
                'version'     => defined('QBCMS_VERSION') ? QBCMS_VERSION : 'v1',
                'description' => '公开读免签名（站点开关 api_public_read_enabled），可选 X-App-Key 提升配额并开启 CORS；'
                    . '会员读/写入需令牌或应用签名。响应统一为 {code,success,data,meta}，列表项在 data.items，游标在 data.next_cursor。'
                    . 'updated_since 仅覆盖新增与更新，删除的内容不会出现在增量结果里，删除需定期全量对齐。',
            ],
            'servers' => [['url' => $base]],
            'tags' => [
                ['name' => 'site', 'description' => '站点信息与模型 schema'],
                ['name' => 'content', 'description' => '内容读'],
                ['name' => 'media', 'description' => '媒体（附件）元数据'],
                ['name' => 'preview', 'description' => '后台内容预览令牌'],
                ['name' => 'form', 'description' => '表单与业务写入'],
            ],
            'x-webhook' => [
                'summary' => '内容事件通知：出站 POST JSON，件件带签名，失败退避重试',
                'enabled_setting' => 'webhook_enabled',
                'events' => Webhook::EVENTS,
                'headers' => [
                    'X-QBCMS-Signature' => 'sha256=hex(hmac_sha256(raw_body, secret))，按原始请求体校验，勿用重新序列化后的 JSON',
                    'X-QBCMS-Event'     => '事件名，如 content.published',
                    'X-QBCMS-Delivery'  => '投递唯一标识，重试时保持不变，可用于去重',
                    'X-QBCMS-Attempt'   => '第几次投递，从 1 开始',
                    'User-Agent'        => 'QBCMS-Webhook/2.0',
                ],
                'body' => '{event,time,site:{name,url},data:{model,id,status,url}}',
                'retry' => '失败按 min(3600, 60*2^(attempt-1)) 秒退避，达到订阅的 retry_max 后置 failed',
                'ssrf_guard' => '订阅地址默认禁止回环、内网、链路本地、保留地址与解析到这些地址的域名（含 IPv6 与 CGNAT）；'
                    . '接收端确在内网时由 webhook_allow_private_network 开关放行',
                'delivery_timing' => 'webhook_shutdown_flush=1 时在请求结束顺带投递（单次最多 4 条、2 秒预算），'
                    . '无 fastcgi_finish_request 的环境会占用请求时间；关掉后改用计划任务跑 php app/Console/webhook_flush.php',
            ],
            'paths' => $paths,
            'components' => [
                'schemas' => ['Envelope' => $envelope],
                'securitySchemes' => [
                    'AppKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-App-Key', 'description' => '可选；带上才开启 CORS 并享受应用级配额'],
                    'MemberToken' => ['type' => 'http', 'scheme' => 'bearer', 'description' => '会员令牌，读取会员可见内容时使用'],
                ],
            ],
        ];
    }

 // ================================================================
 // 会员登录 / 会员读
 // ================================================================

    private function routeAuth(array $parts)
    {
        $a = strtolower((string)($parts[0] ?? ''));
        $b = strtolower((string)($parts[1] ?? ''));
        if ($a === 'member' && $b === 'login' && count($parts) === 2) {
            $this->memberLogin();
        }
        if ($a === 'member' && $b === 'logout' && count($parts) === 2) {
            $this->memberLogout();
        }
        if ($a === 'wechat' && $b === 'login' && count($parts) === 3) {
            $this->wechatLogin(strtolower((string)$parts[2]));
        }
        $this->gateway->fail(404, '接口不存在', 'not_found');
    }

 /** POST /api/v1/auth/member/login：复用 Web 登录的锁定、验证码、审计与 MemberModel::login */
    private function memberLogin()
    {
        $appKey = $this->gateway->loginGuard('/api/v1/auth/member/login');
        $body   = $this->gateway->jsonBody();
        $this->cacheable = false;

        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $identity = strtolower($username);
        $ip       = function_exists('get_client_ip') ? get_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $memberModel = new MemberModel();

 // 失败锁定（与 Web 登录同口径）
        if (function_exists('login_attempt_lock_remaining')) {
            $remain = (int)login_attempt_lock_remaining('member', $identity);
            if ($remain > 0) {
                $memberModel->logLogin(0, $identity, 'fail', 'locked');
                $this->gateway->sendHeader('Retry-After: ' . $remain);
                $this->gateway->fail(429, '失败次数过多，账号已临时锁定，请 ' . ceil($remain / 60) . ' 分钟后再试',
                    'login_locked', ['retry_after' => $remain]);
            }
        }
 // 验证码：启用时需要会话承载，浏览器/小程序须带 Cookie
        if (\qbcms\Core\Captcha::isEnabled('member_login')) {
            if (!\qbcms\Core\Captcha::verify((string)($body['captcha'] ?? ''), 'member_login')) {
                $memberModel->logLogin(0, $identity, 'fail', 'bad_captcha');
                $this->gateway->fail(400, '验证码错误或已过期', 'bad_captcha');
            }
        }

        $res = $memberModel->login($username, $password);
        if (!$res['success']) {
            if (function_exists('login_attempt_fail')) {
                login_attempt_fail('member', $identity, $ip);
            }
            $this->gateway->fail(401, (string)$res['message'], 'login_failed');
        }
        if (function_exists('login_attempt_clear')) {
            login_attempt_clear('member', $identity);
        }

        $memberId = (int)$res['member']['id'];
        $service  = new MemberTokenService();
        $scopes   = $this->gateway->grantedTokenScopes();
        $issued   = $service->issue($memberId, $appKey, [
            'scopes'      => $scopes,
            'device_hint' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 128),
        ]);
        if ($issued['token'] === '') {
            $this->gateway->fail(500, '令牌签发失败', 'token_issue_failed');
        }
        try {
 // 与 Web 登录保持同一参数形状：会员ID、会员数据
            hook('member.after_login', $memberId, $res['member'] ?? null);
        } catch (\Throwable $e) { /* 插件 Hook 异常不影响签发结果 */ }

        $m = $res['member'];
        $this->respond([
            'token'      => $issued['token'],
            'token_type' => 'Bearer',
            'expires_at' => date('c', (int)$issued['expires_at']),
            'scopes'     => $scopes,
            'member'     => [
                'id'           => $memberId,
                'username'     => (string)($m['username'] ?? ''),
                'display_name' => (string)($m['display_name'] ?? ''),
                'email'        => (string)($m['email'] ?? ''),
                'phone'        => (string)($m['phone'] ?? ''),
                'role_id'      => (int)($m['role_id'] ?? 0),
                'role_name'    => (string)($m['role_name'] ?? ''),
            ],
        ]);
    }

 /** POST /api/v1/auth/member/logout：吊销当前令牌 */
    private function memberLogout()
    {
        $this->cacheable = false;
        $this->gateway->memberGuard('/api/v1/auth/member/logout');
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $auth, $m)) {
            (new MemberTokenService())->revoke($m[1]);
        }
        $this->respond(['revoked' => true]);
    }

 /** 微信适配器换取 QBCMS 会员令牌（适配器实现置于 app/Core/Auth/Adapter，核心不硬编码微信逻辑） */
    private function wechatLogin($channel)
    {
        $this->cacheable = false;
        $appKey = $this->gateway->loginGuard('/api/v1/auth/wechat/login/' . $channel);
        if (!WechatAdapter::enabled($channel)) {
            $this->gateway->fail(503, '该登录渠道未启用', 'channel_disabled');
        }
        $body = $this->gateway->jsonBody();
        $res  = WechatAdapter::exchange($channel, (string)($body['code'] ?? ''));
        if (empty($res['ok'])) {
            $this->gateway->fail(401, (string)($res['message'] ?? '微信登录失败'), 'wechat_exchange_failed');
        }
        $scopes = $this->gateway->grantedTokenScopes();
        $issued = (new MemberTokenService())->issue((int)$res['member_id'], $appKey, [
            'scopes'      => $scopes,
            'device_hint' => 'wechat:' . $channel,
        ]);
        if ($issued['token'] === '') {
            $this->gateway->fail(500, '令牌签发失败', 'token_issue_failed');
        }

 // 微信首次建号 / 已有号登录：保持与 Web 会员注册、登录相同的 Hook 语义
        $memberRow = (new MemberModel())->findById((int)$res['member_id']);
        $memberData = is_array($memberRow) ? $memberRow : null;
        if (!empty($res['is_new'])) {
            try {
                hook('member.after_register', (int)$res['member_id'], $memberData, $res);
            } catch (\Throwable $e) { /* 插件 Hook 异常不影响登录结果 */ }
        }
        try {
            hook('member.after_login', (int)$res['member_id'], $memberData);
        } catch (\Throwable $e) { /* 插件 Hook 异常不影响登录结果 */ }

        $this->respond([
            'token'      => $issued['token'],
            'token_type' => 'Bearer',
            'expires_at' => date('c', (int)$issued['expires_at']),
            'scopes'     => $scopes,
            'channel'    => $channel,
            'is_new'     => !empty($res['is_new']),
        ]);
    }

 /** GET /api/v1/me、/me/access、/me/content/{model}[/{id|alias}] */
    private function routeMe(array $parts)
    {
        $this->cacheable = false;
        $suffix = $parts !== [] ? '/' . implode('/', $parts) : '';
        $ctx = $this->gateway->memberGuard('/api/v1/me' . $suffix);
        $this->roleId = (int)($ctx['role_id'] ?? 0);
        $first = strtolower((string)($parts[0] ?? ''));

        if ($first === '') {
            $this->me($ctx);
        }
        if ($first === 'access' && count($parts) === 1) {
            $this->meAccess($ctx);
        }
        if ($first === 'content' && count($parts) >= 2) {
            $this->readContent(strtolower((string)($parts[1] ?? '')), (string)($parts[2] ?? ''), count($parts) >= 3);
        }
        $this->gateway->fail(404, '接口不存在', 'not_found');
    }

 /** 本人资料（白名单，绝不返回密码哈希） */
    private function me(array $ctx)
    {
        $m = $ctx['member'];
        $this->respond([
            'id'                => (int)$m['id'],
            'username'          => (string)($m['username'] ?? ''),
            'display_name'      => (string)($m['display_name'] ?? ''),
            'email'             => (string)($m['email'] ?? ''),
            'phone'             => (string)($m['phone'] ?? ''),
            'avatar'            => (string)($m['avatar'] ?? ''),
            'gender'            => (int)($m['gender'] ?? 0),
            'status'            => (int)($m['status'] ?? 0),
            'role_id'           => (int)($ctx['role_id'] ?? 0),
            'role_name'         => (string)($ctx['role_name'] ?? ''),
            'email_verified_at' => (int)($m['email_verified_at'] ?? 0),
            'phone_verified_at' => (int)($m['phone_verified_at'] ?? 0),
            'login_time'        => (int)($m['login_time'] ?? 0),
            'auth_version'      => (int)($m['auth_version'] ?? 1),
        ]);
    }

 /** 实时角色、权限、权益与可见范围（每次请求实时查库，不从 Token 载荷读） */
    private function meAccess(array $ctx)
    {
        $roleId = (int)($ctx['role_id'] ?? 0);
        $entitlements = [];
        $categories   = [];
        if ($roleId > 0) {
            $role = $this->db->fetch('SELECT * FROM ' . $this->db->table('member_roles') . ' WHERE id = ?', [$roleId]);
            if ($role) {
                $decoded = json_decode((string)($role['entitlements'] ?? ''), true);
                $entitlements = is_array($decoded) ? $decoded : [];
            }
            try {
                $rows = $this->db->fetchAll(
                    'SELECT category_id FROM ' . $this->db->table('member_role_categories') . ' WHERE role_id = ?',
                    [$roleId]
                );
                foreach ($rows as $r) {
                    $categories[] = (int)$r['category_id'];
                }
            } catch (\Throwable $e) { /* 未建表时返回空集合 */ }
        }
        $this->respond([
            'member_id'    => (int)($ctx['member_id'] ?? 0),
            'role_id'      => $roleId,
            'role_name'    => (string)($ctx['role_name'] ?? ''),
            'permissions'  => array_values((array)($ctx['permissions'] ?? [])),
            'scopes'       => array_values((array)($ctx['scopes'] ?? [])),
            'entitlements' => $entitlements,
            'categories'   => $categories,
            'content_rule' => 'role ∩ visibility ∩ scope',
        ]);
    }

 // ================================================================
 // 写入端点（默认关闭 + 幂等 + 统一复用 Web 服务链）
 // ================================================================

 /** POST /api/v1/guestbook */
    private function writeGuestbook()
    {
        $this->cacheable = false;
        $idem = $this->gateway->writeGuard('/api/v1/guestbook', [
            'scope'  => 'guestbook.write',
            'switch' => 'api_guestbook_enabled',
        ]);
        $this->gateway->claimIdempotency($idem);
        $body = $this->gateway->jsonBody();
        $this->gateway->assertConsent($idem, $body);
        $ctx  = $idem['ctx'];

        $res = GuestbookService::submit([
            'author'      => (string)($body['author'] ?? ''),
            'email'       => (string)($body['email'] ?? ''),
            'phone'       => (string)($body['phone'] ?? ''),
            'content'     => (string)($body['content'] ?? ''),
            'category_id' => (int)($body['category_id'] ?? 0),
            'is_private'  => (int)($body['is_private'] ?? 0),
        ], [
            'member_id'   => (int)$idem['member_id'],
            'permissions' => $ctx ? (array)($ctx['permissions'] ?? []) : null,
            'captcha'     => (string)($body['captcha'] ?? ''),
        ]);
        if (!$res['ok']) {
            $this->gateway->fail(422, $res['message'], 'guestbook_rejected');
        }
        $data  = ['id' => $res['id'], 'status' => 'received'];
        $saved = $this->gateway->saveIdempotency($idem, $data, 200);
        $this->gateway->emit(200, $saved);
    }

 /**
 * POST /api/v1/forms/{form_key}/submissions
 *
 * 语义澄清：这不是轻量表单收集，而是业务受理（写 qbcms_business，
 * 串联 BizGate / 名额 / BusinessGuard / FormService / 审核流），故默认关闭、
 * 独立 scope、强制会员 Token。
 */
    private function writeFormSubmission($formKey)
    {
        $this->cacheable = false;
        $route = '/api/v1/forms/' . $formKey . '/submissions';
        $idem  = $this->gateway->writeGuard($route, [
            'scope'          => 'business.write',
            'switch'         => 'api_form_submit_enabled',
            'require_member' => true,
        ]);
        $this->gateway->claimIdempotency($idem);
        $body = $this->gateway->jsonBody();
        $ctx  = $idem['ctx'];

 // 协议与隐私版本留痕（站点配置非空时强制校验，并与幂等记录同口径）
        $this->gateway->assertConsent($idem, $body);
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $formKey)) {
            $this->gateway->fail(400, '表单标识格式错误', 'bad_form_key');
        }
        $forms  = new FormService();
        $fields = $forms->fieldsFor($formKey);
        if (empty($fields)) {
            $this->gateway->fail(404, '表单定义不存在或已停用', 'form_not_found');
        }

 // form_key 只用于定位表单定义；落库的 biz_type 必须与该表单绑定一致，防跨业务写入
        $bizType = trim((string)($body['biz_type'] ?? ''));
        if ($bizType === '') {
            $bizType = $formKey;
        }
        $def = BizRegistry::get($bizType);
        if (!$def) {
            $this->gateway->fail(404, '业务类型不存在', 'biz_type_not_found');
        }
        if (BizRegistry::formKey($bizType) !== $formKey) {
            $this->gateway->fail(400, '表单与业务类型不匹配', 'form_key_mismatch');
        }

        $perms = (array)($ctx['permissions'] ?? []);
        if (!BizGate::canEnter($perms, $bizType)) {
            $this->gateway->fail(403, '该业务当前不可办理（未启用、栏目未发布或暂无权限）', 'biz_not_available');
        }
        $quota = BizGate::quota($bizType);
        if (!empty($quota['full'])) {
            $this->gateway->fail(403, '该业务名额已满', 'biz_quota_full');
        }

        $guard = new BusinessGuard();
        $chk   = $guard->check($bizType, (int)$idem['member_id'], $body);
        if (!empty($chk['blocked'])) {
            $this->gateway->fail(429, (string)$chk['message'],
                $chk['reason'] === 'duplicate' ? 'duplicate_submission' : 'rate_limited');
        }

 // 协议版本/业务类型不进入表单字段校验（避免被判为未知字段）
        $submitInput = $body;
        unset($submitInput['biz_type'], $submitInput['consent_version'], $submitInput['captcha']);
        $res = $forms->submit($bizType, $submitInput, (int)$idem['member_id'], [
            'form_key'  => $formKey,
            'target_id' => (int)($body['target_id'] ?? 0),
        ]);
        if (!$res['ok']) {
            $this->gateway->fail(422, implode('；', array_map('strval', $res['errors'])), 'validation_failed',
                ['errors' => $res['errors']]);
        }
        $guard->complete($bizType, (int)$idem['member_id'], (string)$chk['ip'], (string)$chk['hash'], (int)$res['id']);

        $data = [
            'id'              => (int)$res['id'],
            'biz_type'        => $bizType,
            'form_key'        => $formKey,
            'status'          => 'pending',
            'consent_version' => (string)($body['consent_version'] ?? ''),
        ];
        $saved = $this->gateway->saveIdempotency($idem, $data, 202);
        $this->gateway->emit(202, $saved);
    }

 // ================================================================
 // 文章与自定义模型
 // ================================================================

    private function readContent($model, $ident, $isDetail)
    {
        if ($model === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $model)) {
            $this->gateway->fail(400, '模型标识格式错误', 'bad_request');
        }
        if ($model === 'article' || $model === 'articles') {
            $this->readArticles($ident, $isDetail);
            return;
        }
        $this->readCustomModel($model, $ident, $isDetail);
    }

    private function readArticles($ident, $isDetail)
    {
        $table    = $this->db->table('articles');
        $catTable = $this->db->table('categories');

 // 详情：支持 id 或 alias；停用栏目统一按 404
        if ($isDetail) {
            if ($ident === '') {
                $this->gateway->fail(400, '缺少内容标识', 'bad_request');
            }
 // 预览令牌：跳过「已发布」与受众校验，但只对令牌里那一篇生效
            $preview = $this->previewPayload('article');
            if ($preview !== null) {
                $row = $this->db->fetch(
                    'SELECT a.* FROM ' . $table . ' a WHERE a.id = ? LIMIT 1',
                    [(int)$preview['i']]
                );
                if (!$row) {
                    $this->gateway->fail(404, '内容不存在', 'not_found');
                }
                $item = $this->mapArticle($row, true);
                $item['preview'] = true;
                $this->respond($item);
            }
            if (ctype_digit($ident)) {
                $where = 'a.id = ?';
            } elseif (preg_match('/^[A-Za-z0-9_\-]+$/', $ident)) {
                $where = 'a.alias = ?';
            } else {
                $this->gateway->fail(400, '内容标识格式错误', 'bad_request');
            }
            $row = $this->db->fetch(
                "SELECT a.* FROM {$table} a INNER JOIN {$catTable} c ON c.id = a.category_id AND c.status = 1"
                . " WHERE {$where} AND a.status = 1 LIMIT 1",
                [$ident]
            );
            if (!$row) {
                $this->gateway->fail(404, '内容不存在', 'not_found');
            }
            $catRow = ContentCapabilities::categoryRow((int)$row['category_id']);
            $access = ContentAccess::forRow($row, $catRow, $this->roleId, true);
            if ($access['status'] === 'category_disabled') {
                $this->gateway->fail(404, '内容不存在', 'not_found');
            }
            if (!ContentAccess::allowed($access)) {
                $this->gateway->fail(403, '该内容需要登录后查看', ContentAccess::denyError($access));
            }
            $item = $this->mapArticle($access['row'], true);
            $this->respond($item);
        }

 // 列表：只取公开内容，停用栏目与内容级受众直接排除
        $where  = ['a.status = 1', 'c.status = 1'];
        $params = [];
        if ($this->updatedSince > 0) {
            $where[] = 'a.update_time >= ?';
            $params[] = $this->updatedSince;
        }

 // 过滤：关键词 / 栏目 / 标签 / 专题 / 发布时间区间（口径与后台列表一致）
        if ($this->q !== '') {
            $like = $this->likeParam($this->q);
            $where[] = "(a.title LIKE ? ESCAPE '\\' OR a.subtitle LIKE ? ESCAPE '\\'"
                . " OR a.description LIKE ? ESCAPE '\\' OR a.keywords LIKE ? ESCAPE '\\')";
            array_push($params, $like, $like, $like, $like);
        }
        if ($this->categoryId > 0) {
            $where[] = 'a.category_id = ?';
            $params[] = $this->categoryId;
        } elseif ($this->categoryAlias !== '') {
            $where[] = 'a.category_id IN (SELECT id FROM ' . $catTable . ' WHERE alias = ?)';
            $params[] = $this->categoryAlias;
        }
        if ($this->topicId > 0) {
            $where[] = 'a.topic_id = ?';
            $params[] = $this->topicId;
        }
        if ($this->tag !== '') {
            $relTable = $this->db->table('article_tags');
            $tagTable = $this->db->table('tags');
            $where[] = 'EXISTS (SELECT 1 FROM ' . $relTable . ' r INNER JOIN ' . $tagTable . ' t ON t.id = r.tag_id'
                . ' WHERE r.article_id = a.id AND (t.name = ?'
                . (ctype_digit($this->tag) ? ' OR t.id = ' . (int)$this->tag : '') . '))';
            $params[] = $this->tag;
        }
        if ($this->pubFrom > 0) {
            $where[] = 'a.publish_time >= ?';
            $params[] = $this->pubFrom;
        }
        if ($this->pubTo > 0) {
            $where[] = 'a.publish_time <= ?';
            $params[] = $this->pubTo;
        }

 // 排序：sort 白名单已在 parseQuery 校验；非 id 排序用复合游标避免同值行翻页丢数据
        $sortColumns = [
            'id'           => 'a.id',
            'published_at' => 'a.publish_time',
            'updated_at'   => 'a.update_time',
            'hits'         => 'a.hits',
        ];
        $sortCol = $sortColumns[$this->sort];
        $dir     = $this->order === 'asc' ? 'ASC' : 'DESC';
        if ($this->sort === 'id') {
            if ($this->cursor > 0) {
                $where[]  = $dir === 'DESC' ? 'a.id < ?' : 'a.id > ?';
                $params[] = $this->cursor;
            }
        } elseif ($this->cursorPair !== null) {
            [$sortValue, $sortId] = $this->cursorPair;
            if ($dir === 'DESC') {
                $where[] = '(' . $sortCol . ' < ? OR (' . $sortCol . ' = ? AND a.id < ?))';
            } else {
                $where[] = '(' . $sortCol . ' > ? OR (' . $sortCol . ' = ? AND a.id > ?))';
            }
            array_push($params, $sortValue, $sortValue, $sortId);
        }

        $rows = $this->db->fetchAll(
            "SELECT a.*, {$sortCol} AS qbcms_sort_value FROM {$table} a INNER JOIN {$catTable} c ON c.id = a.category_id"
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . $sortCol . ' ' . $dir . ', a.id ' . $dir
            . ' LIMIT ' . ($this->limit + 1),
            $params
        );

        $items = [];
        foreach ($rows as $row) {
            $this->lastScannedId = (int)$row['id'];
            $this->lastScannedSort = (int)($row['qbcms_sort_value'] ?? 0);
            $catRow = ContentCapabilities::categoryRow((int)$row['category_id']);
            $access = ContentAccess::forRow($row, $catRow, $this->roleId, false);
            if (!ContentAccess::allowed($access)) {
                continue;
            }
            $items[] = $this->mapArticle($access['row'], false);
            if (count($items) >= $this->limit) {
                break;
            }
        }
        $hasMore = count($rows) > $this->limit || count($items) >= $this->limit;
        $cursorOut = null;
        if ($hasMore) {
            $cursorOut = $this->sort === 'id'
                ? ($this->lastScannedId > 0 ? (string)$this->lastScannedId : null)
                : ($this->lastScannedId > 0 ? $this->lastScannedSort . ':' . $this->lastScannedId : null);
        }
        $this->respondList($items, $hasMore, $cursorOut);
    }

    private function mapArticle(array $row, $detail)
    {
        $keys = self::ARTICLE_FIELDS;
        if ($detail) {
            $keys[] = 'content';
        }
 // 正文的另外两种形态：请求时按需追加，不进默认负载（content_html 不额外带出 content）
        if ($this->fields !== []) {
            $keys = array_values(array_intersect($keys, $this->fields));
        }
        $out = $this->pickFields($row, $keys);
        if ($detail) {
            $html = (string)($row['content'] ?? '');
            if (in_array('content_html', $this->fields, true)) {
                $out['content_html'] = $html;
            }
            if (in_array('content_text', $this->fields, true) || $this->format === 'text') {
                $out['content_text'] = $this->htmlToText($html);
            }
            if ($this->format === 'text') {
                unset($out['content']);
            }
        }
        if ($this->wantMetaField('url')) {
            $out['url'] = $this->absoluteUrl(function_exists('article_url') ? article_url($row) : '');
        }
        $this->appendTimes($out, $row, ['created_at' => 'create_time', 'updated_at' => 'update_time', 'published_at' => 'publish_time']);

        if (in_array('category', $this->include, true)) {
            $catRow = ContentCapabilities::categoryRow((int)($row['category_id'] ?? 0));
            $catAccess = ContentAccess::forCategory($catRow, $this->roleId);
            $out['category'] = ContentAccess::allowed($catAccess)
                ? $this->pickFields($catAccess['row'], ['id', 'name', 'alias', 'model'])
                : null;
            if ($out['category'] !== null && function_exists('category_url')) {
                $out['category']['url'] = $this->absoluteUrl((string)category_url($catAccess['row']));
            }
        }
        if (in_array('tags', $this->include, true)) {
            $out['tags'] = $this->articleTags((int)$row['id']);
        }
        return $out;
    }

    private function articleTags($articleId)
    {
        $rel = $this->db->table('article_tags');
        $tag = $this->db->table('tags');
        $rows = $this->db->fetchAll(
            "SELECT t.id, t.name FROM {$rel} r INNER JOIN {$tag} t ON t.id = r.tag_id WHERE r.article_id = ? ORDER BY t.id ASC",
            [(int)$articleId]
        );
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => (string)$r['name']];
        }, $rows);
    }

    private function readCustomModel($name, $ident, $isDetail)
    {
        try {
            $model = DynamicModel::of($name);
        } catch (\Throwable $e) {
            $this->gateway->fail(404, '模型不存在', 'not_found');
        }
        if ($model->isSystem() || (int)($model->definition()['status'] ?? 1) !== 1) {
            $this->gateway->fail(404, '模型不存在', 'not_found');
        }
        $table   = $model->fullTable();
        $columns = $model->actualColumns();
        $opts    = $model->options();

        $where  = [];
        $params = [];
        if (in_array('status', $columns, true)) {
            $where[] = 'status = 1';
        }
        if ($isDetail) {
            if ($ident === '') {
                $this->gateway->fail(400, '缺少内容标识', 'bad_request');
            }
 // 预览令牌：跳过 status 与受众校验，只对令牌里那一条生效
            $preview = $this->previewPayload($name);
            if ($preview !== null) {
                $row = $this->db->fetch('SELECT * FROM ' . $table . ' WHERE id = ? LIMIT 1', [(int)$preview['i']]);
                if (!$row) {
                    $this->gateway->fail(404, '内容不存在', 'not_found');
                }
                $item = $this->mapCustomRow($model, $row, $columns);
                $item['preview'] = true;
                $this->respond($item);
            }
            if (ctype_digit($ident)) {
                $where[] = 'id = ?';
                $params[] = (int)$ident;
            } elseif (in_array('alias', $columns, true) && preg_match('/^[A-Za-z0-9_\-]+$/', $ident)) {
                $where[] = 'alias = ?';
                $params[] = $ident;
            } else {
                $this->gateway->fail(400, '内容标识格式错误', 'bad_request');
            }
            $row = $this->db->fetch(
                'SELECT * FROM ' . $table . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1',
                $params
            );
            if (!$row) {
                $this->gateway->fail(404, '内容不存在', 'not_found');
            }
            $catRow = isset($row['category_id']) ? ContentCapabilities::categoryRow((int)$row['category_id']) : null;
            $access = ContentAccess::forRow($row, $catRow, $this->roleId, true, $opts);
            if ($access['status'] === 'category_disabled') {
                $this->gateway->fail(404, '内容不存在', 'not_found');
            }
            if (!ContentAccess::allowed($access)) {
                $this->gateway->fail(403, '该内容需要登录后查看', ContentAccess::denyError($access));
            }
            $this->respond($this->mapCustomRow($model, $access['row'], $columns));
        }

        if ($this->cursor > 0) {
            $where[] = 'id < ?';
            $params[] = $this->cursor;
        }
        $tsCol = in_array('update_time', $columns, true) ? 'update_time'
            : (in_array('updated_at', $columns, true) ? 'updated_at' : '');
        if ($this->updatedSince > 0 && $tsCol !== '') {
            $where[] = $tsCol . ' >= ?';
            $params[] = $this->updatedSince;
        }

 // 过滤：关键词只落在模型里真实存在、且语义是文本的候选列上，避免拼出无效列名
        if ($this->q !== '') {
            $candidates = ['title', 'name', 'subject', 'keywords', 'description', 'summary', 'intro'];
            $searchable = array_values(array_intersect($candidates, $columns));
            if ($searchable !== []) {
                $like = $this->likeParam($this->q);
                $or = [];
                foreach ($searchable as $col) {
                    $or[] = $col . " LIKE ? ESCAPE '\\'";
                    $params[] = $like;
                }
                $where[] = '(' . implode(' OR ', $or) . ')';
            }
        }
        if ($this->categoryId > 0 && in_array('category_id', $columns, true)) {
            $where[] = 'category_id = ?';
            $params[] = $this->categoryId;
        }
        if ($this->pubFrom > 0 && in_array('publish_time', $columns, true)) {
            $where[] = 'publish_time >= ?';
            $params[] = $this->pubFrom;
        }
        if ($this->pubTo > 0 && in_array('publish_time', $columns, true)) {
            $where[] = 'publish_time <= ?';
            $params[] = $this->pubTo;
        }
        $sql = 'SELECT * FROM ' . $table;
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . ($this->limit + 1);
        $rows = $this->db->fetchAll($sql, $params);

        $items = [];
        foreach ($rows as $row) {
            $this->lastScannedId = (int)$row['id'];
            $catRow = isset($row['category_id']) ? ContentCapabilities::categoryRow((int)$row['category_id']) : null;
            $access = ContentAccess::forRow($row, $catRow, $this->roleId, false, $opts);
            if (!ContentAccess::allowed($access)) {
                continue;
            }
            $items[] = $this->mapCustomRow($model, $access['row'], $columns);
            if (count($items) >= $this->limit) {
                break;
            }
        }
        $this->respondList($items, count($rows) > $this->limit || count($items) >= $this->limit);
    }

    private function mapCustomRow($model, array $row, array $columns)
    {
        $keys = array_values(array_intersect($model->allowedColumns(), $columns));
        if (!in_array('id', $keys, true)) {
            array_unshift($keys, 'id');
        }
        if ($this->fields !== []) {
            $keys = array_values(array_intersect($keys, $this->fields));
        }
        $out = $this->pickFields($row, $keys);
        if ($this->wantMetaField('url')) {
            $out['url'] = $this->absoluteUrl(function_exists('content_url') ? content_url($model->name(), (int)$row['id']) : '');
        }
        $timeMap = [];
        if (in_array('create_time', $columns, true)) {
            $timeMap['created_at'] = 'create_time';
        }
        if (in_array('update_time', $columns, true)) {
            $timeMap['updated_at'] = 'update_time';
        }
        $this->appendTimes($out, $row, $timeMap);
        return $out;
    }

 // ================================================================
 // 栏目 / 标签 / 专题 / 单页
 // ================================================================

    private function readCategories($ident)
    {
        $table = $this->db->table('categories');

 // 详情：支持 id 或 alias；停用栏目经 ContentAccess 统一按 404 处理，不泄露存在性
        if ($ident !== '') {
            if (ctype_digit($ident)) {
                $col = 'id';
            } elseif (preg_match('/^[A-Za-z0-9_\-]+$/', $ident)) {
                $col = 'alias';
            } else {
                $this->gateway->fail(400, '栏目标识格式错误', 'bad_request');
            }
            $row    = $this->db->fetch('SELECT * FROM ' . $table . ' WHERE ' . $col . ' = ? LIMIT 1', [$ident]);
            $access = ContentAccess::forCategory($row, $this->roleId);
            if ($access['status'] === 'category_disabled') {
                $this->gateway->fail(404, '栏目不存在', 'not_found');
            }
            if (!ContentAccess::allowed($access)) {
                $this->gateway->fail(403, '该栏目需要登录后查看', ContentAccess::denyError($access));
            }
            $this->respond($this->mapCategory($access['row']));
        }

        (new CategoryModel())->ensureUpdateTimeColumn();
        $where  = ['status = 1'];
        $params = [];
        if ($this->cursor > 0) {
            $where[] = 'id < ?';
            $params[] = $this->cursor;
        }
        if ($this->updatedSince > 0) {
            $where[] = 'update_time >= ?';
            $params[] = $this->updatedSince;
        }
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . $table . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY id DESC LIMIT ' . ($this->limit + 1),
            $params
        );
        $items = [];
        foreach ($rows as $row) {
            $this->lastScannedId = (int)$row['id'];
            $a = ContentAccess::forCategory($row, $this->roleId);
            if (!ContentAccess::allowed($a)) {
                continue;
            }
            $items[] = $this->mapCategory($a['row']);
            if (count($items) >= $this->limit) {
                break;
            }
        }
        $this->respondList($items, count($rows) > $this->limit || count($items) >= $this->limit);
    }

    private function mapCategory(array $row)
    {
        $keys = self::CATEGORY_FIELDS;
        if ($this->fields !== []) {
            $keys = array_values(array_intersect($keys, $this->fields));
        }
        $out = $this->pickFields($row, $keys);
        if ($this->wantMetaField('url')) {
            $out['url'] = $this->absoluteUrl(function_exists('category_url') ? category_url($row) : '');
        }
        $this->appendTimes($out, $row, ['created_at' => 'create_time', 'updated_at' => 'update_time']);
        return $out;
    }

    private function readTags()
    {
        $table = $this->db->table('tags');
        $where  = [];
        $params = [];
        if ($this->cursor > 0) {
            $where[] = 'id < ?';
            $params[] = $this->cursor;
        }
        if ($this->updatedSince > 0) {
            $where[] = 'update_time >= ?';
            $params[] = $this->updatedSince;
        }
        $sql = 'SELECT * FROM ' . $table;
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . ($this->limit + 1);
        $rows = $this->db->fetchAll($sql, $params);
        $items = [];
        foreach ($rows as $row) {
            $this->lastScannedId = (int)$row['id'];
            $access = ContentAccess::forTaxonomy($row, $this->roleId);
            if (!ContentAccess::allowed($access)) {
                continue;
            }
            $keys = self::TAG_FIELDS;
            if ($this->fields !== []) {
                $keys = array_values(array_intersect($keys, $this->fields));
            }
            $out = $this->pickFields($access['row'], $keys);
            if ($this->wantMetaField('url')) {
                $out['url'] = $this->absoluteUrl(function_exists('tag_url') ? tag_url($row['name'])
                    : '/tag/' . rawurlencode((string)$row['name']) . '/');
            }
            $this->appendTimes($out, $access['row'], ['created_at' => 'create_time', 'updated_at' => 'update_time']);
            $items[] = $out;
            if (count($items) >= $this->limit) {
                break;
            }
        }
        $this->respondList($items, count($rows) > $this->limit || count($items) >= $this->limit);
    }

    private function readTopics($ident)
    {
        $table = $this->db->table('topics');
        if ($ident !== '') {
            $col = ctype_digit($ident) ? 'id' : (preg_match('/^[A-Za-z0-9_\-]+$/', $ident) ? 'alias' : '');
            if ($col === '') {
                $this->gateway->fail(400, '专题标识格式错误', 'bad_request');
            }
            $row = $this->db->fetch('SELECT * FROM ' . $table . ' WHERE ' . $col . ' = ? LIMIT 1', [$ident]);
            if (!$row) {
                $this->gateway->fail(404, '专题不存在', 'not_found');
            }
            $access = ContentAccess::forTaxonomy($row, $this->roleId);
            if ($access['status'] === 'entity_disabled') {
                $this->gateway->fail(404, '专题不存在', 'not_found');
            }
            if (!ContentAccess::allowed($access)) {
                $this->gateway->fail(403, '该专题需要登录后查看', ContentAccess::denyError($access));
            }
            $this->respond($this->mapSimple($access['row'], self::TOPIC_FIELDS, 'topic_url'));
        }
        $where = [];
        $params = [];
        if ($this->cursor > 0) {
            $where[] = 'id < ?';
            $params[] = $this->cursor;
        }
        if ($this->updatedSince > 0) {
            $where[] = 'update_time >= ?';
            $params[] = $this->updatedSince;
        }
        $sql = 'SELECT * FROM ' . $table;
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $rows = $this->db->fetchAll($sql . ' ORDER BY id DESC LIMIT ' . ($this->limit + 1), $params);
        $items = [];
        foreach ($rows as $row) {
            $this->lastScannedId = (int)$row['id'];
            $access = ContentAccess::forTaxonomy($row, $this->roleId);
            if (!ContentAccess::allowed($access)) {
                continue;
            }
            $items[] = $this->mapSimple($access['row'], self::TOPIC_FIELDS, 'topic_url');
            if (count($items) >= $this->limit) {
                break;
            }
        }
        $this->respondList($items, count($rows) > $this->limit || count($items) >= $this->limit);
    }

    private function readPages($ident)
    {
        $table = $this->db->table('pages');
        if ($ident !== '') {
            $col = ctype_digit($ident) ? 'id' : (preg_match('/^[A-Za-z0-9_\-]+$/', $ident) ? 'alias' : '');
            if ($col === '') {
                $this->gateway->fail(400, '单页标识格式错误', 'bad_request');
            }
            $row = $this->db->fetch('SELECT * FROM ' . $table . ' WHERE ' . $col . ' = ? LIMIT 1', [$ident]);
            if (!$row) {
                $this->gateway->fail(404, '单页不存在', 'not_found');
            }
            $access = $this->pageAccess($row);
            if (!ContentAccess::allowed($access)) {
 // 停用实体（entity_disabled）与停用栏目（category_disabled）统一按「不存在」返回 404，
 // 与专题、文章的停用语义一致；仅受众受限（deny_login / deny_role）才返回 403。
                if (in_array($access['status'], ['category_disabled', 'entity_disabled'], true)) {
                    $this->gateway->fail(404, '单页不存在', 'not_found');
                }
                $this->gateway->fail(403, '该单页需要登录后查看', ContentAccess::denyError($access));
            }
            $this->respond($this->mapSimple($access['row'], self::PAGE_FIELDS, 'page_url'));
        }
        $where = [];
        $params = [];
        if ($this->cursor > 0) {
            $where[] = 'id < ?';
            $params[] = $this->cursor;
        }
        if ($this->updatedSince > 0) {
            $where[] = 'update_time >= ?';
            $params[] = $this->updatedSince;
        }
        $sql = 'SELECT * FROM ' . $table;
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $rows = $this->db->fetchAll($sql . ' ORDER BY id DESC LIMIT ' . ($this->limit + 1), $params);
        $items = [];
        foreach ($rows as $row) {
            $this->lastScannedId = (int)$row['id'];
            $access = $this->pageAccess($row);
            if (!ContentAccess::allowed($access)) {
                continue;
            }
            $items[] = $this->mapSimple($access['row'], self::PAGE_FIELDS, 'page_url');
            if (count($items) >= $this->limit) {
                break;
            }
        }
        $this->respondList($items, count($rows) > $this->limit || count($items) >= $this->limit);
    }

 /** 单页先过实体访问策略，再叠加关联栏目可见性；返回的行始终是单页自身 */
    private function pageAccess(array $row)
    {
        $access = ContentAccess::forTaxonomy($row, $this->roleId);
        if (!ContentAccess::allowed($access)) {
            return $access;
        }
        $catId = (int)($row['category_id'] ?? 0);
        if ($catId > 0) {
            $catAccess = ContentAccess::forCategory($catId, $this->roleId);
            if (!ContentAccess::allowed($catAccess)) {
                return $catAccess;
            }
        }
        return ['status' => 'allow', 'row' => $row, 'fields' => [], 'whole' => false];
    }

    private function mapSimple(array $row, array $defaultKeys, $urlFn)
    {
        $keys = $defaultKeys;
        if ($this->fields !== []) {
            $keys = array_values(array_intersect($keys, $this->fields));
        }
        $out = $this->pickFields($row, $keys);
        if ($this->wantMetaField('url') && function_exists($urlFn)) {
            $out['url'] = $this->absoluteUrl((string)$urlFn($row));
        }
        $this->appendTimes($out, $row, ['created_at' => 'create_time', 'updated_at' => 'update_time']);
        return $out;
    }

 // ================================================================
 // 通用工具
 // ================================================================

    private function parseQuery()
    {
        $this->lastScannedId = 0;
        $this->lastScannedSort = 0;
        $this->limit = max(1, min(100, (int)input('limit', 20, 'get')));
        $this->cursorRaw = trim((string)input('cursor', '', 'get'));
        $this->cursor = ctype_digit($this->cursorRaw) ? (int)$this->cursorRaw : 0;
        $since = trim((string)input('updated_since', '', 'get'));
        if ($since !== '') {
            $ts = ctype_digit($since) ? (int)$since : strtotime($since);
            if ($ts === false || $ts <= 0) {
                $this->gateway->fail(400, 'updated_since 格式错误（ISO8601 或 Unix 秒）', 'bad_request');
            }
            $this->updatedSince = $ts;
        }
        $fields = trim((string)input('fields', '', 'get'));
        if ($fields !== '') {
            $parts = array_filter(array_map('trim', explode(',', $fields)), function ($v) {
                return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $v) === 1;
            });
            $this->fields = array_values(array_unique(array_slice($parts, 0, 50)));
        }
        $include = trim((string)input('include', '', 'get'));
        if ($include !== '') {
            $parts = array_filter(array_map('trim', explode(',', $include)), function ($v) {
                return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/', $v) === 1;
            });
            $this->include = array_values(array_unique($parts));
        }

 // 过滤与排序：一律白名单校验后再进 SQL，禁止把原始串拼进语句
        $this->q = $this->cleanKeyword((string)input('q', '', 'get'));
        $this->categoryId = max(0, (int)input('category_id', 0, 'get'));
        $this->topicId = max(0, (int)input('topic_id', 0, 'get'));
        $catAlias = trim((string)input('category', '', 'get'));
        if ($catAlias !== '') {
            if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $catAlias)) {
                $this->gateway->fail(400, 'category 别名格式错误', 'bad_request');
            }
            $this->categoryAlias = $catAlias;
        }
        $tag = trim((string)input('tag', '', 'get'));
        if ($tag !== '') {
            if (mb_strlen($tag, 'UTF-8') > 64) {
                $this->gateway->fail(400, 'tag 过长', 'bad_request');
            }
            $this->tag = $tag;
        }
        $this->pubFrom = $this->parseTimeParam('published_from');
        $this->pubTo = $this->parseTimeParam('published_to');

        $sort = strtolower(trim((string)input('sort', '', 'get')));
        if ($sort !== '') {
            if (!in_array($sort, ['id', 'published_at', 'updated_at', 'hits'], true)) {
                $this->gateway->fail(400, 'sort 仅支持 id / published_at / updated_at / hits', 'bad_sort');
            }
            $this->sort = $sort;
        }
        $order = strtolower(trim((string)input('order', '', 'get')));
        if ($order !== '') {
            if (!in_array($order, ['desc', 'asc'], true)) {
                $this->gateway->fail(400, 'order 仅支持 desc / asc', 'bad_sort');
            }
            $this->order = $order;
        }
 // 非 id 排序用复合游标「排序值:id」，否则同值行翻页会漏数据
        if ($this->sort !== 'id' && $this->cursorRaw !== '') {
            if (!preg_match('/^(-?\d+):(\d+)$/', $this->cursorRaw, $m)) {
                $this->gateway->fail(400, 'sort 非 id 时 cursor 需为「排序值:id」', 'bad_request');
            }
            $this->cursorPair = [(int)$m[1], (int)$m[2]];
        }

        $this->format = strtolower(trim((string)input('format', '', 'get')));
        if ($this->format !== '' && !in_array($this->format, ['html', 'text'], true)) {
            $this->gateway->fail(400, 'format 仅支持 html / text', 'bad_format');
        }
    }

 /** 关键词清洗：去控制字符、限长 100（LIKE 通配符在拼接时统一转义） */
    private function cleanKeyword($raw)
    {
        $q = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$raw));
        if ($q === '') {
            return '';
        }
        return mb_substr($q, 0, 100, 'UTF-8');
    }

 /** 构造 LIKE 参数值（转义 \ % _，配合 ESCAPE '\' 使用） */
    private function likeParam($q)
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string)$q) . '%';
    }

 /** 解析时间型查询参数：ISO8601 或 Unix 秒 */
    private function parseTimeParam($name)
    {
        $raw = trim((string)input($name, '', 'get'));
        if ($raw === '') {
            return 0;
        }
        $ts = ctype_digit($raw) ? (int)$raw : strtotime($raw);
        if ($ts === false || $ts <= 0) {
            $this->gateway->fail(400, $name . ' 格式错误（ISO8601 或 Unix 秒）', 'bad_request');
        }
        return $ts;
    }

 /** 顶层字段白名单裁剪（站点信息这类小对象按 fields 过滤） */
    private function filterTop(array $data)
    {
        if ($this->fields === []) {
            return $data;
        }
        $out = [];
        foreach ($data as $k => $v) {
            if (in_array($k, $this->fields, true)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

 /** HTML 正文转可读纯文本（智能设备 / AI 场景用，不改变原文存储） */
    private function htmlToText($html)
    {
        $s = (string)$html;
        $s = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $s);
        $s = preg_replace('#<br\s*/?>|</p>|</div>|</li>|</h[1-6]>#i', "\n", $s);
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $s);
        $s = preg_replace('/[ \t]+/u', ' ', $s);
        $s = preg_replace('/ *\n */u', "\n", $s);
        $s = preg_replace('/\n{3,}/u', "\n\n", $s);
        return trim($s);
    }

 /** 统一输出绝对 URL（与 Sitemap 站点地址口径一致） */
    private function absoluteUrl($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        $base = '';
        if (class_exists('\qbcms\Core\Sitemap')) {
            $base = rtrim((string)\qbcms\Core\Sitemap::baseUrl(), '/');
        }
        if ($base === '' && defined('SITE_URL')) {
            $base = rtrim((string)SITE_URL, '/');
        }
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        return $base . '/' . ltrim($url, '/');
    }

    private function wantMetaField($name)
    {
        return $this->fields === [] || in_array($name, $this->fields, true);
    }

    private function pickFields(array $row, array $keys)
    {
        $out = [];
        foreach ($keys as $k) {
            if (!array_key_exists($k, $row)) {
                continue;
            }
            $v = $row[$k];
            if (in_array($k, ['id', 'category_id', 'parent_id', 'topic_id', 'hits', 'count', 'sort', 'sort_order', 'is_top', 'is_recommend', 'is_visible'], true)) {
                $v = (int)$v;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    private function appendTimes(array &$out, array $row, array $map)
    {
        foreach ($map as $target => $source) {
            if ($this->wantMetaField($target) && !empty($row[$source])) {
                $out[$target] = date('c', (int)$row[$source]);
            }
        }
    }

 /**
 * 列表统一输出
 *
 * @param array       $items      已过可见性的条目
 * @param bool        $hasMore    是否还有下一页
 * @param string|null $cursorOut  显式游标（非 id 排序时为「排序值:id」）；null 走默认 id 游标
 */
    private function respondList(array $items, $hasMore, $cursorOut = null)
    {
 // 游标取原始扫描位置，避免 fields=title 裁剪掉 id 后丢失 next_cursor
        if ($cursorOut !== null) {
            $this->respond([
                'items' => $items,
                'next_cursor' => $hasMore ? $cursorOut : null,
            ], [
                'limit'         => $this->limit,
                'updated_since' => $this->updatedSince > 0 ? date('c', $this->updatedSince) : null,
                'sort'          => $this->sort,
                'order'         => $this->order,
            ]);
        }
        $last = end($items);
        $cursorId = $this->lastScannedId > 0
            ? $this->lastScannedId
            : (($hasMore && is_array($last) && isset($last['id'])) ? (int)$last['id'] : 0);
        $this->respond([
            'items' => $items,
            'next_cursor' => ($hasMore && $cursorId > 0) ? $cursorId : null,
        ], [
            'limit'         => $this->limit,
            'updated_since' => $this->updatedSince > 0 ? date('c', $this->updatedSince) : null,
        ]);
    }

    private function respond($data, array $meta = [])
    {
 // 会员读 / 写入响应不参与 ETag 与公开缓存
        if ($this->cacheable) {
            $etag = '"' . hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE)) . '"';
            if ($this->gateway->etagMatches($etag)) {
                $this->gateway->notModified($etag);
            }
            $this->gateway->sendEtag($etag);
        }
        $this->gateway->ok($data, $meta);
    }
}
