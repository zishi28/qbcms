<?php
/**
 * 友情链接列表视图
 *
 * @var array $list
 * @var int $total
 * @var int $totalPages
 * @var int $page
 * @var int $pageSize
 * @var int $groupId
 * @var int $status
 * @var string $keyword
 * @var array $groups
 * @var array $admin
 */

$saved = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');

if (!function_exists('link_page_url')) {
    function link_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        $gid = (int)input('gid', 0, 'get');
        $status = (int)input('status', -1, 'get');
        $keyword = trim((string)input('keyword', '', 'get'));
        if ($gid > 0) $params['gid'] = $gid;
        if ($status >= 0) $params['status'] = $status;
        if ($keyword !== '') $params['keyword'] = $keyword;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Link', 'index', $params);
    }
}

if (!function_exists('link_status_text')) {
    function link_status_text($s) {
        return $s == 1 ? '<span class="badge badge-success">已通过</span>' : '<span class="badge badge-muted">待审核</span>';
    }
}
if (!function_exists('link_type_text')) {
    function link_type_text($t) {
        return $t == 1 ? '图片链接' : '文字链接';
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 操作成功！</strong></div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>✓ 删除成功！</strong></div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>友情链接</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条链接</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Link', 'settings'); ?>" class="btn btn-secondary">设置</a>
        <a href="<?php echo admin_url('Link', 'create'); ?>" class="btn btn-primary">+ 添加链接</a>
        <a href="<?php echo admin_url('LinkGroup'); ?>" class="btn btn-secondary">分组管理</a>
    </div>
</div>

<!-- 筛选栏 -->
<div class="filter-bar">
    <form method="get" action="<?php echo admin_url('Link'); ?>">
        <input type="hidden" name="c" value="Link">
        <input type="hidden" name="a" value="index">
        <select name="gid" class="form-select-inline">
            <option value="0">-- 全部分组 --</option>
            <?php foreach ($groups as $g): ?>
            <option value="<?php echo (int)$g['id']; ?>" <?php echo $groupId === (int)$g['id'] ? 'selected' : ''; ?>>
                <?php echo e($g['name']); ?>
            </option>
            <?php endforeach; ?>
        </select>
        <select name="status" class="form-select-inline">
            <option value="-1" <?php echo $status === -1 ? 'selected' : ''; ?>>全部状态</option>
            <option value="0" <?php echo $status === 0 ? 'selected' : ''; ?>>待审核</option>
            <option value="1" <?php echo $status === 1 ? 'selected' : ''; ?>>已通过</option>
        </select>
        <input type="text" name="keyword" value="<?php echo e($keyword); ?>" placeholder="搜索名称/URL..." class="search-input">
        <button type="submit" class="btn btn-secondary">筛选</button>
        <?php if ($groupId > 0 || $status !== -1 || !empty($keyword)): ?>
        <a href="<?php echo admin_url('Link'); ?>" class="btn btn-link">重置</a>
        <?php endif; ?>
    </form>
    <?php echo admin_page_size($pageSize, admin_url("Link","index",["gid"=>(int)$groupId,"status"=>(int)$status,"keyword"=>$keyword]), [], false); ?>
</div>

<form method="post" action="<?php echo admin_url('Link', 'batch'); ?>" id="batchForm">
    <div class="panel">
        <!-- 批量操作栏（勾选后显示） -->
        <div class="batch-bar" id="batchBar" style="display:none;">
            <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
            <button type="submit" name="action" value="approve" class="btn-batch btn-batch-show" onclick="return confirmBatch('审核通过');">批量通过</button>
            <button type="submit" name="action" value="disable" class="btn-batch btn-batch-hide" onclick="return confirmBatch('禁用');">批量禁用</button>
            <button type="submit" name="action" value="delete" class="btn-batch btn-batch-delete" onclick="return confirmBatch('删除');">批量删除</button>
        </div>
        <div class="panel-body u-p0">
            <table class="data-table" id="linkTable">
                <thead>
                    <tr>
                        <th style="width: 40px;"><input type="checkbox" id="checkAll"></th>
                        <th class="w-60">排序</th>
                        <th class="w-120">名称</th>
                        <th>URL</th>
                        <th class="w-100">分组</th>
                        <th class="w-80">类型</th>
                        <th class="w-80">状态</th>
                        <th class="w-140">时间</th>
                        <th class="w-120">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($list)): ?>
                    <?php echo admin_empty_row(9, '暂无链接'); ?>
                    <?php else: ?>
                        <?php foreach ($list as $row): ?>
                        <tr data-id="<?php echo (int)$row['id']; ?>">
                            <td class="u-center"><input type="checkbox" name="ids[]" value="<?php echo (int)$row['id']; ?>" class="row-check"></td>
                            <td class="u-center"><?php echo (int)$row['sort_order']; ?></td>
                            <td>
                                <?php if (!empty($row['logo']) && $row['type'] == 1): ?>
                                <img src="<?php echo e($row['logo']); ?>" alt="" style="max-width: 80px; max-height: 30px; display: block; margin-bottom: 4px;">
                                <?php endif; ?>
                                <?php echo e($row['name']); ?>
                            </td>
                            <td><a href="<?php echo e($row['url']); ?>" target="_blank" class="link-url"><?php echo e($row['url']); ?></a></td>
                            <td><?php echo e($row['group_name'] ?? '未分组'); ?></td>
                            <td><?php echo link_type_text((int)$row['type']); ?></td>
                            <td><?php echo link_status_text((int)$row['status']); ?></td>
                            <td><?php echo format_time($row['create_time'], 'Y-m-d H:i'); ?></td>
                            <td style="white-space: nowrap;">
                                <a href="<?php echo admin_url('Link', 'edit', ['id' => $row['id']]); ?>" class="btn btn-sm">编辑</a>
                                <a href="<?php echo admin_url('Link', 'delete', ['id' => $row['id']]); ?>" class="btn btn-sm btn-danger" onclick="return confirm('确定删除该链接吗？')">删除</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    </form>

<!-- 分页 -->

<?php echo admin_pagination($page, $totalPages, function ($p) use ($pageSize) { return link_page_url($p, $pageSize); }); ?>

<script>
(function() {

    window.confirmBatch = function(actionText) {
        var checked = document.querySelectorAll('.row-check:checked');
        if (checked.length === 0) {
            alert('请先选择要操作的条目');
            return false;
        }
        return confirm('确定' + actionText + '选中的 ' + checked.length + ' 项吗？');
    };
})();


</script>
