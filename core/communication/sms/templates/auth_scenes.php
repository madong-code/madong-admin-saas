<?php
declare(strict_types=1);

/**
 * 框架内置认证场景短信模板（注册模式兜底）
 *
 * 变量：code。数据库种子模板使用 sms.login / sms.third_party_register 等场景化标识，
 * 这里以裸场景码注册，便于未执行 madong:migrate-message 的环境按 scene 回退解析。
 */

return [
    [
        'channel'        => 'sms',
        'code'           => 'register',
        'source'         => 'system',
        'origin'         => 'event',
        'managed'        => false,
        'priority'       => 50,
        'title'          => '会员注册短信验证码',
        'template_id'    => 'SMS_AUTH_REGISTER',
        'content'        => '注册验证码：{code}，有效期5分钟，请勿透露给任何第三方。',
        'enabled'        => true,
        'extra'          => [],
    ],
    [
        'channel'        => 'sms',
        'code'           => 'login',
        'source'         => 'system',
        'origin'         => 'event',
        'managed'        => false,
        'priority'       => 50,
        'title'          => '会员登录短信验证码',
        'template_id'    => 'SMS_AUTH_MEMBER_LOGIN',
        'content'        => '会员登录验证码：{code}，有效期5分钟，请勿透露给任何第三方。',
        'enabled'        => true,
        'extra'          => [],
    ],
    [
        'channel'        => 'sms',
        'code'           => 'third_party_register',
        'source'         => 'system',
        'origin'         => 'event',
        'managed'        => false,
        'priority'       => 50,
        'title'          => '第三方登录短信验证码',
        'template_id'    => 'SMS_AUTH_THIRD_PARTY_LOGIN',
        'content'        => '第三方账号注册绑定验证码：{code}，有效期5分钟，请勿透露给任何第三方。',
        'enabled'        => true,
        'extra'          => [],
    ],
];
