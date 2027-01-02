<?php
/**
 * MediaSchema - 媒体（附件）元数据表自愈
 *
 * 为什么要有这张表：无头前端要按宽高占位、按 MIME 选择展示方式，而正文里只有 URL。
 * 逐次 getimagesize 每次请求都要读盘，故把「路径 → 类型/宽高/大小/MIME/摘要」索引到库，
 * 上传时写入、缺失时按需回填。
 *
 * @package qbcms\Core\Db
 */
namespace qbcms\Core\Db;

class MediaSchema
{
    const TABLE = 'attachments';

 /**
 * 幂等建表 + 唯一索引
 *
 * @param DDL|null $ddl
 * @return array ['created'=>bool]
 */
    public static function ensure(?DDL $ddl = null)
    {
        $ddl    = $ddl ?: new DDL();
        $created = false;
        try {
            $created = $ddl->createTable(self::TABLE, [
                'id'         => ['type' => 'int', 'length' => 11, 'auto_increment' => true],
                'path'       => ['type' => 'text', 'length' => 500, 'default' => ''],
                'url'        => ['type' => 'text', 'length' => 500, 'default' => ''],
                'name'       => ['type' => 'text', 'length' => 255, 'default' => ''],
                'ext'        => ['type' => 'text', 'length' => 16, 'default' => ''],
                'mime'       => ['type' => 'text', 'length' => 100, 'default' => ''],
                'kind'       => ['type' => 'text', 'length' => 16, 'default' => 'file'],
                'size'       => ['type' => 'int', 'length' => 11, 'default' => 0],
                'width'      => ['type' => 'int', 'length' => 8, 'default' => 0],
                'height'     => ['type' => 'int', 'length' => 8, 'default' => 0],
                'duration'   => ['type' => 'int', 'length' => 8, 'default' => 0],
                'hash'       => ['type' => 'text', 'length' => 64, 'default' => ''],
                'source'     => ['type' => 'text', 'length' => 20, 'default' => 'upload'],
                'uploader'   => ['type' => 'text', 'length' => 60, 'default' => ''],
                'visibility' => ['type' => 'text', 'length' => 16, 'default' => 'public'],
                'create_time' => ['type' => 'int', 'length' => 11, 'default' => 0],
                'update_time' => ['type' => 'int', 'length' => 11, 'default' => 0],
            ], ['if_not_exists' => true, 'primary_key' => 'id']);
            if ($created && $ddl->hasColumn(self::TABLE, 'path')) {
                $ddl->createIndex(self::TABLE, ['path'], false, 'idx_attachments_path');
                $ddl->createIndex(self::TABLE, ['kind'], false, 'idx_attachments_kind');
            }
 // 老库补列：可见性是发布后才加的，缺列时补上并把存量记录按路径重新判定
            if ($ddl->hasTable(self::TABLE) && !$ddl->hasColumn(self::TABLE, 'visibility')) {
                $ddl->addColumn(self::TABLE, 'visibility', ['type' => 'text', 'length' => 16, 'default' => 'public']);
            }
            if ($ddl->hasTable(self::TABLE) && $ddl->hasColumn(self::TABLE, 'visibility')) {
                $db = \qbcms\Core\Database::getInstance();
                $private = [];
                $params  = [];
                foreach (\qbcms\Core\Media::privatePrefixes() as $prefix) {
                    $private[] = 'path LIKE ?';
                    $params[]  = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
                }
                $sql = 'UPDATE ' . $db->table(self::TABLE) . " SET visibility = 'private' WHERE (visibility IS NULL OR visibility = '')";
                if ($private !== []) {
                    $sql .= ' OR (visibility = \'public\' AND (' . implode(' OR ', $private) . '))';
                }
                $db->exec($sql, $params);
                $db->exec('UPDATE ' . $db->table(self::TABLE) . " SET visibility = 'public' WHERE visibility IS NULL OR visibility = ''");
            }
        } catch (\Throwable $e) {
 // 建表/建索引失败不阻断上传，只是拿不到元数据索引
        }
        return ['created' => $created];
    }
}
