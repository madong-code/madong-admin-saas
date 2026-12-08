<?php
declare(strict_types=1);

namespace core\communication\template;

use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\provider\CustomProviderRegistry;
use core\communication\template\provider\DatabaseTemplateProvider;
use core\communication\template\provider\EventTemplateProvider;
use core\communication\template\provider\InlineTemplateProvider;
use core\communication\template\provider\OperatorTemplateProvider;
use core\communication\template\support\SourceMatcher;
use core\infrastructure\logger\Logger;

/**
 * 统一模板解析器
 */
final class MessageTemplateResolver
{
    private const ALLOWED_CONTEXT = [
        'template', 'source', 'subject', 'title', 'gateway',
        'definition_key', 'scene', 'tenant_id', 'url', 'payload_template',
    ];

    private static ?self $instance = null;

    private bool $booted = false;

    /** @var TemplateProviderInterface[] */
    private array $providers = [];

    private array $cache = [];

    private EventTemplateProvider $eventProvider;

    private DatabaseTemplateProvider $databaseProvider;

    private CustomProviderRegistry $customRegistry;

    public function __construct()
    {
        $this->eventProvider    = new EventTemplateProvider();
        $this->databaseProvider = new DatabaseTemplateProvider();
        $this->customRegistry   = new CustomProviderRegistry();
        $this->providers        = [
            new InlineTemplateProvider(),
            $this->eventProvider,
            $this->databaseProvider,
            $this->customRegistry,
            new OperatorTemplateProvider(),
        ];
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * 首次解析时派发注册事件，收集框架/插件模板与 Provider
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        $event = new event\MessageTemplateRegisterEvent();
        $event->dispatch();

        foreach ($event->getTemplates() as $template) {
            $this->eventProvider->add($template);
        }
        foreach ($event->getProviders() as $provider) {
            try {
                $this->registerCustomProvider($provider);
            } catch (\Throwable $e) {
                Logger::error('注册消息模板 Provider 失败', [
                    'error' => $e->getMessage(),
                    'provider' => is_object($provider) ? $provider::class : (string)$provider,
                ]);
            }
        }
    }

    /**
     * 列举已进入解析器的模板（事件插件、数据库、自定义 Provider）。
     * 供后台“自定义模板”模式选择，inline 不属于可列举模板。
     *
     * @return array<int,array<string,mixed>>
     */
    public function registeredTemplates(): array
    {
        $this->boot();

        $items = [];
        $providers = [$this->eventProvider, $this->databaseProvider, $this->customRegistry];
        foreach ($providers as $provider) {
            if (!method_exists($provider, 'all')) {
                continue;
            }
            foreach ($provider->all() as $template) {
                if (!$template instanceof MessageTemplate || !$template->enabled) {
                    continue;
                }
                $data = $template->toArray();
                $key = $data['source'] . '|' . $data['channel'] . '|' . $data['code'];
                $items[$key] = [
                    'source'  => $data['source'],
                    'type'    => $data['channel'],
                    'key'     => $data['code'],
                    'title'   => $data['title'] ?: $data['code'],
                    'origin'  => $data['origin'],
                    'managed' => $data['managed'],
                    'value'   => $key,
                    'label'   => sprintf('%s / %s / %s', $data['source'], $data['channel'], $data['title'] ?: $data['code']),
                ];
            }
        }

        return array_values($items);
    }

    /** 供框架/插件初始化与测试直接注册静态模板 */
    public function registerTemplate(MessageTemplate|array $template): void
    {
        $this->boot();
        $this->eventProvider->add($template);
        $this->clearCache();
    }

    public function registerCustomProvider(TemplateProviderInterface|string $provider): TemplateProviderInterface
    {
        $instance = $this->customRegistry->register($provider);
        if (in_array($instance->source(), ['inline', 'database', 'event', 'operator', 'custom', 'user', 'system'], true)) {
            throw new \InvalidArgumentException('模板来源为内置保留字，不能注册自定义 Provider: ' . $instance->source());
        }
        return $instance;
    }

    public function resolve(string $channel, ?string $code, array $context = []): ?MessageTemplate
    {
        $this->boot();
        $context = $this->normalizeContext($context);
        $codes   = $this->candidateCodes($channel, $code, $context);

        foreach ($codes as $candidate) {
            foreach ($this->sourceCandidates($channel, $context) as $source) {
                $attempt = $context;
                $attempt['source'] = $source;
                $template = $this->findOne($channel, $candidate, $attempt, $context);
                if ($template) {
                    return $template;
                }
            }
        }

        return null;
    }

    /**
     * 内部诊断入口，不接入任何后台路由
     */
    public function inspect(string $channel, ?string $code, array $context = []): array
    {
        $normalized = $this->normalizeContext($context);
        $template   = $this->resolve($channel, $code, $normalized);
        return [
            'template' => $template?->toArray(),
            'codes'    => $this->candidateCodes($channel, $code, $normalized),
            'sources'  => $this->sourceCandidates($channel, $normalized),
            'providers'=> array_map(fn ($p) => $p->describe(), $this->providers),
        ];
    }

    public function clearCache(): void
    {
        $this->cache = [];
    }

    public static function clearAll(): void
    {
        if (self::$instance) {
            self::$instance->clearCache();
        }
    }

    private function findOne(string $channel, string $code, array $attempt, array $original): ?MessageTemplate
    {
        $cacheKey = $this->cacheKey($channel, $code, $attempt);
        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        foreach ($this->providers as $provider) {
            // inline 只能是调用方显式指定的来源；默认优先级中的 inline 仅作为占位，不允许误把 code 当正文
            if ($provider instanceof InlineTemplateProvider && ($original['source'] ?? null) !== 'inline') {
                continue;
            }
            if (!$provider->supports($channel, $attempt)) {
                continue;
            }
            $template = $provider->find($channel, $code, $attempt);
            if (!$template || !$template->enabled) {
                continue;
            }
            if ($template->channel !== $channel) {
                Logger::warning('消息模板渠道不匹配', [
                    'expected' => $channel,
                    'actual'   => $template->channel,
                    'code'     => $code,
                    'source'   => $template->source,
                ]);
                continue;
            }
            if (!SourceMatcher::matches($attempt['source'] ?? null, $template->source)) {
                Logger::warning('消息模板来源不匹配', [
                    'expected' => $attempt['source'] ?? null,
                    'actual'   => $template->source,
                    'code'     => $code,
                ]);
                continue;
            }

            $template = $this->applyOverrides($template, $channel, $original);
            $hitProvider = $provider;
            if ($provider instanceof CustomProviderRegistry && $provider->lastMatchedProvider()) {
                $hitProvider = $provider->lastMatchedProvider();
            }
            if ($hitProvider?->cacheable()) {
                $this->cache[$cacheKey] = $template;
            }
            Logger::debug('消息模板命中', [
                'channel'  => $channel,
                'code'     => $code,
                'source'   => $template->source,
                'provider' => $hitProvider?->source(),
            ]);
            return $template;
        }

        return null;
    }

    private function applyOverrides(MessageTemplate $template, string $channel, array $context): MessageTemplate
    {
        $overrides = [];
        if (in_array($channel, ['email', 'system'], true) && isset($context['subject'])) {
            $overrides['subject'] = $context['subject'];
            if ($channel === 'system') {
                $overrides['title'] = $context['subject'];
            }
        }
        if ($channel === 'webhook') {
            if (array_key_exists('payload_template', $context)) {
                $overrides['payload_template'] = $context['payload_template'];
            }
            if (array_key_exists('url', $context)) {
                $overrides['webhook_url'] = $context['url'];
            }
        }
        return $overrides ? $template->with($overrides) : $template;
    }

    private function normalizeContext(array $context): array
    {
        $result = [];
        foreach ($context as $key => $value) {
            if (!in_array($key, self::ALLOWED_CONTEXT, true)) {
                Logger::debug('消息模板 options 含未知字段，已忽略', ['field' => $key]);
                continue;
            }
            $result[$key] = $value;
        }
        // 兼容历史 sendWithTemplate 的 title 参数
        if (!isset($result['subject']) && isset($result['title'])) {
            $result['subject'] = $result['title'];
        }

        // 多租户：未显式指定租户时自动取当前上下文，保证缓存键与 Provider 过滤都按租户隔离。
        if (empty($result['tenant_id']) && class_exists(\core\business\tenant\context\TenantContext::class)
            && !\core\business\tenant\context\TenantContext::isSingleMode()) {
            $tenantId = \core\business\tenant\context\TenantContext::getTenantId();
            if ($tenantId !== null) {
                $result['tenant_id'] = (string) $tenantId;
            }
        }
        return $result;
    }

    private function candidateCodes(string $channel, ?string $code, array $context): array
    {
        if (($context['source'] ?? null) === 'inline') {
            return ['inline'];
        }
        if ($code !== null && $code !== '') {
            return [$code];
        }
        if (!empty($context['template'])) {
            return [(string)$context['template']];
        }

        $candidates = [];
        if (!empty($context['definition_key'])) {
            $candidates[] = (string)$context['definition_key'];
        }
        if (!empty($context['scene'])) {
            $candidates[] = $channel . '.' . $context['scene'];
            $candidates[] = (string)$context['scene'];
        }
        $default = config('core.communication.template.defaults.' . $channel);
        if ($default) {
            $candidates[] = (string)$default;
        }
        return array_values(array_unique($candidates));
    }

    private function sourceCandidates(string $channel, array $context): array
    {
        if (!empty($context['source'])) {
            return [(string)$context['source']];
        }
        $config = (array)config('core.communication.template.priority', []);
        return $config[$channel] ?? $config['default'] ?? ['inline', 'user', 'plugin:*', 'system', 'operator'];
    }

    private function cacheKey(string $channel, string $code, array $context): string
    {
        $parts = [
            $channel,
            $code,
            $context['source'] ?? '',
            $context['gateway'] ?? '',
            $context['definition_key'] ?? '',
            $context['scene'] ?? '',
            $context['tenant_id'] ?? '',
            $context['subject'] ?? '',
            $context['url'] ?? '',
            is_array($context['payload_template'] ?? null)
                ? md5(json_encode($context['payload_template'], JSON_UNESCAPED_UNICODE))
                : (string)($context['payload_template'] ?? ''),
        ];
        return implode('|', $parts);
    }
}
