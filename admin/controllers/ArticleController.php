<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 文章管理控制器
 * 文章 CRUD，集成 KindEditor 编辑器
 */
class ArticleController extends Controller
{
public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

 /**
 * 写操作要求精确的 article 权限
 *
 * 入口层 checkAdminPermission 允许 article_audit 等子权限进入本控制器，
 * 但删除、批量操作、新建、编辑必须持有 article 本身，避免子权限越权改写内容。
 */
    private function requireWritePerm() {
        if (!$this->hasPermission('article')) {
            redirect(admin_url('Dashboard'));
        }
    }

 /**
 * 文章列表（分页 + 栏目筛选）
 */
    public function index() {
        $articleModel = $this->model('Article');
        $categoryModel = $this->model('Category');
        $likeModel = $this->model('ArticleLike');
        $favModel = $this->model('ArticleFavorite');

$page = (int)input('page', 1, 'get');
        $cid  = (int)input('cid', 0, 'get');
        $keyword = input('keyword', '', 'get');
 // 专题筛选：专题管理页「专题文章」链接带 topic_id 进入，只看该专题下的文章
        $topicId = (int)input('topic_id', 0, 'get');

        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('article'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('article');
        }

$result = $articleModel->getListWithCategory($page, $pageSize, $cid, $keyword, $topicId);

 // 批量获取点赞数、收藏数
        $articleIds = array_column($result['list'], 'id');
        $likeCounts = [];
        $favCounts = [];
        if (!empty($articleIds)) {
            $likeCounts = $likeModel->getLikeCountsByArticleIds($articleIds);
            $favCounts = $favModel->getFavoriteCountsByArticleIds($articleIds);
        }
        foreach ($result['list'] as &$row) {
            $aid = (int)$row['id'];
            $row['like_count'] = $likeCounts[$aid] ?? 0;
            $row['favorite_count'] = $favCounts[$aid] ?? 0;
        }
        unset($row);

// 后台维护口径：导航隐藏（is_visible=0）的栏目仍需可选中；前台仅导航不显示，内容照常可访问
        $tree = $categoryModel->getTreeByModel('article', 0, 0, false);

 // 当前筛选的专题（专题管理页跳转而来时用于页面提示与重置）
        $currentTopic = null;
        if ($topicId > 0) {
            $currentTopic = $this->model('Topic')->findById($topicId);
            if (!$currentTopic) {
                $topicId = 0;
            }
        }

        $this->adminDisplay('article_index', [
            'list'        => $result['list'],
            'total'       => $result['total'],
            'totalPages'  => $result['totalPages'],
            'page'        => $result['page'],
            'pageSize'    => $result['pageSize'],
            'cid'         => $cid,
            'keyword'     => $keyword,
            'topicId'     => $topicId,
            'currentTopic' => $currentTopic,
            'tree'        => $tree,
            'admin'       => $this->getAdmin(),
        ]);
    }

 /**
 * 发表文章
 */
public function create() {
        $this->requireWritePerm();
        $categoryModel = $this->model('Category');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store(0);
        }

 // 后台维护口径：导航隐藏（is_visible=0）的栏目仍需可选中；前台仅导航不显示，内容照常可访问
        $tree = $categoryModel->getTreeByModel('article', 0, 0, false);
        $cid = (int)input('cid', 0, 'get');

 // 频道型栏目只聚合子栏目，不能直接进入发文表单。
 // 从栏目“内容管理”进入时立即拦截，避免用户填完内容后才因栏目为空而报错。
        if ($cid > 0) {
            $cidCat = $categoryModel->findById($cid);
            if ($cidCat && !category_accepts_content($cidCat)) {
                redirect(admin_url('Article', 'index', ['cid' => $cid])
                    . '&error=' . urlencode('该栏目为频道型，只聚合子栏目，不可直接发文'));
            }
        }

        $topicModel = $this->model('Topic');
        $topics = $topicModel->getActiveList();

        $admin = $this->getAdmin();
        $defaultArticle = [
            'author' => $admin['username'] ?? '',
            'source' => '本站',
        ];

        $this->adminDisplay('article_form', [
            'action'       => 'create',
            'article'      => $defaultArticle,
            'tree'         => $tree,
            'cid'          => $cid,
            'topics'       => $topics,
            'tagNames'     => '',
            'catAccessMap' => $this->articleCategoryAccessMap($tree),
            'catRoleList'  => $this->articleRoleOptions(),
            'visPolicy'    => \qbcms\Core\Visibility::fromLegacyArticle($defaultArticle),
            'visRoles'     => $this->articleRoleOptions(),
            'admin'        => $admin,
        ]);
    }

 /**
 * 编辑文章
 */
public function edit() {
        $this->requireWritePerm();
        $articleModel = $this->model('Article');
        $categoryModel = $this->model('Category');
        $id = (int)input('id', 0, 'get');

        if ($id <= 0) {
            redirect(admin_url('Article'));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($id);
        }

        $article = $articleModel->findById($id);
        if (!$article) {
            redirect(admin_url('Article'));
        }

 // 后台维护口径：导航隐藏（is_visible=0）的栏目仍需可选中；前台仅导航不显示，内容照常可访问
        $tree = $categoryModel->getTreeByModel('article', 0, 0, false);

        $topicModel = $this->model('Topic');
        $topics = $topicModel->getActiveList();

        $articleTagModel = $this->model('ArticleTag');
        $tagNames = $articleTagModel->getTagNamesByArticle($id);

        $this->adminDisplay('article_form', [
            'action'       => 'edit',
            'article'      => $article,
            'tree'         => $tree,
            'cid'          => (int)$article['category_id'],
            'topics'       => $topics,
            'tagNames'     => implode(', ', $tagNames),
            'catAccessMap' => $this->articleCategoryAccessMap($tree),
            'catRoleList'  => $this->articleRoleOptions(),
            'visPolicy'    => (function ($row) {
                $p = \qbcms\Core\Visibility::fromRow($row, \qbcms\Core\Db\ModelSchema::ARTICLE_VISIBILITY_COLUMN);
                return $p === null ? \qbcms\Core\Visibility::fromLegacyArticle($row) : $p;
            })($article),
            'visRoles'     => $this->articleRoleOptions(),
            'admin'        => $this->getAdmin(),
        ]);
    }

 /**
 * 文章编辑页会员角色下拉数据
 *
 * 与 CategoryController::memberRoleOptions 同范式：getAllRoles 是实例方法，
 * 必须实例化调用；异常时返回空数组，不阻断文章表单渲染。
 *
 * @return array [['id'=>int,'name'=>string], ...]
 */
    private function articleRoleOptions() {
        try {
            $rows = (new \model\MemberRoleModel())->getAllRoles();
        } catch (\Throwable $e) {
            $rows = [];
        }
        $out = [];
        foreach ((array)$rows as $r) {
            if (!is_array($r) || empty($r['id'])) {
                continue;
            }
            $out[] = ['id' => (int)$r['id'], 'name' => (string)($r['name'] ?? ('角色 #' . (int)$r['id']))];
        }
        return $out;
    }

 /**
 * 文章编辑页「栏目访问范围」映射
 *
 * @param array $tree 文章栏目树
 * @return array [catId => ['name'=>, 'member_read'=>, 'roles'=>, 'role_names'=>]]
 */
    private function articleCategoryAccessMap($tree)
    {
        $roleNames = [];
        foreach ($this->articleRoleOptions() as $r) {
            $roleNames[(int)$r['id']] = (string)($r['name'] ?? ('' . $r['id']));
        }
        $map = [];
        foreach ((array)$tree as $cat) {
            $id = (int)($cat['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $roles = \qbcms\Core\ContentCapabilities::categoryRoles($cat);
            $names = [];
            foreach ($roles as $rid) {
                $names[] = isset($roleNames[$rid]) ? $roleNames[$rid] : ('#' . $rid);
            }
            $map[$id] = [
                'name'        => (string)($cat['name'] ?? ''),
                'member_read' => !empty($cat['member_read']) ? 1 : 0,
                'restricted'  => \qbcms\Core\ContentCapabilities::categoryMemberRead($cat) ? 1 : 0,
                'locked'      => \qbcms\Core\ContentCapabilities::categoryLocked($cat) ? 1 : 0,
                'roles'       => $roles,
                'role_names'  => $names,
            ];
        }
        return $map;
    }

 /**
 * 批量删除文章
 */
public function batchDelete() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $idsStr = input('ids', '', 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Article') . '&error=' . urlencode('未选择任何文章'));
        }

        $articleModel = $this->model('Article');
        $recycleModel = $this->model('Recycle');
        $articleTagModel = $this->model('ArticleTag');
        $admin = $this->getAdmin();
        $count = 0;

        foreach ($ids as $id) {
            $article = $articleModel->findById($id);
            if ($article) {
                $recycleModel->recycle('article', $article, $admin['id'], $admin['username']);
                hook('article.before_delete', $id, $article);
                $articleTagModel->deleteByArticle($id);
                $articleModel->deleteById($id);
                hook('article.after_delete', $id, $article);
Log::record('article', 'delete', $id, $article['title'] ?? '');
 // Webhook：批量删除逐篇通知
                \qbcms\Core\Api\Webhook::contentEvent('article', $id, 'deleted');
                $count++;

                if (html_static_auto_enabled()) {
                    $sh = new \qbcms\Core\StaticHtml();
 // 记录已删除，栏目与别名必须在出库前透传，否则数字/slug 产物清不掉
                    $sh->refreshArticle($id, 'delete', [
                        'category_id' => (int)($article['category_id'] ?? 0),
                        'alias'       => (string)($article['alias'] ?? ''),
                    ]);
                }
            }
        }

 // 文章变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect(admin_url('Article') . '&deleted=' . $count);
    }

 /**
 * 批量修改文章状态
 */
public function batchStatus() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $idsStr = input('ids', '', 'post');
        $status = (int)input('status', 1, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Article') . '&error=' . urlencode('未选择任何文章'));
        }

        $articleModel = $this->model('Article');
        foreach ($ids as $id) {
            $articleModel->updateById($id, ['status' => $status]);
            Log::record('article', 'status', $id, '状态改为 ' . $status);
 // Webhook：批量发布的每一篇都要单独通知
            \qbcms\Core\Api\Webhook::statusEvent('article', $id, $status);

            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($id, $status == 1 ? 'publish' : 'draft');
            }
        }

// 状态变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect(admin_url('Article') . '&saved=' . count($ids));
    }

 /**
 * 切换单篇文章的显示状态（1 ↔ 0）
 *
 * 供列表「状态」列的一体化按钮使用：按钮文字即当前状态，点击即切换。
 * 写权限、日志、静态刷新与批量 batchStatus 同一套口径，只改一条；
 * 回跳时保留列表当前的栏目 / 专题 / 关键词 / 页码筛选。
 */
    public function articleStatus() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'get');
        }

 // 回跳参数：仅保留有效筛选，避免把空条件拼进地址
        $back = [];
        $cid     = (int)input('cid', 0, 'post');
        $topicId = (int)input('topic_id', 0, 'post');
        $keyword = trim((string)input('keyword', '', 'post'));
        $page     = (int)input('page', 1, 'post');
        $pageSize = (int)input('pageSize', 0, 'post');
        if ($cid > 0) { $back['cid'] = $cid; }
        if ($topicId > 0) { $back['topic_id'] = $topicId; }
        if ($keyword !== '') { $back['keyword'] = $keyword; }
        if ($page > 1) { $back['page'] = $page; }
        if (in_array($pageSize, [10, 20, 50, 100], true) && $pageSize !== (int)get_admin_pagesize('article')) {
            $back['pageSize'] = $pageSize;
        }
        $backUrl = admin_url('Article', 'index', $back);

        $articleModel = $this->model('Article');
        $article = $id > 0 ? $articleModel->findById($id, 'id,status') : null;
        if (!$article) {
            redirect($backUrl . '&error=' . urlencode('文章不存在'));
        }

        $newStatus = ((int)$article['status'] === 1) ? 0 : 1;
        $articleModel->updateById($id, ['status' => $newStatus]);
        Log::record('article', 'status', $id, '状态改为 ' . $newStatus);
 // Webhook：单篇状态切换 = 发布 / 下线
        \qbcms\Core\Api\Webhook::statusEvent('article', $id, $newStatus);

        if (html_static_auto_enabled()) {
            $sh = new \qbcms\Core\StaticHtml();
            $sh->refreshArticle($id, $newStatus == 1 ? 'publish' : 'draft');
        }

 // 状态变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect($backUrl . '&saved=1');
    }

 /**
 * 批量设置/取消文章置顶或推荐
 * 通过 flag 指定字段（is_top / is_recommend），value 0=取消 1=设置
 */
public function batchFlag() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

 // 回跳保留列表当前的栏目 / 专题 / 关键词 / 页码 / 每页条数
        $back = [];
        $cid      = (int)input('cid', 0, 'post');
        $topicId  = (int)input('topic_id', 0, 'post');
        $keyword  = trim((string)input('keyword', '', 'post'));
        $page     = (int)input('page', 1, 'post');
        $pageSize = (int)input('pageSize', 0, 'post');
        if ($cid > 0) { $back['cid'] = $cid; }
        if ($topicId > 0) { $back['topic_id'] = $topicId; }
        if ($keyword !== '') { $back['keyword'] = $keyword; }
        if ($page > 1) { $back['page'] = $page; }
        if (in_array($pageSize, [10, 20, 50, 100], true) && $pageSize !== (int)get_admin_pagesize('article')) {
            $back['pageSize'] = $pageSize;
        }
        $backUrl = admin_url('Article', 'index', $back);

        $idsStr = input('ids', '', 'post');
        $flag   = input('flag', '', 'post');
        $value  = (int)input('value', 0, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect($backUrl . '&error=' . urlencode('未选择任何文章'));
        }

 // 字段白名单
        if (!in_array($flag, ['is_top', 'is_recommend'], true)) {
            redirect($backUrl . '&error=' . urlencode('无效的操作类型'));
        }
        $value = $value ? 1 : 0;

        $articleModel = $this->model('Article');
        $flagLabel = $flag === 'is_top' ? '置顶' : '推荐';
        foreach ($ids as $id) {
            $article = $articleModel->findById($id, 'id,title,type');
            if (!$article) continue;

 // 同步 type 兼容字段（1=置顶位，2=推荐位）：只改当前 flag 对应位，保留另一属性位
            $currentType = (int)$article['type'];
            if ($flag === 'is_top') {
                $type = $value ? ($currentType | 1) : ($currentType & ~1);
            } else {
                $type = $value ? ($currentType | 2) : ($currentType & ~2);
            }

            $articleModel->updateById($id, [$flag => $value, 'type' => $type]);
            Log::record('article', 'flag', $id, ($value ? '设置' : '取消') . $flagLabel);

            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($id, 'edit');
            }
        }

 // 属性变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect($backUrl . '&saved=' . count($ids));
    }

/**
 * 批量移动文章到指定栏目
 * 用于把同一栏目下的部分或全部文章一次性迁移到另一文章栏目，避免逐条编辑
 */
    public function batchMove() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $idsStr    = input('ids', '', 'post');
        $targetCid = (int)input('target_cid', 0, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Article') . '&error=' . urlencode('未选择任何文章'));
        }
        if ($targetCid <= 0) {
            redirect(admin_url('Article') . '&error=' . urlencode('请选择目标栏目'));
        }

 // 目标栏目校验：必须存在且为文章类型栏目（与单篇编辑的归属校验口径一致）
        $catRow = $this->model('Category')->findById($targetCid);
        if (!$catRow || strtolower((string)($catRow['model'] ?? 'article')) !== 'article') {
            redirect(admin_url('Article') . '&error=' . urlencode('所选目标栏目不是文章类型栏目'));
        }
        if (!category_accepts_content($catRow)) {
            redirect(admin_url('Article') . '&error=' . urlencode('目标栏目为频道型，只聚合子栏目，不可移入文章'));
        }

        $articleModel = $this->model('Article');
        $targetName = (string)($catRow['name'] ?? ('#' . $targetCid));
        $staticAuto = html_static_auto_enabled();
        $moved = 0;
        $skipped = 0;

        foreach ($ids as $id) {
            $article = $articleModel->findById($id, 'id,title,category_id,alias');
 // 文章不存在或已在目标栏目：跳过，不计入移动数
            if (!$article || (int)$article['category_id'] === $targetCid) {
                $skipped++;
                continue;
            }

            $articleModel->updateById($id, [
                'category_id' => $targetCid,
                'update_time' => time(),
            ]);
            Log::record('article', 'move', $id, '移动到栏目「' . $targetName . '」');

            if ($staticAuto) {
                $sh = new \qbcms\Core\StaticHtml();
 // 换栏目：旧栏目已由 updateById 覆盖，须把旧归属透传，清掉旧别名目录里的旧文件
                $sh->refreshArticle($id, 'edit', [
                    'category_id'     => $targetCid,
                    'old_category_id' => (int)($article['category_id'] ?? 0),
                    'alias'           => (string)($article['alias'] ?? ''),
                    'old_alias'       => (string)($article['alias'] ?? ''),
                ]);
            }
            $moved++;
        }

 // 栏目归属变化会影响原栏目页、目标栏目页与首页模板缓存，必须同步清除
        $this->clearTplCache();

        $url = admin_url('Article') . '&moved=' . $moved . $this->hiddenCategoryWarn($catRow);
        if ($skipped > 0) {
            $url .= '&skipped=' . $skipped;
        }
        redirect($url);
    }

 /**
 * 删除文章（先存入回收站再删除）
 */
    public function delete() {
        $this->requireWritePerm();
 // 删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }
        $articleModel = $this->model('Article');
        $id = (int)input('id', 0, 'post');

        if ($id <= 0) {
            redirect(admin_url('Article'));
        }

 // 先保存到回收站
        $article = $articleModel->findById($id);
        if ($article) {
            $recycleModel = $this->model('Recycle');
            $admin = $this->getAdmin();
            $recycleModel->recycle('article', $article, $admin['id'], $admin['username']);
        }

 // Action：删除前通知插件（插件可拦截或记录）
        hook('article.before_delete', $id, $article);

 // 清除文章的标签关联（不删除标签本身）
        $articleTagModel = $this->model('ArticleTag');
        $articleTagModel->deleteByArticle($id);

        $articleModel->deleteById($id);
        Log::record('article', 'delete', $id, $article['title'] ?? '');
 // Webhook：删除事件（内容已出库，只带 id 与模型）
        \qbcms\Core\Api\Webhook::contentEvent('article', $id, 'deleted');

 // Action：删除完成后通知插件
        hook('article.after_delete', $id, $article);

// 静态 HTML 更新
        if (html_static_auto_enabled()) {
            $sh = new \qbcms\Core\StaticHtml();
 // 记录已删除，栏目与别名必须在出库前透传，否则数字/slug 产物清不掉
            $sh->refreshArticle($id, 'delete', [
                'category_id' => (int)($article['category_id'] ?? 0),
                'alias'       => (string)($article['alias'] ?? ''),
            ]);
        }

 // 文章变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect(admin_url('Article') . '&deleted=1');
    }

/**
 * 保存到「导航隐藏」栏目时的提示后缀（只提示，不阻断保存）
 *
 * 隐藏（is_visible=0）只表示该栏目不进前台导航；栏目页、内容详情、搜索与
 * 标签调用照常可用，仅导航与栏目列表中不出现，故这里只做轻提示。
 *
 * @param array|false $catRow 栏目记录
 * @return string 形如 `&warn=xxx`；无需提示时为空串
 */
    private function hiddenCategoryWarn($catRow) {
        if (!is_array($catRow) || !isset($catRow['is_visible']) || (int)$catRow['is_visible'] === 1) {
            return '';
        }
        $name = (string)($catRow['name'] ?? '');
        return '&warn=' . urlencode('所属栏目「' . $name . '」当前为导航隐藏状态：内容前台仍可访问，但不会出现在栏目导航中。');
    }

 /**
 * 保存文章数据
 * @param int $id 0=新建, >0=更新
 */
    private function store($id) {
        $title       = input('title', '', 'post');
        $subtitle    = input('subtitle', '', 'post');
        $categoryId  = (int)input('category_id', 0, 'post');
        $author      = input('author', '', 'post');
        $source      = input('source', '', 'post');
        $keywords    = input('keywords', '', 'post');
        $seoTitle    = input('seo_title', '', 'post');
        $description = input('description', '', 'post');
        $content     = clean_html(input('content', '', 'post'));
        $thumb       = input('thumb', '', 'post');
        $sortOrder   = (int)input('sort_order', 0, 'post');
        $status      = (int)input('status', 1, 'post');
        $type        = (int)input('type', 0, 'post');
        $isTop       = (int)input('is_top', 0, 'post');
        $isRecommend = (int)input('is_recommend', 0, 'post');
        $topicId     = (int)input('topic_id', 0, 'post');
        $memberOnly  = (int)input('member_only', 0, 'post');
        $publishTimeStr = input('publish_time', '', 'post');
        $tagsInput   = input('tags', '', 'post');
        $rawAlias    = input('alias', '', 'post'); // 文章 URL 别名

 // 别名归一化与查重：同文章当前值幂等通过；空值合法（表示清除别名）
        $slugSvc = new \qbcms\Core\ArticleSlug();
 // 库未升级时 save 会安全降级不写库：有填写时在保存后提示，避免「保存成功但别名丢失」
        $aliasSchemaWarn = (!$slugSvc->schemaReady() && trim((string)$rawAlias) !== '');
        $newAlias = $slugSvc->normalize($rawAlias);
        if ($newAlias !== null && !$slugSvc->validateUnique($newAlias, $id)) {
            $err = urlencode('URL 别名已被其他文章占用，请更换');
            $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
            redirect($url . '&error=' . $err);
        }

 // 置顶/推荐以独立字段为准，兼容旧 type 属性并位运算合并（1=置顶，2=推荐）
        $isTop = $isTop ? 1 : 0;
        $isRecommend = $isRecommend ? 1 : 0;
        $type = ($isTop ? 1 : 0) | ($isRecommend ? 2 : 0);

 // 发布时间：用户可填写格式为 YYYY-MM-DD HH:MM:SS，留空则使用当前时间
        if (!empty($publishTimeStr)) {
            $publishTime = strtotime($publishTimeStr);
            if ($publishTime === false || $publishTime < 0) {
                $publishTime = time();
            }
        } else {
            $publishTime = time();
        }

// 缩略图留空时，自动从正文中提取第一张图片
        if (empty($thumb) && !empty($content)) {
            if (preg_match('/<img[^>]+\bsrc=["\']([^"\']+)["\'][^>]*>/i', $content, $matches)) {
                $thumb = $matches[1];
            }
        }

 // 内容安全：敏感词过滤（后台文章标题/摘要/关键词/来源/正文，记录操作管理员）
        $admin = $this->getAdmin();
        $filterUser = ['id' => $admin['id'], 'name' => $admin['username']];
        $title       = filter_sensitive_words($title,       'admin', $filterUser);
        $subtitle    = filter_sensitive_words($subtitle,    'admin', $filterUser);
        $description = filter_sensitive_words($description, 'admin', $filterUser);
        $keywords    = filter_sensitive_words($keywords,    'admin', $filterUser);
        $source      = filter_sensitive_words($source,      'admin', $filterUser);
        $author      = filter_sensitive_words($author,      'admin', $filterUser);
        $content     = filter_sensitive_words($content,     'admin', $filterUser);

        if (empty($title)) {
            $err = urlencode('文章标题不能为空');
            $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
            redirect($url . '&error=' . $err);
        }
        if ($categoryId <= 0) {
            $err = urlencode('请选择栏目');
            $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
            redirect($url . '&error=' . $err);
        }
 // 栏目归属校验：文章只能挂到 model=article 的栏目，跨模型提交一律拒绝
        $catRow = $this->model('Category')->findById($categoryId);
        if (!$catRow || strtolower((string)($catRow['model'] ?? 'article')) !== 'article') {
            $err = urlencode('所选栏目不是文章类型栏目');
            $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
            redirect($url . '&error=' . $err);
        }
 // 频道型栏目不可承载新内容：仅「新建」或「栏目发生变化」时校验，
 // 历史文章编辑且栏目未变须放行（存量文章不隐藏、不删除、仍可编辑）
        if (!category_accepts_content($catRow)) {
            $oldCategoryId = 0;
            if ($id > 0) {
                $beforeCatRow = $this->model('Article')->findById($id, 'id,category_id');
                $oldCategoryId = $beforeCatRow ? (int)($beforeCatRow['category_id'] ?? 0) : 0;
            }
            if ($id <= 0 || $oldCategoryId !== $categoryId) {
                $err = urlencode('该栏目为频道型，只聚合子栏目，不可直接发文或移入文章');
                $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
                redirect($url . '&error=' . $err);
            }
        }

 // 栏目已设访问权限 → 文章遵从栏目，服务端强制双字段清零；
 // 栏目未设 → 文章可设 member_only + member_roles（空名单 = 任意登录会员）
        $articleRolesRaw = (isset($_POST['member_roles']) && is_array($_POST['member_roles'])) ? $_POST['member_roles'] : [];
        $articleRoles = [];
        foreach ($articleRolesRaw as $rid) {
            $rid = (int)$rid;
            if ($rid > 0 && !in_array($rid, $articleRoles, true)) {
                $articleRoles[] = $rid;
            }
        }
 // 统一可见性控件（vis[...]）：提交了 vis 就以它为准，并回填旧列；
 // 未提交 vis（API / 批量 / 旧表单）时保持原有 member_only + member_roles 行为。
        $visPolicy = null;
        if (array_key_exists('vis', $_POST)) {
            $visPolicy = \qbcms\Core\Visibility::fromInput($_POST['vis']);
            $legacy    = \qbcms\Core\Visibility::toLegacy($visPolicy);
            $memberOnly   = (int)$legacy['member_only'];
            $articleRoles = $visPolicy['roles'];
        }
 // 只有栏目「统一管控」才禁止文章单独设置；栏目仅限定受众但未锁定时，
 // 文章仍可收紧，前台由栏目受众作为下限兜底。
        $categoryLockedBySetting = \qbcms\Core\ContentCapabilities::categoryLocked($catRow);
        if ($categoryLockedBySetting) {
            $memberOnly = 0;
            $articleRoles = [];
        } elseif ($memberOnly !== 1) {
            $articleRoles = [];
        }

        $data = [
            'title'        => $title,
            'subtitle'     => $subtitle,
            'category_id'  => $categoryId,
            'author'       => $author,
            'source'       => $source,
            'keywords'     => $keywords,
            'seo_title'    => $seoTitle,
            'description'  => $description,
            'content'      => $content,
            'thumb'        => $thumb,
            'sort_order'   => $sortOrder,
            'status'       => $status,
            'type'         => $type,
            'is_top'       => $isTop,
            'is_recommend' => $isRecommend,
            'topic_id'     => $topicId,
            'member_only'  => $memberOnly,
            'publish_time' => $publishTime,
        ];
 // 列存在性以 DDL 实测为准：model\ArticleModel 继承的 Model 基类没有 hasColumn，
 // 直接调用会致命错误（1.14.0 存量缺陷，此处一并修正）
        $articleDdl = new \qbcms\Core\Db\DDL();
        if ($articleDdl->hasColumn('articles', 'member_roles')) {
            $data['member_roles'] = implode(',', $articleRoles);
        }
 // 统一可见性规则（visibility）：与 member_only / member_roles 双写。
 // 栏目已锁定时文章字段被强制清零，这里同步写空（规则由栏目决定）；
 // 文章设为会员可见时按角色名单落 audience=member / role，保证新旧判定同源。
        if ($articleDdl->hasColumn('articles', \qbcms\Core\Db\ModelSchema::ARTICLE_VISIBILITY_COLUMN)) {
            if ($categoryRestrictedBySetting) {
 // 栏目锁定：内容级规则由栏目决定，记录列写空
                $data['visibility'] = '';
            } elseif ($visPolicy !== null) {
                $data['visibility'] = \qbcms\Core\Visibility::isBlank($visPolicy)
                    ? '' : \qbcms\Core\Visibility::encode($visPolicy);
            } elseif ($memberOnly === 1) {
                $data['visibility'] = \qbcms\Core\Visibility::encode([
                    'audience' => $articleRoles === [] ? \qbcms\Core\Visibility::AUD_MEMBER : \qbcms\Core\Visibility::AUD_ROLE,
                    'roles'    => $articleRoles,
                ]);
            } else {
                $data['visibility'] = '';
            }
        }

 // Normalize tags: Chinese commas to English, split, trim, filter
        $tagsInput = str_replace(['，', '、'], ',', $tagsInput);
        $tagNames = array_filter(array_map('trim', explode(',', $tagsInput)));

if ($id > 0) {
 // 换栏目/改名场景：先取原归属与原别名，静态刷新据此清理旧栏目目录/旧 slug 产物
            $beforeRow     = $this->model('Article')->findById($id, 'id,category_id,alias,status');
            $oldCategoryId = $beforeRow ? (int)$beforeRow['category_id'] : 0;
            $oldAlias      = $beforeRow ? (string)($beforeRow['alias'] ?? '') : '';
            $oldStatus     = $beforeRow ? (int)($beforeRow['status'] ?? 0) : 0;

 // Filter：编辑前允许插件修改数据
            $data = apply_filter('article.before_edit', $data, $id);

            $data['update_time'] = time();
            $articleModel = $this->model('Article');
 // 文章写入与别名保存同一事务；ArticleSlug::save 检测外层事务后不重复开启
            $pdo = \qbcms\Core\Database::getInstance()->getPdo();
            $pdo->beginTransaction();
            try {
                $articleModel->updateById($id, $data);
                $aliasResult = $slugSvc->save($id, $rawAlias);
                if (!$aliasResult['ok']) {
                    throw new \RuntimeException('alias_save_failed: ' . ($aliasResult['reason'] ?? ''));
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $err = urlencode('URL 别名保存失败（可能与其他文章冲突），请更换后重试');
                redirect(admin_url('Article', 'edit', ['id' => $id]) . '&error=' . $err);
            }
 // Sync tags
            $articleTagModel = $this->model('ArticleTag');
            $articleTagModel->setTagsForArticle($id, $tagNames);
            Log::record('article', 'edit', $id, $title);
 // Webhook：草稿转发布算发布事件，其余已发布内容的改动算更新
            \qbcms\Core\Api\Webhook::contentEvent(
                'article',
                $id,
                ($status === 1 && $oldStatus !== 1) ? 'publish' : 'save'
            );

 // Action：编辑完成后通知插件
            hook('article.after_edit', $id, $data);

// 静态 HTML 更新
            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($id, 'edit', [
                    'category_id'     => $categoryId,
                    'old_category_id' => $oldCategoryId,
                    'alias'           => (string)($aliasResult['alias'] ?? ''),
                    'old_alias'       => $oldAlias,
                ]);
            }

 // 文章变化会影响首页/栏目页模板缓存，必须同步清除
            $this->clearTplCache();

            redirect(admin_url('Article') . '&saved=1' . $this->hiddenCategoryWarn($catRow) . ($aliasSchemaWarn ? '&alias_schema=1' : ''));
        } else {
 // Filter：创建前允许插件修改数据
            $data = apply_filter('article.before_create', $data);

            $data['create_time'] = time();
            $data['update_time'] = time();
            $data['hits'] = 0;
            $articleModel = $this->model('Article');
 // 文章写入与别名保存同一事务；新建先拿 newId 再存别名
            $pdo = \qbcms\Core\Database::getInstance()->getPdo();
            $pdo->beginTransaction();
            try {
                $newId = $articleModel->insert($data);
                $aliasResult = $slugSvc->save((int)$newId, $rawAlias);
                if (!$aliasResult['ok']) {
                    throw new \RuntimeException('alias_save_failed: ' . ($aliasResult['reason'] ?? ''));
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $err = urlencode('URL 别名保存失败（可能与其他文章冲突），请更换后重试');
                redirect(admin_url('Article', 'create') . '&error=' . $err);
            }
 // Sync tags
            $articleTagModel = $this->model('ArticleTag');
            $articleTagModel->setTagsForArticle($newId, $tagNames);
            Log::record('article', 'add', $newId, $title);
 // Webhook：直接发新文章即发布事件，存草稿则不发
            \qbcms\Core\Api\Webhook::contentEvent('article', $newId, $status === 1 ? 'publish' : 'draft');

 // Action：创建完成后通知插件
            hook('article.after_create', $newId, $data);

 // 静态 HTML 更新（新建文章同样需要生成文章页、栏目页与首页）
            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($newId, 'publish');
            }

 // 文章变化会影响首页/栏目页模板缓存，必须同步清除
            $this->clearTplCache();

            redirect(admin_url('Article') . '&saved=1' . $this->hiddenCategoryWarn($catRow) . ($aliasSchemaWarn ? '&alias_schema=1' : ''));
        }
    }
}
