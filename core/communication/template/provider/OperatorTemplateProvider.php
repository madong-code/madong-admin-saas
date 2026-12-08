<?php
declare(strict_types=1);

namespace core\communication\template\provider;

use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\MessageTemplate;

/**
 * 运营商模板：按渠道/网关从配置读取外部模板码
 */
final class OperatorTemplateProvider implements TemplateProviderInterface
{
    public function source(): string
    {
        return 'operator';
    }

    public function supports(string $channel, array $context): bool
    {
        return ($context['source'] ?? null) === 'operator';
    }

    public function find(string $channel, string $code, array $context): ?MessageTemplate
    {
        if (($context['source'] ?? null) !== 'operator' || $code === '') {
            return null;
        }

        $gateways = (array)config('core.communication.template.gateways', []);
        $wantedGateway = $context['gateway'] ?? null;
        foreach ($gateways as $gateway => $templates) {
            if ($wantedGateway && $gateway !== $wantedGateway) {
                continue;
            }
            if (!isset($templates[$code]) || !is_array($templates[$code])) {
                continue;
            }
            $config = $templates[$code];
            return MessageTemplate::fromArray([
                'channel'     => $channel,
                'code'        => $code,
                'source'      => 'operator',
                'origin'      => 'operator',
                'managed'     => false,
                'priority'    => 100,
                'title'       => $config['subject'] ?? null,
                'subject'     => $config['subject'] ?? null,
                'content'     => $config['content'] ?? null,
                'template_id' => $config['template_id'] ?? $code,
                'extra'       => ['gateway' => $gateway],
            ]);
        }

        return null;
    }

    public function describe(): array
    {
        return ['source' => $this->source(), 'gateways' => array_keys((array)config('core.communication.template.gateways', []))];
    }

    public function cacheable(): bool
    {
        return true;
    }

    public function priority(): int
    {
        return 100;
    }
}
