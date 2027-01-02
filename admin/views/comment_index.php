<?php
/**
 * 评论列表视图（含审核、管理员回复）
 *
 * 接收变量：
 * @var array $list 评论列表
 * @var int $total 总数
 * @var int $totalPages 总页数
 * @var int $page 当前页
 * @var int $pageSize 每页条数
 * @var array $admin 管理员信息
 */

$deleted     = (int)input('deleted', 0, 'get');
$approved    = (int)input('approved', 0, 'get');
$unapproved  = (int)input('unapproved', 0, 'get');
$replied     = (int)input('replied', 0, 'get');
$errorMsg    = input('error', '', 'get');

if (!function_exists('comment_page_url')) {
    function comment_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        $status = (int)input('status', -1, 'get');
        if ($status >= 0) $params['status'] = $status;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Comment', 'index', $params);
    }
}
?>

<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 评论已删除。</div>
<?php endif; ?>
<?php if (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 审核成功！</strong> 评论已通过审核。</div>
<?php endif; ?>
<?php if (!empty($unapproved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong> 评论已隐藏。</div>
<?php endif; ?>
<?php if (!empty($replied)): ?>
<div class="alert alert-success"><strong>✓ 回复成功！</strong> 管理员回复已保存。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>评论管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条评论</p>
    </div>
</div>

<!-- 状态筛选 + 分页条数 -->
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:12px;">
    <div class="filter-tabs">
        <a href="<?php echo admin_url('Comment'); ?>" class="filter-tab <?php echo ($status ?? -1) < 0 ? 'active' : ''; ?>">全部</a>
        <a href="<?php echo admin_url('Comment', 'index', ['status' => 0]); ?>" class="filter-tab <?php echo ($status ?? -1) === 0 ? 'active' : ''; ?>">待审核</a>
        <a href="<?php echo admin_url('Comment', 'index', ['status' => 1]); ?>" class="filter-tab <?php echo ($status ?? -1) === 1 ? 'active' : ''; ?>">已通过</a>
    </div>
    <?php echo admin_page_size($pageSize, admin_url('Comment', 'index', ['status' => (int)($status ?? -1)]), [], false); ?>
</div>

<!-- 评论表格 -->
<div class="panel">
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Comment', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
        <form method="post" action="<?php echo admin_url('Comment', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '审核通过');">
            <input type="hidden" name="ids" id="batchApproveIds" value="">
            <input type="hidden" name="status" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量通过</button>
        </form>
        <form method="post" action="<?php echo admin_url('Comment', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '隐藏');">
            <input type="hidden" name="ids" id="batchHideIds" value="">
            <input type="hidden" name="status" value="0">
            <button type="submit" class="btn-batch btn-batch-hide">批量隐藏</button>
        </form>
    </div>
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th class="w-50">ID</th>
                    <th class="w-180">标题</th>
                    <th class="w-90">模型</th>
                    <th class="w-100">昵称</th>
                    <th class="w-100">会员</th>
                    <th>内容</th>
                    <th class="w-90">回复</th>
                    <th class="w-120">IP</th>
                    <th class="w-100">邮箱</th>
                    <th class="w-150">时间</th>
                    <th class="w-80">状态</th>
                    <th class="w-200">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <?php echo admin_empty_row(13, '暂无评论'); ?>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                <tr>
                    <td class="u-center"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                    <td class="u-center"><?php echo (int)$row['id']; ?></td>
                        <?php $target = (isset($row['target']) && is_array($row['target'])) ? $row['target'] : null; ?>
                        <td>
                            <?php if ($target && !empty($target['resolved']) && !empty($target['url'])): ?>
                            <a href="<?php echo e($target['url']); ?>" target="_blank" title="<?php echo e($target['title']); ?>">
                                <?php echo e(mb_substr($target['title'], 0, 25)); ?><?php echo mb_strlen($target['title']) > 25 ? '...' : ''; ?>
                            </a>
                            <?php else: ?>
                            <span class="u-muted"><?php echo e($target ? $target['title'] : '内容已删除或不可解析'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="u-fs-12 u-secondary">
                            <?php
                            $modelLabel = (string)($row['target_model_label'] ?? '—');
                            $modelUrl   = (string)($row['target_model_url'] ?? '');
                            ?>
                            <?php if ($modelUrl !== ''): ?>
                            <a href="<?php echo e($modelUrl); ?>" target="_blank" title="查看「<?php echo e($modelLabel); ?>」的内容列表"><?php echo e($modelLabel); ?></a>
                            <?php elseif ($modelLabel === '不可归属'): ?>
                            <span class="u-muted" title="无法归属到现有内容模型：该评论提交时未记录模型标识，或对应模型已不存在"><?php echo e($modelLabel); ?></span>
                            <?php else: ?>
                            <?php echo e($modelLabel); ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo e($row['author']); ?></td>
                        <td class="u-fs-12">
                            <?php if (!empty($row['member_id']) && !empty($row['member_username'])): ?>
                            <a href="<?php echo admin_url('Member', 'edit', ['id' => $row['member_id']]); ?>" title="编辑该会员">
                                <?php echo e($row['member_display_name'] ?: $row['member_username']); ?>
                            </a>
                            <?php else: ?>
                            <span style="color: #ccc;">游客</span>
                            <?php endif; ?>
                        </td>
                        <td class="u-fs-13 u-secondary">
                            <?php echo e(mb_substr($row['content'], 0, 60)); ?><?php echo mb_strlen($row['content']) > 60 ? '...' : ''; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['reply'])): ?>
                            <span class="badge badge-success" title="<?php echo e(mb_substr($row['reply'], 0, 100)); ?>">已回复</span>
                            <?php else: ?>
                            <span class="badge badge-muted">未回复</span>
                            <?php endif; ?>
                        </td>
                        <td class="u-fs-12 u-muted"><?php echo e($row['ip']); ?></td>
                        <td class="u-fs-12 u-muted"><?php echo e($row['email'] ?: '-'); ?></td>
                        <td class="u-fs-12 u-muted">
                            <?php echo !empty($row['create_time']) ? date('Y-m-d H:i', $row['create_time']) : '-'; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">已通过</span>
                            <?php else: ?>
                            <span class="badge badge-muted">隐藏</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <a href="javascript:void(0)" onclick="toggleReplyForm(<?php echo (int)$row['id']; ?>)" class="btn-mini"><?php echo !empty($row['reply']) ? '修改回复' : '回复'; ?></a>
                            <?php if ($row['status'] == 1): ?>
                            <form method="post" action="<?php echo admin_url('Comment', 'unapprove', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">隐藏</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Comment', 'approve', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">通过</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Comment', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除这条评论吗？');">删除</a>
                        </td>
                    </tr>
                    <!-- 内联回复表单 -->
                    <tr id="reply-row-<?php echo (int)$row['id']; ?>" style="display:none;background:#f7f9fc;">
                        <td colspan="13" style="padding: 16px 20px;">
                            <form method="post" action="<?php echo admin_url('Comment', 'reply', ['id' => $row['id']]); ?>" class="reply-form">
                                <div class="reply-form-header">
                                    <strong>管理员回复</strong>
                                    <?php if (!empty($row['reply_time'])): ?>
                                    <?php
                                        $replyEdited = !empty($row['reply_update_time']) && (int)$row['reply_update_time'] > (int)$row['reply_time'];
                                        $replyMeta = '首次回复：' . date('Y-m-d H:i', $row['reply_time']);
                                        if ($replyEdited) {
                                            $replyMeta .= ' · 最后修改：' . date('Y-m-d H:i', $row['reply_update_time']);
                                        }
                                        if (!empty($row['reply_admin'])) {
                                            $replyMeta .= ' · ' . $row['reply_admin'];
                                        }
                                    ?>
                                    <span class="u-muted u-fs-12"><?php echo e($replyMeta); ?></span>
                                    <?php endif; ?>
                                </div>
                                <textarea name="reply" rows="3" placeholder="请输入回复内容..." required maxlength="2000"><?php echo !empty($row['reply']) ? e($row['reply']) : ''; ?></textarea>
                                <div class="reply-form-actions">
                                    <button type="submit" class="btn btn-sm" style="background:#1a73e8;">保存回复</button>
                                    <a href="javascript:void(0)" onclick="toggleReplyForm(<?php echo (int)$row['id']; ?>)" class="btn btn-sm" style="background:var(--admin-text-muted);text-decoration:none;">取消</a>
                                </div>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->

<?php echo admin_pagination($page, $totalPages, function ($p) use ($pageSize) { return comment_page_url($p, $pageSize); }); ?>

<script>
function toggleReplyForm(id) {
    var row = document.getElementById('reply-row-' + id);
    if (row) {
        row.style.display = row.style.display === 'none' ? 'table-row' : 'none';
    }
}
</script>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }

.filter-tabs { display: flex; gap: 0; margin-bottom: 16px; border-bottom: 2px solid #e2e8f0; }
.filter-tab { padding: 8px 18px; font-size: 13px; color: var(--admin-text-secondary); text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -2px; }
.filter-tab.active { color: var(--admin-primary); border-bottom-color: var(--admin-primary); font-weight: 500; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }

.reply-form { display: flex; flex-direction: column; gap: 10px; }
.reply-form-header { display: flex; gap: 12px; align-items: center; font-size: 14px; }
.reply-form textarea { width: 100%; padding: 10px 12px; border: 1px solid var(--admin-border-light); border-radius: 4px; font-size: 14px; resize: vertical; font-family: inherit; }
.reply-form textarea:focus { border-color: #1a73e8; outline: none; }
.reply-form-actions { display: flex; gap: 8px; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.page-info { margin-left: 12px; font-size: 13px; color: var(--admin-text-muted); }

/* 批量操作栏 */
.btn-success { background: #52c41a; border-color: #389e0d; color: var(--admin-surface); }
</style>

<script>
(function() {

    window.confirmBatch = function(form, actionName) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) {
            alert('请先选择要操作的条目');
            return false;
        }
        return confirm('确定' + actionName + '选中的 ' + ids.split(',').length + ' 项吗？');
    };
})();
</script>