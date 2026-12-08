<?php
declare(strict_types=1);

/**
 * 框架内置验证码邮件模板
 *
 * 变量：code/nickname/site_name/scene_subject/scene_heading/year，
 * raw_message_text 与 raw_tips_html 为调用方显式放行的 HTML 片段。
 */
$content = <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{scene_heading}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'PingFang SC', 'Hiragino Sans GB', 'Microsoft YaHei', sans-serif; line-height: 1.6; color: #333333; background-color: #f5f5f5; margin: 0; padding: 20px; }
        .email-container { max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 4px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1); overflow: hidden; }
        .email-header { background-color: #f8f9fa; padding: 30px 40px; border-bottom: 1px solid #e9ecef; }
        .email-header h1 { margin: 0; font-size: 20px; font-weight: 600; color: #2c3e50; }
        .email-body { padding: 40px; }
        .greeting { font-size: 16px; margin-bottom: 20px; color: #333333; }
        .message { font-size: 14px; margin-bottom: 30px; line-height: 1.6; color: #555555; }
        .code-section { background-color: #f8f9fa; border-left: 4px solid #4a90e2; padding: 20px; margin-bottom: 30px; border-radius: 0 4px 4px 0; }
        .code-label { font-size: 14px; color: #666666; margin-bottom: 10px; font-weight: 500; }
        .code { font-size: 28px; font-weight: 700; color: #2c3e50; font-family: 'Courier New', monospace; letter-spacing: 2px; }
        .expiry-notice { font-size: 12px; color: #999999; margin-top: 10px; }
        .security-tip { background-color: #e8f4f8; padding: 15px; border-radius: 4px; margin-bottom: 30px; }
        .security-tip h3 { margin: 0 0 10px 0; font-size: 14px; font-weight: 600; color: #2c3e50; }
        .security-tip ul { margin: 0; padding-left: 20px; font-size: 12px; color: #666666; line-height: 1.5; }
        .email-footer { background-color: #f8f9fa; padding: 30px 40px; border-top: 1px solid #e9ecef; font-size: 12px; color: #999999; }
        .site-name { font-weight: 600; color: #4a90e2; }
    </style>
</head>
<body>
    <div class="email-container">
        <div class="email-header">
            <h1>{scene_heading}</h1>
        </div>
        <div class="email-body">
            <div class="greeting">尊敬的 {nickname}，</div>
            <div class="message">
                {raw_message_text}
            </div>
            <div class="code-section">
                <div class="code-label">验证码</div>
                <div class="code">{code}</div>
                <div class="expiry-notice">验证码有效期为 5 分钟</div>
            </div>
            <div class="security-tip">
                <h3>安全提示</h3>
                <ul>
                    {raw_tips_html}
                </ul>
            </div>
        </div>
        <div class="email-footer">
            <p>此邮件由 <span class="site-name">{site_name}</span> 系统自动发送，请勿直接回复</p>
            <p>© {year} {site_name}. All rights reserved.</p>
        </div>
    </div>
</body>
</html>
HTML;

return [
    'channel'   => 'email',
    'code'      => 'auth.email_verification',
    'source'    => 'system',
    'origin'    => 'event',
    'managed'   => false,
    'priority'  => 100,
    'subject'   => '{site_name}{scene_subject}',
    'title'     => '{site_name}{scene_subject}',
    'content'   => $content,
    'enabled'   => true,
    'extra'     => [],
];
