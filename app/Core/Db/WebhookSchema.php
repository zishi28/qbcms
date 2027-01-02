<?php
/**
 * WebhookSchema - Webhook 订阅、投递队列与投递日志的表结构自愈
 *
 * 三张表分工：
 * - webhooks      ：订阅配置（地址、密钥、事件、重试次数）
 * - webhook_queue ：待投递队列（一次内容变更 × 一个订阅 = 一行，失败按退避重试）
 * - webhook_logs  ：每次投递尝试的结果（含响应码与响应片段）
 *
 * 与 AdminSchema 同一口径：幂等建表，老库升级后首次打开「Webhook 订阅」页即自动生效。
 *
 * @package qbcms\Core\Db
 */
namespace qbcms\Core\Db;

class WebhookSchema
{
    const TABLE_HOOKS = 'webhooks';
    const TABLE_QUEUE = 'webhook_queue';
    const TABLE_LOGS  = 'webhook_logs';

 /**
 * 幂等建表
 *
 * @param DDL|null $ddl
 * @return array ['created'=>string[]]
 */
    public static function ensure(?DDL $ddl = null)
    {
        $ddl  = $ddl ?: new DDL();
        $made = [];
        try {
            if ($ddl->createTable(self::TABLE_HOOKS, [
                'id'         => ['type' => 'int', 'length' => 11, 'auto_increment' => true],
                'name'       => ['type' => 'text', 'length' => 60],
                'url'        => ['type' => 'text', 'length' => 500],
                'secret'     => ['type' => 'text', 'length' => 100, 'default' => ''],
                'events'     => ['type' => 'text', 'length' => 255, 'default' => ''],
                'enabled'    => ['type' => 'int', 'length' => 1, 'default' => 1],
                'timeout'    => ['type' => 'int', 'length' => 4, 'default' => 5],
                'retry_max'  => ['type' => 'int', 'length' => 4, 'default' => 3],
                'last_status' => ['type' => 'int', 'length' => 4, 'default' => 0, 'nullable' => true],
                'last_time'  => ['type' => 'int', 'length' => 11, 'default' => 0],
                'fail_count' => ['type' => 'int', 'length' => 11, 'default' => 0],
                'create_time' => ['type' => 'int', 'length' => 11, 'default' => 0],
                'update_time' => ['type' => 'int', 'length' => 11, 'default' => 0],
            ], ['if_not_exists' => true, 'primary_key' => 'id'])) {
                $made[] = self::TABLE_HOOKS;
            }
            if ($ddl->createTable(self::TABLE_QUEUE, [
                'id'         => ['type' => 'int', 'length' => 11, 'auto_increment' => true],
                'webhook_id' => ['type' => 'int', 'length' => 11, 'default' => 0],
                'event'      => ['type' => 'text', 'length' => 60, 'default' => ''],
                'payload'    => ['type' => 'textarea', 'default' => ''],
                'attempts'   => ['type' => 'int', 'length' => 4, 'default' => 0],
                'next_try'   => ['type' => 'int', 'length' => 11, 'default' => 0],
                'status'     => ['type' => 'text', 'length' => 16, 'default' => 'pending'],
                'create_time' => ['type' => 'int', 'length' => 11, 'default' => 0],
                'update_time' => ['type' => 'int', 'length' => 11, 'default' => 0],
            ], ['if_not_exists' => true, 'primary_key' => 'id'])) {
                $made[] = self::TABLE_QUEUE;
            }
            if ($ddl->createTable(self::TABLE_LOGS, [
                'id'         => ['type' => 'int', 'length' => 11, 'auto_increment' => true],
                'webhook_id' => ['type' => 'int', 'length' => 11, 'default' => 0],
                'event'      => ['type' => 'text', 'length' => 60, 'default' => ''],
                'url'        => ['type' => 'text', 'length' => 500, 'default' => ''],
                'attempt'    => ['type' => 'int', 'length' => 4, 'default' => 1],
                'success'    => ['type' => 'int', 'length' => 1, 'default' => 0],
                'status_code' => ['type' => 'int', 'length' => 4, 'default' => 0],
                'cost_ms'    => ['type' => 'int', 'length' => 11, 'default' => 0],
                'response'   => ['type' => 'textarea', 'default' => ''],
                'create_time' => ['type' => 'int', 'length' => 11, 'default' => 0],
            ], ['if_not_exists' => true, 'primary_key' => 'id'])) {
                $made[] = self::TABLE_LOGS;
            }
        } catch (\Throwable $e) {
 // 建表失败不阻断：调用方按「未初始化」提示，不抛致命错误
        }
        return ['created' => $made];
    }
}


