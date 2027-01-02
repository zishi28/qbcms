<?php
namespace qbcms\Core;

use PDO;

/**
 * ArticleSlug —— 文章别名（slug）统一服务
 *
 * 全部别名读写只经此类，避免归一化 / 查重逻辑散落到各控制器。
 * 契约（沿用已拍板口径）：
 * - slug 是可变的公开地址键，不是不可变主键；API 一律以 id 为关联键。
 * - 归一化：trim、小写、连字符归一、仅 [a-z0-9-]、最长 80；空返回 null（存 NULL，不存空串）。
 * - 保留字：纯数字串、page-N 不允许作为别名（留给旧数字路由与分页）。
 * - 全站唯一，比较归一化后的值；当前表与历史表都占用命名空间；
 * 同一篇文章把自己的当前值判为幂等通过；撞名由调用方按 -2/-3 重试。
 * - 历史别名永久保留，供旧地址 301 解析；命中历史不得直接渲染正文。
 *
 * 本类只负责数据与服务层，不拼 URL、不写路由（出链在 Helper/View，解析在 Router）。
 */
class ArticleSlug
{
    const MAX_LENGTH = 80;

 /** @var Database */
    private $db;
 /** @var PDO */
    private $pdo;
 /** @var string 含前缀的 articles 表名 */
    private $articlesTable;
 /** @var string 含前缀的历史表名 */
    private $historyTable;
 /** @var bool 库结构是否已升级（articles.alias 列 + 历史表都在）；未升级时全服务降级，避免致命错误 */
    private $schemaReady = false;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->pdo = $this->db->getPdo();
        $this->articlesTable = $this->db->table('articles');
        $this->historyTable   = $this->db->table('article_alias_history');
        $this->schemaReady    = $this->detectSchema();
    }

 /** @var array 进程内结构探测缓存（静态化按篇实例化时避免重复探测） */
    private static $schemaCache = [];

    private function schemaCacheKey(): string
    {
        return $this->articlesTable . '|' . $this->historyTable;
    }

 /**
 * 探测别名所需的库结构是否已就位（幂等、只读）。
 * 结构未到位时服务层整体降级：后台保存文章不会因查/写不存在的 alias 列而 500，前台路由也不会崩。
 */
    private function detectSchema(): bool
    {
        $key = $this->schemaCacheKey();
        if (array_key_exists($key, self::$schemaCache)) {
            return self::$schemaCache[$key];
        }
        try {
 // SELECT ... WHERE 1=0 只做列/表存在性校验，不取数据；跨 SQLite/MySQL 通用
            $this->pdo->query('SELECT alias FROM ' . $this->articlesTable . ' WHERE 1=0');
            $this->pdo->query('SELECT alias FROM ' . $this->historyTable . ' WHERE 1=0');
            return self::$schemaCache[$key] = true;
        } catch (\Throwable $e) {
            return self::$schemaCache[$key] = false;
        }
    }

 /**
 * 运行期幂等补齐别名结构（已有站点未跑迁移脚本时自动就地升级）
 *
 * 与安装向导的 upgrade_lib、CLI 脚本同结构，只补列/索引/表、不触碰既有数据；
 * 无 ALTER 权限等原因失败时返回 false，调用方保持降级提示。
 */
    public function ensureSchema(): bool
    {
        if ($this->schemaReady) {
            return true;
        }
        try {
            $ddl = new \qbcms\Core\Db\DDL($this->db);
            if ($ddl->hasTable('articles') && !$ddl->hasColumn('articles', 'alias')) {
                $ddl->addColumn('articles', 'alias', [
                    'sql' => (defined('DB_TYPE') && DB_TYPE === 'mysql') ? 'VARCHAR(80) NULL DEFAULT NULL' : 'TEXT NULL',
                ]);
            }
            if ($ddl->hasTable('articles') && $ddl->hasColumn('articles', 'alias')
                && !$ddl->indexExists('articles', (defined('DB_PREFIX') ? DB_PREFIX : '') . 'articles_alias_idx')
                && !$ddl->indexExists('articles', 'articles_alias_idx')) {
                $ddl->createIndex('articles', 'alias', true, 'articles_alias_idx');
            }
            if (!$ddl->hasTable('article_alias_history')) {
                if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
                    $this->pdo->exec('CREATE TABLE `' . $this->historyTable . '` (
                        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        `article_id` INT UNSIGNED NOT NULL,
                        `alias` VARCHAR(80) NOT NULL,
                        `create_time` INT UNSIGNED DEFAULT 0
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                } else {
                    $this->pdo->exec('CREATE TABLE ' . $this->historyTable . ' (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        article_id INTEGER NOT NULL,
                        alias TEXT NOT NULL,
                        create_time INTEGER DEFAULT 0
                    )');
                }
                $ddl->createIndex('article_alias_history', 'alias', true, 'article_alias_history_alias_idx');
                $ddl->createIndex('article_alias_history', 'article_id', false, 'article_alias_history_article_idx');
            }
            unset(self::$schemaCache[$this->schemaCacheKey()]);
            $this->schemaReady = $this->detectSchema();
            return $this->schemaReady;
        } catch (\Throwable $e) {
            return false;
        }
    }

 /** 库结构是否已升级到位；未到位时尝试就地补齐，仍失败则整体降级为「不启用」 */
    public function schemaReady(): bool
    {
        if (!$this->schemaReady) {
            $this->ensureSchema();
        }
        return $this->schemaReady;
    }

 /**
 * 归一化原始别名为规范 slug；空或非法返回 null。
 * 只做归一化与校验，不查重、不改节奏；撞名交给 validateUnique / save。
 */
    public function normalize($raw): ?string
    {
        $s = strtolower(trim((string)$raw));
        if ($s === '') {
            return null;
        }
 // 拉丁转写：常见重音/变音字符折叠为 ASCII，不使用平台相关的 iconv//TRANSLIT
        $translit = [
            'à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','æ'=>'ae',
            'ç'=>'c','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e',
            'ì'=>'i','í'=>'i','î'=>'i','ï'=>'i',
            'ñ'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o',
            'ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ý'=>'y','ÿ'=>'y',
            'ß'=>'ss','œ'=>'oe','š'=>'s','ž'=>'z','ğ'=>'g','ı'=>'i',
        ];
        if (function_exists('mb_strlen')) {
            $s = mb_strtolower($s, 'UTF-8');
        }
        $s = strtr($s, $translit);
 // 非 [a-z0-9] 一律归一为连字符，合并连续连字符，去首尾
        $s = preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim((string)$s, '-');
        if ($s === '') {
            return null;
        }
        if (function_exists('mb_substr')) {
            $s = mb_substr($s, 0, self::MAX_LENGTH, 'UTF-8');
        } else {
            $s = substr($s, 0, self::MAX_LENGTH);
        }
        $s = trim($s, '-');
        if ($s === '' || $this->isReserved($s)) {
            return null;
        }
        return $s;
    }

 /** 纯数字串与 page-N 为保留字 */
    public function isReserved(string $slug): bool
    {
        return (bool)preg_match('/^\d+$/', $slug)
            || (bool)preg_match('/^page-\d+$/i', $slug);
    }

 /**
 * 查重：当前表或历史表被其他文章占用则冲突。
 * @return bool true=可用（含同文章当前值幂等）
 */
    public function validateUnique($alias, int $articleId = 0): bool
    {
        if (!$this->schemaReady) {
            return true; // 库未升级：不阻挡文章保存，别名能力本就不可用
        }
        $alias = $this->normalize($alias);
        if ($alias === null) {
            return true; // 空值不参与唯一性
        }
        $cur = $this->pdo->prepare(
            'SELECT id FROM ' . $this->articlesTable . ' WHERE alias = ? AND id <> ? LIMIT 1'
        );
        $cur->execute([$alias, $articleId]);
        if ($cur->fetchColumn() !== false) {
            return false;
        }
        $his = $this->pdo->prepare(
            'SELECT article_id FROM ' . $this->historyTable . ' WHERE alias = ? AND article_id <> ? LIMIT 1'
        );
        $his->execute([$alias, $articleId]);
        return $his->fetchColumn() === false;
    }

 /**
 * 在文章保存事务内调用：更新当前别名并把旧别名写入历史。
 * 调用方负责把本方法纳入「文章写入 + 静态化」外层事务；本方法内部对查重+写入加事务。
 * @param int $articleId 文章 ID（必须已存在）
 * @param string|null $rawAlias 原始别名（会被 normalize）
 * @return array{ok:bool, alias:?string, reason?:string}
 */
    public function save(int $articleId, $rawAlias): array
    {
        if (!$this->schemaReady) {
 // 库未升级：静默跳过别名落库，返回成功让文章主流程不受阻
            return ['ok' => true, 'alias' => null, 'reason' => 'schema_not_ready'];
        }
        $alias = $this->normalize($rawAlias);
        if ($alias !== null && !$this->validateUnique($alias, $articleId)) {
            return ['ok' => false, 'alias' => $alias, 'reason' => 'alias_conflict'];
        }

        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $old = $this->pdo->prepare(
                'SELECT alias FROM ' . $this->articlesTable . ' WHERE id = ? LIMIT 1'
            );
            $old->execute([$articleId]);
            $oldAlias = $old->fetchColumn();

            $upd = $this->pdo->prepare(
                'UPDATE ' . $this->articlesTable . ' SET alias = ? WHERE id = ?'
            );
            $upd->execute([$alias, $articleId]);

 // 旧别名（非 NULL、且与新值相同则不动）写入历史，alias 唯一由 DB 索引兜底
            if ($oldAlias !== false && $oldAlias !== null && $oldAlias !== '' && $oldAlias !== $alias) {
                $ins = $this->pdo->prepare(
                    'INSERT OR IGNORE INTO ' . $this->historyTable . ' (article_id, alias, create_time) VALUES (?, ?, ?)'
                );
 // MySQL 不支持 INSERT OR IGNORE，用 INSERT IGNORE
                if (DB_TYPE !== 'sqlite') {
                    $ins = $this->pdo->prepare(
                        'INSERT IGNORE INTO ' . $this->historyTable . ' (article_id, alias, create_time) VALUES (?, ?, ?)'
                    );
                }
                $ins->execute([$articleId, $oldAlias, time()]);
            }

            if ($ownTransaction) {
                $this->pdo->commit();
            }
            return ['ok' => true, 'alias' => $alias];
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return ['ok' => false, 'alias' => $alias, 'reason' => 'write_failed:' . $e->getMessage()];
        }
    }

 /**
 * 入站解析：由 Router 调用。返回命中类型与文章 ID，供上层决定 200 / 301 / 404。
 * @return array|null ['kind'=>'current'|'moved'|'history', 'id'=>int, 'alias'=>string, 'category_id'=>int]
 * current=本站栏目下的当前别名；moved=别名属本文但文章已换栏目（应 301 到新栏目）；history=历史别名（应 301）
 */
    public function resolve(int $categoryId, string $segment): ?array
    {
        if (!$this->schemaReady) {
            return null; // 库未升级：无别名可解析，路由按 404/原逻辑处理
        }
        $slug = $this->normalize($segment);
        if ($slug === null) {
            return null;
        }
 // 当前别名全站唯一：先按 slug 命中，再按「文章当前栏目是否等于请求栏目」区分 200 / 301
        $cur = $this->pdo->prepare(
            'SELECT id, alias, category_id FROM ' . $this->articlesTable
            . ' WHERE alias = ? AND status = 1 LIMIT 1'
        );
        $cur->execute([$slug]);
        if ($row = $cur->fetch(PDO::FETCH_ASSOC)) {
            $actualCat = (int)$row['category_id'];
            return [
                'kind' => $actualCat === $categoryId ? 'current' : 'moved',
                'id' => (int)$row['id'],
                'alias' => $row['alias'],
                'category_id' => $actualCat,
            ];
        }
 // 历史别名命中：别名全站唯一且永久保留，换栏目后旧地址同样 301 到文章当前规范地址，
 // 因此这里不限定栏目；category_id 取文章当前归属，供 Router 拼正确目标地址。
        $his = $this->pdo->prepare(
            'SELECT h.article_id, a.alias, a.category_id FROM ' . $this->historyTable . ' h
             JOIN ' . $this->articlesTable . ' a ON a.id = h.article_id
             WHERE h.alias = ? AND a.status = 1 LIMIT 1'
        );
        $his->execute([$slug]);
        if ($row = $his->fetch(PDO::FETCH_ASSOC)) {
            return [
                'kind' => 'history',
                'id' => (int)$row['article_id'],
                'alias' => $row['alias'],
                'category_id' => (int)$row['category_id'],
            ];
        }
        return null;
    }

 /**
 * 批量取文章 ID → alias，供列表 / Sitemap 预取避免 N+1。
 * @param int[] $ids
 * @return array<int, string|null> id => alias（无别名者为 null）
 */
    public function mapByArticleIds(array $ids): array
    {
        if (!$this->schemaReady) {
            return []; // 库未升级：无别名可映射
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $map = [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT id, alias FROM ' . $this->articlesTable . ' WHERE id IN (' . $placeholders . ')'
        );
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int)$row['id']] = $row['alias'];
        }
        return $map;
    }

 /**
 * 规范地址统一入口（C 批）：输出绝对 URL，供 <link rel="canonical"> 使用。
 * 口径与出链一致——开关开且有 slug 时为 /{栏目}/{slug}.html，否则 /{栏目}/{id}.html。
 * @param array|int $article 文章行数组（含 id/alias/category_alias）或文章 ID
 */
    public function canonicalUrl($article, string $categoryAlias = ''): string
    {
        if (!function_exists('article_url')) {
            return '';
        }
        $path = is_array($article) ? article_url($article) : article_url((int)$article, $categoryAlias);
 // 已含协议（SITE_URL 配了域名）则直接返回，否则补当前 host
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        $base = function_exists('base_url') ? base_url() : '';
        return $base . '/' . ltrim($path, '/');
    }

 /** 功能开关是否开启（缺省关闭，已有站点无设置行按关处理） */
    public function enabled(): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT value FROM ' . $this->db->table('settings') . ' WHERE name = ? LIMIT 1'
            );
            $stmt->execute(['article_alias_enabled']);
            $v = $stmt->fetchColumn();
            return $v !== false && (string)$v === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }
}
