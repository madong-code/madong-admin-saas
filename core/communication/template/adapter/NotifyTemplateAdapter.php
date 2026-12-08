<?php
declare(strict_types=1);

namespace core\communication\template\adapter;

use core\communication\template\contract\TemplateAdapterInterface;
use core\communication\template\MessageTemplate;
use core\communication\template\renderer\TemplateRenderer;
use core\communication\template\support\HtmlSanitizer;

final class NotifyTemplateAdapter implements TemplateAdapterInterface
{
    public function channel(): string
    {
        return 'system';
    }

    public function render(MessageTemplate $template, array $vars, array $context = []): array
    {
        $titleTemplate = $context['subject'] ?? $template->title ?? '';
        $content = (string)TemplateRenderer::render($template->content ?? '', $vars);

        return [
            'title'           => (string)TemplateRenderer::render((string)$titleTemplate, $vars),
            'content'         => (string)HtmlSanitizer::sanitize($content),
            'button_template' => TemplateRenderer::render($template->buttonTemplate, $vars),
            'url'             => TemplateRenderer::render($template->url, $vars),
            'uni_url'         => TemplateRenderer::render($template->uniUrl, $vars),
        ];
    }
}
