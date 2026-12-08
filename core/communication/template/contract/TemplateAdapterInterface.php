<?php
declare(strict_types=1);

namespace core\communication\template\contract;

use core\communication\template\MessageTemplate;

/**
 * 渠道适配契约：把统一 DTO 渲染成渠道所需结构
 */
interface TemplateAdapterInterface
{
    public function channel(): string;

    /** @return array<string,mixed> */
    public function render(MessageTemplate $template, array $vars, array $context = []): array;
}
