<?php
/**
 * 留言列表视图（增强版：含筛选、回复功能）
 *
 * 接收变量：
 * @var array $list 留言列表
 * @var int $total 总数
 * @var int $totalPages 总页数
 * @var int $page 当前页
 * @var int $pageSize 每页条数
 * @var int $catId 当前筛选类别ID
 * @var string $replyStatus 当前筛选回复状态
 * @var int $status 当前审核状态筛选（-1=全部, 0=待审核, 1=已通过）
 * @var array $categories 留言类别列表
 * @var array $catMap 类别ID=>名称映射
 * @var array $admin 管理员信息
 */

$deleted     = (int)input('deleted', 0, 'get');
$approved    = (int)input('approved', 0, 'get');
$unapproved  = (int)input('unapproved', 0, 'get');
$replied     = (int)input('replied', 0, 'get');
$errorMsg    = input('error', '', 'get');

if (!function_exists('guestbook_page_url')) {
    function guestbook_page_url($page, $catId, $replyStatus, $status = -1, $pageSize = 0) {
        $params = ['page' => $page];
        if ($catId > 0) $params['cat_id'] = $catId;
        if ($replyStatus !== '') $params['reply_status'] = $replyStatus;
        if ($status >= 0) $params['status'] = $status;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Guestbook', 'index', $params);
    }
}
?>

<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> 留言已删除。</div>
<?php endif; ?>
<?php if (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 审核成功！</strong> 留言已通过审核。</div>
<?php endif; ?>
<?php if (!empty($unapproved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong> 留言已隐藏。</div>
<?php endif; ?>
<?php if (!empty($replied)): ?>
<div class="alert alert-success"><strong>✓ 回复成功！</strong> 管理员回复已保存。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>留言管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条留言</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('GuestbookCategory', 'index'); ?>" class="btn btn-secondary">设置</a>
    </div>
</div>

<!-- 筛选器 + 分页条数 -->
<div class="panel" style="margin-bottom: 12px;">
    <div class="panel-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <form method="get" action="" class="filter-bar">
            <input type="hidden" name="c" value="Guestbook">
            <input type="hidden" name="a" value="index">
            <div class="filter-group">
                <label>留言类别</label>
                <select name="cat_id" onchange="this.form.submit()">
                    <option value="0" <?php echo $catId === 0 ? 'selected' : ''; ?>>全部类别</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo (int)$cat['id']; ?>" <?php echo $catId === (int)$cat['id'] ? 'selected' : ''; ?>><?php echo e($cat['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>回复状态</label>
                <select name="reply_status" onchange="this.form.submit()">
                    <option value="" <?php echo $replyStatus === '' ? 'selected' : ''; ?>>全部</option>
                    <option value="replied" <?php echo $replyStatus === 'replied' ? 'selected' : ''; ?>>已回复</option>
                    <option value="unreplied" <?php echo $replyStatus === 'unreplied' ? 'selected' : ''; ?>>未回复</option>
                </select>
            </div>
            <div class="filter-group">
                <label>审核状态</label>
                <select name="status" onchange="this.form.submit()">
                    <option value="-1" <?php echo $status === -1 ? 'selected' : ''; ?>>全部</option>
                    <option value="0" <?php echo $status === 0 ? 'selected' : ''; ?>>待审核</option>
                    <option value="1" <?php echo $status === 1 ? 'selected' : ''; ?>>已通过</option>
                </select>
            </div>

        </form>
        <?php echo admin_page_size($pageSize, admin_url("Guestbook","index",["cat_id"=>(int)$catId,"reply_status"=>$replyStatus,"status"=>(int)$status]), [], false); ?>
    </div>
</div>

<!-- 留言表格 -->
<div class="panel">
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Guestbook', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
        <form method="post" action="<?php echo admin_url('Guestbook', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '审核通过');">
            <input type="hidden" name="ids" id="batchApproveIds" value="">
            <input type="hidden" name="status" value="1">
            <button type="submit" class="btn-batch btn-batch-show">批量通过</button>
        </form>
        <form method="post" action="<?php echo admin_url('Guestbook', 'batchStatus'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '隐藏');">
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
                    <th class="w-90">类别</th>
                    <th class="w-90">昵称</th>
                    <th class="w-90">会员</th>
                    <th>内容</th>
                    <th class="w-120">回复</th>
                    <th class="w-80">私密</th>
                    <th class="w-150">时间</th>
                    <th class="w-80">状态</th>
                    <th class="w-180">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <?php echo admin_empty_row(11, '暂无留言'); ?>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                <tr>
                    <td class="u-center"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                    <td class="u-center"><?php echo (int)$row['id']; ?></td>
                    <td class="u-fs-12 u-secondary">
                            <?php echo !empty($row['category_id']) && isset($catMap[(int)$row['category_id']]) ? e($catMap[(int)$row['category_id']]) : '<span style="color:#ccc;">未分类</span>'; ?>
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
                        <td>
                            <?php if (!empty($row['is_private'])): ?>
                            <span class="badge badge-private">私密</span>
                            <?php else: ?>
                            <span class="badge badge-muted">公开</span>
                            <?php endif; ?>
                        </td>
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
                            <form method="post" action="<?php echo admin_url('Guestbook', 'unapprove', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">隐藏</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Guestbook', 'approve', ['id' => $row['id']]); ?>" style="display:inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">通过</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?php echo admin_url('Guestbook', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除这条留言吗？');">删除</a>
                        </td>
                    </tr>
                    <!-- 内联回复表单 -->
                    <tr id="reply-row-<?php echo (int)$row['id']; ?>" style="display:none;background:#f7f9fc;">
                        <td colspan="10" style="padding: 16px 20px;">
                            <form method="post" action="<?php echo admin_url('Guestbook', 'reply', ['id' => $row['id']]); ?>" class="reply-form">
                                <div class="reply-form-header">
                                    <strong>管理员回复</strong>
                                    <?php if (!empty($row['reply_time'])): ?>
                                    <?php
                                        $replyEdited = !empty($row['reply_update_time']) && (int)$row['reply_update_time'] > (int)$row['reply_time'];
                                        $replyMeta = '首次回复：' . date('Y-m-d H:i', $row['reply_time']);
                                        if ($replyEdited) {
                                            $replyMeta .= ' · 最后修改：' . date('Y-m-d H:i', $row['reply_update_time']);
                                        }
                                    ?>
                                    <span class="u-muted u-fs-12"><?php echo $replyMeta; ?></span>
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

<?php echo admin_pagination($page, $totalPages, function ($p) use ($catId, $replyStatus, $status, $pageSize) { return guestbook_page_url($p, $catId, $replyStatus, $status, $pageSize); }); ?>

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

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }

.filter-bar { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
.filter-group { display: flex; flex-direction: column; gap: 4px; }
.filter-group label { font-size: 12px; color: var(--admin-text-secondary); }
.filter-group select { padding: 6px 10px; border: 1px solid var(--admin-border-light); border-radius: 4px; font-size: 14px; min-width: 120px; }
.filter-group select:focus { border-color: #1a73e8; outline: none; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }
.badge-private { background: #fff2e8; color: #fa8c16; }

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

/* 批量操作 */
.batch-bar .label { font-size: 13px; color: var(--admin-text-secondary); margin-right: 4px; }
.batch-form { margin: 0; }
</style>

<script>
(function(){

    window.confirmBatch = function(form, actionText) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) { alert('请先勾选要操作的记录'); return false; }
        return confirm('确定' + actionText + '选中的 ' + ids.split(',').length + ' 条记录吗？');
    };
})();
</script>
