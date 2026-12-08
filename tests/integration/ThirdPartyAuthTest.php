<?php
declare(strict_types=1);

use app\enum\member\ThirdPartyPlatform;
use app\service\admin\system\config\ConfigService as AdminConfigService;
use app\service\admin\web\ThirdPartyConfigService as AdminThirdPartyConfigService;
use app\service\api\auth\ThirdPartyAuthService;
use app\service\api\system\ConfigService as ApiConfigService;
use app\service\core\third_party\ThirdPartyConfigService as CoreThirdPartyConfigService;
use PHPUnit\Framework\TestCase;

/**
 * Web 站点第三方账号关联登录回归测试。
 *
 * 不依赖数据库/Redis：配置读写用 ConfigService 替身；状态机关键约束用源码断言锁定。
 */
final class ThirdPartyAuthTest extends TestCase
{
    public function testBackendConfigOverridesEnvAndGlobalSwitchDisablesAll(): void
    {
        $saved = [
            'qq' => [
                'enabled'      => 1,
                'app_id'       => 'saved-app-id',
                'app_secret'   => 'saved-secret',
                'redirect_uri' => '',
            ],
        ];
        $service = $this->coreService($saved, 1);

        $config = $service->get(ThirdPartyPlatform::QQ);
        self::assertSame('saved-app-id', $config['app_id']);
        self::assertSame('saved-secret', $config['app_secret']);
        self::assertTrue($service->isEnabled(ThirdPartyPlatform::QQ));
        self::assertFalse($service->isEnabled(ThirdPartyPlatform::WECHAT));

        $disabled = $this->coreService($saved, 0);
        self::assertFalse($disabled->isEnabled(ThirdPartyPlatform::QQ));
    }

    public function testProvidersNeverExposeSecrets(): void
    {
        $service = $this->coreService([
            'qq' => [
                'enabled'      => 1,
                'app_id'       => 'id',
                'app_secret'   => 'secret',
                'redirect_uri' => '',
                'token'        => 'token',
                'aes_key'      => 'aes',
            ],
        ], 1);

        $providers = $service->providers();
        self::assertNotEmpty($providers);
        foreach ($providers as $provider) {
            self::assertArrayNotHasKey('app_secret', $provider);
            self::assertArrayNotHasKey('token', $provider);
            self::assertArrayNotHasKey('aes_key', $provider);
        }
    }

    public function testAdminFormMasksSecretsAndPreservesBlankSecretOnSave(): void
    {
        $store = [
            CoreThirdPartyConfigService::CONFIG_CODE => [
                'platforms' => [
                    'qq' => [
                        'enabled'      => 1,
                        'app_id'       => 'saved-id',
                        'app_secret'   => 'keep-me',
                        'redirect_uri' => '',
                        'token'        => '',
                        'aes_key'      => '',
                    ],
                ],
            ],
            CoreThirdPartyConfigService::LOGIN_CONFIG_CODE => [
                'is_third_party' => 1,
            ],
        ];

        $adminConfig = $this->getMockBuilder(AdminConfigService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['config', 'update'])
            ->getMock();
        $adminConfig->method('config')->willReturnCallback(
            function (string $code, mixed $default = [], array $options = []) use (&$store): mixed {
                return $store[$code] ?? $default;
            }
        );
        $adminConfig->method('update')->willReturnCallback(
            function (string $code, mixed $content, array $options = []) use (&$store): void {
                $store[$code] = $content;
            }
        );

        $service = new AdminThirdPartyConfigService($adminConfig, $this->coreServiceFromStore($store));

        $form = $service->get();
        $qq   = $this->platform($form, 'qq');
        self::assertSame('', $qq['app_secret']);
        self::assertTrue($qq['has_app_secret']);

        $service->save([
            'global_enabled' => false,
            'platforms'      => [
                'qq' => ['enabled' => 0, 'app_secret' => ''],
            ],
        ]);

        $saved = $store[CoreThirdPartyConfigService::CONFIG_CODE]['platforms']['qq'];
        self::assertSame(0, $saved['enabled']);
        self::assertSame('keep-me', $saved['app_secret']);
        self::assertSame(0, $store[CoreThirdPartyConfigService::LOGIN_CONFIG_CODE]['is_third_party']);
    }

    public function testAdminResetRemovesOverride(): void
    {
        $store = [
            CoreThirdPartyConfigService::CONFIG_CODE => [
                'platforms' => [
                    'wechat' => ['enabled' => 1, 'app_id' => 'old', 'app_secret' => 'old'],
                ],
            ],
            CoreThirdPartyConfigService::LOGIN_CONFIG_CODE => ['is_third_party' => 1],
        ];

        $adminConfig = $this->getMockBuilder(AdminConfigService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['config', 'update'])
            ->getMock();
        $adminConfig->method('config')->willReturnCallback(
            function (string $code, mixed $default = [], array $options = []) use (&$store): mixed {
                return $store[$code] ?? $default;
            }
        );
        $adminConfig->method('update')->willReturnCallback(
            function (string $code, mixed $content, array $options = []) use (&$store): void {
                $store[$code] = $content;
            }
        );

        $service = new AdminThirdPartyConfigService($adminConfig, $this->coreServiceFromStore($store));
        $service->save(['reset' => ['wechat']]);

        self::assertArrayNotHasKey('wechat', $store[CoreThirdPartyConfigService::CONFIG_CODE]['platforms']);
        self::assertTrue($this->platform($service->get(), 'wechat')['is_default']);
    }

    public function testStateMachineUsesTicketOnlyAndConsumesTerminalScene(): void
    {
        $source = $this->source('app/service/api/auth/ThirdPartyAuthService.php');

        self::assertStringContainsString("\$ticket = (string) (\$data['ticket'] ?? '');", $source);
        self::assertStringContainsString('请通过第三方授权完成绑定', $source);
        self::assertStringContainsString("if (\$status !== 'pending') {", $source);
        self::assertStringContainsString("(\$scene['purpose'] ?? '') === 'bind'", $source);
        self::assertStringContainsString('assertBindable(', $source);
    }

    public function testTenantMismatchIsRejectedAndTenantComesFromContext(): void
    {
        $source = $this->source('app/service/api/auth/ThirdPartyAuthService.php');
        self::assertStringContainsString('授权场景与当前租户不匹配', $source);
        // 多租户适配：租户以 TenantContext 为准（中间件已从 X-Tenant-Id 注入），不再直接读请求头
        self::assertStringContainsString('TenantContext::getTenantId()', $source);
        self::assertStringContainsString('TenantContext::isSingleMode()', $source);
        self::assertStringContainsString('assertRedirectUriOwnership', $source);

        $controller = $this->source('app/api/controller/auth/ThirdPartyAuthController.php');
        self::assertStringContainsString('TenantContext::getTenantId()', $controller);
        self::assertStringNotContainsString("\$request->header('X-Tenant-Id')", $controller);
    }

    public function testDaoUsesGetFillableAndTimestampExpiresAt(): void
    {
        $source = $this->source('app/dao/member/MemberThirdPartyDao.php');
        self::assertStringContainsString('getFillable()', $source);
        self::assertStringNotContainsString('$thirdParty->fillable', $source);
        self::assertStringContainsString('$thirdParty->expires_at = time() + $expiresIn;', $source);
    }

    public function testValidateUsesBaseRulesProperty(): void
    {
        $source = $this->source('app/api/validate/auth/ThirdPartyAuthValidate.php');
        self::assertStringContainsString('protected array $rules = [', $source);
        self::assertStringNotContainsString('protected array $rule = [', $source);
        self::assertStringContainsString("'platform.checkPlatform' => '无效的平台类型'", $source);
        self::assertStringContainsString("'platform.check_platform' => '无效的平台类型'", $source);
    }

    public function testControllerDoesNotRedeclareBaseServiceOrValidateProperties(): void
    {
        $source = $this->source('app/api/controller/auth/ThirdPartyAuthController.php');
        self::assertStringNotContainsString('protected ThirdPartyAuthService $service', $source);
        self::assertStringNotContainsString('protected ThirdPartyAuthValidate $validate', $source);
        self::assertStringContainsString('$this->service  = $service;', $source);
        self::assertStringContainsString('$this->validate = $validate;', $source);
    }

    public function testFrontendRoutesAndEnumsAreAligned(): void
    {
        $routes = $this->source('../template/web/src/pages/routes.ts');
        self::assertStringContainsString('path: "/auth/third-party"', $routes);
        self::assertStringContainsString('path: "/auth/third-party-bind"', $routes);
        self::assertStringContainsString('is_public: true', $routes);

        $types = $this->source('../template/web/src/api/auth/types.ts');
        self::assertStringContainsString('QQ = 1', $types);
        self::assertStringContainsString('WEAPP = 6', $types);
        self::assertStringContainsString('GITEE = 7', $types);
        self::assertStringContainsString('GITHUB = 8', $types);
        self::assertStringContainsString("NEED_BIND = 'need_bind'", $types);

        $login = $this->source('../template/web/src/components/login-dialog/login.vue');
        self::assertStringNotContainsString('"/auth/bind"', $login);
        self::assertStringContainsString('authorizeThirdParty(', $login);
        self::assertStringContainsString("getThirdPartyProviders('web_login')", $login);
        self::assertStringContainsString("render_scene: 'web_login'", $login);
        self::assertStringContainsString('ProviderButtons', $login);
        self::assertStringNotContainsString('providerIconMap', $login);

        $buttons = $this->source('../template/web/src/components/third-party/provider-buttons.vue');
        self::assertStringContainsString('item.icon', $buttons);
        self::assertStringContainsString('item.web_visible', $buttons);
        self::assertStringContainsString('--provider-color', $buttons);

        $member = $this->source('../template/web/src/pages/member/components/third-party/index.vue');
        self::assertStringContainsString(':data="visibleThirdPartyList"', $member);
        self::assertStringContainsString('item.enabled === 1 && item.web_visible !== 0', $member);
    }

    public function testDisplayConfigIsDrivenByBackend(): void
    {
        $service = $this->coreService([
            'github' => [
                'enabled'      => 1,
                'app_id'       => 'id',
                'app_secret'   => 'secret',
                'redirect_uri' => '',
                'title'        => '自定义 GitHub',
                'icon'         => 'ri:github-fill',
                'color'        => '#123456',
                'sort'         => 5,
                'web_display'  => 1,
            ],
        ], 1);

        $providers = [];
        foreach ($service->providers() as $provider) {
            $providers[$provider['type']] = $provider;
        }

        self::assertSame('自定义 GitHub', $providers['github']['title']);
        self::assertSame('ri:github-fill', $providers['github']['icon']);
        self::assertSame('#123456', $providers['github']['color']);
        self::assertSame(5, $providers['github']['sort']);
        self::assertSame(1, $providers['github']['web_visible']);
        self::assertSame(0, $providers['weapp']['web_visible']);
        self::assertSame(2, $providers['wechat_oa']['web_display']);
        self::assertArrayNotHasKey('app_secret', $providers['github']);
        self::assertSame('github', array_key_first(
            array_filter($providers, static fn (array $p): bool => $p['sort'] === 5)
        ));
    }

    public function testProvidersAreIsolatedByRenderScene(): void
    {
        $items = [];
        foreach (ThirdPartyPlatform::cases() as $case) {
            $items[$case->key()] = ['enabled' => 0];
        }
        $items['github'] = [
            'enabled' => 1,
            'title'   => '登录 GitHub',
            'icon'    => 'ri:github-fill',
            'color'   => '#123456',
            'sort'    => 3,
            'visible' => 1,
        ];

        $service = $this->coreService([
            'qq' => [
                'enabled'      => 1,
                'app_id'       => 'qq-id',
                'app_secret'   => 'qq-secret',
                'redirect_uri' => '',
            ],
            'github' => [
                'enabled'      => 1,
                'app_id'       => 'github-id',
                'app_secret'   => 'github-secret',
                'redirect_uri' => '',
            ],
            'render_scenes' => [
                CoreThirdPartyConfigService::SCENE_WEB_LOGIN => [
                    'name'    => '登录弹窗',
                    'enabled' => 1,
                    'items'   => $items,
                ],
                'custom_scene' => [
                    'name'    => '自定义场景',
                    'enabled' => 1,
                    'items'   => [
                        'qq' => [
                            'enabled' => 1,
                            'title'   => '自定义 QQ',
                            'icon'    => 'ri:qq-fill',
                            'color'   => '#654321',
                            'sort'    => 1,
                            'visible' => 1,
                        ],
                    ],
                ],
                CoreThirdPartyConfigService::SCENE_MEMBER_BIND => [
                    'name'    => '会员中心绑定',
                    'enabled' => 0,
                    'items'   => [],
                ],
            ],
        ], 1);

        $web = $service->providers(CoreThirdPartyConfigService::SCENE_WEB_LOGIN);
        self::assertSame(['github'], array_column($web, 'type'));
        self::assertSame('登录 GitHub', $web[0]['title']);
        self::assertSame('#123456', $web[0]['color']);
        self::assertSame(1, $web[0]['web_visible']);
        self::assertSame(CoreThirdPartyConfigService::SCENE_WEB_LOGIN, $web[0]['render_scene']);
        self::assertSame(CoreThirdPartyConfigService::BIND_MODE_REDIRECT, $web[0]['bind_mode']);
        self::assertTrue($service->isSceneBindable(CoreThirdPartyConfigService::SCENE_WEB_LOGIN));

        $custom = $service->providers('custom_scene');
        self::assertSame(['qq'], array_column($custom, 'type'));
        self::assertSame('自定义 QQ', $custom[0]['title']);
        self::assertSame('custom_scene', $custom[0]['render_scene']);
        self::assertTrue($service->isSceneBindable('custom_scene'));

        self::assertSame([], $service->providers(CoreThirdPartyConfigService::SCENE_MEMBER_BIND));
        self::assertFalse($service->isSceneBindable(CoreThirdPartyConfigService::SCENE_MEMBER_BIND));
        self::assertSame([], $service->providers('not_exist'));
    }

    public function testThirdPartyRegisterEmailSkipsCaptcha(): void
    {
        $controller = $this->source('app/api/controller/auth/AuthController.php');
        self::assertStringContainsString('$this->thirdPartyService->validateRegisterTicket(', $controller);
        self::assertStringContainsString("if (\$scene === 'reset_password') {", $controller);
        // 多租户：票据校验与图形验证免重发标记都必须绑定租户
        self::assertStringContainsString("TenantContext::getTenantId()", $controller);
        self::assertStringContainsString("TenantContext::getTenantIdOrDefault('default')", $controller);
        self::assertStringContainsString('第三方注册由服务端票据约束', $controller);

        $bind = $this->source('../template/web/src/pages/auth/third-party-bind.vue');
        self::assertStringNotContainsString('useCaptcha', $bind);
        self::assertStringNotContainsString('captcha_placeholder', $bind);
        self::assertStringNotContainsString('captcha_code', $bind);
        self::assertStringContainsString("purpose: 'third_party_register'", $bind);
    }

    public function testMemberBindListHidesDisabledPlatformsAndFormatsDatetime(): void
    {
        $service = (new ReflectionClass(ThirdPartyAuthService::class))->newInstanceWithoutConstructor();

        $display = new ReflectionMethod(ThirdPartyAuthService::class, 'shouldDisplayBinding');
        $display->setAccessible(true);
        self::assertTrue($display->invoke($service, ['enabled' => 1, 'web_visible' => 1]));
        self::assertFalse($display->invoke($service, ['enabled' => 0, 'web_visible' => 1]));
        self::assertFalse($display->invoke($service, ['enabled' => 1, 'web_visible' => 0]));

        $format = new ReflectionMethod(ThirdPartyAuthService::class, 'formatBindTime');
        $format->setAccessible(true);
        self::assertSame('2026-11-30 08:33:46', $format->invoke($service, '2026-11-30 08:33:46'));
        $timestamp = strtotime('2026-11-30 08:33:46');
        self::assertSame(
            date('Y-m-d H:i:s', (int) $timestamp),
            $format->invoke($service, (string) $timestamp)
        );
        self::assertSame('', $format->invoke($service, ''));

        $source = $this->source('app/service/api/auth/ThirdPartyAuthService.php');
        self::assertStringContainsString('if (!$this->shouldDisplayBinding($entry)) {', $source);
        self::assertStringNotContainsString("date('Y-m-d H:i:s', (int) \$updatedAt)", $source);
    }

    public function testGiteeAndGithubAreWiredEndToEnd(): void
    {
        $enum = $this->source('app/enum/member/ThirdPartyPlatform.php');
        self::assertStringContainsString('case GITEE = 7;', $enum);
        self::assertStringContainsString('case GITHUB = 8;', $enum);

        $config = $this->source('config/third_party.php');
        self::assertStringContainsString("'gitee' => [", $config);
        self::assertStringContainsString("'github' => [", $config);

        $service = $this->source('app/service/api/auth/ThirdPartyAuthService.php');
        self::assertStringContainsString('https://gitee.com/oauth/authorize', $service);
        self::assertStringContainsString('https://github.com/login/oauth/authorize', $service);
        self::assertStringContainsString('https://gitee.com/oauth/token', $service);
        self::assertStringContainsString('https://github.com/login/oauth/access_token', $service);

        $controller = $this->source('app/api/controller/auth/ThirdPartyAuthController.php');
        self::assertStringContainsString("return \$this->callback(\$request, 'gitee');", $controller);
        self::assertStringContainsString("return \$this->callback(\$request, 'github');", $controller);

        $form = $this->source('../template/admin/src/views/web/site-config/components/third-party-form.vue');
        self::assertStringContainsString('config.platforms', $form);
        self::assertStringContainsString('config.render_scenes', $form);
        self::assertStringNotContainsString("'qq', 'wechat'", $form);
    }

    public function testAdminHasThirdPartyConfigTab(): void
    {
        $index = $this->source('../template/admin/src/views/web/site-config/index.vue');
        self::assertStringContainsString('ThirdPartyForm', $index);
        self::assertStringContainsString("key: 'third-party'", $index);

        $form = $this->source('../template/admin/src/views/web/site-config/components/third-party-form.vue');
        self::assertStringContainsString('saveThirdPartyConfig(', $form);
        self::assertStringContainsString('render_scenes: renderScenes,', $form);
        self::assertStringContainsString('reset: resetKeys.value,', $form);
        self::assertStringContainsString('structuredClone(toRaw(value))', $form);
    }

    private function coreService(array $saved, int $global): CoreThirdPartyConfigService
    {
        $config = $this->getMockBuilder(ApiConfigService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['config'])
            ->getMock();
        $config->method('config')->willReturnCallback(
            function (string $code, mixed $default = [], array $options = []) use ($saved, $global): mixed {
                if ($code === CoreThirdPartyConfigService::CONFIG_CODE) {
                    return $saved;
                }
                if ($code === CoreThirdPartyConfigService::LOGIN_CONFIG_CODE) {
                    return ['is_third_party' => $global];
                }
                return $default;
            }
        );
        return new CoreThirdPartyConfigService($config);
    }

    private function coreServiceFromStore(array &$store): CoreThirdPartyConfigService
    {
        $config = $this->getMockBuilder(ApiConfigService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['config'])
            ->getMock();
        $config->method('config')->willReturnCallback(
            function (string $code, mixed $default = [], array $options = []) use (&$store): mixed {
                return $store[$code] ?? $default;
            }
        );
        return new CoreThirdPartyConfigService($config);
    }

    private function platform(array $form, string $key): array
    {
        foreach ($form['platforms'] as $platform) {
            if ($platform['key'] === $key) {
                return $platform;
            }
        }
        self::fail("platform {$key} not found");
    }

    private function source(string $relative): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $relative);
    }
}
