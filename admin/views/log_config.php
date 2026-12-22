<?php
/**
 * 日志配置视图
 *
 * 接收变量：
 * @var array  $configMap      模块配置 [module => {module, enabled, record_data, ...}]
 * @var array  $moduleLabels   模块中文名映射
 * @var int    $retentionDays  日志保留天数（0=永久）
 * @var bool   $saved          是否保存成功
 * @var string $errorMsg       错误消息
 * @var array  $admin          管理员信息
 */
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 保存成功！</strong> 日志配置规则已更新。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>保存失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>日志配置</h2>
        <p class="page-desc">配置各功能模块的操作日志记录规则</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Log'); ?>" class="btn" style="background:var(--admin-text-muted);">返回日志列表</a>
    </div>
</div>

<form method="post" action="<?php echo admin_url('Log', 'config'); ?>">

    <!-- ===== 模块记录开关 ===== -->
    <div class="panel">
        <div class="panel-header">
            <h3>模块记录开关</h3>
            <p class="panel-header-desc">勾选"启用"将记录该模块的操作日志；勾选"记录数据"将额外保存操作对象的完整数据快照（占用更多存储空间）</p>
        </div>
        <div class="panel-body" style="padding: 0;">
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 60px;">启用</th>
                        <th style="width: 140px;">功能模块</th>
                        <th style="width: 100px;">记录数据</th>
                        <th>说明</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($moduleLabels as $module => $label):
                        $cfg = $configMap[$module] ?? null;
                        $enabled = $cfg ? (int)$cfg['enabled'] : 1;
                        $recordData = $cfg ? (int)$cfg['record_data'] : 0;
                    ?>
                    <tr>
                        <td style="text-align:center;">
                            <label class="switch">
                                <input type="checkbox" name="modules[<?php echo e($module); ?>][enabled]" value="1"
                                       <?php echo $enabled ? 'checked' : ''; ?>>
                                <span class="switch-slider"></span>
                            </label>
                        </td>
                        <td style="font-weight:500;">
                            <span class="badge badge-module-<?php echo e($module); ?>"><?php echo e($label); ?></span>
                            <code style="font-size:11px;color:#aaa;margin-left:6px;"><?php echo e($module); ?></code>
                        </td>
                        <td style="text-align:center;">
                            <label class="switch">
                                <input type="checkbox" name="modules[<?php echo e($module); ?>][record_data]" value="1"
                                       <?php echo $recordData ? 'checked' : ''; ?>>
                                <span class="switch-slider"></span>
                            </label>
                        </td>
                        <td style="font-size:13px;color:#888;">
                            <?php echo e($label); ?>模块的新增、编辑、删除等操作
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ===== 日志保留策略 ===== -->
    <div class="panel">
        <div class="panel-header">
            <h3>日志保留策略</h3>
        </div>
        <div class="panel-body">
            <div class="form-group">
                <label>日志保留天数</label>
                <input type="number" name="log_retention_days" value="<?php echo (int)$retentionDays; ?>"
                       min="0" max="3650" style="padding:8px 12px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius);font-size:14px;width:120px;">
                <span style="font-size:13px;color:var(--admin-text-muted);margin-left:8px;">天（0 = 永久保留，超过设定天数的日志将自动清理）</span>
            </div>
            <p style="font-size:12px;color:#aaa;margin-top:8px;">
                自动清理在每次后台访问时触发，仅删除超过保留天数的旧日志。
            </p>
        </div>
    </div>

    <div class="form-actions">
        <button type="submit" class="btn" style="background:#1a73e8;">保存配置</button>
        <a href="<?php echo admin_url('Log', 'config'); ?>" class="btn" style="background:var(--admin-text-muted);">重置</a>
    </div>
</form>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }
.page-header-right { display: flex; gap: 8px; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header h3 { font-size: 15px; color: var(--admin-text); margin: 0 0 4px 0; }
.panel-header-desc { font-size: 12px; color: var(--admin-text-muted); margin: 0; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-module-category  { background: var(--admin-info-bg); color: #1890ff; }
.badge-module-article   { background: #f6ffed; color: #52c41a; }
.badge-module-comment   { background: #fff7e6; color: #fa8c16; }
.badge-module-guestbook { background: #fff0f6; color: #eb2f96; }
.badge-module-topic     { background: #f9f0ff; color: #722ed1; }
.badge-module-member    { background: #e6fffb; color: #13c2c2; }
.badge-module-setting   { background: var(--admin-surface-alt); color: #595959; }
.badge-module-admin     { background: #fff1f0; color: #cf1322; }
.badge-module-role      { background: #fcffe6; color: #a0d911; }
.badge-module-recycle   { background: #fffbe6; color: #d4b106; }
.badge-module-login     { background: #e6f4ff; color: #0958d9; }

.form-group { margin-bottom: 16px; }
.form-group > label { display: block; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; margin-bottom: 8px; }

.form-actions { display: flex; gap: 12px; margin-top: 20px; }
.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }

/* Switch toggle */
.switch { position: relative; display: inline-block; width: 36px; height: 20px; cursor: pointer; }
.switch input { opacity: 0; width: 0; height: 0; }
.switch-slider { position: absolute; top: 0; left: 0; right: 0; bottom: 0; background: #ccc; border-radius: 20px; transition: 0.3s; }
.switch-slider::before { content: ''; position: absolute; height: 16px; width: 16px; left: 2px; bottom: 2px; background: var(--admin-surface); border-radius: 50%; transition: 0.3s; }
.switch input:checked + .switch-slider { background: #1a73e8; }
.switch input:checked + .switch-slider::before { transform: translateX(16px); }
</style>
