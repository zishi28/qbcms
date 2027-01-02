<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\StaticHtml;
use qbcms\Core\StaticBuildService;
use qbcms\Core\Sitemap;
use qbcms\Core\Log;

/**
 * 静态 HTML 管理控制器
 * 提供「一键生成」「全部清理」等工具入口
 */
class StaticHtmlController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

 /**
 * 静态 HTML 工具首页
 */
    public function index() {
        $msg  = input('msg', '', 'get');
        $type = input('type', 'info', 'get');

        $build = new StaticBuildService();
        $tasks = $build->listTasks(10);
        $autorun = (int)input('autorun', 0, 'get');
 // 重新进入本页时，自动接续最近一个未完成任务；不需要用户记任务号或手动拼地址。
        if ($autorun <= 0) {
            foreach ($tasks as $row) {
                if (in_array($row['status'], ['pending', 'running'], true)) {
                    $autorun = (int)$row['id'];
                    break;
                }
            }
        }
        $autorunTask = $autorun > 0 ? $build->getTask($autorun) : null;

        $this->adminDisplay('static_html', [
            'msg'          => $msg,
            'type'         => $type,
            'admin'        => $this->getAdmin(),
            'sitemap'      => Sitemap::info(),
            'tasks'        => $tasks,
            'autorun'      => $autorun,
            'autorunTask'  => $autorunTask,
        ]);
    }

 /**
 * 创建静态生成任务。Web 请求不同步执行全站生成，由 CLI worker 分批消费。
 */
    public function generate() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $mode = input('mode', 'full', 'post') === 'incremental' ? 'incremental' : 'full';
        $build = new StaticBuildService();
        $taskId = $build->enqueue($mode);
        $label = $mode === 'incremental' ? '增量生成' : '全量重建';
        Log::record('static_html', 'enqueue', $taskId, '创建' . $label . '任务');

        $msg = '已创建' . $label . '任务 #' . $taskId . '，正在按批次自动执行。';
        redirect(admin_url('StaticHtml', 'index', ['msg' => $msg, 'type' => 'success', 'autorun' => $taskId]));
    }

 /**
 * 后台执行一批静态生成任务。页面会按任务进度自动续跑，不需要拼 URL 或手动执行。
 */
    public function runTask() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }
        $taskId = (int)input('task_id', 0, 'post');
        if ($taskId <= 0) {
            redirect(admin_url('StaticHtml', 'index', ['msg' => '任务 ID 无效', 'type' => 'error']));
        }
        $build = new StaticBuildService();
        $owner = 'admin:' . session_id();
        $task = $build->process($taskId, 100, true, $owner);
        if ($task === false) {
            redirect(admin_url('StaticHtml', 'index', [
                'msg' => '任务 #' . $taskId . ' 正由其他进程执行，请稍后刷新查看。',
                'type' => 'warning',
            ]));
        }
        $msg = '任务 #' . $taskId . '：已处理 ' . (int)$task['processed']
             . ' 个，成功 ' . (int)$task['ok_count'] . ' 个，失败 ' . (int)$task['fail_count'] . ' 个';
        $params = ['msg' => $msg, 'type' => $task['fail_count'] > 0 ? 'warning' : 'success'];
        if (in_array($task['status'], ['pending', 'running'], true)) {
            $params['autorun'] = $taskId;
        } else {
            $params['msg'] .= $task['status'] === 'done' ? '，任务已完成。' : '，任务已失败。';
        }
        redirect(admin_url('StaticHtml', 'index', $params));
    }

 /**
 * 清理全部静态文件（AJAX / POST）
 */
    public function clear() {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $sh = new StaticHtml();
        $sh->clearAll();

        Log::record('static_html', 'clear', 0, '静态页已清理');

        redirect(admin_url('StaticHtml', 'index', ['msg' => '静态文件已全部清理', 'type' => 'success']));
    }

 /**
 * 生成站点地图与 robots.txt（POST）
 *
 * 与「静态化开关」无关：站点地图是全站 URL 清单，
 * 静态化关闭时 /sitemap.xml 也应可用；内容变更后系统已会自动重写。
 */
    public function sitemap() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $res = Sitemap::write();

        if (!empty($res['ok'])) {
            $msg = "站点地图已生成：收录 {$res['urls']} 条地址，输出 /sitemap.xml";
            if (!empty($res['shards'])) {
                $msg .= "（已拆分为 {$res['shards']} 个分片文件）";
            }
            $msg .= ($res['robots'] === 'written')
                ? '，并已生成 /robots.txt'
                : '（robots.txt 已存在，未覆盖）';
            if (!empty($res['weak'])) {
                $msg .= ' | 提示：未配置「网站地址」，当前使用 ' . $res['base']
                      . '，建议到「设置 → 网站地址」填写正式域名后重新生成';
            }
            Log::record('static_html', 'sitemap', 0, '站点地图生成成功：' . $res['urls'] . ' 条');
        } else {
            $msg = '站点地图生成失败：'
                 . (!empty($res['errors']) ? implode('; ', $res['errors']) : '未知错误');
            Log::record('static_html', 'sitemap', 0, '站点地图生成失败');
        }

redirect(admin_url('StaticHtml', 'index', [
            'msg'  => $msg,
            'type' => !empty($res['ok']) ? 'success' : 'error',
        ]));
    }

 /**
 * 清理旧文章产物目录（POST）
 *
 * 文章静态页改落栏目别名目录，升级后执行一次即可清掉 static/html/article/
 * 下不会再更新的旧副本；所属栏目无可承载别名的文章仍以该目录为产物，保留不删。
 */
    public function legacy() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('StaticHtml'));
        }

        $sh  = new StaticHtml();
        $res = $sh->clearLegacyArticleDir();

        Log::record('static_html', 'legacy_clean', 0, '清理旧文章目录：' . $res['removed'] . ' 个文件');

        $msg = '旧文章目录已清理：移除 ' . (int)$res['removed'] . ' 个文件';
        if ((int)$res['kept'] > 0) {
            $msg .= '；' . (int)$res['kept'] . ' 个文件被保留（所属栏目无可承载别名，仍以 article/{id}.html 为产物）';
        }

        redirect(admin_url('StaticHtml', 'index', ['msg' => $msg, 'type' => 'success']));
    }
}
