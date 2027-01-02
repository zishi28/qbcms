<?php
/**
 * 统一可见性组件（后台）
 *
 * 目标：栏目 / 文章 / 自定义模型内容三处的访问权限用同一套控件表达——
 * 内容级：公开 → 仅登录会员 → 仅指定角色（角色名单为空 = 任意登录会员）
 * 字段级：模型声明的字段可单独收紧到「会员 / 指定角色」（仅自定义模型内容展示）
 * 预览：按规则算出「游客 / 任意会员 / 各角色」的实际结果，避免设置完还要去前台验证
 *
 * 提交字段统一为 vis[...]（控制器用 Visibility::fromInput 解析后再编码进 visibility 列）：
 * vis[audience] vis[roles][] vis[lock] vis[fields_off] vis[whole]
 * vis[fields][字段名][audience] vis[fields][字段名][roles][]
 *
 * @var array $vis ['policy'=>Visibility 规则, 'roles'=>角色列表, 'fields'=>可设字段,
 * 'locked_by'=>'category'|'' , 'lockable'=>bool, 'prefix'=>string, 'preview'=>bool]
 */

if (!function_exists('admin_visibility_box')) {
 /**
 * 渲染统一可见性控件
 *
 * @param array $ctx 见文件头注释
 * @return string
 */
    function admin_visibility_box(array $ctx)
    {
        $policy   = isset($ctx['policy']) && is_array($ctx['policy']) ? $ctx['policy'] : \qbcms\Core\Visibility::blank();
        $floors   = isset($ctx['field_floors']) && is_array($ctx['field_floors']) ? $ctx['field_floors'] : [];
        $roles    = isset($ctx['roles']) && is_array($ctx['roles']) ? $ctx['roles'] : [];
        $fields   = isset($ctx['fields']) && is_array($ctx['fields']) ? $ctx['fields'] : [];
        $lockable = !empty($ctx['lockable']);
        $prefix   = isset($ctx['prefix']) ? (string)$ctx['prefix'] : 'vis';
        $preview  = !isset($ctx['preview']) || $ctx['preview'];
        $readonly = !empty($ctx['readonly']);
 // 供栏目表单在「生效预览」上方插入高级字段级控件；默认无内容
        $beforePreview = isset($ctx['before_preview']) ? (string)$ctx['before_preview'] : '';

        $aud     = (string)$policy['audience'];
        $picked  = is_array($policy['roles']) ? $policy['roles'] : [];
        $pFields = is_array($policy['fields']) ? $policy['fields'] : [];
        $uid     = 'vz' . substr(md5($prefix . json_encode($policy)), 0, 6);

        $name = function ($key) use ($prefix) {
            return e($prefix . '[' . $key . ']');
        };
        $fieldName = function ($f, $key) use ($prefix) {
            return e($prefix . '[fields][' . $f . '][' . $key . ']');
        };

        $roleChecks = function ($inputName, array $selected, $compact = false, $onlyRoles = null) use ($roles) {
            $list = is_array($onlyRoles) ? array_values($onlyRoles) : $roles;
            if ($list === []) {
                return '<span style="color:#8a8f99;font-size:12px;">暂无会员角色，可先到「管理权限 → 会员角色」新增</span>';
            }
            $html = '<span style="display:inline-flex;flex-wrap:wrap;gap:4px 12px;vertical-align:middle;">';
            foreach ($list as $r) {
                $rid = (int)$r['id'];
                $html .= '<label style="display:inline-flex;align-items:center;gap:4px;font-size:13px;white-space:nowrap;">'
                    . '<input type="checkbox" name="' . $inputName . '" value="' . $rid . '"'
                    . (in_array($rid, $selected, true) ? ' checked' : '') . '> ' . e($r['name']) . '</label>';
            }
            return $html . '</span>';
        };

        ob_start();
        ?>
<?php
$visData = [
    'roles'   => array_values(array_map(function ($r) {
        return ['id' => (int)$r['id'], 'name' => (string)$r['name']];
    }, $roles)),
    'fields'  => $fields,
    'floors'  => $floors,
    'prefix'  => $prefix,
];
?>
<div class="vis-box" data-vis-prefix="<?php echo e($prefix); ?>" data-vis-uid="<?php echo e($uid); ?>"
     data-vis-data="<?php echo e(json_encode($visData, JSON_UNESCAPED_UNICODE)); ?>"
     style="border:1px solid #e5e7eb;border-radius:8px;padding:12px 14px;background:#fcfcfd;">
    <div style="font-weight:600;font-size:13px;margin-bottom:8px;color:#333;">谁可以看（内容级）</div>
    <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:center;font-size:13px;">
        <label style="display:inline-flex;align-items:center;gap:5px;">
            <input type="radio" name="<?php echo $name('audience'); ?>" value="public"
                   data-vis-aud="public" <?php echo $aud === 'public' ? 'checked' : ''; ?>> 所有人（公开）
        </label>
        <label style="display:inline-flex;align-items:center;gap:5px;">
            <input type="radio" name="<?php echo $name('audience'); ?>" value="member"
                   data-vis-aud="member" <?php echo $aud === 'member' ? 'checked' : ''; ?>> 仅登录会员
        </label>
        <label style="display:inline-flex;align-items:center;gap:5px;">
            <input type="radio" name="<?php echo $name('audience'); ?>" value="role"
                   data-vis-aud="role" <?php echo $aud === 'role' ? 'checked' : ''; ?>> 仅指定角色
        </label>
    </div>
    <div data-vis-roles style="margin-top:10px;<?php echo $aud === 'role' ? '' : 'display:none;'; ?>">
        <?php echo $roleChecks($name('roles') . '[]', $picked); ?>
        <div style="color:#8a8f99;font-size:12px;margin-top:4px;">不勾选 = 任意登录会员可看</div>
    </div>

    <?php if ($lockable): ?>
    <label style="display:flex;align-items:center;gap:6px;margin-top:12px;font-size:13px;">
        <input type="checkbox" name="<?php echo $name('lock'); ?>" value="1" <?php echo !empty($policy['lock']) ? 'checked' : ''; ?>>
        本栏目内容统一管控（勾选后本栏目下的内容不能单独设置访问范围，全部按本栏目规则）
    </label>
    <?php endif; ?>

    <?php if ($fields !== []): ?>
    <div style="margin-top:14px;border-top:1px dashed #e5e7eb;padding-top:10px;">
        <div style="font-weight:600;font-size:13px;margin-bottom:6px;color:#333;">字段级（可选，比内容级更严）</div>
        <table style="width:100%;border-collapse:collapse;font-size:13px;">
            <thead>
            <tr style="color:#8a8f99;text-align:left;">
                <th style="padding:4px 6px;font-weight:500;width:130px;">字段</th>
                <th style="padding:4px 6px;font-weight:500;width:120px;">访问范围</th>
                <th style="padding:4px 6px;font-weight:500;">角色（仅「指定角色」时生效）</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($fields as $fkey => $flabel):
                $fdef  = isset($pFields[$fkey]) ? $pFields[$fkey] : null;
                $fAud  = $fdef ? (string)$fdef['audience'] : 'public';
                $fRoles = $fdef && isset($fdef['roles']) ? $fdef['roles'] : [];
                $fid = $uid . '_' . preg_replace('/[^A-Za-z0-9_]/', '', $fkey);
                $floor = isset($floors[$fkey]) && is_array($floors[$fkey]) ? $floors[$fkey] : null;
                $floorAud = $floor ? (string)$floor['audience'] : 'public';
                $floorLabel = $floorAud === 'public' ? '公开'
                    : ($floorAud === 'member' ? '仅登录会员' : '仅指定角色');
                ?>
                <tr>
                    <td style="padding:4px 6px;"><?php echo e($flabel ?: $fkey); ?><br>
                        <code style="color:#9aa0aa;font-size:11px;"><?php echo e($fkey); ?></code>
                        <?php if ($floor): ?>
                        <div style="color:#b45309;font-size:11px;margin-top:2px;">模型：<?php echo e($floorLabel); ?></div>
                        <?php endif; ?></td>
                    <?php
                    $floorRoles = ($floor && $floorAud === 'role' && isset($floor['roles']) && is_array($floor['roles']))
                        ? array_values(array_map('intval', $floor['roles'])) : [];
                    $floorNames = [];
                    foreach ($roles as $r) {
                        if (in_array((int)$r['id'], $floorRoles, true)) {
                            $floorNames[] = (string)$r['name'];
                        }
                    }
                    $floorSingle = ($floorAud === 'role' && count($floorRoles) === 1);
                    $cellRoles   = $roles;
                    if ($floorAud === 'role' && $floorRoles !== []) {
                        $cellRoles = array_values(array_filter($roles, function ($r) use ($floorRoles) {
                            return in_array((int)$r['id'], $floorRoles, true);
                        }));
                    }
                    ?>
                    <td style="padding:4px 6px;">
                        <?php if ($floorAud === 'none'): ?>
                            <div style="font-size:13px;color:#b45309;">所有人不可见（模型限定）</div>
                            <input type="hidden" name="<?php echo $fieldName($fkey, 'audience'); ?>" value="public" data-vis-field="<?php echo e($fkey); ?>">
                        <?php elseif ($floorSingle): ?>
                            <div style="font-size:13px;color:#b45309;">仅「<?php echo e(isset($floorNames[0]) ? $floorNames[0] : ('角色#' . $floorRoles[0])); ?>」（模型限定）</div>
                            <input type="hidden" name="<?php echo $fieldName($fkey, 'audience'); ?>" value="public" data-vis-field="<?php echo e($fkey); ?>">
                        <?php else: ?>
                        <select name="<?php echo $fieldName($fkey, 'audience'); ?>" data-vis-field-aud="<?php echo e($fid); ?>" data-vis-field="<?php echo e($fkey); ?>">
                            <option value="public" <?php echo $fAud === 'public' ? 'selected' : ''; ?>>跟随模型（本层不收紧）</option>
                            <?php if ($floorAud !== 'role'): ?>
                            <option value="member" <?php echo $fAud === 'member' ? 'selected' : ''; ?>>仅会员</option>
                            <?php endif; ?>
                            <option value="role" <?php echo $fAud === 'role' ? 'selected' : ''; ?>>指定角色<?php echo ($floorAud === 'role' && $floorRoles !== []) ? '（限模型名单）' : ''; ?></option>
                        </select>
                        <?php endif; ?>
                    </td>
                    <td style="padding:4px 6px;<?php echo $fAud === 'role' ? '' : 'display:none;'; ?>"
                        data-vis-field-roles="<?php echo e($fid); ?>" data-vis-field="<?php echo e($fkey); ?>">
                        <?php if ($floorAud === 'none' || $floorSingle): ?>
                            <span style="color:#8a8f99;font-size:12px;">模型已限定，记录层不能再改</span>
                        <?php else: ?>
                            <?php echo $roleChecks($fieldName($fkey, 'roles') . '[]', $fRoles, false, $cellRoles); ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div style="color:#8a8f99;font-size:12px;margin-top:6px;">
            字段级只影响该字段的展示：受限时该位置显示登录/角色提示，其余字段照常显示。
        </div>
    </div>
    <?php endif; ?>

    <?php echo $beforePreview; ?>

    <?php if ($preview): ?>
    <div data-vis-preview style="margin-top:12px;background:#f4f6fb;border-radius:6px;padding:8px 10px;font-size:12px;color:#4b5563;">
        生效预览：<span data-vis-preview-text><?php echo e(admin_visibility_preview($policy, $roles)); ?></span>
        <?php $cfPrevFields = admin_visibility_field_preview($policy, $roles, $fields, $floors); ?>
        <div style="margin-top:4px;color:#6b7280;<?php echo $cfPrevFields === '' ? 'display:none;' : ''; ?>" data-vis-field-preview-row>
            字段级：<span data-vis-field-preview><?php echo $cfPrevFields; ?></span>
        </div>
    </div>
    <?php endif; ?>
</div>
<script>
(function () {
    var box = document.currentScript.previousElementSibling;
    if (!box || !box.classList || !box.classList.contains('vis-box')) { return; }

    var data = {};
    try { data = JSON.parse(box.getAttribute('data-vis-data') || '{}'); } catch (e) { data = {}; }
    var roles  = data.roles || [];
    var fields = data.fields || {};
    var floors = data.floors || {};
    var prefix = data.prefix || 'vis';

 /*VIS_LIB_START*/
    function normRoles(list) {
        var out = [];
        (list || []).forEach(function (v) {
            v = parseInt(v, 10) || 0;
            if (v > 0 && out.indexOf(v) < 0) { out.push(v); }
        });
        return out;
    }
    function normRule(rule) {
        var aud = (rule && rule.audience) ? String(rule.audience) : 'public';
        if (aud !== 'role' && aud !== 'member' && aud !== 'none') { aud = 'public'; }
        return { audience: aud, roles: aud === 'role' ? normRoles(rule && rule.roles) : [] };
    }
    function tighten(a, b) {
        a = normRule(a); b = normRule(b);
        if (a.audience === 'none' || b.audience === 'none') { return { audience: 'none', roles: [] }; }
        if (a.audience === 'role' || b.audience === 'role') {
            if (a.audience === 'role' && b.audience === 'role') {
                if (a.roles.length && b.roles.length) {
                    var inter = a.roles.filter(function (x) { return b.roles.indexOf(x) >= 0; });
                    if (!inter.length) { return { audience: 'none', roles: [] }; }
                    return { audience: 'role', roles: inter };
                }
                return { audience: 'role', roles: a.roles.length ? a.roles : b.roles };
            }
            return { audience: 'role', roles: a.audience === 'role' ? a.roles : b.roles };
        }
        return { audience: a.audience === 'member' ? 'member' : b.audience };
    }
    function allow(aud, rs, roleId) {
        aud = aud || 'public';
        if (aud === 'none') { return false; }
        if (aud === 'public') { return true; }
        if (roleId <= 0) { return false; }
        if (aud === 'member') { return true; }
        return !rs.length || rs.indexOf(roleId) >= 0;
    }
 /*VIS_LIB_END*/

    function contentPolicy() {
        var picked = box.querySelector('input[data-vis-aud]:checked');
        var aud = picked ? picked.value : 'public';
        var rs = [];
        if (aud === 'role') {
            box.querySelectorAll('input[name="' + prefix + '[roles][]"]:checked').forEach(function (i) {
                rs.push(parseInt(i.value, 10) || 0);
            });
        }
        return normRule({ audience: aud, roles: rs });
    }

    function fieldRule(key) {
        var sel = box.querySelector('[data-vis-field-aud][data-vis-field="' + key + '"]');
        var aud = 'public';
        if (sel) { aud = sel.value; }
        else {
            var hid = box.querySelector('input[type="hidden"][data-vis-field="' + key + '"]');
            if (hid) { aud = hid.value; }
        }
        var rs = [];
        if (aud === 'role') {
            var cell = box.querySelector('[data-vis-field-roles][data-vis-field="' + key + '"]');
            if (cell) {
                cell.querySelectorAll('input[type="checkbox"]:checked').forEach(function (i) {
                    rs.push(parseInt(i.value, 10) || 0);
                });
            }
        }
        return normRule({ audience: aud, roles: rs });
    }

    function renderContentPreview() {
        var el = box.querySelector('[data-vis-preview-text]');
        if (!el) { return; }
        var pol = contentPolicy();
        var parts = ['游客：' + (allow(pol.audience, pol.roles, 0) ? '可看全文' : '看不到')];
        parts.push('任意会员：' + (allow(pol.audience, pol.roles, 1) ? '可看' : '看不到'));
        roles.forEach(function (r) {
            parts.push(r.name + '：' + (allow(pol.audience, pol.roles, r.id) ? '可看' : '看不到'));
        });
        el.textContent = parts.join('　');
    }

    function renderFieldPreview() {
        var el = box.querySelector('[data-vis-field-preview]');
        var row = box.querySelector('[data-vis-field-preview-row]');
        if (!el) { return; }
        var keys = Object.keys(fields || {});
        Object.keys(floors || {}).forEach(function (k) { if (keys.indexOf(k) < 0) { keys.push(k); } });
        if (!keys.length) { if (row) { row.style.display = 'none'; } return; }
        var out = [];
        keys.forEach(function (key) {
            var rec = fieldRule(key);
            var floor = floors[key] ? normRule(floors[key]) : null;
            var eff = rec.audience === 'public' ? (floor || { audience: 'public', roles: [] })
                : (floor ? tighten(floor, rec) : rec);
            var bits = ['游客：' + (allow(eff.audience, eff.roles, 0) ? '可看' : '看不到'),
                        '会员：' + (allow(eff.audience, eff.roles, 1) ? '可看' : '看不到')];
            roles.forEach(function (r) {
                bits.push(r.name + '：' + (allow(eff.audience, eff.roles, r.id) ? '可看' : '看不到'));
            });
            out.push((fields[key] || key) + '（' + bits.join('　') + '）');
        });
        el.textContent = out.join('；');
        if (row) { row.style.display = ''; }
    }

    function sync() {
        var aud = box.querySelector('input[data-vis-aud]:checked');
        var roleBox = box.querySelector('[data-vis-roles]');
        if (roleBox) { roleBox.style.display = (aud && aud.value === 'role') ? '' : 'none'; }
        box.querySelectorAll('[data-vis-field-aud]').forEach(function (sel) {
            var cell = box.querySelector('[data-vis-field-roles][data-vis-field="' + sel.getAttribute('data-vis-field') + '"]');
            if (cell) { cell.style.display = (sel.value === 'role') ? '' : 'none'; }
        });
    }

    function refresh() { sync(); renderContentPreview(); renderFieldPreview(); }

    box.addEventListener('change', function (ev) {
        if (ev.target.closest && ev.target.closest('.vis-box')) { refresh(); }
    });
    box.addEventListener('input', function (ev) {
        if (ev.target.closest && ev.target.closest('.vis-box')) { refresh(); }
    });
    refresh();
})();
</script>
        <?php
        return ob_get_clean();
    }

 /**
 * 字段级生效预览：把「模型下限 + 记录规则」取交集后，按游客/会员/各角色输出结果
 *
 * 与前台判定同源（Visibility::tighten + checkAudience），避免预览与实际不一致。
 *
 * @param array $policy 记录规则
 * @param array $roles 角色列表
 * @param array $fields 可设字段 [key=>label]
 * @param array $floors 模型下限 [key=>['audience','roles']]
 * @return string
 */
    function admin_visibility_field_preview(array $policy, array $roles, array $fields, array $floors)
    {
        $lines = [];
        $keys  = array_unique(array_merge(array_keys($fields), array_keys($floors), array_keys((array)$policy['fields'])));
        foreach ($keys as $fkey) {
            $record = isset($policy['fields'][$fkey]) && is_array($policy['fields'][$fkey]) ? $policy['fields'][$fkey] : null;
            $floor  = isset($floors[$fkey]) && is_array($floors[$fkey]) ? $floors[$fkey] : null;
            $eff    = $record !== null ? $record : ($floor !== null ? $floor : ['audience' => 'public', 'roles' => []]);
            if ($record !== null && $floor !== null) {
                $eff = \qbcms\Core\Visibility::tighten($floor, $record);
            }
            $parts = ['游客' => 0, '会员' => 1];
            foreach ($roles as $r) {
                $parts[(string)$r['name']] = (int)$r['id'];
            }
            $bits = [];
            foreach ($parts as $label => $rid) {
                $dec = \qbcms\Core\Visibility::checkAudience($eff['audience'], $eff['roles'], $rid);
                $bits[] = $label . '：' . ($dec === \qbcms\Core\Visibility::ALLOW ? '可看' : '看不到');
            }
            $label = isset($fields[$fkey]) && $fields[$fkey] !== '' ? $fields[$fkey] : $fkey;
            $lines[] = e($label) . '（' . implode('　', $bits) . '）';
        }
        return implode('；', $lines);
    }

 /**
 * 规则的可读预览（游客 / 会员 / 各角色）
 *
 * @param array $policy
 * @param array $roles 角色列表
 * @return string
 */
    function admin_visibility_preview(array $policy, array $roles)
    {
        $parts = [];
        $guest = \qbcms\Core\Visibility::decide(['record' => $policy], 0);
        $parts[] = '游客：' . ($guest === \qbcms\Core\Visibility::ALLOW ? '可看全文' : '看不到');
        $member = \qbcms\Core\Visibility::decide(['record' => $policy], 1);
        $parts[] = '任意会员：' . ($member === \qbcms\Core\Visibility::ALLOW ? '可看' : '看不到');
        foreach ($roles as $r) {
            $rid = (int)$r['id'];
            if ($rid <= 0) {
                continue;
            }
            $ok = \qbcms\Core\Visibility::decide(['record' => $policy], $rid) === \qbcms\Core\Visibility::ALLOW;
            $parts[] = (string)$r['name'] . '：' . ($ok ? '可看' : '看不到');
        }
        $fieldNotes = [];
        foreach ((array)$policy['fields'] as $f => $def) {
            $fieldNotes[] = $f . '（' . ($def['audience'] === 'public' ? '公开' : ($def['audience'] === 'member' ? '仅会员' : '指定角色')) . '）';
        }
        $text = implode('　', $parts);
        if ($fieldNotes !== []) {
            $text .= '；受限字段：' . implode('、', $fieldNotes);
        }
        return $text;
    }
}
