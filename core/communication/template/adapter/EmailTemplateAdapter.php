<?php
declare(strict_types=1);

namespace core\communication\template\adapter;

use core\communication\template\contract\TemplateAdapterInterface;
use core\communication\template\MessageTemplate;
use core\communication\template\renderer\TemplateRenderer;

final class EmailTemplateAdapter implements TemplateAdapterInterface
{
    public function channel(): string
    {
        return 'email';
    }

    public function render(MessageTemplate $template, array $vars, array $context = []): array
    {
        $subjectTemplate = $context['subject'] ?? $template->subject ?? $template->title ?? '';
        return [
            'subject' => (string)TemplateRenderer::renderHtml((string)$subjectTemplate, $vars),
            'content' => (string)TemplateRenderer::renderHtml($template->content ?? '', $vars),
        ];
    }
}
