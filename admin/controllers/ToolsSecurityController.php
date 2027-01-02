<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 安全扫描（只读）
 * 覆盖：可执行文件混入、源码后门特征、敏感文件暴露、目录列表、后台加固项
 */
class ToolsSecurityController extends Controller
{
    private $root;
    private $maxFiles = 8000;
    private $maxBytes = 524288;

    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->root = dirname(__DIR__, 2);
    }

    /**
     * 扫描首页
     */
    public function index()
    {
        if (!$this->hasPermission('tools_security')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $t0 = microtime(true);
        $scan = $this->runScan();
        $scan['tookMs'] = (int)round((microtime(true) - $t0) * 1000);
        $scan['scannedAt'] = date('Y-m-d H:i:s');
        $scan['root'] = $this->root;

        $this->adminDisplay('tools_security_index', [
            'admin' => $this->getAdmin(),
            'scan'  => $scan,
        ]);
    }

    // ================================================================
    // 扫描实现
    // ================================================================

    private function runScan()
    {
        $risks = [];
        $stat = ['files' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
        $add = function ($level, $title, $target, $detail, $advice = '') use (&$risks) {
            $risks[] = [
                'level'   => $level,
                'title'   => $title,
                'target'  => $target,
                'detail'  => $detail,
                'advice'  => $advice,
            ];
        };

        // ---------- 1. 安装程序 ----------
        $installHits = [];
        foreach (['install', 'install.php', 'setup', 'setup.php'] as $name) {
            $abs = $this->root . '/' . $name;
            if (is_dir($abs) || is_file($abs)) {
                $installHits[] = $name;
            }
        }
        if (!empty($installHits)) {
            $locked = is_file($this->root . '/install/.installed')
                || is_file($this->root . '/install/install.lock')
                || is_file($this->root . '/data/install.lock');
            if ($locked) {
                $add('low', '安装程序目录未删除', implode('、', $installHits), '已存在安装完成标记（.installed），安装入口通常会拒绝再次执行。', '确认站点可正常使用后，建议直接删除该目录，彻底消除被重装或覆盖配置的可能。');
            } else {
                $add('high', '安装程序未标记完成，可被重新执行', implode('、', $installHits), '未检测到 .installed / install.lock，安装入口可能可再次运行并覆盖配置或写入库表。', '立即禁止访问该目录（服务器规则）并在确认安装完成后删除。');
            }
        }

        // ---------- 2. 可执行文件混入可写目录 ----------
        // uploads / static 出现脚本＝高危；data 下的脚本多为备份副本，按提示处理
        $dangerExts = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'inc', 'cgi', 'pl', 'asp', 'aspx', 'jsp', 'sh', 'exe', 'bat', 'cmd'];
        $writableDirs = ['uploads' => 'high', 'static' => 'high', 'data' => 'low'];
        foreach ($writableDirs as $dirName => $level) {
            $dirAbs = $this->root . '/' . $dirName;
            if (!is_dir($dirAbs)) {
                continue;
            }
            $found = [];
            foreach ($this->walk($dirAbs) as $file) {
                $stat['files']++;
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (in_array($ext, $dangerExts, true)) {
                    $found[] = $this->rel($file);
                }
                if (count($found) >= 50) {
                    break;
                }
            }
            if (!empty($found)) {
                if ($level === 'high') {
                    $add('high', '可写目录中发现脚本文件', $dirName . '/', '共 ' . count($found) . ' 个：' . implode('、', array_slice($found, 0, 10)) . (count($found) > 10 ? ' 等' : ''), '上传/静态目录不应出现可执行脚本，逐个确认来源并删除，同时检查上传白名单。');
                } else {
                    $add('low', '数据目录含 PHP 源码副本', $dirName . '/', '共 ' . count($found) . ' 个（示例：' . implode('、', array_slice($found, 0, 6)) . '）。多为备份/回滚用的旧文件副本，本身不是风险。', '确认 data/ 不能被 Web 直接访问（见「数据目录访问限制」一项）；备份用完可清理。');
                }
            }
        }

        // ---------- 3. 媒体文件里的 PHP 代码（图片马） ----------
        $uploadsDir = $this->root . '/uploads';
        $mediaExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'svg', 'mp4', 'webm', 'mp3', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'rar'];
        if (is_dir($uploadsDir)) {
            $suspicious = [];
            $checked = 0;
            foreach ($this->walk($uploadsDir) as $file) {
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (!in_array($ext, $mediaExts, true)) {
                    continue;
                }
                if ($checked >= 3000) {
                    break;
                }
                $checked++;
                $head = @file_get_contents($file, false, null, 0, 4096);
                if ($head === false) {
                    continue;
                }
                if (stripos($head, '<?php') !== false || stripos($head, '<?=') !== false) {
                    $suspicious[] = $this->rel($file);
                }
                if (count($suspicious) >= 30) {
                    break;
                }
            }
            if (!empty($suspicious)) {
                $add('high', '媒体文件中检出 PHP 代码', 'uploads/', '共 ' . count($suspicious) . ' 个：' . implode('、', array_slice($suspicious, 0, 10)), '典型的图片马特征，需立即删除并在服务器层禁止上传目录解析 PHP。');
            }
        }

        // ---------- 4. 源码可疑函数特征 ----------
        $srcDirs = ['app', 'admin', 'controller', 'model', 'plugin'];
        $rules = [
            ['eval() 执行变量内容', '#\beval\s*\(\s*\$#i', 'high', 'eval 直接执行变量，几乎只出现在后门或动态代码里。'],
            ['assert() 执行变量内容', '#\bassert\s*\(\s*\$#i', 'high', 'assert 在旧版本可执行字符串代码，属高危写法。'],
            ['extract() 取自请求参数', '#\bextract\s*\(\s*\$_(?:GET|POST|REQUEST|COOKIE)#i', 'high', '请求参数直接 extract 会造成变量覆盖。'],
            ['unserialize() 反序列化请求参数', '#\bunserialize\s*\(\s*\$_(?:GET|POST|REQUEST|COOKIE)#i', 'high', '反序列化外部输入可触发对象注入。'],
            ['变量函数调用取请求参数', '#\$\w+\s*\(\s*\$_(?:GET|POST|REQUEST)#i', 'high', '变量函数直接接受外部输入，等同任意函数调用。'],
            ['执行系统命令', '#\b(?:shell_exec|passthru|proc_open|popen|pcntl_exec|system)\s*\(#i', 'medium', '确认是否必要；命令拼接用户输入即为命令注入。'],
            ['create_function()', '#\bcreate_function\s*\(#i', 'low', 'PHP 8 已移除该函数，且等价 eval。'],
            ['宽松权限 chmod 777', '#\bchmod\s*\(\s*[^,]{1,120},\s*0?777#i', 'low', '目录 777 会给同机其他账号写入机会。'],
        ];
        $comboHits = [];
        $srcCount = 0;
        foreach ($srcDirs as $dirName) {
            $dirAbs = $this->root . '/' . $dirName;
            if (!is_dir($dirAbs)) {
                continue;
            }
            foreach ($this->walk($dirAbs) as $file) {
                if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
                    continue;
                }
                // 跳过扫描器自身：规则表里写着 base64_decode / eval( 等字面量，否则必然自报后门
                if (str_replace('\\', '/', $file) === str_replace('\\', '/', __FILE__)) {
                    continue;
                }
                if ($srcCount >= $this->maxFiles) {
                    break 2;
                }
                $size = (int)@filesize($file);
                if ($size <= 0 || $size > $this->maxBytes) {
                    continue;
                }
                $code = @file_get_contents($file);
                if ($code === false || $code === '') {
                    continue;
                }
                $srcCount++;
                $stat['files']++;

                foreach ($rules as $rule) {
                    if (!preg_match($rule[1], $code, $m, PREG_OFFSET_CAPTURE)) {
                        continue;
                    }
                    $offset = (int)$m[0][1];
                    $line = substr_count(substr($code, 0, $offset), "\n") + 1;
                    $add($rule[2], $rule[0], $this->rel($file) . ($line > 0 ? ':' . $line : ''), $rule[3], $rule[2] === 'high' ? '高危特征，请人工确认该文件是否属于原始发行包。' : '');
                }

                if (stripos($code, 'base64_decode') !== false) {
                    $combo = [];
                    foreach (['gzinflate', 'gzuncompress', 'gzdecode', 'str_rot13', 'eval('] as $kw) {
                        if (stripos($code, $kw) !== false) {
                            $combo[] = $kw;
                        }
                    }
                    if (!empty($combo)) {
                        $comboHits[] = $this->rel($file) . '（' . implode(' + ', $combo) . '）';
                    }
                }
            }
        }
        if (!empty($comboHits)) {
            $add('high', 'base64 解码 + 解压/执行组合', '源码', '共 ' . count($comboHits) . ' 处：' . implode('；', array_slice($comboHits, 0, 8)), '这是最常见的 PHP 后门混淆特征，请逐个比对发行包原文。');
        }

        // ---------- 5. 入口防护规则（.htaccess / web.config） ----------
        $ht = is_file($this->root . '/.htaccess') ? (string)@file_get_contents($this->root . '/.htaccess') : '';
        $wc = is_file($this->root . '/web.config') ? (string)@file_get_contents($this->root . '/web.config') : '';
        $ruleText = strtolower($ht . "\n" . $wc);
        $hasRuleFile = ($ht !== '' || $wc !== '');

        if (!$hasRuleFile) {
            $add('medium', '缺少入口安全规则文件', '/.htaccess、/web.config', '未找到规则文件，敏感文件能否被下载完全取决于服务器配置。', '按发行包恢复 .htaccess 与 web.config，或在服务器上手工禁止 config.php、data/ 的访问。');
        } else {
            if (strpos($ruleText, 'config.php') === false) {
                $add('medium', '配置文件未见访问限制', 'config.php', '规则中未发现对 config.php 的拒绝访问配置。', 'config.php 含数据库密码，必须禁止直接访问。');
            }
            if (strpos($ruleText, 'data/') === false && strpos($ruleText, 'data\\') === false) {
                // 根规则里没有，再看 data/ 自己的规则文件（发行包默认在 data/ 内放了独立拦截）
                $dataGuard = '';
                foreach (['data/.htaccess', 'data/web.config'] as $rel) {
                    $abs = $this->root . '/' . $rel;
                    if (is_file($abs)) {
                        $dataGuard = strtolower((string)@file_get_contents($abs));
                        break;
                    }
                }
                if ($dataGuard === '') {
                    $add('medium', '数据目录未见访问限制', 'data/', '规则中未发现对 data/ 目录的拒绝访问配置（备份、缓存、SQLite 库文件都在这里），且 data/ 下也没有独立规则文件。', '禁止 data/ 的直接访问，避免备份文件与库文件被下载。');
                } elseif (strpos($dataGuard, 'deny') === false && strpos($dataGuard, 'requestfiltering') === false && strpos($dataGuard, 'handler') === false && strpos($dataGuard, 'forbidden') === false) {
                    $add('medium', '数据目录规则可疑', 'data/', 'data/ 下虽有规则文件，但未见拒绝访问或禁止处理的语句。', '确认该规则确实阻止 data/ 被直接访问。');
                }
            }
            $hasIndexes = stripos($ht, 'Options -Indexes') !== false || stripos($wc, 'directoryBrowse') !== false;
            if (!$hasIndexes) {
                $add('medium', '目录列表未见关闭', '/', '规则里没有关闭目录索引的配置，上传目录可能被直接列清单。', 'Apache 加 Options -Indexes；IIS 关闭目录浏览。');
            }
        }

        $uploadsGuard = '';
        foreach (['uploads/.htaccess', 'uploads/web.config'] as $rel) {
            $abs = $this->root . '/' . $rel;
            if (is_file($abs)) {
                $uploadsGuard = (string)@file_get_contents($abs);
                break;
            }
        }
        if ($uploadsGuard === '') {
            $add('medium', '上传目录缺少解析拦截', 'uploads/', 'uploads/ 下没有独立的 .htaccess 或 web.config。', '在上传目录放一份禁止执行 PHP 的规则，作为上传白名单之外的第二道闸。');
        } else {
            $lowGuard = strtolower($uploadsGuard);
            if (strpos($lowGuard, 'php') === false && strpos($lowGuard, 'handler') === false && strpos($lowGuard, 'deny') === false && strpos($lowGuard, 'requestfiltering') === false) {
                $add('medium', '上传目录拦截规则可疑', 'uploads/', '上传目录虽有规则文件，但未见针对脚本的拦截语句。', '确认该文件确实禁止 uploads 下的脚本执行。');
            }
        }

        // ---------- 6. 后台加固项 ----------
        $adminDir = defined('ADMIN_DIR') ? (string)ADMIN_DIR : 'admin';
        if ($adminDir === 'admin') {
            $add('low', '后台使用默认目录名', '/admin/', '默认目录名最容易被扫描器枚举。', '可改成不易猜的目录名（需同步修改配置），改前先备份。');
        }

        $captcha = site_config('captcha_admin_login', '0') === '1';
        if (!$captcha) {
            $add('medium', '后台登录未启用验证码', '设置 → 安全与运维', '无验证码时后台登录可被自动化撞库。', '开启「后台管理员登录验证码」。');
        }

        $timeout = (int)site_config('admin_session_timeout', '30');
        if ($timeout === 0 || $timeout > 120) {
            $add('low', '后台会话超时设置偏松', '设置 → 安全与运维', '当前为 ' . ($timeout === 0 ? '永不超时' : $timeout . ' 分钟') . '。', '建议 10~60 分钟，公共电脑风险更低。');
        }

        $ipMode = (string)site_config('ip_access_mode', '0');
        if ($ipMode === '0') {
            $add('low', '未启用后台 IP 访问控制', '设置 → 安全与运维', '任何 IP 都可访问后台登录页。', '固定出口 IP 时用白名单最有效；办公网可用黑名单兜底。');
        }

        $publicApi = site_config('api_public_read_enabled', '0') === '1';
        if ($publicApi) {
            $add('low', 'API 公开读处于开启状态', '/api/v1/public/*', '公开读按 IP 限流，无需签名即可读取已发布内容。', '确认这是有意的对外接口；不需要时关闭以缩小暴露面。');
        }

        // ---------- 汇总 ----------
        foreach ($risks as $r) {
            if (isset($stat[$r['level']])) {
                $stat[$r['level']]++;
            }
        }
        $stat['srcFiles'] = $srcCount;

        return ['risks' => $risks, 'stat' => $stat];
    }

    // ================================================================
    // 文件遍历
    // ================================================================

    private function walk($dir, $limit = 20000)
    {
        $out = [];
        if (!is_dir($dir)) {
            return $out;
        }
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $name = $f->getFilename();
                if ($name !== '' && $name[0] === '.') {
                    continue;
                }
                $out[] = $f->getPathname();
                if (count($out) >= $limit) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            return $out;
        }
        return $out;
    }

    private function rel($abs)
    {
        $abs = str_replace('\\', '/', (string)$abs);
        $root = str_replace('\\', '/', $this->root);
        if (strpos($abs, $root) === 0) {
            return ltrim(substr($abs, strlen($root)), '/');
        }
        return $abs;
    }
}
