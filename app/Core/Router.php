<?php
namespace qbcms\Core;

/**
 * 路由器
 * 解析 URL，分发到对应的控制器和方法
 *
 * 支持两种路由方式：
 * 1. 伪静态（web.config / .htaccess 重写后）：index.php?c=List&a=index&id=1
 * 2. REQUEST_URI 直接解析（不依赖伪静态规则）：
 *    /list-1.html、/article-1.html、/list/1、/article/1
 *
 * 兼容 Apache 和 IIS（HTTP_X_ORIGINAL_URL / UNENCODED_URL）
 */
class Router
{
    private $controller;
    private $action;
    private $params;

    /**
     * 解析请求
     */
    public function dispatch() {
        // 优先使用 GET 参数（.htaccess 重写后会设置）
        $controllerName = input('c', '', 'get');
        $actionName     = input('a', '', 'get');

        // 插件路由命中时携带的插件目录名（空表示核心控制器）
        $parsedPlugin = '';

        // 如果 GET 参数中没有控制器，则从 REQUEST_URI 解析
        // 这使得系统不依赖 .htaccess 也能正常工作
        if (empty($controllerName)) {
            $parsed = $this->parseUri();
            if ($parsed === null) {
                (new \qbcms\Core\View())->show404();
                return;
            }
            $controllerName = $parsed['controller'];
            $actionName     = $parsed['action'];
            $parsedPlugin   = isset($parsed['plugin']) ? (string)$parsed['plugin'] : '';
        }

        // 默认控制器和方法
        $controllerName = ucfirst(strtolower($controllerName));
        $controllerName = $controllerName ?: 'Home';
        $actionName     = strtolower($actionName ?: 'index');

        // L5 修复：控制器名/方法名白名单校验，防止类名注入（框架级约束）
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $controllerName)
            || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $actionName)) {
            (new View())->show404();
        }

        // 构造控制器类名：优先核心目录，未命中时尝试已启用插件的控制器
        $class = '\\controller\\' . $controllerName . 'Controller';
        if (!class_exists($class)) {
            $class = $this->resolvePluginController($controllerName, $parsedPlugin);
        }

        if (!class_exists($class)) {
            // 控制器不存在，渲染 404 页面
            (new View())->show404();
        }

        $controller = new $class();

        if (!method_exists($controller, $actionName)) {
            // 方法不存在，渲染 404 页面
            (new View())->show404();
        }

        // 调用控制器方法
        $controller->$actionName();
    }

    /**
     * 从 REQUEST_URI 解析路由
     * 支持 /list-1.html、/article-1.html、/list/1、/article/1 等格式
     * 支持 /alias/ 栏目别名、/topic/alias/ 专题别名
     *
     * @return array ['controller' => string, 'action' => string]
     */
    private function parseUri() {
        // IIS URL Rewrite 重写后 SCRIPT_NAME 会变成 /index.php，
        // 原始 URL 保存在 HTTP_X_ORIGINAL_URL 或 UNENCODED_URL 中
        // Apache 直接用 REQUEST_URI
        $uri = $_SERVER['HTTP_X_ORIGINAL_URL']
            ?? $_SERVER['UNENCODED_URL']
            ?? $_SERVER['REQUEST_URI']
            ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $path = trim($path, '/');

        // 去掉子目录前缀（如果项目不在根目录）
        $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
        if ($scriptDir !== '' && $scriptDir !== '/' && strpos($path, ltrim($scriptDir, '/')) === 0) {
            $path = substr($path, strlen(ltrim($scriptDir, '/')));
            $path = ltrim($path, '/');
        }

        // 空路径 -> 首页
        if ($path === '' || $path === 'index.php') {
            return ['controller' => 'Home', 'action' => 'index'];
        }

        // /page-2/ -> Home@index, page=2
        if (preg_match('/^page-([0-9]+)\/?$/', $path, $m)) {
            $_GET['page'] = $m[1];
            return ['controller' => 'Home', 'action' => 'index'];
        }

        // /search/ -> Search@index（空关键词搜索页）
        if (preg_match('#^search\/?$#', $path)) {
            return ['controller' => 'Search', 'action' => 'index'];
        }

        // /search/关键词/ 或 /search/关键词/all/ -> Search@index
        if (preg_match('#^search/([^/]+)(?:/([^/]+))?\/?$#', $path, $m)) {
            $_GET['keyword'] = $m[1];
            if (!empty($m[2])) {
                $_GET['scope'] = $m[2];
            }
            return ['controller' => 'Search', 'action' => 'index'];
        }

        // /link/apply/ -> Link@apply
        if (preg_match('#^link/apply\/?$#', $path, $m)) {
            return ['controller' => 'Link', 'action' => 'apply'];
        }

        // /list-1.html -> List@index, id=1
        if (preg_match('/^list-([0-9]+)\.html$/', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'List', 'action' => 'index'];
        }

        // /list/1 -> List@index, id=1
        if (preg_match('#^list/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'List', 'action' => 'index'];
        }

        // /article-1.html -> Article@index, id=1
        if (preg_match('/^article-([0-9]+)\.html$/', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'Article', 'action' => 'index'];
        }

        // /article/1 -> Article@index, id=1
        if (preg_match('#^article/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'Article', 'action' => 'index'];
        }

        // /page/alias/ -> Page@show, alias=xxx
        if (preg_match('#^page/([a-zA-Z0-9\-]+)/?$#', $path, $m)) {
            $_GET['alias'] = $m[1];
            return ['controller' => 'Page', 'action' => 'show'];
        }

        // /topic/alias/ -> Topic@show, alias=xxx
        if (preg_match('#^topic/([a-zA-Z0-9\-]+)/?$#', $path, $m)) {
            $_GET['alias'] = $m[1];
            return ['controller' => 'Topic', 'action' => 'show'];
        }

        // /topic -> Topic@index (专题列表页)
        if ($path === 'topic') {
            return ['controller' => 'Topic', 'action' => 'index'];
        }

        // /topic-N.html -> Topic@show, id=N
        if (preg_match('/^topic-([0-9]+)\.html$/', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'Topic', 'action' => 'show'];
        }

        // /topic/N -> Topic@show, id=N
        if (preg_match('#^topic/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'Topic', 'action' => 'show'];
        }

        // /tag/ -> Tag@cloud (标签云页)
        if ($path === 'tag') {
            return ['controller' => 'Tag', 'action' => 'cloud'];
        }

        // /tag/标签名/ -> Tag@lists, name=xxx (支持中文标签名)
        if (preg_match('#^tag/(.+?)/?$#', $path, $m)) {
            $_GET['name'] = $m[1];
            return ['controller' => 'Tag', 'action' => 'lists'];
        }

        // /member/login -> Member@login (会员中心)
        if (preg_match('#^member/([a-zA-Z]+)$#', $path, $m)) {
            return ['controller' => 'Member', 'action' => $m[1]];
        }

        // /contribution/list -> Contribution@list (投稿中心)
        if (preg_match('#^contribution/([a-zA-Z]+)$#', $path, $m)) {
            return ['controller' => 'Contribution', 'action' => $m[1]];
        }

        // 插件声明路由优先匹配（消费 Plugin::routes()；命中后由 dispatch 解析插件控制器）
        $pluginHit = $this->matchPluginRoutes($path);
        if ($pluginHit !== null) {
            return $pluginHit;
        }

        // 通用格式：/xxx-1.html 或 /xxx/1
        if (preg_match('/^([a-zA-Z]+)-([0-9]+)\.html$/', $path, $m)) {
            $_GET['id'] = $m[2];
            return ['controller' => ucfirst($m[1]), 'action' => 'index'];
        }
        if (preg_match('#^([a-zA-Z]+)/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[2];
            return ['controller' => ucfirst($m[1]), 'action' => 'index'];
        }

        // 单页模式：/guestbook.html -> Guestbook@index
        if (preg_match('/^([a-zA-Z]+)\.html$/', $path, $m)) {
            return ['controller' => ucfirst($m[1]), 'action' => 'index'];
        }

        // 尝试匹配栏目别名 /alias/
        // 排除已知控制器和保留路径
        $reserved = ['admin', 'install', 'uploads', 'template', 'assets', 'captcha.php', 'favicon.ico', 'topic', 'page', 'list', 'article', 'search', 'member', 'guestbook', 'sitemap', 'tag'];
        $firstSeg = explode('/', $path)[0];
        if (!in_array($firstSeg, $reserved) && preg_match('#^([a-zA-Z0-9\-]+)/?$#', $path, $m)) {
            $alias = $m[1];
            // 查数据库确认是否为有效栏目别名
            try {
                $db = Database::getInstance();
                $cat = $db->fetch(
                    "SELECT id FROM " . $db->table('categories') . " WHERE alias = ? AND status = 1 LIMIT 1",
                    [$alias]
                );
                if ($cat) {
                    $_GET['id'] = $cat['id'];
                    return ['controller' => 'List', 'action' => 'index'];
                }
            } catch (\Exception $e) {}
        }

        // 无法识别的路径，返回 null 表示 404
        return null;
    }

    /**
     * 匹配插件声明的前台路由（PluginManager::getRoutes 消费 Plugin::routes()）
     * pattern 约定为正则表达式（可含捕获组，首捕获组注入 $_GET['id']）
     *
     * @param string $path 已去前导斜杠的路径
     * @return array|null ['controller' => string, 'action' => string, 'plugin' => string]；未命中返回 null
     */
    private function matchPluginRoutes($path)
    {
        try {
            $pluginRoutes = (new \qbcms\Core\PluginManager())->getRoutes();
        } catch (\Throwable $e) {
            // 插件系统异常不阻断核心路由
            return null;
        }
        if (empty($pluginRoutes)) {
            return null;
        }

        $uriPath = '/' . $path;
        foreach ($pluginRoutes as $route) {
            $pattern = isset($route['pattern']) ? (string)$route['pattern'] : '';
            if ($pattern === '') {
                continue;
            }
            if (!preg_match('#^' . $pattern . '$#', $uriPath, $m)) {
                continue;
            }
            if (isset($m[1]) && $m[1] !== '') {
                $_GET['id'] = $m[1];
            }
            return [
                'controller' => ucfirst((string)($route['controller'] ?? 'Home')),
                'action'     => strtolower((string)($route['action'] ?? 'index')),
                'plugin'     => strtolower((string)($route['plugin'] ?? '')),
            ];
        }
        return null;
    }

    /**
     * 解析插件前台控制器类名
     * 优先尝试声明路由命中的插件（$preferPlugin），否则遍历所有已启用插件
     *
     * @param string $controllerName 控制器名（CamelCase）
     * @param string $preferPlugin   插件路由命中时携带的插件目录名
     * @return string 完整类名；未找到返回空字符串
     */
    private function resolvePluginController($controllerName, $preferPlugin = '')
    {
        try {
            $pm = new \qbcms\Core\PluginManager();
            $candidates = [];
            if ($preferPlugin !== '') {
                $candidates[] = $preferPlugin;
            }
            foreach ($pm->getEnabled() as $name => $meta) {
                if ($name !== $preferPlugin) {
                    $candidates[] = $name;
                }
            }
            foreach ($candidates as $pluginName) {
                $safeName = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$pluginName));
                if ($safeName === '') {
                    continue;
                }
                $candidate = '\\plugin\\' . $safeName . '\\controller\\' . $controllerName . 'Controller';
                if (class_exists($candidate)) {
                    return $candidate;
                }
            }
        } catch (\Throwable $e) {
            // 插件不可用时回退到核心 404
        }
        return '';
    }
}
