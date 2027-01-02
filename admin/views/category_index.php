<?php
/**
 * 栏目列表视图（树形展示）
 * 
 * 接收变量：
 * @var array $tree 树形栏目列表（含 level_prefix）
 * @var array $contentCounts 栏目内容数映射（catId => int）
 * @var array $modelTitles 模型标识 => 模型名称 映射
 * @var array $admin 管理员信息
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$batchCount = (int)input('batch_count', 0, 'get');
$errorMsg = input('error', '', 'get');
$contentCounts = isset($contentCounts) ? $contentCounts : [];
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 保存成功！</strong> 栏目信息已更新。<?php if ($batchCount > 0) echo "（本次共影响 {$batchCount} 条记录）"; ?></div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 栏目已删除。<?php if ($batchCount > 0) echo "（本次共影响 {$batchCount} 条记录）"; ?></div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>栏目管理</h2>
        <p class="page-desc">管理网站栏目，支持无限级目录树。每个栏目可绑定独立模板。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Category', 'create'); ?>" class="btn btn-primary">+ 添加栏目</a>
    </div>
</div>

<div class="panel">
    <!-- 批量操作栏（勾选后显示） -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <label class="batch-select-all">
            <input type="checkbox" id="selectAll"> <span>全选</span>
        </label>
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <div class="batch-actions">
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('启用');">
                <input type="hidden" name="batch_action" value="batch_enable">
                <input type="hidden" name="ids" id="batchEnableIds" value="">
                <button type="submit" class="btn-batch btn-batch-show">批量启用</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('停用');">
                <input type="hidden" name="batch_action" value="batch_disable">
                <input type="hidden" name="ids" id="batchDisableIds" value="">
                <button type="submit" class="btn-batch btn-batch-hide">批量停用</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('加入导航');">
                <input type="hidden" name="batch_action" value="batch_show">
                <input type="hidden" name="ids" id="batchShowIds" value="">
                <button type="submit" class="btn-batch btn-batch-show">批量加入导航</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('移出导航');">
                <input type="hidden" name="batch_action" value="batch_hide">
                <input type="hidden" name="ids" id="batchHideIds" value="">
                <button type="submit" class="btn-batch btn-batch-hide">批量移出导航</button>
            </form>
            <form method="post" action="<?php echo admin_url('Category', 'batch'); ?>" class="batch-form" onsubmit="return confirmBatch('删除');">
                <input type="hidden" name="batch_action" value="batch_delete">
                <input type="hidden" name="ids" id="batchDeleteIds" value="">
                <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
            </form>
        </div>
    </div>

    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;"><input type="checkbox" id="selectAllHeader"></th>
                    <th class="w-50">ID</th>
                    <th class="w-50">排序</th>
                    <th style="padding-left: 34px;">栏目名称</th>
                    <th class="w-90">模型名称</th>
                    <th class="w-120">别名</th>
                    <th class="w-120">列表模板</th>
                    <th class="w-120">文章模板</th>
                    <th class="w-100">栏目状态</th>
                    <th class="w-100">导航显示</th>
                    <th class="w-80">内容数</th>
                    <th class="w-180">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tree)): ?>
                <?php echo admin_empty_row(12, '暂无栏目，点击右上角"添加栏目"创建第一个栏目'); ?>
                <?php else: ?>
                    <?php foreach ($tree as $cat): ?>
                <tr>
                    <td class="u-center">
                        <input type="checkbox" name="ids[]" value="<?php echo (int)$cat['id']; ?>" class="row-checkbox">
                    </td>
                    <td class="u-center"><code style="font-size:13px;color:var(--admin-primary);background:#f0f4ff;padding:2px 6px;border-radius:var(--admin-radius);"><?php echo (int)$cat['id']; ?></code></td>
                    <td class="u-center"><?php echo (int)$cat['sort_order']; ?></td>
                    <td>
                        <?php echo category_tree_node_html($cat, true); ?>
                        <?php if (!category_accepts_content($cat)): ?><span class="badge badge-info" style="margin-left:6px;">频道型</span><?php endif; ?>
                    </td>
                        <td>
                            <?php
                            $__modelName = strtolower(trim((string)($cat['model'] ?? '')));
                            $__modelName = $__modelName !== '' ? $__modelName : 'article';
                            $__modelTitle = (isset($modelTitles[$__modelName]) && $modelTitles[$__modelName] !== '')
                                ? $modelTitles[$__modelName] : $__modelName;
                            echo e($__modelTitle);
                            ?>
                        </td>
                        <td><?php echo e($cat['alias'] ?: '-'); ?></td>
                        <td><?php echo e($cat['template'] ?: '默认'); ?></td>
                        <td><?php echo e($cat['article_template'] ?: '默认'); ?></td>
                        <td class="u-center">
                            <?php $__catStatus = (int)($cat['status'] ?? 1) === 1 ? 1 : 0; ?>
                            <form method="post" action="<?php echo admin_url('Category', 'toggle'); ?>" style="display:inline;">
                                <input type="hidden" name="id" value="<?php echo (int)$cat['id']; ?>">
                                <input type="hidden" name="field" value="status">
                                <input type="hidden" name="value" value="<?php echo $__catStatus === 1 ? 0 : 1; ?>">
                                <button type="submit" class="btn-mini<?php echo $__catStatus === 1 ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $__catStatus === 1 ? '当前启用，点击停用（前台 404）' : '当前停用，点击启用'; ?>"><?php echo $__catStatus === 1 ? '启用' : '停用'; ?></button>
                            </form>
                        </td>
                        <td class="u-center">
                            <?php $__catVisible = (int)($cat['is_visible'] ?? 1) === 1 ? 1 : 0; ?>
                            <form method="post" action="<?php echo admin_url('Category', 'toggle'); ?>" style="display:inline;">
                                <input type="hidden" name="id" value="<?php echo (int)$cat['id']; ?>">
                                <input type="hidden" name="field" value="is_visible">
                                <input type="hidden" name="value" value="<?php echo $__catVisible === 1 ? 0 : 1; ?>">
                                <button type="submit" class="btn-mini<?php echo $__catVisible === 1 ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $__catVisible === 1 ? '当前显示，点击隐藏（不进导航，仍可直链访问）' : '当前隐藏，点击显示（加入导航）'; ?>"><?php echo $__catVisible === 1 ? '显示' : '隐藏'; ?></button>
                            </form>
                        </td>
                        <td class="u-center"><?php echo (int)(isset($contentCounts[$cat['id']]) ? $contentCounts[$cat['id']] : 0); ?></td>
                        <td class="td-actions">
                            <?php
 // 「内容管理」入口按栏目所绑模型分流：
 // article / 未指定 -> 文章管理（带栏目筛选）
 // topic / page -> 内置管理页（专题管理 / 单页管理）
 // link -> 友情链接管理（链接不挂在栏目下，按模型独立维护）
 // guestbook -> 留言管理
 // 其他模型 -> 通用内容管理页（带栏目作用域）
 // 入口型模型（page/topic/guestbook/link）只承载一个固定页面，不提供「添加子栏」。
                            $catModel = strtolower(trim((string)($cat['model'] ?? '')));
                            if ($catModel === '') {
                                $catModel = 'article';
                            }
                            $entryOnly = in_array($catModel, ['page', 'topic', 'guestbook', 'link'], true);
                            $contentLabel = '内容管理';
                            switch ($catModel) {
                                case 'article':
                                    $contentUrl = admin_url('Article', 'index', ['cid' => $cat['id']]);
                                    break;
                                case 'topic':
                                    $contentUrl = admin_url('Topic');
                                    break;
                                case 'page':
                                    $contentUrl = admin_url('Page');
                                    break;
                                case 'link':
                                    $contentUrl = admin_url('Link');
                                    $contentLabel = '管理链接';
                                    break;
                                case 'guestbook':
                                    $contentUrl = admin_url('Guestbook');
                                    $contentLabel = '管理留言';
                                    break;
                                default:
                                    $contentUrl = admin_url('ContentModel', 'content', ['name' => $catModel, 'category_id' => $cat['id']]);
                            }
                            ?>
                            <a href="<?php echo $contentUrl; ?>" class="btn-mini"><?php echo $contentLabel; ?></a>
                            <?php if (!$entryOnly): ?>
                            <a href="<?php echo admin_url('Category', 'create', ['parent_id' => $cat['id']]); ?>" class="btn-mini">添加子栏</a>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Category', 'edit', ['id' => $cat['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Category', 'delete', ['id' => $cat['id']]); ?>" 
                               class="btn-mini btn-danger-mini" 
                               onclick="return confirm('确定删除栏目「<?php echo e($cat['name']); ?>」吗？\n删除前请确保无子栏目和文章。');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function() {
    window.confirmBatch = function(msg) {
        var checked = document.querySelectorAll('.row-checkbox:checked');
        if (checked.length === 0) {
            alert('请先勾选要操作的栏目');
            return false;
        }
        return confirm('确定' + msg + '选中的 ' + checked.length + ' 条记录吗？');
    };
})();
</script>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { 
    background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; 
    font-size: 13px; color: var(--admin-text-secondary); font-weight: 500;
    border-bottom: 1px solid var(--admin-border);
}
.data-table tbody tr:hover { background: #f7f9fc; }

/* 栏目树节点、徽标、树形下拉样式已上移到公共层 admin.css（复用） */

.btn-mini, .btn-danger-mini {
    display: inline-block; padding: 3px 10px; font-size: 12px;
    border-radius: 3px; text-decoration: none; margin-right: 4px;
    border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface);
}
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
/* 状态一体按钮激活态：绿底白字（与文章列表一致） */
.btn-flag-on { color: var(--admin-surface); background: #16a34a; border-color: #16a34a; }
.btn-flag-on:hover { color: var(--admin-surface); background: #12813c; border-color: #12813c; }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }
.td-actions .btn-mini,
.td-actions .btn-danger-mini { display: inline-block; vertical-align: middle; margin-bottom: 2px; }
.batch-select-all {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    color: var(--admin-text);
    cursor: pointer;
    user-select: none;
}
.batch-select-all input[type="checkbox"] {
    width: 16px;
    height: 16px;
    cursor: pointer;
}
.batch-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.batch-hint {
    font-size: 12px;
    color: var(--admin-text-muted);
    margin-left: auto;
}
@media (max-width: 768px) {
    .batch-bar { flex-direction: column; align-items: flex-start; }
    .batch-hint { margin-left: 0; }
}
</style>
