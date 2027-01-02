<?php
/**
 * MediaMigration - 媒体（附件）可见性列的上线后自愈迁移
 *
 * 为什么要有这一步：attachments.visibility 是 2.0.0 才加的列，而升级现场执行升级任务的
 * 是**升级前的旧代码**（PHP 类无法热重载），升级包里的新版 Updater 钩子当轮不生效。
 * 若只在 Media::tableReady() 里「表不存在才建表」，既有站点（表已在、列还缺）永远不会补列，
 * 而 Media::paginate() / stats() 在公开读时会直接拼 visibility = 'public'，
 * 老库缺列就是 SQL 报错 —— 公开媒体接口 500。
 * 故把补列与存量重算挪到「请求启动链」上，由新代码在升级后的第一个请求幂等执行。
 *
 * 幂等：
 * 1. DDL::addColumn 自身先 hasColumn 再执行，重复调用安全；
 * 2. 存量重算的 UPDATE 只命中 visibility 为空、或仍标 public 但落在私有目录的行，
 * 管理员手工标过的行不会被覆盖；
 * 3. 完成后写标记 settings.media_visibility_2_0_0，之后每请求只多一次极低成本的标记读取。
 * 补列未成功（列仍不存在）时不写标记，下次请求重试。
 *
 * @package qbcms\Core\Db
 */
namespace qbcms\Core\Db;

use qbcms\Core\Database;

class MediaMigration
{
 /** 迁移完成标记的 settings 键 */
    const FLAG_KEY = 'media_visibility_2_0_0';

 /** 可见性列名 */
    const COLUMN = 'visibility';

 /**
 * 幂等执行迁移（补列 + 存量按路径重算可见性）
 *
 * @param bool $force 为真时忽略完成标记强制执行（排障用）
 * @return array ['ran'=>bool,'reason'=>string,'created'=>bool,'column'=>bool,'private'=>int,'flagged'=>bool]
 */
    public static function ensure($force = false)
    {
        $db = Database::getInstance();

        if (!$force) {
            try {
                $done = $db->fetchColumn(
                    'SELECT value FROM ' . $db->table('settings') . ' WHERE name = ? LIMIT 1',
                    [self::FLAG_KEY]
                );
                if ((string)$done === '1') {
                    return ['ran' => false, 'reason' => 'already_done', 'created' => false, 'column' => true, 'private' => 0, 'flagged' => true];
                }
            } catch (\Throwable $e) {
 // 读标记失败时按未迁移处理（后续步骤各自幂等）
            }
        }

        $report = ['ran' => true, 'reason' => '', 'created' => false, 'column' => false, 'private' => 0, 'flagged' => false];

 // 1. 建表（若缺）+ 补列（若缺）+ 存量重算，全部由 MediaSchema::ensure 承担
        try {
            $res = MediaSchema::ensure(new DDL());
            $report['created'] = !empty($res['created']);
        } catch (\Throwable $e) {
            $report['reason'] = 'schema:' . $e->getMessage();
            return $report;
        }

 // 2. 收尾核验：列必须真的存在，否则不写标记（下次请求重试）
        try {
            $report['column'] = (new DDL())->hasColumn(MediaSchema::TABLE, self::COLUMN);
            if (!$report['column']) {
                $report['reason'] = 'column_missing';
                return $report;
            }
            $report['private'] = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table(MediaSchema::TABLE) . " WHERE " . self::COLUMN . " = 'private'"
            );
        } catch (\Throwable $e) {
            $report['reason'] = 'verify:' . $e->getMessage();
            return $report;
        }

 // 3. 写完成标记
        try {
            $settings = $db->table('settings');
            $desc = '媒体可见性列迁移完成（attachments.visibility + 存量按目录重算）';
            $row = $db->fetch("SELECT id FROM {$settings} WHERE name = ? LIMIT 1", [self::FLAG_KEY]);
            if ($row) {
                $db->update('settings', ['value' => '1', 'description' => $desc], 'id = ?', [(int)$row['id']]);
            } else {
                $db->insert('settings', ['name' => self::FLAG_KEY, 'value' => '1', 'description' => $desc]);
            }
            $report['flagged'] = true;
        } catch (\Throwable $e) {
 // 标记写失败只影响「下次是否重跑」，不影响本次结果
        }

        return $report;
    }

 /**
 * 当前迁移状态（供排障 / 站点体检使用）
 *
 * @return array ['column'=>bool,'private'=>int,'public'=>int,'flag'=>string]
 */
    public static function status()
    {
        $db  = Database::getInstance();
        $out = ['column' => false, 'private' => 0, 'public' => 0, 'flag' => ''];
        try {
            $out['column'] = (new DDL())->hasColumn(MediaSchema::TABLE, self::COLUMN);
        } catch (\Throwable $e) {
        }
        try {
            $table = $db->table(MediaSchema::TABLE);
            $out['private'] = (int)$db->fetchColumn("SELECT COUNT(*) FROM {$table} WHERE " . self::COLUMN . " = 'private'");
            $out['public']  = (int)$db->fetchColumn("SELECT COUNT(*) FROM {$table} WHERE " . self::COLUMN . " = 'public'");
        } catch (\Throwable $e) {
        }
        try {
            $out['flag'] = (string)$db->fetchColumn('SELECT value FROM ' . $db->table('settings') . ' WHERE name = ? LIMIT 1', [self::FLAG_KEY]);
        } catch (\Throwable $e) {
        }
        return $out;
    }
}
