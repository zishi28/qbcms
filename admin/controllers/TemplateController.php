<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\PluginManager;

/**
 * 模板在线编辑控制器
 *
 * 功能：
 * - index: 模板目录树 + 文件列表
 * - edit: 编辑指定模板文件（GET 展示表单，POST 保存）
 * - preview: 预览模板文件（GET，展示渲染结果）
 * - restore: 恢复备份版本（POST，从备份目录恢复）
 *
 * 安全约束：
 * 1. 默认仅超级管理员可用（权限点 template_edit）
 * 2. 只允许操作 template/ 目录内 .html 文件
 * 3. include 路径限制：通过模板标签闭合校验拦截路径穿越
 * 4. 保存前自动备份到 data/backup/template/，保留最近 20 份备份
 * 5. 保存前进行标签闭合校验（{qbcms:...}、{include:...}、{if}、{foreach}、{var:...}）
 * 6. 路径注入防护：realpath 校验 + 前缀匹配 + 后缀白名单
 */
class TemplateController extends Controller
{
    private $templateDir;
    private $backupDir;
    private $maxBackups = 20;
    private $allowedExt = ['html', 'htm', 'css', 'js'];

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
 // 不依赖 ROOT_PATH 常量（新装生成的 config.php 可能未定义），直接用 __DIR__ 计算项目根目录
        $rootDir = dirname(__DIR__, 2);
        $this->templateDir = $rootDir . '/template';
        $this->backupDir   = $rootDir . '/data/backup/template';
    }

 /**
 * 会员公共模板伪主题（映射到 MEMBER_TEMPLATE_PATH）
 * 在主题下拉中展示为 "__member__"，编辑/保存/恢复均落到 static/member 公共目录
 */
    private function memberThemeName() {
        return '__member__';
    }

 /**
 * 插件模板伪主题前缀（如 __plugin_album），映射到 app/plugins/{name}/templates
 */
    private function pluginThemePrefix() {
        return '__plugin_';
    }

 /**
 * 获取某主题对应模板文件根目录（含公共会员模板与插件模板伪主题）
 */
    private function themeBaseDir($theme) {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) return false;
        if ($theme === $this->memberThemeName()) {
            return defined('MEMBER_TEMPLATE_PATH') ? MEMBER_TEMPLATE_PATH : false;
        }
 // 插件模板伪主题：__plugin_{name} → app/plugins/{name}/templates
        $prefix = $this->pluginThemePrefix();
        if (strpos($theme, $prefix) === 0) {
            $name = substr($theme, strlen($prefix));
            if ($name === '' || strpos($name, '..') !== false) return false;
            $pluginDir = (defined('APP_PATH') ? APP_PATH : dirname(__DIR__, 2) . '/app') . '/plugins/' . $name;
            $dir = $pluginDir . '/templates';
            return is_dir($dir) ? $dir : false;
        }
        return $this->templateDir . '/' . $theme;
    }

 /**
 * 模板目录树 + 文件列表
 */
    public function index() {
        if (!$this->hasPermission('template_edit')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

 // 默认展开 default 主题
        $theme = input('theme', 'default', 'get');
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) {
            $theme = 'default';
        }
        $themeDir = $this->themeBaseDir($theme);

        $tree = [];
        $themeList = [];

 // 扫描所有主题
        if (is_dir($this->templateDir)) {
            $dh = opendir($this->templateDir);
            while (($entry = readdir($dh)) !== false) {
                if ($entry === '.' || $entry === '..' || !is_dir($this->templateDir . '/' . $entry)) continue;
                $themeList[] = $entry;
            }
            closedir($dh);
        }
 // 会员公共模板伪主题（static/member）
        if (defined('MEMBER_TEMPLATE_PATH') && is_dir(MEMBER_TEMPLATE_PATH)) {
            $themeList[] = $this->memberThemeName();
        }

 // 插件模板伪主题（已启用插件且含 templates/ 目录）
        $pluginLabels = [];
        try {
            $pm = new PluginManager();
            $enabled = $pm->getEnabled();
            foreach ($enabled as $pName => $pMeta) {
                $pDir = (defined('APP_PATH') ? APP_PATH : dirname(__DIR__, 2) . '/app') . '/plugins/' . $pName . '/templates';
                if (is_dir($pDir)) {
                    $themeName = $this->pluginThemePrefix() . $pName;
                    $themeList[] = $themeName;
                    $pluginLabels[$themeName] = ($pMeta['title'] ?? $pName) . '（插件模板）';
                }
            }
        } catch (\Throwable $e) {
 // 插件表异常时不阻塞主题列表（插件模板主题缺失）
        }

 // 当前主题目录树（伪主题目录不存在时由 buildTree 返回空）
        if ($themeDir !== false && is_dir($themeDir)) {
            $tree = $this->buildTree($themeDir, $theme);
        }

 // 目录树里「能结果式预览」的文件集合，判定与编辑页/pagePreview 端点
 // 完全同口径（isFullPageTemplate 读已保存文件内容），供列表页直接追加「页面预览」入口。
        $previewable = [];
        $walkPreviewable = function ($items) use (&$walkPreviewable, &$previewable, $theme) {
            foreach ((array)$items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (($item['type'] ?? '') === 'dir') {
                    $walkPreviewable($item['children'] ?? []);
                    continue;
                }
                $path = (string)($item['path'] ?? '');
                if ($path === '') {
                    continue;
                }
                $resolved = $this->resolveTemplatePath($path, $theme);
                if ($resolved !== false && is_file($resolved)) {
                    $content = @file_get_contents($resolved);
                    if ($content !== false && $this->isFullPageTemplate($content, $path)) {
                        $previewable[$path] = true;
                    }
                }
            }
        };
        $walkPreviewable($tree);

        $this->adminDisplay('template_index', [
            'themes'        => $themeList,
            'current'       => $theme,
            'tree'          => $tree,
            'pluginLabels'  => $pluginLabels,
            'previewable'   => $previewable,
            'admin'         => $this->getAdmin(),
        ]);
    }

 /**
 * 编辑模板文件（GET 展示 / POST 保存）
 */
    public function edit() {
        if (!$this->hasPermission('template_edit')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $file = input('file', '', 'get');
        $theme = input('theme', 'default', 'get');

        $resolved = $this->resolveTemplatePath($file, $theme);
        if ($resolved === false) {
            $this->adminDisplay('error', [
                'message' => '文件路径非法或不在模板目录内',
                'admin'   => $this->getAdmin(),
            ]);
            return;
        }

 // POST 保存
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            return $this->handleSave($resolved, $file, $theme);
        }

 // GET 展示编辑表单
        $content = file_exists($resolved) ? file_get_contents($resolved) : '';
        $backups = $this->getBackupList($theme, $file);
        $warnings = [];

 // 预检查 include 路径（公共会员模板按主题片段渲染，include 校验放行 vi validateIncludes）
        preg_match_all('/\{include:([^}]+)\}/', $content, $matches);
        if (!empty($matches[1]) && $theme !== $this->memberThemeName()) {
            $themeReal = realpath($this->themeBaseDir($theme));
            foreach ($matches[1] as $incFile) {
                if ($themeReal === false) continue;
                $incPath = $themeReal . '/' . $incFile;
                $incReal = realpath($incPath);
                if ($incReal === false || !$this->isPathInside($incReal, $themeReal)) {
                    $warnings[] = '包含文件路径可能越界: ' . $incFile;
                }
            }
        }

        $this->adminDisplay('template_edit', [
            'file'        => $file,
            'theme'       => $theme,
            'content'     => $content,
            'backups'     => $backups,
            'warnings'    => $warnings,
            'isFullPage'  => $this->isFullPageTemplate($content, $file),
            'admin'       => $this->getAdmin(),
        ]);
    }

 /**
 * 恢复备份版本（POST / Ajax）
 */
    public function restore() {
        if (!$this->hasPermission('template_edit')) {
            $this->json(['success' => false, 'message' => '无权限执行恢复操作']);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求']);
            return;
        }

        $file = input('file', '', 'post');
        $theme = input('theme', 'default', 'post');
        $backupName = input('backup', '', 'post');

        $resolved = $this->resolveTemplatePath($file, $theme);
        if ($resolved === false) {
            $this->json(['success' => false, 'message' => '文件路径非法']);
            return;
        }

        $backupFile = $this->resolveBackupPath($backupName, $theme);
        if ($backupFile === false || !file_exists($backupFile)) {
            $this->json(['success' => false, 'message' => '备份文件不存在或路径非法']);
            return;
        }

 // 恢复前再次备份当前版本（回退保险）
        $this->createBackup($resolved, $theme, $file);

        if (!copy($backupFile, $resolved)) {
            $this->json(['success' => false, 'message' => '恢复失败']);
            return;
        }

        $this->json(['success' => true, 'message' => '已恢复到选定版本']);
    }

 /**
 * 预览模板文件（GET）
 */
    public function preview() {
        if (!$this->hasPermission('template_edit')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $file = input('file', '', 'get');
        $theme = input('theme', 'default', 'get');

        $resolved = $this->resolveTemplatePath($file, $theme);
        if ($resolved === false) {
            http_response_code(404);
            echo '文件不存在或路径非法';
            return;
        }

        $content = file_exists($resolved) ? file_get_contents($resolved) : '';

 // 输出纯文本预览（不执行 PHP，仅展示原始代码）
        header('Content-Type: text/plain; charset=utf-8');
        echo $content;
        exit;
    }

 /**
 * 页面结果式预览（GET，一期）
 *
 * 三条硬约束：
 * 1. 仅完整页面模板（含 <!DOCTYPE html>/<html> 且非 head/header/footer 片段）；
 * 2. 仅预览已保存文件，不接收 POST 未保存内容；
 * 3. 脱敏样例数据、禁脚本 CSP + nosniff + 禁缓存 + 剥离脚本纵深防御；
 * 模板编辑页用 <iframe sandbox=""> 承载，禁止 allow-scripts 与 allow-same-origin 同时开启。
 */
    public function pagePreview() {
        if (!$this->hasPermission('template_edit')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $file = input('file', '', 'get');
        $theme = input('theme', 'default', 'get');
        $resolved = $this->resolveTemplatePath($file, $theme);
        if ($resolved === false || !is_file($resolved)) {
            http_response_code(404);
            echo '文件不存在或路径非法';
            return;
        }
        $content = file_get_contents($resolved);
        if (!$this->isFullPageTemplate($content, $file)) {
            http_response_code(400);
            echo '该文件不是完整页面模板，请使用「查看源码」预览';
            return;
        }

        try {
            $view = new \qbcms\Core\View();
            $view->setTemplateName($theme);
            $html = $view->render('', $this->previewSampleData(), [
                'file'         => $resolved,
                'bypass_cache' => true,
            ]);
        } catch (\Throwable $e) {
            $html = '<div style="padding:24px;color:#b91c1c;font-family:sans-serif;">模板预览渲染失败：' . e($e->getMessage()) . '</div>';
        }

 // 纵深防御：剥离脚本与内联事件属性（CSP 之外再兜一层）
        $html = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html);
        $html = preg_replace('#<script\b[^>]*/?>#is', '', $html);
        $html = preg_replace('#\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);
        $html = preg_replace('#\sjavascript\s*:#i', 'blocked:', $html);

 // 修相对资源路径（指向被预览主题目录），绝不注入后台会话/CSRF token
        $safeTheme = preg_match('/^[A-Za-z0-9_-]+$/', (string)$theme) ? (string)$theme : 'default';
        $baseTag = '<base href="/template/' . $safeTheme . '/">';
        if (preg_match('/<head[^>]*>/i', $html)) {
            $html = preg_replace('/<head[^>]*>/i', '$0' . "\n" . $baseTag, $html, 1);
        } else {
            $html = $baseTag . $html;
        }
        $html .= "\n<!-- 页面预览（脱敏样例数据 · 禁脚本 · 禁缓存） -->";

        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; script-src 'none'; style-src 'self' 'unsafe-inline' http: https:; img-src 'self' data: http: https:; font-src 'self' data:; frame-ancestors 'self'");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo $html;
        exit;
    }

 /* ==================== 私有方法 ==================== */

 /**
 * 是否为完整页面模板（结果式预览一期仅开放此类文件）
 *
 * 判据：内容含 doctype/<html> 起始标签；另按文件名排除 head/header/footer 等
 * 被 include 的骨架片段——head.html 自带 <!DOCTYPE html><html> 但只是页面头，
 * 单独渲染出来既没有 <body> 也不是用户想看的「页面结果」。
 *
 * @param string $content 已保存文件内容
 * @param string $file 相对主题目录路径（用于片段排除）
 * @return bool
 */
    private function isFullPageTemplate($content, $file = '')
    {
        $base = strtolower(basename((string)$file));
        if (in_array($base, ['head.html', 'header.html', 'footer.html', 'pagination.html', 'nav_search.html'], true)) {
            return false;
        }
        $content = (string)$content;
        if (!preg_match('/<!doctype\s+html|<html[\s>]/i', $content)) {
            return false;
        }
        return true;
    }

 /**
 * 预览场景脱敏样例数据（绝不注入后台 $_SESSION / CSRF token / 真实会员数据）
 */
    private function previewSampleData()
    {
        $siteName = (string)site_config('site_name', '本站');
        $sampleArticle = [
            'id' => 0, 'title' => '示例文章标题', 'subtitle' => '示例副标题',
            'description' => '这是用于模板预览的示例摘要，不包含任何真实业务数据。',
            'content' => '<p>这是模板页面预览的示例正文，用于查看排版与样式效果。</p>',
            'author' => '示例作者', 'source' => '示例来源', 'hits' => 0,
            'create_time' => time(), 'update_time' => time(), 'publish_time' => time(),
            'category_id' => 0, 'member_only' => 0, 'member_roles' => '',
            'thumb' => '', 'url' => '/', 'tags' => [],
        ];
        $sampleCategory = [
            'id' => 0, 'name' => '示例栏目', 'alias' => 'demo',
            'description' => '示例栏目简介', 'image' => '', 'model' => 'article',
            'member_read' => 0, 'member_only' => 0, 'url' => '/',
        ];
        return [
            'is_static'          => true,
            'page_meta'          => '<title>页面预览 - ' . e($siteName) . '</title>',
            'member_links'       => '<span>示例会员链接</span>',
            'nav_search_form'    => '<form action="/search/" method="get"><input type="text" name="keyword" placeholder="搜索示例"></form>',
            'breadcrumb'         => '<a href="/">首页</a> &raquo; <span>示例栏目</span>',
            'breadcrumb_schema'  => '',
            'site_name'          => $siteName,
            'category'           => $sampleCategory,
            'article'            => $sampleArticle,
            'page'               => ['title' => '示例单页', 'content' => '<p>示例单页内容</p>'],
            'navCats'            => [],
            'list'               => [$sampleArticle, $sampleArticle],
            'articles'           => [$sampleArticle, $sampleArticle],
            'links'              => [['name' => '示例友链', 'url' => '#', 'description' => '示例友链简介', 'logo' => '']],
            'link_hero'          => '',
            'link_meta'          => '<title>友情链接 - ' . e($siteName) . '</title>',
            'topics'             => [['title' => '示例专题', 'description' => '示例专题简介', 'url' => '/topic/']],
            'tags'               => [['name' => '示例标签', 'url' => '/tag/']],
        ];
    }

 /**
 * 处理保存逻辑（POST）
 */
    private function handleSave($resolved, $file, $theme) {
        $content = input('content', '', 'post');
 // 校验 content 字段存在
        if (!isset($_POST['content'])) {
            $this->json(['success' => false, 'message' => '内容不能为空']);
            return;
        }

 // 标签闭合校验
        $validation = $this->validateTemplateTags($content);
        if (!$validation['valid']) {
            $this->json([
                'success' => false,
                'message' => '标签语法错误: ' . $validation['message'],
                'line'    => $validation['line'] ?? null,
            ]);
            return;
        }

 // include 路径校验
        $includeCheck = $this->validateIncludes($content, $theme);
        if (!$includeCheck['valid']) {
            $this->json([
                'success' => false,
                'message' => '包含路径错误: ' . $includeCheck['message'],
            ]);
            return;
        }

 // 保存前自动备份
        $this->createBackup($resolved, $theme, $file);

 // 写入文件
        $bytes = file_put_contents($resolved, $content);
        if ($bytes === false) {
            $this->json(['success' => false, 'message' => '文件写入失败，请检查目录权限']);
            return;
        }

        $this->json([
            'success'   => true,
            'message'   => '保存成功',
            'backup'    => true,
            'bytes'     => $bytes,
        ]);
    }

 /**
 * 构建目录树（递归）
 */
    private function buildTree($dir, $theme, $prefix = '') {
        $items = [];
        if (!is_dir($dir)) return $items;

        $dh = opendir($dir);
        if (!$dh) return $items;

        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            $relative = $prefix ? $prefix . '/' . $entry : $entry;

            if (is_dir($path)) {
                $sub = $this->buildTree($path, $theme, $relative);
                $items[] = [
                    'name'    => $entry,
                    'type'    => 'dir',
                    'path'    => $relative,
                    'children'=> $sub,
                ];
            } else {
                $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                if (!in_array($ext, $this->allowedExt)) continue;
                $items[] = [
                    'name'    => $entry,
                    'type'    => 'file',
                    'path'    => $relative,
                    'size'    => $this->formatSize(filesize($path)),
                    'mtime'   => date('Y-m-d H:i:s', filemtime($path)),
                    'ext'     => $ext,
                ];
            }
        }
        closedir($dh);

 // 目录在前，文件在后，均按名称排序
        usort($items, function ($a, $b) {
            if ($a['type'] !== $b['type']) return $a['type'] === 'dir' ? -1 : 1;
            return strcasecmp($a['name'], $b['name']);
        });

        return $items;
    }

 /**
 * 解析并校验模板文件路径
 * @return string|false
 */
    private function resolveTemplatePath($relative, $theme = 'default') {
        if (empty($relative)) return false;
 // 只允许 .html/.htm/.css/.js
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($ext, $this->allowedExt)) return false;

 // 防路径注入
        $relative = str_replace('\\', '/', $relative);
        if (strpos($relative, '..') !== false) return false;
        if (strpos($relative, './') !== false) return false;
        if ($relative[0] === '/') return false;

        $themeDir = realpath($this->themeBaseDir($theme));
        if ($themeDir === false) return false;

        $path = realpath($themeDir . '/' . $relative);
        if ($path === false) {
 // 文件不存在时检查父目录是否在范围内
            $dir = realpath(dirname($themeDir . '/' . $relative));
            if ($dir === false || !$this->isPathInside($dir, $themeDir)) return false;
            return $themeDir . '/' . $relative;
        }

        if (!$this->isPathInside($path, $themeDir)) return false;
        if (!is_file($path) && !is_writable(dirname($path))) return false;

        return $path;
    }

 /**
 * 校验模板标签闭合（起委托公共校验器，与「自定义内容」片段共用同一套规则）
 * @return array ['valid' => bool, 'message' => string, 'line' => int|null]
 */
    private function validateTemplateTags($content) {
        return \qbcms\Core\TemplateTags::validate($content);
    }

 /**
 * 校验 include 路径不越界
 */
    private function validateIncludes($content, $theme) {
        preg_match_all('/\{include:([^}]+)\}/', $content, $matches);
        if (empty($matches[1])) return ['valid' => true, 'message' => ''];

        if ($theme === $this->memberThemeName()) {
 // 公共会员模板：允许 include 命中任一主题目录或公共目录的片段（head/header/footer）
 // 校验范围：禁止穿越与绝对路径即可，目录归属由渲染期解析
            foreach ($matches[1] as $incFile) {
                $incFile = trim($incFile);
                if (strpos($incFile, '..') !== false || strpos($incFile, './') !== false || $incFile[0] === '/') {
                    return ['valid' => false, 'message' => '包含路径非法: ' . $incFile];
                }
            }
            return ['valid' => true, 'message' => ''];
        }

        $themeDir = realpath($this->themeBaseDir($theme));
        if ($themeDir === false) return ['valid' => false, 'message' => '主题目录不存在'];

        foreach ($matches[1] as $incFile) {
            $incFile = trim($incFile);
            if (strpos($incFile, '..') !== false) {
                return ['valid' => false, 'message' => '包含路径禁止穿越: ' . $incFile];
            }
            $incPath = realpath($themeDir . '/' . $incFile);
            if ($incPath === false) {
 // 文件不存在，检查目录是否在范围内
                $incDir = realpath(dirname($themeDir . '/' . $incFile));
                if ($incDir === false || !$this->isPathInside($incDir, $themeDir)) {
                    return ['valid' => false, 'message' => '包含路径越界: ' . $incFile];
                }
            } else {
                if (!$this->isPathInside($incPath, $themeDir)) {
                    return ['valid' => false, 'message' => '包含路径越界: ' . $incFile];
                }
            }
        }

        return ['valid' => true, 'message' => ''];
    }

 /**
 * 创建模板备份
 * @param string $filePath 模板物理路径
 * @param string $theme 主题名
 * @param string $key 备份标识（模板相对路径，如 member/login.html；目录分隔符转为 __ 防同名冲突）
 */
    private function createBackup($filePath, $theme, $key) {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) return;
        if (!is_dir($this->backupDir)) {
            @mkdir($this->backupDir, 0755, true);
        }
        $backupBase = realpath($this->backupDir);
        if ($backupBase === false) return;
        $themeBackupDir = $backupBase . '/' . $theme;
        if (!is_dir($themeBackupDir)) {
            @mkdir($themeBackupDir, 0755, true);
        }
        $themeBackupDir = realpath($themeBackupDir);
        if ($themeBackupDir === false || !$this->isPathInside($themeBackupDir, $backupBase)) return;

        $backupKey = str_replace('/', '__', $key);
        $backupName = $backupKey . '_' . date('Ymd_His') . '.bak';
        $backupPath = $themeBackupDir . '/' . $backupName;

        if (file_exists($filePath)) {
            copy($filePath, $backupPath);
        }

        $this->cleanupBackups($theme, $key);
    }

 /**
 * 获取某文件的备份列表（按时间倒序）
 * @param string $theme 主题名
 * @param string $key 模板相对路径（如 member/login.html），目录分隔符转为 __
 */
    private function getBackupList($theme, $key) {
        $dir = $this->backupDir . '/' . $theme;
        if (!is_dir($dir)) return [];

        $files = [];
        $dh = opendir($dir);
        if (!$dh) return [];

        $prefix = str_replace('/', '__', $key) . '_';
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || substr($entry, 0, strlen($prefix)) !== $prefix) continue;
            $path = $dir . '/' . $entry;
            if (!is_file($path)) continue;
            $files[] = [
                'name'  => $entry,
                'time'  => date('Y-m-d H:i:s', filemtime($path)),
                'size'  => $this->formatSize(filesize($path)),
            ];
        }
        closedir($dh);

        usort($files, function($a, $b) {
            return strcmp($b['name'], $a['name']);
        });

        return $files;
    }

 /**
 * 清理超期备份，保留最近 N 个
 */
    private function cleanupBackups($theme, $key) {
        $backups = $this->getBackupList($theme, $key);
        if (count($backups) <= $this->maxBackups) return;

        $toDelete = array_slice($backups, $this->maxBackups);
        $dir = $this->backupDir . '/' . $theme;
        foreach ($toDelete as $item) {
            @unlink($dir . '/' . $item['name']);
        }
    }

 /**
 * 判断路径是否位于指定目录内
 *
 * 统一分隔符后按“目录 + 分隔符”比较，避免 /theme/default2 被误判为
 * /theme/default 的子路径；路径等于目录本身时视为在目录内。
 *
 * @param string $path
 * @param string $dir
 * @return bool
 */
    private function isPathInside($path, $dir) {
        $path = rtrim(str_replace('\\', '/', (string)$path), '/');
        $dir  = rtrim(str_replace('\\', '/', (string)$dir), '/');
        if ($path === '' || $dir === '') {
            return false;
        }
        return $path === $dir || strpos($path, $dir . '/') === 0;
    }

 /**
 * 解析并校验备份文件路径
 */
    private function resolveBackupPath($name, $theme) {
        if (empty($name)) return false;
        if (preg_match('/\.\./', $name)) return false;
        if (!preg_match('/^[\w\-\.]+_\d{8}_\d{6}\.bak$/', $name)) return false;

        $dir = realpath($this->backupDir . '/' . $theme);
        if ($dir === false) return false;

        $path = realpath($dir . '/' . $name);
        if ($path === false) return false;
        if (!$this->isPathInside($path, $dir)) return false;
        if (!is_file($path)) return false;

        return $path;
    }

 /**
 * 格式化文件大小
 */
    private function formatSize($bytes) {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 2) . ' KB';
        if ($bytes < 1073741824) return round($bytes / 1048576, 2) . ' MB';
        return round($bytes / 1073741824, 2) . ' GB';
    }
}
