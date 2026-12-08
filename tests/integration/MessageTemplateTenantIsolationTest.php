<?php
declare(strict_types=1);

use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\MessageTemplate;
use core\communication\template\MessageTemplateResolver;
use PHPUnit\Framework\TestCase;

/**
 * 消息模板内核多租户隔离回归测试（不依赖数据库）。
 *
 * 校验点：
 * 1. 调用方未传 tenant_id 时，解析器不会伪造租户上下文（single 模式下保持空）；
 * 2. 缓存键按 tenant_id 区分，不同租户的解析结果不会互相污染；
 * 3. 自定义 Provider 能收到 tenant_id，便于租户维度自行过滤。
 */
final class TenantAwareTestProvider implements TemplateProviderInterface
{
    public array $seenContexts = [];

    public function source(): string
    {
        return 'tenant_test';
    }

    public function supports(string $channel, array $context): bool
    {
        return ($context['source'] ?? null) === $this->source();
    }

    public function find(string $channel, string $code, array $context): ?MessageTemplate
    {
        $this->seenContexts[] = $context;
        return MessageTemplate::fromArray([
            'channel'  => $channel,
            'code'     => $code,
            'source'   => $this->source(),
            'origin'   => 'custom',
            'content'  => 'tenant=' . ($context['tenant_id'] ?? 'none'),
            'priority' => 100,
        ]);
    }

    public function describe(): array
    {
        return ['source' => $this->source()];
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

final class MessageTemplateTenantIsolationTest extends TestCase
{
    public function testCacheKeyIsolatesTenantsAndProviderReceivesTenantId(): void
    {
        $resolver = new MessageTemplateResolver();
        $provider = new TenantAwareTestProvider();
        $resolver->registerCustomProvider($provider);

        $tenantA = $resolver->resolve('system', 'welcome', [
            'source'    => 'tenant_test',
            'tenant_id' => 'tenant-a',
        ]);
        $tenantB = $resolver->resolve('system', 'welcome', [
            'source'    => 'tenant_test',
            'tenant_id' => 'tenant-b',
        ]);

        self::assertNotNull($tenantA);
        self::assertNotNull($tenantB);
        self::assertSame('tenant=tenant-a', $tenantA->content);
        self::assertSame('tenant=tenant-b', $tenantB->content);
        self::assertCount(2, $provider->seenContexts);

        // 同租户重复解析走缓存，不再调用 Provider
        $again = $resolver->resolve('system', 'welcome', [
            'source'    => 'tenant_test',
            'tenant_id' => 'tenant-a',
        ]);
        self::assertSame($tenantA->content, $again->content);
        self::assertCount(2, $provider->seenContexts);
    }

    public function testDatabaseProviderUsesTenantScope(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2)
            . '/core/communication/template/provider/DatabaseTemplateProvider.php');

        // 标准版直接 withoutGlobalScopes() 会跨租户读取，多租户版本必须移除
        self::assertStringNotContainsString('withoutGlobalScopes', $source);
        self::assertStringContainsString('Template::query()', $source);
    }

    public function testResolverAutoInjectsTenantContext(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2)
            . '/core/communication/template/MessageTemplateResolver.php');

        self::assertStringContainsString('TenantContext::getTenantId()', $source);
        self::assertStringContainsString("\$context['tenant_id'] ?? ''", $source);
    }
}
