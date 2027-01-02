<?php
/**
 * ContentAccess - 内容访问策略的唯一出口
 *
 * 背景：公开读 API、会员读 API、旧 Openapi 入口、前台 AJAX 各自判定可见性，
 * 本类把「内容级受众
 * 判定 + 字段级脱敏」收敛为同一个函数，所有读取端必须经此出口，且一律传入
 * 显式角色上下文（0=游客，>0=会员角色），禁止为 Token 请求改写 $_SESSION。
 *
 * 判定口径：
 * 1) 栏目状态：停用（status != 1）栏目下一切内容视为不存在 → category_disabled，
 * 调用方一律按 404 处理，不泄露存在性。
 * 2) 内容级受众（record → category → model）：不放行 → deny_login / deny_role。
 * 列表场景按收录口径 A 直接剔除；详情场景返回 403，不返回正文与摘要。
 * 3) 字段级受限：保留标题/封面/链接等标识字段，其余受限字段（含派生 _img/_json）
 * 由 ContentCapabilities::sanitizeContentRow 物理清空，返回 sanitized。
 * 4) 其余为 allow，原行返回。
 *
 * 与前台详情页的一致性：文章侧 chain 与 ContentCapabilities::articleRestricted
 * 完全等价；自定义模型侧 chain 与 restrictedFieldsOf 完全等价。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class ContentAccess
{
 /**
 * 统一内容访问判定
 *
 * @param array $row 内容行（articles 或自定义模型记录）
 * @param array|int|null $category 栏目行或栏目 ID；null 时按 row.category_id 解析
 * @param int $roleId 显式角色 ID：0=游客，>0=会员角色
 * @param bool $detail true=详情场景，false=列表场景
 * @param array $modelOptions 模型 options；文章传 []
 * @return array{status:string,row:array,fields:string[],whole:bool}
 * status = allow | deny_login | deny_role | sanitized | category_disabled
 */
    public static function forRow(array $row, $category = null, $roleId = 0, $detail = false, array $modelOptions = [])
    {
        $roleId = max(0, (int)$roleId);
        if ($category === null && isset($row['category_id'])) {
            $category = (int)$row['category_id'];
        }
        $catRow = ContentCapabilities::categoryRow($category);

 // 停用栏目：与 Openapi 的 c.status = 1 同口径，任何读取端都不得输出其内容
        if (is_array($catRow) && array_key_exists('status', $catRow) && (int)$catRow['status'] !== 1) {
            return [
                'status' => 'category_disabled',
                'row'    => [],
                'fields' => [],
                'whole'  => true,
            ];
        }

        if ($modelOptions !== []) {
            $chain = [
                'record'   => ContentCapabilities::recordVisibility($row),
                'category' => ContentCapabilities::categoryVisibility($catRow, $modelOptions),
                'model'    => Visibility::fromModel($modelOptions),
            ];
        } else {
            $chain = [
                'record'   => ContentCapabilities::articleVisibility($row),
                'category' => ContentCapabilities::categoryVisibility($catRow),
            ];
        }

 // 1) 内容级受众判定（与 articleRestricted 同口径）
        $result = Visibility::decide($chain, $roleId);
        if ($result !== Visibility::ALLOW) {
            return [
                'status' => ($result === Visibility::DENY_LOGIN) ? 'deny_login' : 'deny_role',
                'row'    => [],
                'fields' => [],
                'whole'  => true,
            ];
        }

 // 2) 字段级受众判定（与前台列表/详情同口径）
        $state = ContentCapabilities::restrictedFieldsOf($catRow, $modelOptions, $roleId, $row);
        if (!$state['limited']) {
            return ['status' => 'allow', 'row' => $row, 'fields' => [], 'whole' => false];
        }

        $clean = ContentCapabilities::sanitizeContentRow($row, $catRow, $modelOptions, [], $roleId);
        return [
            'status' => 'sanitized',
            'row'    => $clean['row'],
            'fields' => $clean['fields'],
            'whole'  => $clean['whole'],
        ];
    }

 /**
 * 栏目自身的统一访问判定（栏目列表/详情专用，与内容行判定同口径）
 *
 * @param array|int|null $category 栏目行或栏目 ID
 * @param int $roleId 显式角色 ID：0=游客，>0=会员角色
 * @return array{status:string,row:array,fields:string[],whole:bool}
 */
    public static function forCategory($category, $roleId = 0)
    {
        $catRow = ContentCapabilities::categoryRow($category);
        if (!is_array($catRow)) {
            return ['status' => 'category_disabled', 'row' => [], 'fields' => [], 'whole' => true];
        }
        if (array_key_exists('status', $catRow) && (int)$catRow['status'] !== 1) {
            return ['status' => 'category_disabled', 'row' => [], 'fields' => [], 'whole' => true];
        }
        $policy = ContentCapabilities::categoryVisibility($catRow);
        if ($policy !== null) {
            $result = Visibility::checkAudience($policy['audience'], $policy['roles'], max(0, (int)$roleId));
            if ($result !== Visibility::ALLOW) {
                return [
                    'status' => ($result === Visibility::DENY_LOGIN) ? 'deny_login' : 'deny_role',
                    'row'    => [],
                    'fields' => [],
                    'whole'  => true,
                ];
            }
        }
        return ['status' => 'allow', 'row' => $catRow, 'fields' => [], 'whole' => false];
    }

 /**
 * 分类法 / 独立实体的统一访问判定（tags / topics / pages 等）
 *
 * tags、topics 表目前不含 visibility / 受众字段，因此本方法对它们现阶段恒放行；
 * 但所有读取端统一经此出口，未来任一表加入 status 或 visibility 受众策略后
 * 自动生效，避免再出现「未经过内容访问策略」的旁路。
 *
 * @param array $row 标签 / 专题 / 单页等实体行
 * @param int $roleId 显式角色 ID：0=游客，>0=会员角色
 * @return array{status:string,row:array,fields:string[],whole:bool}
 * status = allow | deny_login | deny_role | entity_disabled
 */
    public static function forTaxonomy(array $row, $roleId = 0)
    {
 // 查无此实体：与停用同口径按「不存在」处理，调用方一律返回 404，避免空行被判为 allow 后输出 200 空对象
        if ($row === []) {
            return ['status' => 'entity_disabled', 'row' => [], 'fields' => [], 'whole' => true];
        }
        if (array_key_exists('status', $row) && (int)$row['status'] !== 1) {
            return ['status' => 'entity_disabled', 'row' => [], 'fields' => [], 'whole' => true];
        }
        $policy = Visibility::fromRow($row);
        if ($policy !== null) {
            $result = Visibility::checkAudience($policy['audience'], $policy['roles'], max(0, (int)$roleId));
            if ($result !== Visibility::ALLOW) {
                return [
                    'status' => ($result === Visibility::DENY_LOGIN) ? 'deny_login' : 'deny_role',
                    'row'    => [],
                    'fields' => [],
                    'whole'  => true,
                ];
            }
        }
        return ['status' => 'allow', 'row' => $row, 'fields' => [], 'whole' => false];
    }

 /**
 * 判定结果是否可输出行数据
 * @param array $access
 * @return bool
 */
    public static function allowed(array $access)
    {
        return in_array((string)($access['status'] ?? ''), ['allow', 'sanitized'], true);
    }

 /**
 * 拒绝原因对应的机器可读错误标识
 * @param array $access
 * @return string need_login | need_role | ''
 */
    public static function denyError(array $access)
    {
        $status = (string)($access['status'] ?? '');
        if ($status === 'deny_login') {
            return 'need_login';
        }
        if ($status === 'deny_role') {
            return 'need_role';
        }
        return '';
    }
}
