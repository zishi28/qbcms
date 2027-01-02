<?php
/**
 * tags列表视图
 *
 * 接收变量：
 * @var array $tags 当前页tags列表（含 id, name, count, create_time）
 * @var int $total tags总数
 * @var int $totalPages 总页数
 * @var int $page 当前页
 * @var int $pageSize 每页条数
 * @var array $allTags 全部tags（合并面板使用，不受分页限制）
 * @var array $templates 可选模板列表 [key => name]
 * @var string $globalTemplate 当前全局模板
 * @var array $admin 管理员信息
 */

$saved   = (int)input('saved', 0, 'get');
$deleted = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');

if (!function_exists('tag_page_url')) {
    function tag_page_url($page, $pageSize = 0) {
        $params = ['page' => $page];
        if ($pageSize > 0) $params['pageSize'] = $pageSize;
        return admin_url('Tag', 'index', $params);
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>操作成功！</strong> tags信息已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> tags及其关联已删除（文章不受影响）。</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>tags管理</h2>
        <p class="page-desc">管理文章tags，支持编辑、合并和删除。删除tags仅移除关联，不影响文章本身。共 <?php echo (int)$total; ?> 个tags。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Tag', 'settings'); ?>" class="btn btn-secondary">设置</a>
        <a href="<?php echo admin_url('Tag', 'create'); ?>" class="btn btn-primary">+ 添加tags</a>
    </div>
</div>

<!-- 批量提示 + 分页条数 -->
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:12px;">
    <span class="u-fs-13 u-muted">勾选tags后可使用批量删除，删除仅移除文章关联，不影响文章本身。</span>
    <?php echo admin_page_size($pageSize, admin_url('Tag', 'index'), [], false); ?>
</div>

<!-- ===== tags列表 ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>tags列表（共 <?php echo (int)$total; ?> 个）</h3>
    </div>
    <!-- 批量操作栏 -->
    <div class="batch-bar" id="batchBar" style="display:none;">
        <span class="batch-count">已选 <strong id="batchCount">0</strong> 项</span>
        <form method="post" action="<?php echo admin_url('Tag', 'batchDelete'); ?>" class="batch-form" onsubmit="return confirmBatch(this, '删除');">
            <input type="hidden" name="ids" id="batchDeleteIds" value="">
            <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
        </form>
    </div>
    <div class="panel-body u-p0">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 30px;"><input type="checkbox" id="checkAll" title="全选"></th>
                    <th class="w-60">ID</th>
                    <th>tags名称</th>
                    <th class="w-120">关联文章数</th>
                    <th class="w-160">创建时间</th>
                    <th class="w-180">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tags)): ?>
                <?php echo admin_empty_row(6, '暂无tags，点击右上角"添加tags"创建第一个tags'); ?>
                <?php else: ?>
                    <?php foreach ($tags as $tag): ?>
                    <tr>
                        <td class="u-center"><input type="checkbox" name="ids[]" value="<?php echo (int)$tag['id']; ?>" class="row-check"></td>
                        <td class="u-center"><?php echo (int)$tag['id']; ?></td>
                        <td>
                            <span class="tag-name"><?php echo e($tag['name']); ?></span>
                        </td>
                        <td class="u-center">
                            <?php $cnt = (int)$tag['count']; ?>
                            <span class="badge <?php echo $cnt > 0 ? 'badge-success' : 'badge-muted'; ?>"><?php echo $cnt; ?></span>
                        </td>
                        <td><?php echo !empty($tag['create_time']) ? date('Y-m-d H:i', $tag['create_time']) : '-'; ?></td>
                        <td class="td-actions">
                            <a href="<?php echo admin_url('Tag', 'edit', ['id' => $tag['id']]); ?>" class="btn-mini">编辑</a>
                            <a href="<?php echo admin_url('Tag', 'delete', ['id' => $tag['id']]); ?>"
                               class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定删除tags「<?php echo e($tag['name']); ?>」吗？删除后该tags与文章的关联将全部移除，文章本身不受影响。');">删除</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->

<?php echo admin_pagination($page, $totalPages, function ($p) use ($pageSize) { return tag_page_url($p, $pageSize); }); ?>

<!-- ===== 合并tags ===== -->
<div class="panel" id="merge-panel">
    <div class="panel-header">
        <h3>合并tags</h3>
    </div>
    <div class="panel-body">
        <p class="merge-desc">将一个tags合并到另一个tags中。合并后源tags将被删除，其关联的文章自动转归目标tags。<strong>文章本身不受影响。</strong></p>
        <form method="post" action="<?php echo admin_url('Tag', 'merge'); ?>" id="merge-form" onsubmit="return validateMerge();">
            <div class="merge-row">
                <div class="merge-field">
                    <label>源tags（将被删除）</label>
                    <select name="source_id" id="source_id">
                        <option value="">-- 选择源tags --</option>
                        <?php foreach ($allTags as $tag): ?>
                        <option value="<?php echo (int)$tag['id']; ?>"><?php echo e($tag['name']); ?>（<?php echo (int)$tag['count']; ?>篇）</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="merge-arrow">&rarr;</div>
                <div class="merge-field">
                    <label>目标tags（保留并合并）</label>
                    <select name="target_id" id="target_id">
                        <option value="">-- 选择目标tags --</option>
                        <?php foreach ($allTags as $tag): ?>
                        <option value="<?php echo (int)$tag['id']; ?>"><?php echo e($tag['name']); ?>（<?php echo (int)$tag['count']; ?>篇）</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="merge-submit">
                    <button type="submit" class="btn btn-warning">合并</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ===== 全局模板设置 ===== -->
<div class="panel" id="template-panel">
    <div class="panel-header">
        <h3>tags列表页模板</h3>
    </div>
    <div class="panel-body">
        <p class="template-desc">设置所有tags的文章列表页统一使用的模板文件。模板需位于 <code>template/default</code> 目录下，保存后对所有tags生效。</p>
        <form method="post" action="<?php echo admin_url('Tag', 'setGlobalTemplate'); ?>" id="template-form">
            <div class="template-row">
                <div class="template-field">
                    <label>选择模板</label>
                    <select name="global_template" class="template-select">
                        <option value="">-- 使用默认模板(tag_list.html) --</option>
                        <?php foreach ($templates as $tplName): ?>
                        <option value="<?php echo e($tplName); ?>"
                                <?php echo $globalTemplate === $tplName ? 'selected' : ''; ?>>
                            <?php echo e($tplName); ?>.html
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="template-submit">
                    <button type="submit" class="btn btn-primary">保存模板设置</button>
                </div>
            </div>
        </form>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th {
    background: var(--admin-surface-alt); padding: 10px 12px; text-align: left;
    font-size: 13px; color: var(--admin-text-secondary); font-weight: 500;
    border-bottom: 1px solid var(--admin-border);
}
.data-table tbody tr:hover { background: #f7f9fc; }
.data-table .tag-name { font-weight: 500; }

.badge {
    display: inline-block; padding: 1px 8px; border-radius: 10px;
    font-size: 12px; font-weight: normal; line-height: 1.6;
}
.badge-success { background: var(--admin-success-bg); color: #52c41a; }

.btn-mini, .btn-danger-mini {
    display: inline-block; padding: 3px 10px; font-size: 12px;
    border-radius: 3px; text-decoration: none; margin-right: 4px;
    border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface);
}
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }

/* 合并面板 */
.merge-desc { font-size: 13px; color: var(--admin-text-secondary); margin-bottom: 16px; line-height: 1.6; }
.merge-row {
    display: flex; align-items: flex-end; gap: 16px; flex-wrap: wrap;
}
.merge-field { flex: 1; min-width: 200px; }
.merge-field label { display: block; margin-bottom: 6px; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; }
.merge-field select {
    width: 100%; padding: 8px 12px; border: 1px solid var(--admin-border-light); border-radius: 4px;
    font-size: 14px; color: var(--admin-text); background: var(--admin-surface);
}
.merge-arrow { font-size: 24px; color: var(--admin-text-muted); padding-bottom: 8px; }
.merge-submit { padding-bottom: 0; }
.btn-warning {
    padding: 8px 20px; font-size: 14px; border-radius: 4px;
    background: var(--admin-primary); border: 1px solid var(--admin-primary); color: var(--admin-surface);
    cursor: pointer; font-weight: 500;
}
.btn-warning:hover { background: #3B5AEC; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header h3 { font-size: 15px; color: var(--admin-text); margin: 0; }

/* 全局模板设置面板 */
.template-desc { font-size: 13px; color: var(--admin-text-secondary); margin-bottom: 16px; line-height: 1.6; }
.template-desc code {
    background: var(--admin-surface-alt); padding: 1px 6px; border-radius: 3px;
    font-size: 12px; color: #d46b08; font-family: monospace;
}
.template-row { display: flex; align-items: flex-end; gap: 16px; flex-wrap: wrap; }
.template-field { flex: 1; min-width: 300px; }
.template-field label { display: block; margin-bottom: 6px; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; }
.template-field select {
    width: 100%; padding: 8px 12px; border: 1px solid var(--admin-border-light); border-radius: 4px;
    font-size: 14px; color: var(--admin-text); background: var(--admin-surface);
}
.template-submit { padding-bottom: 0; }
.template-submit .btn-primary {
    padding: 8px 20px; font-size: 14px; border-radius: 4px;
    background: var(--admin-primary); border: 1px solid var(--admin-primary); color: var(--admin-surface);
    cursor: pointer; font-weight: 500;
}
.template-submit .btn-primary:hover { background: #3B5AEC; }
</style>

<script>
function validateMerge() {
    var src = document.getElementById('source_id').value;
    var tgt = document.getElementById('target_id').value;
    if (!src || !tgt) {
        alert('请选择源tags和目标tags');
        return false;
    }
    if (src === tgt) {
        alert('源tags和目标tags不能相同');
        return false;
    }
    var srcText = document.getElementById('source_id').options[document.getElementById('source_id').selectedIndex].text;
    var tgtText = document.getElementById('target_id').options[document.getElementById('target_id').selectedIndex].text;
    return confirm('确定将「' + srcText + '」合并到「' + tgtText + '」吗？合并后源tags将被删除，其关联文章自动转归目标tags。');
}

// 批量操作：全选 / 行选 / 计数
(function() {

    window.confirmBatch = function(form, actionName) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) {
            alert('请先选择要操作的条目');
            return false;
        }
        return confirm('确定' + actionName + '选中的 ' + ids.split(',').length + ' 项吗？删除后tags与文章的关联将全部移除，文章本身不受影响。');
    };
})();
</script>
