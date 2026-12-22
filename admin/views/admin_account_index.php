<?php
/**
 * 管理员账号列表视图
 *
 * 接收变量：
 * @var array  $list             管理员列表
 * @var string $error            错误信息
 * @var int    $success          成功标记 (1=编辑, 2=创建, 3=删除)
 * @var array  $admin            当前管理员
 * @var int    $current_admin_id 当前管理员 ID
 */
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>✓</strong> 管理员已更新。</div>
<?php elseif ($success === 2): ?>
<div class="alert alert-success"><strong>✓</strong> 管理员已创建。</div>
<?php elseif ($success === 3): ?>
<div class="alert alert-success"><strong>✓</strong> 管理员已删除。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>管理员账号</h2>
        <p class="page-desc">管理后台管理员账号，分配角色与权限</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('AdminAccount', 'form'); ?>" class="btn" style="background:#1a73e8;text-decoration:none;">+ 添加管理员</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>管理员列表</h3>
    </div>
    <div class="panel-body" style="padding:0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:60px;">ID</th>
                    <th>用户名</th>
                    <th style="width:150px;">昵称</th>
                    <th>角色</th>
                    <th style="width:160px;">最后登录</th>
                    <th style="width:130px;">登录IP</th>
                    <th style="width:140px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="7" style="text-align:center;padding:40px;color:var(--admin-text-muted);">暂无管理员</td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align:center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <a href="<?php echo admin_url('AdminAccount', 'form', ['id' => $row['id']]); ?>" title="编辑该管理员" style="color:var(--admin-primary);text-decoration:none;"><?php echo e($row['username']); ?></a>
                            <?php if ((int)$row['id'] === $current_admin_id): ?>
                            <span class="badge badge-self">当前</span>
                            <?php endif; ?>
                            <?php if ((int)$row['id'] === 1): ?>
                            <span class="badge badge-super">超级</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:13px;color:var(--admin-text-secondary);">
                            <?php $nicknameText = trim((string)($row['nickname'] ?? '')); ?>
                            <?php echo $nicknameText !== '' ? e($nicknameText) : '<span style="color:#ccc;">-</span>'; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['role_name'])): ?>
                            <?php echo e($row['role_name']); ?>
                            <?php else: ?>
                            <span style="color:#ccc;">未分配</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:13px;color:var(--admin-text-secondary);">
                            <?php if (!empty($row['login_time']) && $row['login_time'] > 0): ?>
                            <?php echo date('Y-m-d H:i', (int)$row['login_time']); ?>
                            <?php else: ?>
                            <span style="color:#ccc;">-</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:13px;color:var(--admin-text-secondary);">
                            <?php echo e($row['login_ip'] ?: '-'); ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('AdminAccount', 'form', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <?php if ((int)$row['id'] !== 1 && (int)$row['id'] !== $current_admin_id): ?>
                            <a href="<?php echo admin_url('AdminAccount', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除管理员「<?php echo e($row['username']); ?>」吗？');">删除</a>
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
.badge-self { background: var(--admin-info-bg); color: #1890ff; }
.badge-super { background: #fff7e6; color: #fa8c16; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }
</style>
