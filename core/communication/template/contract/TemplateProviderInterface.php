<?php
declare(strict_types=1);

namespace core\communication\template\contract;

use core\communication\template\MessageTemplate;

/**
 * 模板来源 Provider 契约
 */
interface TemplateProviderInterface
{
    /** 来源标识，用于日志/诊断/注册表去重 */
    public function source(): string;

    /** 是否支持当前渠道与上下文 */
    public function supports(string $channel, array $context): bool;

    /** 查找模板，未找到返回 null */
    public function find(string $channel, string $code, array $context): ?MessageTemplate;

    /** 仅用于日志/测试诊断，不暴露后台接口 */
    public function describe(): array;

    /** 解析结果是否可缓存 */
    public function cacheable(): bool;

    /** 同来源冲突时优先级，数值小者优先 */
    public function priority(): int;
}
