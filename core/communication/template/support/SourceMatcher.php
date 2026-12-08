<?php
declare(strict_types=1);

namespace core\communication\template\support;

/**
 * 模板来源匹配：支持精确、plugin:* 与 plugin:{name}.* 通配
 */
final class SourceMatcher
{
    public static function matches(?string $wanted, string $actual): bool
    {
        if ($wanted === null || $wanted === '' || $wanted === '*') {
            return true;
        }
        if ($wanted === 'plugin:*') {
            return str_starts_with($actual, 'plugin:');
        }
        if (str_ends_with($wanted, '.*')) {
            return str_starts_with($actual, substr($wanted, 0, -1));
        }
        return $wanted === $actual;
    }
}
