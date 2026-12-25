<?php
/**
 * 会员角色创建/编辑表单视图
 *
 * 接收变量：
 * @var array|null     $role           角色数据（编辑时有值）
 * @var array          $permMap        权限点映射 [key => name]
 * @var array          $selectedPerms  已选权限
 * @var bool           $isSuper        是否为全部权限
 * @var array          $postableCats   可投稿栏目列表（栏目开关 && 模型开关）
 * @var array          $selectedPostCats 该角色已授权的投稿栏目 ID
 * @var array          $cascadeMap     栏目 ID => 勾选时连带授权的可授权后代 ID
 * @var int            $defaultRoleId  系统设置里的注册默认角色 ID
 * @var array          $admin          管理员信息
 */

$isEdit = !empty($role);
$roleId = $isEdit ? (int)$role['id'] : 0;
// 内置角色（id=1）受保护：不可改名、不可禁用；注册默认角色由系统设置决定，此处仅作标记
$isBuiltinRole = $isEdit && $roleId == 1;
$isRegisterDefault = $isEdit && $roleId > 0 && $roleId === (int)($defaultRoleId ?? 1);
?>
<?php $error = input('error', '', 'get'); ?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑会员角色' : '新建会员角色'; ?></h2>
        <p class="page-desc">勾选该角色可使用的前台功能模块</p>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3><?php echo $isEdit ? '编辑角色 #' . $roleId : '创建新角色'; ?></h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('MemberRole', 'save'); ?>" class="role-form">
            <input type="hidden" name="id" value="<?php echo $roleId; ?>">

            <div class="form-group">
                <label>角色名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo $isEdit ? e($role['name']) : ''; ?>"
                       placeholder="如：高级会员" required maxlength="50" style="width:300px;"
                       <?php echo $isBuiltinRole ? 'readonly' : ''; ?>>
                <?php if ($isBuiltinRole): ?>
                <span style="font-size:12px;color:var(--admin-text-muted);margin-left:8px;">内置角色名称不可修改</span>
                <?php endif; ?>
                <?php if ($isRegisterDefault): ?>
                <span class="badge badge-super" style="margin-left:8px;" title="由系统设置指定">注册默认</span>
                <span style="font-size:12px;color:var(--admin-text-muted);">该角色为新会员注册时的默认角色，如需改选请在系统设置中调整</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label>角色描述</label>
                <input type="text" name="description" value="<?php echo $isEdit ? e($role['description'] ?? '') : ''; ?>"
                       placeholder="简要描述该角色的职责" maxlength="200" style="width:400px;">
            </div>

            <?php if (!$isBuiltinRole): ?>
            <div class="form-group">
                <label>状态</label>
                <select name="status" style="padding:8px 12px;border:1px solid var(--admin-border-light);border-radius:var(--admin-radius);font-size:14px;">
                    <option value="1" <?php echo ($isEdit && $role['status'] == 1) ? 'selected' : ''; ?>>启用</option>
                    <option value="0" <?php echo ($isEdit && $role['status'] == 0) ? 'selected' : ''; ?>>禁用</option>
                </select>
                <span style="font-size:12px;color:var(--admin-text-muted);margin-left:8px;">禁用后该角色会员将无法使用前台功能</span>
            </div>
            <?php else: ?>
            <input type="hidden" name="status" value="1">
            <?php endif; ?>

            <div class="form-group">
                <label>权限分配</label>
                <div class="perm-options">
                    <label class="perm-checkbox perm-all">
                        <input type="checkbox" name="is_super" value="1" id="permSuper"
                               <?php echo $isSuper ? 'checked' : ''; ?>
                               <?php echo $isBuiltinRole ? 'disabled' : ''; ?>
                               onchange="toggleAllPerms(this);">
                        <span><strong>全部权限</strong></span>
                        <span style="font-size:12px;color:var(--admin-text-muted);margin-left:6px;">勾选后拥有所有前台功能权限</span>
                    </label>

                    <div class="perm-grid" id="permGrid" style="<?php echo $isSuper ? 'opacity:0.5;pointer-events:none;' : ''; ?>">
                        <?php foreach ($permMap as $permKey => $permName): ?>
                        <label class="perm-checkbox">
                            <input type="checkbox" name="perms[]" value="<?php echo e($permKey); ?>"
                                   <?php echo in_array($permKey, $selectedPerms) ? 'checked' : ''; ?>>
                            <span><?php echo e($permName); ?></span>
                            <code style="font-size:11px;color:#aaa;margin-left:4px;"><?php echo e($permKey); ?></code>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="form-group">
                <label>投稿栏目授权</label>
                <p class="section-desc" style="font-size:12px;color:var(--admin-text-muted);margin:0 0 10px;">勾选父栏目会连带授权其下全部可投稿子栏目；文章类保存时自动补齐投稿权限与栏目开关，无需另设模型与栏目。个别会员额外栏目在「会员管理 → 编辑会员」中追加。</p>
                <?php if (in_array('contribution', $selectedPerms, true) && empty($selectedPostCats)): ?>
                <div class="alert" style="background:#fff7e6;border:1px solid #ffd591;color:#ad6800;margin-bottom:10px;padding:8px 12px;">
                    已勾选「允许会员投稿」，但尚未选择投稿栏目，会员端将看不到可投稿栏目。可点下方「一键全选可授权栏目」快速开通。
                </div>
                <?php endif; ?>
                <?php $selectedIds = array_map('intval', (array)$selectedPostCats); ?>
                <div class="cat-picker">
                    <div class="cat-result" id="postCatResult">
                        <?php echo category_selected_groups_html($catTree, $selectedIds, [
                            'remove_handler' => 'catChipRemove',
                            'empty_id'       => 'postCatEmpty',
                            'grid_id'        => 'catResultGrid',
                        ]); ?>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <button type="button" class="btn-cat-open" onclick="openCatPicker()">选择投稿栏目</button>
                        <button type="button" class="btn-cat-open" onclick="catPickAllArticle()">一键全选可授权栏目</button>
                    </div>
                </div>

                <div class="cat-modal" id="catPickerModal" aria-hidden="true">
                    <div class="cat-modal-mask" onclick="closeCatPicker()"></div>
                    <div class="cat-modal-box" role="dialog" aria-label="选择投稿栏目">
                        <div class="cat-modal-head">
                            <strong>选择投稿栏目</strong>
                            <input type="text" id="catPickerSearch" placeholder="搜索栏目名称或路径…" oninput="catPickerFilter()" autocomplete="off">
                            <button type="button" class="cat-modal-close" onclick="closeCatPicker()" aria-label="关闭">×</button>
                        </div>
                        <div class="cat-modal-tools">
                            <label><input type="checkbox" id="catPickAll" onchange="catPickAllToggle(this)"> 全选可投稿栏目</label>
                            <span class="cat-modal-tip">灰色为不可授权：栏目停用 / 频道型且不聚合子栏目 / 所属模型不允许前台投稿；勾选父栏目连带子栏目</span>
                        </div>
                        <div class="cat-modal-list" id="catPickerList">
                            <?php foreach ($catTree as $cat): ?>
                            <?php $selectable = $cat['postable'] || $cat['cascade_entry']; ?>
                            <label class="cat-row<?php echo $selectable ? '' : ' is-disabled'; ?>"
                                   data-name="<?php echo e($cat['name']); ?>" data-path="<?php echo e($cat['path']); ?>"
                                   style="padding-left:<?php echo 12 + (int)$cat['level'] * 22; ?>px;"
                                   <?php echo $selectable ? '' : 'title="' . e($cat['reason']) . '"'; ?>>
                                <?php if ($selectable): ?>
                                <input type="checkbox" name="post_cats[]" value="<?php echo (int)$cat['id']; ?>"
                                       <?php echo in_array((int)$cat['id'], $selectedIds, true) ? 'checked' : ''; ?>
                                       onchange="catCascadeChange(this, <?php echo (int)$cat['id']; ?>)">
                                <?php else: ?>
                                <input type="checkbox" disabled>
                                <?php endif; ?>
                                <?php echo category_tree_node_html($cat, false, true); ?>
                                <?php if ($cat['cascade_entry']): ?>
                                <span class="cat-row-reason cat-row-cascade">频道型：连带授权 <?php echo (int)$cat['cascade_count']; ?> 个子栏目</span>
                                <?php elseif (!$cat['postable']): ?>
                                <span class="cat-row-reason"><?php echo e($cat['reason']); ?></span>
                                <?php elseif (!empty($cat['cascade_count'])): ?>
                                <span class="cat-row-reason cat-row-cascade">连带授权 <?php echo (int)$cat['cascade_count']; ?> 个子栏目</span>
                                <?php endif; ?>
                            </label>
                            <?php endforeach; ?>
                            <?php if (empty($catTree)): ?>
                            <div class="cat-modal-empty">暂无栏目，请先在「栏目管理」中创建</div>
                            <?php endif; ?>
                        </div>
                        <div class="cat-modal-foot">
                            <span id="catPickCount">已选 0 项</span>
                            <button type="button" class="btn" style="background:#1a73e8;" onclick="closeCatPicker()">完成</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn" style="background:#1a73e8;"><?php echo $isEdit ? '保存修改' : '创建角色'; ?></button>
                <a href="<?php echo admin_url('MemberRole'); ?>" class="btn" style="background:var(--admin-text-muted);text-decoration:none;">取消</a>
            </div>
        </form>
    </div>
</div>

<script>
window.__catCascadeMap = <?php echo json_encode((array)(isset($cascadeMap) ? $cascadeMap : [])); ?>;
function toggleAllPerms(checkbox) {
    var grid = document.getElementById('permGrid');
    if (checkbox.checked) {
        grid.style.opacity = '0.5';
        grid.style.pointerEvents = 'none';
        grid.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
            cb.checked = false;
        });
    } else {
        grid.style.opacity = '1';
        grid.style.pointerEvents = 'auto';
    }
}

/* 投稿栏目弹窗：全栏目树展示，可投稿正常色、不可投稿置灰 */
function openCatPicker() {
    var m = document.getElementById('catPickerModal');
    if (!m) return;
    m.style.display = 'flex';
    m.setAttribute('aria-hidden', 'false');
    catChipSync();
    var s = document.getElementById('catPickerSearch');
    if (s) { s.value = ''; catPickerFilter(); s.focus(); }
}
function closeCatPicker() {
    var m = document.getElementById('catPickerModal');
    if (!m) return;
    m.style.display = 'none';
    m.setAttribute('aria-hidden', 'true');
    catChipSync();
}
function catPickerFilter() {
    var input = document.getElementById('catPickerSearch');
    var q = (input && input.value ? input.value : '').trim().toLowerCase();
    document.querySelectorAll('#catPickerList .cat-row').forEach(function (row) {
        var hit = !q
            || (row.getAttribute('data-name') || '').toLowerCase().indexOf(q) >= 0
            || (row.getAttribute('data-path') || '').toLowerCase().indexOf(q) >= 0;
        row.style.display = hit ? '' : 'none';
    });
}
function catPickAllToggle(el) {
    document.querySelectorAll('#catPickerList .cat-row:not(.is-disabled) input[type=checkbox]').forEach(function (cb) {
        cb.checked = !!el.checked;
    });
    catChipSync();
}
/* 勾选父栏目连带勾选其下全部可授权子栏目；取消父栏目只取消父栏目本身 */
function catCascadeChange(cb, id) {
    if (cb.checked) {
        var kids = (window.__catCascadeMap && window.__catCascadeMap[id]) || [];
        kids.forEach(function (kid) {
            var c = document.querySelector('#catPickerList input[name="post_cats[]"][value="' + kid + '"]');
            if (c) c.checked = true;
        });
    }
    catChipSync();
}
/* 一键全选可授权栏目（条目 28：勾了允许会员投稿却没选栏目时的快速修复） */
function catPickAllArticle() {
    openCatPicker();
    var boxes = document.querySelectorAll('#catPickerList .cat-row:not(.is-disabled) input[type=checkbox]');
    boxes.forEach(function (cb) { cb.checked = true; });
    catChipSync();
}
function catChipSync() {
    var checked = [];
    document.querySelectorAll('#catPickerList input[name="post_cats[]"]:checked').forEach(function (cb) {
        checked.push(cb.value);
    });
    var map = {};
    checked.forEach(function (v) { map[v] = true; });
    /* 选中结果：按顶级父栏目分组横向展示，结构由 category_selected_groups_html() 输出，这里只切换显隐 */
    var grid = document.getElementById('catResultGrid');
    if (grid) {
        grid.querySelectorAll('.cat-result-item').forEach(function (it) {
            it.style.display = map[it.getAttribute('data-id')] ? '' : 'none';
        });
        grid.querySelectorAll('.cat-result-group').forEach(function (g) {
            var n = 0;
            g.querySelectorAll('.cat-result-item').forEach(function (it) {
                if (it.style.display !== 'none') n++;
            });
            g.style.display = n ? '' : 'none';
            var gcnt = g.querySelector('.cat-result-count');
            if (gcnt) gcnt.textContent = n ? n + ' 项' : '';
        });
    }
    var empty = document.getElementById('postCatEmpty');
    if (empty) empty.style.display = checked.length ? 'none' : '';
    var cnt = document.getElementById('catPickCount');
    if (cnt) cnt.textContent = '已选 ' + checked.length + ' 项';
    var all = document.getElementById('catPickAll');
    if (all) {
        var boxes = document.querySelectorAll('#catPickerList .cat-row:not(.is-disabled) input[type=checkbox]');
        var allChecked = boxes.length > 0;
        boxes.forEach(function (cb) { if (!cb.checked) allChecked = false; });
        all.checked = allChecked;
    }
}
function catChipRemove(id) {
    var cb = document.querySelector('#catPickerList input[name="post_cats[]"][value="' + id + '"]');
    if (cb) cb.checked = false;
    catChipSync();
}
</script>

<style>
/* 投稿栏目：已选结果分组（公共层 .cat-result-*）+ 全栏目树弹窗 */
.cat-picker { display: flex; flex-direction: column; align-items: stretch; gap: 10px; }
.cat-result { flex: 1 1 auto; }
.btn-cat-open { align-self: flex-start; height: 38px; padding: 0 14px; border: 1px solid #1a73e8; color: #1a73e8; background: var(--admin-surface); border-radius: 4px; cursor: pointer; }
.btn-cat-open:hover { background: #f3f7ff; }
.cat-modal { display: none; position: fixed; inset: 0; z-index: 9998; align-items: center; justify-content: center; }
.cat-modal-mask { position: absolute; inset: 0; background: rgba(0, 0, 0, .35); }
.cat-modal-box { position: relative; width: 640px; max-width: calc(100vw - 32px); max-height: 80vh; display: flex; flex-direction: column; background: var(--admin-surface); border-radius: 8px; box-shadow: 0 8px 30px rgba(0, 0, 0, .18); }
.cat-modal-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px; border-bottom: 1px solid var(--admin-surface-alt); }
.cat-modal-head strong { font-size: 15px; white-space: nowrap; }
.cat-modal-head input[type=text] { flex: 1; height: 32px; padding: 0 10px; border: 1px solid var(--admin-border-light); border-radius: 4px; }
.cat-modal-close { border: 0; background: transparent; font-size: 22px; line-height: 1; color: var(--admin-text-muted); cursor: pointer; }
.cat-modal-tools { display: flex; justify-content: space-between; gap: 10px; padding: 8px 16px; border-bottom: 1px solid var(--admin-surface-alt); font-size: 12px; color: var(--admin-text-secondary); }
.cat-modal-tip { color: #aaa; }
.cat-modal-list { flex: 1; overflow: auto; padding: 6px 0; }
.cat-row { display: flex; align-items: center; gap: 8px; padding: 7px 12px 7px 0; cursor: pointer; font-size: 13px; }
.cat-row:hover { background: #f7f9ff; }
.cat-row.is-disabled { color: #b3b3b3; cursor: not-allowed; background: var(--admin-surface-alt); }
.cat-row.is-disabled input { cursor: not-allowed; }
.cat-row-reason { font-size: 11px; color: #888; background: #f2f2f2; border: 1px solid #e5e5e5; padding: 1px 5px; border-radius: 3px; }
.cat-row-cascade { color: var(--admin-primary); background: var(--admin-surface-alt); border-color: var(--admin-border-light); }
.cat-modal-empty { padding: 24px; text-align: center; color: var(--admin-text-muted); }
.cat-modal-foot { display: flex; justify-content: space-between; align-items: center; padding: 10px 16px; border-top: 1px solid var(--admin-surface-alt); font-size: 13px; color: var(--admin-text-secondary); }

.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header h3 { font-size: 15px; color: var(--admin-text); margin: 0; }

.role-form .form-group { margin-bottom: 20px; }
.role-form .form-group > label { display: block; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; margin-bottom: 8px; }
.role-form .form-group input[type=text] { padding: 8px 12px; border: 1px solid var(--admin-border-light); border-radius: 4px; font-size: 14px; }
.role-form .form-group input[type=text]:focus { border-color: #1a73e8; outline: none; }
.role-form .required { color: #ff4d4f; }

.perm-options { border: 1px solid var(--admin-border); border-radius: 6px; padding: 16px; background: var(--admin-surface-alt); }
.perm-all { display: flex; align-items: center; padding: 10px 12px; margin-bottom: 12px; background: var(--admin-surface); border: 1px solid #d9d9d9; border-radius: 4px; }
.perm-all input { margin-right: 8px; }

.perm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 8px; }
.perm-checkbox { display: flex; align-items: center; padding: 8px 12px; background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 4px; cursor: pointer; font-size: 14px; }
.perm-checkbox:hover { border-color: #1a73e8; background: #f7f9fc; }
.perm-checkbox input { margin-right: 8px; }
.perm-checkbox code { background: var(--admin-surface-alt); padding: 0 4px; border-radius: 2px; }

.form-actions { margin-top: 24px; display: flex; gap: 10px; align-items: center; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }
</style>
