<?php
declare(strict_types=1);

/**
 * 框架内置认证场景邮件模板（注册模式兜底）
 *
 * 变量：code/nickname/site_name/year。
 * 数据库种子模板使用 email.login / email.third_party_register 等场景化标识，
 * 这里以裸场景码注册，便于未执行 madong:migrate-message 的环境按 scene 回退解析。
 */

$registerContent = <<<'HTML'
<div style="max-width:600px;margin:0 auto;padding:32px;font-family:Arial,'Microsoft YaHei',sans-serif;color:#333;">
    <p>尊敬的 {nickname}，</p>
    <p>您正在注册 {site_name}，请使用以下验证码完成邮箱验证：</p>
    <p style="font-size:28px;font-weight:700;letter-spacing:2px;">{code}</p>
    <p>验证码有效期为 5 分钟，请勿透露给任何第三方。如非本人操作，请忽略此邮件。</p>
    <p style="color:#999;font-size:12px;">© {year} {site_name}</p>
</div>
HTML;

$loginContent = <<<'HTML'
<div style="max-width:600px;margin:0 auto;padding:32px;font-family:Arial,'Microsoft YaHei',sans-serif;color:#333;">
    <p>尊敬的 {nickname}，</p>
    <p>您正在登录 {site_name}，本次登录验证码为：</p>
    <p style="font-size:28px;font-weight:700;letter-spacing:2px;">{code}</p>
    <p>验证码有效期为 5 分钟，请勿透露给任何第三方。如非本人操作，请忽略此邮件。</p>
    <p style="color:#999;font-size:12px;">© {year} {site_name}</p>
</div>
HTML;

$thirdPartyContent = <<<'HTML'
<div style="max-width:600px;margin:0 auto;padding:32px;font-family:Arial,'Microsoft YaHei',sans-serif;color:#333;">
    <p>尊敬的 {nickname}，</p>
    <p>您正在完成 {site_name} 第三方账号注册绑定，请使用以下验证码确认邮箱：</p>
    <p style="font-size:28px;font-weight:700;letter-spacing:2px;">{code}</p>
    <p>验证码有效期为 5 分钟，请勿透露给任何第三方。如非本人操作，请忽略此邮件。</p>
    <p style="color:#999;font-size:12px;">© {year} {site_name}</p>
</div>
HTML;

$resetContent = <<<'HTML'
<div style="max-width:600px;margin:0 auto;padding:32px;font-family:Arial,'Microsoft YaHei',sans-serif;color:#333;">
    <p>尊敬的 {nickname}，</p>
    <p>您正在请求重置 {site_name} 账户的密码，请使用以下验证码完成身份验证：</p>
    <p style="font-size:28px;font-weight:700;letter-spacing:2px;">{code}</p>
    <p>验证码有效期为 5 分钟，请勿透露给任何第三方。如非本人操作，请忽略此邮件。</p>
    <p style="color:#999;font-size:12px;">© {year} {site_name}</p>
</div>
HTML;

$updateEmailContent = <<<'HTML'
<div style="max-width:600px;margin:0 auto;padding:32px;font-family:Arial,'Microsoft YaHei',sans-serif;color:#333;">
    <p>尊敬的 {nickname}，</p>
    <p>您正在修改 {site_name} 账户的绑定邮箱，请使用以下验证码确认新邮箱：</p>
    <p style="font-size:28px;font-weight:700;letter-spacing:2px;">{code}</p>
    <p>验证码有效期为 5 分钟，请勿透露给任何第三方。如非本人操作，请忽略此邮件。</p>
    <p style="color:#999;font-size:12px;">© {year} {site_name}</p>
</div>
HTML;

return [
    [
        'channel'  => 'email',
        'code'     => 'register',
        'source'   => 'system',
        'origin'   => 'event',
        'managed'  => false,
        'priority' => 50,
        'subject'  => '{site_name}会员注册验证码',
        'title'    => '会员注册验证码',
        'content'  => $registerContent,
        'enabled'  => true,
        'extra'    => [],
    ],
    [
        'channel'  => 'email',
        'code'     => 'login',
        'source'   => 'system',
        'origin'   => 'event',
        'managed'  => false,
        'priority' => 50,
        'subject'  => '{site_name}会员登录验证码',
        'title'    => '会员登录验证码',
        'content'  => $loginContent,
        'enabled'  => true,
        'extra'    => [],
    ],
    [
        'channel'  => 'email',
        'code'     => 'third_party_register',
        'source'   => 'system',
        'origin'   => 'event',
        'managed'  => false,
        'priority' => 50,
        'subject'  => '{site_name}第三方账号注册绑定验证码',
        'title'    => '第三方登录注册绑定验证码',
        'content'  => $thirdPartyContent,
        'enabled'  => true,
        'extra'    => [],
    ],
    [
        'channel'  => 'email',
        'code'     => 'reset_password',
        'source'   => 'system',
        'origin'   => 'event',
        'managed'  => false,
        'priority' => 50,
        'subject'  => '{site_name}密码重置验证码',
        'title'    => '密码重置验证码',
        'content'  => $resetContent,
        'enabled'  => true,
        'extra'    => [],
    ],
    [
        'channel'  => 'email',
        'code'     => 'update_email',
        'source'   => 'system',
        'origin'   => 'event',
        'managed'  => false,
        'priority' => 50,
        'subject'  => '{site_name}邮箱修改验证码',
        'title'    => '邮箱修改验证码',
        'content'  => $updateEmailContent,
        'enabled'  => true,
        'extra'    => [],
    ],
];
