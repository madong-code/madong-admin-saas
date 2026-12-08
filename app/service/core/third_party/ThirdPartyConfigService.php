<?php
declare(strict_types=1);

/**
 * 第三方登录配置读取服务。
 *
 * 运行时权威：后台保存的 sys_config/web_third_party_config。
 * 配置分两层：platforms 保存 OAuth 凭据与默认展示值；render_scenes 保存各展示场景的按钮渲染配置。
 * 旧配置（平台级平铺字段 + default_mode）会在读取时自动迁移到 render_scenes。
 */

namespace app\service\core\third_party;

use app\enum\member\ThirdPartyPlatform;
use app\service\api\system\ConfigService;
use core\foundation\base\BaseService;

class ThirdPartyConfigService extends BaseService
{
    public const CONFIG_CODE = 'web_third_party_config';
    public const GROUP_CODE  = 'default';
    public const LOGIN_CONFIG_CODE = 'web_login_config';

    public const SCENE_WEB_LOGIN   = 'web_login';
    public const SCENE_MEMBER_BIND = 'member_bind';

    public const BIND_MODE_QR       = 'qr';
    public const BIND_MODE_REDIRECT = 'redirect';

    public const REGISTER_VERIFY_EMAIL  = 'email';
    public const REGISTER_VERIFY_MOBILE = 'mobile';

    private const BUILTIN_SCENES = [
        self::SCENE_WEB_LOGIN   => '登录弹窗',
        self::SCENE_MEMBER_BIND => '会员中心绑定',
    ];

    private const PLATFORM_FIELDS = [
        'enabled', 'app_id', 'app_secret', 'redirect_uri', 'token', 'aes_key',
        'title', 'icon', 'color', 'sort', 'web_display',
    ];
    private const INT_FIELDS = ['enabled', 'sort', 'web_display'];

    public function __construct(protected ConfigService $configService)
    {
    }

    /**
     * webman 为多进程模型，直接读数据库，无需进程内缓存。
     */
    public static function clearCache(): void
    {
    }

    public static function isValidSceneCode(string $code): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}$/', $code) === 1;
    }

    public static function isBuiltinScene(string $code): bool
    {
        return array_key_exists($code, self::BUILTIN_SCENES);
    }

    /**
     * 平台绑定方式：仅微信开放平台支持标准扫码绑定，其余平台走 OAuth 跳转。
     * 所有后台展示场景共用同一绑定能力，避免不同场景配置漂移。
     */
    public static function bindMode(ThirdPartyPlatform $platform): string
    {
        return $platform === ThirdPartyPlatform::WECHAT
            ? self::BIND_MODE_QR
            : self::BIND_MODE_REDIRECT;
    }

    public static function builtinScenes(): array
    {
        return self::BUILTIN_SCENES;
    }

    /**
     * 归一化后的持久化配置（platforms + render_scenes），不含 env 兜底。
     */
    public function stored(): array
    {
        try {
            $saved = $this->configService->config(self::CONFIG_CODE, [], ['group_code' => self::GROUP_CODE]);
        } catch (\Throwable) {
            $saved = [];
        }
        $saved = is_array($saved) ? $saved : [];

        $platforms = isset($saved['platforms']) && is_array($saved['platforms'])
            ? $saved['platforms']
            : [];

        // 旧配置：平台字段平铺在根节点
        if (!array_key_exists('platforms', $saved)) {
            foreach (ThirdPartyPlatform::cases() as $case) {
                $key = $case->key();
                if (isset($saved[$key]) && is_array($saved[$key])) {
                    $platforms[$key] = $saved[$key];
                }
            }
        }

        $scenes = isset($saved['render_scenes']) && is_array($saved['render_scenes'])
            ? $saved['render_scenes']
            : [];

        return [
            'platforms'             => $platforms,
            'register_verify_method' => $this->normalizeRegisterVerifyMethod($saved['register_verify_method'] ?? null),
            'render_scenes'         => $scenes === []
                ? $this->legacyScenes($platforms)
                : $this->normalizeScenes($scenes, $platforms),
        ];
    }

    /**
     * 第三方新用户注册验证方式（默认邮箱）
     */
    public function registerVerifyMethod(?array $stored = null): string
    {
        $stored ??= $this->stored();
        return $this->normalizeRegisterVerifyMethod($stored['register_verify_method'] ?? null);
    }

    private function normalizeRegisterVerifyMethod(mixed $value): string
    {
        return $value === self::REGISTER_VERIFY_MOBILE
            ? self::REGISTER_VERIFY_MOBILE
            : self::REGISTER_VERIFY_EMAIL;
    }

    /**
     * 全部平台有效配置（含密钥，仅服务端内部使用）
     */
    public function all(): array
    {
        $stored = $this->stored();
        $result = [];

        foreach (ThirdPartyPlatform::cases() as $case) {
            $result[$case->key()] = $this->effectivePlatform(
                $case,
                $stored['platforms'][$case->key()] ?? []
            );
        }

        return $result;
    }

    /**
     * 取单个平台配置
     *
     * @param ThirdPartyPlatform|int|string $platform 枚举、枚举值或配置键名
     */
    public function get(ThirdPartyPlatform|int|string $platform): array
    {
        $case = $this->resolvePlatform($platform);
        return $case ? ($this->all()[$case->key()] ?? []) : [];
    }

    /**
     * 平台是否可用于登录/绑定；传入 render_scene 时同时校验场景内按钮是否启用。
     */
    public function isEnabled(
        ThirdPartyPlatform|int|string $platform,
        ?string $renderScene = null
    ): bool {
        $case = $this->resolvePlatform($platform);
        if (!$case || !$this->globalEnabled()) {
            return false;
        }

        $config = $this->get($case);
        if (($config['enabled'] ?? 0) !== 1 || $config['app_id'] === '' || $config['app_secret'] === '') {
            return false;
        }

        if ($renderScene !== null) {
            $item = $this->sceneItems($renderScene)[$case->key()] ?? null;
            if (!$item || ($item['enabled'] ?? 0) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * 指定展示场景的可用平台列表（不含任何密钥）
     */
    public function providers(string $renderScene = self::SCENE_WEB_LOGIN): array
    {
        if (!$this->globalEnabled()) {
            return [];
        }

        $stored = $this->stored();
        $scene  = $this->renderScenes($stored)[$renderScene] ?? null;
        if (!$scene || (int) ($scene['enabled'] ?? 0) !== 1) {
            return [];
        }

        $providers = [];
        foreach ($scene['items'] as $key => $item) {
            $case = ThirdPartyPlatform::fromKey((string) $key);
            if (!$case || (int) ($item['enabled'] ?? 0) !== 1) {
                continue;
            }

            $config     = $this->effectivePlatform($case, $stored['platforms'][$key] ?? []);
            $enabled    = (int) ($config['enabled'] ?? 0) === 1;
            $configured = ($config['app_id'] ?? '') !== '' && ($config['app_secret'] ?? '') !== '';

            $providers[] = array_merge([
                'platform'     => $case->value,
                'name'         => $case->text(),
                'type'         => $case->key(),
                'enabled'      => $enabled ? 1 : 0,
                'configured'   => $configured ? 1 : 0,
                'available'    => ($enabled && $configured) ? 1 : 0,
                'bind_mode'    => self::bindMode($case),
                'render_scene' => $renderScene,
            ], $this->sceneDisplay($item));
        }

        usort($providers, static function (array $a, array $b): int {
            return [$a['sort'], $a['platform']] <=> [$b['sort'], $b['platform']];
        });

        return $providers;
    }

    /**
     * 全部展示场景（含按钮项，不含密钥）
     */
    public function renderScenes(?array $stored = null): array
    {
        $stored ??= $this->stored();
        $scenes = $this->normalizeScenes($stored['render_scenes'] ?? [], $stored['platforms'] ?? []);

        foreach (self::BUILTIN_SCENES as $code => $name) {
            if (!isset($scenes[$code])) {
                $scenes[$code] = $this->builtinScene($code, $name, $stored['platforms'] ?? []);
            }
        }

        return $scenes;
    }

    public function sceneItems(string $renderScene, ?array $scenes = null): array
    {
        $scenes ??= $this->renderScenes();
        return $scenes[$renderScene]['items'] ?? [];
    }

    public function isSceneEnabled(string $renderScene): bool
    {
        $scene = $this->renderScenes()[$renderScene] ?? null;
        return $scene !== null && (int) ($scene['enabled'] ?? 0) === 1;
    }

    /**
     * 场景是否允许发起第三方绑定。后台所有场景默认支持，可按需单独关闭。
     */
    public function isSceneBindable(string $renderScene): bool
    {
        $scene = $this->renderScenes()[$renderScene] ?? null;
        return $scene !== null
            && (int) ($scene['enabled'] ?? 0) === 1
            && (int) ($scene['support_bind'] ?? 1) === 1;
    }

    /**
     * 平台默认展示配置（兼容旧调用）
     */
    public function display(ThirdPartyPlatform $case, array $config = []): array
    {
        $config = $config !== [] ? $config : $this->get($case);
        return $this->sceneDisplay([
            'title'   => $config['title'] ?? '',
            'icon'    => $config['icon'] ?? '',
            'color'   => $config['color'] ?? '',
            'sort'    => $config['sort'] ?? $case->sort(),
            'visible' => $config['web_display'] ?? $case->webDisplay(),
        ], $case);
    }

    /**
     * 指定场景的展示配置
     */
    public function displayForScene(ThirdPartyPlatform $case, string $renderScene): array
    {
        $item = $this->sceneItems($renderScene)[$case->key()] ?? null;
        if (!$item) {
            return array_merge($this->display($case), ['render_scene' => $renderScene]);
        }
        return array_merge($this->sceneDisplay($item, $case), ['render_scene' => $renderScene]);
    }

    /**
     * web 前台是否允许第三方登录
     */
    public function globalEnabled(): bool
    {
        try {
            $login = $this->configService->config(self::LOGIN_CONFIG_CODE, [], ['group_code' => self::GROUP_CODE]);
        } catch (\Throwable) {
            return false;
        }
        return is_array($login) && (int) ($login['is_third_party'] ?? 0) === 1;
    }

    private function effectivePlatform(ThirdPartyPlatform $case, array $stored): array
    {
        $env    = $this->envDefaults($case);
        $merged = ['platform' => $case->value, 'name' => $case->text()];

        foreach (self::PLATFORM_FIELDS as $field) {
            $storedValue = $stored[$field] ?? null;
            if (in_array($field, self::INT_FIELDS, true)) {
                $value = array_key_exists($field, $stored)
                    ? (int) $storedValue
                    : (int) ($env[$field] ?? 0);
                if ($field === 'web_display' && !in_array($value, [0, 1, 2], true)) {
                    $value = $case->webDisplay();
                }
                $merged[$field] = $value;
                continue;
            }
            $merged[$field] = $storedValue !== null && $storedValue !== ''
                ? (string) $storedValue
                : (string) ($env[$field] ?? '');
        }

        return $merged;
    }

    private function legacyScenes(array $platforms): array
    {
        $items = [];
        foreach (ThirdPartyPlatform::cases() as $case) {
            $defaults = $this->effectivePlatform($case, $platforms[$case->key()] ?? []);
            $items[$case->key()] = $this->sceneItem([], $defaults, $case);
        }

        $scenes = [];
        foreach (self::BUILTIN_SCENES as $code => $name) {
            $scenes[$code] = [
                'name'    => $name,
                'builtin' => 1,
                'enabled' => 1,
                'items'   => $items,
            ];
        }
        return $scenes;
    }

    private function builtinScene(string $code, string $name, array $platforms): array
    {
        $items = [];
        foreach (ThirdPartyPlatform::cases() as $case) {
            $defaults = $this->effectivePlatform($case, $platforms[$case->key()] ?? []);
            $items[$case->key()] = $this->sceneItem([], $defaults, $case);
        }
        return ['name' => $name, 'builtin' => 1, 'enabled' => 1, 'support_bind' => 1, 'items' => $items];
    }

    private function normalizeScenes(array $scenes, array $platforms): array
    {
        $result = [];
        foreach ($scenes as $code => $scene) {
            $code = (string) $code;
            if (!self::isValidSceneCode($code) || !is_array($scene)) {
                continue;
            }

            $rawItems = isset($scene['items']) && is_array($scene['items']) ? $scene['items'] : [];
            $items    = [];
            foreach (ThirdPartyPlatform::cases() as $case) {
                $key      = $case->key();
                $defaults = $this->effectivePlatform($case, $platforms[$key] ?? []);
                if (!array_key_exists($key, $rawItems)) {
                    if (self::isBuiltinScene($code)) {
                        $items[$key] = $this->sceneItem([], $defaults, $case);
                    }
                    continue;
                }
                if (!is_array($rawItems[$key])) {
                    continue;
                }
                $items[$key] = $this->sceneItem($rawItems[$key], $defaults, $case);
            }

            $builtin = self::isBuiltinScene($code);
            $result[$code] = [
                'name'    => (string) ($scene['name'] ?? ($builtin ? self::BUILTIN_SCENES[$code] : $code)),
                'builtin'     => $builtin ? 1 : 0,
                'enabled'     => array_key_exists('enabled', $scene) && (int) $scene['enabled'] !== 1 ? 0 : 1,
                'support_bind' => array_key_exists('support_bind', $scene) && (int) $scene['support_bind'] !== 1 ? 0 : 1,
                'items'       => $items,
            ];
        }
        return $result;
    }

    private function sceneItem(array $item, array $defaults, ThirdPartyPlatform $case): array
    {
        return [
            'platform' => $case->value,
            'name'     => $case->text(),
            'enabled'  => array_key_exists('enabled', $item) && (int) $item['enabled'] !== 1 ? 0 : 1,
            'title'    => (string) ($item['title'] ?? '') !== '' ? (string) $item['title'] : (string) ($defaults['title'] ?? $case->title()),
            'icon'     => (string) ($item['icon'] ?? '') !== '' ? (string) $item['icon'] : (string) ($defaults['icon'] ?? $case->icon()),
            'color'    => (string) ($item['color'] ?? '') !== '' ? (string) $item['color'] : (string) ($defaults['color'] ?? $case->color()),
            'sort'     => array_key_exists('sort', $item) ? (int) $item['sort'] : (int) ($defaults['sort'] ?? $case->sort()),
            'visible'  => $this->normalizeVisible($item['visible'] ?? null, (int) ($defaults['web_display'] ?? $case->webDisplay())),
        ];
    }

    private function sceneDisplay(array $item, ?ThirdPartyPlatform $case = null): array
    {
        $case ??= ThirdPartyPlatform::QQ;
        $visible = $this->normalizeVisible($item['visible'] ?? null, $case->webDisplay());

        return [
            'title'       => (string) ($item['title'] ?? '') !== '' ? (string) $item['title'] : $case->title(),
            'icon'        => (string) ($item['icon'] ?? '') !== '' ? (string) $item['icon'] : $case->icon(),
            'color'       => (string) ($item['color'] ?? '') !== '' ? (string) $item['color'] : $case->color(),
            'sort'        => (int) ($item['sort'] ?? $case->sort()),
            'visible'     => $visible,
            'web_display' => $visible,
            'web_visible' => $this->isVisibleOnWeb($visible) ? 1 : 0,
        ];
    }

    private function normalizeVisible(mixed $value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        $visible = (int) $value;
        return in_array($visible, [0, 1, 2], true) ? $visible : $default;
    }

    private function isVisibleOnWeb(int $visible): bool
    {
        return match ($visible) {
            0 => false,
            2 => $this->isWechatBrowser(),
            default => true,
        };
    }

    private function isWechatBrowser(): bool
    {
        try {
            $userAgent = function_exists('request') ? (string) request()?->header('User-Agent', '') : '';
        } catch (\Throwable) {
            $userAgent = '';
        }
        return stripos($userAgent, 'MicroMessenger') !== false;
    }

    private function resolvePlatform(ThirdPartyPlatform|int|string $platform): ?ThirdPartyPlatform
    {
        if ($platform instanceof ThirdPartyPlatform) {
            return $platform;
        }
        if (is_int($platform)) {
            return ThirdPartyPlatform::tryFrom($platform);
        }
        return ThirdPartyPlatform::fromKey($platform);
    }

    private function envDefaults(ThirdPartyPlatform $case): array
    {
        $display = [
            'title'       => $case->title(),
            'icon'        => $case->icon(),
            'color'       => $case->color(),
            'sort'        => $case->sort(),
            'web_display' => $case->webDisplay(),
        ];

        switch ($case) {
            case ThirdPartyPlatform::QQ:
            case ThirdPartyPlatform::WECHAT:
            case ThirdPartyPlatform::WEIBO:
            case ThirdPartyPlatform::DOUYIN:
            case ThirdPartyPlatform::GITEE:
            case ThirdPartyPlatform::GITHUB:
                $key = $case->key();
                return array_merge([
                    'enabled'      => 0,
                    'app_id'       => config("third_party.{$key}.app_id", ''),
                    'app_secret'   => config("third_party.{$key}.app_secret", ''),
                    'redirect_uri' => config("third_party.{$key}.redirect_uri", ''),
                ], $display);
            case ThirdPartyPlatform::WECHAT_OA:
                return array_merge([
                    'enabled'      => 0,
                    'app_id'       => config('wechat.app_id', ''),
                    'app_secret'   => config('wechat.app_secret', ''),
                    'redirect_uri' => config('wechat.redirect_uri', ''),
                    'token'        => config('wechat.token', ''),
                    'aes_key'      => config('wechat.aes_key', ''),
                ], $display);
            case ThirdPartyPlatform::WEAPP:
                return array_merge([
                    'enabled'      => 0,
                    'app_id'       => config('wechat.mini_program.app_id', ''),
                    'app_secret'   => config('wechat.mini_program.app_secret', ''),
                    'redirect_uri' => '',
                ], $display);
        }
        return [];
    }
}
