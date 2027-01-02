<?php
/**
 * 回收站列表视图
 *
 * 接收变量：
 * @var array $list 回收站记录列表
 * @var int $total 总数
 * @var int $totalPages 总页数
 * @var int $page 当前页
 * @var int $pageSize 每页条数
 * @var string $typeFilter 当前筛选类型
 * @var array $types 类型列表（key => label）
 * @var array $admin 管理员信息
 */

$restored  = (int)input('restored', 0, 'get');
$destroyed = (int)input('destroyed', 0, 'get');
$cleared   = (int)input('cleared', 0, 'get');
$errorMsg  = input('error', '', 'get');

// 构建分页 URL（保留类型筛选）
if (!function_exists('recycle_page_url')) {
    function recycle_page_url($page, $typeFilter, $pageSize = 0) {
        $params = ['page' => $page];
        if (!empty($typeFilter)) $params['type'] = $typeFilter;
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Recycle', 'index', $params);
    }
}
?>

<?php if (!empty($restored)): ?>
<div class="alert alert-success"><strong>✓ 恢复成功！</strong> 记录已还原到原表。</div>
<?php endif; ?>
<?php if (!empty($destroyed)): ?>
<div class="alert alert-success"><strong>✓ 彻底删除成功！</strong> 记录已永久删除。</div>
<?php endif; ?>
<?php if (!empty($cleared)): ?>
<div class="alert alert-success"><strong>✓ 清空成功！</strong> 回收站已全部清空。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>回收站</h2>
        <p class="page-desc">共 <?php echo (int)$total; ?> 条记录</p>
    </div>
    <div class="page-header-right">
        <?php if (!empty($list)): ?>
        <a href="<?php echo admin_url('Recycle', 'clearAll'); ?>"
           class="btn btn-danger"
           onclick="return confirm('确定清空回收站吗？所有记录将被永久删除，此操作不可恢复。');">清空回收站</a>
        <?php endif; ?>
    </div>
</div>

<!-- 筛选器 + 分页条数 -->
<div class="panel" style="margin-bottom: 12px;">
    <div class="panel-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <form method="get" action="" class="filter-bar">
            <input type="hidden" name="c" value="Recycle">
            <input type="hidden" name="a" value="index">
            <div class="filter-group">
                <label>内容类型</label>
                <select name="type" onchange="this.form.submit()">
                    <option value="" <?php echo $typeFilter === '' ? 'selected' : ''; ?>>全部类型</option>
                    <?php foreach ($types as $key => $label): ?>
                    <option value="<?php echo e($key); ?>" <?php echo $typeFilter === $key ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
        <?php echo admin_page_size($pageSize, admin_url("Recycle","index",["type"=>$typeFilter]), [], false); ?>
    </div>
</div>

<!-- 回收站表格 -->
<div class="panel">
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="w-50">ID</th>
                    <th class="w-80">类型</th>
                    <th>标题/摘要</th>
                    <th class="w-100">删除人</th>
                    <th class="w-150">删除时间</th>
                    <th class="w-180">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list)): ?>
                <?php echo admin_empty_row(6, '回收站为空'); ?>
                <?php else: ?>
                    <?php foreach ($list as $row): ?>
                    <tr>
                        <td class="u-center"><?php echo (int)$row['id']; ?></td>
                        <td>
                            <span class="badge badge-type-<?php echo e($row['type']); ?>"><?php echo e($row['type_label']); ?></span>
                        </td>
                        <td class="u-fs-13 u-secondary">
                            <?php echo e(mb_substr($row['title'], 0, 80)); ?>
                            <?php if (mb_strlen($row['title']) > 80) echo '...'; ?>
                        </td>
                        <td class="u-fs-12 u-muted"><?php echo e($row['admin_name']); ?></td>
                        <td class="u-fs-12 u-muted"><?php echo e($row['delete_time_str']); ?></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Recycle', 'restore', ['id' => $row['id']]); ?>"
                               class="btn-mini">恢复</a>
                            <a href="<?php echo admin_url('Recycle', 'destroy', ['id' => $row['id']]); ?>"
                               class="btn-danger-mini"
                               onclick="return confirm('确定彻底删除吗？彻底删除后不可恢复。');">彻底删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->

<?php echo admin_pagination($page, $totalPages, function ($p) use ($typeFilter, $pageSize) { return recycle_page_url($p, $typeFilter, $pageSize); }); ?>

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
.badge-type-article { background: var(--admin-info-bg); color: #1890ff; }
.badge-type-comment { background: #f6ffed; color: #52c41a; }
.badge-type-guestbook { background: #fff7e6; color: #fa8c16; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; text-decoration: none; margin-right: 4px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }
.btn-danger:hover { background: #ff7875; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin-top: 20px; }
.page-link:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.page-info { margin-left: 12px; font-size: 13px; color: var(--admin-text-muted); }
</style>
