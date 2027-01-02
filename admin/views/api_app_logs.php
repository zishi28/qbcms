<?php
/**
 * 接口调用审计日志视图
 *
 * @var array $rows 当前页日志
 * @var array $apps 应用列表（筛选下拉）
 * @var string $appKey 当前筛选的 app_key
 * @var int $page 当前页
 * @var int $total 总条数
 * @var int $pages 总页数
 * @var array $admin 当前管理员
 */
?>
<div class="page-header">
    <div class="page-header-left">
        <h2>接口调用日志</h2>
        <p class="page-desc">按应用查询最近的 API 调用审计记录（保留 90 天）</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('ApiApp'); ?>" class="btn" style="background:var(--admin-text-muted);text-decoration:none;">返回应用列表</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>筛选</h3></div>
    <div class="panel-body">
        <form method="get" action="<?php echo admin_url('ApiApp', 'logs'); ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <select name="app_key" style="padding:8px 10px;border:1px solid var(--admin-border-light);border-radius:4px;font-size:14px;">
                <option value="">全部应用</option>
                <?php foreach ($apps as $app): ?>
                <option value="<?php echo e($app['app_key']); ?>" <?php echo $appKey === (string)$app['app_key'] ? 'selected' : ''; ?>>
                    <?php echo e($app['name']); ?>（<?php echo e($app['app_key']); ?>）
                </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn" style="background:#1a73e8;">查询</button>
            <span class="hint">共 <?php echo (int)$total; ?> 条</span>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="w-150">时间</th>
                    <th class="w-160">App Key</th>
                    <th class="w-90">动作</th>
                    <th class="w-100">Scope</th>
                    <th class="w-70">状态码</th>
                    <th class="w-80">耗时</th>
                    <th class="w-130">IP</th>
                    <th>Request ID</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                <?php echo admin_empty_row(8, '暂无调用记录'); ?>
                <?php else: ?>
                    <?php foreach ($rows as $row): ?>
                    <tr>
                        <td class="u-fs-12"><?php echo date('Y-m-d H:i:s', (int)$row['created_at']); ?></td>
                        <td class="u-fs-12"><code><?php echo e($row['app_key']); ?></code></td>
                        <td><code><?php echo e($row['action']); ?></code></td>
                        <td class="u-fs-12"><?php echo e($row['scope']); ?></td>
                        <td>
                            <span class="badge <?php echo (int)$row['http_code'] === 200 ? 'badge-on' : 'badge-off'; ?>"><?php echo (int)$row['http_code']; ?></span>
                        </td>
                        <td class="u-fs-12"><?php echo (int)$row['latency_ms']; ?> ms</td>
                        <td class="u-fs-12"><?php echo e($row['ip']); ?></td>
                        <td style="font-size:11px;color:var(--admin-text-muted);word-break:break-all;"><?php echo e($row['request_id']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($pages > 1): ?>
<div style="display:flex;gap:8px;align-items:center;">
    <?php for ($p = 1; $p <= $pages; $p++): ?>
    <a href="<?php echo admin_url('ApiApp', 'logs', ['app_key' => $appKey, 'page' => $p]); ?>"
       class="btn-mini" style="<?php echo $p === $page ? 'border-color:var(--admin-primary);color:var(--admin-primary);' : ''; ?>"><?php echo $p; ?></a>
    <?php endfor; ?>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }
.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header h3 { font-size: 15px; color: var(--admin-text); margin: 0; }
.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table td { padding: 10px 12px; font-size: 14px; color: var(--admin-text); border-bottom: 1px solid var(--admin-surface-alt); vertical-align: middle; }
.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; }
.badge-on { background: #e6fffb; color: #08979c; }
.badge-off { background: var(--admin-surface-alt); color: var(--admin-text-muted); }
.btn, .btn-mini { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }
.btn-mini { padding: 3px 10px; font-size: 12px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.hint { font-size: 13px; color: var(--admin-text-muted); }
code { background: #f5f6f8; padding: 1px 5px; border-radius: 3px; font-size: 12px; color: #c7254e; }
</style>
