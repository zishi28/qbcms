<?php
/**
 * @var array $scan 扫描结果
 * @var array $rows 当前筛选后的孤儿文件
 * @var int $rowBytes 当前筛选后的总大小
 * @var int $minAge 天数过滤
 * @var bool $usedCache 是否取自缓存
 * @var int $deleted 上次删除数
 * @var int $skipped 上次跳过数
 * @var string $backup 上次备份目录
 * @var string $root 站点根目录
 * @var array $admin
 */
$fmt = function ($bytes) {
    $bytes = (float)$bytes;
    if ($bytes >= 1073741824) {
        return round($bytes / 1073741824, 2) . ' GB';
    }
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return (int)$bytes . ' B';
};
$filters = [0 => '全部', 7 => '7 天前', 30 => '30 天前', 90 => '90 天前'];

$imgExts   = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'ico', 'avif'];
$videoExts = ['mp4', 'webm', 'mov', 'm4v'];
$audioExts = ['mp3', 'wav', 'm4a', 'ogg', 'flac', 'aac'];
$docExts   = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv'];
$packExts  = ['zip', 'rar', '7z'];

// 文件对外地址：逐段编码，兼容中文与空格文件名
$fileUrl = function ($rel) use ($siteBase) {
    $segments = array_map('rawurlencode', explode('/', (string)$rel));
    return ($siteBase !== '' ? $siteBase : '') . '/' . implode('/', $segments);
};
$typeOf = function ($rel) use ($imgExts, $videoExts, $audioExts, $docExts, $packExts) {
    $ext = strtolower(pathinfo((string)$rel, PATHINFO_EXTENSION));
    if (in_array($ext, $imgExts, true)) {
        return '图片';
    }
    if (in_array($ext, $videoExts, true)) {
        return '视频';
    }
    if (in_array($ext, $audioExts, true)) {
        return '音频';
    }
    if (in_array($ext, $docExts, true)) {
        return '文档';
    }
    if (in_array($ext, $packExts, true)) {
        return '压缩包';
    }
    return $ext === '' ? '文件' : strtoupper($ext);
};
$typeColor = function ($label) {
    $map = ['图片' => '#0f9d58', '视频' => '#3a6ea5', '音频' => '#7a4fb5', '文档' => '#b26a00', '压缩包' => '#8a6d3b'];
    return $map[$label] ?? '#888';
};
?>

<div class="page-header">
    <h2><span class="icon">&#128465;</span> 孤儿文件清理</h2>
</div>

<?php if ($deleted > 0 || $skipped > 0): ?>
<div class="alert alert-success u-mb-20">
    已删除 <?php echo (int)$deleted; ?> 个文件<?php echo $skipped > 0 ? '，跳过 ' . (int)$skipped . ' 个（不在扫描清单内或路径异常）' : ''; ?>。
    <?php if ($backup !== ''): ?>
        <br>删除前的副本已备份到 <code class="u-fs-12"><?php echo e($backup); ?></code>，确认无误后可自行清理该目录。
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="stat-grid u-mb-20">
    <div class="stat-card">
        <div class="stat-label">上传文件</div>
        <div class="stat-value"><?php echo (int)$scan['fileCount']; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">文件总大小</div>
        <div class="stat-value"><?php echo e($fmt($scan['fileBytes'])); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">疑似孤儿</div>
        <div class="stat-value" style="color:<?php echo $scan['orphanCount'] > 0 ? '#b26a00' : '#0f9d58'; ?>;"><?php echo (int)$scan['orphanCount']; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">库内引用路径</div>
        <div class="stat-value"><?php echo (int)$scan['refPaths']; ?></div>
    </div>
</div>

<div class="panel u-mb-20">
    <div class="panel-body" style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
        <div style="flex:1;min-width:280px;font-size:13px;line-height:1.8;color:var(--admin-text-secondary);">
            扫描 <?php echo (int)$scan['tables']; ?> 张表的文本列（共 <?php echo (int)$scan['rows']; ?> 行），把库内出现过的图片、文档、音视频路径与 uploads 目录下的实际文件求差集。
            <span class="u-muted">
                扫描时间 <?php echo e(date('H:i:s', (int)$scan['at'])); ?>，<?php echo (int)$scan['tookMs']; ?> ms<?php echo $usedCache ? '（10 分钟内的缓存结果）' : ''; ?>。
            </span>
        </div>
        <a class="btn" href="<?php echo e(admin_url('ToolsOrphan', 'index', ['fresh' => 1, 'min_age' => $minAge])); ?>">重新扫描</a>
    </div>
</div>

<?php if ($scan['truncated'] > 0): ?>
<div class="alert alert-warning u-mb-20">
    有 <?php echo (int)$scan['truncated']; ?> 张表的数据量超过单表 <?php echo 20000; ?> 行上限，只统计了前 20000 行。引用可能被低估，进而让"孤儿"偏多，删除前请格外留意老数据里的引用。
</div>
<?php endif; ?>

<div class="panel u-mb-20">
    <div class="panel-header">
        <h3>待清理清单（<?php echo count($rows); ?> 个，<?php echo e($fmt($rowBytes)); ?>）</h3>
    </div>
    <div class="panel-body">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
            <span class="u-fs-13 u-secondary">时间过滤：</span>
            <?php foreach ($filters as $age => $label): ?>
                <a class="btn-mini" style="text-decoration:none;<?php echo (int)$minAge === (int)$age ? 'border-color:var(--admin-primary);color:var(--admin-primary);' : ''; ?>"
                   href="<?php echo e(admin_url('ToolsOrphan', 'index', ['min_age' => $age])); ?>"><?php echo e($label); ?></a>
            <?php endforeach; ?>
            <?php if ($minAge > 0): ?>
                <span class="hint u-m0">只显示修改时间早于 <?php echo (int)$minAge; ?> 天前的文件（刚上传的文件更可能是引用漏检，先不动）。</span>
            <?php endif; ?>
        </div>

        <?php if (empty($rows)): ?>
            <div class="empty-hint" style="text-align:center;padding:40px 0;color:#888;">
                <p style="font-size:16px;margin:0;">没有符合条件的孤儿文件</p>
                <p style="font-size:13px;margin:8px 0 0;">
                    <?php echo $scan['fileCount'] === 0 ? 'uploads 目录下暂无文件。' : 'uploads 下 ' . (int)$scan['fileCount'] . ' 个文件都能在库里找到引用。'; ?>
                </p>
            </div>
        <?php else: ?>
            <p class="hint" style="margin:0 0 12px;">
                图片直接给出缩略图，点缩略图或每行右侧「打开」可在新窗口查看原文件；确认内容确实没被页面用到再勾选删除。
                若打开是 404，说明该文件在磁盘上存在但对外地址被服务器规则拦了（如压缩包、文档类），属正常现象。
            </p>
            <form method="post" action="<?php echo e(admin_url('ToolsOrphan', 'delete')); ?>" id="orphan-form">
                <table class="data-table" style="table-layout:fixed;">
                    <thead>
                        <tr>
                            <th style="width:40px;text-align:center;">
                                <input type="checkbox" id="orphan-all" title="全选当前列表">
                            </th>
                            <th style="width:64px;text-align:center;">预览</th>
                            <th>文件路径</th>
                            <th style="width:82px;">类型</th>
                            <th style="width:88px;">大小</th>
                            <th style="width:132px;">修改时间</th>
                            <th style="width:66px;">已存放</th>
                            <th style="width:74px;text-align:center;">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <?php
                            $url = $fileUrl($row['rel']);
                            $type = $typeOf($row['rel']);
                            $isImg = $type === '图片';
                            ?>
                            <tr>
                                <td class="u-center">
                                    <input type="checkbox" class="orphan-item" name="files[]" value="<?php echo e($row['rel']); ?>">
                                </td>
                                <td class="u-center">
                                    <?php if ($isImg): ?>
                                        <a href="<?php echo e($url); ?>" target="_blank" rel="noopener" title="在新窗口查看原图">
                                            <img src="<?php echo e($url); ?>" alt="" loading="lazy"
                                                 style="width:44px;height:44px;object-fit:cover;border-radius:4px;border:1px solid var(--admin-border);display:block;margin:0 auto;background:var(--admin-surface-alt);">
                                        </a>
                                    <?php else: ?>
                                        <a href="<?php echo e($url); ?>" target="_blank" rel="noopener" title="在新窗口打开文件"
                                           style="display:inline-block;width:36px;height:36px;line-height:36px;border-radius:4px;background:var(--admin-surface-alt);color:<?php echo $typeColor($type); ?>;font-size:10px;text-decoration:none;">
                                            <?php echo e($type === '文件' ? '?' : mb_substr($type, 0, 2)); ?>
                                        </a>
                                    <?php endif; ?>
                                </td>
                                <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;line-height:1.6;"><?php echo e($row['rel']); ?></td>
                                <td style="font-size:12px;color:<?php echo $typeColor($type); ?>;"><?php echo e($type); ?></td>
                                <td class="u-fs-12"><?php echo e($fmt($row['size'])); ?></td>
                                <td class="u-fs-12"><?php echo e(date('Y-m-d H:i', $row['mtime'])); ?></td>
                                <td class="u-fs-12"><?php echo (int)$row['age']; ?> 天</td>
                                <td class="u-center">
                                    <a class="btn-mini" href="<?php echo e($url); ?>" target="_blank" rel="noopener" style="text-decoration:none;">打开</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:16px;">
                    <button type="submit" class="btn btn-danger" id="orphan-delete-btn" style="background:#c0392b;border-color:#c0392b;color:#fff;">
                        &#128465; 删除勾选文件
                    </button>
                    <span class="u-fs-13 u-secondary" id="orphan-msg">
                        已选 0 个；删除前会自动备份到 data/backup/orphan/。
                    </span>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($scan['missing'])): ?>
<div class="panel u-mb-20">
    <div class="panel-header">
        <h3>反向问题：库里引用了但磁盘上不存在（<?php echo count($scan['missing']); ?> 个）</h3>
    </div>
    <div class="panel-body">
        <p class="hint" style="margin:0 0 10px;">这些路径在内容里出现过，但 uploads 下找不到对应文件，前台会显示为破图或 404。通常是手工删了文件却没改内容，或迁移时漏拷贝。</p>
        <table class="data-table">
            <thead>
                <tr>
                    <th>引用路径</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_slice($scan['missing'], 0, 50) as $m): ?>
                    <tr>
                        <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;"><?php echo e($m); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if (count($scan['missing']) > 50): ?>
            <p class="hint" style="margin:10px 0 0;">仅列出前 50 个。</p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3>判定规则与安全阀</h3>
    </div>
    <div class="panel-body" style="font-size:13px;line-height:1.9;color:var(--admin-text-secondary);">
        <p style="margin:0 0 6px;">· <strong>怎么判定孤儿</strong>：遍历全库文本列，抽出所有形如 <code>uploads/xxx.jpg</code> 或 <code>2026/12/xxx.jpg</code> 的路径；只要文件名在库里出现过，就不算孤儿。宁可少删，不会误删。</p>
        <p style="margin:0 0 6px;">· <strong>三重安全阀</strong>：① 只处理 uploads 目录、且必须是扫描清单里的文件；② 删除前先复制到 data/backup/orphan/时间戳/，路径结构原样保留；③ 必须手动勾选，没有"一键清空"。</p>
        <p style="margin:0 0 6px;">· <strong>什么情况会判断偏保守</strong>：同名的文件一个被引用、另一个没被引用时，两个都会被当成"有引用"。想更精确就手工核对。</p>
        <p class="u-m0">· <strong>删完记得</strong>：若之前生成过静态页，页面里可能还留着指向旧图片的地址，到「静态 HTML」重建一次即可。</p>
    </div>
</div>

<?php if (!empty($rows)): ?>
<script>
(function () {
    var all = document.getElementById('orphan-all');
    var items = Array.prototype.slice.call(document.querySelectorAll('.orphan-item'));
    var msg = document.getElementById('orphan-msg');
    var form = document.getElementById('orphan-form');

    function refresh() {
        var n = 0;
        items.forEach(function (i) { if (i.checked) { n++; } });
        if (msg) {
            msg.textContent = n === 0
                ? '已选 0 个；删除前会自动备份到 data/backup/orphan/。'
                : '已选 ' + n + ' 个文件；删除前会自动备份到 data/backup/orphan/。';
        }
    }

    if (all) {
        all.addEventListener('change', function () {
            items.forEach(function (i) { i.checked = all.checked; });
            refresh();
        });
    }
    items.forEach(function (i) {
        i.addEventListener('change', function () {
            if (all) { all.checked = items.every(function (x) { return x.checked; }); }
            refresh();
        });
    });

    if (form) {
        form.addEventListener('submit', function (e) {
            var n = items.filter(function (i) { return i.checked; }).length;
            if (n === 0) {
                e.preventDefault();
                alert('请先勾选要删除的文件');
                return;
            }
            if (!confirm('确定删除这 ' + n + ' 个文件吗？删除前会自动备份到 data/backup/orphan/，但前台引用它们的位置会立刻失效。')) {
                e.preventDefault();
            }
        });
    }
})();
</script>
<?php endif; ?>
