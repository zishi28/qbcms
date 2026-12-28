<?php
/**
 * 文章列表视图
 * 
 * 接收变量：
 * @var array $list       文章列表
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var int   $cid        栏目筛选
 * @var string $keyword    搜索关键词
 * @var array $tree       栏目树
 * @var array $admin      管理员信息
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');
$warnMsg = input('warn', '', 'get');
$movedRaw = input('moved', '', 'get');
$skippedCount = (int)input('skipped', 0, 'get');
$aliasSchemaWarn = (int)input('alias_schema', 0, 'get');

// v1.14.0 条目 27 / v1.15.0：有效阅读权限徽标
// 新列 visibility 优先；旧栏目的 member_read 仅作为缺列时的兼容回退。
$afCatReadMap = [];
$afCatVisMap  = [];
$cidIsChannel = false;
foreach ((array)(isset($tree) ? $tree : []) as $afCat) {
    if (is_array($afCat) && isset($afCat['id'])) {
        // 不要覆盖控制器传入的 $cid：它是当前筛选栏目，后面筛选下拉、
        // 新增文章链接、分页和批量操作都要保留这个值。
        $afCatId = (int)$afCat['id'];
        if ($afCatId === (int)$cid && !category_accepts_content($afCat)) {
            $cidIsChannel = true;
        }
        $afCatReadMap[$afCatId] = !empty($afCat['member_read']);
        $catPol = \qbcms\Core\Visibility::fromRow($afCat, 'visibility');
        if ($catPol !== null && !\qbcms\Core\Visibility::isBlank($catPol)) {
            $afCatVisMap[$afCatId] = \qbcms\Core\Visibility::describe($catPol);
        }
    }
}

if (!function_exists('article_page_url')) {
    function article_page_url($page, $cid, $keyword, $pageSize = 0, $topicId = 0) {
        $params = ['page' => $page];
        if ($cid > 0) $params['cid'] = $cid;
        if (!empty($keyword)) $params['keyword'] = $keyword;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        if ($topicId > 0) $params['topic_id'] = $topicId;
        return admin_url('Article', 'index', $params);
    }
}
// 每页条数切换时保留当前筛选条件（含专题筛选）
$pageSizeQuery = ['cid' => $cid, 'keyword' => urlencode($keyword)];
if (!empty($topicId)) {
    $pageSizeQuery['topic_id'] = $topicId;
}

// 状态文本
if (!function_exists('status_text')) {
    function status_text($status) {
        return $status == 1 ? '已发布' : '草稿';
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 保存成功！</strong> 文章已保存。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 文章已删除。</div>
<?php endif; ?>
<?php if ($aliasSchemaWarn > 0): ?>
<div class="alert" style="background:#fff8e6;border:1px solid #f0d59a;color:#7a5b12;">
    <strong>注意：</strong>数据库尚未完成 1.12.0 升级，本次填写的 URL 别名没有保存。可重新访问安装向导完成升级，或执行 <code>install/upgrade/1.12.0_article_alias.php</code>（或迁移脚本包内的同名脚本）后再填写。
</div>
<?php endif; ?>
<?php if ($warnMsg !== ''): ?>
<div class="alert" style="background:#fff8e6;border:1px solid #f0d59a;color:#7a5b12;">
    <strong>提示：</strong><?php echo e($warnMsg); ?>
</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>
<?php if (!empty($cidIsChannel)): ?>
<div class="alert" style="background:#fff8e6;border:1px solid #f0d59a;color:#7a5b12;">
    <strong>频道型栏目：</strong>当前栏目只聚合子栏目，不能直接发文；请在子栏目中添加文章。
</div>
<?php endif; ?>
<?php if ($movedRaw !== ''): ?>
<div class="alert alert-success"><strong>✓ 移动完成！</strong> 已将 <?php echo (int)$movedRaw; ?> 篇文章移动到目标栏目。<?php if ($skippedCount > 0): ?>其中 <?php echo $skippedCount; ?> 篇已在目标栏目，已跳过。<?php endif; ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>文章管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 篇文章</p>
    </div>
    <div class="page-header-right">
        <?php if (!empty($cidIsChannel)): ?>
        <button type="button" class="btn btn-primary" disabled title="频道型栏目只聚合子栏目，不能直接发文" style="opacity:.5;cursor:not-allowed;">+ 新增文章</button>
        <?php else: ?>
        <a href="<?php echo $cid > 0 ? admin_url('Article', 'create', ['cid' => $cid]) : admin_url('Article', 'create'); ?>" class="btn btn-primary">+ 新增文章</a>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($currentTopic)): ?>
<div class="alert" style="background:#f0f7ff;border:1px solid #bae0ff;color:#0958d9;">
    <strong>专题筛选：</strong><?php echo e($currentTopic['title']); ?>（共 <?php echo (int)$total; ?> 篇文章）
    <a href="<?php echo admin_url('Article'); ?>" class="btn-mini" style="margin-left:8px;">清除筛选</a>
</div>
<?php endif; ?>

<!-- 筛选栏 + 分页条数 -->
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:12px;">
    <div class="filter-bar">
        <form method="get" action="<?php echo admin_url('Article'); ?>">
            <input type="hidden" name="c" value="Article">
            <input type="hidden" name="a" value="index">
            <select name="cid" class="form-select-inline cat-tree-select">
                <?php echo category_tree_options($tree, ['placeholder' => '-- 全部栏目 --', 'selected' => $cid]); ?>
            </select>
            <input type="text" name="keyword" value="<?php echo e($keyword); ?>" 
                   placeholder="搜索标题..." class="search-input">
            <button type="submit" class="btn btn-default">搜索</button>
            <?php if (!empty($cid) || !empty($keyword)): ?>
            <a href="<?php echo admin_url('Article'); ?>" class="btn btn-default">重置</a>
            <?php endif; ?>
        </form>
    </div>
    <div style="display:flex;align-items:center;gap:4px;font-size:13px;color:var(--admin-text-secondary);">
        <label>每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Article","index",$pageSizeQuery); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
        <label>条</label>
    </div>
</div>

<!-- 文章表格 -->
<div class="panel">
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Article', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '置顶');">
            <input type="hidden" name="ids" id="batchTopIds" value="">
            <input type="hidden" name="cid" value="<?php echo (int)$cid; ?>">
            <input type="hidden" name="topic_id" value="<?php echo (int)$topicId; ?>">
            <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
            <input type="hidden" name="flag" value="is_top">
            <input type="hidden" name="value" value="1">
            <button type="submit" class="btn-batch btn-batch-hide">批量置顶</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '推荐');">
            <input type="hidden" name="ids" id="batchRecommendIds" value="">
            <input type="hidden" name="cid" value="<?php echo (int)$cid; ?>">
            <input type="hidden" name="topic_id" value="<?php echo (int)$topicId; ?>">
            <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
            <input type="hidden" name="flag" value="is_recommend">
            <input type="hidden" name="value" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量推荐</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '取消置顶');">
            <input type="hidden" name="ids" id="batchUntopIds" value="">
            <input type="hidden" name="cid" value="<?php echo (int)$cid; ?>">
            <input type="hidden" name="topic_id" value="<?php echo (int)$topicId; ?>">
            <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
            <input type="hidden" name="flag" value="is_top">
            <input type="hidden" name="value" value="0">
            <button type="submit" class="btn-batch">取消置顶</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '取消推荐');">
            <input type="hidden" name="ids" id="batchUnrecommendIds" value="">
            <input type="hidden" name="cid" value="<?php echo (int)$cid; ?>">
            <input type="hidden" name="topic_id" value="<?php echo (int)$topicId; ?>">
            <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
            <input type="hidden" name="flag" value="is_recommend">
            <input type="hidden" name="value" value="0">
            <button type="submit" class="btn-batch">取消推荐</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '发布');">
            <input type="hidden" name="ids" id="batchPublishIds" value="">
            <input type="hidden" name="status" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量发布</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '设为草稿');">
            <input type="hidden" name="ids" id="batchDraftIds" value="">
            <input type="hidden" name="status" value="0">
            <button type="submit" class="btn-batch">批量草稿</button>
        </form>
        <form method="post" action="<?php echo admin_url('Article', 'batchMove'); ?>" class="batch-form" onsubmit="return confirmBatchMove(this);">
            <input type="hidden" name="ids" id="batchMoveIds" value="">
            <select name="target_cid" id="batchMoveTarget" class="form-select-inline cat-tree-select" style="padding:5px 10px;font-size:13px;">
                <option value="">移动到栏目…</option>
                <?php foreach ($tree as $cat): ?>
                <?php $isChannel = !category_accepts_content($cat); ?>
                <option value="<?php echo (int)$cat['id']; ?>" data-name="<?php echo e($cat['name']); ?>"<?php echo $isChannel ? ' disabled' : ''; ?>><?php echo e($cat['level_prefix'] . $cat['name'] . ((isset($cat['is_visible']) && (int)$cat['is_visible'] !== 1) ? '（导航隐藏）' : '') . ($isChannel ? '（频道型）' : '')); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-batch btn-batch-move">批量移动</button>
        </form>
    </div>
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 70px;">缩略图</th>
                    <th>标题</th>
                    <th style="width: 120px;">栏目</th>
                    <th style="width: 120px;">专题</th>
                    <th style="width: 80px;">作者</th>
                    <th style="width: 55px;">浏览</th>
                    <th style="width: 55px;">点赞</th>
                    <th style="width: 55px;">收藏</th>
                    <th style="width: 60px;">排序</th>
                    <th style="width: 150px;">发布时间</th>
                    <th style="width: 300px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="13" style="text-align: center; padding: 40px; color: var(--admin-text-muted);">
                        暂无文章，点击右上角"新增文章"开始创作
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                <tr>
                    <td style="text-align: center;"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                    <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                    <td style="text-align: center;">
                        <?php if (!empty($row['thumb'])): ?>
                        <img src="<?php echo e($row['thumb']); ?>" alt="" style="width: 50px; height: 40px; object-fit: cover; border-radius: 3px;">
                        <?php else: ?>
                        <span style="color: #ccc; font-size: 12px;">-</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a href="<?php echo article_url($row['id']); ?>" target="_blank"><?php echo e($row['title']); ?></a>
                        <?php
                        $rowVisDesc = '';
                        if (array_key_exists('visibility', $row)) {
                            $rowPol = \qbcms\Core\Visibility::fromRow($row, 'visibility');
                            if ($rowPol !== null && !\qbcms\Core\Visibility::isBlank($rowPol)) {
                                $rowVisDesc = \qbcms\Core\Visibility::describe($rowPol);
                            }
                        }
                        $catVisDesc = $afCatVisMap[(int)($row['category_id'] ?? 0)] ?? '';
                        ?>
                        <?php if ($rowVisDesc !== ''): ?>
                        <span class="badge badge-warning" title="<?php echo e($rowVisDesc); ?>">受限</span>
                        <?php elseif ($catVisDesc !== ''): ?>
                        <span class="badge badge-member" title="<?php echo e($catVisDesc); ?>">栏目受限</span>
                        <?php elseif (!empty($row['member_only'])): ?>
                        <span class="badge badge-member">会员</span>
                        <?php elseif (!empty($afCatReadMap[(int)($row['category_id'] ?? 0)])): ?>
                        <span class="badge badge-member">栏目会员</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo e($row['category_name'] ?: '-'); ?></td>
                    <td>
                        <?php if (!empty($row['topic_title'])): ?>
                        <a href="<?php echo admin_url('Article', 'index', ['topic_id' => (int)$row['topic_id']]); ?>"
                           style="color:var(--admin-primary);text-decoration:none;" title="查看该专题下的文章"><?php echo e($row['topic_title']); ?></a>
                        <?php else: ?>
                        <span style="color:#ccc;">-</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo e($row['author'] ?: '-'); ?></td>
                    <td style="text-align: center;"><?php echo (int)$row['hits']; ?></td>
                    <td style="text-align: center;">
                        <span class="text-red"><?php echo (int)($row['like_count'] ?? 0); ?></span>
                    </td>
                    <td style="text-align: center;">
                        <span class="text-yellow"><?php echo (int)($row['favorite_count'] ?? 0); ?></span>
                    </td>
                    <td style="text-align: center;"><?php echo (int)$row['sort_order']; ?></td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);">
                            <?php $pubTime = $row['publish_time'] ?? $row['create_time'] ?? 0; echo $pubTime > 0 ? date('Y-m-d H:i', $pubTime) : '-'; ?>
                        </td>
                        <td class="td-actions">
                            <?php /* 状态：显示 / 隐藏 一体按钮，文字即当前状态，点击切换；回跳保留当前筛选 */ ?>
                            <?php $stOn = ((int)$row['status'] === 1); ?>
                            <form method="post" action="<?php echo admin_url('Article', 'articleStatus', ['id' => (int)$row['id']]); ?>">
                                <input type="hidden" name="cid" value="<?php echo (int)$cid; ?>">
                                <input type="hidden" name="topic_id" value="<?php echo (int)$topicId; ?>">
                                <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
                                <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
                                <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
                                <button type="submit" class="btn-mini<?php echo $stOn ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $stOn ? '当前为显示，点击隐藏（转为草稿）' : '当前为隐藏（草稿），点击显示'; ?>"
                                        aria-label="<?php echo $stOn ? '当前为显示，点击隐藏' : '当前为隐藏，点击显示'; ?>"><?php echo $stOn ? '显示' : '隐藏'; ?></button>
                            </form>
                            <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>">
                                <input type="hidden" name="ids" value="<?php echo (int)$row['id']; ?>">
                                <input type="hidden" name="cid" value="<?php echo (int)$cid; ?>">
            <input type="hidden" name="topic_id" value="<?php echo (int)$topicId; ?>">
            <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
            <input type="hidden" name="flag" value="is_top">
                                <input type="hidden" name="value" value="<?php echo !empty($row['is_top']) ? '0' : '1'; ?>">
                                <button type="submit" class="btn-mini<?php echo !empty($row['is_top']) ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo !empty($row['is_top']) ? '取消置顶' : '置顶'; ?>"
                                        aria-pressed="<?php echo !empty($row['is_top']) ? 'true' : 'false'; ?>">置顶</button>
                            </form>
                            <form method="post" action="<?php echo admin_url('Article', 'batchFlag'); ?>">
                                <input type="hidden" name="ids" value="<?php echo (int)$row['id']; ?>">
                                <input type="hidden" name="cid" value="<?php echo (int)$cid; ?>">
            <input type="hidden" name="topic_id" value="<?php echo (int)$topicId; ?>">
            <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
            <input type="hidden" name="flag" value="is_recommend">
                                <input type="hidden" name="value" value="<?php echo !empty($row['is_recommend']) ? '0' : '1'; ?>">
                                <button type="submit" class="btn-mini<?php echo !empty($row['is_recommend']) ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo !empty($row['is_recommend']) ? '取消推荐' : '推荐'; ?>"
                                        aria-pressed="<?php echo !empty($row['is_recommend']) ? 'true' : 'false'; ?>">推荐</button>
                            </form>
                            <a href="<?php echo admin_url('Article', 'edit', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Article', 'delete', ['id' => $row['id']]); ?>" 
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除文章「<?php echo e($row['title']); ?>」吗？');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->
<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo article_page_url(1, $cid, $keyword, $pageSize, $topicId); ?>" class="page-link">首页</a>
    <a href="<?php echo article_page_url($page - 1, $cid, $keyword, $pageSize, $topicId); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo article_page_url($i, $cid, $keyword, $pageSize, $topicId); ?>" 
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo article_page_url($page + 1, $cid, $keyword, $pageSize, $topicId); ?>" class="page-link">下一页</a>
    <a href="<?php echo article_page_url($totalPages, $cid, $keyword, $pageSize, $topicId); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.filter-bar { margin-bottom: 16px; }
.filter-bar form { display: flex; gap: 8px; align-items: center; }
.form-select-inline { padding: 7px 12px; border: 1px solid var(--admin-border-light); border-radius: 4px; font-size: 14px; }
.search-input { padding: 7px 12px; border: 1px solid var(--admin-border-light); border-radius: 4px; font-size: 14px; width: 200px; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table tbody tr:hover { background: #f7f9fc; }
.article-title { color: var(--admin-text); text-decoration: none; font-weight: 500; }
.article-title:hover { color: var(--admin-primary); }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }
.badge-info { background: var(--admin-info-bg); color: #1890ff; }
.text-green { color: #52c41a; }
.text-gray { color: var(--admin-text-muted); }
.text-orange { color: #d46b08; }
.text-teal { color: #08979c; }
.text-red { color: #cf1322; }
.text-yellow { color: #d48806; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }

/* 状态 / 特性按钮统一口径（与自定义模型列表一致）：激活态绿底白字，未激活朴素 */
.btn-flag-on { color: var(--admin-surface); background: #16a34a; border-color: #16a34a; }
.btn-flag-on:hover,
.btn-flag-on:focus { background: #15803d; border-color: #15803d; color: var(--admin-surface); }

/* 操作区：一条记录一行，按钮横排不换行 */
.td-actions { white-space: nowrap; }
.td-actions form { display: inline-block; margin: 0; }
.td-actions .btn-mini,
.td-actions .btn-danger-mini { display: inline-block; vertical-align: middle; margin-bottom: 2px; }

.badge-member { background: var(--admin-info-bg); color: #1890ff; border: 1px solid #91d5ff; margin-left: 4px; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.page-info { margin-left: 12px; font-size: 13px; color: var(--admin-text-muted); }

/* 批量操作栏 */
.btn-sm { padding: 4px 12px; font-size: 12px; border-radius: 3px; border: 1px solid var(--admin-border-light); cursor: pointer; }
.btn-warning { background: #faad14; border-color: #d48806; color: var(--admin-surface); }
.btn-info { background: #13c2c2; border-color: #08979c; color: var(--admin-surface); }
.btn-danger { background: #ff4d4f; border-color: #cf1322; color: var(--admin-surface); }
</style>

<script>
(function() {
    var checkAll = document.getElementById('checkAll');
    var rowChecks = document.querySelectorAll('.row-check');
    var batchBar = document.getElementById('batchBar');
    var batchCount = document.getElementById('batchCount');
    var batchDeleteIds = document.getElementById('batchDeleteIds');
    var batchPublishIds = document.getElementById('batchPublishIds');
    var batchDraftIds = document.getElementById('batchDraftIds');
    var batchTopIds = document.getElementById('batchTopIds');
    var batchRecommendIds = document.getElementById('batchRecommendIds');
    var batchUntopIds = document.getElementById('batchUntopIds');
    var batchUnrecommendIds = document.getElementById('batchUnrecommendIds');
    var batchMoveIds = document.getElementById('batchMoveIds');

    function updateBatch() {
        var checked = [];
        rowChecks.forEach(function(cb) {
            if (cb.checked) checked.push(cb.value);
        });
        var ids = checked.join(',');
        if (batchDeleteIds) batchDeleteIds.value = ids;
        if (batchPublishIds) batchPublishIds.value = ids;
        if (batchDraftIds) batchDraftIds.value = ids;
        if (batchTopIds) batchTopIds.value = ids;
        if (batchRecommendIds) batchRecommendIds.value = ids;
        if (batchUntopIds) batchUntopIds.value = ids;
        if (batchUnrecommendIds) batchUnrecommendIds.value = ids;
        if (batchMoveIds) batchMoveIds.value = ids;
        if (batchCount) batchCount.textContent = checked.length;
        if (batchBar) batchBar.style.display = checked.length > 0 ? 'flex' : 'none';
    }

    if (checkAll) {
        checkAll.addEventListener('change', function() {
            rowChecks.forEach(function(cb) {
                cb.checked = checkAll.checked;
            });
            updateBatch();
        });
    }

    rowChecks.forEach(function(cb) {
        cb.addEventListener('change', updateBatch);
    });

    window.confirmBatch = function(form, actionName) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) {
            alert('请先选择要操作的条目');
            return false;
        }
        return confirm('确定要' + actionName + '选中的 ' + ids.split(',').length + ' 项吗？');
    };

    window.confirmBatchMove = function(form) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) {
            alert('请先选择要操作的条目');
            return false;
        }
        var sel = form.querySelector('select[name="target_cid"]');
        if (!sel || !sel.value) {
            alert('请先选择目标栏目');
            if (sel) sel.focus();
            return false;
        }
        var opt = sel.options[sel.selectedIndex];
        var targetName = (opt.getAttribute('data-name') || opt.text).trim();
        return confirm('确定要把选中的 ' + ids.split(',').length + ' 篇文章移动到「' + targetName + '」吗？');
    };
})();
</script>
