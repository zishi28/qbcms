<?php
/**
 * 相册插件主类
 * 命名空间：\qbcms\Plugin\Album\Plugin（PluginManager::getPluginClass 约定）
 * 生命周期钩子：install / uninstall / enable / disable / boot
 * 启用状态统一以数据库 plugins.enabled 为准：
 *   - 后台菜单：PluginManager::getAdminMenus() 消费本类 adminMenus() 的结构化声明
 *   - 前台路由：PluginManager::getRoutes() 消费本类 routes() 的声明，由核心 Router 匹配
 */
namespace qbcms\Plugin\Album;

use qbcms\Core\Plugin as BasePlugin;
use qbcms\Core\View;

class Plugin extends BasePlugin
{
    protected $name = 'album';

    /**
     * 安装时（install.sql 已执行）
     */
    public function install()
    {
        // 建表与初始数据由 PluginManager 执行 install.sql 完成，无需额外逻辑
    }

    /**
     * 卸载时（uninstall.sql 执行前）
     */
    public function uninstall($keepData = false)
    {
        // 清理相册专属上传目录
        $albumDir = dirname(dirname(dirname(__DIR__))) . '/uploads/album';
        if (is_dir($albumDir)) {
            $this->rmDirRecursive($albumDir);
        }
    }

    /**
     * 递归删除目录
     */
    protected function rmDirRecursive($dir)
    {
        $files = array_diff(scandir($dir), array('.', '..'));
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->rmDirRecursive($path) : @unlink($path);
        }
        @rmdir($dir);
    }

/**
     * 启用时：注册模板标签。菜单显隐由 PluginManager::getAdminMenus() 依据数据库 plugins.enabled 控制。
     */
    public function enable()
    {
        $this->loadHooks();
    }

    /**
     * 停用时：注销模板标签。菜单显隐由 PluginManager::getAdminMenus() 依据数据库 plugins.enabled 控制。
     */
    public function disable()
    {
        View::unregisterTag('album');
        View::unregisterTagMeta('album');
    }

    /**
     * 系统启动时加载钩子（每次请求都会执行，保证标签可用）
     */
    public function boot()
    {
        $this->loadHooks();
    }

    /**
     * 加载钩子文件（注册 {qbcms:album} 块标签）
     */
    protected function loadHooks()
    {
        $hooksFile = __DIR__ . '/hooks.php';
        if (is_file($hooksFile)) {
            require_once $hooksFile;
        }
    }

    /**
     * 后台菜单（供 PluginManager::getAdminMenus 使用，由核心 layout 消费结构化声明）
     */
    public function adminMenus()
    {
        return [
            ['title' => '相册列表', 'controller' => 'Album', 'action' => 'index', 'perm' => 'plugin.album.list', 'icon' => '&#128196;'],
            ['title' => '新建相册', 'controller' => 'Album', 'action' => 'edit', 'perm' => 'plugin.album.create', 'icon' => '&#10133;'],
        ];
    }

    /**
     * 前台路由（供 PluginManager::getRoutes 使用，由核心 Router 匹配）
     */
    public function routes()
    {
        return [
            ['pattern' => '/album.html', 'controller' => 'Album', 'action' => 'index'],
            ['pattern' => '/album-([0-9]+).html', 'controller' => 'Album', 'action' => 'index'],
            ['pattern' => '/photo-([0-9]+).html', 'controller' => 'Photo', 'action' => 'index'],
        ];
    }
}