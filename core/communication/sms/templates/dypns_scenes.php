<?php
declare(strict_types=1);

/**
 * 阿里云号码认证服务（dypns）内置验证码模板
 *
 * 与 resource/data/message/category.php 中的默认安装模板一一对应，
 * template_id 为 dypns 平台免申请的外部模板 CODE。extra.gateway 用于
 * 限制仅在 dypns 网关下解析，避免覆盖普通阿里云/腾讯云短信模板。
 *
 * 变量：code、min。
 */

return [
    [
        'channel'     => 'sms',
        'code'        => 'dypns.sms.login',
        'source'      => 'system',
        'origin'      => 'event',
        'managed'     => false,
        'priority'    => 40,
        'title'       => '登录/注册模板',
        'template_id' => '100001',
        'content'     => '您的验证码为${code}，尊敬的客户，以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        'enabled'     => true,
        'extra'       => ['gateway' => 'dypns'],
    ],
    [
        'channel'     => 'sms',
        'code'        => 'dypns.sms.update_phone',
        'source'      => 'system',
        'origin'      => 'event',
        'managed'     => false,
        'priority'    => 40,
        'title'       => '修改绑定手机号模板',
        'template_id' => '100002',
        'content'     => '尊敬的客户，您正在进行修改手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        'enabled'     => true,
        'extra'       => ['gateway' => 'dypns'],
    ],
    [
        'channel'     => 'sms',
        'code'        => 'dypns.sms.reset_password',
        'source'      => 'system',
        'origin'      => 'event',
        'managed'     => false,
        'priority'    => 40,
        'title'       => '重置密码模板',
        'template_id' => '100003',
        'content'     => '尊敬的客户，您正在进行重置密码操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        'enabled'     => true,
        'extra'       => ['gateway' => 'dypns'],
    ],
    [
        'channel'     => 'sms',
        'code'        => 'dypns.sms.bind_mobile',
        'source'      => 'system',
        'origin'      => 'event',
        'managed'     => false,
        'priority'    => 40,
        'title'       => '绑定新手机号模板',
        'template_id' => '100004',
        'content'     => '尊敬的客户，您正在进行绑定新手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        'enabled'     => true,
        'extra'       => ['gateway' => 'dypns'],
    ],
    [
        'channel'     => 'sms',
        'code'        => 'dypns.sms.verify_bind_mobile',
        'source'      => 'system',
        'origin'      => 'event',
        'managed'     => false,
        'priority'    => 40,
        'title'       => '验证绑定手机号模板',
        'template_id' => '100005',
        'content'     => '尊敬的客户，您正在进行验证绑定手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        'enabled'     => true,
        'extra'       => ['gateway' => 'dypns'],
    ],
];
