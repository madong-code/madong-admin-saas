<?php
declare(strict_types=1);

namespace core\communication\template\provider;

use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\MessageTemplate;

/**
 * 内联模板：options 即模板内容，不查库、不注册、不缓存
 */
final class InlineTemplateProvider implements TemplateProviderInterface
{
    public function source(): string
    {
        return 'inline';
    }

    public function supports(string $channel, array $context): bool
    {
        return ($context['source'] ?? null) === 'inline';
    }

    public function find(string $channel, string $code, array $context): ?MessageTemplate
    {
        if (($context['source'] ?? null) !== 'inline') {
            return null;
        }
        if (!array_key_exists('template', $context)
            && !array_key_exists('subject', $context)
            && !array_key_exists('payload_template', $context)) {
            return null;
        }

        $body = $context['template'] ?? null;
        $data = [
            'channel' => $channel,
            'code'    => 'inline',
            'source'  => 'inline',
            'origin'  => 'inline',
            'managed' => false,
            'priority' => 0,
            'enabled' => true,
        ];

        if ($channel === 'sms') {
            $data['template_id'] = $body === null ? null : (string)$body;
        } elseif ($channel === 'webhook') {
            $payload = $context['payload_template'] ?? $body;
            $data['payload_template'] = is_array($payload)
                ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : (is_string($payload) ? $payload : null);
            $data['url'] = $context['url'] ?? null;
        } else {
            $data['content'] = $body === null ? null : (string)$body;
            $data['subject'] = $context['subject'] ?? $context['title'] ?? null;
            $data['title']   = $context['subject'] ?? $context['title'] ?? null;
        }

        return MessageTemplate::fromArray($data);
    }

    public function describe(): array
    {
        return ['source' => $this->source(), 'origin' => 'inline'];
    }

    public function cacheable(): bool
    {
        return false;
    }

    public function priority(): int
    {
        return 0;
    }
}
