<?php
declare(strict_types=1);

namespace core\foundation\config;

/**
 * 匿名可访问的系统配置白名单。
 *
 * 公开配置接口（AllowAnonymous）只允许返回站点品牌与前台展示所需的分组、配置项和键，
 * 避免未认证请求读取 sys_config 中保存的 OSS / OAuth / 支付 / 邮件等凭据。
 * 已认证的管理员读取不经过此过滤器，保持原有完整配置返回。
 */
final class PublicConfigWhitelist
{
    /** 允许匿名读取的配置分组 */
    public const PUBLIC_GROUPS = ['default', 'platform', 'web'];

    /** 允许匿名读取的配置 code */
    public const PUBLIC_CODES = [
        'site_setting',
        'web_login_config',
        'web_site_setting',
        'web_search_config',
        'web_payment_config',
    ];

    /** 允许匿名读取的配置键（仅站点品牌与前台展示字段） */
    public const PUBLIC_KEYS = [
        'site_open',
        'site_url',
        'site_name',
        'site_logo',
        'site_keywords',
        'site_description',
        'site_copyright',
        'site_record_no',
        'site_icp_url',
        'site_network_security',
        'site_network_security_url',
        'is_username',
        'is_mobile',
        'is_auth_register',
        'is_bind_mobile',
        'is_wechat_scan',
        'is_third_party',
        'agreement_show',
        'keyword',
        'keyword_enabled',
        'is_wechat_enabled',
        'is_alipay_enabled',
        'upload_mode',
        'cdn_url',
        'static_url',
        'cdn_url_params',
        'is_private',
        'storage_prefix',
    ];

    /** 敏感键特征，作为白名单之外的二次兜底 */
    private const SENSITIVE_KEY_PATTERNS = [
        'secret',
        'password',
        'passwd',
        'token',
        'apikey',
        'api_key',
        'accesskey',
        'private_key',
        'credential',
        'aes_key',
        'sign_key',
    ];

    public static function isPublicGroup(string $groupCode): bool
    {
        return in_array($groupCode, self::PUBLIC_GROUPS, true);
    }

    public static function isPublicCode(string $code): bool
    {
        return in_array($code, self::PUBLIC_CODES, true);
    }

    public static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_KEY_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }
        return false;
    }

    public static function isPublicKey(string $key): bool
    {
        return in_array($key, self::PUBLIC_KEYS, true) && !self::isSensitiveKey($key);
    }

    /**
     * 递归过滤公开配置键：仅保留 PUBLIC_KEYS 中的键，其余一律丢弃。
     */
    public static function filterPublicKeys(array $config): array
    {
        $result = [];
        foreach ($config as $key => $value) {
            $name = (string) $key;
            if (!self::isPublicKey($name)) {
                continue;
            }
            if (is_array($value)) {
                $result[$key] = array_is_list($value)
                    ? array_map(static fn ($item) => is_array($item) ? self::filterPublicKeys($item) : $item, $value)
                    : self::filterPublicKeys($value);
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /**
     * 过滤「code => 配置内容」映射：仅保留公开 code 及其公开键。
     */
    public static function filterPublicConfigs(array $configs): array
    {
        $result = [];
        foreach ($configs as $code => $content) {
            if (!self::isPublicCode((string) $code)) {
                continue;
            }
            $result[$code] = is_array($content) ? self::filterPublicKeys($content) : $content;
        }
        return $result;
    }

    /**
     * 过滤「group_code => [code => 配置内容]」映射：仅保留公开分组、公开 code 与公开键。
     */
    public static function filterPublicGrouped(array $grouped): array
    {
        $result = [];
        foreach ($grouped as $groupCode => $configs) {
            if (!self::isPublicGroup((string) $groupCode) || !is_array($configs)) {
                continue;
            }
            $filtered = self::filterPublicConfigs($configs);
            if ($filtered !== []) {
                $result[$groupCode] = $filtered;
            }
        }
        return $result;
    }
}
