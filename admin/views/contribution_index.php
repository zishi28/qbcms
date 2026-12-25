<?php
/**
 * 投稿审核列表视图
 *
 * 接收变量：
 * @var array $list       投稿列表
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var int   $status     状态筛选：-1全部 0待审核 1已发布
 * @var array $admin      管理员信息
 */

$approved   = (int)input('approved', 0, 'get');
$unapproved = (int)input('unapproved', 0, 'get');
$deleted    = (int)input('deleted', 0, 'get');
$errorMsg   = input('error', '', 'get');

if (!function_exists('contrib_page_url')) {
    function contrib_page_url($page, $status = -1, $pageSize = 0) {
        $params = ['page' => $page];
        if ($status >= 0) $params['status'] = $status;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Contribution', 'index', $params);
    }
}
?>

<?php if (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 审核通过！</strong> 投稿已发布。</div>
<?php endif; ?>
<?php if (!empty($unapproved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong> 投稿已隐藏。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 投稿已删除。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div style="margin-bottom:14px;padding:10px 14px;border-radius:8px;background:#f2f5ff;color:#1a5fd0;font-size:13px;">
    本页只列文章投稿。非文章模型（自定义模型）投稿在「业务工作台」办理：
    <a href="<?php echo admin_url('Business', 'index', ['post' => 1]); ?>" style="color:#1a5fd0;text-decoration:underline;">前往仅看投稿</a>
    。两处办理互不改写状态，文章投稿仍在本页审核与发布。
</div>

<?php if (!empty($health)): ?>
<details class="contrib-health" style="margin-bottom:14px;background:var(--admin-surface);border:1px solid var(--admin-border);border-radius:8px;font-size:13px;">
    <summary style="padding:10px 14px;cursor:pointer;font-weight:600;color:var(--admin-text);">
        投稿链路体检
        <?php $badCount = 0; foreach ($health as $h) { if (empty($h['ok'])) $badCount++; } ?>
        <span style="margin-left:8px;font-weight:400;color:<?php echo $badCount ? 'var(--admin-danger)' : 'var(--admin-primary)'; ?>;">
            <?php echo $badCount ? $badCount . ' 项待修复' : '4 项全部正常'; ?>
        </span>
    </summary>
    <div style="padding:0 14px 12px;">
        <?php foreach ($health as $h): ?>
        <div style="display:flex;align-items:center;gap:8px;padding:7px 0;border-top:1px solid var(--admin-border-light);">
            <span style="color:<?php echo !empty($h['ok']) ? 'var(--admin-primary)' : 'var(--admin-danger)'; ?>;font-weight:700;"><?php echo !empty($h['ok']) ? '✓' : '✗'; ?></span>
            <strong style="color:var(--admin-text);"><?php echo e($h['label']); ?></strong>
            <span style="color:var(--admin-text-muted);"><?php echo e($h['tip']); ?></span>
            <?php if (empty($h['ok'])): ?>
            <a href="<?php echo e($h['url']); ?>" style="margin-left:auto;color:var(--admin-primary);text-decoration:underline;white-space:nowrap;"><?php echo e($h['link']); ?> &raquo;</a>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</details>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>投稿审核</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 篇投稿</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Contribution', 'index'); ?>" class="filter-btn <?php echo $status === -1 ? 'active' : ''; ?>">全部</a>
        <a href="<?php echo admin_url('Contribution', 'index', ['status' => 0]); ?>" class="filter-btn <?php echo $status === 0 ? 'active' : ''; ?>">待审核</a>
        <a href="<?php echo admin_url('Contribution', 'index', ['status' => 1]); ?>" class="filter-btn <?php echo $status === 1 ? 'active' : ''; ?>">已发布</a>
        <label style="font-size:13px;color:var(--admin-text-secondary);margin-left:14px;">每页</label>
        <select class="form-select-inline" onchange="location.href='<?php echo admin_url('Contribution', 'index', ['status' => $status]); ?>&pageSize='+this.value">
            <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
            <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
            <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
            <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
        </select>
    </div>
</div>

<div class="panel">
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th>标题</th>
                    <th style="width: 100px;">栏目</th>
                    <th style="width: 120px;">投稿人</th>
                    <th style="width: 120px;">时间</th>
                    <th style="width: 80px;">状态</th>
                    <th style="width: 160px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; padding: 40px; color: var(--admin-text-muted);">
                        暂无投稿
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <a href="<?php echo article_url($row['id']); ?>" target="_blank" title="<?php echo e($row['title']); ?>">
                                <?php echo e(mb_substr($row['title'], 0, 35)); ?><?php echo mb_strlen($row['title']) > 35 ? '...' : ''; ?>
                            </a>
                        </td>
                        <td style="font-size: 12px;"><?php echo e($row['category_name'] ?: '-'); ?></td>
                        <td>
                            <?php if (!empty($row['member_username'])): ?>
                            <a href="<?php echo admin_url('Member', 'edit', ['id' => $row['member_id']]); ?>" title="编辑该会员">
                                <?php echo e($row['member_display_name'] ?: $row['member_username']); ?>
                            </a>
                            <?php else: ?>
                            <span style="color: var(--admin-text-muted);">会员已删除</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);">
                            <?php echo !empty($row['create_time']) ? date('Y-m-d H:i', $row['create_time']) : '-'; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">已发布</span>
                            <?php else: ?>
                            <span class="badge badge-warning">待审核</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <?php if ($row['status'] == 1): ?>
                            <form method="post" action="<?php echo admin_url('Contribution', 'unapprove', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">隐藏</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Contribution', 'approve', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini btn-success-mini">通过</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Contribution', 'edit', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Contribution', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除这篇投稿吗？');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php if ($page > 1): ?>
    <a href="<?php echo contrib_page_url(1, $status, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo contrib_page_url($page - 1, $status, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo contrib_page_url($i, $status, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo contrib_page_url($page + 1, $status, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo contrib_page_url($totalPages, $status, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }

.filter-btn { display: inline-block; padding: 5px 14px; font-size: 13px; border-radius: 4px; text-decoration: none; margin-left: 6px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.filter-btn:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.filter-btn.active { background: var(--admin-primary); color: var(--admin-surface); border-color: var(--admin-primary); }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }
.badge-warning { background: #fffbe6; color: #fa8c16; }

.btn-mini, .btn-danger-mini, .btn-success-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-success-mini:hover { background: var(--admin-success-bg); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.page-info { margin-left: 12px; font-size: 13px; color: var(--admin-text-muted); }
</style>
