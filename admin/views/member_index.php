<?php
/**
 * 会员列表视图
 *
 * 接收变量：
 * @var array $list 会员列表
 * @var int $total 总数
 * @var int $totalPages 总页数
 * @var int $page 当前页
 * @var int $pageSize 每页条数
 * @var array $admin 管理员信息
 */

$created  = (int)input('created', 0, 'get');
$updated  = (int)input('updated', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$batchCats = (int)input('batchcats', -1, 'get');
$batchMsg = input('batchmsg', '', 'get');
$errorMsg = input('error', '', 'get');

// 批量补录栏目用的可投稿栏目清单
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
        $status = (string)input('status', 'all', 'get');
        if ($status !== '' && $status !== 'all') $params['status'] = $status;
        $kw = trim((string)input('keyword', '', 'get'));
        if ($kw !== '') $params['keyword'] = $kw;
        return admin_url('Member', 'index', $params);
    }
}

// 「每页」下拉切换时保留当前筛选条件
if (!isset($filterQuery)) {
    $filterQuery = admin_url('Member', 'index', array_filter([
        'status'  => ($statusFilter ?? 'all') === 'all' ? '' : $statusFilter,
        'keyword' => trim((string)input('keyword', '', 'get')),
    ], function ($v) { return $v !== '' && $v !== null; }));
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
<div class="alert alert-warning">所选会员已不存在，本次未删除任何会员。</div>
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
        <p class="page-desc">
            共 <?php echo (int)$total; ?> 名会员<?php echo $statusFilter === 'all' ? '' : '（已筛选）'; ?>
            <?php if (!empty($pendingTotal)): ?>
                · <a href="<?php echo admin_url('Member', 'index', ['status' => 'pending']); ?>" style="color:#ad6800;">待审核 <?php echo (int)$pendingTotal; ?> 名</a>
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Member', 'create'); ?>" class="btn-primary">+ 添加会员</a>
    </div>
</div>

<!-- 筛选栏（与文章/链接/留言列表同一套 .filter-bar 结构，样式取 admin.css） -->
<div class="filter-bar">
    <form method="get" action="./index.php">
        <input type="hidden" name="c" value="Member">
        <input type="hidden" name="a" value="index">
        <input type="hidden" name="pageSize" value="<?php echo (int)$pageSize; ?>">
        <select name="status" class="form-select-inline">
            <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>全部状态</option>
            <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>待审核</option>
            <option value="normal" <?php echo $statusFilter === 'normal' ? 'selected' : ''; ?>>正常</option>
            <option value="disabled" <?php echo $statusFilter === 'disabled' ? 'selected' : ''; ?>>禁用</option>
        </select>
        <input type="text" name="keyword" value="<?php echo e($keyword ?? ''); ?>" class="search-input" placeholder="用户名 / 手机号 / 邮箱">
        <button type="submit" class="btn btn-secondary">筛选</button>
        <?php if ($statusFilter !== 'all' || !empty($keyword)): ?>
        <a href="<?php echo admin_url('Member', 'index'); ?>" class="btn btn-link">重置</a>
        <?php endif; ?>
    </form>
    <?php echo admin_page_size($pageSize, $filterQuery, [], false); ?>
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
        <form method="post" action="<?php echo admin_url('Member', 'batchApprove'); ?>" class="batch-form" onsubmit="return cmBatchApproveConfirm(this);">
            <input type="hidden" name="ids" id="memberApproveIds" value="">
            <button type="submit" class="btn-batch">批量通过审核</button>
        </form>
        <form method="post" action="<?php echo admin_url('Member', 'batchDelete'); ?>" class="batch-form batch-form-delete" onsubmit="return cmBatchDeleteConfirm(this);">
            <input type="hidden" name="ids" id="memberDelIds" value="">
            <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
    </div>
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 36px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th class="w-50">ID</th>
                    <th class="w-50">头像</th>
                    <th class="w-120">用户名</th>
                    <th class="w-120">显示名</th>
                    <th class="w-100">角色</th>
                    <th class="w-100">邮箱</th>
                    <th class="w-100">电话</th>
                    <th class="w-100">QQ</th>
                    <th class="w-100">微信</th>
                    <th class="w-60">性别</th>
                    <th class="w-80">投稿权限</th>
                    <th class="w-100">状态</th>
                    <th class="w-150">注册时间</th>
                    <th class="w-150">最后登录</th>
                    <th class="w-140">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <?php echo admin_empty_row(17, '暂无会员，点击「添加会员」创建'); ?>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td class="u-center"><input type="checkbox" class="row-check" value="<?php echo (int)$row['id']; ?>"></td>
                        <td class="u-center"><?php echo (int)$row['id']; ?></td>
                        <td class="u-center">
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
                        <td class="u-fs-12 u-muted"><?php echo e($row['email'] ?: '-'); ?></td>
                        <td class="u-fs-12 u-muted"><?php echo e($row['phone'] ?: '-'); ?></td>
                        <td class="u-fs-12 u-muted"><?php echo e($row['qq'] ?: '-'); ?></td>
                        <td class="u-fs-12 u-muted"><?php echo e($row['wechat'] ?: '-'); ?></td>
                        <td class="u-center u-fs-12">
                            <?php
                            $genderLabels = [0 => '保密', 1 => '男', 2 => '女'];
                            echo e($genderLabels[(int)$row['gender']] ?? '保密');
                            ?>
                        </td>
                        <td class="u-center">
                            <?php if ((int)$row['category_count'] > 0): ?>
                            <span class="badge badge-success"><?php echo (int)$row['category_count']; ?> 个栏目</span>
                            <?php else: ?>
                            <span class="badge badge-muted">无</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int)$row['status'] === 1): ?>
                            <span class="badge badge-success">正常</span>
                            <?php elseif ((int)$row['status'] === 2): ?>
                            <span class="badge" style="background:#fff4e5;color:#b26a00;border:1px solid #f0d59a;">待审核</span>
                            <?php else: ?>
                            <span class="badge badge-danger">禁用</span>
                            <?php endif; ?>
                        </td>
                        <td class="u-fs-12 u-muted">
                            <?php echo !empty($row['reg_time']) ? date('Y-m-d H:i', $row['reg_time']) : '-'; ?>
                        </td>
                        <td class="u-fs-12 u-muted">
                            <?php echo !empty($row['login_time']) ? date('Y-m-d H:i', $row['login_time']) : '从未登录'; ?>
                        </td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Member', 'edit', ['id' => $row['id']]); ?>" class="btn-mini">编辑</a>
                            <?php if ((int)$row['status'] === 2): ?>
                            <a href="<?php echo admin_url('Member', 'approve', ['id' => $row['id']]); ?>"
                               class="btn-mini btn-success-mini"
                               onclick="return confirm('确定通过会员「<?php echo e($row['username']); ?>」的审核吗？通过后该会员即可登录。');">通过</a>
                            <?php endif; ?>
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


<?php echo admin_pagination($page, $totalPages, function ($p) use ($pageSize) { return member_page_url($p, $pageSize); }); ?>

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
    return confirm('确定给勾选的 ' + ids.split(',').length + ' 名会员追加 ' + cats.length + ' 个栏目吗？（追加，不覆盖已有授权）');
};

// ===== 批量通过审核：只对「待审核」生效，二次确认 =====
window.cmBatchApproveConfirm = function (form) {
    var ids = form.querySelector('input[name="ids"]').value;
    if (!ids) { alert('请先勾选会员'); return false; }
    return confirm('确定通过选中的 ' + ids.split(',').length + ' 名会员的注册审核吗？非「待审核」状态的会员会被跳过。');
};

// ===== 批量删除：危险操作，二次确认 =====
window.cmBatchDeleteConfirm = function (form) {
    var ids = form.querySelector('input[name="ids"]').value;
    if (!ids) { alert('请先勾选会员'); return false; }
    return confirm('确定删除选中的 ' + ids.split(',').length + ' 名会员吗？该操作不可恢复；会员的投稿、评论、留言记录会保留但不再关联会员。');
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
