<?php
/**
 * 微信小程序 code2Session 适配器
 *
 * 只负责「code → openid/unionid」，会员绑定与 Token 签发由 WechatAdapter 门面承担。
 * 配置项：wechat_mini_appid / wechat_mini_secret（站点设置）。
 *
 * @package qbcms\Core\Auth\Adapter
 */
namespace qbcms\Core\Auth\Adapter;

class WechatMiniProgram implements MemberAuthAdapter
{
    const ENDPOINT = 'https://api.weixin.qq.com/sns/jscode2session';

    public function isEnabled()
    {
        return function_exists('site_config')
            && trim((string)site_config('wechat_mini_appid', '')) !== ''
            && trim((string)site_config('wechat_mini_secret', '')) !== '';
    }

    public function exchange($code)
    {
        $code = trim((string)$code);
        if ($code === '') {
            return ['ok' => false, 'message' => '缺少 code', 'openid' => '', 'unionid' => ''];
        }
        $query = http_build_query([
            'appid'      => (string)site_config('wechat_mini_appid', ''),
            'secret'     => (string)site_config('wechat_mini_secret', ''),
            'js_code'    => $code,
            'grant_type' => 'authorization_code',
        ]);
        $res = \qbcms\Core\Auth\Adapter\WechatAdapter::httpGet(self::ENDPOINT . '?' . $query);
        if (!$res['ok']) {
            return ['ok' => false, 'message' => $res['message'], 'openid' => '', 'unionid' => ''];
        }
        $data = $res['data'];
        if (empty($data['openid'])) {
            return [
                'ok'      => false,
                'message' => (string)($data['errmsg'] ?? 'code2Session 未返回 openid'),
                'openid'  => '',
                'unionid' => '',
            ];
        }
        return [
            'ok'      => true,
            'message' => '',
            'openid'  => (string)$data['openid'],
            'unionid' => (string)($data['unionid'] ?? ''),
        ];
    }
}
