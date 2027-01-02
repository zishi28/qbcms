<?php
/**
 * 专题列表视图
 *
 * 接收变量：
 * @var array $topics 专题列表
 * @var array $admin 管理员信息
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 专题信息已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 专题已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>专题管理</h2>
        <p class="page-desc">管理网站专题，可将文章关联到专题进行聚合展示。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Topic', 'settings'); ?>" class="btn btn-secondary">设置</a>
        <a href="<?php echo admin_url('Topic', 'create'); ?>" class="btn btn-primary">+ 添加专题</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>专题列表</h3>
    </div>
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="w-50">ID</th>
                    <th class="w-60">排序</th>
                    <th class="w-180">专题名称</th>
                    <th style="width: 35%;">描述</th>
                    <th class="w-100">封面图</th>
                    <th class="w-80">状态</th>
                    <th class="w-80">文章数</th>
                    <th class="w-100">专题文章</th>
                    <th class="w-140">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($topics)): ?>
                <?php echo admin_empty_row(9, '暂无专题，点击右上角"添加专题"创建第一个专题'); ?>
                <?php else: ?>
                    <?php foreach ($topics as $topic): ?>
                <tr>
                    <td class="u-center"><code style="font-size:13px;color:var(--admin-primary);background:#f0f4ff;padding:2px 6px;border-radius:var(--admin-radius);"><?php echo (int)$topic['id']; ?></code></td>
                    <td class="u-center"><?php echo (int)$topic['sort']; ?></td>
                    <td>
                        <a href="<?php echo topic_url($topic['id']); ?>" target="_blank" title="前台查看" class="cat-name" style="color: var(--admin-text);">
                            <?php echo e($topic['title']); ?>
                        </a>
                    </td>
                        <td><?php echo e(mb_strcut($topic['description'] ?? '', 0, 40)); ?></td>
                        <td>
                            <?php if (!empty($topic['image'])): ?>
                            <img src="<?php echo e($topic['image']); ?>" style="max-height: 40px; max-width: 80px; object-fit: cover; border-radius: 3px;">
                            <?php else: ?>
                            <span class="u-muted u-fs-12">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($topic['status'] == 1): ?>
                            <span class="badge badge-success">显示</span>
                            <?php else: ?>
                            <span class="badge badge-muted">隐藏</span>
                            <?php endif; ?>
                        </td>
                        <td class="u-center">
                            <?php echo (int)($articleCounts[$topic['id']] ?? 0); ?>
                        </td>
                        <td style="text-align: center; white-space: nowrap;">
                            <a href="<?php echo admin_url('Article', 'index', ['topic_id' => $topic['id']]); ?>"
                               class="btn-mini" title="查看文章管理中该专题下的文章">管理文章</a>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Topic', 'edit', ['id' => $topic['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Topic', 'delete', ['id' => $topic['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除专题「<?php echo e($topic['title']); ?>」吗？\n删除前请确保该专题下无文章。');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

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
.data-table .cat-name { font-weight: 500; }

.badge {
    display: inline-block; padding: 1px 8px; border-radius: 10px;
    font-size: 12px; font-weight: normal; line-height: 1.6;
}
.badge-success { background: var(--admin-success-bg); color: #52c41a; }

.btn-mini, .btn-danger-mini {
    display: inline-block; padding: 3px 10px; font-size: 12px;
    border-radius: 3px; text-decoration: none; margin-right: 4px;
    border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface);
}
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }
</style>
