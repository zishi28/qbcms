<?php
/**
 * AdminUi.php — 后台列表页公共 UI 片段
 *
 * 由来：分页条、每页条数、空表格提示原先在十几个列表视图里各写一遍，
 * 改一次要动十几个文件，还容易漏（会员管理筛选栏漏样式就是同一类问题）。
 * 这里把「纯结构、无业务判断」的片段收成函数，视图只给数据与取 URL 的闭包。
 *
 * 约定：
 * 1) 只收固定结构，表格主体、业务表单继续写在视图里，避免把 HTML 藏进函数；
 * 2) 分页样式仍取 admin/assets/admin.css 的 .pagination / .page-link / .page-info；
 * 3) URL 由调用方传闭包，函数只负责第 N 页该指向哪里，不关心各页的筛选参数。
 */

/**
 * 分页条
 *
 * @param int      $page       当前页（从 1 开始）
 * @param int      $totalPages 总页数；<=1 时返回空串，调用方无需再判断
 * @param callable $urlFor     function (int $page): string，返回该页地址
 * @param array    $opt        可选：
 *                             compact        true=只渲染数字页码（紧凑模式）
 *                             info           false=不显示「第 x / y 页」（默认显示）
 *                             guard_boundary false=首页/上一页/下一页/末页始终渲染（默认按页首尾隐藏）
 *                             link_class     页码链接的 class，默认 page-link
 *                             attrs          追加到容器上的属性串，如 'style="padding:12px;"'
 * @return string
 */
function admin_pagination($page, $totalPages, $urlFor, array $opt = []) {
    $page = max(1, (int)$page);
    $totalPages = (int)$totalPages;
    if ($totalPages <= 1 || !is_callable($urlFor)) {
        return '';
    }
    $linkClass = isset($opt['link_class']) ? (string)$opt['link_class'] : 'page-link';
    $compact = !empty($opt['compact']);
    $showInfo = array_key_exists('info', $opt) ? (bool)$opt['info'] : true;
    $guardBoundary = array_key_exists('guard_boundary', $opt) ? (bool)$opt['guard_boundary'] : true;
    $attrs = isset($opt['attrs']) && $opt['attrs'] !== '' ? ' ' . $opt['attrs'] : '';

    $mk = function ($target, $text, $active = false) use ($urlFor, $linkClass) {
        $cls = ($active ? $linkClass . ' active' : $linkClass);
        return '<a href="' . e((string)$urlFor($target)) . '" class="' . trim($cls) . '">' . $text . '</a>';
    };

    $html = '<div class="pagination"' . $attrs . '>';

    if (!$compact && (!$guardBoundary || $page > 1)) {
        $html .= $mk(1, '首页');
        $html .= $mk(max(1, $page - 1), '上一页');
    }

    $start = max(1, $page - 3);
    $end = min($totalPages, $page + 3);
    for ($i = $start; $i <= $end; $i++) {
        $html .= $mk($i, (string)$i, $i === $page);
    }

    if (!$compact && (!$guardBoundary || $page < $totalPages)) {
        $html .= $mk(min($totalPages, $page + 1), '下一页');
        $html .= $mk($totalPages, '末页');
    }

    if (!$compact && $showInfo) {
        $html .= '<span class="page-info">第 ' . $page . ' / ' . $totalPages . ' 页</span>';
    }

    return $html . '</div>';
}

/**
 * 「每页 N 条」下拉
 *
 * @param int    $pageSize   当前每页条数
 * @param string $urlBase    已含当前筛选、且不含 pageSize 的地址；函数会拼 &pageSize=值
 * @param array  $sizes      可选条数
 * @param bool   $standalone true=独立一行（右对齐，列表页常见）；false=嵌在筛选栏里
 * @return string
 */
function admin_page_size($pageSize, $urlBase, array $sizes = [10, 20, 50, 100], $standalone = true) {
    $pageSize = (int)$pageSize;
    if (!in_array($pageSize, $sizes, true)) {
        $sizes[] = $pageSize;
        sort($sizes);
    }
    $cls = 'page-size' . ($standalone ? ' page-size-row' : '');
    $html = '<div class="' . $cls . '"><label>每页</label>'
          . '<select class="form-select-inline" onchange="location.href=\'' . e((string)$urlBase) . '&pageSize=\'+this.value">';
    foreach ($sizes as $n) {
        $n = (int)$n;
        $html .= '<option value="' . $n . '"' . ($n === $pageSize ? ' selected' : '') . '>' . $n . '</option>';
    }
    return $html . '</select><label>条</label></div>';
}

/**
 * 表格空数据提示行
 *
 * @param int    $colspan 当前表格列数（调用方传 count($headers) 或常量）
 * @param string $text    一句说明
 * @param string $action  可选，主操作 HTML（如「+ 新增文章」按钮）
 * @return string
 */
function admin_empty_row($colspan, $text, $action = '') {
    $html = '<tr><td colspan="' . max(1, (int)$colspan) . '" class="empty-cell">' . e((string)$text);
    if ($action !== '') {
        $html .= '<div class="empty-action">' . $action . '</div>';
    }
    return $html . '</td></tr>';
}
