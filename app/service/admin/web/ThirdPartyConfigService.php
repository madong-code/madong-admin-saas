<?php
declare(strict_types=1);

/**
 * 后台第三方登录配置读写服务。
 *
 * platforms 保存 OAuth 凭据与默认展示值；render_scenes 保存各场景的按钮渲染配置。
 * 后台保存的值覆盖 config/* 的环境兜底；读取时密钥脱敏，仅返回是否已配置标记。
 * POST 空密钥表示保持原值；reset 列表中的平台删除覆盖值，回落到种子/env 默认值。
 */

namespace app\service\admin\web;

use app\enum\member\ThirdPartyPlatform;
use app\service\admin\system\config\ConfigService;
use app\service\core\third_party\ThirdPartyConfigService as CoreThirdPartyConfigService;
use core\foundation\base\BaseService;

class ThirdPartyConfigService extends BaseService
{
    public const CONFIG_CODE = CoreThirdPartyConfigService::CONFIG_CODE;
    public const LOGIN_CONFIG_CODE = CoreThirdPartyConfigService::LOGIN_CONFIG_CODE;
    public const GROUP_CODE = CoreThirdPartyConfigService::GROUP_CODE;

    private const SECRET_FIELDS = ['app_secret', 'token', 'aes_key'];

    /** web_login_config 的默认字段：保存第三方开关时必须保留账号/手机号等原有登录方式 */
    private const LOGIN_DEFAULTS = [
        'is_username'      => 1,
        'is_mobile'        => 0,
        'is_auth_register' => 1,
        'is_bind_mobile'   => 0,
        'is_wechat_scan'   => 0,
        'is_third_party'   => 0,
        'agreement_show'   => 0,
    ];

    private const ALL_FIELDS = [
        'enabled', 'app_id', 'app_secret', 'redirect_uri', 'token', 'aes_key',
        'title', 'icon', 'color', 'sort', 'web_display',
    ];

    public function __construct(
        protected ConfigService $configService,
        protected CoreThirdPartyConfigService $runtimeConfigService,
    ) {
    }

    /**
     * 后台表单数据（不含任何密钥明文）
     */
    public function get(): array
    {
        $stored    = $this->runtimeConfigService->stored();
        $effective = $this->runtimeConfigService->all();
        $scenes    = $this->runtimeConfigService->renderScenes($stored);

        $platforms = [];
        foreach (ThirdPartyPlatform::cases() as $case) {
            $key    = $case->key();
            $config = $effective[$key] ?? [];

            $platforms[] = [
                'key'            => $key,
                'platform'       => $case->value,
                'name'           => $case->text(),
                'enabled'        => (int) ($config['enabled'] ?? 0),
                'app_id'         => (string) ($config['app_id'] ?? ''),
                'redirect_uri'   => (string) ($config['redirect_uri'] ?? ''),
                'title'          => (string) ($config['title'] ?? $case->title()),
                'icon'           => (string) ($config['icon'] ?? $case->icon()),
                'color'          => (string) ($config['color'] ?? $case->color()),
                'sort'           => (int) ($config['sort'] ?? $case->sort()),
                'web_display'    => (int) ($config['web_display'] ?? $case->webDisplay()),
                'app_secret'     => '',
                'token'          => '',
                'aes_key'        => '',
                'has_app_secret' => !empty($config['app_secret']),
                'has_token'      => !empty($config['token']),
                'has_aes_key'    => !empty($config['aes_key']),
                'is_default'     => !isset($stored['platforms'][$key]),
            ];
        }

        $renderScenes = [];
        foreach ($scenes as $code => $scene) {
            $renderScenes[] = [
                'code'    => $code,
                'name'    => (string) ($scene['name'] ?? $code),
                'builtin'      => (int) ($scene['builtin'] ?? 0),
                'enabled'      => (int) ($scene['enabled'] ?? 0),
                'support_bind' => (int) ($scene['support_bind'] ?? 1),
                'items'        => array_values($scene['items'] ?? []),
            ];
        }

        return [
            'global_enabled'         => $this->runtimeConfigService->globalEnabled() ? 1 : 0,
            'register_verify_method' => $this->runtimeConfigService->registerVerifyMethod($stored),
            'platforms'              => $platforms,
            'render_scenes'          => $renderScenes,
        ];
    }

    /**
     * 白名单保存：global_enabled + platforms[key] + render_scenes + reset[key]
     */
    public function save(array $input): array
    {
        $stored    = $this->runtimeConfigService->stored();
        $effective = $this->runtimeConfigService->all();
        $changed   = false;

        $resetKeys = $input['reset'] ?? [];
        if (is_array($resetKeys) && $resetKeys !== []) {
            foreach ($resetKeys as $key) {
                $key = (string) $key;
                if (!ThirdPartyPlatform::fromKey($key)) {
                    throw new \Exception('无效的第三方平台', 400);
                }
                if (isset($stored['platforms'][$key])) {
                    unset($stored['platforms'][$key]);
                    $changed = true;
                }
            }
        }

        if (array_key_exists('register_verify_method', $input)) {
            $method = (string) $input['register_verify_method'];
            $method = $method === CoreThirdPartyConfigService::REGISTER_VERIFY_MOBILE
                ? CoreThirdPartyConfigService::REGISTER_VERIFY_MOBILE
                : CoreThirdPartyConfigService::REGISTER_VERIFY_EMAIL;
            if (($stored['register_verify_method'] ?? CoreThirdPartyConfigService::REGISTER_VERIFY_EMAIL) !== $method) {
                $stored['register_verify_method'] = $method;
                $changed = true;
            }
        }

        $platforms = $input['platforms'] ?? [];
        if (!is_array($platforms)) {
            throw new \Exception('平台配置格式错误', 400);
        }
        foreach ($platforms as $key => $values) {
            $key  = (string) $key;
            $case = ThirdPartyPlatform::fromKey($key);
            if (!$case || !is_array($values)) {
                throw new \Exception('平台配置格式错误', 400);
            }

            $entry  = isset($stored['platforms'][$key]) && is_array($stored['platforms'][$key])
                ? $stored['platforms'][$key]
                : [];
            $before = $entry;

            foreach (self::ALL_FIELDS as $field) {
                if (!array_key_exists($field, $values)) {
                    continue;
                }
                if ($field === 'enabled') {
                    $entry['enabled'] = $this->asBool($values[$field]) ? 1 : 0;
                    continue;
                }
                if ($field === 'sort') {
                    $entry['sort'] = max(0, min(9999, (int) $values[$field]));
                    continue;
                }
                if ($field === 'web_display') {
                    $display = (int) $values[$field];
                    $entry['web_display'] = in_array($display, [0, 1, 2], true)
                        ? $display
                        : $case->webDisplay();
                    continue;
                }
                $value = mb_substr(trim((string) $values[$field]), 0, 255);
                // 密钥框空白表示“不修改”，清空密钥请使用恢复默认值
                if (in_array($field, self::SECRET_FIELDS, true) && $value === '') {
                    continue;
                }
                $entry[$field] = $value;
            }

            $stored['platforms'][$key] = $entry;
            if ($entry !== $before) {
                $changed = true;
            }
        }

        if (array_key_exists('render_scenes', $input)) {
            $scenes = $this->normalizeScenes($input['render_scenes'], $effective);
            if ($scenes !== ($stored['render_scenes'] ?? [])) {
                $stored['render_scenes'] = $scenes;
                $changed = true;
            }
        }

        if ($changed) {
            $this->configService->update(
                self::CONFIG_CODE,
                $stored,
                ['group_code' => self::GROUP_CODE, 'name' => '第三方登录配置']
            );
        }

        if (array_key_exists('global_enabled', $input)) {
            $login = [];
            try {
                $login = $this->configService->config(
                    self::LOGIN_CONFIG_CODE,
                    [],
                    ['group_code' => self::GROUP_CODE]
                );
            } catch (\Throwable) {
                $login = [];
            }
            $login = array_merge(self::LOGIN_DEFAULTS, is_array($login) ? $login : []);
            $login['is_third_party'] = $this->asBool($input['global_enabled']) ? 1 : 0;
            $this->configService->update(
                self::LOGIN_CONFIG_CODE,
                $login,
                ['group_code' => self::GROUP_CODE, 'name' => '站点登录配置']
            );
        }

        CoreThirdPartyConfigService::clearCache();

        return $this->get();
    }

    private function normalizeScenes(mixed $input, array $effective): array
    {
        if (!is_array($input)) {
            throw new \Exception('场景配置格式错误', 400);
        }

        $result = [];
        foreach ($input as $code => $scene) {
            $code = (string) $code;
            if (!CoreThirdPartyConfigService::isValidSceneCode($code) || !is_array($scene)) {
                throw new \Exception('无效的场景配置', 400);
            }

            $name = mb_substr(trim((string) ($scene['name'] ?? '')), 0, 50);
            if ($name === '') {
                $name = CoreThirdPartyConfigService::isBuiltinScene($code)
                    ? (CoreThirdPartyConfigService::builtinScenes()[$code] ?? $code)
                    : $code;
            }

            $rawItems = $scene['items'] ?? [];
            if (!is_array($rawItems)) {
                throw new \Exception('场景按钮配置格式错误', 400);
            }

            $items = [];
            foreach ($rawItems as $key => $values) {
                $key  = (string) $key;
                $case = ThirdPartyPlatform::fromKey($key);
                if (!$case || !is_array($values)) {
                    throw new \Exception('无效的场景按钮配置', 400);
                }
                $items[$key] = $this->normalizeSceneItem($case, $values, $effective[$key] ?? []);
            }

            if (CoreThirdPartyConfigService::isBuiltinScene($code)) {
                foreach (ThirdPartyPlatform::cases() as $case) {
                    if (!isset($items[$case->key()])) {
                        $items[$case->key()] = $this->normalizeSceneItem(
                            $case,
                            [],
                            $effective[$case->key()] ?? []
                        );
                    }
                }
            }

            $result[$code] = [
                'name'         => $name,
                'builtin'      => CoreThirdPartyConfigService::isBuiltinScene($code) ? 1 : 0,
                'enabled'      => $this->asBool($scene['enabled'] ?? 1) ? 1 : 0,
                'support_bind' => $this->asBool($scene['support_bind'] ?? 1) ? 1 : 0,
                'items'        => $items,
            ];
        }

        foreach (CoreThirdPartyConfigService::builtinScenes() as $code => $name) {
            if (isset($result[$code])) {
                continue;
            }
            $items = [];
            foreach (ThirdPartyPlatform::cases() as $case) {
                $items[$case->key()] = $this->normalizeSceneItem($case, [], $effective[$case->key()] ?? []);
            }
            $result[$code] = ['name' => $name, 'builtin' => 1, 'enabled' => 1, 'support_bind' => 1, 'items' => $items];
        }

        return $result;
    }

    private function normalizeSceneItem(ThirdPartyPlatform $case, array $values, array $defaults): array
    {
        $defaultTitle = (string) ($defaults['title'] ?? $case->title());
        $defaultIcon  = (string) ($defaults['icon'] ?? $case->icon());
        $defaultColor = (string) ($defaults['color'] ?? $case->color());
        $defaultSort  = (int) ($defaults['sort'] ?? $case->sort());
        $defaultView  = (int) ($defaults['web_display'] ?? $case->webDisplay());

        $title = mb_substr(trim((string) ($values['title'] ?? '')), 0, 50);
        $icon  = mb_substr(trim((string) ($values['icon'] ?? '')), 0, 100);
        $color = mb_substr(trim((string) ($values['color'] ?? '')), 0, 30);
        $view  = $values['visible'] ?? $defaultView;

        return [
            'enabled' => $this->asBool($values['enabled'] ?? 1) ? 1 : 0,
            'title'   => $title !== '' ? $title : $defaultTitle,
            'icon'    => $icon !== '' ? $icon : $defaultIcon,
            'color'   => $color !== '' ? $color : $defaultColor,
            'sort'    => max(0, min(9999, (int) ($values['sort'] ?? $defaultSort))),
            'visible' => in_array((int) $view, [0, 1, 2], true) ? (int) $view : $defaultView,
        ];
    }

    private function asBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array($value, [1, '1', 'true', 'on', 'yes'], true);
    }
}
