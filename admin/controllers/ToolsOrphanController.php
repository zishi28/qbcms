<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 孤儿文件清理
 * 一次遍历全库文本列收集 uploads 路径 → 与磁盘文件求差集 → 预览后勾选删除（删前先打包备份）
 */
class ToolsOrphanController extends Controller
{
    private $root;
    private $maxRows = 20000;
    private $maxOrphans = 3000;

    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->root = dirname(__DIR__, 2);
    }

    /**
     * 扫描与预览
     */
    public function index()
    {
        if (!$this->hasPermission('tools_orphan')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $fresh = (int)input('fresh', 0, 'get') === 1;
        $cache = $_SESSION['orphan_scan'] ?? null;
        $usedCache = false;
        if (!$fresh && is_array($cache) && isset($cache['at']) && (time() - (int)$cache['at']) < 600) {
            $scan = $cache;
            $usedCache = true;
        } else {
            $t0 = microtime(true);
            $scan = $this->scan();
            $scan['tookMs'] = (int)round((microtime(true) - $t0) * 1000);
            $_SESSION['orphan_scan'] = $scan;
        }

        $minAge = (int)input('min_age', 0, 'get');
        $rows = [];
        $bytes = 0;
        foreach ((array)$scan['orphans'] as $rel => $meta) {
            $age = (int)floor((time() - (int)$meta['mtime']) / 86400);
            if ($minAge > 0 && $age < $minAge) {
                continue;
            }
            $rows[] = [
                'rel'   => $rel,
                'size'  => (int)$meta['size'],
                'mtime' => (int)$meta['mtime'],
                'age'   => $age,
            ];
            $bytes += (int)$meta['size'];
        }
        usort($rows, function ($a, $b) {
            return $b['mtime'] <=> $a['mtime'];
        });

        $this->adminDisplay('tools_orphan_index', [
            'admin'     => $this->getAdmin(),
            'scan'      => $scan,
            'rows'      => $rows,
            'rowBytes'  => $bytes,
            'minAge'    => $minAge,
            'usedCache' => $usedCache,
            'deleted'   => (int)input('deleted', 0, 'get'),
            'skipped'   => (int)input('skipped', 0, 'get'),
            'backup'    => (string)input('backup', '', 'get'),
            'root'      => $this->root,
            'siteBase'  => rtrim((string)base_url(), '/'),
        ]);
    }

    /**
     * 删除勾选的孤儿文件（先备份到 data/backup/orphan/）
     */
    public function delete()
    {
        if (!$this->hasPermission('tools_orphan')) {
            $this->json(['success' => false, 'message' => '无权限'], 403);
            return;
        }

        $files = isset($_POST['files']) ? (array)$_POST['files'] : [];
        if (empty($files)) {
            $this->redirect(admin_url('ToolsOrphan', 'index', ['deleted' => 0, 'skipped' => 0]));
            return;
        }

        $cache = $_SESSION['orphan_scan'] ?? null;
        if (!is_array($cache) || empty($cache['orphans'])) {
            $this->redirect(admin_url('ToolsOrphan', 'index', ['fresh' => 1]));
            return;
        }
        $known = (array)$cache['orphans'];

        $uploadsReal = realpath($this->root . '/uploads');
        if ($uploadsReal === false) {
            $this->redirect(admin_url('ToolsOrphan', 'index'));
            return;
        }
        $uploadsReal = str_replace('\\', '/', $uploadsReal);
        $stamp = date('Ymd-His');
        $backupDir = $this->root . '/data/backup/orphan/' . $stamp;

        $deleted = 0;
        $skipped = 0;
        foreach ($files as $rel) {
            $rel = str_replace('\\', '/', (string)$rel);
            if (strpos($rel, 'uploads/') !== 0 || !isset($known[$rel])) {
                $skipped++;
                continue;
            }
            $abs = realpath($this->root . '/' . $rel);
            if ($abs === false || !is_file($abs)) {
                $skipped++;
                continue;
            }
            $absNorm = str_replace('\\', '/', $abs);
            if (strpos($absNorm, $uploadsReal . '/') !== 0) {
                $skipped++;
                continue;
            }

            $target = $backupDir . '/' . substr($rel, strlen('uploads/'));
            $dir = dirname($target);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                $skipped++;
                continue;
            }
            if (!@copy($abs, $target)) {
                $skipped++;
                continue;
            }
            if (!@unlink($abs)) {
                $skipped++;
                continue;
            }
            $deleted++;
        }

        unset($_SESSION['orphan_scan']);

        try {
            Log::record('tools_orphan', 'delete', 0, '孤儿文件清理', ['deleted' => $deleted, 'skipped' => $skipped, 'backup' => $deleted > 0 ? $backupDir : ''], 'ok');
        } catch (\Throwable $e) {
            // 审计失败不影响删除结果
        }

        $params = ['fresh' => 1, 'deleted' => $deleted, 'skipped' => $skipped];
        if ($deleted > 0) {
            $params['backup'] = $backupDir;
        }
        $this->redirect(admin_url('ToolsOrphan', 'index', $params));
    }

    // ================================================================
    // 扫描实现
    // ================================================================

    private function scan()
    {
        $files = [];
        $uploadsDir = $this->root . '/uploads';
        $protect = ['index.php', 'index.html', 'web.config', '.htaccess', '.gitkeep'];
        if (is_dir($uploadsDir)) {
            foreach ($this->walk($uploadsDir) as $abs) {
                $name = basename($abs);
                if (in_array($name, $protect, true) || ($name !== '' && $name[0] === '.')) {
                    continue;
                }
                $rel = 'uploads/' . $this->relative($abs, $uploadsDir);
                $files[$rel] = [
                    'size'  => (int)@filesize($abs),
                    'mtime' => (int)@filemtime($abs),
                ];
            }
        }

        $referenced = $this->collectReferences();

        $orphans = [];
        foreach ($files as $rel => $meta) {
            if (isset($referenced['paths'][$rel])) {
                continue;
            }
            if (isset($referenced['names'][strtolower(basename($rel))])) {
                continue;
            }
            if (count($orphans) >= $this->maxOrphans) {
                break;
            }
            $orphans[$rel] = $meta;
        }

        $missing = [];
        foreach ((array)$referenced['uploadsPaths'] as $rel) {
            if (!isset($files[$rel]) && count($missing) < 200) {
                $missing[] = $rel;
            }
        }

        $filesBytes = 0;
        foreach ($files as $meta) {
            $filesBytes += (int)$meta['size'];
        }

        return [
            'at'           => time(),
            'fileCount'    => count($files),
            'fileBytes'    => $filesBytes,
            'orphans'      => $orphans,
            'orphanCount'  => count($orphans),
            'missing'      => $missing,
            'refPaths'     => count((array)$referenced['paths']),
            'tables'       => (int)$referenced['tables'],
            'rows'         => (int)$referenced['rows'],
            'truncated'    => (int)$referenced['truncated'],
            'capped'       => count($orphans) >= $this->maxOrphans,
        ];
    }

    /**
     * 遍历全库文本列，抽取形如 xxx.jpg / uploads/xxx.pdf 的路径引用
     */
    private function collectReferences()
    {
        $paths = [];
        $names = [];
        $uploadsPaths = [];
        $tables = 0;
        $rowsCount = 0;
        $truncated = 0;

        $exts = 'jpg|jpeg|png|gif|webp|avif|bmp|svg|ico|mp4|webm|mov|m4v|mp3|wav|m4a|ogg|flac|pdf|doc|docx|xls|xlsx|ppt|pptx|zip|rar|7z|txt|csv|psd|ai|ttf|otf|woff|woff2';
        $pattern = '#(?:[A-Za-z0-9_\-./%]|[\x{4e00}-\x{9fa5}])+\.(?:' . $exts . ')#iu';

        try {
            $pdo = $this->db->getPdo();
            $driver = (string)$pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $prefix = method_exists($this->db, 'getPrefix') ? (string)$this->db->getPrefix() : '';
            $tableNames = [];
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            } else {
                $stmt = $pdo->query('SHOW TABLES');
            }
            if ($stmt) {
                while ($row = $stmt->fetch(\PDO::FETCH_NUM)) {
                    $name = (string)($row[0] ?? '');
                    if ($name === '' || preg_match('/[^A-Za-z0-9_]/', $name)) {
                        continue;
                    }
                    $tableNames[] = $name;
                }
            }

            foreach ($tableNames as $table) {
                $cols = [];
                if ($driver === 'sqlite') {
                    $st = $pdo->query('PRAGMA table_info("' . $table . '")');
                    if ($st) {
                        while ($c = $st->fetch(\PDO::FETCH_ASSOC)) {
                            $type = strtolower((string)($c['type'] ?? ''));
                            if ($this->isTextType($type)) {
                                $cols[] = (string)$c['name'];
                            }
                        }
                    }
                } else {
                    $st = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
                    if ($st) {
                        while ($c = $st->fetch(\PDO::FETCH_ASSOC)) {
                            $type = strtolower((string)($c['Type'] ?? ''));
                            if ($this->isTextType($type)) {
                                $cols[] = (string)$c['Field'];
                            }
                        }
                    }
                }
                if (empty($cols)) {
                    continue;
                }
                $tables++;
                $select = [];
                foreach ($cols as $c) {
                    $select[] = $driver === 'sqlite' ? '"' . $c . '"' : '`' . $c . '`';
                }
                $sql = 'SELECT ' . implode(', ', $select) . ' FROM '
                    . ($driver === 'sqlite' ? '"' . $table . '"' : '`' . $table . '`')
                    . ' LIMIT ' . $this->maxRows;
                $st = $pdo->query($sql);
                if (!$st) {
                    continue;
                }
                $seen = 0;
                while ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
                    $seen++;
                    $rowsCount++;
                    foreach ($row as $val) {
                        if (!is_string($val) || $val === '' || strlen($val) < 5) {
                            continue;
                        }
                        if (stripos($val, '.') === false) {
                            continue;
                        }
                        if (!@preg_match_all($pattern, $val, $m)) {
                            continue;
                        }
                        foreach ($m[0] as $token) {
                            $token = trim((string)$token);
                            if ($token === '') {
                                continue;
                            }
                            $token = ltrim(str_replace('\\', '/', $token), '/');
                            if (stripos($token, 'http://') === 0 || stripos($token, 'https://') === 0) {
                                continue;
                            }
                            $name = strtolower(basename($token));
                            if ($name !== '') {
                                $names[$name] = true;
                            }
                            if (strpos($token, 'uploads/') === 0) {
                                $paths[$token] = true;
                                $uploadsPaths[$token] = true;
                            }
                        }
                    }
                }
                if ($seen >= $this->maxRows) {
                    $truncated++;
                }
            }
        } catch (\Throwable $e) {
            // 读取失败时按「无引用」处理并让界面提示，避免误删
            return [
                'paths'        => $paths,
                'names'        => $names,
                'uploadsPaths' => array_keys($uploadsPaths),
                'tables'       => $tables,
                'rows'         => $rowsCount,
                'truncated'    => $truncated + 1,
            ];
        }

        return [
            'paths'        => $paths,
            'names'        => $names,
            'uploadsPaths' => array_keys($uploadsPaths),
            'tables'       => $tables,
            'rows'         => $rowsCount,
            'truncated'    => $truncated,
        ];
    }

    private function isTextType($type)
    {
        if ($type === '') {
            return true;
        }
        if (strpos($type, 'blob') !== false || strpos($type, 'binary') !== false) {
            return false;
        }
        foreach (['char', 'text', 'json', 'clob', 'enum', 'set'] as $kw) {
            if (strpos($type, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    // ================================================================
    // 文件遍历
    // ================================================================

    private function walk($dir, $limit = 50000)
    {
        $out = [];
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $out[] = str_replace('\\', '/', $f->getPathname());
                if (count($out) >= $limit) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            return $out;
        }
        return $out;
    }

    private function relative($abs, $base)
    {
        $abs = str_replace('\\', '/', $abs);
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if (strpos($abs, $base) === 0) {
            return ltrim(substr($abs, strlen($base)), '/');
        }
        return basename($abs);
    }
}
