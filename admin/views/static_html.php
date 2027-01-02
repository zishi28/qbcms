<?php
/**
 * 静态 HTML 管理视图
 *
 * 接收变量：
 * @var string $msg 提示消息
 * @var string $type 提示类型（success / warning / error / info）
 */
$typeClass = 'alert-info';
switch ($type) {
    case 'success': $typeClass = 'alert-success'; break;
    case 'warning': $typeClass = 'alert-warning'; break;
    case 'error':   $typeClass = 'alert-error';   break;
}

// 方案 A：完全动态模式下静态化一律视为关闭（与 html_static_enabled 同口径）
$rewriteOn     = function_exists('url_rewrite_enabled') ? url_rewrite_enabled() : true;
$staticEnabled = $rewriteOn && site_config('html_static_enable', '0') === '1';
$autoEnabled   = $rewriteOn && site_config('html_static_auto', '0') === '1';
$autorun       = isset($autorun) ? (int)$autorun : 0;
$autorunTask   = isset($autorunTask) && is_array($autorunTask) ? $autorunTask : null;
?>

<div class="page-header">
    <h2>静态 HTML 管理</h2>
    <p class="page-desc">一键生成或清理全站静态 HTML 文件（统一输出到 static/html/），减轻服务器压力。</p>
</div>

<?php if (!$rewriteOn): ?>
<div class="alert alert-warning">
    <strong>当前为「完全动态」模式</strong>：伪静态地址已关闭，静态 HTML 不生成也不读取。如需静态化，请先在「站点设置 → 伪静态地址」开启后重新生成。
</div>
<?php endif; ?>

<?php if (!empty($msg)): ?>
<div class="alert <?php echo $typeClass; ?>">
    <?php echo e($msg); ?>
</div>
<?php endif; ?>

<?php if ($autorunTask && in_array($autorunTask['status'], ['pending', 'running'], true)): ?>
<div class="alert alert-info">
    静态生成任务 #<?php echo (int)$autorunTask['id']; ?> 正在按批次执行，本页会自动续跑，请保持页面打开。
    当前阶段：<?php echo e($autorunTask['stage']); ?>，已处理 <?php echo (int)$autorunTask['processed']; ?> 个。
</div>
<form id="static-autorun" method="post" action="<?php echo admin_url('StaticHtml', 'runTask'); ?>" style="display:none;">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="task_id" value="<?php echo (int)$autorunTask['id']; ?>">
</form>
<script>setTimeout(function(){var f=document.getElementById('static-autorun');if(f){f.submit();}},400);</script>
<?php endif; ?>

<div class="panel">
    <div class="panel-header"><h3>当前状态</h3></div>
    <div class="panel-body">
        <div class="status-grid">
            <div class="status-item">
                <span class="status-label">静态生成</span>
                <span class="status-value <?php echo $staticEnabled ? 'on' : 'off'; ?>">
                    <?php echo $staticEnabled ? '已启用' : '已关闭'; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">自动更新</span>
                <span class="status-value <?php echo $autoEnabled ? 'on' : 'off'; ?>">
                    <?php echo $autoEnabled ? '已启用' : '已关闭'; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">开关位置</span>
                <span class="status-value">
                    <a href="<?php echo admin_url('Settings', 'index', ['tab' => 'address']); ?>">前往设置 → URL 与性能</a>
                </span>
            </div>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>生成静态页</h3></div>
    <div class="panel-body">
        <div class="action-list">
            <div class="action-item">
                <form method="post" action="<?php echo admin_url('StaticHtml', 'generate'); ?>" class="inline-form">
                    <input type="hidden" name="mode" value="incremental">
                    <button type="submit" class="btn btn-primary">生成新页面</button>
                </form>
                <p class="action-note">只重出上次生成之后新增或改过的页面，最快。</p>
            </div>
            <div class="action-item">
                <form method="post" action="<?php echo admin_url('StaticHtml', 'generate'); ?>" class="inline-form">
                    <input type="hidden" name="mode" value="full">
                    <button type="submit" class="btn btn-default" onclick="return confirm('确定全部重新生成吗？会创建后台任务，不在当前网页请求中同步执行。');">全部重新生成</button>
                </form>
                <p class="action-note">按当前内容把全站页面重出一遍，最彻底也最慢。</p>
            </div>
        </div>
        <div class="hint">生成范围：首页、栏目页、文章页、单页、专题、留言板、自定义模型。</div>
        <div class="hint">任务分批执行，本页开着会自动续跑；关掉页面任务暂停，重新进入本页可继续。</div>
        <div class="alert alert-info" style="margin-top:12px;">
            正常使用不需要命令行。浏览器关闭后若需无人值守执行，可由服务器计划任务运行 <code>php app/Console/static_build.php --queue --once</code>；该脚本不能通过网址访问。
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>删除静态页</h3></div>
    <div class="panel-body">
        <div class="hint" style="margin:0 0 10px;">以下操作不可恢复，点之前先看清删的是哪一块。</div>
        <div class="action-list">
            <div class="action-item">
                <form method="post" action="<?php echo admin_url('StaticHtml', 'clear'); ?>" class="inline-form">
                    <button type="submit" class="btn btn-danger" onclick="return confirm('确定删除全部静态文件吗？操作不可恢复。');">删除全部静态页</button>
                </form>
                <p class="action-note">清空 static/html/ 下所有产物，前台改由 PHP 动态输出。</p>
            </div>
            <div class="action-item">
                <form method="post" action="<?php echo admin_url('StaticHtml', 'legacy'); ?>" class="inline-form">
                    <button type="submit" class="btn btn-default" onclick="return confirm('确定删除旧版文章页（static/html/article/）吗？栏目无可承载别名的文章产物会被保留。');">删除旧版文章页</button>
                </form>
                <p class="action-note">只清 v1.x 遗留的 static/html/article/；栏目没有别名的文章页会保留。</p>
            </div>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>最近生成任务</h3></div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>ID</th><th>类型</th><th>状态</th><th>阶段</th><th>已处理</th><th>成功</th><th>失败</th><th>更新时间</th></tr></thead>
                <tbody>
                <?php if (empty($tasks)): ?>
                    <?php echo admin_empty_row(8, '暂无任务'); ?>
                <?php else: foreach ($tasks as $task): ?>
                    <tr>
                        <td>#<?php echo (int)$task['id']; ?></td>
                        <td><?php echo $task['mode'] === 'incremental' ? '增量' : '全量'; ?></td>
                        <td><?php echo e($task['status']); ?></td>
                        <td><?php echo e($task['stage']); ?></td>
                        <td><?php echo (int)$task['processed']; ?></td>
                        <td><?php echo (int)$task['ok_count']; ?></td>
                        <td><?php echo (int)$task['fail_count']; ?></td>
                        <td><?php echo !empty($task['updated_at']) ? date('Y-m-d H:i:s', (int)$task['updated_at']) : '—'; ?></td>
                    </tr>
                    <?php if (!empty($task['error_text'])): ?>
                    <tr><td colspan="8" class="text-danger"><?php echo nl2br(e($task['error_text'])); ?></td></tr>
                    <?php endif; ?>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php
// 站点地图状态（控制器未传时自行取一次）
$sm = (isset($sitemap) && is_array($sitemap)) ? $sitemap : \qbcms\Core\Sitemap::info();
?>

<div class="panel">
    <div class="panel-header"><h3>站点地图（/sitemap.xml）</h3></div>
    <div class="panel-body">
        <div class="status-grid">
            <div class="status-item">
                <span class="status-label">站点地址</span>
                <span class="status-value">
                    <?php echo e($sm['base']); ?>
                    <span class="u-fs-12 u-muted">
                        （<?php echo $sm['source'] === 'setting' ? '取后台「网站地址」设置' : '当前访问域名'; ?>）
                    </span>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">收录地址数</span>
                <span class="status-value <?php echo $sm['exists'] ? 'on' : 'off'; ?>">
                    <?php if ($sm['exists']): ?>
                        <?php echo (int)$sm['urls']; ?> 条<?php echo $sm['shards'] > 0 ? '（索引 + ' . (int)$sm['shards'] . ' 个分片）' : ''; ?>
                    <?php else: ?>
                        尚未生成
                    <?php endif; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">最近生成</span>
                <span class="status-value"><?php echo $sm['exists'] ? e($sm['last_built']) : '—'; ?></span>
            </div>
            <div class="status-item">
                <span class="status-label">robots.txt</span>
                <span class="status-value <?php echo $sm['robots'] ? 'on' : 'off'; ?>">
                    <?php echo $sm['robots'] ? '已存在' : '未生成'; ?>
                </span>
            </div>
        </div>

        <?php if (!empty($sm['weak'])): ?>
        <div class="alert alert-warning" style="margin:12px 0 0;">
            当前未能确定对外的正式站点地址：既没有填写「网站地址」，当前访问域名也是本机 / 内网地址。
            按这个地址（<code><?php echo e($sm['base']); ?></code>）写出的站点地图对搜索引擎无效，请到
            <a href="<?php echo admin_url('Settings', 'index', ['tab' => 'basic']); ?>">设置 → 网站地址</a>
            填写正式域名后重新生成。
        </div>
        <?php endif; ?>

        <div class="action-row" style="margin-top:16px;">
            <form method="post" action="<?php echo admin_url('StaticHtml', 'sitemap'); ?>" class="inline-form">
                <button type="submit" class="btn btn-primary" onclick="return confirm('确定重新生成站点地图吗？内容变更后系统已会自动重写。');">
                    生成站点地图
                </button>
            </form>
            <?php if ($sm['exists']): ?>
            <a href="<?php echo e($sm['url']); ?>" target="_blank" class="btn btn-default">打开 /sitemap.xml</a>
            <?php endif; ?>
        </div>
        <div class="hint">
            收录范围：首页、留言板、专题列表、栏目页、文章、单页、自定义模型列表与内容详情（列表只收录第一页）。<br>
            输出为站点根目录下的真实文件 <code>sitemap.xml</code>，抓取时由 Web 服务器直接返回，不需要执行 PHP；地址数超过 5 万条时自动拆分为 <code>sitemap-N.xml</code>，并以 <code>sitemap.xml</code> 作为索引文件。<br>
            生成与本页的「静态化开关」无关；内容增删改后系统会自动重写该文件。<code>robots.txt</code> 仅在缺失时生成，已存在则保留站点自己的文件，不覆盖。
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>目录说明</h3></div>
    <div class="panel-body">
        <ul class="dir-list">
            <li><code>static/html/index.html</code> — 首页</li>
            <li><code>static/html/list/{id}.html</code> — 栏目页（分页 {id}_p{n}.html）</li>
            <li><code>static/html/{栏目别名}/index.html</code> — 栏目别名页（分页 page-{n}.html）</li>
            <li><code>static/html/{栏目别名}/{id}.html</code> — 文章页（与规范地址一致；栏目无可承载别名时回退 <code>article/{id}.html</code>）</li>
            <li><code>static/html/page/{alias}.html</code> — 单页</li>
            <li><code>static/html/topic/index.html</code> — 专题列表</li>
            <li><code>static/html/topic/{alias}.html</code> — 专题详情</li>
            <li><code>static/html/guestbook.html</code> — 留言板</li>
            <li><code>static/html/{模型基址}/index.html</code> — 自定义模型列表（分页 page-{n}.html）</li>
            <li><code>static/html/{模型基址}/{id}.html</code> — 自定义模型详情</li>
        </ul>
        <div class="hint">静态产物统一输出到 static/html/，与 static/ 下的公共资源隔离，便于单独清理与升级保护；需配合 IIS / Apache 伪静态规则使 static/html/ 优先命中。</div>
        <div class="hint">v1.x 时期的文章产物统一落在 static/html/article/，现在由栏目别名目录承载（见上一行）；升级后残留的旧文件用本页「删除旧版文章页」清掉即可。</div>
    </div>
</div>

<style>
.status-grid { display: flex; gap: 40px; flex-wrap: wrap; }
.status-item { display: flex; flex-direction: column; gap: 4px; }
.status-label { font-size: 13px; color: var(--admin-text-muted); }
.status-value { font-size: 16px; font-weight: 500; color: var(--admin-text); }
.status-value.on  { color: #52c41a; }
.status-value.off { color: var(--admin-text-muted); }
.status-value a { color: var(--admin-primary); text-decoration: none; }
.status-value a:hover { text-decoration: underline; }
.action-row { display: flex; gap: 16px; align-items: center; flex-wrap: wrap; margin-bottom: 8px; }
.inline-form { display: inline-block; }
/* 操作列表：一行一个按钮，说明跟在按钮后面；按钮等宽，说明左缘对齐 */
.action-list { display: flex; flex-direction: column; gap: 10px; }
.action-item { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.action-item .inline-form { display: block; flex: 0 0 auto; }
.action-item .btn { width: 150px; text-align: center; }
.action-note { font-size: 12px; color: var(--admin-text-muted); margin: 0; line-height: 1.5; }
.hint { font-size: 12px; color: var(--admin-text-muted); margin-top: 8px; }
.dir-list { list-style: none; padding: 0; margin: 0; }
.dir-list li { font-size: 13px; color: var(--admin-text-secondary); padding: 4px 0; }
.dir-list code { background: var(--admin-surface-alt); padding: 2px 6px; border-radius: 3px; font-size: 12px; }
.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }
.alert-warning { background: #fffbe6; border: 1px solid #ffe58f; color: #d48806; }
.alert-info    { background: var(--admin-info-bg); border: 1px solid #91d5ff; color: #1890ff; }
</style>