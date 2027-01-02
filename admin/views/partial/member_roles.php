<?php
/**
 * 会员角色白名单公共组件（栏目 / 文章 / 内容访问范围共用）
 *
 * 统一语义：不选任何角色 = 任意登录会员；未登录访客一律不放行。
 * 统一文案：「谁可以看」+「不选表示任意登录会员」，避免多处各写一套。
 */
if (!function_exists('admin_member_roles_box')) {
 /**
 * @param array $roleItems 角色列表 [['id'=>int,'name'=>string], ...]
 * @param int[] $selectedRoleIds 已选角色 ID
 * @param array $opts id / class / title / hint / inlineStyle / inputName
 * @return string HTML
 */
    function admin_member_roles_box(array $roleItems, array $selectedRoleIds, array $opts = [])
    {
        $inputName   = isset($opts['inputName']) && $opts['inputName'] !== '' ? (string)$opts['inputName'] : 'member_roles[]';
        $boxId       = isset($opts['id']) ? (string)$opts['id'] : '';
        $boxClass    = isset($opts['class']) ? (string)$opts['class'] : '';
        $title       = isset($opts['title']) && $opts['title'] !== '' ? (string)$opts['title'] : '谁可以看';
        $hint        = isset($opts['hint']) ? (string)$opts['hint'] : '';
        $inlineStyle = isset($opts['inlineStyle']) ? (string)$opts['inlineStyle'] : '';
        $selected    = [];
        foreach ($selectedRoleIds as $rid) {
            $rid = (int)$rid;
            if ($rid > 0) {
                $selected[] = $rid;
            }
        }

        $html = '<div class="access-roles' . ($boxClass !== '' ? ' ' . e($boxClass) : '') . '"'
            . ($boxId !== '' ? ' id="' . e($boxId) . '"' : '')
            . ($inlineStyle !== '' ? ' style="' . e($inlineStyle) . '"' : '') . '>';
        $html .= '<div class="access-roles-title">' . e($title)
            . '<span class="access-roles-sub">不选表示任意登录会员</span></div>';

        if (empty($roleItems)) {
            $html .= '<div class="access-roles-hint">暂无会员角色，可在「管理权限 → 会员角色」中新增</div>';
        } elseif (count($roleItems) <= 6) {
            $html .= '<div class="access-roles-grid">';
            foreach ($roleItems as $roleItem) {
                $rid  = (int)($roleItem['id'] ?? 0);
                $name = (string)($roleItem['name'] ?? ('角色 #' . $rid));
                $html .= '<label><input type="checkbox" name="' . e($inputName) . '" value="' . $rid . '"'
                    . (in_array($rid, $selected, true) ? ' checked' : '') . '> ' . e($name) . '</label>';
            }
            $html .= '</div>';
        } else {
            $html .= '<select name="' . e($inputName) . '" multiple size="' . min(4, max(2, count($roleItems))) . '">';
            foreach ($roleItems as $roleItem) {
                $rid  = (int)($roleItem['id'] ?? 0);
                $name = (string)($roleItem['name'] ?? ('角色 #' . $rid));
                $html .= '<option value="' . $rid . '"'
                    . (in_array($rid, $selected, true) ? ' selected' : '') . '>' . e($name) . '</option>';
            }
            $html .= '</select>';
        }
        if ($hint !== '') {
            $html .= '<div class="access-roles-hint">' . e($hint) . '</div>';
        }
        return $html . '</div>';
    }
}
