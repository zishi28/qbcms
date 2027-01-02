<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 站点体检（只读巡检）
 * 覆盖：运行环境 / 路由与站点 / 存储与数据 / 配置可用性
 * 不做任何写操作，可随时重复执行。
 */
class ToolsHealthController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 体检首页
     */
    public function index()
    {
        if (!$this->hasPermission('tools_health')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $t0 = microtime(true);
        $checks = $this->runChecks();
        $tookMs = (int)round((microtime(true) - $t0) * 1000);

        $summary = ['ok' => 0, 'warn' => 0, 'fail' => 0];
        $groups = [];
        foreach ($checks as $c) {
            if (isset($summary[$c['status']])) {
                $summary[$c['status']]++;
            }
            if (!isset($groups[$c['group']])) {
                $groups[$c['group']] = ['ok' => 0, 'warn' => 0, 'fail' => 0];
            }
            if (isset($groups[$c['group']][$c['status']])) {
                $groups[$c['group']][$c['status']]++;
            }
        }

        $this->adminDisplay('tools_health_index', [
            'admin'     => $this->getAdmin(),
            'checks'    => $checks,
            'summary'   => $summary,
            'groups'    => $groups,
            'tookMs'    => $tookMs,
            'checkedAt' => date('Y-m-d H:i:s'),
            'root'      => $this->root(),
        ]);
    }

    // ================================================================
    // 巡检实现
    // ================================================================

    private function root()
    {
        return dirname(__DIR__, 2);
    }

    private function runChecks()
    {
        $root = $this->root();
        $checks = [];
        $push = function ($group, $item, $status, $value, $advice = '') use (&$checks) {
            $checks[] = [
                'group'  => $group,
                'item'   => $item,
                'status' => $status,
                'value'  => $value,
                'advice' => $advice,
            ];
        };

        // ---------------- 运行环境 ----------------
        $pv = PHP_VERSION;
        // 只卡下限：低于 7.3 会因语法特性（箭头函数、typed properties 等）直接报错。
        // 不设上限——PHP 与 QBCMS 都在持续升级，写死"过新"区间既会过时，也会制造噪音。
        if (version_compare($pv, '7.3', '<')) {
            $push('运行环境', 'PHP 版本', 'fail', $pv, 'QBCMS 2.0 最低要求 PHP 7.3；低于该版本会因语法特性直接报错，页面打不开，请升级 PHP。');
        } else {
            $push('运行环境', 'PHP 版本', 'ok', $pv);
        }

        $dbDriver = '';
        try {
            $dbDriver = (string)$this->db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable $e) {
            $dbDriver = '';
        }

        $needExt = ['pdo', 'mbstring', 'json', 'curl', 'openssl', 'fileinfo'];
        $needExt[] = $dbDriver === 'sqlite' ? 'pdo_sqlite' : 'pdo_mysql';
        $miss = [];
        foreach ($needExt as $ext) {
            if (!extension_loaded($ext)) {
                $miss[] = $ext;
            }
        }
        // 可选扩展只在这里提一句；图像、解压这类与具体功能挂钩的判断放到「功能依赖」分组，
        // 避免同一件事两处给结论、口径不一致。
        $optMiss = [];
        foreach (['sodium' => '部分第三方插件', 'intl' => '中文排序与拼音'] as $ext => $desc) {
            if (!extension_loaded($ext)) {
                $optMiss[] = $ext . '（' . $desc . '）';
            }
        }
        if (!empty($miss)) {
            $push('运行环境', 'PHP 扩展', 'fail', '缺少：' . implode('、', $miss), '缺少必需扩展会导致核心功能不可用，安装后需重启 PHP。');
        } else {
            $push(
                '运行环境',
                'PHP 扩展',
                'ok',
                '必需扩展齐全（' . implode('、', $needExt) . '）',
                empty($optMiss) ? '' : '可选扩展未加载：' . implode('、', $optMiss) . '，仅影响对应功能，不影响主流程。'
            );
        }

        $upText = (string)ini_get('upload_max_filesize') . ' / ' . (string)ini_get('post_max_size');
        $upBytes = $this->iniBytes((string)ini_get('upload_max_filesize'));
        $postBytes = $this->iniBytes((string)ini_get('post_max_size'));
        $unlimited = ($upBytes <= 0 || $postBytes <= 0);
        $limBytes = $unlimited ? 0 : min($upBytes, $postBytes);
        if ($unlimited) {
            $push('运行环境', '上传与 POST 限制', 'ok', 'upload_max_filesize / post_max_size = ' . $upText . '（不限制）');
        } elseif ($limBytes >= 8388608) {
            $push('运行环境', '上传与 POST 限制', 'ok', 'upload_max_filesize / post_max_size = ' . $upText);
        } elseif ($limBytes >= 2097152) {
            $push('运行环境', '上传与 POST 限制', 'warn', 'upload_max_filesize / post_max_size = ' . $upText, '单次上传上限偏小，高清图、压缩包、升级包可能上传失败，建议都提到 8M 以上。');
        } else {
            $push('运行环境', '上传与 POST 限制', 'warn', 'upload_max_filesize / post_max_size = ' . $upText, '上限过低，普通图片上传都可能被拒，请提高 upload_max_filesize 与 post_max_size。');
        }

        $tz = date_default_timezone_get();
        // PRC、Asia/Shanghai、GMT+8 等在国内是同一时区，不能只看字符串是否含 Asia
        $tzOk = in_array(strtoupper($tz), ['PRC', 'ASIA/SHANGHAI', 'ASIA/CHONGQING', 'ASIA/HARBIN', 'ASIA/HONG_KONG', 'GMT+8', 'ETC/GMT-8', 'UTC+8'], true)
            || stripos($tz, 'Shanghai') !== false;
        if ($tzOk) {
            $push('运行环境', '时区', 'ok', $tz);
        } else {
            $push('运行环境', '时区', 'warn', $tz, '面向国内用户建议 Asia/Shanghai（或 PRC），否则发布时间、定时任务、静态页时间会偏移。');
        }

        $free = @disk_free_space($root);
        if ($free === false || $free === null) {
            $push('运行环境', '磁盘剩余空间', 'ok', '服务器未提供该信息', 'disk_free_space 被禁用时可忽略本项。');
        } elseif ($free < 209715200) {
            $push('运行环境', '磁盘剩余空间', 'fail', $this->sizeText($free), '空间严重不足，备份与静态页生成会接连失败，请立刻清理。');
        } elseif ($free < 1073741824) {
            $push('运行环境', '磁盘剩余空间', 'warn', $this->sizeText($free), '剩余空间偏低，建议清理旧备份与旧静态产物。');
        } else {
            $push('运行环境', '磁盘剩余空间', 'ok', $this->sizeText($free));
        }

        $memRaw = (string)ini_get('memory_limit');
        $memBytes = $this->iniBytes($memRaw);
        $maxExec = (int)ini_get('max_execution_time');
        $advice = [];
        if ($memBytes > 0 && $memBytes < 134217728) {
            $advice[] = 'memory_limit 建议 128M 以上';
        }
        if ($maxExec > 0 && $maxExec < 30) {
            $advice[] = 'max_execution_time 建议 30 秒以上，否则批量生成静态页易超时';
        }
        $push(
            '运行环境',
            '内存与执行时间',
            empty($advice) ? 'ok' : 'warn',
            'memory_limit=' . ($memRaw === '' ? '未知' : $memRaw) . '，max_execution_time=' . ($maxExec <= 0 ? '不限' : $maxExec . ' 秒'),
            implode('；', $advice)
        );

        // ---------------- 功能依赖 ----------------
        // 只判「功能用不了」：功能没开就只留说明，不扣分；开了却缺依赖，才算问题。
        $zipOk = class_exists('\ZipArchive');
        $rootWritable = is_writable($root);
        $curlOk = function_exists('curl_init');
        $fopenOk = strtolower((string)ini_get('allow_url_fopen')) !== 'off';
        $chanText = $curlOk ? 'curl' : ($fopenOk ? 'allow_url_fopen' : '无');

        $upValue = '解压 zip ' . ($zipOk ? '已启用' : '未启用')
            . ' / 根目录 ' . ($rootWritable ? '可写' : '不可写')
            . ' / 下载通道 ' . $chanText;
        $upMiss = [];
        if (!$zipOk) {
            $upMiss[] = '未启用 zip 扩展，更新包无法解压';
        }
        if (!$rootWritable) {
            $upMiss[] = '站点根目录不可写，无法写入替换文件';
        }
        if (!$curlOk && !$fopenOk) {
            $upMiss[] = '没有下载通道（curl 未启用且 allow_url_fopen=Off）';
        }
        if (empty($upMiss)) {
            $push('功能依赖', '在线升级', 'ok', $upValue);
        } else {
            $push(
                '功能依赖',
                '在线升级',
                'fail',
                $upValue,
                implode('；', $upMiss) . '。升级要下载压缩包、解压后覆盖项目文件，任一条不满足都会在点「立即升级」时直接报错。zip 缺失同时会让主题/插件安装包上传、附件批量打包下载不可用；补齐后在 php.ini 启用并重启 PHP 即可，不影响前台访问。'
            );
        }

        $gdOk = extension_loaded('gd') && function_exists('imagecreatefromjpeg');
        $gdVer = '';
        if (extension_loaded('gd')) {
            $gdInfo = function_exists('gd_info') ? @gd_info() : [];
            $gdVer = (string)($gdInfo['GD Version'] ?? '');
        }
        $ttfOk = $gdOk && function_exists('imagettftext') && function_exists('imagettfbbox');

        // 水印字体解析顺序与 Watermark 类一致：配置字体 → assets/fonts/*.ttf → 常见系统字体
        $fontFile = '';
        $wmFontCfg = trim((string)site_config('watermark_font', ''));
        if ($wmFontCfg !== '' && is_file($wmFontCfg)) {
            $fontFile = $wmFontCfg;
        }
        if ($fontFile === '' && is_dir($root . '/assets/fonts')) {
            foreach ((array)glob($root . '/assets/fonts/*.[tT][tT][fF]') as $f) {
                $fontFile = (string)$f;
                break;
            }
        }
        if ($fontFile === '') {
            foreach (['C:/Windows/Fonts/simhei.ttf', 'C:/Windows/Fonts/msyh.ttc', 'C:/Windows/Fonts/simsun.ttc', '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'] as $f) {
                if (is_file($f)) {
                    $fontFile = $f;
                    break;
                }
            }
        }

        $wmOn = site_config('watermark_enabled', '0') === '1';
        $wmType = (string)site_config('watermark_type', 'text') === 'image' ? 'image' : 'text';
        $wmText = trim((string)site_config('watermark_text', ''));
        $wmImg = trim((string)site_config('watermark_image', ''));
        if (!$wmOn) {
            $push('功能依赖', '图片水印', 'ok', '未启用', '开启后上传图片会自动加水印，依赖 GD 扩展（文字水印还需中文字体）；当前未启用，不影响上传与前台显示。');
        } elseif (!$gdOk) {
            $push('功能依赖', '图片水印', 'fail', '已开启，但 GD 未启用', '没有 GD 就无法读写图片，加水印会失败，部分上传流程会直接跳过水印；先在 php.ini 启用 extension=gd 并重启 PHP，或先关闭水印。');
        } elseif ($wmType === 'image') {
            if ($wmImg === '') {
                $push('功能依赖', '图片水印', 'fail', '已开启（图片水印），但未选水印图', '图片水印必须有水印图片文件；到「上传与媒体」选择水印图，或改成文字水印。');
            } elseif (stripos($wmImg, 'http') === 0) {
                $push('功能依赖', '图片水印', 'fail', '已开启（图片水印），水印图是远程地址', '当前实现只读取本地图片文件，远程地址会被跳过，等于没加水印；请上传到本站后再选。');
            } elseif (!is_file($root . '/' . ltrim($wmImg, '/'))) {
                $push('功能依赖', '图片水印', 'fail', '已开启（图片水印），水印图文件不存在', '配置里指向的 ' . $wmImg . ' 在磁盘上找不到，合并水印会被跳过；重新选择水印图即可。');
            } else {
                $push('功能依赖', '图片水印', 'ok', '已开启（图片水印），水印图 ' . $wmImg);
            }
        } elseif ($wmText === '') {
            $push('功能依赖', '图片水印', 'warn', '已开启（文字水印），但水印文字为空', '文字为空时不会绘制任何内容，等于没加水印；到「上传与媒体」填上水印文字。');
        } elseif (!$ttfOk) {
            $push('功能依赖', '图片水印', 'warn', '已开启（文字水印 ' . $wmText . '），GD 未编译 FreeType', '缺 FreeType 时只能用 GD 内置位图字体：字号固定很小、不支持中文，水印会退化成乱码或看不见；换用带 FreeType 的 PHP（多数发行版默认带）即可。');
        } elseif ($fontFile === '') {
            $push('功能依赖', '图片水印', 'warn', '已开启（文字水印 ' . $wmText . '），未找到可用字体', '找不到 .ttf 字体时同样会退回内置位图字体，中文显示不了；把字体文件放到 assets/fonts/ 或在设置里指定字体路径。');
        } else {
            $push('功能依赖', '图片水印', 'ok', '已开启（文字水印 ' . $wmText . '），字体 ' . basename($fontFile));
        }

        $capMap = [
            'captcha_admin_login'  => '后台登录',
            'captcha_member_login' => '会员登录',
            'captcha_comment'      => '评论',
            'captcha_guestbook'    => '留言',
            'captcha_contribution' => '投稿',
        ];
        $capOn = [];
        foreach ($capMap as $key => $label) {
            if ((string)site_config($key, '0') === '1') {
                $capOn[] = $label;
            }
        }
        if (empty($capOn)) {
            $push('功能依赖', '图形验证码', 'ok', '全部未开启', '验证码图片依赖 GD 扩展；需要时再开，当前不影响任何流程。');
        } elseif ($gdOk) {
            $push('功能依赖', '图形验证码', 'ok', '已开启：' . implode('、', $capOn), 'GD 已就绪，验证码图片可正常生成。');
        } else {
            $push('功能依赖', '图形验证码', 'fail', '已开启：' . implode('、', $capOn) . '，但 GD 未启用', '验证码图片生成会直接失败，对应表单（如后台登录）将无法提交；先启用 extension=gd，或临时关掉这些验证码。');
        }

        if ($gdOk) {
            // gd_info() 的 GD Version 是 "bundled (2.1.0 compatible)" 这类工程串，只留可读部分
            $gdShow = 'GD 已启用';
            if ($gdVer !== '') {
                $gdShow .= preg_match('/bundled\s*\(([^)]+)\)/i', $gdVer, $m)
                    ? '（' . str_ireplace(' compatible', '', $m[1]) . '）'
                    : '（' . $gdVer . '）';
            }
            $push('功能依赖', '缩略图与图片裁剪', 'ok', $gdShow);
        } else {
            $push('功能依赖', '缩略图与图片裁剪', 'warn', 'GD 未启用', '列表缩略图、后台图片裁剪/压缩会退化为使用原图或直接跳过，附件与相册页会变慢变重；需要这些能力时启用 extension=gd。');
        }

        $secretMap = [
            'smtp_password'           => 'SMTP 密码',
            'sms_access_secret'       => '短信 SecretKey',
            'pay_wechat_private_key'   => '微信支付私钥',
            'pay_wechat_apiv3_key'     => '微信 APIv3 密钥',
            'pay_wechat_key'           => '微信支付密钥',
            'pay_alipay_private_key'   => '支付宝私钥',
            'pay_aggregate_key'        => '聚合支付密钥',
        ];
        $secretBoxOk = class_exists('\qbcms\Core\SecretBox');
        $keyFile = defined('ROOT_PATH') ? ROOT_PATH . '/data/secret.key' : $root . '/data/secret.key';
        $hasKeyFile = is_file($keyFile);
        $hasEnvKey = trim((string)getenv('QBCMS_MASTER_KEY')) !== '';
        $encFields = [];
        $badFields = [];
        foreach ($secretMap as $key => $label) {
            $val = trim((string)site_config($key, ''));
            if ($val === '' || strpos($val, 'qenc1:') !== 0) {
                continue;
            }
            $encFields[] = $label;
            $plain = '';
            if ($secretBoxOk) {
                try {
                    $plain = (string)\qbcms\Core\SecretBox::decrypt($val);
                } catch (\Throwable $e) {
                    $plain = '';
                }
            }
            if ($plain === '') {
                $badFields[] = $label;
            }
        }
        if (empty($encFields)) {
            $push('功能依赖', '敏感配置解密', 'ok', '当前无加密配置', 'SMTP 密码、短信与支付密钥保存后会自动加密入库；现在是明文或未配置，保存一次即完成升级。');
        } elseif (!$secretBoxOk || !extension_loaded('openssl')) {
            $push('功能依赖', '敏感配置解密', 'fail', implode('、', $encFields) . ' 已加密，但 openssl 未启用', '这些值用 AES-256-GCM 加密，缺 openssl 就解不出来：邮件发不出、支付签名报错；启用 extension=openssl 后重启 PHP。');
        } elseif (!empty($badFields)) {
            $push(
                '功能依赖',
                '敏感配置解密',
                'fail',
                '已加密 ' . count($encFields) . ' 项，解密失败：' . implode('、', $badFields),
                '密钥文件 ' . ($hasKeyFile ? '存在' : '缺失') . ($hasEnvKey ? '，环境变量密钥已设置' : '') . '。解密失败通常是 data/secret.key 丢失或与加密时不是同一枚密钥，相关功能会静默失效（邮件发不出、支付签名失败）；恢复原密钥文件，或到对应设置页重新填这些密钥。'
            );
        } else {
            $push(
                '功能依赖',
                '敏感配置解密',
                'ok',
                '已加密 ' . count($encFields) . ' 项，均可正常解密（密钥文件 ' . ($hasKeyFile ? '存在' : '由环境变量提供') . '）'
            );
        }

        // ---------------- 路由与站点 ----------------
        $base = function_exists('base_url') ? (string)base_url() : '';
        $push('路由与站点', '站点地址', 'ok', $base !== '' ? $base : '未识别', '该地址用于生成静态页内链、邮件与短信里的链接，需与实际对外访问地址一致。');

        $rewrite = function_exists('url_rewrite_enabled') ? (bool)url_rewrite_enabled() : true;
        $push('路由与站点', '伪静态开关', $rewrite ? 'ok' : 'warn', $rewrite ? '已开启' : '已关闭（完全动态模式）', $rewrite ? '' : '关闭后地址退回 ?c=x&a=y 形式，语义化 URL 与静态化同步失效。');

        $rules = [];
        if (is_file($root . '/.htaccess')) {
            $rules[] = '.htaccess';
        }
        if (is_file($root . '/web.config')) {
            $rules[] = 'web.config';
        }
        $push('路由与站点', '入口规则文件', empty($rules) ? 'fail' : 'ok', empty($rules) ? '未找到' : implode('、', $rules), empty($rules) ? '缺少入口规则文件：IIS 与 Nginx 环境会无法路由，Apache 仅剩 FallbackResource 兜底。' : '');

        $staticOn = site_config('html_static_enable', '0') === '1';
        $staticDir = $root . '/static/html';
        $staticCount = $this->countFiles($staticDir, '.html');
        if ($staticOn && $staticCount === 0) {
            $push('路由与站点', '静态化一致性', 'warn', '已开启，但 static/html 下没有产物', '设置里已开启静态化却没有产物，建议到「静态 HTML」重新生成一次。');
        } elseif ($staticOn) {
            $push('路由与站点', '静态化一致性', 'ok', '已开启，产物 ' . $staticCount . ' 个');
        } elseif ($staticCount > 0) {
            $push('路由与站点', '静态化一致性', 'warn', '已关闭，但仍有 ' . $staticCount . ' 个旧产物', '旧产物不影响访问，只占空间，可到「静态 HTML」清理。');
        } else {
            $push('路由与站点', '静态化一致性', 'ok', '未开启，无残留产物');
        }

        $adminDir = defined('ADMIN_DIR') ? (string)ADMIN_DIR : 'admin';
        $push('路由与站点', '后台目录名', $adminDir === 'admin' ? 'warn' : 'ok', $adminDir, $adminDir === 'admin' ? '默认目录名最容易被扫描器命中，改成不易猜的名字（如 manage_xxxx）更稳。' : '');

        $allowedHidden = ['.htaccess', '.user.ini', '.well-known', '.gitignore', '.env'];
        $hiddenDirs = [];
        foreach ((array)@scandir($root) as $item) {
            $item = (string)$item;
            if ($item === '' || $item === '.' || $item === '..' || $item[0] !== '.') {
                continue;
            }
            if (in_array($item, $allowedHidden, true)) {
                continue;
            }
            if (is_dir($root . '/' . $item)) {
                $hiddenDirs[] = $item;
            }
        }
        if (!empty($hiddenDirs)) {
            $push('路由与站点', '根目录隐藏目录', 'warn', implode('、', $hiddenDirs), '多为开发工具或临时缓存残留（IDE 缓存、生成缓存等），建议移出网站根目录或删除，避免被扫描器枚举。');
        } else {
            $push('路由与站点', '根目录隐藏目录', 'ok', '无多余隐藏目录');
        }

        // ---------------- 存储与数据 ----------------
        $dbLabel = $dbDriver === 'sqlite' ? 'SQLite' : ($dbDriver === 'mysql' ? 'MySQL/MariaDB' : ($dbDriver === '' ? '未知' : $dbDriver));
        $dbVer = '';
        $tableCount = 0;
        try {
            if ($dbDriver === 'sqlite') {
                $dbVer = (string)$this->db->fetchColumn('SELECT sqlite_version()');
                $tableCount = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM sqlite_master WHERE type='table'");
            } else {
                $dbVer = (string)$this->db->fetchColumn('SELECT VERSION()');
                $tableCount = (int)$this->db->fetchColumn('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()');
            }
        } catch (\Throwable $e) {
            $dbVer = '';
        }
        if ($dbVer === '') {
            $push('存储与数据', '数据库', 'fail', $dbLabel . ' 读取异常', '无法读到数据库版本，请检查 config.php 与数据库服务状态。');
        } else {
            $push('存储与数据', '数据库', 'ok', $dbLabel . ' ' . $dbVer . '，共 ' . $tableCount . ' 张表');
        }

        $dirs = ['data' => true, 'data/backup' => false, 'cache' => true, 'uploads' => true, 'static' => false, 'template' => false];
        $badDirs = [];
        $missDirs = [];
        $okDirs = [];
        foreach ($dirs as $rel => $required) {
            $abs = $root . '/' . $rel;
            if (!is_dir($abs)) {
                if ($required) {
                    $missDirs[] = $rel;
                }
                continue;
            }
            if (!is_writable($abs)) {
                $badDirs[] = $rel;
            } else {
                $okDirs[] = $rel;
            }
        }
        if (!empty($badDirs) || !empty($missDirs)) {
            $parts = [];
            if (!empty($missDirs)) {
                $parts[] = '缺失：' . implode('、', $missDirs);
            }
            if (!empty($badDirs)) {
                $parts[] = '不可写：' . implode('、', $badDirs);
            }
            $push('存储与数据', '关键目录可写性', empty($missDirs) ? 'warn' : 'fail', implode('；', $parts), '不可写会导致上传、备份、静态页生成失败，请给 Web 运行用户授予写权限。');
        } else {
            $push('存储与数据', '关键目录可写性', 'ok', '均可写：' . implode('、', $okDirs));
        }

        $bkDir = $root . '/data/backup';
        $latest = 0;
        $latestName = '';
        if (is_dir($bkDir)) {
            foreach ((array)glob($bkDir . '/*') as $f) {
                if (!is_file($f)) {
                    continue;
                }
                $m = (int)filemtime($f);
                if ($m > $latest) {
                    $latest = $m;
                    $latestName = basename($f);
                }
            }
        }
        if ($latest === 0) {
            $push('存储与数据', '数据库备份', 'warn', '没有备份文件', '建议每周至少备份一次，并在「数据库备份」确认备份可下载。');
        } else {
            $days = (int)floor((time() - $latest) / 86400);
            $push(
                '存储与数据',
                '数据库备份',
                $days > 30 ? 'warn' : 'ok',
                $latestName . '（' . ($days <= 0 ? '今天' : $days . ' 天前') . '）',
                $days > 30 ? '备份已超过 30 天，建议再做一次完整备份。' : ''
            );
        }

        // ---------------- 配置可用性 ----------------
        $smtpHost = trim((string)site_config('smtp_host', ''));
        $smtpPass = trim((string)site_config('smtp_password', ''));
        if ($smtpHost !== '' && $smtpPass !== '') {
            $push('配置可用性', '邮件通知（SMTP）', 'ok', '已配置 ' . $smtpHost);
        } elseif ($smtpHost !== '' || $smtpPass !== '') {
            $push('配置可用性', '邮件通知（SMTP）', 'warn', '配置不完整', '主机或密码缺一项，发送会失败；到「通知渠道」补齐并发送测试邮件。');
        } else {
            $push('配置可用性', '邮件通知（SMTP）', 'warn', '未配置', '仅在需要邮件通知时配置；未配置时注册验证、找回密码等邮件会跳过。');
        }

        $smsEnabled = (string)site_config('sms_enabled', '0') === '1';
        $smsKey = trim((string)site_config('sms_access_key', ''));
        if ($smsEnabled) {
            $push('配置可用性', '短信通知', $smsKey !== '' ? 'ok' : 'warn', '已启用' . ($smsKey !== '' ? '（' . site_config('sms_provider', '') . '）' : ''), $smsKey === '' ? '已启用但未填 AccessKey，发送会失败。' : '');
        } elseif ($smsKey !== '') {
            $push('配置可用性', '短信通知', 'warn', '已配置密钥但未启用', '需要短信验证码或通知时到「通知渠道」开启短信。');
        } else {
            $push('配置可用性', '短信通知', 'warn', '未配置', '仅在需要短信验证码时配置；未配置时相关流程会跳过短信步骤。');
        }

        $wxPayOn = (string)site_config('pay_wechat_enabled', '0') === '1';
        $wxAppid = trim((string)site_config('pay_wechat_appid', ''));
        $push(
            '配置可用性',
            '微信支付',
            !$wxPayOn ? 'ok' : ($wxAppid !== '' ? 'ok' : 'fail'),
            !$wxPayOn ? '未启用' : ($wxAppid !== '' ? '已启用 ' . $wxAppid : '已启用但 AppID 为空'),
            !$wxPayOn ? '未启用（仅在使用微信支付时需要配置）。' : ($wxAppid !== '' ? '' : '已启用却没填 AppID/商户号，下单会直接失败。')
        );

        $publicApi = site_config('api_public_read_enabled', '0') === '1';
        $push('配置可用性', 'API 公开读', $publicApi ? 'ok' : 'warn', $publicApi ? '已开启' : '已关闭', $publicApi ? '' : '关闭时 /api/v1/public/* 一律返回 503，小程序与外部调用会失败；需要对外提供内容接口时到「会员与开放接口」开启。');

        $captcha = site_config('captcha_admin_login', '0') === '1';
        $push('配置可用性', '后台登录验证码', $captcha ? 'ok' : 'warn', $captcha ? '已开启' : '未开启', $captcha ? '' : '开启后可挡住大部分自动化撞库尝试，建议开启。');

        $ipMode = (string)site_config('ip_access_mode', '0');
        $ipText = $ipMode === '1' ? '白名单模式（仅列表内 IP 可访问后台）' : ($ipMode === '2' ? '黑名单模式' : '未启用');
        $push('配置可用性', '后台 IP 访问控制', $ipMode === '0' ? 'warn' : 'ok', $ipText, $ipMode === '0' ? '固定出口 IP 可用白名单，办公网可用黑名单兜底；启用白名单前务必先把自己 IP 写进去。' : '');

        $exts = function_exists('upload_allowed_exts') ? array_map('strtolower', (array)upload_allowed_exts()) : [];
        $dangerExts = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'cgi', 'pl', 'asp', 'aspx', 'jsp', 'sh', 'exe', 'bat'];
        $hitExts = array_values(array_intersect($exts, $dangerExts));
        if (empty($exts)) {
            $push('配置可用性', '上传扩展白名单', 'warn', '未取到允许扩展列表', '请到「上传与媒体」确认上传策略是否被清空。');
        } elseif (!empty($hitExts)) {
            $push('配置可用性', '上传扩展白名单', 'fail', '含脚本类扩展：' . implode('、', $hitExts), '上传目录一旦可写可执行，这些扩展等同远程执行入口，请立即从白名单移除。');
        } else {
            $push('配置可用性', '上传扩展白名单', 'ok', count($exts) . ' 个扩展，无脚本类扩展');
        }

        return $checks;
    }

    // ================================================================
    // 小工具
    // ================================================================

    private function iniBytes($val)
    {
        $val = trim((string)$val);
        if ($val === '') {
            return 0;
        }
        if ($val === '-1') {
            return -1;
        }
        $num = (float)$val;
        switch (strtolower(substr($val, -1))) {
            case 'g':
                $num *= 1073741824;
                break;
            case 'm':
                $num *= 1048576;
                break;
            case 'k':
                $num *= 1024;
                break;
        }
        return (int)$num;
    }

    private function sizeText($bytes)
    {
        $bytes = (float)$bytes;
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return (int)$bytes . ' B';
    }

    private function countFiles($dir, $suffix = '', $limit = 5000)
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $n = 0;
        $suffixLen = $suffix === '' ? 0 : strlen($suffix);
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                if ($suffixLen > 0 && strtolower(substr($f->getFilename(), -$suffixLen)) !== $suffix) {
                    continue;
                }
                $n++;
                if ($n >= $limit) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            return $n;
        }
        return $n;
    }
}
