<?php
/**
 * StageService - 业务阶段引擎（多环节办理的「过程」层）
 *
 * 定位：业务主表（business）表达对外结果状态，本服务表达内部办理过程。
 * - 阶段模板存 stage_def（按业务类型配置），阶段实例存 business_stage；
 * - 支持完成 / 退回 / 跳过 / 终止 / 恢复，退回不改变业务主状态；
 * - 首环节完成不改变主状态，末环节完成后主状态置「已完成」；
 * - 每次阶段变更写站内信，会员可在「我的业务」查看进度。
 *
 * 边界：不写内容模型、不处理金额；交易与内容仍由 BusinessAudit / TradeModel 负责。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class StageService
{
 /** 阶段状态：未开始 */
    const ST_PENDING = 0;
 /** 阶段状态：进行中 */
    const ST_ACTIVE = 1;
 /** 阶段状态：已完成 */
    const ST_DONE = 2;
 /** 阶段状态：已退回（需补充材料） */
    const ST_RETURNED = 3;
 /** 阶段状态：已跳过 */
    const ST_SKIPPED = 4;
 /** 阶段状态：已终止（不予受理） */
    const ST_TERMINATED = 5;

 /** @var \qbcms\Core\Database */
    private $db;
 /** @var \model\BusinessModel */
    private $bizModel;

    public function __construct($db = null, $bizModel = null)
    {
        $this->db       = $db ?: Database::getInstance();
        $this->bizModel = $bizModel ?: new \model\BusinessModel();
    }

    public static function statusLabels()
    {
        return [
            self::ST_PENDING    => '未开始',
            self::ST_ACTIVE     => '进行中',
            self::ST_DONE       => '已完成',
            self::ST_RETURNED   => '已退回（待补充材料）',
            self::ST_SKIPPED    => '已跳过',
            self::ST_TERMINATED => '已终止',
        ];
    }

    public static function statusLabel($status)
    {
        $labels = self::statusLabels();
        return isset($labels[(int)$status]) ? $labels[(int)$status] : '未知';
    }

 /** 阶段模板（按业务类型） */
    public function defsFor($bizType)
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('stage_def') . ' WHERE biz_type = ? AND status = 1 ORDER BY seq ASC, id ASC',
            [(string)$bizType]
        );
    }

 /** 阶段实例 */
    public function listFor($businessId)
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? ORDER BY seq ASC, id ASC',
            [(int)$businessId]
        );
    }

 /**
 * 为业务初始化阶段实例（幂等）
 *
 * 首个环节视为「客户申请」，业务提交即已完成；第二个环节进入进行中。
 */
    public function ensureForBusiness(array $business)
    {
        $businessId = (int)$business['id'];
        $bizType    = (string)$business['biz_type'];
        if ($businessId <= 0 || $bizType === '') {
            return 0;
        }
        $defs = $this->defsFor($bizType);
        if (empty($defs)) {
            return 0;
        }
        $now = time();
        $created = 0;
        $first = true;
        foreach ($defs as $def) {
            $exists = $this->db->fetch(
                'SELECT id FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
                [$businessId, (string)$def['stage_key']]
            );
            if ($exists) {
                $first = false;
                continue;
            }
            $status = self::ST_PENDING;
            $start  = 0;
            $finish = 0;
            if ($first) {
                $status = self::ST_DONE;
                $start  = (int)($business['create_time'] ?? $now);
                $finish = $start;
                $first  = false;
            } elseif ((int)$def['seq'] === 2) {
                $status = self::ST_ACTIVE;
                $start  = $now;
            }
            $this->db->insert('business_stage', [
                'business_id' => $businessId,
                'stage_key'   => (string)$def['stage_key'],
                'name'        => (string)$def['name'],
                'seq'         => (int)$def['seq'],
                'status'      => $status,
                'handler_id'  => 0,
                'note'        => '',
                'attachments' => '',
                'start_time'  => $start,
                'finish_time' => $finish,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $created++;
        }
        return $created;
    }

 /** 当前进行中阶段 */
    public function currentStage($businessId)
    {
        return $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND status IN (?, ?) ORDER BY seq ASC LIMIT 1',
            [(int)$businessId, self::ST_ACTIVE, self::ST_RETURNED]
        );
    }

 /**
 * 完成某一阶段：写完成信息，激活下一阶段；末阶段完成则业务置「已完成」
 */
    public function complete($businessId, $stageKey, $handlerId, $note = '', array $attachments = [])
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage) {
            return ['ok' => false, 'reason' => 'stage_not_found'];
        }
        if (!in_array((int)$stage['status'], [self::ST_ACTIVE, self::ST_RETURNED], true)) {
            return ['ok' => false, 'reason' => 'stage_not_active'];
        }
 // 收款门槛：涉及收款的环节，必须已有可信资金事实（在线回调或人工确认线下收款）
        $gate = $this->paymentGate($businessId, $stage);
        if (empty($gate['ok'])) {
            return ['ok' => false, 'reason' => 'payment_required', 'trade' => $gate['trade']];
        }
        $now = time();
        $fields = [
            'status'      => self::ST_DONE,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'finish_time' => $now,
            'update_time' => $now,
        ];
 // 完成环节不得抹掉已上传的回执：只有显式传入附件时才更新该列
 //（无条件写 ''，导致「先上传回执、再点完成」的记录被清空、界面看不到回执）
        if ($attachments) {
            $fields['attachments'] = json_encode(array_values($attachments), JSON_UNESCAPED_UNICODE);
        }
        $this->db->update('business_stage', $fields, 'id = ?', [(int)$stage['id']]);

        $next = $this->nextStage($businessId, (int)$stage['seq']);
        if ($next) {
            $this->db->update('business_stage', [
                'status'      => self::ST_ACTIVE,
                'start_time'  => $now,
                'update_time' => $now,
            ], 'id = ?', [(int)$next['id']]);
            $this->syncBusiness($businessId, 'processing', (int)$handlerId, '进入环节：' . (string)$next['name']);
            $this->notifyMember($businessId, '阶段完成：' . (string)$stage['name'], '您的业务已通过「' . (string)$stage['name'] . '」，当前进入「' . (string)$next['name'] . '」。' . ($note !== '' ? "\n处理意见：" . $note : ''));
            return ['ok' => true, 'next' => $next, 'finished_all' => false];
        }

        $this->syncBusiness($businessId, 'done', (int)$handlerId, '全部环节办理完成');
        $this->notifyMember($businessId, '办理完成：' . (string)$stage['name'], '您的业务已完成全部环节办理。' . ($note !== '' ? "\n处理意见：" . $note : ''));
        return ['ok' => true, 'next' => null, 'finished_all' => true];
    }

 /**
 * 退回当前阶段（要求补充材料），不改变业务主状态
 */
    public function rollback($businessId, $stageKey, $handlerId, $note)
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage) {
            return ['ok' => false, 'reason' => 'stage_not_found'];
        }
        if ((int)$stage['status'] !== self::ST_ACTIVE) {
            return ['ok' => false, 'reason' => 'stage_not_active'];
        }
        if (trim((string)$note) === '') {
            return ['ok' => false, 'reason' => 'note_required'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_RETURNED,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $this->notifyMember($businessId, '需补充材料：' . (string)$stage['name'], '您的业务在「' . (string)$stage['name'] . '」环节需补充材料。' . "\n处理意见：" . (string)$note);
        return ['ok' => true, 'stage' => $stage];
    }

 /** 恢复被退回的阶段（会员补充材料后，或工作人员重新受理） */
    public function resume($businessId, $stageKey, $handlerId = 0, $note = '')
    {
        $stage = $this->findStage((int)$businessId, $stageKey);
        if (!$stage || (int)$stage['status'] !== self::ST_RETURNED) {
            return ['ok' => false, 'reason' => 'stage_not_returned'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_ACTIVE,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $this->notifyMember($businessId, '材料已接收：' . (string)$stage['name'], '您补充的材料已接收，「' . (string)$stage['name'] . '」环节继续办理。');
        return ['ok' => true];
    }

 /** 跳过当前阶段 */
    public function skip($businessId, $stageKey, $handlerId, $note = '')
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage || (int)$stage['status'] !== self::ST_ACTIVE) {
            return ['ok' => false, 'reason' => 'stage_not_active'];
        }
 // allow_skip 在此真正生效（只有配置、办理端点直接放行）；
 // 涉及收款的环节一律禁止跳过，避免绕过收款门槛。
        $def = $this->stageDef($businessId, (string)$stage['stage_key']);
        if ($def && (int)($def['allow_skip'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => 'skip_not_allowed'];
        }
        if ($def && (int)($def['pay_gate'] ?? 0) === 1) {
            return ['ok' => false, 'reason' => 'payment_gate_no_skip'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_SKIPPED,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'finish_time' => $now,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $next = $this->nextStage($businessId, (int)$stage['seq']);
        if ($next) {
            $this->db->update('business_stage', [
                'status' => self::ST_ACTIVE, 'start_time' => $now, 'update_time' => $now,
            ], 'id = ?', [(int)$next['id']]);
        }
 // 跳过最后一个环节时同样要办结，否则业务会停在「办理中」且没有当前环节
        $this->syncBusiness($businessId, $next ? 'processing' : 'done', (int)$handlerId,
            $next ? '跳过环节：' . (string)$stage['name'] : '全部环节办理完成（末环节跳过）');
        if (!$next) {
            $this->notifyMember($businessId, '办理完成', '您的业务已完成全部环节办理。');
        }
        return ['ok' => true, 'next' => $next];
    }

 /** 终止（不予受理），业务置「已拒绝」 */
    public function terminate($businessId, $stageKey, $handlerId, $note)
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage) {
            return ['ok' => false, 'reason' => 'stage_not_found'];
        }
        if (trim((string)$note) === '') {
            return ['ok' => false, 'reason' => 'note_required'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_TERMINATED,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'finish_time' => $now,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $this->syncBusiness($businessId, 'rejected', (int)$handlerId, $note);
        $this->notifyMember($businessId, '业务终止：' . (string)$stage['name'], '您的业务在「' . (string)$stage['name'] . '」环节终止。' . "\n处理意见：" . (string)$note);
        return ['ok' => true];
    }

 /** 阶段进度（供会员端与后台渲染） */
    public function progressFor($businessId)
    {
        $rows = $this->listFor($businessId);
        $total = count($rows);
        $done  = 0;
        foreach ($rows as $r) {
            if ((int)$r['status'] === self::ST_DONE || (int)$r['status'] === self::ST_SKIPPED) {
                $done++;
            }
        }
        return [
            'total'    => $total,
            'done'     => $done,
            'percent'  => $total > 0 ? (int)round($done * 100 / $total) : 0,
            'stages'   => $rows,
        ];
    }

 /** 取环节实例对应的模板定义（缺表 / 缺列时返回 null，门槛不启用） */
    private function stageDef($businessId, $stageKey)
    {
        try {
            $biz = $this->bizModel->getById((int)$businessId);
            if (!$biz) {
                return null;
            }
            $row = $this->db->fetch(
                'SELECT * FROM ' . $this->db->table('stage_def') . ' WHERE biz_type = ? AND stage_key = ? LIMIT 1',
                [(string)$biz['biz_type'], (string)$stageKey]
            );
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

 /**
 * 收款门槛：pay_gate=1 时要求 business_trade.pay_status=已收款 且 paid_time>0。
 * 唯一资金事实来自「在线支付回调汇入」或「后台确认线下收款」；办理意见里的
 * 自由文本（如「已到账」）与环节附件都不构成资金事实。
 */
    private function paymentGate($businessId, array $stage)
    {
        $def = $this->stageDef($businessId, (string)$stage['stage_key']);
        if (!$def || (int)($def['pay_gate'] ?? 0) !== 1) {
            return ['ok' => true, 'gate' => false, 'trade' => null];
        }
        $trade = null;
        try {
            $trade = $this->db->fetch(
                'SELECT * FROM ' . $this->db->table('business_trade') . ' WHERE business_id = ? LIMIT 1',
                [(int)$businessId]
            );
        } catch (\Throwable $e) {
            $trade = null;
        }
        if ($trade
            && (int)($trade['pay_status'] ?? 0) === \qbcms\Core\Db\BusinessSchema::PAY_PAID
            && (int)($trade['paid_time'] ?? 0) > 0) {
            return ['ok' => true, 'gate' => true, 'trade' => $trade];
        }
        return ['ok' => false, 'reason' => 'payment_required', 'gate' => true, 'trade' => $trade];
    }

 /**
 * 资金事实回退告警：退款 / 作废导致 pay_status 回退时，不自动回退已完成环节，
 * 但留下 business_log(event=payment_gate) 与系统日志，避免「钱退了流程显示办结」。
 */
    public static function paymentGateAlert($businessId, $text)
    {
        try {
            $db  = Database::getInstance();
            $biz = (new \model\BusinessModel())->getById((int)$businessId);
            if (!$biz) {
                return false;
            }
            $status = (int)($biz['status'] ?? 0);
            $db->insert('business_log', [
                'business_id' => (int)$businessId,
                'biz_type'    => (string)($biz['biz_type'] ?? ''),
                'from_status' => $status,
                'to_status'   => $status,
                'handler_id'  => 0,
                'note'        => mb_substr((string)$text, 0, 500),
                'event'       => 'payment_gate',
                'create_time' => time(),
            ]);
            Log::record('payment', 'payment_gate', (int)$businessId, (string)$text);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function findStage($businessId, $stageKey)
    {
        return $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
            [(int)$businessId, (string)$stageKey]
        );
    }

    private function nextStage($businessId, $seq)
    {
        return $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND seq > ? ORDER BY seq ASC LIMIT 1',
            [(int)$businessId, (int)$seq]
        );
    }

 /** 同步业务主状态（仅用状态机允许的流转） */
    private function syncBusiness($businessId, $target, $handlerId, $note)
    {
        $row = $this->bizModel->getById((int)$businessId);
        if (!$row) {
            return false;
        }
        $from = (int)$row['status'];
        $to   = $target === 'done' ? 2 : ($target === 'rejected' ? 3 : 1);
        if ($from === $to) {
            return true;
        }
        if (!\model\BusinessModel::canTransition($from, $to)) {
            return false;
        }
 // 环节办理只推进主状态：不覆盖业务级「办结/审核意见」(admin_note)，
 // 也不把列表里已指派的处理人悄悄换成当前操作者；仅在尚未指派时补齐。
        $data = [
            'status'      => $to,
            'update_time' => time(),
        ];
        if ((int)($row['handler_id'] ?? 0) <= 0 && (int)$handlerId > 0) {
            $data['handler_id'] = (int)$handlerId;
        }
        $this->bizModel->updateById((int)$businessId, $data);
        try {
            $this->db->insert('business_log', [
                'business_id' => (int)$businessId,
                'biz_type'    => (string)$row['biz_type'],
                'from_status' => $from,
                'to_status'   => $to,
                'handler_id'  => (int)$handlerId,
                'note'        => (string)$note,
                'event'       => 'stage_sync',
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
 // 日志失败不影响流转
        }
        return true;
    }

 /** 写站内信 */
    private function notifyMember($businessId, $title, $content)
    {
        try {
            $row = $this->bizModel->getById((int)$businessId);
            if (!$row || (int)$row['member_id'] <= 0) {
                return false;
            }
            $this->db->insert('message', [
                'member_id'   => (int)$row['member_id'],
                'biz_type'    => (string)$row['biz_type'],
                'business_id' => (int)$businessId,
                'title'       => (string)$title,
                'content'     => (string)$content,
                'type'        => 'business',
                'sender_id'   => 0,
                'batch_id'    => '',
                'is_read'     => 0,
                'create_time' => time(),
            ]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}