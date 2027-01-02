<?php
/**
 * 第三方登录适配器统一契约
 *
 * 核心只依赖本接口与 WechatAdapter 门面，不出现任何微信/小程序硬编码；
 * 新增渠道时实现本接口并在 WechatAdapter::adapter 注册即可。
 *
 * @package qbcms\Core\Auth\Adapter
 */
namespace qbcms\Core\Auth\Adapter;

interface MemberAuthAdapter
{
 /** 渠道是否已完成配置并可启用 */
    public function isEnabled();

 /**
 * 用一次性 code 换取第三方身份标识
 * @param string $code
 * @return array{ok:bool,message:string,openid:string,unionid:string}
 */
    public function exchange($code);
}
