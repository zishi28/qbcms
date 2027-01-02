<?php
/**
 * Admin.php — 管理员展示名与账号表结构自愈
 *
 * 后台展示统一口径：管理员设置中文昵称后，顶栏、列表、指派下拉、日志等处
 * 一律用昵称显示；昵称为空时回退登录用户名，保证历史数据与未设置昵称的账号
 * 显示不回退成空白。
 *
 * 需要真实身份的地方（登录、审计日志详情的操作人）继续使用 username，不受昵称影响。
 */

/**
 * 管理员展示名（昵称优先，未设置时回退用户名）
 *
 * @param array|string|null $admin 管理员行（含 nickname / username），也兼容直接传字符串
 * @return string
 */
function admin_display_name($admin, $fallback = '') {
    if (is_array($admin)) {
        $nickname = isset($admin['nickname']) ? trim((string)$admin['nickname']) : '';
        if ($nickname !== '') {
            return $nickname;
        }
        $username = isset($admin['username']) ? trim((string)$admin['username']) : '';
        return $username !== '' ? $username : $fallback;
    }
    $name = trim((string)$admin);
    return $name !== '' ? $name : $fallback;
}

/**
 * 说明：昵称列的幂等补齐由 \qbcms\Core\Db\AdminSchema::ensure 负责（后台入口调用），
 * 这里不重复实现 ALTER，避免两套补列逻辑在 MySQL/SQLite 上出现方言分叉。
 */

/**
 * 后台外观主题的显示名：中文（英文标识）
 *
 * 后台换肤的三个内置主题此前有两份标签：顶栏切换写「默认 / 明澈 / 紧凑」，
 * 设置页下拉写「默认（蓝色）/ 明澈 / 紧凑（Compact）」，同一主题两种写法。
 * 统一收口到这里，以后加内置主题只改这一处。
 *
 * dark 的显示名定为「明澈（lumen）」：它的配色本来就取自前台主题 Lumen 明澈，
 * 前后台用同一个名字，看到「明澈」就知道是同一套墨绿暖纸配色。
 * 注意：括号里的 lumen 是这套配色的来源，不是入库键 —— 入库键仍是 dark，
 * 设置页与顶栏的每个 option 都带 title 写明真实键，排查时以 title / 日志为准。
 *
 * @param bool $with_key true = 「明澈（lumen）」，false = 「明澈」（顶栏空间紧，用短名）
 * @return array<string,string> 主题键 => 显示名
 */
function admin_theme_labels($with_key = true) {
    // 主题键 => [中文名, 括号内的英文标识]
    $base = [
        'default' => ['默认', 'default'],
        'dark'    => ['明澈', 'lumen'],
        'compact' => ['紧凑', 'compact'],
    ];
    $labels = [];
    foreach ($base as $key => $pair) {
        $labels[$key] = $with_key ? $pair[0] . '（' . $pair[1] . '）' : $pair[0];
    }
    return $labels;
}

/**
 * 单个后台主题的显示名（第三方主题：插件标题 + 主题键）
 *
 * @param string $key      主题键（入库值）
 * @param string $title    插件标题，留空或与键相同则只显示键
 * @param bool   $with_key 是否附带主题键
 * @return string
 */
function admin_theme_label($key, $title = '', $with_key = true) {
    $key = trim((string)$key);
    if ($key === '') {
        return '';
    }
    $title = trim((string)$title);
    if ($title === '' || $title === $key) {
        return $key;
    }
    return $with_key ? $title . '（' . $key . '）' : $title;
}

/**
 * 前台模板的显示名：中文（英文目录名）
 *
 * 目录名是入库值（settings.template），中文名取自各主题的 theme.json title
 * （title 常写成「Lumen 明澈」这类中英混排，这里只取中文部分）。
 * 无 theme.json 的内置目录在应用中心里同样只有目录名，故补一份最小中文名兜底。
 *
 * @param string $templateDir 模板根目录，留空取 web/template
 * @return array<string,string> 目录名 => 显示名
 */
function front_theme_labels($templateDir = '') {
    if ($templateDir === '') {
        $templateDir = defined('APP_PATH') ? dirname(APP_PATH) . '/template' : '';
    }
    if ($templateDir === '' || !is_dir($templateDir)) {
        return [];
    }
    // 无 theme.json 的内置主题，只需保证下拉里不是纯英文
    $builtinZh = ['default' => '默认', 'enterprise' => '企业'];
    $labels = [];
    $dirs = glob(rtrim($templateDir, '/\\') . '/*', GLOB_ONLYDIR);
    foreach ((array)$dirs as $dir) {
        $name = basename($dir);
        $zh = '';
        $manifest = $dir . '/theme.json';
        if (is_file($manifest)) {
            $meta = json_decode((string)@file_get_contents($manifest), true);
            if (is_array($meta) && isset($meta['title'])) {
                $zh = front_theme_name_zh((string)$meta['title']);
            }
        }
        if ($zh === '' && isset($builtinZh[$name])) {
            $zh = $builtinZh[$name];
        }
        $labels[$name] = $zh !== '' ? $zh . '（' . $name . '）' : $name;
    }
    return $labels;
}

/**
 * 从主题标题里取中文部分：「Folio 纸刊」→「纸刊」、「ZUI · 玻璃导航」→「玻璃导航」、
 * 「纸刊 Folio」→「纸刊」、「深色（Dark）」→「深色」；不含中文时返回空串，由调用方回退到目录名。
 *
 * 汉字范围用显式码位（基本区 + 扩展 A）而非 \p{Han}，避免不同 PCRE 构建对 Unicode
 * 脚本属性的支持差异。
 *
 * @param string $title theme.json 的 title
 * @return string
 */
function front_theme_name_zh($title) {
    $title = trim((string)$title);
    $han = '\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}';
    if ($title === '' || !preg_match('/[' . $han . ']/u', $title, $m, PREG_OFFSET_CAPTURE)) {
        return '';
    }
    // 从第一个汉字开始（按字节切在字符边界上，UTF-8 安全）
    $zh = substr($title, $m[0][1]);
    // 去掉尾部的非中文片段（分隔符 + 英文/数字/括号），避免「纸刊 Folio」这类重复
    $zh = preg_replace('/[\s·・|｜\/、,，\-—]*[^' . $han . ']+$/u', '', $zh);
    return trim((string)$zh);
}

/**
 * 规范化昵称输入：去空白、限长 60 个字符（按字符数而非字节数）
 *
 * @param mixed $value 原始输入
 * @return string
 */
function normalize_admin_nickname($value) {
    $nickname = trim((string)$value);
 // 去掉可能的控制字符，避免把换行等写入展示名
    $nickname = preg_replace('/[\x00-\x1F\x7F]+/u', '', $nickname);
    if (!is_string($nickname)) {
        $nickname = '';
    }
    $length = function_exists('mb_strlen') ? mb_strlen($nickname, 'UTF-8') : strlen($nickname);
    if ($length > 60) {
        $nickname = function_exists('mb_substr')
            ? mb_substr($nickname, 0, 60, 'UTF-8')
            : substr($nickname, 0, 60);
    }
    return $nickname;
}