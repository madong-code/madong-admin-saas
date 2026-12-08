<?php
declare(strict_types=1);

namespace core\communication\template\provider;

use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\MessageTemplate;

/**
 * 插件自定义 Provider 注册表
 */
final class CustomProviderRegistry implements TemplateProviderInterface
{
    /** @var array<string,TemplateProviderInterface> */
    private array $providers = [];

    private ?TemplateProviderInterface $lastMatchedProvider = null;

    /** @param TemplateProviderInterface|class-string $provider */
    public function register(TemplateProviderInterface|string $provider): TemplateProviderInterface
    {
        if (is_string($provider)) {
            $provider = new $provider();
        }
        if (!$provider instanceof TemplateProviderInterface) {
            throw new \InvalidArgumentException('自定义模板 Provider 必须实现 TemplateProviderInterface');
        }
        $source = $provider->source();
        if ($source === '' || isset($this->providers[$source])) {
            throw new \InvalidArgumentException('模板来源重复注册: ' . $source);
        }
        $this->providers[$source] = $provider;
        return $provider;
    }

    public function has(string $source): bool
    {
        return isset($this->providers[$source]);
    }

    public function lastMatchedProvider(): ?TemplateProviderInterface
    {
        return $this->lastMatchedProvider;
    }

    public function source(): string
    {
        return 'custom';
    }

    public function supports(string $channel, array $context): bool
    {
        return $this->providers !== [];
    }

    public function find(string $channel, string $code, array $context): ?MessageTemplate
    {
        $this->lastMatchedProvider = null;
        $candidates = array_values($this->providers);
        usort($candidates, fn (TemplateProviderInterface $a, TemplateProviderInterface $b) => $a->priority() <=> $b->priority());
        foreach ($candidates as $provider) {
            if (!$provider->supports($channel, $context)) {
                continue;
            }
            $template = $provider->find($channel, $code, $context);
            if ($template) {
                $this->lastMatchedProvider = $provider;
                return $template;
            }
        }
        return null;
    }

    /** @return MessageTemplate[] */
    public function all(): array
    {
        $templates = [];
        foreach ($this->providers as $provider) {
            if (!method_exists($provider, 'all')) {
                continue;
            }
            foreach ($provider->all() as $template) {
                if ($template instanceof MessageTemplate) {
                    $templates[] = $template;
                }
            }
        }
        return $templates;
    }

    public function describe(): array
    {
        return ['source' => $this->source(), 'providers' => array_keys($this->providers)];
    }

    public function cacheable(): bool
    {
        return true;
    }

    public function priority(): int
    {
        return 50;
    }
}
