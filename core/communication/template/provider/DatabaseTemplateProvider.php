<?php
declare(strict_types=1);

namespace core\communication\template\provider;

use app\model\content\message\Definition;
use app\model\content\message\Template;
use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\MessageTemplate;
use core\communication\template\support\SourceMatcher;
use core\infrastructure\logger\Logger;

/**
 * 数据库模板：sys_message_template 中所有来源
 */
final class DatabaseTemplateProvider implements TemplateProviderInterface
{
    public function source(): string
    {
        return 'database';
    }

    public function supports(string $channel, array $context): bool
    {
        return ($context['source'] ?? null) !== 'inline';
    }

    public function find(string $channel, string $code, array $context): ?MessageTemplate
    {
        try {
            return $this->findInternal($channel, $code, $context);
        } catch (\Throwable $e) {
            // 无数据库连接的单元/CLI 场景下降级为未命中，不影响其他 Provider
            Logger::debug('数据库模板 Provider 查询失败', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function findInternal(string $channel, string $code, array $context): ?MessageTemplate
    {
        $wanted = $context['source'] ?? null;
        $query = Template::query()
            ->where('type', $channel)
            ->where('enabled', 1);
        if ($code !== '') {
            $query->where('key', $code);
        }

        /** @var Template|null $model */
        $model = $query->get()->first(
            fn (Template $item) => SourceMatcher::matches($wanted, (string)($item->source ?? 'user'))
        );

        if (!$model && $code === '' && !empty($context['definition_key'])) {
            $definition = Definition::query()
                ->where('key', $context['definition_key'])
                ->where('enabled', 1)
                ->first();
            if ($definition) {
                $model = Template::query()
                    ->whereHas('definitions', fn ($q) => $q->where('definition_id', $definition->id))
                    ->where('type', $channel)
                    ->where('enabled', 1)
                    ->get()
                    ->first(fn (Template $item) => SourceMatcher::matches($wanted, (string)($item->source ?? 'user')));
            }
        }

        if (!$model || $model->enabled != 1) {
            return null;
        }

        $data = $model->toArray();
        $data['channel'] = $channel;
        $data['code']    = (string)($model->key ?? $code);
        $data['source']  = (string)($model->source ?? 'user');
        $data['managed'] = $data['source'] === 'user';
        $data['origin']  = 'database';

        return MessageTemplate::fromArray($data);
    }

    /** @return MessageTemplate[] */
    public function all(): array
    {
        try {
            return Template::query()
                ->where('enabled', 1)
                ->get()
                ->map(function (Template $item): MessageTemplate {
                    $data = $item->toArray();
                    $data['channel'] = (string)($item->type ?? 'system');
                    $data['code'] = (string)($item->key ?? '');
                    $data['source'] = (string)($item->source ?? 'user');
                    $data['managed'] = $data['source'] === 'user';
                    $data['origin'] = 'database';
                    return MessageTemplate::fromArray($data);
                })
                ->all();
        } catch (\Throwable $e) {
            Logger::debug('数据库模板 Provider 列举失败', ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function describe(): array
    {
        return ['source' => $this->source(), 'table' => 'sys_message_template'];
    }

    public function cacheable(): bool
    {
        return true;
    }

    public function priority(): int
    {
        return 20;
    }
}
