<?php
declare(strict_types=1);

namespace core\communication\template\adapter;

use core\communication\template\contract\TemplateAdapterInterface;
use core\communication\template\MessageTemplate;
use core\communication\template\renderer\TemplateRenderer;

final class WebhookTemplateAdapter implements TemplateAdapterInterface
{
    public function channel(): string
    {
        return 'webhook';
    }

    public function render(MessageTemplate $template, array $vars, array $context = []): array
    {
        $payloadTemplate = $context['payload_template'] ?? $template->payloadTemplate;
        $payload = $this->buildPayload($payloadTemplate, $vars);

        return [
            'url'     => (string)($context['url'] ?? $template->webhookUrl ?? ''),
            'payload' => $payload,
        ];
    }

    private function buildPayload(mixed $payloadTemplate, array $vars): array|string
    {
        if ($payloadTemplate === null || $payloadTemplate === '') {
            return TemplateRenderer::normalizeVars($vars);
        }

        if (is_string($payloadTemplate)) {
            $decoded = json_decode($payloadTemplate, true);
            if (!is_array($decoded)) {
                return (string)TemplateRenderer::render($payloadTemplate, $vars);
            }
            $payloadTemplate = $decoded;
        }
        if (!is_array($payloadTemplate)) {
            return [];
        }

        $result = [];
        foreach ($payloadTemplate as $key => $value) {
            $path = $this->parsePath((string)$key);
            $rendered = $this->renderValue($value, $vars);
            $this->setNested($result, $path, $rendered);
        }
        return $result;
    }

    private function renderValue(mixed $value, array $vars): mixed
    {
        if (is_string($value)) {
            return (string)TemplateRenderer::render($value, $vars);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = $this->renderValue($item, $vars);
            }
            return $result;
        }
        return $value;
    }

    /**
     * 点路径展开，\. 转义为字面点号
     */
    private function parsePath(string $key): array
    {
        $parts = preg_split('/(?<!\\\\)\./', $key) ?: [$key];
        return array_map(static fn (string $part) => str_replace('\\.', '.', $part), $parts);
    }

    private function setNested(array &$result, array $path, mixed $value): void
    {
        $current = &$result;
        foreach ($path as $index => $part) {
            $last = $index === count($path) - 1;
            if ($last) {
                $current[$part] = $value;
                break;
            }
            if (!isset($current[$part]) || !is_array($current[$part])) {
                $current[$part] = [];
            }
            $current = &$current[$part];
        }
    }
}
