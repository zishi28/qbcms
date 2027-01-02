<?php
/**
 * 模板编辑视图
 *
 * @var string $file 相对路径
 * @var string $theme 主题名
 * @var string $content 文件内容
 * @var array $backups 备份列表
 * @var array $warnings 预检警告
 * @var array $admin 当前管理员信息
 */
?>

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <div>
        <h2><span class="icon">&#9998;</span> 编辑模板</h2>
        <p class="page-desc"><?php echo ($theme === '__member__' ? '公共会员模板' : e($theme)) . '/' . e($file); ?></p>
    </div>
    <a href="<?php echo admin_url('Template', 'index', ['theme' => $theme]); ?>" class="btn btn-secondary">返回目录</a>
</div>

<?php if (!empty($warnings)): ?>
<div class="alert" style="background:#fef3c7;border:1px solid #f59e0b;color:#92400e;margin-bottom:16px;">
    <strong>警告：</strong>
    <ul style="margin:4px 0 0 16px;padding:0;">
        <?php foreach ($warnings as $w): ?>
            <li><?php echo e($w); ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div id="save-msg" style="margin-bottom:12px;font-size:14px;"></div>

<!-- 编辑区 -->
<div class="panel u-mb-16">
    <div class="panel-header" style="display:flex;align-items:center;justify-content:space-between;">
        <h3>代码编辑</h3>
        <!-- v1.14.0：统一到后台 .btn 标准尺寸（8px 20px / var(--admin-radius)），
             去掉无效的 btn-outline 与带边框的 btn-sm；次要操作用 btn-secondary（同页头「返回目录」），保存用 btn-primary -->
        <div style="display:flex;align-items:center;gap:8px;">
            <a href="<?php echo admin_url('Template', 'preview', ['theme' => $theme, 'file' => $file]); ?>" target="_blank" rel="noopener" class="btn btn-secondary">查看源码</a>
            <?php if (!empty($isFullPage)): ?>
            <button type="button" class="btn btn-secondary" onclick="openPagePreview()">页面预览</button>
            <?php endif; ?>
            <button type="button" class="btn btn-primary" onclick="doSave()">保存</button>
        </div>
    </div>
    <div class="panel-body" style="padding:0;background:#0f172a;">
        <div style="display:flex;align-items:stretch;">
            <!-- 行号栏：与右侧编辑区同字号同行高，随编辑区滚动同步（见页面底部脚本） -->
            <pre id="gutter" aria-hidden="true" style="margin:0;padding:16px 10px 16px 14px;min-width:56px;text-align:right;color:var(--admin-text-secondary);background:#0b1220;border-right:1px solid #1e293b;font-family:'SF Mono',Monaco,monospace;font-size:13px;line-height:20.8px;overflow:hidden;user-select:none;box-sizing:border-box;height:520px;"></pre>
            <textarea id="editor" wrap="off" style="flex:1;min-height:520px;height:520px;font-family:'SF Mono',Monaco,monospace;font-size:13px;line-height:20.8px;border:none;outline:none;padding:16px;resize:none;box-sizing:border-box;background:#0f172a;color:#e2e8f0;overflow:auto;white-space:pre;" spellcheck="false"><?php echo e($content); ?></textarea>
        </div>
        <style>
 #gutter .gl { display:block; height:20.8px; }
 #gutter .gl-error { color:#f87171; font-weight:700; background:rgba(248,113,113,.14); border-radius:2px; }
        </style>
    </div>
</div>

<!-- 备份列表 -->
<div class="panel">
    <div class="panel-header">
        <h3>历史备份（最近 <?php echo count($backups); ?> 个，最多保留 20 个）</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($backups)): ?>
            <p class="u-secondary u-fs-13">暂无备份，保存后将自动创建。</p>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>备份文件名</th>
                        <th class="w-140">备份时间</th>
                        <th class="w-80">大小</th>
                        <th class="w-100">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($backups as $b): ?>
                        <tr>
                            <td><code><?php echo e($b['name']); ?></code></td>
                            <td><?php echo e($b['time']); ?></td>
                            <td><?php echo e($b['size']); ?></td>
                            <td>
                                <button type="button" class="btn btn-sm btn-danger" onclick="doRestore('<?php echo e(addslashes($b['name'])); ?>')">恢复</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<script>
function doSave() {
    var btn = document.querySelector('.btn-primary');
    var msg = document.getElementById('save-msg');
    var content = document.getElementById('editor').value;

    btn.disabled = true;
    btn.textContent = '保存中...';
    msg.innerHTML = '<span class="u-secondary">正在校验并保存...</span>';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Template", "edit", ["theme" => $theme, "file" => $file]); ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            btn.disabled = false;
            btn.textContent = '保存';
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    msg.innerHTML = '<span style="color:#16a34a;">&#10003; ' + res.message + '</span>';
                    setTimeout(function() { location.reload(); }, 800);
                } else {
                    msg.innerHTML = '<span style="color:#dc2626;">&#10007; ' + res.message + '</span>';
 // 报错带行号时，把编辑区滚到该行并在行号栏标红
                    if (res.line) { jumpToLine(parseInt(res.line, 10)); }
                }
            } catch(e) {
                msg.innerHTML = '<span style="color:#dc2626;">&#10007; 请求失败</span>';
            }
        }
    };
    xhr.send('content=' + encodeURIComponent(content) + '&_token=<?php echo csrf_token(); ?>');
}

function doRestore(backupName) {
    if (!confirm('确定恢复到备份版本「' + backupName + '」吗？当前内容将被覆盖，并已自动创建新备份。')) return;

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Template", "restore"); ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    alert('&#10003; ' + res.message);
                    location.reload();
                } else {
                    alert('&#10007; ' + res.message);
                }
            } catch(e) {
                alert('&#10007; 请求失败');
            }
        }
    };
    xhr.send('file=<?php echo urlencode($file); ?>&theme=<?php echo urlencode($theme); ?>&backup=' + encodeURIComponent(backupName) + '&_token=<?php echo csrf_token(); ?>');
}

/* ===== 行号栏：与编辑区滚动同步，报错按行号定位 ===== */
var editorEl = document.getElementById('editor');
var gutterEl = document.getElementById('gutter');
var gutterErrorLine = 0;
var GUTTER_LINE_PX = 20.8;

function updateGutter() {
    var lines = editorEl.value.split('\n').length;
    var html = '';
    for (var i = 1; i <= lines; i++) {
        html += '<span class="gl' + (i === gutterErrorLine ? ' gl-error' : '') + '">' + i + '</span>';
    }
    gutterEl.innerHTML = html;
    gutterEl.scrollTop = editorEl.scrollTop;
}

function jumpToLine(n) {
    n = parseInt(n, 10);
    if (!n || n < 1) return;
    gutterErrorLine = n;
    updateGutter();
    editorEl.scrollTop = Math.max(0, (n - 1) * GUTTER_LINE_PX - editorEl.clientHeight / 2);
    gutterEl.scrollTop = editorEl.scrollTop;
    var lines = editorEl.value.split('\n');
    var idx = 0;
    for (var i = 0; i < n - 1 && i < lines.length; i++) { idx += lines[i].length + 1; }
    editorEl.focus();
    editorEl.setSelectionRange(idx, idx);
}

editorEl.addEventListener('scroll', function () { gutterEl.scrollTop = editorEl.scrollTop; });
editorEl.addEventListener('input', updateGutter);
updateGutter();

// Tab 键支持
document.getElementById('editor').addEventListener('keydown', function(e) {
    if (e.key === 'Tab') {
        e.preventDefault();
        var start = this.selectionStart;
        var end = this.selectionEnd;
        this.value = this.value.substring(0, start) + '    ' + this.value.substring(end);
        this.selectionStart = this.selectionEnd = start + 4;
    }
});
</script>

<?php if (!empty($isFullPage)): ?>
<div id="pagePreviewModal" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.45);align-items:center;justify-content:center;">
    <div style="width:min(1180px,96vw);height:90vh;display:flex;flex-direction:column;background:var(--admin-surface);border-radius:8px;overflow:hidden;">
        <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 16px;border-bottom:1px solid var(--admin-border);font-size:14px;">
            <strong>页面预览（脱敏样例数据 · 禁脚本沙箱）</strong>
            <button type="button" class="btn btn-secondary" onclick="closePagePreview()">关闭</button>
        </div>
        <!-- sandbox="" 与服务端 CSP script-src 'none' 双重隔离，严禁 allow-scripts 与 allow-same-origin -->
        <iframe id="pagePreviewFrame" sandbox="" title="页面预览" style="flex:1;width:100%;border:0;background:#fff;"></iframe>
    </div>
</div>
<script>
var pagePreviewUrl = <?php echo json_encode(admin_url('Template', 'pagePreview', ['theme' => $theme, 'file' => $file])); ?>;
function openPagePreview() {
    var m = document.getElementById('pagePreviewModal');
    var f = document.getElementById('pagePreviewFrame');
    if (!m || !f) return;
    f.src = pagePreviewUrl;
    m.style.display = 'flex';
}
function closePagePreview() {
    var m = document.getElementById('pagePreviewModal');
    var f = document.getElementById('pagePreviewFrame');
    if (f) f.src = 'about:blank';
    if (m) m.style.display = 'none';
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closePagePreview();
});
</script>
<?php endif; ?>
