<?php
/**
 * 管理角色创建/编辑表单视图
 *
 * 接收变量：
 * @var array|null     $role           角色数据（编辑时有值）
 * @var array          $permMap        权限点映射 [key => name]
 * @var array          $selectedPerms  已选权限
 * @var bool           $isSuper        是否为超级管理员（全部权限）
 * @var array          $admin          管理员信息
 */

$isEdit = !empty($role);
$roleId = $isEdit ? (int)$role['id'] : 0;
$isSuperRole = $isEdit && $roleId == 1;

// ===== 权限按后台左侧菜单结构分组，便于对照菜单逐组授权 =====
$permGroupOrder = ['控制台', '系统设置', '内容中心', '会员互动', '业务中心', '站点展示', '管理权限', '模板标签', '应用中心', '其他'];
$permGroupDefaults = [
    'dashboard'          => '控制台',
    'settings'           => '系统设置',
    'log'                => '系统设置',
    'hook'               => '系统设置',
    'database_backup'    => '系统设置',
    'static_html'        => '系统设置',
    'upload_manage'      => '系统设置',
    'api_app'            => '系统设置',
    'update'             => '系统设置',
    'stats'              => '系统设置',
    'cache'              => '系统设置',
    'content_model'      => '内容中心',
    'category'           => '内容中心',
    'article'            => '内容中心',
    'topic'              => '内容中心',
    'page'               => '内容中心',
    'tag'                => '内容中心',
    'contribution'       => '会员互动',
    'recycle'            => '内容中心',
    'member'             => '会员互动',
    'member_role'        => '会员互动',
    'comment'            => '会员互动',
    'guestbook'          => '会员互动',
    'guestbook_category' => '会员互动',
    'message' => '会员互动',
'business'           => '业务中心',
    'business_type'      => '业务中心',
    'business_form'      => '业务中心',
    'business_trade'     => '业务中心',
    // 办理环节、附件汇总与左侧菜单「业务中心」同组，避免落到「其他」里不方便找
    'stage_def'          => '业务中心',
    'attachment'         => '业务中心',
    'payment'            => '业务中心',
    'slider'             => '站点展示',
    'link'               => '站点展示',
    'link_group'         => '站点展示',
'admin_account'      => '管理权限',
    'admin_role'         => '管理权限',
    // 权限点管理与左侧菜单「管理权限」同组
    'permission_defs'    => '管理权限',
    'tag_guide'          => '模板标签',
    'tag_generator'      => '模板标签',
    'custom_tag'         => '模板标签',
    'template_edit'      => '模板标签',
    'plugin'             => '应用中心',
];
$permGroups = [];
$registryGroups = (isset($registryGroups) && is_array($registryGroups)) ? $registryGroups : [];
foreach ($permMap as $permKey => $permName) {
    $g = isset($registryGroups[$permKey]) ? trim((string)$registryGroups[$permKey]) : '';
    // 注册表把 admin/member 作为范围哨兵，不当作分组名
    if (in_array($g, ['admin', 'member'], true)) {
        $g = '';
    }
    if ($g === '') {
        $g = isset($permGroupDefaults[$permKey]) ? $permGroupDefaults[$permKey] : '';
    }
    if ($g === '') {
        // 动态权限：日志子权限归「系统设置」、自定义模型归「内容中心」、插件子权限归「应用中心」，其余兜底
        if (strpos($permKey, 'log_') === 0) {
            $g = '系统设置';
        } elseif (strpos($permKey, 'content_model_') === 0) {
            $g = '内容中心';
        } elseif (strpos($permKey, 'plugin.') === 0) {
            $g = '应用中心';
        } else {
            $g = '其他';
        }
    }
$permGroups[$g][$permKey] = $permName;
}
// 组内顺序与左侧菜单一致（便于逐项对照侧栏查找）；未列出的权限点保持原顺序接在后面
$permGroupItemOrder = [
    '业务中心' => ['business', 'attachment', 'business_type', 'stage_def', 'business_trade', 'payment', 'business_form'],
    '管理权限' => ['admin_account', 'admin_role', 'permission_defs'],
];
foreach ($permGroupItemOrder as $orderGroup => $orderKeys) {
    if (empty($permGroups[$orderGroup])) {
        continue;
    }
    $ordered = [];
    foreach ($orderKeys as $orderKey) {
        if (isset($permGroups[$orderGroup][$orderKey])) {
            $ordered[$orderKey] = $permGroups[$orderGroup][$orderKey];
            unset($permGroups[$orderGroup][$orderKey]);
        }
    }
    $permGroups[$orderGroup] = $ordered + $permGroups[$orderGroup];
}
// 注册表里自定义的分组不在固定顺序表内：追加到末尾，避免权限点因分组名未知而整组消失
foreach (array_keys($permGroups) as $gName) {
    if (!in_array($gName, $permGroupOrder, true)) {
        $permGroupOrder[] = $gName;
    }
}
?>
<?php $error = input('error', '', 'get'); ?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑角色' : '新建角色'; ?></h2>
        <p class="page-desc">勾选该角色可访问的后台功能模块</p>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <h3><?php echo $isEdit ? '编辑角色 #' . $roleId : '创建新角色'; ?></h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('AdminRole', 'save'); ?>" class="role-form">
            <input type="hidden" name="id" value="<?php echo $roleId; ?>">

            <div class="form-group">
                <label>角色名称 <span class="required">*</span></label>
                <input type="text" name="name" value="<?php echo $isEdit ? e($role['name']) : ''; ?>"
                       placeholder="如：内容编辑" required maxlength="50" style="width:300px;"
                       <?php echo $isSuperRole ? 'readonly' : ''; ?>>
                <?php if ($isSuperRole): ?>
                <span style="font-size:12px;color:var(--admin-text-muted);margin-left:8px;">超级管理员角色名称不可修改</span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label>角色描述</label>
                <input type="text" name="description" value="<?php echo $isEdit ? e($role['description'] ?? '') : ''; ?>"
                       placeholder="简要描述该角色的职责" maxlength="200" style="width:400px;">
            </div>

            <div class="form-group">
                <label>权限分配</label>
                <div class="perm-options">
                    <label class="perm-checkbox perm-all">
                        <input type="checkbox" name="is_super" value="1" id="permSuper"
                               <?php echo $isSuper ? 'checked' : ''; ?>
                               <?php echo $isSuperRole ? 'disabled' : ''; ?>
                               onchange="toggleAllPerms(this);">
                        <span><strong>全部权限（超级管理员）</strong></span>
                        <span style="font-size:12px;color:var(--admin-text-muted);margin-left:6px;">勾选后拥有所有功能权限</span>
                    </label>

                    <div class="perm-grid" id="permGrid" style="<?php echo $isSuper ? 'opacity:0.5;pointer-events:none;' : ''; ?>">
                        <?php foreach ($permGroupOrder as $gName): ?>
                        <?php if (empty($permGroups[$gName])) { continue; } ?>
                        <?php $groupPermCount = count($permGroups[$gName]); ?>
                        <div class="perm-group">
                            <div class="perm-group-title">
                                <?php echo e($gName); ?>
                                <span class="perm-group-count"><?php echo $groupPermCount; ?> 项</span>
                                <?php if ($groupPermCount > 2): ?>
                                <label class="perm-group-all">
                                    <input type="checkbox" class="perm-group-toggle"
                                           aria-label="全选<?php echo e($gName); ?>权限">
                                    <span>全选</span>
                                </label>
                                <?php endif; ?>
                            </div>
                            <div class="perm-group-grid">
                                <?php foreach ($permGroups[$gName] as $permKey => $permName): ?>
                                <label class="perm-checkbox">
                                    <input type="checkbox" name="perms[]" value="<?php echo e($permKey); ?>"
                                           <?php echo in_array($permKey, $selectedPerms) ? 'checked' : ''; ?>>
                                    <span><?php echo e($permName); ?></span>
                                    <code style="font-size:11px;color:#aaa;margin-left:4px;"><?php echo e($permKey); ?></code>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn" style="background:#1a73e8;"><?php echo $isEdit ? '保存修改' : '创建角色'; ?></button>
                <a href="<?php echo admin_url('AdminRole'); ?>" class="btn" style="background:var(--admin-text-muted);text-decoration:none;">取消</a>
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
        // 取消所有单独勾选
        grid.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
            cb.checked = false;
        });
    } else {
        grid.style.opacity = '1';
        grid.style.pointerEvents = 'auto';
    }
    syncPermGroupToggles();
}

/** 同步单个权限组的全选状态：全选 / 半选 / 未选 */
function syncPermGroupToggle(group) {
    var toggle = group.querySelector('.perm-group-toggle');
    if (!toggle) { return; }
    var items = group.querySelectorAll('input[name="perms[]"]');
    var checked = 0;
    items.forEach(function (cb) {
        if (cb.checked) { checked++; }
    });
    toggle.checked = items.length > 0 && checked === items.length;
    toggle.indeterminate = checked > 0 && checked < items.length;
}

/** 同步全部权限组（初始化及切换“全部权限”后调用） */
function syncPermGroupToggles() {
    document.querySelectorAll('.perm-group').forEach(function (group) {
        syncPermGroupToggle(group);
    });
}

document.querySelectorAll('.perm-group').forEach(function (group) {
    var toggle = group.querySelector('.perm-group-toggle');
    if (!toggle) { return; }
    var items = group.querySelectorAll('input[name="perms[]"]');

    // 组全选框不参与表单提交，只联动本组 perms[]
    toggle.addEventListener('change', function () {
        items.forEach(function (cb) {
            cb.checked = toggle.checked;
        });
        syncPermGroupToggle(group);
    });
    items.forEach(function (cb) {
        cb.addEventListener('change', function () {
            syncPermGroupToggle(group);
        });
    });
    syncPermGroupToggle(group);
});
</script>

<style>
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

.perm-grid { display: block; }
.perm-group { margin-bottom: 14px; }
.perm-group:last-child { margin-bottom: 0; }
.perm-group-title { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #444; margin: 0 0 8px; padding: 6px 10px; background: #f2f5fb; border-left: 3px solid #1a73e8; border-radius: 3px; }
.perm-group-count { font-size: 12px; font-weight: normal; color: var(--admin-text-muted); }
.perm-group-all { display: flex; align-items: center; gap: 5px; margin-left: auto; padding: 2px 6px; border-radius: 3px; font-size: 12px; font-weight: normal; color: var(--admin-text-secondary); cursor: pointer; user-select: none; }
.perm-group-all:hover { color: var(--admin-primary); background: var(--admin-primary-light); }
.perm-group-all input { margin: 0; }
.perm-group-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 8px; }
.perm-checkbox { display: flex; align-items: center; padding: 8px 12px; background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 4px; cursor: pointer; font-size: 14px; }
.perm-checkbox:hover { border-color: #1a73e8; background: #f7f9fc; }
.perm-checkbox input { margin-right: 8px; }
.perm-checkbox code { background: var(--admin-surface-alt); padding: 0 4px; border-radius: 2px; }

.form-actions { margin-top: 24px; display: flex; gap: 10px; align-items: center; }

.btn { display: inline-block; padding: 8px 18px; border: none; border-radius: 4px; color: var(--admin-surface); font-size: 14px; cursor: pointer; text-decoration: none; }
</style>
