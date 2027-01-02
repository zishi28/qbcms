<?php
namespace qbcms\Core;

use qbcms\Core\Db\DDL;

/**
 * 静态 HTML 后台生成任务。
 *
 * 后台请求只入队；CLI worker 按主键游标分批执行，避免一次性把全站 ID 读入内存。
 * 文件生成仍复用 StaticHtml，不改变现有产物路径与模板渲染规则。
 */
class StaticBuildService
{
    const TABLE = 'static_build_tasks';
    const LOCK_TIMEOUT = 900;

    private $db;
    private $html;
    private $ddl;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->html = new StaticHtml();
        $this->ddl = new DDL();
    }

    public function ensureTable()
    {
        $table = $this->db->table(self::TABLE);
        if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
            $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `mode` VARCHAR(16) NOT NULL DEFAULT 'full',
                `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
                `stage` VARCHAR(32) NOT NULL DEFAULT 'home',
                `cursor_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `model_index` INT UNSIGNED NOT NULL DEFAULT 0,
                `since_time` INT UNSIGNED NOT NULL DEFAULT 0,
                `processed` INT UNSIGNED NOT NULL DEFAULT 0,
                `ok_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `fail_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `error_text` TEXT NULL,
                `locked_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `locked_by` VARCHAR(64) NOT NULL DEFAULT '',
                `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `finished_at` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`), KEY `idx_status_id` (`status`,`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        } else {
            $sql = "CREATE TABLE IF NOT EXISTS {$table} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                mode VARCHAR(16) NOT NULL DEFAULT 'full',
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                stage VARCHAR(32) NOT NULL DEFAULT 'home',
                cursor_id INTEGER NOT NULL DEFAULT 0,
                model_index INTEGER NOT NULL DEFAULT 0,
                since_time INTEGER NOT NULL DEFAULT 0,
                processed INTEGER NOT NULL DEFAULT 0,
                ok_count INTEGER NOT NULL DEFAULT 0,
                fail_count INTEGER NOT NULL DEFAULT 0,
                error_text TEXT,
                locked_at INTEGER NOT NULL DEFAULT 0,
                locked_by VARCHAR(64) NOT NULL DEFAULT '',
                created_at INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0,
                finished_at INTEGER NOT NULL DEFAULT 0
            )";
        }
        $this->db->exec($sql);
 // 兼容已创建过的任务表：补 worker 归属，避免后台续跑与 CLI 互相抢锁。
        try {
            if (!$this->ddl->hasColumn(self::TABLE, 'locked_by')) {
                $this->ddl->addColumn(self::TABLE, 'locked_by', ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => '']);
            }
        } catch (\Throwable $e) {
 // 老库权限不足时保持可用；claim 仍按 locked_at 超时接管。
        }
        if (!defined('DB_TYPE') || DB_TYPE !== 'mysql') {
            $this->db->exec('CREATE INDEX IF NOT EXISTS ' . $table . '_status_id ON ' . $table . ' (status, id)');
        }
        return true;
    }

    public function enqueue($mode = 'full')
    {
        $this->ensureTable();
        $mode = $mode === 'incremental' ? 'incremental' : 'full';
        $since = 0;
        if ($mode === 'incremental') {
            $last = $this->db->fetch(
                'SELECT finished_at FROM ' . $this->db->table(self::TABLE)
                . " WHERE status = 'done' AND finished_at > 0 ORDER BY id DESC LIMIT 1"
            );
 // 留 10 分钟重叠窗口，避免任务边界附近更新的数据漏生成；文件写入是幂等的。
            $since = $last ? max(0, (int)$last['finished_at'] - 600) : 0;
        }
        $now = time();
        return (int)$this->db->insert(self::TABLE, [
            'mode' => $mode,
            'status' => 'pending',
            'stage' => 'home',
            'since_time' => $since,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function getTask($id)
    {
        $this->ensureTable();
        return $this->db->fetch('SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE id = ?', [(int)$id]);
    }

    public function listTasks($limit = 10)
    {
        $this->ensureTable();
        $limit = max(1, min(50, (int)$limit));
        return $this->db->fetchAll('SELECT * FROM ' . $this->db->table(self::TABLE) . ' ORDER BY id DESC LIMIT ' . $limit);
    }

 /** 执行一个任务的一批工作；返回 false 表示任务不存在或已被其他 worker 锁定。 */
    public function process($id, $batchSize = 100, $acquireLock = true, $owner = '')
    {
        $this->ensureTable();
        $id = (int)$id;
        $batchSize = max(1, min(1000, (int)$batchSize));
 // 同一 worker（后台会话或同一 CLI 进程）可继续跑下一批；其他 worker 需等锁超时。
        if ($acquireLock && !$this->claim($id, $owner)) {
            return false;
        }
        try {
            $remaining = $batchSize;
            while ($remaining > 0) {
                $task = $this->getTask($id);
                if (!$task || !in_array($task['status'], ['pending', 'running'], true)) {
                    break;
                }
                $used = $this->step($task, $remaining);
                $this->persist($task);
                $remaining -= max(1, $used);
                if ($task['status'] === 'done' || $task['status'] === 'failed') {
                    break;
                }
            }
            return $this->getTask($id);
        } catch (\Throwable $e) {
            $this->failTask($id, $e->getMessage());
            return $this->getTask($id);
        }
    }

    public function nextTaskId()
    {
        $this->ensureTable();
        $stale = time() - self::LOCK_TIMEOUT;
        $row = $this->db->fetch(
            'SELECT id FROM ' . $this->db->table(self::TABLE)
            . " WHERE status = 'pending' OR (status = 'running' AND locked_at < ?) ORDER BY id ASC LIMIT 1",
            [$stale]
        );
        return $row ? (int)$row['id'] : 0;
    }

    private function claim($id, $owner = '')
    {
        $now = time();
        $stale = $now - self::LOCK_TIMEOUT;
        $owner = substr((string)$owner, 0, 64);
        $stmt = $this->db->exec(
            'UPDATE ' . $this->db->table(self::TABLE)
            . " SET status = 'running', locked_at = ?, locked_by = ?, updated_at = ? WHERE id = ?"
            . " AND (status = 'pending' OR (status = 'running' AND (locked_at < ? OR locked_by = ?)))",
            [$now, $owner, $now, $id, $stale, $owner]
        );
        return (int)$stmt > 0;
    }

    private function step(&$task, $limit)
    {
        $stage = $task['stage'];
        if ($stage === 'done') {
            $task['status'] = 'done';
            $task['finished_at'] = time();
            return 1;
        }
        if ($stage === 'home' || $stage === 'topic_list' || $stage === 'guestbook' || $stage === 'sitemap') {
            $ok = true;
            if ($stage === 'home') {
                $ok = $this->html->generateHome();
            } elseif ($stage === 'topic_list') {
                $ok = $this->html->generateTopicList();
            } elseif ($stage === 'guestbook') {
                $ok = $this->html->generateGuestbook();
            } else {
                $res = Sitemap::write();
                $ok = !empty($res['ok']);
            }
            $this->record($task, $ok, $stage . ' 生成失败');
            $this->advance($task);
            return 1;
        }
        if ($stage === 'model_list') {
            $names = $this->html->staticModelNames();
            $index = (int)$task['model_index'];
            if ($index >= count($names)) {
                $task['stage'] = 'model_details';
                $task['model_index'] = 0;
                $task['cursor_id'] = 0;
                return 1;
            }
            $name = $names[$index];
            $res = $this->html->generateModelList($name);
            $this->record($task, empty($res['fail']), '模型 ' . $name . ' 列表生成失败');
            $task['model_index'] = $index + 1;
            return 1;
        }
        if ($stage === 'model_details') {
            $names = $this->html->staticModelNames();
            $index = (int)$task['model_index'];
            if ($index >= count($names)) {
                $this->advance($task);
                return 1;
            }
            $name = $names[$index];
            $rows = $this->html->staticModelIds($name, (int)$task['cursor_id'], $limit, (int)$task['since_time'], $task['mode'] === 'incremental');
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $this->record($task, $this->html->generateModelDetail($name, $id), '模型 ' . $name . ' #' . $id . ' 生成失败');
                $task['cursor_id'] = $id;
            }
            if (count($rows) < $limit) {
                $task['model_index'] = $index + 1;
                $task['cursor_id'] = 0;
            }
            return max(1, count($rows));
        }

        $map = [
            'categories' => ['categories', 'generateCategory'],
            'articles' => ['articles', 'generateArticle'],
            'pages' => ['pages', 'generatePage'],
            'topics' => ['topics', 'generateTopic'],
        ];
        if (!isset($map[$stage])) {
            throw new \RuntimeException('未知静态生成阶段: ' . $stage);
        }
        list($table, $method) = $map[$stage];
        $rows = $this->ids($table, (int)$task['cursor_id'], $limit, (int)$task['since_time'], $task['mode'] === 'incremental');
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $result = $this->html->$method($id);
            $ok = is_array($result) ? empty($result['fail']) : (bool)$result;
            $this->record($task, $ok, $stage . ' #' . $id . ' 生成失败');
            $task['cursor_id'] = $id;
        }
        if (count($rows) < $limit) {
            $this->advance($task);
        }
        return max(1, count($rows));
    }

    private function ids($table, $afterId, $limit, $since, $incremental)
    {
        $where = 'status = 1 AND id > ' . (int)$afterId;
        if ($incremental && $since > 0 && $this->ddl->hasColumn($table, 'update_time')) {
            $where .= ' AND update_time >= ' . (int)$since;
        }
        return $this->db->fetchAll(
            'SELECT id FROM ' . $this->db->table($table) . ' WHERE ' . $where . ' ORDER BY id ASC LIMIT ' . (int)$limit
        );
    }

    private function advance(&$task)
    {
        $next = [
            'home' => 'categories', 'categories' => 'articles', 'articles' => 'pages',
            'pages' => 'topic_list', 'topic_list' => 'topics', 'topics' => 'guestbook',
            'guestbook' => 'model_list', 'model_list' => 'model_details',
            'model_details' => 'sitemap', 'sitemap' => 'done',
        ];
        $task['stage'] = isset($next[$task['stage']]) ? $next[$task['stage']] : 'done';
        $task['cursor_id'] = 0;
        if ($task['stage'] === 'done') {
            $task['status'] = 'done';
            $task['finished_at'] = time();
        }
    }

    private function record(&$task, $ok, $message)
    {
        $task['processed'] = (int)$task['processed'] + 1;
        if ($ok) {
            $task['ok_count'] = (int)$task['ok_count'] + 1;
            return;
        }
        $task['fail_count'] = (int)$task['fail_count'] + 1;
        $lines = array_filter(explode("\n", (string)$task['error_text']));
        $lines[] = $message;
        $task['error_text'] = implode("\n", array_slice($lines, -20));
    }

    private function persist($task)
    {
        $this->db->exec(
            'UPDATE ' . $this->db->table(self::TABLE)
            . ' SET status=?, stage=?, cursor_id=?, model_index=?, processed=?, ok_count=?, fail_count=?, error_text=?, locked_at=?, updated_at=?, finished_at=? WHERE id=?',
            [$task['status'], $task['stage'], (int)$task['cursor_id'], (int)$task['model_index'],
             (int)$task['processed'], (int)$task['ok_count'], (int)$task['fail_count'], (string)$task['error_text'],
             time(), time(), (int)$task['finished_at'], (int)$task['id']]
        );
    }

    private function failTask($id, $message)
    {
        $this->db->exec(
            'UPDATE ' . $this->db->table(self::TABLE)
            . " SET status='failed', error_text=?, updated_at=?, finished_at=? WHERE id=?",
            [$message, time(), time(), $id]
        );
    }
}
