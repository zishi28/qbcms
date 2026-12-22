<?php
/**
 * 管理角色列表视图
 *
 * 接收变量：
 * @var array  $roles    角色列表
 * @var string $error    错误信息
 * @var int    $success  成功标记 (1=编辑成功, 2=创建成功, 3=删除成功)
 * @var array  $admin    管理员信息
 */
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>✓</strong> 角色已更新。</div>
<?php elseif ($success === 2): ?>
<div class="alert alert-success"><strong>✓</strong> 角色已创建。</div>
<?php elseif ($success === 3): ?>
<div class="alert alert-success"><strong>✓</strong> 角色已删除。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>管理角色</h2>
        <p class="page-desc">创建管理组并分配权限，控制各管理员可访问的后台功能</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('AdminRole', 'form'); ?>" class="btn" style="background:#1a73e8;text-decoration:none;">+ 新建角色</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>角色列表</h3>
    </div>
    <div class="panel-body" style="padding:0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:60px;">ID</th>
                    <th>角色名称</th>
                    <th>描述</th>
                    <th style="width:100px;">管理员数</th>
                    <th style="width:280px;">权限范围</th>
                    <th style="width:120px;">状态</th>
                    <th style="width:160px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($roles)): ?>
                <tr>
                    <td colspan="7" style="text-align:center;padding:40px;color:var(--admin-text-muted);">暂无角色</td>
                </tr>
                <?php else: ?>
                    <?php foreach ($roles as $row): ?>
                    <tr>
                        <td style="text-align:center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <?php echo e($row['name']); ?>
                            <?php if ($row['id'] == 1): ?>
                            <span class="badge badge-super">超级</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo e($row['description'] ?: '-'); ?></td>
                        <td style="text-align:center;"><?php echo (int)$row['admin_count']; ?></td>
                        <td>
                            <?php if (in_array('*', $row['perm_list'])): ?>
                            <span class="badge badge-success">全部权限</span>
                            <?php else: ?>
                            <span style="font-size:12px;color:var(--admin-text-secondary);"><?php echo count($row['perm_list']); ?> 项权限</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">启用</span>
                            <?php else: ?>
                            <span class="badge badge-muted">禁用</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('AdminRole', 'form', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <?php if ($row['id'] != 1): ?>
                            <a href="<?php echo admin_url('AdminRole', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除角色「<?php echo e($row['name']); ?>」吗？该角色下不能有管理员。');">删除</a>
                            <?php endif; ?>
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

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header h3 { font-size: 15px; color: var(--admin-text); margin: 0; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }
.badge-super { background: #fff7e6; color: #fa8c16; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }
</style>
