<?php
declare(strict_types=1);

namespace core\communication\template\provider;

use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\MessageTemplate;
use core\communication\template\support\SourceMatcher;

/**
 * 事件注册的手写模板（框架/插件静态声明）
 */
final class EventTemplateProvider implements TemplateProviderInterface
{
    /** @var MessageTemplate[] */
    private array $templates = [];

    public function add(MessageTemplate|array $template): void
    {
        $item = $template instanceof MessageTemplate ? $template : MessageTemplate::fromArray($template);
        $this->templates[$item->channel . '|' . $item->source . '|' . $item->code] = $item;
    }

    public function all(): array
    {
        return array_values($this->templates);
    }

    public function source(): string
    {
        return 'event';
    }

    public function supports(string $channel, array $context): bool
    {
        return true;
    }

    public function find(string $channel, string $code, array $context): ?MessageTemplate
    {
        $wanted        = $context['source'] ?? null;
        $wantedGateway = $context['gateway'] ?? null;
        $matches       = [];
        foreach ($this->templates as $template) {
            if ($template->channel !== $channel || !$template->enabled || $template->code !== $code) {
                continue;
            }
            if (!SourceMatcher::matches($wanted, $template->source)) {
                continue;
            }
            $templateGateway = $template->extra['gateway'] ?? null;
            if ($templateGateway !== null && $templateGateway !== $wantedGateway) {
                continue;
            }
            $matches[] = $template;
        }
        if (!$matches) {
            return null;
        }

        usort($matches, fn (MessageTemplate $a, MessageTemplate $b) => $a->priority <=> $b->priority);
        return $matches[0];
    }

    public function describe(): array
    {
        return ['source' => $this->source(), 'count' => count($this->templates)];
    }

    public function cacheable(): bool
    {
        return true;
    }

    public function priority(): int
    {
        return 10;
    }
}
