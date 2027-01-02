<?php
/**
 * GuestbookService - 留言写入的唯一实现
 *
 * Web 前台（GuestbookController::handlePost）与 API（POST /api/v1/guestbook）
 * 共用本服务，避免 XSS/模板标签清理、敏感词、分类会员开关、IP 当日限次、
 * 验证码、管理员通知与 Hook 出现逻辑复制或口径漂移。
 *
 * 会话依赖通过 $context 参数化：
 * - Web 传空 context：沿用 member_is_logged_in / member_has_permission / member_current；
 * - API 传 member_id + permissions：完全无会话，权限按 Token 实时查库结果判定。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class GuestbookService
{
 /** 同 IP 当日留言上限（与 Web 原实现一致） */
    const DAILY_IP_LIMIT = 10;

 /**
 * 提交留言
 *
 * @param array $input author / email / phone / content / category_id / is_private / captcha
 * @param array $context member_id / permissions / ip / captcha / skip_captcha
 * @return array{ok:bool,message:string,id:int}
 */
    public static function submit(array $input, array $context = [])
    {
        $memberId = (int)($context['member_id'] ?? 0);
        $perms    = isset($context['permissions']) && is_array($context['permissions'])
            ? $context['permissions'] : null;
        $ip       = (string)($context['ip'] ?? (function_exists('get_client_ip') ? get_client_ip() : ''));
        $captcha  = (string)($context['captcha'] ?? ($input['captcha'] ?? ''));

        $author     = (string)($input['author'] ?? '');
        $email      = (string)($input['email'] ?? '');
        $phone      = (string)($input['phone'] ?? '');
        $content    = (string)($input['content'] ?? '');
        $categoryId = (int)($input['category_id'] ?? 0);
        $isPrivate  = (int)($input['is_private'] ?? 0);

        $model = new \model\GuestbookModel();

 // 同 IP 当日限次
        if ($model->todayCountByIp($ip) >= self::DAILY_IP_LIMIT) {
            return self::error('今日留言数已达上限，请明天再试');
        }

 // 会员权限：Web 走会话权限缓存，API 走 Token 实时角色权限
        if ($memberId > 0 && !self::hasGuestbookPermission($perms)) {
            return self::error('您的账号暂无留言权限，请联系管理员。');
        }

 // 分类级会员开关：仅登录会员可留言的分类，游客一律拒绝
        if ($categoryId > 0) {
            $catRow = $model->findCategory($categoryId);
            if ($catRow && !empty($catRow['member_only']) && $memberId <= 0) {
                return self::error('该留言类别仅限登录会员留言，请先登录');
            }
        }

        if ($author === '' || $content === '') {
            return self::error('昵称和留言内容不能为空');
        }

 // 验证码（skip_captcha 仅供服务端代签场景，由调用方自行做强人机校验）
        if (Captcha::isEnabled('guestbook') && empty($context['skip_captcha'])) {
            if (!Captcha::verify($captcha, 'guestbook')) {
                return self::error('验证码错误或已过期');
            }
        }

 // XSS 防护 + 模板标签防注入
        $author  = mb_substr(strip_tags(strip_template_tags($author)), 0, 50);
        $email   = mb_substr(strip_tags(strip_template_tags($email)), 0, 100);
        $phone   = mb_substr(strip_tags(strip_template_tags($phone)), 0, 20);
        $content = mb_substr(strip_tags(strip_template_tags($content)), 0, 1000);

 // 已登录会员：以数据库会员信息为准，防止篡改
        $filterUser = null;
        if ($memberId > 0) {
            $member = (new \model\MemberModel())->findById($memberId);
            if ($member) {
                $author = mb_substr((string)($member['display_name'] ?: $member['username']), 0, 50);
                if (!empty($member['email'])) {
                    $email = mb_substr((string)$member['email'], 0, 100);
                }
                $filterUser = ['id' => $memberId, 'name' => $author];
            } else {
                $memberId = 0;
            }
        }

 // 内容安全：敏感词过滤（替换为等长 * 并记录命中日志）
        $author  = filter_sensitive_words($author,  'guestbook', $filterUser);
        $content = filter_sensitive_words($content, 'guestbook', $filterUser);

        $newId = $model->add([
            'author'      => $author,
            'email'       => $email,
            'phone'       => $phone,
            'content'     => $content,
            'ip'          => $ip,
            'member_id'   => $memberId,
            'category_id' => $categoryId,
            'is_private'  => $isPrivate,
        ]);
        if ($newId <= 0) {
            return self::error('留言保存失败，请稍后重试');
        }

 // Hook：留言提交成功
        try {
            hook('guestbook.after_add', $newId, [
                'author'      => $author,
                'email'       => $email,
                'phone'       => $phone,
                'content'     => $content,
                'ip'          => $ip,
                'member_id'   => $memberId,
                'category_id' => $categoryId,
                'is_private'  => $isPrivate,
            ]);
        } catch (\Throwable $e) { /* 插件 Hook 异常不影响受理结果 */ }

        self::notifyAdmin($author, $email, $phone, $content);

        return ['ok' => true, 'message' => '', 'id' => (int)$newId];
    }

 /** 权限判定：API 显式权限数组优先，Web 回落会话权限函数 */
    private static function hasGuestbookPermission($perms)
    {
        if ($perms !== null) {
            return in_array('*', $perms, true) || in_array('guestbook', $perms, true);
        }
        if (function_exists('member_has_permission')) {
            return member_has_permission('guestbook');
        }
        return true;
    }

 /** 新留言邮件 / 短信通知管理员（与原 Web 实现同口径） */
    private static function notifyAdmin($author, $email, $phone, $content)
    {
        $adminEmail = function_exists('site_config') ? site_config('notify_admin_email', '') : '';
        if (function_exists('site_config') && site_config('notify_new_guestbook', '0') === '1' && $adminEmail !== '') {
            $emails = array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string)$adminEmail)));
            foreach ($emails as $mailTo) {
                if (filter_var($mailTo, FILTER_VALIDATE_EMAIL)) {
                    Mailer::sendTemplate('new_guestbook', $mailTo, [
                        '{author}'     => $author,
                        '{email}'      => $email,
                        '{phone}'      => $phone,
                        '{time}'       => date('Y-m-d H:i:s'),
                        '{content}'    => $content,
                        '{manage_url}' => function_exists('admin_url') ? admin_url('Guestbook') : '',
                    ]);
                }
            }
        }
        Sms::notifyAdmin(
            '新留言：' . mb_substr($author, 0, 12) . ' — ' . mb_substr(preg_replace('/\s+/u', ' ', $content), 0, 40),
            'sms_admin_guestbook'
        );
    }

    private static function error($message)
    {
        return ['ok' => false, 'message' => (string)$message, 'id' => 0];
    }
}
