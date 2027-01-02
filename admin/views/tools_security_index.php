<?php
/**
 * @var array $scan risks / stat / tookMs / scannedAt / root
 * @var array $admin
 */
$stat = $scan['stat'];
$levelMeta = [
    'high'   => ['label' => '高危', 'color' => '#c0392b', 'bg' => '#fdecea'],
    'medium' => ['label' => '中危', 'color' => '#b26a00', 'bg' => '#fdf3e2'],
    'low'    => ['label' => '提示', 'color' => '#3a6ea5', 'bg' => '#eaf2fb'],
];
$badge = function ($level) use ($levelMeta) {
    $m = $levelMeta[$level] ?? $levelMeta['low'];
    return '<span style="display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;'
        . 'color:' . $m['color'] . ';background:' . $m['bg'] . ';white-space:nowrap;">' . $m['label'] . '</span>';
};
?>

<div class="page-header">
    <h2><span class="icon">&#128269;</span> 安全扫描</h2>
</div>

<div class="panel u-mb-20">
    <div class="panel-body" style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
        <div style="flex:1;min-width:260px;font-size:13px;line-height:1.8;color:var(--admin-text-secondary);">
            静态扫描上传目录、静态产物、数据目录与源码，检查脚本混入、后门函数特征、敏感文件暴露、目录列表与后台加固项。
            <span class="u-muted">只读取文件内容，不修改、不删除任何文件。</span>
        </div>
        <a class="btn btn-primary" href="<?php echo e(admin_url('ToolsSecurity', 'index')); ?>">重新扫描</a>
    </div>
</div>

<div class="stat-grid u-mb-20">
    <div class="stat-card">
        <div class="stat-label">高危</div>
        <div class="stat-value" style="color:#c0392b;"><?php echo (int)$stat['high']; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">中危</div>
        <div class="stat-value" style="color:#b26a00;"><?php echo (int)$stat['medium']; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">提示</div>
        <div class="stat-value" style="color:#3a6ea5;"><?php echo (int)$stat['low']; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">扫描文件</div>
        <div class="stat-value"><?php echo (int)$stat['files']; ?></div>
    </div>
</div>

<p class="hint" style="margin:0 0 20px;font-size:12px;color:var(--admin-text-muted);">
    扫描时间 <?php echo e($scan['scannedAt']); ?>，耗时 <?php echo (int)$scan['tookMs']; ?> ms，源码文件 <?php echo (int)$stat['srcFiles']; ?> 个（单文件上限 512KB），站点根目录 <?php echo e($scan['root']); ?>。
</p>

<?php if (empty($scan['risks'])): ?>
<div class="panel u-mb-20">
    <div class="panel-body" style="text-align:center;padding:40px 0;">
        <p style="font-size:18px;color:#0f9d58;margin:0 0 8px;">本次扫描未发现风险项</p>
        <p class="u-fs-13 u-muted u-m0">上传目录无脚本、源码无后门特征、敏感文件与目录都有关联防护规则。</p>
    </div>
</div>
<?php else: ?>
    <?php foreach (['high', 'medium', 'low'] as $level): ?>
        <?php
        $rows = [];
        foreach ($scan['risks'] as $r) {
            if ($r['level'] === $level) {
                $rows[] = $r;
            }
        }
        if (empty($rows)) {
            continue;
        }
        $titles = ['high' => '必须处理', 'medium' => '建议处理', 'low' => '可选加固'];
        ?>
        <div class="panel u-mb-20">
            <div class="panel-header">
                <h3><?php echo e($titles[$level]); ?>（<?php echo count($rows); ?> 项）</h3>
            </div>
            <div class="panel-body">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th class="w-90">等级</th>
                            <th class="w-200">问题</th>
                            <th style="width:26%;">位置</th>
                            <th>说明</th>
                            <th style="width:28%;">处理建议</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr>
                                <td><?php echo $badge($r['level']); ?></td>
                                <td><?php echo e($r['title']); ?></td>
                                <td style="font-family:Consolas,monospace;font-size:12px;word-break:break-all;"><?php echo e($r['target']); ?></td>
                                <td style="font-size:13px;color:var(--admin-text-secondary);line-height:1.7;"><?php echo e($r['detail']); ?></td>
                                <td style="font-size:13px;color:var(--admin-text-secondary);line-height:1.7;"><?php echo $r['advice'] === '' ? '<span class="u-muted">—</span>' : e($r['advice']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3>扫描范围与局限</h3>
    </div>
    <div class="panel-body" style="font-size:13px;line-height:1.9;color:var(--admin-text-secondary);">
        <p style="margin:0 0 6px;">· <strong>会扫</strong>：uploads / static / data 下的可执行文件与图片马，app、admin、controller、model、plugin 下 PHP 源码的高危函数特征，入口规则文件对 config.php、data/、目录索引的防护配置，后台验证码、会话超时、IP 控制、公开读开关。</p>
        <p style="margin:0 0 6px;">· <strong>不会扫</strong>：数据库内的注入内容、被篡改的模板标签逻辑、服务器层（WAF、权限位、补丁版本）。</p>
        <p class="u-m0">· 特征匹配只能发现"长得像后门"的代码，命中不等于一定是恶意，不命中也不等于一定安全；高危项请对照官方发行包原文核对。</p>
    </div>
</div>
