<?php
declare(strict_types=1);

namespace core\communication\template\renderer;

use core\infrastructure\logger\Logger;

/**
 * 统一变量渲染器
 *
 * 占位符语法固定为 {var}；变量键可写 var 或 {var}。
 * 缺失变量保持原样并记录 warning，保持历史 strtr 行为。
 */
final class TemplateRenderer
{
    /** @var array<string,bool> 同请求内避免重复告警 */
    private static array $warned = [];

    public static function normalizeVars(array $vars): array
    {
        $normalized = [];
        foreach ($vars as $key => $value) {
            $key = (string)$key;
            if ($key === '') {
                continue;
            }
            $normalized[str_starts_with($key, '{') && str_ends_with($key, '}') ? $key : '{' . $key . '}'] = self::stringify($value);
        }
        return $normalized;
    }

    /**
     * 短信网关 data：键名为裸变量名，兼容传入 {var} 的调用方
     */
    public static function gatewayVars(array $vars): array
    {
        $result = [];
        foreach ($vars as $key => $value) {
            $key = (string)$key;
            if ($key === '') {
                continue;
            }
            if (str_starts_with($key, '{') && str_ends_with($key, '}')) {
                $key = substr($key, 1, -1);
            }
            $result[$key] = self::stringify($value);
        }
        return $result;
    }

    public static function render(?string $template, array $vars): ?string
    {
        if ($template === null || $template === '') {
            return $template;
        }

        $normalized = self::normalizeVars($vars);
        preg_match_all('/\{([A-Za-z0-9_.-]+)\}/', $template, $matches);
        foreach (array_unique($matches[1] ?? []) as $name) {
            if (!array_key_exists('{' . $name . '}', $normalized)) {
                $key = $name . '|' . md5($template);
                if (!isset(self::$warned[$key])) {
                    self::$warned[$key] = true;
                    Logger::warning('消息模板变量缺失，占位符将原样保留', ['variable' => $name]);
                }
            }
        }

        return strtr($template, $normalized);
    }

    /**
     * HTML 正文渲染：变量默认转义，raw_ 前缀显式放行
     */
    public static function renderHtml(?string $template, array $vars): ?string
    {
        if ($template === null || $template === '') {
            return $template;
        }

        $htmlVars = [];
        foreach ($vars as $key => $value) {
            $key = (string)$key;
            if ($key === '') {
                continue;
            }
            $raw = str_starts_with($key, 'raw_');
            $placeholder = str_starts_with($key, '{') && str_ends_with($key, '}') ? $key : '{' . $key . '}';
            $text = self::stringify($value);
            $htmlVars[$placeholder] = $raw
                ? $text
                : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return strtr($template, $htmlVars);
    }

    private static function stringify(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return (string)$value;
    }
}
