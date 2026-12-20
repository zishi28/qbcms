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
                <span style="font-size:12px;color:#999;margin-left:8px;">内置角色名称不可修改</span>
                <?php endif; ?>
                <?php if ($isRegisterDefault): ?>
                <span class="badge badge-super" style="margin-left:8px;" title="由系统设置指定">注册默认</span>
                <span style="font-size:12px;color:#999;">该角色为新会员注册时的默认角色，如需改选请在系统设置中调整</span>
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
                <select name="status" style="padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;">
                    <option value="1" <?php echo ($isEdit && $role['status'] == 1) ? 'selected' : ''; ?>>启用</option>
                    <option value="0" <?php echo ($isEdit && $role['status'] == 0) ? 'selected' : ''; ?>>禁用</option>
                </select>
                <span style="font-size:12px;color:#999;margin-left:8px;">禁用后该角色会员将无法使用前台功能</span>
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
                        <span style="font-size:12px;color:#999;margin-left:6px;">勾选后拥有所有前台功能权限</span>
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
                <p class="section-desc" style="font-size:12px;color:#999;margin:0 0 10px;">勾选该角色可投稿的栏目，角色下所有会员自动获得；保存后即时生效。个别会员额外栏目在「会员管理 → 编辑会员」中追加。</p>
                <?php
                $selectedIds = array_map('intval', (array)$selectedPostCats);
                $catById = [];
                foreach ($catTree as $c) {
                    $catById[(int)$c['id']] = $c;
                }
                ?>
                <div class="cat-picker">
                    <div class="cat-chips" id="postCatChips">
                        <?php foreach ($selectedIds as $sid): if (!isset($catById[$sid])) continue; ?>
                        <span class="cat-chip" data-id="<?php echo (int)$sid; ?>">
                            <span class="cat-chip-path" title="<?php echo e($catById[$sid]['path']); ?>"><?php echo e($catById[$sid]['path']); ?></span>
                            <button type="button" class="cat-chip-x" onclick="catChipRemove(<?php echo (int)$sid; ?>)" title="移除">×</button>
                        </span>
                        <?php endforeach; ?>
                        <span class="cat-empty" id="postCatEmpty"<?php echo empty($selectedIds) ? '' : ' style="display:none;"'; ?>>未选择栏目</span>
                    </div>
                    <button type="button" class="btn-cat-open" onclick="openCatPicker()">选择投稿栏目</button>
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
                            <span class="cat-modal-tip">灰色为不可投稿：栏目停用 / 未开启会员投稿 / 所属模型不允许前台投稿</span>
                        </div>
                        <div class="cat-modal-list" id="catPickerList">
                            <?php foreach ($catTree as $cat): ?>
                            <label class="cat-row<?php echo $cat['postable'] ? '' : ' is-disabled'; ?>"
                                   data-name="<?php echo e($cat['name']); ?>" data-path="<?php echo e($cat['path']); ?>"
                                   style="padding-left:<?php echo 12 + (int)$cat['level'] * 22; ?>px;"
                                   <?php echo $cat['postable'] ? '' : 'title="' . e($cat['reason']) . '"'; ?>>
                                <?php if ($cat['postable']): ?>
                                <input type="checkbox" name="post_cats[]" value="<?php echo (int)$cat['id']; ?>"
                                       <?php echo in_array((int)$cat['id'], $selectedIds, true) ? 'checked' : ''; ?>
                                       onchange="catChipSync()">
                                <?php else: ?>
                                <input type="checkbox" disabled>
                                <?php endif; ?>
                                <span class="cat-row-name"><?php echo e($cat['name']); ?></span>
                                <?php if (!$cat['postable']): ?><span class="cat-row-reason"><?php echo e($cat['reason']); ?></span><?php endif; ?>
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
                <a href="<?php echo admin_url('MemberRole'); ?>" class="btn" style="background:#999;text-decoration:none;">取消</a>
            </div>
        </form>
    </div>
</div>

<script>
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
function catChipSync() {
    var chips = document.getElementById('postCatChips');
    if (!chips) return;
    var checked = [];
    document.querySelectorAll('#catPickerList input[name="post_cats[]"]:checked').forEach(function (cb) {
        checked.push(cb);
    });
    chips.querySelectorAll('.cat-chip').forEach(function (c) { c.remove(); });
    checked.forEach(function (cb) {
        var row = cb.closest('.cat-row');
        var id = cb.value;
        var path = row ? (row.getAttribute('data-path') || '') : id;
        var chip = document.createElement('span');
        chip.className = 'cat-chip';
        chip.setAttribute('data-id', id);
        var label = document.createElement('span');
        label.className = 'cat-chip-path';
        label.title = path;
        label.textContent = path;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'cat-chip-x';
        btn.title = '移除';
        btn.textContent = '×';
        btn.onclick = function () { catChipRemove(parseInt(id, 10)); };
        chip.appendChild(label);
        chip.appendChild(btn);
        chips.appendChild(chip);
    });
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
/* 投稿栏目：已选标签 + 全栏目树弹窗 */
.cat-picker { display: flex; align-items: flex-start; gap: 10px; flex-wrap: wrap; }
.cat-chips { flex: 1 1 420px; min-height: 38px; display: flex; flex-wrap: wrap; gap: 6px; padding: 6px 8px; border: 1px solid #e0e0e0; border-radius: 4px; background: #fafafa; }
.cat-chip { display: inline-flex; align-items: center; gap: 4px; max-width: 100%; padding: 3px 6px; background: #eef3ff; color: #1a4fa0; border: 1px solid #d6e2ff; border-radius: 3px; font-size: 12px; }
.cat-chip-path { max-width: 280px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cat-chip-x { border: 0; background: transparent; color: #7a8fb8; cursor: pointer; font-size: 14px; line-height: 1; padding: 0 2px; }
.cat-chip-x:hover { color: #cf1322; }
.cat-empty { color: #bbb; font-size: 12px; padding: 4px 2px; }
.btn-cat-open { height: 38px; padding: 0 14px; border: 1px solid #1a73e8; color: #1a73e8; background: #fff; border-radius: 4px; cursor: pointer; }
.btn-cat-open:hover { background: #f3f7ff; }
.cat-modal { display: none; position: fixed; inset: 0; z-index: 9998; align-items: center; justify-content: center; }
.cat-modal-mask { position: absolute; inset: 0; background: rgba(0, 0, 0, .35); }
.cat-modal-box { position: relative; width: 640px; max-width: calc(100vw - 32px); max-height: 80vh; display: flex; flex-direction: column; background: #fff; border-radius: 8px; box-shadow: 0 8px 30px rgba(0, 0, 0, .18); }
.cat-modal-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px; border-bottom: 1px solid #f0f0f0; }
.cat-modal-head strong { font-size: 15px; white-space: nowrap; }
.cat-modal-head input[type=text] { flex: 1; height: 32px; padding: 0 10px; border: 1px solid #ddd; border-radius: 4px; }
.cat-modal-close { border: 0; background: transparent; font-size: 22px; line-height: 1; color: #999; cursor: pointer; }
.cat-modal-tools { display: flex; justify-content: space-between; gap: 10px; padding: 8px 16px; border-bottom: 1px solid #f5f5f5; font-size: 12px; color: #666; }
.cat-modal-tip { color: #aaa; }
.cat-modal-list { flex: 1; overflow: auto; padding: 6px 0; }
.cat-row { display: flex; align-items: center; gap: 8px; padding: 7px 12px 7px 0; cursor: pointer; font-size: 13px; }
.cat-row:hover { background: #f7f9ff; }
.cat-row.is-disabled { color: #b3b3b3; cursor: not-allowed; background: #fafafa; }
.cat-row.is-disabled input { cursor: not-allowed; }
.cat-row-reason { font-size: 11px; color: #888; background: #f2f2f2; border: 1px solid #e5e5e5; padding: 1px 5px; border-radius: 3px; }
.cat-modal-empty { padding: 24px; text-align: center; color: #999; }
.cat-modal-foot { display: flex; justify-content: space-between; align-items: center; padding: 10px 16px; border-top: 1px solid #f0f0f0; font-size: 13px; color: #666; }

.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header h2 { font-size: 20px; color: #333; margin-bottom: 4px; }
.page-header .page-desc { font-size: 13px; color: #999; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-error { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }

.panel { background: #fff; border: 1px solid #e8e8e8; border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header { padding: 14px 20px; border-bottom: 1px solid #f0f0f0; background: #fafafa; }
.panel-header h3 { font-size: 15px; color: #333; margin: 0; }
.panel-body { padding: 20px; }

.role-form .form-group { margin-bottom: 20px; }
.role-form .form-group > label { display: block; font-size: 13px; color: #666; font-weight: 500; margin-bottom: 8px; }
.role-form .form-group input[type=text] { padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.role-form .form-group input[type=text]:focus { border-color: #1a73e8; outline: none; }
.role-form .required { color: #ff4d4f; }

.perm-options { border: 1px solid #e8e8e8; border-radius: 6px; padding: 16px; background: #fafafa; }
.perm-all { display: flex; align-items: center; padding: 10px 12px; margin-bottom: 12px; background: #fff; border: 1px solid #d9d9d9; border-radius: 4px; }
.perm-all input { margin-right: 8px; }

.perm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 8px; }
.perm-checkbox { display: flex; align-items: center; padding: 8px 12px; background: #fff; border: 1px solid #e8e8e8; border-radius: 4px; cursor: pointer; font-size: 14px; }
.perm-checkbox:hover { border-color: #1a73e8; background: #f7f9fc; }
.perm-checkbox input { margin-right: 8px; }
.perm-checkbox code { background: #f5f5f5; padding: 0 4px; border-radius: 2px; }

.form-actions { margin-top: 24px; display: flex; gap: 10px; align-items: center; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
.btn:hover { opacity: 0.9; }
</style>
