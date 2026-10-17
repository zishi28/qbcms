<?php
/**
 * 系统更新页
 * @var array  $admin
 * @var string $currentVersion
 * @var string $checkUrl
 * @var array  $checkInfo   最近的检测结果（缓存）
 * @var string $lastCheck
 * @var bool   $zipEnabled
 * @var array  $logs
 */
$hasUpdate = !empty($checkInfo['has_update']);
$latest = isset($checkInfo['latest_version']) ? $checkInfo['latest_version'] : '';
$changelog = isset($checkInfo['changelog']) ? $checkInfo['changelog'] : '';
$downloadUrl = isset($checkInfo['download_url']) ? $checkInfo['download_url'] : '';
$packageMd5 = isset($checkInfo['package_md5']) ? $checkInfo['package_md5'] : '';
?>

<div class="page-header">
    <h2><span class="icon">&#128260;</span> 系统更新</h2>
</div>

<!-- 检测状态概览 -->
<div class="stat-grid" style="margin-bottom:24px;">
    <div class="stat-card">
        <div class="stat-label">当前版本</div>
        <div class="stat-value">v<?php echo e($currentVersion); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">最新版本</div>
        <div class="stat-value" style="color:<?php echo $hasUpdate ? '#f59e0b' : '#333'; ?>;">
            <?php echo $latest !== '' ? 'v' . e($latest) : '—'; ?>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-label">上次检查</div>
        <div class="stat-value" style="font-size:14px;"><?php echo e($lastCheck); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">zip 扩展</div>
        <div class="stat-value" style="font-size:16px;color:<?php echo $zipEnabled ? '#10b981' : '#ef4444'; ?>;">
            <?php echo $zipEnabled ? '已启用' : '未启用'; ?>
        </div>
    </div>
</div>

<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:24px;">
    <!-- 检测与升级 -->
    <div class="panel" style="flex:2;min-width:320px;">
        <div class="panel-header">
            <h3>更新检测与升级</h3>
        </div>
        <div class="panel-body">
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;">
                <button type="button" class="btn btn-primary" id="btn-check" onclick="checkUpdate()">
                    &#128269; 立即检查更新
                </button>
                <span id="check-msg" style="font-size:13px;color:#888;"></span>
            </div>

            <?php if ($hasUpdate): ?>
            <style>
            /* 升级确认卡片：沿用后台琥珀警示调性，统一圆角/间距/控件样式（局部作用，不污染全局） */
            #upgrade-box { border:1px solid #fde68a; background:#fff; border-radius:8px; box-shadow:0 1px 3px rgba(0,0,0,.06); overflow:hidden; }
            #upgrade-box .upg-head { display:flex; align-items:center; gap:12px; padding:14px 18px; background:linear-gradient(90deg,#fffbeb,#fff); border-bottom:1px solid #fde68a; }
            #upgrade-box .upg-badge { flex:none; width:36px; height:36px; border-radius:50%; background:#fef3c7; color:#d97706; display:flex; align-items:center; justify-content:center; font-size:19px; line-height:1; }
            #upgrade-box .upg-title { font-size:15px; font-weight:600; color:#b45309; }
            #upgrade-box .upg-sub { font-size:12px; color:#999; margin-top:2px; }
            #upgrade-box .upg-ver { margin-left:auto; font-size:12px; color:#b45309; background:#fef3c7; border:1px solid #fde68a; border-radius:12px; padding:2px 10px; white-space:nowrap; }
            #upgrade-box .upg-body { padding:16px 18px; }
            #upgrade-box .upg-log { font-size:13px; color:#57534e; background:#fffbeb; border:1px solid #fde68a; border-radius:6px; padding:10px 12px; margin-bottom:14px; max-height:150px; overflow:auto; white-space:pre-wrap; line-height:1.6; }
            #upgrade-box .upg-meta { width:100%; border-collapse:collapse; margin-bottom:14px; }
            #upgrade-box .upg-meta td { padding:8px 12px; font-size:13px; border-bottom:1px solid #f5f5f5; vertical-align:top; }
            #upgrade-box .upg-meta td.upg-label { width:110px; color:#888; white-space:nowrap; }
            #upgrade-box .upg-meta td.upg-url { word-break:break-all; color:#475569; }
            #upgrade-box .upg-meta td.upg-md5 { font-family:Consolas,Monaco,monospace; font-size:12px; color:#475569; }
            #upgrade-box .upg-confirm { background:#fffbeb; border:1px solid #fde68a; border-radius:6px; padding:14px; }
            #upgrade-box .upg-confirm-label { font-size:13px; color:#b45309; font-weight:500; margin-bottom:8px; }
            #upgrade-box .upg-confirm-row { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
            #upgrade-box .upg-input { flex:1; min-width:220px; padding:8px 12px; border:1px solid #ddd; border-radius:4px; font-size:14px; font-family:inherit; transition:border-color .2s, box-shadow .2s; }
            #upgrade-box .upg-input:focus { border-color:#f59e0b; outline:none; box-shadow:0 0 0 3px rgba(245,158,11,.15); }
            #upgrade-box .upg-btn { padding:8px 20px; background:#f59e0b; border:1px solid #f59e0b; border-radius:4px; color:#fff; font-size:14px; font-family:inherit; cursor:pointer; transition:background .2s; white-space:nowrap; }
            #upgrade-box .upg-btn:hover { background:#d97706; border-color:#d97706; }
            #upgrade-box .upg-btn:disabled { opacity:.6; cursor:not-allowed; }
            #upgrade-box .upg-note { font-size:12px; color:#999; margin-top:12px; line-height:1.7; }
            </style>
            <div id="upgrade-box">
                <div class="upg-head">
                    <span class="upg-badge">&#9888;</span>
                    <div>
                        <div class="upg-title">发现新版本 v<?php echo e($latest); ?></div>
                        <div class="upg-sub">当前版本 v<?php echo e($currentVersion); ?></div>
                    </div>
                    <span class="upg-ver">可升级</span>
                </div>
                <div class="upg-body">
                    <?php if ($changelog !== ''): ?>
                    <div class="upg-log"><?php echo e($changelog); ?></div>
                    <?php endif; ?>

                    <table class="upg-meta">
                        <tr>
                            <td class="upg-label">更新包地址</td>
                            <td class="upg-url"><?php echo e($downloadUrl); ?></td>
                        </tr>
                        <tr>
                            <td class="upg-label">更新包 MD5</td>
                            <td class="upg-md5"><?php echo e($packageMd5); ?></td>
                        </tr>
                    </table>

                    <div class="upg-confirm">
                        <div class="upg-confirm-label">二次确认：输入管理员密码后执行升级</div>
                        <div class="upg-confirm-row">
                            <input type="password" id="upgrade-password" class="upg-input" placeholder="输入管理员密码确认升级" autocomplete="off">
                            <button type="button" class="upg-btn" id="btn-upgrade" onclick="startUpgrade()">
                                &#128640; 立即升级到 v<?php echo e($latest); ?>
                            </button>
                        </div>
                        <div id="upgrade-msg" style="font-size:13px;color:#888;margin-top:10px;"></div>
                    </div>

                    <div class="upg-note">
                        升级前会自动备份数据库与将覆盖的文件；config.php、uploads/、data/、cache/、static/、install/ 受保护不参与覆盖；失败自动回滚。
                    </div>
                    <input type="hidden" id="upgrade-version" value="<?php echo e($latest); ?>">
                    <input type="hidden" id="upgrade-url" value="<?php echo e($downloadUrl); ?>">
                    <input type="hidden" id="upgrade-md5" value="<?php echo e($packageMd5); ?>">
                </div>
            </div>
            <?php else: ?>
            <div id="upgrade-box" style="display:none;"></div>
            <?php endif; ?>
        </div>
    </div>

</div>

<!-- 升级日志 -->
<div class="panel">
    <div class="panel-header">
        <h3>升级日志</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($logs)): ?>
            <div class="empty-hint" style="text-align:center;padding:36px 0;color:#888;">
                <p style="font-size:14px;margin:0;">暂无升级记录</p>
            </div>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>时间</th>
                        <th>版本</th>
                        <th>操作</th>
                        <th>状态</th>
                        <th>说明</th>
                        <th>备份目录</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log): ?>
                    <tr>
                        <td style="white-space:nowrap;"><?php echo e(date('Y-m-d H:i', (int)($log['created_at'] ?? 0))); ?></td>
                        <td>
                            <?php if (!empty($log['old_version'])): ?>v<?php echo e($log['old_version']); ?> → <?php endif; ?>
                            <?php if (!empty($log['new_version'])): ?>v<?php echo e($log['new_version']); endif; ?>
                        </td>
                        <td><?php echo e($log['action'] ?? ''); ?></td>
                        <td>
                            <?php
                            $color = ($log['status'] ?? '') === 'success' ? '#10b981' : (($log['status'] ?? '') === 'failed' ? '#ef4444' : '#888');
                            ?>
                            <span style="color:<?php echo $color; ?>;"><?php echo e($log['status'] ?? ''); ?></span>
                        </td>
                        <td style="max-width:300px;word-break:break-all;"><?php echo e($log['message'] ?? ''); ?></td>
                        <td style="font-size:12px;word-break:break-all;"><?php echo e($log['backup_dir'] ?? ''); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<script>
function qbcmsAjax(url, data, done) {
    var xhr = new XMLHttpRequest();
    xhr.open('POST', url, true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            if (xhr.status === 200) {
                try {
                    done(null, JSON.parse(xhr.responseText));
                } catch (e) {
                    done('响应解析失败');
                }
            } else if (xhr.status === 401 || xhr.status === 403) {
                done('未登录或无权限');
            } else {
                done('请求失败 (' + xhr.status + ')');
            }
        }
    };
    xhr.send(data);
}

function checkUpdate() {
    var btn = document.getElementById('btn-check');
    var msg = document.getElementById('check-msg');
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '正在检查…';
    qbcmsAjax('<?php echo admin_url("Update", "check"); ?>', null, function(err, res) {
        btn.disabled = false;
        if (err) {
            msg.textContent = err;
            return;
        }
        if (!res.success) {
            msg.textContent = res.message || '检查失败';
            return;
        }
        msg.textContent = res.message || '检查完成';
        setTimeout(function() { window.location.reload(); }, 900);
    });
}

function saveSource() {
    var btn = document.getElementById('btn-source');
    var msg = document.getElementById('source-msg');
    var fd = new FormData();
    fd.append('url', document.getElementById('source-url').value.trim());
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '保存中…';
    qbcmsAjax('<?php echo admin_url("Update", "saveSource"); ?>', fd, function(err, res) {
        btn.disabled = false;
        if (err) {
            msg.textContent = err;
            return;
        }
        msg.textContent = res.message || (res.success ? '已保存' : '保存失败');
    });
}

function startUpgrade() {
    var btn = document.getElementById('btn-upgrade');
    var msg = document.getElementById('upgrade-msg');
    var password = document.getElementById('upgrade-password').value;
    if (!password) {
        alert('请先输入管理员密码进行二次确认');
        return;
    }
    if (!confirm('即将执行在线升级，升级前会自动备份数据库与文件。确定继续吗？')) return;
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '正在下载并升级，请勿关闭页面（可能耗时较长）…';

    var fd = new FormData();
    fd.append('password', password);
    fd.append('version', document.getElementById('upgrade-version').value);
    fd.append('download_url', document.getElementById('upgrade-url').value);
    fd.append('package_md5', document.getElementById('upgrade-md5').value);

    qbcmsAjax('<?php echo admin_url("Update", "install"); ?>', fd, function(err, res) {
        btn.disabled = false;
        if (err) {
            msg.textContent = err;
            return;
        }
        if (res.success) {
            msg.innerHTML = '<span style="color:#10b981;">' + res.message + '</span>';
            setTimeout(function() { window.location.reload(); }, 1500);
        } else {
            msg.innerHTML = '<span style="color:#ef4444;">' + res.message + '</span>'
                + (res.rollback ? '<br><span style="color:#b45309;">' + res.rollback + '</span>' : '');
        }
    });
}
</script>