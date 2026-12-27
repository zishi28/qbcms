<?php
/**
 * 业务审核工作台（后台视图）
 *
 * 接收变量：
 * @var array $list       业务记录（含 payload_items 快照）
 * @var int   $total      总数
 * @var int   $totalPages 总页数
 * @var int   $page       当前页
 * @var int   $pageSize   每页条数
 * @var string $view     视图：todo=待办(待处理+处理中) all=全部 status=单个状态
 * @var int   $status    单个状态视图下的状态值：0待处理 1处理中 2已完成 3已拒绝 4已取消
 * @var array $counts    各状态数量（与当前类型/处理人筛选同口径）
 * @var int   $todoTotal 待办总数
 * @var int   $allTotal  全部总数
 * @var string $bizType   业务类型筛选
 * @var array $statusMap  状态文案
 * @var array $bizMap     业务类型定义
 * @var array $admin      管理员信息
 */

$done      = (int)input('done', 0, 'get');
$approved  = (int)input('approved', 0, 'get');
$already   = (int)input('already', 0, 'get');
$modelId   = (int)input('model_id', 0, 'get');
$rejected  = (int)input('rejected', 0, 'get');
$assigned  = (int)input('assigned', 0, 'get');
$errorMsg  = (string)input('error', '', 'get');
$stageMsg  = (string)input('stage_msg', '', 'get');

$mine   = isset($mine) ? (int)$mine : 0;
$admins = isset($admins) && is_array($admins) ? $admins : [];
// 导出 / 分页参数必须与控制器筛选同口径，直接以 GET 为准：
// adminDisplay() 旧版形参名为 $view，与传入的 view 键冲突（EXTR_SKIP）会让视图被回退成 todo，
// 于是在「全部 / 已完成」视图点导出却按待办口径出一张只有表头的空表。
$view   = strtolower(trim((string)input('view', 'todo', 'get')));
if (!in_array($view, ['todo', 'all', 'status'], true)) {
    $view = 'todo';
}
$counts    = (isset($counts) && is_array($counts)) ? $counts : [];
$todoTotal = isset($todoTotal) ? (int)$todoTotal : 0;
$allTotal  = isset($allTotal) ? (int)$allTotal : 0;
$postOnly  = isset($postOnly) ? (int)$postOnly : 0;

if (!function_exists('biz_page_url')) {
    /** 生成工作台列表链接：视图 + 状态 + 类型 + 每页 + 只看我的 + 仅看投稿 */
    function biz_page_url($page, $view = 'todo', $status = 0, $bizType = '', $pageSize = 20, $mine = 0, $post = 0) {
        $params = ['page' => $page, 'view' => $view, 'pageSize' => $pageSize];
        if ($view === 'status') {
            $params['status'] = (int)$status;
        }
        if ($bizType !== '') {
            $params['biz_type'] = $bizType;
        }
        if ($mine) {
            $params['mine'] = 1;
        }
        if ($post) {
            $params['post'] = 1;
        }
        return admin_url('Business', 'index', $params);
    }
}

if (!function_exists('biz_value_html')) {
    /**
     * 快照值渲染：本站上传路径输出为可点击链接（图片附缩略图），其它值原样转义
     *
     * @param mixed $value
     * @return string
     */
    function biz_value_html($value)
    {
        $v = (string)$value;
        if ($v !== '' && preg_match('#^/uploads/[A-Za-z0-9_\-./]+$#', $v)) {
            $ext   = strtolower(pathinfo($v, PATHINFO_EXTENSION));
            $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
            $html  = '';
            if ($isImg) {
                $html .= '<img src="' . e($v) . '" alt="" style="max-height:40px;border-radius:var(--admin-radius);vertical-align:middle;margin-right:6px;">';
            }
            $html .= '<a class="biz-file" href="' . e($v) . '" target="_blank" rel="noopener">'
                   . ($isImg ? '查看图片' : '查看附件') . '</a>';
            return $html;
        }
        return e($v);
    }
}

$statusKeys = [0 => '待处理', 1 => '处理中', 2 => '已完成', 3 => '已拒绝', 4 => '已取消', 5 => '待支付'];
?>

<style>
/* 业务工作台列表：宽度足够时横向铺满整页，页面变窄才竖向堆叠 */
.biz-table-wrap { width: 100%; }
.biz-table {
    width: 100%;
    border-collapse: collapse;
}
.biz-table th,
.biz-table td {
    padding: 10px 12px;
    text-align: left;
    vertical-align: top;
    border-bottom: 1px solid var(--admin-surface-alt);
    font-size: 13px;
}
.biz-table th {
    background: var(--admin-surface-alt);
    font-weight: 500;
    color: var(--admin-text-secondary);
    white-space: nowrap;
}
.biz-table tr:hover { background: var(--admin-surface-alt); }
.biz-table .c-id     { width: 56px; }
.biz-table .c-type   { width: 96px; }
.biz-table .c-title  { width: auto; }
.biz-table .c-member { width: 120px; }
.biz-table .c-age    { width: 76px; white-space: nowrap; }
.biz-table .c-status { width: 136px; }
.biz-table .c-action { width: 218px; }

/* 业务内容：标题为主，摘要一行最多两项，其余走「查看全部资料」 */
.biz-title { font-weight: 600; color: var(--admin-heading); line-height: 1.5; }
.biz-summary { margin-top: 4px; color: var(--admin-text-muted); font-size: 12px; line-height: 1.7; }
.biz-sum-item { margin-right: 12px; white-space: nowrap; }
.biz-open {
    display: inline-block; margin-left: 2px; padding: 0; border: 0; background: none;
    color: var(--admin-info); font-size: 12px; cursor: pointer; text-decoration: underline;
}
.biz-note { margin-top: 2px; color: var(--admin-text-secondary); font-size: 12px; }
.biz-handler { margin-top: 2px; color: var(--admin-text-muted); font-size: 12px; font-weight: 400; }
.biz-updated {
    display: inline-block; margin-left: 8px; padding: 0 8px; border-radius: 10px;
    background: var(--admin-info-bg); border: 1px solid var(--admin-border-light); color: var(--admin-info);
    font-size: 11px; font-weight: 500; line-height: 18px; vertical-align: middle;
}

/* 办理：一组操作按钮共用一条意见输入，指派收进折叠区 */
.biz-act-note {
    width: 100%; padding: 5px 8px; font-size: 12px; border: 1px solid var(--admin-border);
    border-radius: 6px; margin-bottom: 6px;
}
.biz-act-cat {
    width: 100%; padding: 5px 8px; font-size: 12px; border: 1px solid var(--admin-border);
    border-radius: 6px; margin-bottom: 6px; background: var(--admin-surface); color: var(--admin-heading);
}
.biz-act-cat:focus { border-color: var(--admin-primary); outline: none; }
.biz-act-btns { display: flex; gap: 6px; }
.biz-act-btns .btn-sm { padding: 3px 10px; font-size: 12px; }
.biz-assign { margin-top: 8px; }
.biz-assign summary {
    cursor: pointer; font-size: 12px; color: var(--admin-text-secondary); list-style: none;
}
.biz-assign summary::-webkit-details-marker { display: none; }
.biz-assign summary::before { content: '▸ '; color: var(--admin-text-muted); }
.biz-assign[open] summary::before { content: '▾ '; }
.biz-assign form { display: flex; gap: 6px; margin-top: 6px; }
.biz-assign select { flex: 1; min-width: 0; padding: 3px 6px; font-size: 12px; border: 1px solid var(--admin-border); border-radius: 6px; }

/* 状态筛选：从页头移到筛选卡内，按 chip 排一行 */
.biz-status-row { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-top: 10px; }
.biz-status-label { font-size: 13px; color: var(--admin-text-secondary); margin-right: 2px; }
.biz-status-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px;
    border: 1px solid var(--admin-border); border-radius: 999px; font-size: 12.5px; color: var(--admin-text-secondary);
    text-decoration: none; background: var(--admin-surface);
}
.biz-status-chip:hover { border-color: var(--admin-border-light); color: var(--admin-info); }
.biz-status-chip.active { background: var(--admin-primary-light); border-color: var(--admin-border-light); color: var(--admin-info); font-weight: 600; }
.biz-status-count { color: var(--admin-text-muted); font-weight: 400; }

/* 列表工具条：批量办理与导出收进同一条，居中留白 */
.biz-toolbar {
    display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
    padding: 10px 14px; border-bottom: 1px solid var(--admin-border-light); background: var(--admin-surface-alt);
}
.biz-batch { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin: 0; }
.biz-toolbar-label { font-size: 13px; color: var(--admin-text-secondary); font-weight: 600; }
.biz-batch select, .biz-batch input {
    padding: 4px 8px; font-size: 12.5px; border: 1px solid var(--admin-border); border-radius: 6px;
}
.biz-batch input { width: 220px; }
.biz-toolbar-hint { font-size: 12px; color: var(--admin-text-muted); }
.biz-export { margin-left: auto; }

/* 空态：独立区块，不与其他控件重叠 */
.biz-empty { padding: 36px 24px; text-align: center; }
.biz-empty-title { font-size: 14px; color: var(--admin-text-secondary); margin-bottom: 6px; }
.biz-empty-hint { margin: 0; font-size: 13px; color: var(--admin-text-muted); }

/* 页面宽度不足（扣除侧栏后的内容区放不下六列）时改为竖向排列 */
@media (max-width: 1100px) {
    .biz-table,
    .biz-table tbody,
    .biz-table tr,
    .biz-table td { display: block; width: 100%; }
    .biz-table thead { display: none; }
    .biz-table tr {
        border: 1px solid var(--admin-border);
        border-radius: 8px;
        padding: 10px 14px;
        margin-bottom: 12px;
    }
    .biz-table tr:hover { background: transparent; }
    .biz-table td,
    .biz-table td.c-id,
    .biz-table td.c-type,
    .biz-table td.c-title,
    .biz-table td.c-member,
    .biz-table td.c-age,
    .biz-table td.c-status,
    .biz-table td.c-action {
        width: 100%;
        border: 0;
        padding: 5px 0;
    }
    .biz-table td::before {
        content: attr(data-label);
        display: block;
        font-size: 11px;
        color: var(--admin-text-muted);
        margin-bottom: 2px;
    }
    .biz-table .c-action form { margin-top: 6px; }
    .biz-table .c-action form:first-child { margin-top: 0; }
}
</style>

<?php if (!empty($approved) && !empty($already)): ?>
<div class="alert alert-info"><strong>该业务此前已办结。</strong> 本次为重复提交，未重复写入内容<?php echo $modelId > 0 ? '（已生成的记录 ID ' . (int)$modelId . '）' : ''; ?>，也未重复发送通知。</div>
<?php elseif (!empty($approved)): ?>
<div class="alert alert-success"><strong>✓ 已通过！</strong> 业务已办结<?php echo $modelId > 0 ? '，并已写入内容模型（ID ' . (int)$modelId . '）' : ''; ?>，会员已收到通知。</div>
<?php endif; ?>
<?php if (!empty($rejected)): ?>
<div class="alert alert-success"><strong>✓ 已拒绝！</strong> 会员已收到处理意见。</div>
<?php endif; ?>
<?php if (!empty($done)): ?>
<div class="alert alert-success"><strong>✓ 已标记处理中。</strong></div>
<?php endif; ?>
<?php if (!empty($assigned)): ?>
<div class="alert alert-success"><strong>✓ 已指派。</strong> 处理人已更新，记录状态不变。</div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>
<?php if ($stageMsg !== '' && $stageMsg !== 'ok' && $stageMsg !== '上传成功'): ?>
<div class="alert alert-error"><strong>办理未生效：</strong><?php echo e($stageMsg); ?></div>
<?php elseif ($stageMsg !== ''): ?>
<div class="alert alert-success"><strong>✓ 已提交。</strong> 办理结果已保存，可在下方「办理环节」复核。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>业务工作台</h2>
        <p class="page-desc">
            <?php if ($view === 'todo'): ?>
            待办 <?php echo (int)$todoTotal; ?> 条（待处理 + 处理中）
            <?php elseif ($view === 'all'): ?>
            全部 <?php echo (int)$allTotal; ?> 条
            <?php else: ?>
            <?php echo e(isset($statusKeys[$status]) ? $statusKeys[$status] : '') ?> <?php echo (int)(isset($counts[$status]) ? $counts[$status] : 0); ?> 条
            <?php endif; ?>
            · 当前筛选 <?php echo (int)$total; ?> 条
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo biz_page_url(1, 'todo', 0, '', $pageSize, $mine); ?>"
           class="filter-btn <?php echo ($view === 'todo' && !$postOnly) ? 'active' : ''; ?>">待办 <?php echo (int)$todoTotal; ?></a>
        <a href="<?php echo biz_page_url(1, 'all', 0, '', $pageSize, $mine); ?>"
           class="filter-btn <?php echo ($view === 'all' && !$postOnly) ? 'active' : ''; ?>">全部 <?php echo (int)$allTotal; ?></a>
        <a href="<?php echo biz_page_url(1, 'todo', 0, '', $pageSize, $mine, 1); ?>"
           class="filter-btn <?php echo $postOnly ? 'active' : ''; ?>">仅看投稿</a>
    </div>
</div>

<?php $__myAssigned = isset($myAssigned) ? (int)$myAssigned : 0; ?>
<?php if (!$mine && !$postOnly && $__myAssigned > 0): ?>
<div class="alert" style="background:var(--admin-info-bg);border:1px solid var(--admin-border-light);color:var(--admin-info);display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
    <strong>有 <?php echo $__myAssigned; ?> 条业务指派给你办理。</strong>
    <a href="<?php echo biz_page_url(1, 'todo', 0, '', $pageSize, 1); ?>" style="color:var(--admin-info);font-weight:600;text-decoration:none;">只看我的 →</a>
    <span style="color:var(--admin-info);font-size:12px;">已办结或在其他同事名下的记录不在其中。</span>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:16px;padding:12px 16px;">
    <form method="get" action="<?php echo admin_url('Business', 'index'); ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <?php /* GET 提交会丢弃 action 里的查询串，这里显式带上控制器与动作，避免筛完跳回后台首页 */ ?>
        <input type="hidden" name="c" value="Business">
        <input type="hidden" name="a" value="index">
        <input type="hidden" name="view" value="<?php echo e($view); ?>">
        <?php if ($view === 'status'): ?>
        <input type="hidden" name="status" value="<?php echo (int)$status; ?>">
        <?php endif; ?>
        <?php if ($postOnly): ?>
        <input type="hidden" name="post" value="1">
        <?php endif; ?>
        <label style="font-size:13px;color:var(--admin-text-secondary);">业务类型</label>
        <select name="biz_type" class="form-select-inline" onchange="this.form.submit()">
            <option value="">全部</option>
            <?php foreach ($bizMap as $key => $def): ?>
                <option value="<?php echo e($key); ?>" <?php echo $bizType === $key ? 'selected' : ''; ?>>
                    <?php echo e($def['name'] !== '' ? $def['name'] : $key); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <label style="font-size:13px;color:var(--admin-text-secondary);display:flex;align-items:center;gap:6px;cursor:pointer;">
            <input type="checkbox" name="mine" value="1" <?php echo $mine ? 'checked' : ''; ?> onchange="this.form.submit()">
            只看我的
        </label>
        <span style="font-size:13px;color:var(--admin-text-muted);">共 <?php echo (int)$total; ?> 条 · 第 <?php echo (int)$page; ?>/<?php echo (int)$totalPages; ?> 页</span>
    </form>
    <div class="biz-status-row">
        <span class="biz-status-label">状态</span>
        <?php foreach ($statusKeys as $k => $label): ?>
            <a href="<?php echo biz_page_url(1, 'status', $k, '', $pageSize, $mine); ?>"
               class="biz-status-chip <?php echo (!$postOnly && $view === 'status' && (int)$status === (int)$k) ? 'active' : ''; ?>">
                <?php echo e($label); ?><span class="biz-status-count"><?php echo (int)(isset($counts[$k]) ? $counts[$k] : 0); ?></span>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<?php if ((int)input('batch_ok', 0, 'get') > 0 || (int)input('batch_skip', 0, 'get') > 0): ?>
<div class="alert alert-success">
    批量办理完成：成功 <?php echo (int)input('batch_ok', 0, 'get'); ?> 条，跳过 <?php echo (int)input('batch_skip', 0, 'get'); ?> 条（状态不允许或已办结）。
</div>
<?php endif; ?>

<?php
$exportParams = ['view' => $view, 'pageSize' => $pageSize];
if ($view === 'status') { $exportParams['status'] = $status; }
if ($bizType !== '') { $exportParams['biz_type'] = $bizType; }
if ($mine) { $exportParams['mine'] = 1; }
if ($postOnly) { $exportParams['post'] = 1; }
// 环节明细是「办结后追溯」，固定按全部业务导出：不受列表待办视图 / 只看我的限制，
// 否则已办结业务在待办视图下点导出只会得到一张空表；业务类型 / 仅看投稿仍可收窄范围。
$stageExportParams = ['view' => 'all'];
if ($bizType !== '') { $stageExportParams['biz_type'] = $bizType; }
if ($postOnly) { $stageExportParams['post'] = 1; }
?>

<div class="card">
    <?php if (empty($list)): ?>
        <div class="biz-empty">
            <div class="biz-empty-title">当前筛选下没有业务记录</div>
            <p class="biz-empty-hint">
                可以切换上方「待办 / 全部」或状态筛选；若确实没有提交，会员端提交后会出现在这里。
            </p>
        </div>
    <?php else: ?>
    <div class="biz-toolbar">
        <form id="batchForm" method="post" action="<?php echo admin_url('Business', 'batch'); ?>" class="biz-batch">
            <?php echo csrf_field(); ?>
            <span class="biz-toolbar-label">批量办理</span>
            <select name="batch_action">
                <option value="approve">通过</option>
                <option value="reject">拒绝</option>
                <option value="processing">标记处理中</option>
            </select>
            <input type="text" name="note" placeholder="统一处理意见（可选）">
            <?php if (!empty($catOptions)): ?>
            <select name="category_id" class="cat-tree-select" title="批量通过时内容落到哪个栏目（仅对同模型记录生效）">
                <option value="0">落库栏目…</option>
                <?php foreach ($catOptions as $cmodel => $opts): ?>
                <optgroup label="<?php echo e((string)$cmodel); ?>">
                    <?php foreach ($opts as $c): ?>
                    <option value="<?php echo (int)$c['id']; ?>"><?php echo e((string)$c['level_prefix'] . (string)$c['name']); ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <button type="submit" class="btn btn-sm"
                    onclick="if(!document.querySelectorAll('input[name=\'ids[]\']:checked').length){alert('请先勾选要办理的记录');return false;} return confirm('确认对勾选记录执行批量办理？');">
                执行
            </button>
            <span class="biz-toolbar-hint">已办结或状态不允许的记录会自动跳过</span>
        </form>
        <a href="<?php echo admin_url('Business', 'export', $exportParams); ?>" class="btn btn-sm biz-export" title="按当前列表筛选导出业务清单，含环节处理人与环节办理意见汇总">导出当前筛选 CSV</a>
        <a href="<?php echo admin_url('Business', 'exportStages', $stageExportParams); ?>" class="btn btn-sm biz-export" title="按全部业务导出（不受待办 / 只看我的限制），一行一个办理环节：环节、状态、处理人、办理意见、附件、完成时间">导出环节明细 CSV</a>
    </div>
    <div class="biz-table-wrap">
    <table class="table biz-table">
        <thead>
            <tr>
                <th style="width:34px;"><input type="checkbox" id="bizCheckAll" title="全选"></th>
                <th class="c-id">ID</th>
                <th class="c-type">类型</th>
                <th class="c-title">业务内容</th>
                <th class="c-member">会员</th>
                <th class="c-status">状态 / 处理人</th>
                <th class="c-stage">环节</th>
                <th class="c-age">停留</th>
                <th class="c-action">办理</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($list as $row): ?>
            <tr>
                <td><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" form="batchForm"></td>
                <td class="c-id" data-label="ID"><?php echo (int)$row['id']; ?></td>
                <td class="c-type" data-label="类型">
                    <?php
                    $def = isset($bizMap[$row['biz_type']]) ? $bizMap[$row['biz_type']] : null;
                    echo e($def && $def['name'] !== '' ? $def['name'] : $row['biz_type']);
                    ?>
                </td>
                <td class="c-title" data-label="业务内容">
                    <div class="biz-title">
                        <?php echo e($row['title']); ?>
                        <?php
                        // 会员补充资料后状态不变，用标记提示处理人有更新
                        $hasSupplement = false;
                        foreach ((array)$row['payload_items'] as $pi) {
                            if (isset($pi['name']) && (string)$pi['name'] === '补充资料') {
                                $hasSupplement = true;
                                break;
                            }
                        }
                        if ($hasSupplement && in_array((int)$row['status'], [0, 1], true)) {
                            echo '<span class="biz-updated">资料已更新</span>';
                        }
                        ?>
                    </div>
                    <?php if (!empty($row['payload_items'])): ?>
                        <div class="biz-summary">
                            <?php
                            $shown = array_slice($row['payload_items'], 0, 2);
                            $parts = [];
                            foreach ($shown as $it) {
                                $parts[] = '<span class="biz-sum-item">' . e($it['label']) . '：' . biz_value_html($it['value']) . '</span>';
                            }
                            echo implode('', $parts);
                            ?>
                            <button type="button" class="biz-open biz-detail-btn"
                                    data-id="<?php echo (int)$row['id']; ?>"
                                    data-url="<?php echo admin_url('Business', 'detail', ['id' => (int)$row['id']]); ?>">
                                查看全部资料（<?php echo count($row['payload_items']); ?> 项）
                            </button>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($row['admin_note'])): ?>
                        <div class="biz-note">处理意见：<?php echo e($row['admin_note']); ?></div>
                    <?php endif; ?>
                </td>
                <td class="c-member" data-label="会员"><?php echo e(isset($row['member_display']) ? $row['member_display'] : ((int)$row['member_id'] > 0 ? (int)$row['member_id'] : '游客')); ?></td>
                <td class="c-status" data-label="状态 / 处理人">
                    <?php echo e(isset($statusMap[$row['status']]) ? $statusMap[$row['status']] : $row['status']); ?>
                    <div class="biz-handler">
                        <?php $handlerName = isset($row['handler_name']) ? (string)$row['handler_name'] : ''; ?>
                        <?php echo $handlerName !== '' ? '处理人：' . e($handlerName) : '<span style="color:var(--admin-text-muted);">未指派</span>'; ?>
                    </div>
                </td>
                <td class="c-stage" data-label="环节">
                    <?php
                    $stTotal = (int)(isset($row['stage_total']) ? $row['stage_total'] : 0);
                    $stDone  = (int)(isset($row['stage_done']) ? $row['stage_done'] : 0);
                    $stCur   = isset($row['stage_current']) ? (string)$row['stage_current'] : '';
                    ?>
                    <?php if ($stTotal > 0): ?>
                        <span class="biz-stage-count" title="已完成 <?php echo $stDone; ?> / 共 <?php echo $stTotal; ?> 个环节">
                            <?php echo $stDone; ?>/<?php echo $stTotal; ?>
                        </span>
                        <?php if ($stCur !== ''): ?>
                            <div class="biz-stage-cur">当前：<?php echo e($stCur); ?></div>
                        <?php else: ?>
                            <div class="biz-stage-cur" style="color:var(--admin-success);">全部完成</div>
                        <?php endif; ?>
                    <?php else: ?>
                        <span style="color:var(--admin-text-muted);">-</span>
                    <?php endif; ?>
                </td>
                <td class="c-age" data-label="停留">
                    <span<?php echo !empty($row['overdue']) ? ' style="color:var(--admin-danger);font-weight:600;"' : ''; ?>>
                        <?php echo e(isset($row['age_text']) ? $row['age_text'] : ''); ?><?php echo !empty($row['overdue']) ? ' · 超期' : ''; ?>
                    </span>
                </td>
                <td class="c-action" data-label="办理">
                    <button type="button" class="btn btn-sm biz-detail-btn"
                            data-id="<?php echo (int)$row['id']; ?>"
                            data-url="<?php echo admin_url('Business', 'detail', ['id' => (int)$row['id']]); ?>">
                        打开办理
                    </button>
                    <div style="font-size:11px;color:var(--admin-text-muted);margin-top:4px;">审核 / 环节 / 指派在办理面板中</div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

    <?php if ((int)$totalPages > 1): ?>
    <div class="pagination" style="padding:12px;">
        <?php for ($p = 1; $p <= (int)$totalPages; $p++): ?>
            <a href="<?php echo biz_page_url($p, $view, $status, $bizType, $pageSize, $mine, $postOnly); ?>"
               class="<?php echo $p === (int)$page ? 'active' : ''; ?>"><?php echo $p; ?></a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<div id="bizDetailMask" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:9999;">
    <div style="max-width:860px;margin:5vh auto;background:var(--admin-surface);border-radius:12px;box-shadow:0 18px 48px rgba(15,23,42,.28);max-height:84vh;display:flex;flex-direction:column;">
        <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid var(--admin-border-light);">
            <strong style="font-size:15px;">业务资料</strong>
            <button type="button" id="bizDetailClose" class="btn-mini">关闭</button>
        </div>
        <div id="bizDetailBody" style="padding:16px 18px;overflow:auto;font-size:13px;color:var(--admin-heading);"></div>
    </div>
</div>

<script>
(function () {
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }
    function valueHtml(v) {
        var s = String(v == null ? '' : v);
        if (/^\/uploads\/[A-Za-z0-9_\-\/\.]+$/.test(s)) {
            var isImg = /\.(jpg|jpeg|png|gif|webp|bmp)$/i.test(s);
            return (isImg ? '<img src="' + esc(s) + '" style="max-height:52px;border-radius:var(--admin-radius);vertical-align:middle;margin-right:6px;">' : '')
                 + '<a href="' + esc(s) + '" target="_blank" rel="noopener" style="color:var(--admin-info);text-decoration:underline;">'
                 + (isImg ? '查看图片' : '查看附件') + '</a>';
        }
        return esc(s);
    }
    var mask = document.getElementById('bizDetailMask');
    var body = document.getElementById('bizDetailBody');
    var close = document.getElementById('bizDetailClose');
    if (!mask || !body) { return; }
    function hide() { mask.style.display = 'none'; }
    close && close.addEventListener('click', hide);
    mask.addEventListener('click', function (e) { if (e.target === mask) { hide(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.biz-detail-btn') : null;
        if (!btn) { return; }
        var url = btn.getAttribute('data-url');
        body.innerHTML = '<p style="color:var(--admin-text-muted);">加载中…</p>';
        mask.style.display = 'block';
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.success) {
                    body.innerHTML = '<p style="color:var(--admin-danger);">' + esc((res && res.message) || '加载失败') + '</p>';
                    return;
                }
                var it = res.item || {};
                var bizTypeText = it.biz_type_name
                    ? esc(it.biz_type_name) + ' <span style="color:var(--admin-text-muted);font-size:12px;">（' + esc(it.biz_type) + '）</span>'
                    : esc(it.biz_type);
                var targetText = it.target_title
                    ? (it.target_url
                        ? '<a href="' + esc(it.target_url) + '" target="_blank" rel="noopener" style="color:var(--admin-primary);text-decoration:none;">' + esc(it.target_title) + '</a>'
                        : esc(it.target_title))
                    : '<span style="color:var(--admin-text-muted);">-</span>';
                var rows = [
                    ['受理编号', it.receipt_no ? '<code style="font-family:Consolas,Monaco,monospace;color:var(--admin-primary);background:var(--admin-primary-light);padding:1px 6px;border-radius:var(--admin-radius);">' + esc(it.receipt_no) + '</code>' : ''],
                    ['记录 ID', esc(it.id)],
                    ['业务类型', bizTypeText],
                    ['申请对象', targetText],
                    ['业务处理人', it.handler_name
                        ? esc(it.handler_name)
                        : '<span style="color:var(--admin-text-muted);">未指派</span>'],
                    ['标题', esc(it.title)],
                    ['状态', esc(it.status_label || it.status)],
                    ['会员 ID', esc(it.member_id)],
                    ['提交时间', it.create_time ? new Date(it.create_time * 1000).toLocaleString() : ''],
                    ['处理意见', esc(it.admin_note || '')]
                ];
                if (it.trade) {
                    var tradeText = parseInt(it.trade.amount_pending, 10) === 1
                        ? '<span style="color:var(--admin-info);">待核定（金额需在「交易记录」录入）</span>'
                        : '¥' + esc(it.trade.amount_text)
                          + (parseInt(it.trade.quantity, 10) > 1 ? ' × ' + esc(it.trade.quantity) : '');
                    rows.push(['交易收款', tradeText
                        + ' · ' + esc(it.trade.pay_label)
                        + (it.trade.pay_status === 0 ? '（请到「交易记录」确认收款）' : '')]);
                }
                var html = '<table style="width:100%;border-collapse:collapse;">';
                rows.forEach(function (r) {
                    html += '<tr><th style="width:96px;text-align:left;color:var(--admin-text-secondary);font-weight:500;padding:6px 8px 6px 0;vertical-align:top;">'
                          + r[0] + '</th><td style="padding:6px 0;border-bottom:1px solid var(--admin-border-light);">' + (r[1] || '<span style="color:var(--admin-text-muted);">-</span>') + '</td></tr>';
                });
                html += '</table>';

                var urls = it.urls || {};

                // 业务级指派：独立于环节，业务办结后仍可改派；只改处理人，不改业务状态
                if (urls.assign && (it.admins || []).length) {
                    html += '<form method="post" action="' + esc(urls.assign) + '" style="margin-top:10px;padding:10px 12px;background:var(--admin-surface-muted,#f8fafc);border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);">'
                          + csrfHidden()
                          + '<label style="display:block;font-size:12px;color:var(--admin-text-secondary);margin-bottom:5px;">指派业务处理人（不改变业务状态；“只看我的”按此处理人筛选）</label>'
                          + '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">'
                          + '<select name="handler_id" style="min-width:220px;padding:6px 8px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-size:13px;">'
                          + '<option value="0">不指派</option>';
                    (it.admins || []).forEach(function (a) {
                        var selected = parseInt(it.handler_id, 10) === parseInt(a.id, 10) ? ' selected' : '';
                        html += '<option value="' + esc(a.id) + '"' + selected + '>' + esc(a.display_name || '') + '</option>';
                    });
                    html += '</select>'
                          + '<button type="submit" class="btn btn-sm">保存指派</button>'
                          + '</div></form>';
                }

                var items = it.payload_items || [];
                html += '<div style="margin-top:14px;font-weight:600;color:var(--admin-heading);">提交内容（' + items.length + ' 项）</div>';
                html += '<table style="width:100%;border-collapse:collapse;margin-top:6px;">';
                items.forEach(function (p) {
                    html += '<tr><th style="width:120px;text-align:left;color:var(--admin-text-secondary);font-weight:500;padding:6px 8px 6px 0;vertical-align:top;">'
                          + esc(p.label || p.name) + '</th><td style="padding:6px 0;border-bottom:1px solid var(--admin-border-light);word-break:break-all;">'
                          + valueHtml(p.value) + '</td></tr>';
                });
                html += '</table>';

                // 流转历史：每次状态变更/撤回/重提/补资料的意见，admin_note 覆盖也不丢
                var logs = it.logs || [];
                html += '<div style="margin-top:16px;font-weight:600;color:var(--admin-heading);">流转记录（' + logs.length + ' 条）</div>';
                if (!logs.length) {
                    html += '<p style="color:var(--admin-text-muted);font-size:12px;margin:6px 0;">暂无流转记录（本次升级前的历史状态未记录）。</p>';
                } else {
                    html += '<table style="width:100%;border-collapse:collapse;margin-top:6px;font-size:12px;">';
                    logs.forEach(function (lg) {
                        var eventText = lg.event === 'supplement' ? '补充资料'
                                      : (lg.event === 'cancel' ? '会员撤回'
                                      : (lg.event === 'resubmit' ? '修改重提'
                                      : (lg.event === 'approve_failed' ? '审核失败' : '状态变更')));
                        var flow = (lg.event === 'supplement' || lg.event === 'approve_failed')
                            ? esc(lg.to_label || '')
                            : (esc(lg.from_label || '') + ' → ' + esc(lg.to_label || ''));
                        html += '<tr><td style="white-space:nowrap;color:var(--admin-text-secondary);padding:5px 10px 5px 0;border-bottom:1px solid var(--admin-border-light);">'
                              + esc(lg.time_text) + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid var(--admin-border-light);">' + eventText + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid var(--admin-border-light);">' + flow + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid var(--admin-border-light);">' + esc(lg.handler || '-') + '</td>'
                              + '<td style="padding:5px 0;border-bottom:1px solid var(--admin-border-light);color:var(--admin-text-secondary);">' + esc(lg.note || '') + '</td></tr>';
                    });
                    html += '</table>';
                }

                // ===== 一处办理面板 =====
                // 业务审核区（办结后出现）→ 环节进度（只读）→ 当前环节办理卡（一次提交）
                var stages = it.stages || [];
                var sp = it.stage_progress || {};
                var trade = it.trade || null;
                var allDone = !sp.total || (sp.done >= sp.total);
                var curStage = null;
                stages.forEach(function (st) {
                    if (!curStage && (st.status === 1 || st.status === 3)) { curStage = st; }
                });

                // 1) 业务审核 / 办结：只在全部环节完成后出现，用时间顺序而非空间并列区分两层状态机
                if (allDone) {
                    html += '<div style="margin-top:18px;padding-top:14px;border-top:1px solid var(--admin-border);font-weight:600;color:var(--admin-heading);">业务审核 / 办结</div>';
                    html += '<form method="post" action="' + esc(urls.processing || '') + '" style="margin-top:8px;">'
                          + csrfHidden()
                          + '<label style="display:block;font-size:12px;color:var(--admin-text-secondary);margin-bottom:4px;">办结 / 审核意见（可选，业务级，与环节办理意见分开）</label>'
                          + '<input type="text" name="note" placeholder="业务级处理意见" style="width:100%;padding:6px 8px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-size:13px;box-sizing:border-box;">';
                    var catOpts = it.cat_options || [];
                    if (catOpts.length) {
                        html += '<label style="display:block;font-size:12px;color:var(--admin-text-secondary);margin:8px 0 4px;">审核通过时落库栏目</label>'
                              + '<select name="category_id" class="cat-tree-select" style="min-width:240px;"><option value="0">选择栏目…</option>';
                        catOpts.forEach(function (c) {
                            html += '<option value="' + esc(c.id) + '"' + (parseInt(it.cat_selected, 10) === parseInt(c.id, 10) ? ' selected' : '') + '>' + esc((c.level_prefix || '') + (c.name || '')) + '</option>';
                        });
                        html += '</select>';
                    }
                    html += '<div style="display:flex;gap:8px;margin-top:10px;">'
                          + '<button type="submit" class="btn btn-sm">处理中</button>'
                          + '<button type="submit" class="btn btn-sm btn-primary" formaction="' + esc(urls.approve || '') + '" onclick="return confirm(\'确认通过并写入内容模型？\');">通过</button>'
                          + '<button type="submit" class="btn btn-sm btn-danger" formaction="' + esc(urls.reject || '') + '" onclick="return confirm(\'确认拒绝该业务？\');">拒绝</button>'
                          + '</div></form>';
                }

                // 2) 环节进度：只读展示状态 / 处理人 / 办理意见 / 附件，操作统一在下方办理卡
                if (stages.length) {
                    html += '<div style="margin-top:18px;padding-top:14px;border-top:1px solid var(--admin-border);font-weight:600;color:var(--admin-heading);">办理环节（' + (sp.done || 0) + '/' + (sp.total || 0) + '）'
                          + (sp.current ? ' · 当前：' + esc(sp.current) : '') + '</div>';
                    html += '<div style="height:6px;background:var(--admin-border-light);border-radius:3px;overflow:hidden;margin:6px 0 10px;">'
                          + '<span style="display:block;height:100%;width:' + (sp.percent || 0) + '%;background:var(--admin-primary);"></span></div>';
                    html += '<table style="width:100%;border-collapse:collapse;font-size:12px;">';
                    stages.forEach(function (st) {
                        var badgeColor = st.status === 1 ? 'var(--admin-primary)' : (st.status === 2 ? 'var(--admin-success)' : (st.status === 3 ? 'var(--admin-info)' : (st.status === 5 ? 'var(--admin-danger)' : 'var(--admin-text-secondary)')));
                        var atts = st.attachments_list || [];
                        var attHtml = '';
                        atts.forEach(function (a) {
                            var path = (a && a.path) ? a.path : a;
                            var nm = (a && a.name) ? a.name : '';
                            var isVisible = a && parseInt(a.visible, 10) === 1;
                            attHtml += '<div style="margin-top:2px;white-space:nowrap;"><a href="' + esc(path) + '" target="_blank" style="color:var(--admin-primary);font-size:12px;">'
                                     + (nm ? esc(nm) : '下载回执') + '</a>'
                                     + (isVisible
                                         ? '<span style="font-size:11px;color:var(--admin-success);margin-left:4px;">会员可见</span>'
                                         : '<span style="font-size:11px;color:var(--admin-text-muted);margin-left:4px;">仅内部</span>')
                                     + '</div>';
                        });
                        if (!atts.length) {
                            attHtml = '<span style="color:var(--admin-text-muted);font-size:12px;">-</span>';
                        }
                        var opin = st.note ? esc(st.note) : '<span style="color:var(--admin-text-muted);">-</span>';
                        var gateTag = parseInt(st.pay_gate, 10) === 1 ? ' <span style="font-size:11px;color:var(--admin-danger);">需收款</span>' : '';
                        html += '<tr>'
                              + '<td style="white-space:nowrap;color:var(--admin-text-secondary);padding:5px 10px 5px 0;border-bottom:1px solid var(--admin-border-light);vertical-align:top;">' + esc(st.seq) + '. ' + esc(st.name) + gateTag + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid var(--admin-border-light);vertical-align:top;"><span style="color:' + badgeColor + ';">' + esc(st.status_label || '') + '</span>'
                              + (st.finish_text ? '<div style="color:var(--admin-text-muted);font-size:11px;margin-top:2px;">' + esc(st.finish_text) + '</div>' : '')
                              + '</td>'
                              + '<td style="white-space:nowrap;padding:5px 10px;border-bottom:1px solid var(--admin-border-light);color:var(--admin-text-secondary);vertical-align:top;">' + (st.handler_name ? esc(st.handler_name) : '<span style="color:var(--admin-text-muted);">-</span>') + '</td>'
                              + '<td style="padding:5px 10px;border-bottom:1px solid var(--admin-border-light);color:var(--admin-text-secondary);vertical-align:top;">' + opin + '</td>'
                              + '<td style="padding:5px 0;border-bottom:1px solid var(--admin-border-light);vertical-align:top;">' + attHtml + '</td></tr>';
                    });
                    html += '</table>';
                }

                // 3) 当前环节办理卡：结果 + 办理意见 + 附件 + 会员可见 + 接手人，一次提交
                if (curStage) {
                    var gate = parseInt(curStage.pay_gate, 10) === 1;
                    var unpaid = gate && !(trade && parseInt(trade.paid, 10) === 1);
                    html += '<div style="margin-top:18px;padding-top:14px;border-top:1px solid var(--admin-border);font-weight:600;color:var(--admin-heading);">当前环节办理 · ' + esc(curStage.name) + '</div>';
                    if (unpaid) {
                        html += '<div class="alert alert-error" style="margin:8px 0;">'
                              + '<strong>待收款：</strong>该环节涉及收款，交易记录仍为「' + esc(trade ? trade.pay_label : '无交易记录') + '」'
                              + (trade ? '，应收 ¥' + esc(trade.amount_text) : '') + '。办理意见里的「已到账」和上传凭证都不构成资金事实，'
                              + '请先 <a href="' + esc(urls.trade || '') + '" style="color:var(--admin-primary);">到「交易记录」确认线下收款</a>，或等待在线支付结果汇入。</div>';
                    }
                    html += '<form method="post" enctype="multipart/form-data" action="' + esc(urls.stage_handle || '') + '" onsubmit="return bizHandleCheck();" style="margin-top:8px;">'
                          + '<input type="hidden" name="id" value="' + esc(it.id) + '">'
                          + '<input type="hidden" name="stage_key" value="' + esc(curStage.stage_key) + '">'
                          + '<input type="hidden" id="bizHandleGate" value="' + (unpaid ? '1' : '0') + '">'
                          + csrfHidden()
                          + '<div style="margin-bottom:10px;"><label style="display:block;font-size:12px;color:var(--admin-text-secondary);margin-bottom:4px;">办理结果</label>'
                          + '<select name="action" id="bizHandleAction" style="width:100%;padding:6px 8px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-size:13px;box-sizing:border-box;">'
                          + '<option value="complete">通过 / 完成本环节</option>'
                          + '<option value="rollback">退回（补充材料）</option>'
                          + (parseInt(curStage.allow_skip, 10) === 1 && !gate ? '<option value="skip">跳过本环节</option>' : '')
                          + '<option value="terminate">终止业务</option>'
                          + (curStage.status === 3 || curStage.status === 4 ? '<option value="resume">恢复办理（不改结果）</option>' : '')
                          + '</select></div>'
                          + '<div style="margin-bottom:10px;"><label style="display:block;font-size:12px;color:var(--admin-text-secondary);margin-bottom:4px;">办理意见（环节级）<span id="bizHandleReq" style="color:var(--admin-danger);"></span></label>'
                          + '<textarea name="note" id="bizHandleNote" rows="3" style="width:100%;padding:8px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-size:13px;line-height:1.5;box-sizing:border-box;" placeholder="写清本环节的处理情况；退回、跳过、终止时必填"></textarea></div>'
                          + '<div style="margin-bottom:10px;"><label style="display:block;font-size:12px;color:var(--admin-text-secondary);margin-bottom:4px;">上传材料 / 回执（可选，会员可见可勾）</label>'
                          + '<input type="file" name="file" style="font-size:12px;">'
                          + ' <label style="font-size:12px;color:var(--admin-text-secondary);"><input type="checkbox" name="member_visible" value="1"> 会员可见</label>'
                          + (parseInt(curStage.need_material, 10) === 1 ? '<span style="font-size:11px;color:var(--admin-danger);margin-left:8px;">该环节要求材料后才能完成</span>' : '')
                          + '</div>'
                          + '<div style="margin-bottom:10px;"><label style="display:block;font-size:12px;color:var(--admin-text-secondary);margin-bottom:4px;">接手人 / 指派（可选）</label>'
                          + '<select name="handler_id" style="min-width:220px;padding:6px 8px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius-md);font-size:13px;">'
                          + '<option value="-1">不改动指派</option><option value="0">不指派</option>';
                    (it.admins || []).forEach(function (a) {
                        html += '<option value="' + esc(a.id) + '">' + esc(a.display_name || '') + '</option>';
                    });
                    html += '</select></div>'
                          + '<div style="display:flex;justify-content:flex-end;gap:8px;">'
                          + '<button type="submit" class="btn btn-sm btn-primary"' + (unpaid ? ' disabled title="请先确认收款再完成本环节"' : '') + '>提交办理</button>'
                          + '</div></form>';
                }

                body.innerHTML = html;
            })
            .catch(function () {
                body.innerHTML = '<p style="color:var(--admin-danger);">加载失败，请刷新后重试。</p>';
            });
    });
})();
</script>

<script>
(function () {
    var all = document.getElementById('bizCheckAll');
    if (!all) { return; }
    all.addEventListener('change', function () {
        var boxes = document.querySelectorAll('input[name="ids[]"]');
        for (var i = 0; i < boxes.length; i++) { boxes[i].checked = all.checked; }
    });
})();

/** CSRF 隐藏域：办理卡与业务审核区共用 */
function csrfHidden() {
    var t = document.querySelector('input[name="_token"]');
    return t ? '<input type="hidden" name="_token" value="' + t.value + '">' : '';
}

/** 一处办理卡提交前校验：必填意见、终止确认、收款门槛 */
function bizHandleCheck() {
    var act = document.getElementById('bizHandleAction');
    var note = document.getElementById('bizHandleNote');
    if (!act || !note) { return false; }
    var a = act.value;
    if (a !== 'complete' && a !== 'resume' && note.value.trim() === '') {
        alert('该操作必须填写办理意见');
        note.focus();
        return false;
    }
    var gate = document.getElementById('bizHandleGate');
    if (gate && gate.value === '1' && (a === 'complete' || a === 'skip')) {
        alert('该环节涉及收款，请先到「交易记录」确认收款（或等待在线支付结果汇入）');
        return false;
    }
    if (a === 'terminate' && !window.confirm('确认终止整个业务？该操作不可撤销。')) { return false; }
    return true;
}
</script>