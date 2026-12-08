<?php
declare(strict_types=1);

/**
 *+------------------
 * madong
 *+------------------
 * Copyright (c) https://gitee.com/motion-code  All rights reserved.
 *+------------------
 * Author: Mr. April (405784684@qq.com)
 *+------------------
 * Official Website: http://www.madong.tech
 */
namespace app\queue\redis;

use core\business\tenant\context\TenantContext;
use core\communication\email\MailService;
use core\foundation\base\BaseQueueConsumer;
use support\Container;
use support\Redis;

/**
 * 异步发送邮箱验证码
 */
class SendEmailCode extends BaseQueueConsumer
{
    public string $queue = 'send-email-code';

    protected function handle(array $data): void
    {
        $email = (string) ($data['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('队列中的邮箱地址无效');
        }

        $tenantId = $data['tenant_id'] ?? null;
        if ($tenantId !== null && $tenantId !== '') {
            TenantContext::setTenant($tenantId);
        }

        try {
            $code = Redis::get('email_code:' . $email);
            if (!$code) {
                throw new \RuntimeException('邮箱验证码已过期或已被使用');
            }

            /** @var MailService $mailService */
            $mailService = Container::make(MailService::class);
            $mailService->sendWithTemplate($email, null, [
                'code'      => (string) $code,
                'nickname'  => (string) ($data['nickname'] ?? explode('@', $email)[0]),
                'site_name' => (string) ($data['site_name'] ?? 'madong.tech'),
                'year'      => (string) ($data['year'] ?? date('Y')),
            ], [
                'source' => 'system',
                'scene'  => (string) ($data['scene'] ?? 'reset_password'),
            ]);
        } finally {
            TenantContext::clear();
        }
    }
}
