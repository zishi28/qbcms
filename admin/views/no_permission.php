<?php
/**
 * 无权限提示视图
 *
 * 接收变量：
 * @var array $admin 管理员信息
 */
?>
<div class="page-header">
    <div class="page-header-left">
        <h2>权限不足</h2>
    </div>
</div>

<div class="panel">
    <div class="panel-body" style="text-align:center;padding:60px 20px;">
        <div style="font-size:48px;color:#ffccc7;margin-bottom:16px;">&#128274;</div>
        <h3 style="color:var(--admin-text);margin-bottom:8px;">您没有权限访问此功能</h3>
        <p style="color:var(--admin-text-muted);font-size:14px;margin-bottom:24px;">
            当前角色未分配该模块的访问权限，请联系超级管理员调整角色权限设置。
        </p>
        <a href="<?php echo admin_url('Dashboard'); ?>" class="btn" style="background:#1a73e8;text-decoration:none;">返回控制台</a>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }
</style>
