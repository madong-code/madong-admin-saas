<?php
declare(strict_types=1);

namespace core\communication\template\adapter;

use core\communication\template\contract\TemplateAdapterInterface;
use core\communication\template\MessageTemplate;
use core\communication\template\renderer\TemplateRenderer;

final class SmsTemplateAdapter implements TemplateAdapterInterface
{
    public function channel(): string
    {
        return 'sms';
    }

    public function render(MessageTemplate $template, array $vars, array $context = []): array
    {
        return [
            'template_id' => (string)($template->templateId ?? $template->code ?? ''),
            'data'        => TemplateRenderer::gatewayVars($vars),
            'gateway'     => $context['gateway'] ?? ($template->extra['gateway'] ?? null),
        ];
    }
}
