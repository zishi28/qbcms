<?php
/**
 * 友情链接分组列表视图
 *
 * @var array $groups
 * @var array $admin
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 保存成功！</strong></div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>友情链接分组</h2>
        <p class="page-desc">管理友情链接的分组，用于前台按组展示。前台调用：<code>{qbcms:linklist gid="分组ID" num="10"}</code>，<code>gid="0"</code> 调用全部。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('LinkGroup', 'create'); ?>" class="btn btn-primary">+ 添加分组</a>
        <a href="<?php echo admin_url('Link'); ?>" class="btn btn-secondary">返回链接列表</a>
    </div>
</div>

<div class="panel">
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="w-70">ID</th>
                    <th class="w-60">排序</th>
                    <th>分组名称</th>
                    <th class="w-100">状态</th>
                    <th class="w-140">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($groups)): ?>
                <?php echo admin_empty_row(5, '暂无分组，点击右上角"添加分组"创建'); ?>
                <?php else: ?>
                    <?php foreach ($groups as $g): ?>
                    <tr>
                        <td style="text-align: center; font-weight: 600; color: #2d5be3;"><?php echo (int)$g['id']; ?></td>
                        <td class="u-center"><?php echo (int)$g['sort_order']; ?></td>
                        <td><?php echo e($g['name']); ?></td>
                        <td class="u-center">
                            <?php echo ($g['status'] ?? 1) == 1 ? '<span class="badge badge-success">启用</span>' : '<span class="badge badge-muted">禁用</span>'; ?>
                        </td>
                        <td>
                            <a href="<?php echo admin_url('LinkGroup', 'edit', ['id' => $g['id']]); ?>" class="btn btn-sm">编辑</a>
                            <a href="<?php echo admin_url('LinkGroup', 'delete', ['id' => $g['id']]); ?>" class="btn btn-sm btn-danger" onclick="return confirm('确定删除该分组吗？该分组下链接将移入未分组。')">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
