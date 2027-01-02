<?php
namespace controller;

use qbcms\Core\ContentAccess;
use qbcms\Core\ContentCapabilities;
use qbcms\Core\Controller;
use qbcms\Core\DynamicModel;
use qbcms\Core\ModelRegistry;

/**
 * 动态数据 API 控制器
 * 供静态 HTML 页面通过 AJAX 调用，注入实时数据
 *
 * 接口清单：
 * articleContent → 文章正文（含会员权限校验）
 * hit → 浏览量（自增后返回，支持 target 指定目标类型）
 * comments → 评论列表
 * counts → 点赞/收藏数 + 当前用户状态（支持 target 指定目标类型）
 * csrf → 当前会话 CSRF 令牌（供静态页刷新令牌，规避烘焙令牌失配）
 *
 * target 取值（缺省 article，保证既有调用零回归）：
 * article 文章（默认）
 * model 自定义模型内容，需另带 name=模型标识
 * topic 专题
 * guestbook 留言板
 * 注：topic / guestbook 数据表无 hits 列，浏览量统一返回 0；点赞/收藏能力
 * 当前仅对文章提供，非文章类型返回零值占位，保持接口形状一致。
 */
class ApiController extends Controller
{
 /**
 * 获取文章正文（含会员权限校验）
 * GET: /index.php?c=Api&a=articleContent&id=123
 */
    public function articleContent()
    {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

        $articleModel = $this->model('Article');
        $article = $articleModel->findById($id);

        if (!$article || $article['status'] != 1) {
            return $this->json(['error' => '文章不存在'], 404);
        }

 // 统一内容访问策略（与详情页、Openapi 同口径，显式传角色上下文）
        $category = ContentCapabilities::categoryRow((int)($article['category_id'] ?? 0));
        $access   = ContentAccess::forRow($article, $category, ContentCapabilities::visitorRoleId(), true);
        if ($access['status'] === 'category_disabled') {
            return $this->json(['error' => '文章不存在'], 404);
        }
        if (!ContentAccess::allowed($access)) {
            return $this->denyAccessResponse($access);
        }

 // 增加浏览量（静态生成时不计入）
        if (empty($_GET['_static_generate'])) {
            $articleModel->incrementHits($id);
            $article['hits']++;
        }

        return $this->json([
            'id'          => $id,
            'content'     => (string)($access['row']['content'] ?? ''),
            'hits'        => (int)$article['hits'],
            'member_only' => (int)$article['member_only'],
        ]);
    }

 /**
 * 获取浏览量（并自增）
 * GET: /index.php?c=Api&a=hit&id=123
 * GET: /index.php?c=Api&a=hit&id=123&target=model&name=product
 *
 * @return void
 */
    public function hit()
    {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

 // target 缺省 article，保持既有调用零回归
        $target = strtolower(trim((string)input('target', 'article', 'get')));

        if ($target === '' || $target === 'article') {
            $articleModel = $this->model('Article');
            $article = $articleModel->findById($id);

            if (!$article || $article['status'] != 1) {
                return $this->json(['error' => '文章不存在'], 404);
            }
            $category = ContentCapabilities::categoryRow((int)($article['category_id'] ?? 0));
            $access   = ContentAccess::forRow($article, $category, ContentCapabilities::visitorRoleId(), true);
            if ($access['status'] === 'category_disabled') {
                return $this->json(['error' => '文章不存在'], 404);
            }
            if (!ContentAccess::allowed($access)) {
                return $this->denyAccessResponse($access);
            }

            $articleModel->incrementHits($id);

            return $this->json([
                'id'   => $id,
                'hits' => (int)$article['hits'] + 1,
            ]);
        }

 // 自定义模型内容：仅在数据表存在 hits 列时自增，否则返回零值（不伪造浏览量）
        if ($target === 'model') {
            $name = strtolower(trim((string)input('name', '', 'get')));
            if ($name === '') {
                return $this->json(['error' => '参数错误'], 400);
            }
            try {
                $model = DynamicModel::of($name);
            } catch (\Throwable $e) {
                return $this->json(['error' => '模型不存在'], 404);
            }

            $table = $model->fullTable();
            $row   = $this->db->fetch("SELECT * FROM {$table} WHERE id = ?", [$id]);
            if (!$row || (isset($row['status']) && (int)$row['status'] !== 1)) {
                return $this->json(['error' => '内容不存在'], 404);
            }

 // 该模型未启用浏览量字段：返回零值，不做无意义写入
            if (!$model->hasColumn('hits')) {
                return $this->json(['id' => $id, 'hits' => 0]);
            }

            if (empty($_GET['_static_generate'])) {
                $this->db->exec("UPDATE {$table} SET hits = hits + 1 WHERE id = ?", [$id]);
                return $this->json(['id' => $id, 'hits' => (int)$row['hits'] + 1]);
            }
            return $this->json(['id' => $id, 'hits' => (int)$row['hits']]);
        }

 // 专题 / 留言板：数据表无 hits 列，返回零值占位
        if ($target === 'topic' || $target === 'guestbook') {
            return $this->json(['id' => $id, 'hits' => 0]);
        }

        return $this->json(['error' => '不支持的类型'], 400);
    }

 /**
 * 批量获取文章浏览量（只读，不递增）
 * GET: /index.php?c=Api&a=hitsBatch&ids=1,2,3
 */
    public function hitsBatch()
    {
        $idsRaw = input('ids', '', 'get');
        $ids = array_values(array_filter(array_map('intval', explode(',', $idsRaw))));
        if (empty($ids)) {
            return $this->json(['error' => '参数错误'], 400);
        }
        $ids = array_slice($ids, 0, 100);

 // 计数接口同样收口到统一访问策略，避免通过批量浏览数探测受限文章
        $table    = $this->db->table('articles');
        $catTable = $this->db->table('categories');
        $ph       = implode(',', array_fill(0, count($ids), '?'));
        $rows     = $this->db->fetchAll(
            "SELECT a.* FROM {$table} a INNER JOIN {$catTable} c ON c.id = a.category_id AND c.status = 1"
            . " WHERE a.id IN ({$ph}) AND a.status = 1",
            $ids
        );
        $roleId = ContentCapabilities::visitorRoleId();
        $items  = [];
        foreach ($rows as $row) {
            $category = ContentCapabilities::categoryRow((int)$row['category_id']);
            if (!ContentAccess::allowed(ContentAccess::forRow($row, $category, $roleId, false))) {
                continue;
            }
            $items[] = ['id' => (int)$row['id'], 'hits' => (int)$row['hits']];
        }

        return $this->json([
            'items' => $items,
        ]);
    }

 /**
 * 获取目标评论列表
 * GET: /index.php?c=Api&a=comments&id=123&page=1
 * GET: /index.php?c=Api&a=comments&id=5&target=model&name=product
 *
 * target 缺省 article，保持既有调用零回归；model 需另带 name=模型标识。
 */
    public function comments()
    {
        $id = (int)input('id', 0, 'get');
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = max(1, min(50, (int)input('pageSize', 10, 'get')));

        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

        $target = strtolower(trim((string)input('target', 'article', 'get')));
        if ($target === '') {
            $target = 'article';
        }
        if (!in_array($target, ['article', 'model', 'topic', 'guestbook'], true)) {
            return $this->json(['error' => '不支持的类型'], 400);
        }

        $roleId = ContentCapabilities::visitorRoleId();

 // 评论读取不得成为受限内容的旁路：article / model 先走统一内容访问策略
        if ($target === 'article') {
            $articleModel = $this->model('Article');
            $article = $articleModel->findById($id);
            if (!$article || $article['status'] != 1) {
                return $this->json(['error' => '文章不存在'], 404);
            }
            $category = ContentCapabilities::categoryRow((int)($article['category_id'] ?? 0));
            $access   = ContentAccess::forRow($article, $category, $roleId, true);
            if ($access['status'] === 'category_disabled') {
                return $this->json(['error' => '文章不存在'], 404);
            }
            if (!ContentAccess::allowed($access)) {
                return $this->denyAccessResponse($access);
            }
        }

        if ($target === 'model') {
            $name = strtolower(trim((string)input('name', '', 'get')));
            if ($name === '') {
                return $this->json(['error' => '参数错误'], 400);
            }
            try {
                $model = DynamicModel::of($name);
            } catch (\Throwable $e) {
                return $this->json(['error' => '模型不存在'], 404);
            }
            $table = $model->fullTable();
            $row   = $this->db->fetch("SELECT * FROM {$table} WHERE id = ?", [$id]);
            if (!$row || (isset($row['status']) && (int)$row['status'] !== 1)) {
                return $this->json(['error' => '内容不存在'], 404);
            }
            $catRow = isset($row['category_id']) ? ContentCapabilities::categoryRow((int)$row['category_id']) : null;
            $access = ContentAccess::forRow($row, $catRow, $roleId, true, $model->options());
            if ($access['status'] === 'category_disabled') {
                return $this->json(['error' => '内容不存在'], 404);
            }
            if (!ContentAccess::allowed($access)) {
                return $this->denyAccessResponse($access);
            }

 // 评论门控同口径：模型未开放评论时不返回评论列表；
 // counts 不在本块范围（它只返回点赞与收藏计数，不含评论数）。
            if (!ContentCapabilities::enabled($model->options(), 'feature_comment')) {
                return $this->json([
                    'id'         => $id,
                    'target'     => $target,
                    'page'       => $page,
                    'pageSize'   => $pageSize,
                    'list'       => [],
                    'html'       => '',
                    'comment_on' => 0,
                ]);
            }
        }

        $commentModel = $this->model('Comment');
        $list = $commentModel->getByArticle($id, $pageSize, $target);
        $html = \model\CommentModel::renderListHtml($list);

        return $this->json([
            'id'       => $id,
            'target'   => $target,
            'page'     => $page,
            'pageSize' => $pageSize,
            'list'     => $list,
            'html'     => $html,
        ]);
    }

 /**
 * 获取点赞/收藏数及当前用户状态
 * GET: /index.php?c=Api&a=counts&id=123
 * GET: /index.php?c=Api&a=counts&id=123&target=model&name=product
 *
 * @return void
 */
    public function counts()
    {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            return $this->json(['error' => '参数错误'], 400);
        }

        $target = strtolower(trim((string)input('target', 'article', 'get')));
        if ($target === '') {
            $target = 'article';
        }
        if (!in_array($target, ['article', 'model', 'topic', 'guestbook'], true)) {
            return $this->json(['error' => '不支持的类型'], 400);
        }

 // 自定义模型内容：校验模型与内容存在后，按通用目标统计
 // （article_id 承载目标 ID，target_type 区分 article/model/topic/guestbook）
        if ($target === 'model') {
            $name = strtolower(trim((string)input('name', '', 'get')));
            if ($name === '') {
                return $this->json(['error' => '参数错误'], 400);
            }
            try {
                $model = DynamicModel::of($name);
            } catch (\Throwable $e) {
                return $this->json(['error' => '模型不存在'], 404);
            }
            $table = $model->fullTable();
            $row   = $this->db->fetch("SELECT * FROM {$table} WHERE id = ?", [$id]);
            if (!$row || (isset($row['status']) && (int)$row['status'] !== 1)) {
                return $this->json(['error' => '内容不存在'], 404);
            }
            $catRow = isset($row['category_id']) ? ContentCapabilities::categoryRow((int)$row['category_id']) : null;
            $access = ContentAccess::forRow($row, $catRow, ContentCapabilities::visitorRoleId(), true, $model->options());
            if ($access['status'] === 'category_disabled') {
                return $this->json(['error' => '内容不存在'], 404);
            }
            if (!ContentAccess::allowed($access)) {
                return $this->denyAccessResponse($access);
            }
        } elseif ($target === 'article') {
            $articleModel = $this->model('Article');
            $article = $articleModel->findById($id);
            if (!$article || $article['status'] != 1) {
                return $this->json(['error' => '文章不存在'], 404);
            }
            $category = ContentCapabilities::categoryRow((int)($article['category_id'] ?? 0));
            $access   = ContentAccess::forRow($article, $category, ContentCapabilities::visitorRoleId(), true);
            if ($access['status'] === 'category_disabled') {
                return $this->json(['error' => '文章不存在'], 404);
            }
            if (!ContentAccess::allowed($access)) {
                return $this->denyAccessResponse($access);
            }
        }

 // 专题 / 留言板：数据表无点赞/收藏，返回零值占位，保持接口形状一致
        if ($target === 'topic' || $target === 'guestbook') {
            return $this->json([
                'id'          => $id,
                'target'      => $target,
                'likes'       => 0,
                'favorites'   => 0,
                'isLiked'     => false,
                'isFavorited' => false,
            ]);
        }

        $likeModel = $this->model('ArticleLike');
        $favModel  = $this->model('ArticleFavorite');

 // 目标模型标识：仅模型目标参与匹配（文章等目标为空串，与写入口径一致）
        $modelKey = ($target === 'model') ? ($name ?? '') : '';

        $likes      = $likeModel->getLikeCount($id, $target, $modelKey);
        $favorites  = $favModel->getFavoriteCount($id, $target, $modelKey);

 // 当前用户状态（：禁用会员实时失效，不返回其点赞/收藏状态）
        $memberId      = member_is_logged_in() ? (int)$_SESSION['member_id'] : 0;
        $isLiked       = false;
        $isFavorited   = false;

        if ($memberId > 0) {
            $isLiked     = $likeModel->isLiked($id, $memberId, '', $target, $modelKey);
            $isFavorited = $favModel->isFavorited($id, $memberId, $target, $modelKey);
        }

        return $this->json([
            'id'           => $id,
            'target'       => $target,
            'likes'        => (int)$likes,
            'favorites'    => (int)$favorites,
            'isLiked'      => (bool)$isLiked,
            'isFavorited'  => (bool)$isFavorited,
        ]);
    }

 /**
 * 获取当前会话 CSRF 令牌（只读）
 * GET: /index.php?c=Api&a=csrf
 *
 * 静态 HTML 产物在生成时烘焙的是「生成期会话」的 CSRF 令牌，访客会话与之
 * 不同，故静态页上的点赞/收藏/评论等 POST 会因校验失败一律返回 403。前端
 * 在首次 POST 前调用本接口取回当前访客会话令牌并刷新 window.QBCMS_CSRF
 * （inject_csrf_js 的 XHR/fetch 补丁在发送时读取该全局变量，刷新后即生效）。
 */
    public function csrf()
    {
        $token = function_exists('csrf_token') ? (string)csrf_token() : '';
        return $this->json(['token' => $token]);
    }

 /**
 * 内容访问拒绝的统一 403 响应：只返回状态标识，不返回正文、摘要或任何受限片段
 * @param array $access ContentAccess::forRow 结果
 * @return void
 */
    private function denyAccessResponse(array $access)
    {
        $needLogin = (string)($access['status'] ?? '') === 'deny_login';
        return $this->json([
            'error'      => $needLogin ? '需要登录' : '当前会员角色不可查看',
            'need_login' => $needLogin,
            'need_role'  => !$needLogin,
        ], 403);
    }
}