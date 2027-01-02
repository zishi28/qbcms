<?php
/**
 * @var array $checks 体检项列表
 * @var array $summary ok/warn/fail 计数
 * @var array $groups 分组统计
 * @var int $tookMs 耗时（毫秒）
 * @var string $checkedAt 体检时间
 * @var string $root 站点根目录
 * @var array $admin
 */
$statusMeta = [
    'ok'   => ['label' => '正常', 'color' => '#0f9d58', 'bg' => '#e8f5ec'],
    'warn' => ['label' => '建议', 'color' => '#b26a00', 'bg' => '#fdf3e2'],
    'fail' => ['label' => '需处理', 'color' => '#c0392b', 'bg' => '#fdecea'],
];
$badge = function ($status) use ($statusMeta) {
    $m = $statusMeta[$status] ?? $statusMeta['warn'];
    return '<span style="display:inline-block;padding:2px 10px;border-radius:10px;font-size:12px;'
        . 'color:' . $m['color'] . ';background:' . $m['bg'] . ';white-space:nowrap;">' . $m['label'] . '</span>';
};
?>

<div class="page-header">
    <h2><span class="icon">&#128737;</span> 站点体检</h2>
</div>

<div class="panel u-mb-20">
    <div class="panel-body" style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
        <div style="flex:1;min-width:260px;font-size:13px;line-height:1.8;color:var(--admin-text-secondary);">
            对本站点做一次只读巡检：运行环境、各功能依赖是否齐备、目录与数据库、通知与接口配置。
            <span class="u-muted">体检只读取信息，不会修改任何文件或设置。</span>
        </div>
        <a class="btn btn-primary" href="<?php echo e(admin_url('ToolsHealth', 'index')); ?>">重新体检</a>
    </div>
</div>

<div class="stat-grid u-mb-20">
    <div class="stat-card">
        <div class="stat-label">体检项</div>
        <div class="stat-value"><?php echo count($checks); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">正常</div>
        <div class="stat-value" style="color:#0f9d58;"><?php echo (int)$summary['ok']; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">建议优化</div>
        <div class="stat-value" style="color:#b26a00;"><?php echo (int)$summary['warn']; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">需处理</div>
        <div class="stat-value" style="color:#c0392b;"><?php echo (int)$summary['fail']; ?></div>
    </div>
</div>

<p class="hint" style="margin:0 0 20px;font-size:12px;color:var(--admin-text-muted);">
    体检时间 <?php echo e($checkedAt); ?>，耗时 <?php echo (int)$tookMs; ?> ms，站点根目录 <?php echo e($root); ?>。
    结果反映本次请求时的瞬时状态，环境类参数改动后需重新体检。
</p>

<?php foreach ($groups as $groupName => $stat): ?>
<div class="panel u-mb-20">
    <div class="panel-header">
        <h3><?php echo e($groupName); ?>
            <?php if ($stat['fail'] > 0): ?>
                <span style="font-size:12px;font-weight:400;color:#c0392b;margin-left:8px;"><?php echo (int)$stat['fail']; ?> 项需处理</span>
            <?php elseif ($stat['warn'] > 0): ?>
                <span style="font-size:12px;font-weight:400;color:#b26a00;margin-left:8px;"><?php echo (int)$stat['warn']; ?> 项建议优化</span>
            <?php endif; ?>
        </h3>
    </div>
    <div class="panel-body">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="w-180">检查项</th>
                    <th class="w-90">结果</th>
                    <th>当前状态</th>
                    <th style="width:44%;">说明与建议</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($checks as $c): ?>
                    <?php if ($c['group'] !== $groupName) { continue; } ?>
                    <tr>
                        <td><?php echo e($c['item']); ?></td>
                        <td><?php echo $badge($c['status']); ?></td>
                        <td style="word-break:break-all;"><?php echo e($c['value']); ?></td>
                        <td style="font-size:13px;color:var(--admin-text-secondary);line-height:1.7;">
                            <?php echo $c['advice'] === '' ? '<span class="u-muted">—</span>' : e($c['advice']); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-header">
        <h3>这几项常被忽略</h3>
    </div>
    <div class="panel-body" style="font-size:13px;line-height:1.9;color:var(--admin-text-secondary);">
        <p style="margin:0 0 6px;">· <strong>功能依赖</strong>：zip 只影响升级与装包，GD 影响验证码、水印、缩略图——都不是前台浏览的必需项，但真用到时缺了就直接报错。</p>
        <p style="margin:0 0 6px;">· <strong>静态化一致性</strong>：开了静态化却没产物，等于白开；关了静态化但旧产物还在，只占空间不影响访问。</p>
        <p style="margin:0 0 6px;">· <strong>API 公开读</strong>：默认关闭，关闭时外部调用一律 503，小程序接内容接口前必须先开。</p>
        <p style="margin:0 0 6px;">· <strong>上传扩展白名单</strong>：只允许图片、文档、音视频等扩展，任何脚本类扩展都要视为高危。</p>
        <p class="u-m0">· <strong>数据库备份</strong>：备份文件过期比没有备份更危险，容易让人误以为有兜底。</p>
    </div>
</div>
