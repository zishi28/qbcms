<?php
/**
 * Category.php — 栏目树统一呈现（v1.13.0）
 *
 * 后台 / 前台所有「栏目树」消费点共用一套层级符号与节点结构，视觉口径对齐
 * 「栏目管理」列表：顶级用文件夹图标，子级按层级缩进并用 └─ 引导线。
 *
 * 消费点：
 *   - CategoryModel::getTree() / getTreeByModel() 的 level_prefix
 *   - 文章管理筛选、发表文章、内容模型表单的栏目 <select>
 *   - 会员角色投稿权限弹窗、前台投稿栏目下拉
 *   - 栏目管理表格的树形节点
 *
 * 注意：本文件只负责「呈现」，不改动栏目数据与授权逻辑；所有文本输出均经 e() 转义。
 */

if (!function_exists('category_tree_level')) {
    /**
     * 取栏目层级（兼容老数据只有 level_prefix 的情况）
     *
     * @param array $cat 栏目行
     * @return int 从 0 开始
     */
    function category_tree_level($cat) {
        if (!is_array($cat)) {
            return 0;
        }
        if (isset($cat['level'])) {
            return max(0, (int)$cat['level']);
        }
        // 兼容：老前缀 '|--' 重复 N 次 = 第 N 级；新前缀用全角空格缩进
        $prefix = (string)(isset($cat['level_prefix']) ? $cat['level_prefix'] : '');
        if (strpos($prefix, '|--') !== false) {
            return substr_count($prefix, '|--');
        }
        if ($prefix !== '') {
            return substr_count($prefix, "\xE3\x80\x80"); // 全角空格 U+3000
        }
        // 裸 DB 行（只有 parent_id）：粗略判为非顶级，交给分组面板按缩进展示
        return (int)(isset($cat['parent_id']) ? $cat['parent_id'] : 0) > 0 ? 1 : 0;
    }
}

if (!function_exists('category_tree_prefix')) {
    /**
     * 统一层级前缀（纯文本，拼上栏目名即可作为 <option> 标签）
     *
     * 顶级：📁 （与栏目管理表格的文件夹图标一致）
     * 子级：全角空格按层级缩进 + └─ 引导线
     *
     * @param int $level
     * @return string
     */
    function category_tree_prefix($level) {
        $level = max(0, (int)$level);
        if ($level === 0) {
            return "\xF0\x9F\x93\x81 "; // 📁 + 空格
        }
        return str_repeat("\xE3\x80\x80", $level) . "\xE2\x94\x94\xE2\x94\x80 "; // └─ + 空格
    }
}

if (!function_exists('category_tree_label')) {
    /**
     * 统一栏目树标签（原始文本，调用方负责 e()）
     *
     * @param array $cat 需含 name，建议含 level 或 level_prefix
     * @return string
     */
    function category_tree_label($cat) {
        $name = is_array($cat) ? (string)(isset($cat['name']) ? $cat['name'] : '') : (string)$cat;
        return category_tree_prefix(category_tree_level($cat)) . $name;
    }
}

if (!function_exists('category_tree_node_html')) {
    /**
     * 统一 DOM 树节点（栏目管理表格 / 会员角色投稿权限弹窗共用）
     *
     * 输出形如：
     *   <span class="cat-tree-node cat-tree-root">
     *     <span class="cat-tree-icon">&#128193;</span>
     *     <span class="cat-name">本站动态</span>
     *     <span class="badge badge-top">顶级</span>
     *   </span>
     *
     * @param array $cat        栏目行（需 name / level 或 level_prefix / 可选 parent_id）
     * @param bool  $withIndent 是否由节点自身按层级做 padding（表格用 true，弹窗行用 false）
     * @param bool  $withBadge  是否输出「顶级」徽标
     * @return string 已转义的 HTML
     */
    function category_tree_node_html($cat, $withIndent = false, $withBadge = true) {
        $level  = category_tree_level($cat);
        $isRoot = $level === 0;
        $name   = is_array($cat) ? (string)(isset($cat['name']) ? $cat['name'] : '') : (string)$cat;
        $cls    = 'cat-tree-node' . ($isRoot ? ' cat-tree-root' : '');
        $style  = $withIndent ? ' style="padding-left:' . ($level * 20) . 'px;"' : '';
        $html   = '<span class="' . $cls . '"' . $style . '>';
        if ($isRoot) {
            $html .= '<span class="cat-tree-icon" aria-hidden="true">&#128193;</span>';
        } else {
            $html .= '<span class="cat-tree-elbow" aria-hidden="true">&#9492;&#9472;</span>';
        }
        $html .= '<span class="cat-name">' . e($name) . '</span>';
        if ($withBadge && $isRoot) {
            $html .= '<span class="badge badge-top">顶级</span>';
        }
        return $html . '</span>';
    }
}

if (!function_exists('category_tree_options')) {
    /**
     * 生成栏目树 <option> 串（只输出 option，不动外层 <select>，便于各页复用）
     *
     * @param array $tree    栏目树（getTree() 平铺结果，含 id / name / level）
     * @param array $options 可选：
     *   placeholder        string  占位项文本，空则不加
     *   placeholder_value  string  占位项 value，默认 '0'
     *   selected           int|string|array  选中 ID
     *   allowed_ids        array|null  只输出这些 ID（前台投稿授权过滤）
     *   disabled_ids       array  置灰但显示的 ID
     *   hidden_tag         bool   是否给 is_visible!=1 追加「（导航隐藏）」，默认 true
     *   suffix             array  id => 追加文本（如不可投稿原因）
     * @return string 已转义的 HTML
     */
    function category_tree_options($tree, $options = []) {
        $placeholder = isset($options['placeholder']) ? (string)$options['placeholder'] : '';
        $phValue     = isset($options['placeholder_value']) ? (string)$options['placeholder_value'] : '0';
        $selected    = isset($options['selected']) ? $options['selected'] : 0;
        $selectedIds = is_array($selected) ? array_map('strval', $selected) : [(string)$selected];
        $allowed     = (isset($options['allowed_ids']) && is_array($options['allowed_ids']))
            ? array_map('intval', $options['allowed_ids']) : null;
        $disabled    = (isset($options['disabled_ids']) && is_array($options['disabled_ids']))
            ? array_map('intval', $options['disabled_ids']) : [];
        $suffix      = (isset($options['suffix']) && is_array($options['suffix'])) ? $options['suffix'] : [];
        $hiddenTag   = !isset($options['hidden_tag']) || (bool)$options['hidden_tag'];

        $html = '';
        if ($placeholder !== '') {
            $html .= '<option value="' . e($phValue) . '">' . e($placeholder) . '</option>';
        }
        foreach ((array)$tree as $cat) {
            if (!is_array($cat)) {
                continue;
            }
            $id = (int)(isset($cat['id']) ? $cat['id'] : 0);
            if ($allowed !== null && !in_array($id, $allowed, true)) {
                continue;
            }
            $label = category_tree_label($cat);
            if ($hiddenTag && isset($cat['is_visible']) && (int)$cat['is_visible'] !== 1) {
                $label .= '（导航隐藏）';
            }
            if (isset($suffix[$id])) {
                $label .= (string)$suffix[$id];
            }
            $sel = in_array((string)$id, $selectedIds, true) ? ' selected' : '';
            $dis = in_array($id, $disabled, true) ? ' disabled' : '';
            $html .= '<option value="' . $id . '"' . $sel . $dis . '>' . e($label) . '</option>';
        }
        return $html;
    }
}

if (!function_exists('category_tree_groups')) {
    /**
     * 把平铺栏目树切成「顶级栏目 => 分组」结构，用于分组卡片式授权面板
     *
     * 输入为 getTree() 的先序平铺结果（遇 level=0 开新组），也可用裸 DB 行
     * （按 parent_id 粗略判为非顶级，归入上一组）。
     *
     * @param array $rows
     * @return array [ ['cat' => 顶级行, 'items' => [['cat'=>行,'depth'=>int], ...]], ... ]
     */
    function category_tree_groups($rows) {
        $groups = [];
        $idx = -1;
        foreach ((array)$rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $level = category_tree_level($r);
            if ($level === 0) {
                $groups[] = ['cat' => $r, 'items' => []];
                $idx = count($groups) - 1;
            } elseif ($idx >= 0) {
                $groups[$idx]['items'][] = ['cat' => $r, 'depth' => $level];
            }
        }
        return $groups;
    }
}

if (!function_exists('category_selected_groups_html')) {
    /**
     * 「已选投稿栏目」结果展示（v1.13.0）
     *
     * 只负责呈现选中后的结果：按顶级父栏目分组、横向网格排列，
     * 复用栏目管理 / 投稿弹窗那套 .cat-tree-icon / .cat-tree-elbow / .badge-top 层次符号。
     * 输出全量「可投稿栏目」结构，选中项可见、未选隐藏，由页面 JS 按 checkbox 切换显隐，
     * 因此勾选交互、弹窗、权限保存逻辑完全不动（效果沿用现在的实现）。
     *
     * @param array $rows     全量栏目树（需 id / name / level 或 level_prefix / path，建议含 postable）
     * @param array $selected 已选栏目 ID
     * @param array $options  remove_handler / empty_text / empty_id / grid_id
     * @return string 已转义 HTML
     */
    function category_selected_groups_html($rows, $selected, $options = []) {
        $selected = array_map('intval', (array)$selected);
        $selMap   = array_fill_keys($selected, true);
        $handler  = isset($options['remove_handler']) ? (string)$options['remove_handler'] : 'catChipRemove';
        $emptyTxt = isset($options['empty_text']) ? (string)$options['empty_text'] : '未选择栏目';
        $emptyId  = isset($options['empty_id']) ? (string)$options['empty_id'] : 'postCatEmpty';
        $gridId   = isset($options['grid_id']) ? (string)$options['grid_id'] : 'catResultGrid';

        // 按顶级父栏目分组：path 第一段即顶级名（与前台投稿树分组口径一致）
        $groups = [];
        foreach ((array)$rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (array_key_exists('postable', $r) && !$r['postable']) {
                continue; // 不可投稿栏目不出现在结果里
            }
            $id    = (int)(isset($r['id']) ? $r['id'] : 0);
            $name  = (string)(isset($r['name']) ? $r['name'] : '');
            $level = category_tree_level($r);
            $path  = (string)(isset($r['path']) ? $r['path'] : $name);
            $parts = preg_split('/\s*\/\s*/u', $path) ?: [$name];
            $root  = trim((string)(isset($parts[0]) ? $parts[0] : $name));
            if ($root === '') { $root = $name; }
            $depth = max(1, count($parts));
            // 组内文字：顶级本身显示名字；子级去掉顶级前缀，保留中间层级
            $label = ($level === 0) ? $name : implode(' / ', array_slice($parts, 1));
            if ($label === '') { $label = $name; }
            if (!isset($groups[$root])) {
                $groups[$root] = ['name' => $root, 'items' => []];
            }
            $groups[$root]['items'][] = [
                'id'      => $id,
                'label'   => $label,
                'path'    => $path,
                'depth'   => $depth,
                'is_root' => ($level === 0),
                'on'      => isset($selMap[$id]),
            ];
        }

        $h = '<div class="cat-result-grid" id="' . e($gridId) . '">';
        foreach ($groups as $g) {
            $onCount = 0;
            foreach ($g['items'] as $it) {
                if ($it['on']) { $onCount++; }
            }
            $h .= '<section class="cat-result-group"' . ($onCount ? '' : ' style="display:none;"')
                . ' data-group="' . e($g['name']) . '">';
            $h .= '<div class="cat-result-head">'
                . '<span class="cat-tree-icon" aria-hidden="true">&#128193;</span>'
                . '<span class="cat-result-name">' . e($g['name']) . '</span>'
                . '<span class="badge badge-top">顶级</span>'
                . '<span class="cat-result-count">' . ($onCount ? $onCount . ' 项' : '') . '</span>'
                . '</div>';
            $h .= '<div class="cat-result-items">';
            foreach ($g['items'] as $it) {
                $h .= '<span class="cat-result-item' . ($it['is_root'] ? ' is-root' : '') . '"'
                    . ' data-id="' . $it['id'] . '" data-depth="' . $it['depth'] . '"'
                    . ' title="' . e($it['path']) . '"'
                    . ($it['on'] ? '' : ' style="display:none;"') . '>';
                $h .= $it['is_root']
                    ? '<span class="cat-tree-icon" aria-hidden="true">&#128193;</span>'
                    : '<span class="cat-tree-elbow" aria-hidden="true">&#9492;&#9472;</span>';
                $h .= '<span class="cat-result-item-name">' . e($it['label']) . '</span>';
                $h .= '<button type="button" class="cat-result-x" title="移除"'
                    . ' onclick="' . e($handler) . '(' . $it['id'] . ')">×</button>';
                $h .= '</span>';
            }
            $h .= '</div></section>';
        }
        $h .= '</div>';
        $h .= '<span class="cat-empty" id="' . e($emptyId) . '"'
            . ($selected ? ' style="display:none;"' : '') . '>' . e($emptyTxt) . '</span>';
        return $h;
    }
}

if (!function_exists('category_carry_type')) {
    /**
     * 栏目承载类型（v1.14.0）
     *
     * list（默认，兼容缺列老库）= 可承载内容；channel（频道型）= 只聚合子栏目，不可直接发文/投稿。
     * 与 model / isEntryOnly / link_type 同属栏目类型范式，显式切换，不随子栏目增减漂移。
     *
     * @param array $cat 栏目行
     * @return string 'list' | 'channel'
     */
    function category_carry_type($cat) {
        $type = is_array($cat) && isset($cat['carry_type']) ? strtolower(trim((string)$cat['carry_type'])) : '';
        return $type === 'channel' ? 'channel' : 'list';
    }
}

if (!function_exists('category_accepts_content')) {
    /**
     * 栏目是否可直接承载内容（频道型一律不可写）
     *
     * @param array $cat
     * @return bool
     */
    function category_accepts_content($cat) {
        return category_carry_type($cat) !== 'channel';
    }
}

if (!function_exists('category_channel_ids')) {
    /**
     * 取全站频道型栏目 ID（供发文/批量移动/投稿下拉置灰；缺列老库返回空数组）
     *
     * @return array
     */
    function category_channel_ids() {
        static $ids = null;
        if ($ids !== null) {
            return $ids;
        }
        $ids = [];
        try {
            $db  = \qbcms\Core\Database::getInstance();
            $ddl = new \qbcms\Core\Db\DDL($db);
            if (!$ddl->hasColumn('categories', 'carry_type')) {
                return $ids;
            }
            $table = $db->table('categories');
            foreach ($db->fetchAll("SELECT id FROM {$table} WHERE carry_type = 'channel'") as $row) {
                $ids[(int)$row['id']] = true;
            }
        } catch (\Throwable $e) {
            // 缺列 / 查询异常时按老库口径全部视为可承载
            return [];
        }
        return array_keys($ids);
    }
}
