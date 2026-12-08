<?php
declare(strict_types=1);

namespace core\communication\template;

use core\communication\template\adapter\EmailTemplateAdapter;
use core\communication\template\adapter\NotifyTemplateAdapter;
use core\communication\template\adapter\SmsTemplateAdapter;
use core\communication\template\adapter\WebhookTemplateAdapter;
use core\communication\template\contract\TemplateAdapterInterface;
use core\communication\template\exception\TemplateNotFoundException;

/**
 * 模板解析/渲染静态入口
 */
final class MessageTemplateFacade
{
    private static ?MessageTemplateResolver $resolver = null;

    public static function resolver(): MessageTemplateResolver
    {
        return self::$resolver ??= MessageTemplateResolver::instance();
    }

    public static function resolve(string $channel, ?string $code, array $options = []): ?MessageTemplate
    {
        return self::resolver()->resolve($channel, $code, $options);
    }

    /**
     * 渲染模板，返回渠道所需结构；未命中且非显式指定时返回 null
     *
     * @return array<string,mixed>|null
     */
    public static function render(string $channel, ?string $code, array $vars, array $options = []): ?array
    {
        $template = self::resolve($channel, $code, $options);
        $explicit = $code !== null
            || array_key_exists('template', $options)
            || array_key_exists('source', $options);

        if (!$template) {
            if ($explicit) {
                throw new TemplateNotFoundException(sprintf('消息模板未找到: channel=%s, code=%s', $channel, (string)($code ?? $options['template'] ?? '')));
            }
            return null;
        }

        return self::adapter($channel)->render($template, $vars, $options);
    }

    /** @return array<int,array<string,mixed>> */
    public static function registeredTemplates(): array
    {
        return self::resolver()->registeredTemplates();
    }

    public static function clearCache(): void
    {
        self::resolver()->clearCache();
    }

    private static function adapter(string $channel): TemplateAdapterInterface
    {
        return match ($channel) {
            'email'   => new EmailTemplateAdapter(),
            'sms'     => new SmsTemplateAdapter(),
            'system'  => new NotifyTemplateAdapter(),
            'webhook' => new WebhookTemplateAdapter(),
            default   => throw new \InvalidArgumentException('不支持的消息模板渠道: ' . $channel),
        };
    }
}
