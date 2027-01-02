<?php
/**
 * Media - 媒体（附件）元数据索引
 *
 * 职责：把 uploads 下的文件登记成「可查询的媒体」——类型、MIME、大小、图片宽高、摘要。
 * 写入时机两条：
 * 1. 上传时（MediaPicker::store 成功后调用 record()）；
 * 2. 查询时缺行（API 拿到别人直接拷进 uploads 的老文件时，按需回填）。
 *
 * 安全边界：只认 uploads 目录内的路径，路径穿越一律返回 null，不读站外文件。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\MediaSchema;

class Media
{
 /** 已知扩展名 → kind */
    const KINDS = [
        'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'ico', 'avif'],
        'video' => ['mp4', 'webm', 'mov', 'm4v', 'avi', 'mkv'],
        'audio' => ['mp3', 'wav', 'm4a', 'ogg', 'flac', 'aac'],
        'doc'   => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'md'],
        'pack'  => ['zip', 'rar', '7z', 'gz', 'tar'],
    ];

 /**
 * 私有目录前缀：这些上传位置的内容属业务材料或会员私有，不对外枚举
 *
 * 判定口径：按上传落盘位置分类，不依赖单条记录的手工标注，
 * 这样即便历史文件是直接拷进 uploads/ 的也能一次框住。
 * 站点可在设置项 api_media_private_prefixes 里追加（逗号分隔，相对 uploads/）。
 *
 * @return string[]
 */
    public static function privatePrefixes()
    {
        $base = ['uploads/business/', 'uploads/member/'];
        $extra = '';
        if (function_exists('site_config')) {
            $extra = (string)site_config('api_media_private_prefixes', '');
        }
        if ($extra !== '') {
            foreach (preg_split('/[,，\s]+/', $extra) as $part) {
                $part = trim(str_replace('\\', '/', $part), '/');
                if ($part === '') {
                    continue;
                }
                if (strpos($part, 'uploads/') !== 0) {
                    $part = 'uploads/' . $part;
                }
                $base[] = rtrim($part, '/') . '/';
            }
        }
        return array_values(array_unique($base));
    }

 /**
 * 按相对路径判定可见性
 *
 * @param string $rel uploads/... 相对路径
 * @return string public|private
 */
    public static function visibilityForPath($rel)
    {
        $rel = ltrim(str_replace('\\', '/', (string)$rel), '/');
        foreach (self::privatePrefixes() as $prefix) {
            if (strpos($rel . '/', $prefix) === 0 || strpos($rel, rtrim($prefix, '/')) === 0) {
                return 'private';
            }
        }
        return 'public';
    }

 /**
 * 上传成功后登记一条媒体记录
 *
 * @param array $stored MediaPicker::store 的返回（path 为绝对路径，url 为相对 URL）
 * @param array $ctx    ['source'=>'admin|member|api','uploader'=>'管理员或会员标识']
 * @return int 记录 ID（失败返回 0，不抛错）
 */
    public static function record(array $stored, array $ctx = [])
    {
        try {
            $abs = (string)($stored['path'] ?? '');
            if ($abs === '' || !is_file($abs)) {
                return 0;
            }
            $rel = self::toRelative($abs);
            if ($rel === null) {
                return 0;
            }
            $info = self::probe($abs, $rel, (string)($stored['url'] ?? ''));
            $info['source']   = (string)($ctx['source'] ?? 'upload');
            $info['uploader'] = mb_substr((string)($ctx['uploader'] ?? ''), 0, 60);
            return self::upsert($info);
        } catch (\Throwable $e) {
            return 0;
        }
    }

 /**
 * 按 URL 或相对路径取元数据（缺行时回填）
 *
 * @param string $ref 形如 /uploads/2026/11/a.jpg 或 uploads/2026/11/a.jpg
 * @param bool $publicOnly 公开接口调用时传 true：私有目录一律当不存在
 * @return array|null
 */
    public static function byRef($ref, $publicOnly = false)
    {
        $rel = self::normalizeRef($ref);
        if ($rel === null) {
            return null;
        }
        if ($publicOnly && self::visibilityForPath($rel) !== 'public') {
            return null;
        }
        $row = self::findByRel($rel);
        if ($row) {
            if ($publicOnly && (string)($row['visibility'] ?? 'public') !== 'public') {
                return null;
            }
            return self::format($row);
        }
        $abs = self::webRoot() . '/' . $rel;
        if (!is_file($abs)) {
            return null;
        }
        $info = self::probe($abs, $rel, '/' . $rel);
        $id   = self::upsert($info);
        return $id > 0 ? self::findById($id, $publicOnly) : null;
    }

 /**
 * 按 ID 取
 *
 * @param int $id
 * @param bool $publicOnly 公开接口调用时传 true：私有资产当不存在
 * @return array|null
 */
    public static function findById($id, $publicOnly = false)
    {
        if (!self::tableReady()) {
            return null;
        }
        $db  = Database::getInstance();
        $row = $db->fetch('SELECT * FROM ' . $db->table(MediaSchema::TABLE) . ' WHERE id = ?', [(int)$id]);
        if (!$row) {
            return null;
        }
        if ($publicOnly) {
            if ((string)($row['visibility'] ?? 'public') !== 'public') {
                return null;
            }
            if (self::visibilityForPath((string)$row['path']) !== 'public') {
                return null;
            }
        }
        return self::format($row);
    }

 /**
 * 列表：按类型 / 关键词 / 时间范围筛选，id 倒序游标翻页
 *
 * @param array $opt ['kind'=>'image|video|audio|doc|pack','q'=>string,'limit'=>int,'cursor'=>int,'from'=>int,'to'=>int,'public_only'=>bool]
 * @return array ['items'=>array,'next_cursor'=>int|null]
 */
    public static function paginate(array $opt)
    {
        $out = ['items' => [], 'next_cursor' => null];
        if (!self::tableReady()) {
            return $out;
        }
        $db     = Database::getInstance();
        $table  = $db->table(MediaSchema::TABLE);
        $limit  = max(1, min(100, (int)($opt['limit'] ?? 20)));
        $where  = [];
        $params = [];
 // 公开接口只列可见资产：业务材料与会员私有附件不进列表
        if (!empty($opt['public_only'])) {
            $where[]  = "visibility = 'public'";
            foreach (self::privatePrefixes() as $prefix) {
                $where[]  = 'path NOT LIKE ?';
                $params[] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
            }
        }
        $kind = strtolower(trim((string)($opt['kind'] ?? '')));
        if ($kind !== '' && isset(self::KINDS[$kind])) {
            $where[]  = 'kind = ?';
            $params[] = $kind;
        }
        $q = trim((string)($opt['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = "(path LIKE ? ESCAPE '\\' OR name LIKE ? ESCAPE '\\')";
            array_push($params, $like, $like);
        }
        if ((int)($opt['from'] ?? 0) > 0) {
            $where[]  = 'create_time >= ?';
            $params[] = (int)$opt['from'];
        }
        if ((int)($opt['to'] ?? 0) > 0) {
            $where[]  = 'create_time <= ?';
            $params[] = (int)$opt['to'];
        }
        if ((int)($opt['cursor'] ?? 0) > 0) {
            $where[]  = 'id < ?';
            $params[] = (int)$opt['cursor'];
        }
        $sql = 'SELECT * FROM ' . $table;
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . ($limit + 1);
        $rows = $db->fetchAll($sql, $params);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        foreach ($rows as $row) {
            $out['items'][] = self::format($row);
        }
        if ($hasMore && $out['items'] !== []) {
            $last = end($out['items']);
            $out['next_cursor'] = (int)$last['id'];
        }
        return $out;
    }

 /**
 * 扫描 uploads 目录补齐索引（幂等，跳过已登记的文件）
 *
 * 用途：接口首次被访问时表还是空的（历史文件是直接拷进来的），
 * 或后台手工补登。为不拖慢共享主机，单次最多扫 $limit 个文件。
 *
 * @param int $limit
 * @return int 本次新登记数量
 */
    public static function scan($limit = 200)
    {
        if (!self::tableReady()) {
            return 0;
        }
        $limit = max(1, min(2000, (int)$limit));
        $root  = self::webRoot() . '/uploads';
        if (!is_dir($root)) {
            return 0;
        }
        $db     = Database::getInstance();
        $known  = [];
        foreach ($db->fetchAll('SELECT path FROM ' . $db->table(MediaSchema::TABLE)) as $r) {
            $known[(string)$r['path']] = true;
        }
        $added = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $file) {
            if ($added >= $limit) {
                break;
            }
            if (!$file->isFile()) {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            $rel = self::toRelative($abs);
            if ($rel === null || isset($known[$rel])) {
                continue;
            }
            if (strpos(basename($rel), '.') === 0) {
 // 跳过 .htaccess 等隐藏文件
                continue;
            }
            $info = self::probe($abs, $rel, '/' . $rel);
            $info['source'] = 'scan';
            if (self::upsert($info) > 0) {
                $added++;
            }
        }
        return $added;
    }

 /**
 * 统计：按 kind 汇总数量与体积（后台/前端都能用）
 *
 * @param array $opt ['public_only'=>bool] 公开接口传 true，只统计对外可见的资产
 * @return array
 */
    public static function stats(array $opt = [])
    {
        $out = ['total' => 0, 'bytes' => 0, 'kinds' => []];
        if (!self::tableReady()) {
            return $out;
        }
        $db     = Database::getInstance();
        $where  = [];
        $params = [];
        if (!empty($opt['public_only'])) {
            $where[] = "visibility = 'public'";
            foreach (self::privatePrefixes() as $prefix) {
                $where[]  = 'path NOT LIKE ?';
                $params[] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
            }
        }
        $sql = 'SELECT kind, COUNT(*) AS c, SUM(size) AS s FROM ' . $db->table(MediaSchema::TABLE);
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' GROUP BY kind';
        $rows = $db->fetchAll($sql, $params);
        foreach ($rows as $r) {
            $item = ['count' => (int)$r['c'], 'bytes' => (int)$r['s']];
            $out['kinds'][(string)$r['kind']] = $item;
            $out['total'] += $item['count'];
            $out['bytes'] += $item['bytes'];
        }
        return $out;
    }

 /**
 * 探测文件元数据
 *
 * @param string $abs 绝对路径
 * @param string $rel 相对路径（uploads/...）
 * @param string $url 对外 URL
 * @return array
 */
    private static function probe($abs, $rel, $url)
    {
        $size = (int)@filesize($abs);
        $ext  = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $kind = 'file';
        foreach (self::KINDS as $k => $exts) {
            if (in_array($ext, $exts, true)) {
                $kind = $k;
                break;
            }
        }
        $mime   = '';
        $width  = 0;
        $height = 0;
        if ($kind === 'image') {
            $info = @getimagesize($abs);
            if (is_array($info)) {
                $width  = (int)($info[0] ?? 0);
                $height = (int)($info[1] ?? 0);
                $mime   = (string)($info['mime'] ?? '');
            }
        }
        if ($mime === '') {
            $mime = self::guessMime($ext);
        }
        return [
            'path'  => $rel,
            'url'   => $url !== '' ? $url : '/' . $rel,
            'name'  => basename($rel),
            'ext'   => $ext,
            'mime'  => $mime,
            'kind'  => $kind,
            'size'  => $size,
            'width' => $width,
            'height' => $height,
            'duration' => 0,
            'hash'  => self::hashFile($abs),
            'visibility' => self::visibilityForPath($rel),
        ];
    }

 /**
 * 摘要：小于 8MB 的文件算全文 sha256，过大的只算前 2MB，避免拖慢上传
 */
    private static function hashFile($abs)
    {
        $size = (int)@filesize($abs);
        if ($size <= 8 * 1024 * 1024) {
            return (string)@hash_file('sha256', $abs);
        }
        $fp = @fopen($abs, 'rb');
        if (!$fp) {
            return '';
        }
        $chunk = (string)fread($fp, 2 * 1024 * 1024);
        fclose($fp);
        return hash('sha256', $chunk);
    }

 /**
 * 插入或更新（以 path 为唯一键）
 *
 * @param array $info
 * @return int
 */
    private static function upsert(array $info)
    {
        if (!self::tableReady()) {
            return 0;
        }
        $db = Database::getInstance();
        $table = $db->table(MediaSchema::TABLE);
        $now   = time();
        $row   = $db->fetch('SELECT id FROM ' . $table . ' WHERE path = ?', [$info['path']]);
        $data  = [
            'url'     => (string)$info['url'],
            'name'    => (string)$info['name'],
            'ext'     => (string)$info['ext'],
            'mime'    => (string)$info['mime'],
            'kind'    => (string)$info['kind'],
            'size'    => (int)$info['size'],
            'width'   => (int)$info['width'],
            'height'  => (int)$info['height'],
            'duration' => (int)($info['duration'] ?? 0),
            'hash'    => (string)$info['hash'],
            'visibility' => (string)($info['visibility'] ?? self::visibilityForPath((string)$info['path'])),
            'update_time' => $now,
        ];
        if ($row) {
            $db->update(MediaSchema::TABLE, $data, 'id = ?', [(int)$row['id']]);
            return (int)$row['id'];
        }
        $data['path']        = (string)$info['path'];
        $data['source']      = (string)($info['source'] ?? 'scan');
        $data['uploader']    = (string)($info['uploader'] ?? '');
        $data['create_time'] = $now;
        return (int)$db->insert(MediaSchema::TABLE, $data);
    }

 /**
 * 统一输出结构
 */
    private static function format(array $row)
    {
        $width  = (int)$row['width'];
        $height = (int)$row['height'];
        return [
            'id'         => (int)$row['id'],
            'path'       => (string)$row['path'],
            'url'        => (string)$row['url'],
            'name'       => (string)$row['name'],
            'ext'        => (string)$row['ext'],
            'mime'       => (string)$row['mime'],
            'kind'       => (string)$row['kind'],
            'size'       => (int)$row['size'],
            'width'      => $width,
            'height'     => $height,
            'ratio'      => ($height > 0) ? round($width / $height, 4) : 0,
            'hash'       => (string)$row['hash'],
            'visibility' => (string)($row['visibility'] ?? 'public'),
            'created_at' => (int)$row['create_time'] > 0 ? date('c', (int)$row['create_time']) : '',
        ];
    }

    private static function findByRel($rel)
    {
        if (!self::tableReady()) {
            return null;
        }
        $db  = Database::getInstance();
        $row = $db->fetch('SELECT * FROM ' . $db->table(MediaSchema::TABLE) . ' WHERE path = ?', [$rel]);
        return $row ?: null;
    }

 /**
 * 把外部引用归一成 uploads/... 相对路径；站外或穿越返回 null
 *
 * @param string $ref
 * @return string|null
 */
    public static function normalizeRef($ref)
    {
        $ref = trim((string)$ref);
        if ($ref === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $ref)) {
            $path = (string)parse_url($ref, PHP_URL_PATH);
            $ref  = $path;
        }
        $ref = '/' . ltrim(str_replace('\\', '/', $ref), '/');
        if (strpos($ref, '/uploads/') !== 0 && $ref !== '/uploads') {
            return null;
        }
        $rel = ltrim($ref, '/');
        if (strpos($rel, '..') !== false) {
            return null;
        }
        return $rel;
    }

 /**
 * 绝对路径 → uploads 相对路径
 */
    private static function toRelative($abs)
    {
        $abs  = str_replace('\\', '/', (string)$abs);
        $root = str_replace('\\', '/', self::webRoot());
        if (strpos($abs, $root . '/uploads/') !== 0) {
            return null;
        }
        return substr($abs, strlen($root) + 1);
    }

    private static function webRoot()
    {
        if (defined('APP_PATH')) {
            return str_replace('\\', '/', dirname(APP_PATH));
        }
        return str_replace('\\', '/', dirname(__DIR__, 2));
    }

    private static function guessMime($ext)
    {
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
            'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'avif' => 'image/avif',
            'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
            'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'm4a' => 'audio/mp4',
            'ogg' => 'audio/ogg', 'flac' => 'audio/flac', 'aac' => 'audio/aac',
            'pdf' => 'application/pdf', 'zip' => 'application/zip',
            'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'txt' => 'text/plain', 'csv' => 'text/csv', 'md' => 'text/markdown',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }

    private static function tableReady()
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $ddl = new \qbcms\Core\Db\DDL();
 // 走迁移入口而不是「表缺才建表」：既有站点表已在、visibility 列还缺时也要补列，
 // 否则公开读的 visibility = 'public' 会直接 SQL 报错。迁移带完成标记，已迁移站点只多一次标记读取。
            \qbcms\Core\Db\MediaMigration::ensure();
            $ready = $ddl->hasTable(MediaSchema::TABLE);
        } catch (\Throwable $e) {
            $ready = false;
        }
        return $ready;
    }
}
