<?php
/**
 * 相册插件 - 单图浏览入口控制器（前台）
 *
 * 插件 routes() 声明 /photo-{id}.html -> Photo@index，
 * 由核心 Router 加载 \plugin\album\controller\PhotoController；
 * 实际逻辑复用 AlbumController::photo()。
 * URL：
 *   /photo-{id}.html 或 index.php?c=Photo&a=index&id={id}
 */
namespace plugin\album\controller;

class PhotoController extends AlbumController
{
    /**
     * 单图浏览入口（继承 photo() 逻辑）
     */
    public function index() {
        $this->photo();
    }
}