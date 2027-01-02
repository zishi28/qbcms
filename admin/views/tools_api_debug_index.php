<?php
/**
 * @var array $apps 接口应用列表
 * @var array $endpoints 端点预设
 * @var array|null $result 调试结果
 * @var bool $publicApi 公开读开关
 * @var string $baseUrl 站点基础地址
 * @var array $admin
 */
$r = $result;
$statusColor = function ($code) {
    if ($code >= 200 && $code < 300) {
        return '#0f9d58';
    }
    if ($code >= 300 && $code < 400) {
        return '#b26a00';
    }
    if ($code >= 400) {
        return '#c0392b';
    }
    return '#666';
};
?>

<div class="page-header">
    <h2><span class="icon">&#128268;</span> API 调试台</h2>
</div>

<?php if (!$publicApi): ?>
<div class="alert alert-warning u-mb-20">
    站点设置里「API 公开读」处于关闭状态，所有 /api/v1/public/* 会直接返回 503。需要调试公开读接口时，请先到「会员与开放接口」开启。
</div>
<?php endif; ?>

<div class="panel u-mb-20">
    <div class="panel-header">
        <h3>发起调试</h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo e(admin_url('ToolsApiDebug', 'index')); ?>">
            <div class="form-group">
                <label>端点预设</label>
                <select id="api-endpoint" style="min-width:420px;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);">
                    <option value="">自定义（手动填下面的路径）</option>
                    <?php foreach ($endpoints as $ep): ?>
                        <option value="<?php echo e($ep[2]); ?>" data-method="<?php echo e($ep[1]); ?>">
                            [<?php echo e($ep[0]); ?>] <?php echo e($ep[1]); ?> <?php echo e($ep[2]); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">选中后会自动填入请求方法与路径，{xxx} 占位需自己替换成真实值。</div>
            </div>

            <div class="form-group" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-start;">
                <div>
                    <label>请求方法</label>
                    <select name="method" id="api-method" style="min-width:120px;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);">
                        <?php foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $m): ?>
                            <option value="<?php echo e($m); ?>" <?php echo ($r['method'] ?? 'GET') === $m ? 'selected' : ''; ?>><?php echo e($m); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="flex:1;min-width:320px;">
                    <label>接口路径</label>
                    <input type="text" name="path" id="api-path" value="<?php echo e($r['path'] ?? '/api/v1/public/ping'); ?>" style="width:100%;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-family:Consolas,monospace;font-size:13px;">
                    <div class="hint">可只填 /public/ping，会自动补全 /api/v1 前缀。</div>
                </div>
            </div>

            <div class="form-group">
                <label>查询参数（不带问号）</label>
                <input type="text" name="query" value="<?php echo e($r['query'] ?? ''); ?>" placeholder="page=1&amp;page_size=10" style="width:100%;max-width:640px;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-family:Consolas,monospace;font-size:13px;">
            </div>

            <div class="form-group">
                <label>请求体（JSON 原文，GET 留空）</label>
                <textarea name="body" rows="5" style="width:100%;max-width:640px;padding:8px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-family:Consolas,monospace;font-size:13px;line-height:1.6;" placeholder="{&quot;username&quot;:&quot;demo&quot;,&quot;password&quot;:&quot;******&quot;}"><?php echo e($r['body'] ?? ''); ?></textarea>
                <div class="hint">非空时自动计算 X-Body-Sha256 并作为签名的一部分。</div>
            </div>

            <div class="form-group" style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-start;">
                <div>
                    <label>接口应用</label>
                    <select name="app_id" style="min-width:240px;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);">
                        <option value="0">不使用应用凭证</option>
                        <?php foreach ($apps as $app): ?>
                            <option value="<?php echo (int)$app['id']; ?>">
                                <?php echo e($app['name']); ?><?php echo $app['status'] === 1 ? '' : '（已停用）'; ?> — <?php echo e($app['app_key']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">共 <?php echo count($apps); ?> 个应用；密钥在服务端解密使用，页面只显示前 6 位。</div>
                </div>
                <div>
                    <label>会员令牌（可选）</label>
                    <input type="text" name="token" value="<?php echo e(isset($r['headers']['Authorization']) ? substr($r['headers']['Authorization'], 7) : ''); ?>" placeholder="Bearer 后的 64 位令牌" style="min-width:280px;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-family:Consolas,monospace;font-size:12px;">
                </div>
                <div>
                    <label>幂等键（可选）</label>
                    <input type="text" name="idempotency" placeholder="写入类接口用" style="min-width:180px;padding:6px 10px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-family:Consolas,monospace;font-size:12px;">
                </div>
            </div>

            <div class="form-group is-checkbox">
                <label>凭证与签名</label>
                <div class="checkbox-group" style="font-size:13px;line-height:1.9;">
                    <label style="margin-right:20px;"><input type="checkbox" name="with_key" value="1" <?php echo !empty($r['withKey']) ? 'checked' : ''; ?>> 带上 X-App-Key（仅识别应用、走高配额）</label>
                    <label><input type="checkbox" name="with_sign" value="1" <?php echo !empty($r['withSign']) ? 'checked' : ''; ?>> 生成 X-Sign 全套签名（写入类接口必需）</label>
                </div>
            </div>

            <div class="form-group is-checkbox">
                <label>执行方式</label>
                <div class="checkbox-group u-fs-13">
                    <label><input type="checkbox" name="send" value="1" <?php echo !empty($r['sent']) ? 'checked' : ''; ?>> 由服务器实发这一次请求（不勾选则只算签名材料）</label>
                </div>
            </div>

            <div class="form-group">
                <button type="submit" class="btn btn-primary">执行调试</button>
                <span class="hint" style="margin-left:10px;">站点地址 <?php echo e($baseUrl); ?>，实发请求与外部调用走同一条链路。</span>
            </div>
        </form>
    </div>
</div>

<?php if ($r !== null): ?>
<div class="panel u-mb-20">
    <div class="panel-header">
        <h3>请求概览</h3>
    </div>
    <div class="panel-body">
        <table class="data-table">
            <tbody>
                <tr>
                    <th class="w-160">完整地址</th>
                    <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;"><?php echo e($r['method'] . ' ' . $r['url']); ?></td>
                </tr>
                <tr>
                    <th>应用</th>
                    <td><?php echo $r['appName'] !== '' ? e($r['appName']) : '<span class="u-muted">未使用应用凭证</span>'; ?></td>
                </tr>
                <tr>
                    <th>执行方式</th>
                    <td><?php echo $r['sent'] ? '已由服务器实发请求' : '仅生成本地签名材料（未发送）'; ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="panel u-mb-20">
    <div class="panel-header">
        <h3>签名材料</h3>
    </div>
    <div class="panel-body">
        <?php if (!$r['withSign']): ?>
            <p class="hint" style="margin:0 0 12px;">未生成签名。公开读接口免签名；写入类接口需要勾选「生成 X-Sign 全套签名」并选择应用。</p>
        <?php endif; ?>
        <table class="data-table">
            <tbody>
                <tr>
                    <th class="w-180">canonicalQuery</th>
                    <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;"><?php echo $r['canonical'] === '' ? '<span class="u-muted">（空）</span>' : e($r['canonical']); ?></td>
                </tr>
                <tr>
                    <th>bodySha256</th>
                    <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;"><?php echo $r['bodyHash'] === '' ? '<span class="u-muted">（空 body 时传空串）</span>' : e($r['bodyHash']); ?></td>
                </tr>
                <tr>
                    <th>X-Timestamp</th>
                    <td style="font-family:Consolas,monospace;font-size:12px;"><?php echo e($r['timestamp']); ?>（有效期 ±5 分钟）</td>
                </tr>
                <tr>
                    <th>X-Nonce</th>
                    <td style="font-family:Consolas,monospace;font-size:12px;"><?php echo e($r['nonce']); ?></td>
                </tr>
                <tr>
                    <th>待签字符串</th>
                    <td>
                        <pre style="margin:0;padding:10px;background:var(--admin-bg-soft,#f7f8fa);border-radius:6px;font-size:12px;line-height:1.7;overflow:auto;white-space:pre-wrap;word-break:break-all;"><?php echo e($r['stringToSign'] === '' ? '（未生成）' : $r['stringToSign']); ?></pre>
                        <div class="hint">顺序：app_key / timestamp / METHOD / path / canonicalQuery / bodySha256 / nonce，用换行连接。</div>
                    </td>
                </tr>
                <tr>
                    <th>X-Sign</th>
                    <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;"><?php echo $r['signature'] === '' ? '<span class="u-muted">（未生成）</span>' : e($r['signature']); ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="panel u-mb-20">
    <div class="panel-header">
        <h3>请求头</h3>
    </div>
    <div class="panel-body">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:220px;">名称</th>
                    <th>值</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($r['headers'] as $hk => $hv): ?>
                    <tr>
                        <td style="font-family:Consolas,monospace;font-size:12px;"><?php echo e($hk); ?></td>
                        <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;"><?php echo e($hv); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel u-mb-20">
    <div class="panel-header">
        <h3>响应</h3>
    </div>
    <div class="panel-body">
        <?php if ($r['response'] === null): ?>
            <p class="hint u-m0">本次未实发请求。勾选「由服务器实发」后可在这里看到状态码、响应头与正文。</p>
        <?php else: ?>
            <?php $resp = $r['response']; ?>
            <?php if ($resp['error'] !== ''): ?>
                <div class="alert alert-error u-mb-16"><?php echo e($resp['error']); ?></div>
            <?php else: ?>
                <p style="margin:0 0 12px;font-size:14px;">
                    状态码
                    <strong style="color:<?php echo $statusColor($resp['status']); ?>;font-size:18px;margin:0 6px;"><?php echo (int)$resp['status']; ?></strong>
                    响应体 <?php echo (int)$resp['length']; ?> 字节
                </p>
                <?php if (!empty($resp['headers'])): ?>
                    <div class="u-mb-16">
                        <div class="hint" style="margin-bottom:6px;">响应头</div>
                        <pre style="margin:0;padding:10px;background:var(--admin-bg-soft,#f7f8fa);border-radius:6px;font-size:12px;line-height:1.7;overflow:auto;white-space:pre-wrap;word-break:break-all;"><?php echo e(implode("\n", $resp['headers'])); ?></pre>
                    </div>
                <?php endif; ?>
                <div class="hint" style="margin-bottom:6px;">响应正文<?php echo $resp['length'] > 6000 ? '（仅显示前 6000 字节）' : ''; ?></div>
                <pre style="margin:0;padding:10px;background:var(--admin-bg-soft,#f7f8fa);border-radius:6px;font-size:12px;line-height:1.7;overflow:auto;max-height:460px;white-space:pre-wrap;word-break:break-all;"><?php echo e(substr($resp['body'], 0, 6000)); ?></pre>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>等价 curl 命令</h3>
    </div>
    <div class="panel-body">
        <p class="hint" style="margin:0 0 8px;">服务器不方便实发时，可复制到本机终端执行。含 Authorization 与 X-Sign，注意不要把这段发给别人。</p>
        <pre style="margin:0;padding:10px;background:var(--admin-bg-soft,#f7f8fa);border-radius:6px;font-size:12px;line-height:1.7;overflow:auto;white-space:pre-wrap;word-break:break-all;"><?php echo e($r['curl']); ?></pre>
    </div>
</div>

<script>
(function () {
    var sel = document.getElementById('api-endpoint');
    var method = document.getElementById('api-method');
    var path = document.getElementById('api-path');
    if (!sel || !method || !path) { return; }
    sel.addEventListener('change', function () {
        if (!sel.value) { return; }
        path.value = sel.value;
        var m = sel.options[sel.selectedIndex].getAttribute('data-method');
        if (m) { method.value = m; }
        path.focus();
    });
})();
</script>
<?php endif; ?>
