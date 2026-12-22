<?php
/**
 * 会员列表视图
 *
 * 接收变量：
 * @var array $list       会员列表
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var array $admin      管理员信息
 */

$created  = (int)input('created', 0, 'get');
$updated  = (int)input('updated', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$batchCats = (int)input('batchcats', -1, 'get');
$batchMsg = input('batchmsg', '', 'get');
$errorMsg = input('error', '', 'get');

// v1.12.0：批量补录栏目用的可投稿栏目清单
$postableCatsForBatch = [];
try {
    $catModelForBatch = new \model\CategoryModel();
    $allCats = $catModelForBatch->findAll('*', 'status = 1', [], 'sort_order ASC, id ASC');
    $allowsPost = function ($model) {
        try { return \qbcms\Core\ModelRegistry::instance()->allowsMemberPost((string)$model); }
        catch (\Throwable $e) { return ((string)$model === 'article'); }
    };
    foreach ($allCats as $c) {
        if ((int)($c['member_post'] ?? 0) === 1 && $allowsPost(strtolower(trim((string)($c['model'] ?? 'article'))))) {
            $postableCatsForBatch[] = $c;
        }
    }
} catch (\Throwable $e) {
    $postableCatsForBatch = [];
}

if (!function_exists('member_page_url')) {
    function member_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Member', 'index', $params);
    }
}
?>

<?php if (!empty($created)): ?>
<div class="alert alert-success"><strong>✓ 创建成功！</strong> 会员已添加。</div>
<?php endif; ?>
<?php if (!empty($updated)): ?>
<div class="alert alert-success"><strong>✓ 更新成功！</strong> 会员资料已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong> <?php echo $deleted > 1 ? ('已删除 ' . (int)$deleted . ' 名会员。') : '会员已删除。'; ?></div>
<?php elseif (isset($_GET['deleted']) && (int)$_GET['deleted'] === 0): ?>
<div class="alert" style="background:#fff8e6;border:1px solid #f0d59a;color:#7a5b12;">所选会员已不存在，本次未删除任何会员。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>
<?php if ($batchCats >= 0): ?>
<div class="alert alert-success"><strong>✓</strong> <?php echo e($batchMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>会员管理</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 名会员</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Member', 'create'); ?>" class="btn-primary">+ 添加会员</a>
    </div>
</div>

<div style="display:flex;justify-content:flex-end;align-items:center;gap:4px;font-size:13px;color:var(--admin-text-secondary);margin-bottom:12px;">
    <label style="font-size:13px;color:var(--admin-text-secondary);">每页</label>
    <select class="form-select-inline" onchange="location.href='<?php echo admin_url("Member","index"); ?>&pageSize='+this.value">
        <option value="10" <?php echo $pageSize==10?'selected':''; ?>>10</option>
        <option value="20" <?php echo $pageSize==20?'selected':''; ?>>20</option>
        <option value="50" <?php echo $pageSize==50?'selected':''; ?>>50</option>
        <option value="100" <?php echo $pageSize==100?'selected':''; ?>>100</option>
    </select>
    <label style="font-size:13px;color:var(--admin-text-secondary);">条</label>
</div>

<div class="panel">
    <!-- 批量操作栏：与文章/内容列表同款，勾选会员后显示；追加栏目与删除各用独立 form -->
    <div class="batch-bar" id="memberBatchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="memberBatchCount">0</strong> 名会员</span>
        <?php if (!empty($postableCatsForBatch)): ?>
        <form method="post" action="<?php echo admin_url('Member', 'batchSetCategories'); ?>" class="batch-form" id="memberCatForm" onsubmit="return cmBatchConfirm(this);">
            <input type="hidden" name="ids" id="memberCatIds" value="">
            <div class="batch-cat-picker" id="batchCatPicker">
                <button type="button" class="btn-batch-ghost" id="batchCatBtn" onclick="bcpToggle(event)">
                    选择栏目<span class="bcp-badge" id="batchCatCount">0</span>
                </button>
                <div class="batch-cat-panel" id="batchCatPanel">
                    <div class="bcp-head">
                        <input type="text" class="bcp-search" id="bcpSearch" placeholder="搜索栏目…" oninput="bcpFilter()" autocomplete="off">
                        <label class="bcp-all"><input type="checkbox" id="bcpAll" onchange="bcpToggleAll(this)"> 全选</label>
                    </div>
                    <div class="bcp-list" id="bcpList">
                        <?php foreach ($postableCatsForBatch as $c): ?>
                        <label class="bcp-item">
                            <input type="checkbox" name="batch_cats[]" value="<?php echo (int)$c['id']; ?>">
                            <span><?php echo e($c['name']); ?></span>
                        </label>
                        <?php endforeach; ?>
                        <div class="bcp-empty" id="bcpEmpty" style="display:none;">无匹配栏目</div>
                    </div>
                    <div class="bcp-foot">
                        <span>已选 <b id="bcpSelCount">0</b> 个栏目</span>
                        <button type="button" class="btn-batch-ghost" onclick="bcpClose()">完成</button>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn-batch">追加投稿栏目</button>
        </form>
        <?php endif; ?>
        <span class="batch-sep" aria-hidden="true"></span>
        <form method="post" action="<?php echo admin_url('Member', 'batchDelete'); ?>" class="batch-form batch-form-delete" onsubmit="return cmBatchDeleteConfirm(this);">
            <input type="hidden" name="ids" id="memberDelIds" value="">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
    </div>
    <div class="panel-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 36px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th style="width: 50px;">ID</th>
                    <th style="width: 50px;">头像</th>
                    <th style="width: 120px;">用户名</th>
                    <th style="width: 120px;">显示名</th>
                    <th style="width: 100px;">角色</th>
                    <th style="width: 100px;">邮箱</th>
                    <th style="width: 100px;">电话</th>
                    <th style="width: 100px;">QQ</th>
                    <th style="width: 100px;">微信</th>
                    <th style="width: 60px;">性别</th>
                    <th style="width: 80px;">投稿权限</th>
                    <th style="width: 100px;">状态</th>
                    <th style="width: 150px;">注册时间</th>
                    <th style="width: 150px;">最后登录</th>
                    <th style="width: 140px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <tr>
                    <td colspan="17" style="text-align: center; padding: 40px; color: var(--admin-text-muted);">
                        暂无会员，点击「添加会员」创建
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td style="text-align: center;"><input type="checkbox" class="row-check" value="<?php echo (int)$row['id']; ?>"></td>
                        <td style="text-align: center;"><?php echo (int)$row['id']; ?></td>
                        <td style="text-align: center;">
                            <?php if (!empty($row['avatar'])): ?>
                            <img src="<?php echo e($row['avatar']); ?>" alt="头像" style="width:32px; height:32px; border-radius:50%; object-fit:cover;">
                            <?php else: ?>
                            <div style="width:32px; height:32px; border-radius:50%; background:var(--admin-border); display:inline-flex; align-items:center; justify-content:center; color:var(--admin-text-muted); font-size:14px;">
                                <?php echo e(mb_substr($row['display_name'] ?: $row['username'], 0, 1)); ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td><strong><?php echo e($row['username']); ?></strong></td>
                        <td><?php echo e($row['display_name']); ?></td>
                        <td>
                            <?php if (!empty($row['role_name'])): ?>
                            <span class="badge badge-info"><?php echo e($row['role_name']); ?></span>
                            <?php else: ?>
                            <span class="badge badge-muted">未分配</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);"><?php echo e($row['email'] ?: '-'); ?></td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);"><?php echo e($row['phone'] ?: '-'); ?></td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);"><?php echo e($row['qq'] ?: '-'); ?></td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);"><?php echo e($row['wechat'] ?: '-'); ?></td>
                        <td style="text-align: center; font-size: 12px;">
                            <?php
                            $genderLabels = [0 => '保密', 1 => '男', 2 => '女'];
                            echo e($genderLabels[(int)$row['gender']] ?? '保密');
                            ?>
                        </td>
                        <td style="text-align: center;">
                            <?php if ((int)$row['category_count'] > 0): ?>
                            <span class="badge badge-success"><?php echo (int)$row['category_count']; ?> 个栏目</span>
                            <?php else: ?>
                            <span class="badge badge-muted">无</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['status'] == 1): ?>
                            <span class="badge badge-success">正常</span>
                            <?php else: ?>
                            <span class="badge badge-danger">禁用</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);">
                            <?php echo !empty($row['reg_time']) ? date('Y-m-d H:i', $row['reg_time']) : '-'; ?>
                        </td>
                        <td style="font-size: 12px; color: var(--admin-text-muted);">
                            <?php echo !empty($row['login_time']) ? date('Y-m-d H:i', $row['login_time']) : '从未登录'; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Member', 'edit', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Member', 'delete', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除会员「<?php echo e($row['username']); ?>」吗？\n该会员的投稿、评论、留言记录会保留但不再关联会员。');">删除</a>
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
    <a href="<?php echo member_page_url(1, $pageSize); ?>" class="page-link">首页</a>
    <a href="<?php echo member_page_url($page - 1, $pageSize); ?>" class="page-link">上一页</a>
    <?php endif; ?>

    <?php
    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++):
    ?>
    <a href="<?php echo member_page_url($i, $pageSize); ?>"
       class="page-link <?php echo $i === $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
    <a href="<?php echo member_page_url($page + 1, $pageSize); ?>" class="page-link">下一页</a>
    <a href="<?php echo member_page_url($totalPages, $pageSize); ?>" class="page-link">末页</a>
    <?php endif; ?>
    <span class="page-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页</span>
</div>
<?php endif; ?>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; text-decoration: none; background: var(--admin-primary); color: var(--admin-surface); }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

/* 不设 overflow:hidden：批量栏的栏目浮层需向下溢出 panel 显示 */
.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }
.badge-danger { background: var(--admin-danger-bg); color: #ff4d4f; }
.badge-info { background: var(--admin-info-bg); color: #1890ff; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.page-info { margin-left: 12px; font-size: 13px; color: var(--admin-text-muted); }

/* 批量栏复用 admin.css 公共 .batch-bar/.batch-count/.btn-batch/.btn-batch-delete，
   这里只补会员列表专属布局：动作 form 内联、常规与危险操作分隔、删除按钮靠右 */
.batch-bar .batch-form { display: inline-flex; align-items: center; gap: 8px; }
.batch-bar .batch-form-delete { margin-left: auto; }
.batch-bar .batch-count strong { color: var(--admin-primary); }
.batch-sep { display: inline-block; width: 1px; height: 20px; background: #e2e8f0; flex: none; }
@media (max-width: 800px) {
    .batch-bar .batch-form-delete { margin-left: 0; }
    .batch-sep { display: none; }
}

/* 批量追加栏目：按钮 + 浮层多选，栏目再多工具栏也保持一行 */
.batch-cat-picker { position: relative; }
.btn-batch-ghost { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; font-size: 13px; border: 1px solid var(--admin-border-light); border-radius: 4px; background: var(--admin-surface); color: var(--admin-text-secondary); cursor: pointer; }
.btn-batch-ghost:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.bcp-badge { display: inline-block; min-width: 18px; padding: 0 5px; border-radius: 10px; background: var(--admin-primary); color: var(--admin-surface); font-size: 11px; line-height: 18px; text-align: center; }
.batch-cat-panel { display: none; position: absolute; top: calc(100% + 6px); left: 0; z-index: 100; width: 280px; background: var(--admin-surface); border: 1px solid #e2e8f0; border-radius: 6px; box-shadow: 0 6px 20px rgba(0,0,0,.12); overflow: hidden; }
.bcp-head { display: flex; align-items: center; gap: 8px; padding: 10px; border-bottom: 1px solid var(--admin-surface-alt); }
.bcp-search { flex: 1; min-width: 0; padding: 6px 8px; font-size: 13px; border: 1px solid var(--admin-border-light); border-radius: 4px; outline: none; }
.bcp-search:focus { border-color: var(--admin-primary); }
.bcp-all { display: flex; align-items: center; gap: 4px; font-size: 12px; color: var(--admin-text-secondary); white-space: nowrap; cursor: pointer; }
.bcp-list { max-height: 240px; overflow-y: auto; padding: 6px 0; }
.bcp-item { display: flex; align-items: center; gap: 8px; padding: 6px 12px; font-size: 13px; color: var(--admin-text); cursor: pointer; }
.bcp-item:hover { background: #f7f9fc; }
.bcp-item input { flex: none; }
.bcp-item span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bcp-empty { padding: 18px; text-align: center; font-size: 13px; color: var(--admin-text-muted); }
.bcp-foot { display: flex; align-items: center; justify-content: space-between; padding: 8px 10px; border-top: 1px solid var(--admin-surface-alt); font-size: 12px; color: var(--admin-text-secondary); background: var(--admin-surface-alt); }
.bcp-foot b { color: var(--admin-primary); }
.bcp-foot .btn-batch-ghost { padding: 4px 10px; font-size: 12px; }
</style>

<script>
// ===== 勾选联动：同步 ids 到两个批量 form、更新计数、显隐批量栏 =====
(function () {
    var checkAll = document.getElementById('checkAll');
    var rowChecks = document.querySelectorAll('.row-check');
    var bar = document.getElementById('memberBatchBar');
    var count = document.getElementById('memberBatchCount');
    var catIds = document.getElementById('memberCatIds');
    var delIds = document.getElementById('memberDelIds');

    function updateBatch() {
        var checked = [];
        rowChecks.forEach(function (cb) { if (cb.checked) checked.push(cb.value); });
        var ids = checked.join(',');
        if (catIds) catIds.value = ids;
        if (delIds) delIds.value = ids;
        if (count) count.textContent = checked.length;
        if (bar) bar.style.display = checked.length > 0 ? 'flex' : 'none';
        if (checkAll) {
            checkAll.checked = rowChecks.length > 0 && checked.length === rowChecks.length;
            checkAll.indeterminate = checked.length > 0 && checked.length < rowChecks.length;
        }
    }

    if (checkAll) checkAll.addEventListener('change', function () {
        rowChecks.forEach(function (cb) { cb.checked = checkAll.checked; });
        updateBatch();
    });
    rowChecks.forEach(function (cb) { cb.addEventListener('change', updateBatch); });
    updateBatch();
})();

// ===== 批量追加栏目：浮层多选器 =====
function bcpToggle(e) {
    e.stopPropagation();
    var panel = document.getElementById('batchCatPanel');
    var open = panel.style.display !== 'block';
    panel.style.display = open ? 'block' : 'none';
    if (open) document.getElementById('bcpSearch').focus();
}
function bcpClose() {
    document.getElementById('batchCatPanel').style.display = 'none';
}
function bcpVisibleBoxes() {
    var boxes = [];
    document.querySelectorAll('#bcpList .bcp-item').forEach(function (it) {
        if (it.style.display !== 'none') boxes.push(it.querySelector('input'));
    });
    return boxes;
}
function bcpFilter() {
    var q = (document.getElementById('bcpSearch').value || '').trim().toLowerCase();
    var shown = 0;
    document.querySelectorAll('#bcpList .bcp-item').forEach(function (it) {
        var hit = it.textContent.toLowerCase().indexOf(q) !== -1;
        it.style.display = hit ? '' : 'none';
        if (hit) shown++;
    });
    document.getElementById('bcpEmpty').style.display = shown ? 'none' : '';
    bcpSyncAll();
}
function bcpSyncAll() {
    var boxes = bcpVisibleBoxes();
    var all = boxes.length > 0;
    boxes.forEach(function (b) { if (!b.checked) all = false; });
    document.getElementById('bcpAll').checked = all;
}
function bcpToggleAll(master) {
    bcpVisibleBoxes().forEach(function (b) { b.checked = master.checked; });
    bcpSyncCount();
}
function bcpSyncCount() {
    var n = document.querySelectorAll('#bcpList input[name="batch_cats[]"]:checked').length;
    document.getElementById('batchCatCount').textContent = n;
    document.getElementById('bcpSelCount').textContent = n;
    bcpSyncAll();
}
// ===== 追加投稿栏目：提交校验 =====
window.cmBatchConfirm = function (form) {
    var ids = form.querySelector('input[name="ids"]').value;
    if (!ids) { alert('请先勾选会员'); return false; }
    var cats = document.querySelectorAll('#bcpList input[name="batch_cats[]"]:checked');
    if (!cats.length) { alert('请点击「选择栏目」勾选要追加的栏目'); return false; }
    return confirm('确定为勾选的 ' + ids.split(',').length + ' 名会员追加 ' + cats.length + ' 个栏目吗？（追加，不覆盖已有授权）');
};

// ===== 批量删除：危险操作，二次确认 =====
window.cmBatchDeleteConfirm = function (form) {
    var ids = form.querySelector('input[name="ids"]').value;
    if (!ids) { alert('请先勾选会员'); return false; }
    return confirm('确定删除选中的 ' + ids.split(',').length + ' 名会员吗？\n\n该操作不可恢复；会员的投稿、评论、留言记录会保留但不再关联会员。');
};
(function () {
    var picker = document.getElementById('batchCatPicker');
    if (!picker) return; // 无可投稿栏目时不渲染浮层，跳过绑定
    document.addEventListener('click', function (e) {
        if (!picker.contains(e.target)) bcpClose();
    });
    document.getElementById('bcpList').addEventListener('change', bcpSyncCount);
    bcpSyncCount();
})();
</script>
