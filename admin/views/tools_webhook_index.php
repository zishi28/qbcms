<?php
/**
 * Webhook 订阅
 *
 * @var bool  $tables  表结构是否就绪
 * @var array $created 本次补建的表
 * @var bool  $enabled 内容事件通知总开关
 * @var array $hooks   订阅列表
 * @var array $events  支持的事件
 * @var int   $pending / $failed / $done 队列三个状态的行数
 * @var array $logs 投递日志（分页）
 * @var int   $page / $pageSize / $totalLogs
 * @var string $baseUrl
 * @var string $flash
 * @var array $admin
 */
$totalPages = $pageSize > 0 ? max(1, (int)ceil($totalLogs / $pageSize)) : 1;
$eventNames = $events;
$fmtTime = function ($ts) {
    $ts = (int)$ts;
    return $ts > 0 ? date('Y-m-d H:i:s', $ts) : '—';
};
$statusBadge = function ($code) {
    $code = (int)$code;
    if ($code === 0) {
        return ['连接失败', '#c0392b'];
    }
    if ($code >= 200 && $code < 300) {
        return ['成功 ' . $code, '#0f9d58'];
    }
    return ['失败 ' . $code, '#c0392b'];
};
?>

<div class="page-header">
    <h2><span class="icon">&#128225;</span> Webhook 订阅</h2>
</div>

<?php if ($flash !== ''): ?>
<div class="alert alert-info u-mb-20"><?php echo e($flash); ?></div>
<?php endif; ?>

<?php if (!$tables): ?>
<div class="alert alert-warning u-mb-20">
    订阅数据表尚未建立（<code>webhooks</code> / <code>webhook_queue</code> / <code>webhook_logs</code>）。刷新本页会自动补建；若仍失败，请检查数据库账号是否有建表权限。
</div>
<?php endif; ?>

<?php if (!$enabled): ?>
<div class="alert alert-warning u-mb-20">
    内容事件通知总开关处于关闭状态，站点不会向任何地址推送内容变更。开启入口：<a href="<?php echo e(admin_url('Settings', 'index', ['tab' => 'api'])); ?>">网站设置 → 会员与开放接口 → 内容事件通知（Webhook）</a>。
    关闭时仍可配置订阅与试发，只是不会自动出站。
</div>
<?php endif; ?>

<div class="stat-grid u-mb-20">
    <div class="stat-card">
        <div class="stat-label">订阅数</div>
        <div class="stat-value"><?php echo count($hooks); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">待发队列</div>
        <div class="stat-value"><?php echo (int)$pending; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">已成功投递</div>
        <div class="stat-value"><?php echo (int)$done; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">重试用尽（失败）</div>
        <div class="stat-value"><?php echo (int)$failed; ?></div>
    </div>
</div>

<div class="panel u-mb-20">
    <div class="panel-header"><h3>订阅地址</h3></div>
    <div class="panel-body">
        <?php if (empty($hooks)): ?>
            <p class="hint" style="margin:0 0 14px;">还没有订阅。填下面的表单即可新增第一个接收地址。</p>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>名称</th>
                        <th>地址</th>
                        <th style="width:190px;">事件</th>
                        <th class="w-80">状态</th>
                        <th class="w-150">最近投递</th>
                        <th class="w-70">失败数</th>
                        <th class="w-180 u-center">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($hooks as $h): ?>
                        <tr>
                            <td><?php echo e($h['name']); ?><br><span class="hint u-m0">密钥 <?php echo e($h['secret_mask']); ?></span></td>
                            <td style="word-break:break-all;font-size:12px;font-family:Consolas,monospace;"><?php echo e($h['url']); ?></td>
                            <td>
                                <?php foreach ($h['events_arr'] as $ev): ?>
                                    <span class="btn-mini" style="cursor:default;"><?php echo e($eventNames[$ev] ?? $ev); ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td><?php echo (int)$h['enabled'] === 1 ? '启用' : '停用'; ?></td>
                            <td>
                                <?php
                                $badge = $statusBadge((int)$h['last_status']);
                                ?>
                                <span style="color:<?php echo e($badge[1]); ?>;"><?php echo e($badge[0]); ?></span><br>
                                <span class="hint u-m0"><?php echo e($fmtTime($h['last_time'])); ?></span>
                            </td>
                            <td><?php echo (int)$h['fail_count']; ?></td>
                            <td style="text-align:center;white-space:nowrap;">
                                <a class="btn-mini" href="#hook-form" onclick="doubaoEditHook(<?php echo (int)$h['id']; ?>);return false;">编辑</a>
                                <form method="post" action="<?php echo e(admin_url('ToolsWebhook', 'test')); ?>" style="display:inline;"
                                      onsubmit="return confirm('向该地址发一条测试事件？会真实请求其接口。');">
                                    <input type="hidden" name="id" value="<?php echo (int)$h['id']; ?>">
                                    <button type="submit" class="btn-mini">试发</button>
                                </form>
                                <form method="post" action="<?php echo e(admin_url('ToolsWebhook', 'delete')); ?>" style="display:inline;"
                                      onsubmit="return confirm('删除该订阅？其待发队列会一并清除。');">
                                    <input type="hidden" name="id" value="<?php echo (int)$h['id']; ?>">
                                    <button type="submit" class="btn-mini">删除</button>
                                </form>
                            </td>
                        </tr>
                        <tr id="hook-data-<?php echo (int)$h['id']; ?>" style="display:none;">
                            <td colspan="7">
                                <span data-name="<?php echo e($h['name']); ?>"
                                      data-url="<?php echo e($h['url']); ?>"
                                      data-events="<?php echo e(implode(',', $h['events_arr'])); ?>"
                                      data-enabled="<?php echo (int)$h['enabled']; ?>"
                                      data-timeout="<?php echo (int)$h['timeout']; ?>"
                                      data-retry="<?php echo (int)$h['retry_max']; ?>"></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<div class="panel u-mb-20" id="hook-form">
    <div class="panel-header"><h3>新增 / 编辑订阅</h3></div>
    <div class="panel-body">
        <form method="post" action="<?php echo e(admin_url('ToolsWebhook', 'index')); ?>" id="hook-edit-form">
            <input type="hidden" name="id" id="hook-id" value="0">
            <div class="form-group" style="display:flex;gap:14px;flex-wrap:wrap;">
                <div style="min-width:220px;">
                    <label>名称（给自己看）</label>
                    <input type="text" name="name" id="hook-name" maxlength="60" style="padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);min-width:200px;" placeholder="例如：前端站点构建钩子">
                </div>
                <div style="flex:1;min-width:320px;">
                    <label>接收地址（POST）</label>
                    <input type="text" name="url" id="hook-url" style="width:100%;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-family:Consolas,monospace;font-size:13px;" placeholder="https://example.com/qbcms/webhook">
                    <div class="hint">必须是 http(s) 完整地址；站点会带签名头发送 JSON，接收方据此校验来源。</div>
                </div>
            </div>
            <div class="form-group">
                <label>签名密钥</label>
                <input type="text" name="secret" style="width:100%;max-width:520px;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-family:Consolas,monospace;font-size:13px;" placeholder="留空 = 保留原密钥；新建留空会自动生成">
                <div class="hint">签名头：<code>X-QBCMS-Signature: sha256=hex(hmac_sha256(原始请求体, 密钥))</code>。密钥完整值只在首次生成时显示一次。</div>
            </div>
            <div class="form-group is-checkbox">
                <label>推送事件</label>
                <div class="checkbox-group" style="font-size:13px;line-height:2;">
                    <?php foreach ($events as $ev => $label): ?>
                        <label style="margin-right:18px;">
                            <input type="checkbox" class="hook-event" name="events[]" value="<?php echo e($ev); ?>">
                            <?php echo e($label); ?> <span class="hint u-m0"><?php echo e($ev); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="form-group is-checkbox">
                <label>订阅状态</label>
                <div class="checkbox-group" style="font-size:13px;line-height:2;">
                    <label><input type="checkbox" name="enabled" id="hook-enabled" value="1" checked> 启用该订阅（停用后只保留配置，不再自动发送）</label>
                </div>
            </div>
            <div class="form-group">
                <div style="display:flex;gap:20px;flex-wrap:wrap;">
                    <div class="w-150">
                        <label>超时（秒）</label>
                        <input type="number" name="timeout" id="hook-timeout" min="1" max="30" value="5" style="width:100%;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);box-sizing:border-box;">
                    </div>
                    <div class="w-150">
                        <label>最大重试次数</label>
                        <input type="number" name="retry_max" id="hook-retry" min="0" max="10" value="3" style="width:100%;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);box-sizing:border-box;">
                    </div>
                </div>
                <div class="hint">单次请求超时 1–30 秒；发送失败后从 1 分钟起按指数退避重试，最长间隔 1 小时。</div>
            </div>
            <div class="form-actions" style="justify-content:center;display:flex;gap:10px;">
                <button type="submit" class="btn btn-primary">保存订阅</button>
                <button type="button" class="btn" onclick="doubaoResetHookForm();">清空 / 新建</button>
            </div>
        </form>
    </div>
</div>

<div class="panel u-mb-20">
    <div class="panel-header"><h3>共享主机下的投递方式</h3></div>
    <div class="panel-body">
        <p class="hint" style="margin:0 0 10px;">
            不需要 cron、也没有常驻进程：内容变更先写入待发队列，随后在任一次页面请求结束时顺手投递，
            单次最多 4 条、总耗时不超过 2 秒；没发完的下次请求继续发。想立刻清空队列可点下面的按钮。
        </p>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <form method="post" action="<?php echo e(admin_url('ToolsWebhook', 'flush')); ?>" style="display:inline;">
                <button type="submit" class="btn">立即处理队列</button>
            </form>
            <span class="hint u-m0">当前待发 <?php echo (int)$pending; ?> 条。</span>
            <form method="post" action="<?php echo e(admin_url('ToolsWebhook', 'rotatePreview')); ?>" style="display:inline;margin-left:auto;"
                  onsubmit="return confirm('重置预览令牌私钥？此前签发的所有未发布内容预览链接会立即失效。');">
                <button type="submit" class="btn">重置预览令牌私钥</button>
            </form>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>投递日志（共 <?php echo (int)$totalLogs; ?> 条）</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($logs)): ?>
            <div class="empty-hint" style="text-align:center;padding:32px 0;color:#888;">
                <p class="u-m0">还没有投递记录</p>
                <p class="hint" style="margin:8px 0 0;">配置订阅后，内容发布/更新/下线/删除时会自动写入；也可用「试发」先验证一次。</p>
            </div>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th class="w-150">时间</th>
                        <th class="w-150">订阅</th>
                        <th class="w-130">事件</th>
                        <th style="width:56px;">尝试</th>
                        <th class="w-100">结果</th>
                        <th class="w-70">耗时</th>
                        <th>响应片段</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $lg): ?>
                        <?php $badge = $statusBadge((int)$lg['status_code']); ?>
                        <tr>
                            <td><?php echo e($fmtTime($lg['create_time'])); ?></td>
                            <td><?php echo e($lg['hook_name'] ?? ('#' . (int)$lg['webhook_id'])); ?></td>
                            <td><?php echo e($eventNames[$lg['event']] ?? $lg['event']); ?></td>
                            <td><?php echo (int)$lg['attempt']; ?></td>
                            <td style="color:<?php echo e($badge[1]); ?>;"><?php echo e($badge[0]); ?></td>
                            <td><?php echo (int)$lg['cost_ms']; ?> ms</td>
                            <td style="font-size:12px;color:var(--admin-text-secondary);word-break:break-all;">
                                <?php echo e(mb_substr((string)$lg['response'], 0, 160)); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($totalPages > 1): ?>
                <div style="display:flex;gap:6px;justify-content:center;margin-top:14px;">
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <?php if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2): ?>
                            <a class="btn-mini" style="text-decoration:none;<?php echo $i === $page ? 'border-color:var(--admin-primary);color:var(--admin-primary);' : ''; ?>"
                               href="<?php echo e(admin_url('ToolsWebhook', 'index', ['page' => $i])); ?>"><?php echo $i; ?></a>
                        <?php elseif (abs($i - $page) === 3): ?>
                            <span class="hint u-m0">…</span>
                        <?php endif; ?>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
function doubaoEditHook(id) {
    var box = document.getElementById('hook-data-' + id);
    if (!box) { return; }
    var data = box.querySelector('span');
    document.getElementById('hook-id').value = id;
    document.getElementById('hook-name').value = data.getAttribute('data-name');
    document.getElementById('hook-url').value = data.getAttribute('data-url');
    document.getElementById('hook-timeout').value = data.getAttribute('data-timeout');
    document.getElementById('hook-retry').value = data.getAttribute('data-retry');
    document.getElementById('hook-enabled').checked = data.getAttribute('data-enabled') === '1';
    var picked = (data.getAttribute('data-events') || '').split(',');
    document.querySelectorAll('.hook-event').forEach(function (el) {
        el.checked = picked.indexOf(el.value) !== -1;
    });
    document.getElementById('hook-form').scrollIntoView({ behavior: 'smooth' });
}
function doubaoResetHookForm() {
    document.getElementById('hook-id').value = 0;
    document.getElementById('hook-name').value = '';
    document.getElementById('hook-url').value = '';
    document.getElementById('hook-timeout').value = 5;
    document.getElementById('hook-retry').value = 3;
    document.getElementById('hook-enabled').checked = true;
    document.querySelectorAll('.hook-event').forEach(function (el) { el.checked = false; });
}
</script>
