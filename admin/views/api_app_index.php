<?php
/**
 * 接口应用列表视图
 *
 * 接收变量：
 * @var array $list 应用列表
 * @var string $error 错误信息
 * @var int $success 成功标记（1=创建 2=保存 3=删除 4=状态更新 5=密钥重新生成）
 * @var string $entry 对外接口入口前缀
 * @var array $scopes 内置接口范围说明
 * @var array $admin 当前管理员
 */
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success === 1): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已创建。</div>
<?php elseif ($success === 2 || $success === 5): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已保存。</div>
<?php elseif ($success === 3): ?>
<div class="alert alert-success"><strong>✓</strong> 应用已删除。</div>
<?php elseif ($success === 4): ?>
<div class="alert alert-success"><strong>✓</strong> 应用状态已更新。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>接口应用</h2>
        <p class="page-desc">管理对外接口的调用凭据、接口范围与每分钟限流额度</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('ApiApp', 'form'); ?>" class="btn" style="background:#1a73e8;text-decoration:none;">+ 添加应用</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>应用列表</h3>
    </div>
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="w-60">ID</th>
                    <th>名称</th>
                    <th class="w-200">App Key</th>
                    <th class="w-180">接口范围</th>
                    <th class="w-110">限流</th>
                    <th class="w-80">状态</th>
                    <th class="w-150">最近调用</th>
                    <th class="w-180">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <?php echo admin_empty_row(8, '暂无接口应用，点击右上角「添加应用」创建'); ?>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <?php $enabled = ((int)$row['status'] === 1); ?>
                    <tr>
                        <td class="u-center"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <a href="<?php echo admin_url('ApiApp', 'form', ['id' => $row['id']]); ?>" title="编辑该应用" style="color:var(--admin-primary);text-decoration:none;"><?php echo e($row['name']); ?></a>
                            <?php if (!empty($row['remark'])): ?>
                            <div style="font-size:12px;color:var(--admin-text-muted);margin-top:2px;"><?php echo e($row['remark']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:12px;color:var(--admin-text-secondary);word-break:break-all;"><code><?php echo e($row['app_key']); ?></code></td>
                        <td class="u-fs-12 u-secondary"><?php
                            $scopeText = implode(',', \qbcms\Core\Api\ApiGateway::parseScopes($row));
                            echo $scopeText === '' ? '<span class="u-muted">仅 ping</span>' : e($scopeText);
                        ?></td>
                        <td class="u-fs-13 u-secondary">
                            <?php if ((int)$row['rate_limit'] > 0): ?>
                            <?php echo (int)$row['rate_limit']; ?> 次/分
                            <?php else: ?>
                            <span class="u-muted">不限</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($enabled): ?>
                            <span class="badge badge-on">启用</span>
                            <?php else: ?>
                            <span class="badge badge-off">停用</span>
                            <?php endif; ?>
                        </td>
                        <td class="u-fs-13 u-secondary">
                            <?php if ((int)$row['last_used_at'] > 0): ?>
                            <?php echo date('Y-m-d H:i', (int)$row['last_used_at']); ?>
                            <?php else: ?>
                            <span style="color:#ccc;">从未调用</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('ApiApp', 'logs', ['app_key' => $row['app_key']]); ?>" class="btn-mini">日志</a>
                            <a href="<?php echo admin_url('ApiApp', 'form', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <form method="post" action="<?php echo admin_url('ApiApp', 'status'); ?>" style="display:inline;">
                                <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                <input type="hidden" name="status" value="<?php echo $enabled ? 0 : 1; ?>">
                                <button type="submit" class="btn-mini"><?php echo $enabled ? '停用' : '启用'; ?></button>
                            </form>
                            <form method="post" action="<?php echo admin_url('ApiApp', 'delete'); ?>" style="display:inline;"
                                  onsubmit="return confirm('确定删除应用「<?php echo e($row['name']); ?>」吗？删除后其 App Key 立即失效。');">
                                <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                <button type="submit" class="btn-mini btn-danger-mini">删除</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>调用方式</h3>
    </div>
    <div class="panel-body">
        <p class="hint">旧 <code>Openapi</code> 接口（下表）为服务端到服务端调用，每次请求必须携带 <code>X-App-Key</code>、<code>X-Timestamp</code>、<code>X-Nonce</code>、<code>X-Sign</code>；非空请求体另需 <code>X-Body-Sha256</code>。</p>
        <p class="hint" style="margin-top:6px;">新版 <code>/api/v1</code> 按三条窄边界鉴权：<code>/api/v1/public/*</code> 免签名（可选 <code>X-App-Key</code> 提升配额与 CORS）；<code>/api/v1/me*</code> 与 <code>POST /api/v1/auth/member/login</code> 用 <code>Authorization: Bearer &lt;token&gt;</code>；写入端点默认关闭，须 <code>Idempotency-Key</code>，匿名代提交另需完整服务端签名链。</p>
        <table class="data-table" style="margin-top:12px;">
            <thead>
                <tr>
                    <th style="width:240px;">动作</th>
                    <th class="w-150">所需范围</th>
                    <th>说明</th>
                </tr>
            </thead>
            <tbody>
                <tr><td><code><?php echo e($entry); ?>ping</code></td><td>-</td><td>连通性检查，返回服务器时间与本站版本</td></tr>
                <tr><td><code><?php echo e($entry); ?>articles</code></td><td><code>content.read</code></td><td>文章列表，支持 page / page_size / category_id / keyword</td></tr>
                <tr><td><code><?php echo e($entry); ?>article</code></td><td><code>content.read</code></td><td>文章详情，参数 id（含正文）</td></tr>
                <tr><td><code><?php echo e($entry); ?>categories</code></td><td><code>content.read</code></td><td>栏目列表</td></tr>
                <tr><td><code><?php echo e($entry); ?>counts</code></td><td><code>stats.read</code></td><td>站点统计计数</td></tr>
            </tbody>
        </table>

        <div style="margin-top:16px;">
            <h4 style="font-size:13px;color:var(--admin-text);margin:0 0 8px;">签名算法</h4>
            <ol style="font-size:13px;color:var(--admin-text-secondary);line-height:1.9;margin:0;padding-left:20px;">
                <li>取当前 Unix 秒级时间戳 <code>X-Timestamp</code>（偏差超过 300 秒拒绝）与随机一次性字符串 <code>X-Nonce</code>（8~64 位，5 分钟内不可复用）</li>
                <li>计算 <code>bodySha256</code>：空请求体为空串，否则为 <code>hash('sha256', 原始请求体)</code>；非空请求体须放入 <code>X-Body-Sha256</code></li>
                <li>按下列顺序拼接待签名字符串（各段以换行符分隔）：<br>
                    <code>app_key</code> → <code>timestamp</code> → <code>METHOD</code> → <code>PATH</code> → <code>canonicalQuery</code>（按键名升序，忽略 c / _token，<strong>a 必须参与签名</strong>）→ <code>bodySha256</code> → <code>nonce</code></li>
                <li>以 <code>app_secret</code> 为密钥做 <code>HMAC-SHA256</code>，取小写十六进制结果作为 <code>X-Sign</code></li>
            </ol>
        </div>

        <div style="margin-top:16px;">
            <h4 style="font-size:13px;color:var(--admin-text);margin:0 0 8px;">内置接口范围</h4>
            <ul style="font-size:13px;color:var(--admin-text-secondary);line-height:1.9;margin:0;padding-left:20px;">
                <?php foreach ($scopes as $key => $label): ?>
                <li><code><?php echo e($key); ?></code> — <?php echo e($label); ?></li>
                <?php endforeach; ?>
                <li>默认拒绝：未勾选任何范围的应用仅可通过 <code>ping</code>；不再支持 <code>*</code> 全权范围</li>
            </ul>
        </div>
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
.data-table td { padding: 10px 12px; font-size: 14px; color: var(--admin-text); border-bottom: 1px solid var(--admin-surface-alt); vertical-align: middle; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-on  { background: #e6fffb; color: #08979c; }
.badge-off { background: var(--admin-surface-alt); color: var(--admin-text-muted); }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); cursor: pointer; }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }
.hint { font-size: 13px; color: #888; line-height: 1.8; margin: 0; }
code { background: #f5f6f8; padding: 1px 5px; border-radius: 3px; font-size: 12px; color: #c7254e; }
h4 { font-weight: 500; }
</style>