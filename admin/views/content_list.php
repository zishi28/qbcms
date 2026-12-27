<?php
/**
 * 动态内容列表视图（字段驱动）
 *
 * 接收变量：
 * @var string $modelName 模型标识
 * @var array  $modelDef  模型定义
 * @var array  $controls  字段表单描述（field => ['label','type','input',...]）
 * @var array  $rows      当前页内容行（已按字段类型 hydrate）
 * @var array  $pager     ['list','total','page','perPage','totalPages']
 * @var string $keyword   当前搜索关键词
 * @var int    $categoryId   当前栏目作用域（0 表示不限）
 * @var string $categoryName 当前栏目名称
 * @var array  $admin     管理员信息
 *
 * 说明：删除走真实 POST 表单（后台 layout 的自动 POST 改写不覆盖 contentDelete）。
 */

$saved    = (int)input('saved', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$errorMsg = input('error', '', 'get');
$warnMsg  = input('warn', '', 'get');

$categoryId   = isset($categoryId) ? (int)$categoryId : 0;
$categoryName = isset($categoryName) ? (string)$categoryName : '';

$modelTitle = isset($modelDef['title']) && $modelDef['title'] !== '' ? $modelDef['title'] : $modelName;
$modelDesc  = isset($modelDef['description']) ? (string)$modelDef['description'] : '';
$total      = isset($pager['total']) ? (int)$pager['total'] : 0;
$page       = isset($pager['page']) ? (int)$pager['page'] : 1;
$totalPages = isset($pager['totalPages']) ? (int)$pager['totalPages'] : 0;
// 模型特性开关（置顶 / 推荐）：启用后在列表增加「特性」列
$listOpts   = (isset($modelDef['options']) && is_array($modelDef['options'])) ? $modelDef['options'] : [];
$featureTop = !empty($listOpts['feature_top']);
$featureRec = !empty($listOpts['feature_recommend']);
$hasFeature = ($featureTop || $featureRec);
// 列表只展示关键字段（完整字段在编辑页），避免图片/富文本等宽字段把页面撑破
$listFields = (isset($listFields) && is_array($listFields) && !empty($listFields)) ? $listFields : $controls;
$bizCounts     = isset($bizCounts) && is_array($bizCounts) ? $bizCounts : [];
$bizCountLabel = isset($bizCountLabel) ? (string)$bizCountLabel : '';
$hasBizCount   = ($bizCountLabel !== '');
// 批量操作能力：有 status 字段才能批量改显示/隐藏；有 category_id 才能批量移动
$hasStatus   = isset($hasStatus) ? (bool)$hasStatus : true;
$moveCats    = isset($moveCats) && is_array($moveCats) ? $moveCats : [];
// 列表不再支持整行拖拽排序（2026-12-06 用户指示取消；图片顺序改在相册编辑页内拖拽图集卡片）
$sortable = false;
// 封面图列：模型有图片字段时展示（相册与文章列表看齐：封面图 + 统一按钮到右侧）
$coverImageField = '';
$coverGalleryField = '';
foreach ($controls as $cfName => $cfCtrl) {
    $cfType = isset($cfCtrl['type']) ? (string)$cfCtrl['type'] : '';
    if ($cfType === 'image' && $coverImageField === '') { $coverImageField = $cfName; }
    if ($cfType === 'images' && $coverGalleryField === '') { $coverGalleryField = $cfName; }
}
$hasCoverCol = ($coverImageField !== '' || $coverGalleryField !== '');
if ($hasCoverCol && !function_exists('cm_row_cover')) {
    /**
     * 取一条记录的封面图：优先图片字段（如 cover），否则取图集字段首图（兼容 JSON / 逗号串 / 数组）
     */
    function cm_row_cover(array $row, $imageField, $galleryField)
    {
        if ($imageField !== '' && !empty($row[$imageField])) { return (string)$row[$imageField]; }
        if ($galleryField !== '' && !empty($row[$galleryField])) {
            $g = $row[$galleryField];
            if (is_array($g)) {
                foreach ($g as $it) {
                    if (is_array($it) && !empty($it['image'])) { return (string)$it['image']; }
                    if (is_string($it) && trim($it) !== '') { return trim($it); }
                }
                return '';
            }
            $s = trim((string)$g);
            $arr = json_decode($s, true);
            if (is_array($arr)) {
                foreach ($arr as $it) {
                    if (is_array($it) && !empty($it['image'])) { return (string)$it['image']; }
                }
                return '';
            }
            $parts = array_values(array_filter(array_map('trim', explode(',', $s))));
            return $parts ? (string)$parts[0] : '';
        }
        return '';
    }
}
// 勾选列 + ID + 封面列 + 字段列 + 关联数 + 访问范围 + 操作（状态与特性按钮统一并入右侧操作列，不再单独成列）
$colCount      = count($listFields) + 4 + ($hasCoverCol ? 1 : 0) + ($hasBizCount ? 1 : 0);

if (!function_exists('cm_model_page_url')) {
    function cm_model_page_url($modelName, $page, $keyword = '', $categoryId = 0)
    {
        $params = ['name' => $modelName, 'page' => $page];
        if ($keyword !== '') {
            $params['keyword'] = $keyword;
        }
        if ($categoryId > 0) {
            $params['category_id'] = $categoryId;
        }
        return admin_url('ContentModel', 'content', $params);
    }
}

if (!function_exists('cm_cell_text')) {
    /** 字段值 → 列表单元格展示文本 */
    function cm_cell_text($type, $value)
    {
        if ($type === 'bool') {
            return $value ? '是' : '否';
        }
        if (is_array($value)) {
            $value = implode(', ', array_map('strval', $value));
        }
        if ($value === null) {
            return '';
        }
        $value = (string)$value;
        if ($type === 'editor' || $type === 'textarea' || $type === 'json') {
            $value = strip_tags($value);
        }
        $value = trim(preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value) > 40) {
            $value = mb_substr($value, 0, 40) . '…';
        }
        return $value;
    }
}
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 内容已保存。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 内容已删除。</div>
<?php endif; ?>
<?php if ($warnMsg !== ''): ?>
<div class="alert" style="background:#fff8e6;border:1px solid #f0d59a;color:#7a5b12;">
    <strong>提示：</strong><?php echo e($warnMsg); ?>
</div>
<?php endif; ?>
<?php if (!empty($errorMsg)): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo e($modelTitle); ?> · 内容管理</h2>
        <p class="page-desc">
            <?php if ($modelDesc !== ''): ?><?php echo e($modelDesc); ?> · <?php endif; ?>
            共 <?php echo (int)$total; ?> 条内容
            <?php if ($categoryId > 0): ?>
            · 仅显示「<?php echo e($categoryName !== '' ? $categoryName : ('#' . $categoryId)); ?>」的内容
            <a href="<?php echo admin_url('ContentModel', 'content', ['name' => $modelName]); ?>">查看全部</a>
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo $categoryId > 0 ? admin_url('ContentModel', 'contentCreate', ['name' => $modelName, 'category_id' => $categoryId]) : admin_url('ContentModel', 'contentCreate', ['name' => $modelName]); ?>" class="btn-primary">+ 新增<?php echo e($modelTitle); ?></a>
        <a href="<?php echo admin_url('ContentModel', 'edit', ['name' => $modelName]); ?>" class="btn-plain">模型设置</a>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <div class="cm-list-title">
            <h3><?php echo e($modelTitle); ?> 列表</h3>
            <span class="cm-list-hint">列表仅显示关键字段，完整内容请点击「编辑」查看</span>
        </div>
        <form method="get" action="<?php echo admin_url('ContentModel', 'content'); ?>" class="cm-search">
            <input type="hidden" name="c" value="ContentModel">
            <input type="hidden" name="a" value="content">
            <input type="hidden" name="name" value="<?php echo e($modelName); ?>">
            <?php if ($categoryId > 0): ?>
            <input type="hidden" name="category_id" value="<?php echo (int)$categoryId; ?>">
            <?php endif; ?>
            <input type="text" name="keyword" value="<?php echo e($keyword); ?>" placeholder="搜索关键词">
            <button type="submit" class="btn-plain">搜索</button>
            <?php if ($keyword !== ''): ?>
            <a href="<?php echo admin_url('ContentModel', 'content', $categoryId > 0 ? ['name' => $modelName, 'category_id' => $categoryId] : ['name' => $modelName]); ?>" class="btn-plain">重置</a>
            <?php endif; ?>
        </form>
    </div>
<div class="panel-body">
        <div class="batch-bar" id="cmBatchBar" style="display:none;">
            <label class="cm-batch-all"><input type="checkbox" id="cmCheckAll"> 全选本页</label>
            <span class="batch-count">已选 <strong id="cmBatchCount">0</strong> 项</span>
            <?php if ($hasStatus): ?>
            <form method="post" action="<?php echo admin_url('ContentModel', 'batchStatus', ['name' => $modelName]); ?>" class="batch-form" data-action="修改显示状态" onsubmit="return cmConfirmBatch(this, event);">
                <input type="hidden" name="ids" value="">
                <button type="submit" name="status" value="1" class="btn-batch btn-batch-show">批量显示</button>
                <button type="submit" name="status" value="0" class="btn-batch btn-batch-hide">批量隐藏</button>
            </form>
            <?php endif; ?>
            <?php if ($featureTop || $featureRec): ?>
            <form method="post" action="<?php echo admin_url('ContentModel', 'batchFlag', ['name' => $modelName]); ?>" class="batch-form" data-action="设置置顶/推荐" onsubmit="return cmConfirmBatch(this, event);">
                <input type="hidden" name="ids" value="">
                <input type="hidden" name="value" value="1">
                <input type="hidden" name="category_id" value="<?php echo (int)$categoryId; ?>">
                <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
                <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
                <?php if ($featureTop): ?><button type="submit" name="flag" value="is_top" class="btn-batch btn-batch-hide">批量置顶</button><?php endif; ?>
                <?php if ($featureRec): ?><button type="submit" name="flag" value="is_recommend" class="btn-batch btn-batch-show">批量推荐</button><?php endif; ?>
            </form>
            <form method="post" action="<?php echo admin_url('ContentModel', 'batchFlag', ['name' => $modelName]); ?>" class="batch-form" data-action="取消置顶/推荐" onsubmit="return cmConfirmBatch(this, event);">
                <input type="hidden" name="ids" value="">
                <input type="hidden" name="value" value="0">
                <input type="hidden" name="category_id" value="<?php echo (int)$categoryId; ?>">
                <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
                <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
                <?php if ($featureTop): ?><button type="submit" name="flag" value="is_top" class="btn-batch">取消置顶</button><?php endif; ?>
                <?php if ($featureRec): ?><button type="submit" name="flag" value="is_recommend" class="btn-batch">取消推荐</button><?php endif; ?>
            </form>
            <?php endif; ?>
            <?php if (!empty($moveCats)): ?>
            <form method="post" action="<?php echo admin_url('ContentModel', 'batchMove', ['name' => $modelName]); ?>" class="batch-form" onsubmit="return cmConfirmBatchMove(this);">
                <input type="hidden" name="ids" value="">
                <select name="target_cid" id="cmBatchCid" class="cm-batch-select cat-tree-select">
                    <option value="0">-- 移动到栏目 --</option>
                    <?php foreach ($moveCats as $cat): ?>
                    <option value="<?php echo (int)$cat['id']; ?>" data-name="<?php echo e($cat['name']); ?>"><?php echo e((isset($cat['level_prefix']) ? $cat['level_prefix'] : '') . (string)$cat['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn-batch btn-batch-move">批量移动</button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?php echo admin_url('ContentModel', 'batchDelete', ['name' => $modelName]); ?>" class="batch-form" data-action="批量删除" onsubmit="return cmConfirmBatch(this, event);">
                <input type="hidden" name="ids" value="">
                <button type="submit" class="btn-batch btn-batch-delete">批量删除</button>
            </form>
        </div>
        <div class="cm-table-scroll">
        <table class="data-table">
            <thead>
<tr>
                    <th style="width: 40px;"><input type="checkbox" id="cmCheckAllTop" title="全选本页"></th>
                    <th style="width: 70px;">ID</th>
                    <?php if ($hasCoverCol): ?>
                    <th style="width: 78px;">封面</th>
                    <?php endif; ?>
                    <?php foreach ($listFields as $fname => $ctrl): ?>
                    <th title="<?php echo e(isset($ctrl['label']) && $ctrl['label'] !== '' ? $ctrl['label'] : $fname); ?>"><?php echo e(isset($ctrl['label']) && $ctrl['label'] !== '' ? $ctrl['label'] : $fname); ?></th>
                    <?php endforeach; ?>
<?php if ($hasBizCount): ?>
                    <th style="width: 84px;"><?php echo e($bizCountLabel); ?></th>
                    <?php endif; ?>
                    <th style="width: 92px;">访问范围</th>
                    <th style="width: 400px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                <tr>
                    <td colspan="<?php echo (int)$colCount; ?>" style="text-align: center; padding: 40px; color: var(--admin-text-muted);">
                        <?php if ($keyword !== ''): ?>
                        没有匹配「<?php echo e($keyword); ?>」的内容，请更换关键词或重置搜索
                        <?php else: ?>
                        暂无内容，点击右上角"新增<?php echo e($modelTitle); ?>"添加第一条
                        <?php endif; ?>
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($rows as $row): ?>
                    <?php $rid = isset($row['id']) ? (int)$row['id'] : 0; ?>
<tr>
                        <td style="text-align: center;">
                            
                            <input type="checkbox" class="cm-check" value="<?php echo (int)$rid; ?>" title="选择这一条">
                        </td>
<td><?php echo (int)$rid; ?></td>
                        <?php if ($hasCoverCol): ?>
                        <?php $cv = cm_row_cover($row, $coverImageField, $coverGalleryField); ?>
                        <td style="text-align: center;">
                            <?php if ($cv !== ''): ?>
                            <img src="<?php echo e($cv); ?>" alt="" style="width:64px;height:48px;object-fit:cover;border-radius:var(--admin-radius);display:block;margin:0 auto;">
                            <?php else: ?>
                            <span style="color:#bbb;">无</span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <?php foreach ($listFields as $fname => $ctrl): ?>
                        <?php
                        $ftype = isset($ctrl['type']) ? (string)$ctrl['type'] : 'text';
                        $fval  = array_key_exists($fname, $row) ? $row[$fname] : '';
                        $text  = cm_cell_text($ftype, $fval);
                        ?>
                        <td title="<?php echo e($text); ?>">
                            <?php if ($text === ''): ?>
                            <span style="color: #bbb;">-</span>
                            <?php elseif ($ftype === 'image' || $ftype === 'images' || $ftype === 'file'): ?>
                            <span class="cm-cell-img"><?php echo $ftype === 'file' ? '文件' : '图'; ?></span>
                            <?php elseif ($ftype === 'bool'): ?>
                            <?php echo $text === '是' ? '<span class="badge badge-success">是</span>' : '<span class="badge badge-muted">否</span>'; ?>
                            <?php else: ?>
                            <?php echo e($text); ?>
                            <?php endif; ?>
                        </td>
                        <?php endforeach; ?>
<?php if ($hasBizCount): ?>
                        <td>
                            <?php $bc = isset($bizCounts[$rid]) ? (int)$bizCounts[$rid] : 0; ?>
                            <?php if ($bc > 0): ?>
                            <a href="<?php echo admin_url('Business', 'index', ['status' => -1, 'biz_type' => 'apply']); ?>" title="查看业务工作台"><?php echo $bc; ?></a>
                            <?php else: ?>
                            <span style="color:#bbb;">0</span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <?php
                        // 访问范围：一眼看出哪些内容收紧了可见性（规则来自 visibility 列，空 = 跟随栏目）
                        $visDesc = '';
                        if (array_key_exists('visibility', $row)) {
                            $visPol = \qbcms\Core\Visibility::fromRow($row, 'visibility');
                            if ($visPol !== null && !\qbcms\Core\Visibility::isBlank($visPol)) {
                                $visDesc = \qbcms\Core\Visibility::describe($visPol);
                            }
                        }
                        ?>
                        <td style="white-space: nowrap;">
                            <?php if ($visDesc === ''): ?>
                            <span style="color:#bbb;" title="跟随栏目/模型设置">公开</span>
                            <?php else: ?>
                            <span class="badge badge-warning" title="<?php echo e($visDesc); ?>">受限</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-actions">
                            <?php /* 状态：显示 / 隐藏 一体按钮，文字即当前状态，点击切换；回跳保留当前栏目/搜索/页码 */ ?>
                            <?php if ($hasStatus): ?>
                            <?php $stOn = !isset($row['status']) || (int)$row['status'] === 1; ?>
                            <form method="post" action="<?php echo admin_url('ContentModel', 'contentStatus', ['name' => $modelName, 'id' => $rid]); ?>">
                                <input type="hidden" name="category_id" value="<?php echo (int)$categoryId; ?>">
                                <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
                                <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
                                <button type="submit" class="btn-mini<?php echo $stOn ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $stOn ? '当前为显示，点击隐藏' : '当前为隐藏，点击显示'; ?>"
                                        aria-label="<?php echo $stOn ? '当前为显示，点击隐藏' : '当前为隐藏，点击显示'; ?>"><?php echo $stOn ? '显示' : '隐藏'; ?></button>
                            </form>
                            <?php endif; ?>
                            <?php if ($featureTop): $topOn = !empty($row['is_top']); ?>
                            <form method="post" action="<?php echo admin_url('ContentModel', 'contentFlag', ['name' => $modelName, 'id' => $rid]); ?>">
                                <input type="hidden" name="category_id" value="<?php echo (int)$categoryId; ?>">
                                <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
                                <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
                                <input type="hidden" name="flag" value="is_top">
                                <button type="submit" class="btn-mini<?php echo $topOn ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $topOn ? '取消置顶' : '置顶'; ?>"
                                        aria-label="<?php echo $topOn ? '取消置顶' : '置顶'; ?>"
                                        aria-pressed="<?php echo $topOn ? 'true' : 'false'; ?>">置顶</button>
                            </form>
                            <?php endif; ?>
                            <?php if ($featureRec): $recOn = !empty($row['is_recommend']); ?>
                            <form method="post" action="<?php echo admin_url('ContentModel', 'contentFlag', ['name' => $modelName, 'id' => $rid]); ?>">
                                <input type="hidden" name="category_id" value="<?php echo (int)$categoryId; ?>">
                                <input type="hidden" name="keyword" value="<?php echo e($keyword); ?>">
                                <input type="hidden" name="page" value="<?php echo (int)$page; ?>">
                                <input type="hidden" name="flag" value="is_recommend">
                                <button type="submit" class="btn-mini<?php echo $recOn ? ' btn-flag-on' : ''; ?>"
                                        title="<?php echo $recOn ? '取消推荐' : '推荐'; ?>"
                                        aria-label="<?php echo $recOn ? '取消推荐' : '推荐'; ?>"
                                        aria-pressed="<?php echo $recOn ? 'true' : 'false'; ?>">推荐</button>
                            </form>
                            <?php endif; ?>
                            <?php /* 预览：跳转该条内容的前台详情页，链接口径与前台详情一致 */ ?>
                            <a href="<?php echo content_url($modelName, $rid); ?>" class="btn-mini" target="_blank" rel="noopener">预览</a>
                            <a href="<?php echo admin_url('ContentModel', 'contentEdit', ['name' => $modelName, 'id' => $rid]); ?>" class="btn-mini">编辑</a>
                            <form method="post"
                                  action="<?php echo admin_url('ContentModel', 'contentDelete', ['name' => $modelName, 'id' => $rid]); ?>"
                                  class="cm-del-form"
                                  onsubmit="return confirm('确定删除这条内容吗？\n删除后不可恢复！');">
                                <button type="submit" class="btn-mini btn-danger-mini">删除</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
</tbody>
        </table>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <a class="page-link" href="<?php echo cm_model_page_url($modelName, 1, $keyword, $categoryId); ?>">首页</a>
            <a class="page-link" href="<?php echo cm_model_page_url($modelName, max(1, $page - 1), $keyword, $categoryId); ?>">上一页</a>
            <?php
            $start = max(1, $page - 3);
            $end   = min($totalPages, $page + 3);
            for ($p = $start; $p <= $end; $p++):
            ?>
            <a class="page-link<?php echo $p === $page ? ' active' : ''; ?>" href="<?php echo cm_model_page_url($modelName, $p, $keyword, $categoryId); ?>"><?php echo (int)$p; ?></a>
            <?php endfor; ?>
            <a class="page-link" href="<?php echo cm_model_page_url($modelName, min($totalPages, $page + 1), $keyword, $categoryId); ?>">下一页</a>
            <a class="page-link" href="<?php echo cm_model_page_url($modelName, $totalPages, $keyword, $categoryId); ?>">末页</a>
            <span class="page-info">第 <?php echo (int)$page; ?> / <?php echo (int)$totalPages; ?> 页</span>
        </div>
        <?php endif; ?>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }
.page-header-right { display: flex; gap: 10px; align-items: center; }

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; border: none; cursor: pointer; background: var(--admin-primary); color: var(--admin-surface); text-decoration: none; }
.btn-plain { display: inline-block; padding: 6px 14px; font-size: 14px; border-radius: 4px; border: 1px solid var(--admin-border-light); background: var(--admin-surface); color: var(--admin-text-secondary); text-decoration: none; cursor: pointer; }
.btn-plain:hover { border-color: var(--admin-primary); color: var(--admin-primary); }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; }
.panel-header { padding: 14px 16px; border-bottom: 1px solid var(--admin-surface-alt); display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; }
.panel-header h3 { font-size: 15px; color: var(--admin-text); font-weight: 500; }

.cm-list-title { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.cm-list-hint { font-size: 12px; color: var(--admin-text-muted); }

.cm-search { display: flex; gap: 8px; align-items: center; }
.cm-search input[type=text] { padding: 6px 10px; font-size: 13px; border: 1px solid var(--admin-border-light); border-radius: 4px; min-width: 200px; }

/* 宽表格只在列表区域内横向滚动，不把整页撑宽 */
.admin-main, .panel, .panel-body { min-width: 0; }

/* 固定表格宽度 + 单行省略：字段再多、值再长也不会撑破页面框架 */
.data-table { width: 100%; min-width: 900px; table-layout: fixed; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.data-table td { padding: 10px 12px; font-size: 14px; color: var(--admin-text); border-bottom: 1px solid var(--admin-surface-alt); vertical-align: middle; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.data-table tbody tr:hover { background: #f7f9fc; }
/* 空结果提示允许换行，避免窄屏被单行省略裁掉 */
.data-table td[colspan] { white-space: normal; }

/* 窄屏：列宽不再继续压缩，改为表格内部横向滚动，页面框架始终不被撑破 */
@media (max-width: 1024px) {
    .data-table { min-width: 760px; }
}

.cm-cell-img { display: inline-block; padding: 0 6px; margin-right: 4px; font-size: 11px; line-height: 1.7; border-radius: 3px; background: var(--admin-info-bg); color: #1890ff; }
.cm-cell-trunc { color: #888; font-size: 12px; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; background: var(--admin-surface-alt); color: var(--admin-text-secondary); }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }

.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); text-decoration: none; cursor: pointer; margin-right: 4px; font-family: inherit; }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: var(--admin-danger-bg); }
/* 特性按钮已开启：绿底白字，文字始终是「置顶 / 推荐」，悬停提示取消操作 */
.btn-flag-on { color: var(--admin-surface); background: #16a34a; border-color: #16a34a; }
.btn-flag-on:hover,
.btn-flag-on:focus { background: #15803d; border-color: #15803d; color: var(--admin-surface); }

/* 操作区：一条记录一行，状态/特性/常规操作按钮统一横排，不换行、不省略裁切（保证删除按钮始终可见） */
.td-actions { white-space: nowrap; overflow: visible; text-overflow: clip; }
.td-actions .btn-mini, .td-actions .btn-danger-mini { padding: 3px 8px; margin-right: 2px; }
.td-actions form { display: inline-block; margin: 0; }
.cm-del-form { display: inline-block; margin: 0; }

.pagination { display: flex; gap: 4px; justify-content: center; align-items: center; margin: 20px 0; padding-bottom: 16px; }
.page-link { display: inline-block; padding: 4px 10px; font-size: 13px; border: 1px solid var(--admin-border-light); border-radius: 3px; color: var(--admin-text-secondary); text-decoration: none; background: var(--admin-surface); }
.page-link:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.page-info { font-size: 13px; color: var(--admin-text-muted); margin-left: 8px; }

/* 批量操作栏复用 admin.css 的 .batch-bar/.btn-batch，仅保留内容列表专属的“全选本页”与目标栏目下拉 */
.cm-batch-all { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: var(--admin-text-secondary); cursor: pointer; }
.cm-batch-select { padding: 5px 10px; font-size: 13px; border: 1px solid var(--admin-border-light); border-radius: 4px; background: var(--admin-surface); max-width: 200px; }
.batch-bar .batch-form { display: inline-flex; align-items: center; gap: 8px; }

/* 表格外层横向滚动容器：窗口较窄时左右滚动查看全部列与操作按钮，不裁切内容 */
.cm-table-scroll { width: 100%; overflow-x: auto; }
</style>

<script>
/* 批量操作：勾选后显示批量栏，把勾选 ID 同步到各表单的隐藏 ids；提交走原生 POST（一动作一表单，后端逐条校验与写日志） */
(function () {
    var boxes = Array.prototype.slice.call(document.querySelectorAll('.cm-check'));
    var allTop = document.getElementById('cmCheckAllTop');
    var allBar = document.getElementById('cmCheckAll');
    var bar = document.getElementById('cmBatchBar');
    var countEl = document.getElementById('cmBatchCount');

    function selected() {
        return boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
    }
    function refresh() {
        var ids = selected();
        var idsStr = ids.join(',');
        Array.prototype.forEach.call(document.querySelectorAll('#cmBatchBar input[name="ids"]'), function (el) { el.value = idsStr; });
        if (countEl) { countEl.textContent = ids.length; }
        if (bar) { bar.style.display = ids.length > 0 ? 'flex' : 'none'; }
        var allOn = (boxes.length > 0 && ids.length === boxes.length);
        if (allTop) { allTop.checked = allOn; }
        if (allBar) { allBar.checked = allOn; }
    }
    function setAll(on) {
        boxes.forEach(function (b) { b.checked = on; });
        refresh();
    }
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    if (allTop) { allTop.addEventListener('change', function () { setAll(allTop.checked); }); }
    if (allBar) { allBar.addEventListener('change', function () { setAll(allBar.checked); }); }

    window.cmConfirmBatch = function (form, e) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) { alert('请先勾选要操作的内容'); return false; }
        var n = ids.split(',').length;
        var btn = (e && e.submitter && e.submitter.textContent) ? e.submitter.textContent.trim() : (form.getAttribute('data-action') || '批量操作');
        var extra = btn.indexOf('删除') >= 0 ? '\n删除后不可恢复！' : '';
        return confirm('确定要「' + btn + '」选中的 ' + n + ' 条内容吗？' + extra);
    };
    window.cmConfirmBatchMove = function (form) {
        var ids = form.querySelector('input[name="ids"]').value;
        if (!ids) { alert('请先勾选要操作的内容'); return false; }
        var sel = form.querySelector('select[name="target_cid"]');
        if (!sel || !sel.value || sel.value === '0') { alert('请先选择目标栏目'); if (sel) sel.focus(); return false; }
        var opt = sel.options[sel.selectedIndex];
        var targetName = (opt.getAttribute('data-name') || opt.text).trim();
        return confirm('确定要把选中的 ' + ids.split(',').length + ' 条内容移动到「' + targetName + '」吗？');
    };
    refresh();
})();
</script>