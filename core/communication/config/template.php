<?php
declare(strict_types=1);

return [
    'priority' => [
        'default' => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'sms'     => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'email'   => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'system'  => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'webhook' => ['inline', 'user', 'plugin:*', 'system', 'operator'],
    ],
    'gateways' => [
        'aliyun'  => [
            '10001' => ['subject' => '验证码', 'content' => '', 'template_id' => '10001'],
        ],
        // 阿里云号码认证服务（dypns）免申请模板，供框架场景直接复用
        'dypns'   => [
            '100001' => [
                'subject'    => '登录/注册模板',
                'content'    => '您的验证码为${code}，尊敬的客户，以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                'template_id' => '100001',
            ],
            '100002' => [
                'subject'    => '修改绑定手机号模板',
                'content'    => '尊敬的客户，您正在进行修改手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                'template_id' => '100002',
            ],
            '100003' => [
                'subject'    => '重置密码模板',
                'content'    => '尊敬的客户，您正在进行重置密码操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                'template_id' => '100003',
            ],
            '100004' => [
                'subject'    => '绑定新手机号模板',
                'content'    => '尊敬的客户，您正在进行绑定新手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                'template_id' => '100004',
            ],
            '100005' => [
                'subject'    => '验证绑定手机号模板',
                'content'    => '尊敬的客户，您正在进行验证绑定手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                'template_id' => '100005',
            ],
        ],
        'tencent' => [],
    ],
    'defaults' => [
        'system'  => 'system_notice',
        'email'   => 'email_notice',
        'sms'     => 'sms_notice',
        'webhook' => 'webhook_notice',
    ],
];
