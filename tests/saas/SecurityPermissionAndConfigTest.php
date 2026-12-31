<?php
declare(strict_types=1);

use app\adminapi\controller\system\ConfigController as AdminConfigController;
use app\adminapi\controller\system\MenuController;
use app\adminapi\middleware\AccessTokenMiddleware;
use app\adminapi\middleware\PermissionMiddleware;
use app\api\controller\system\ConfigController as ApiConfigController;
use app\platform\controller\system\ConfigController as PlatformConfigController;
use core\foundation\config\PublicConfigWhitelist;
use madong\swagger\attribute\AllowAnonymous;
use madong\swagger\attribute\Permission;
use PHPUnit\Framework\TestCase;
use support\annotation\Middleware;

/**
 * 安全回归用例：
 * 1. Issue #6 - 菜单单条删除接口必须校验 system:menu:delete；
 * 2. 标准版 Issue #4 - 匿名配置分组读取必须受公开键白名单约束。
 *
 * @see https://github.com/madong-code/madong-admin-saas/issues/6
 */
final class SecurityPermissionAndConfigTest extends TestCase
{
    public function testMenuDeleteRequiresDeletePermission(): void
    {
        $reflection = new ReflectionClass(MenuController::class);
        $middleware = $reflection->getAttributes(Middleware::class)[0] ?? null;
        self::assertNotNull($middleware, 'MenuController 必须挂载中间件');
        $attached = array_column($middleware->newInstance()->getMiddlewares(), 0);
        self::assertContains(
            PermissionMiddleware::class,
            $attached,
            'MenuController 必须挂载 PermissionMiddleware'
        );
        self::assertContains(AccessTokenMiddleware::class, $attached);

        foreach (['delete', 'destroy'] as $method) {
            $methodReflection = $reflection->getMethod($method);
            $attributes       = $methodReflection->getAttributes(Permission::class);
            self::assertNotEmpty($attributes, "MenuController::{$method} 必须标注 #[Permission]");
            self::assertContains(
                'system:menu:delete',
                $attributes[0]->newInstance()->getCodes(),
                "MenuController::{$method} 必须要求 system:menu:delete"
            );
            self::assertSame(
                [],
                $methodReflection->getAttributes(AllowAnonymous::class),
                "MenuController::{$method} 不得标注 #[AllowAnonymous]"
            );
        }
    }

    public function testPublicConfigWhitelistCoversFrontendCodesAndRejectsSecrets(): void
    {
        foreach (['web_login_config', 'web_site_setting', 'web_search_config', 'web_payment_config'] as $code) {
            self::assertTrue(PublicConfigWhitelist::isPublicCode($code), "{$code} 应在公开 code 白名单中");
        }
        foreach (['oss', 'cos', 's3', 'qiniu', 'upload', 'web_third_party_config', 'web_payment_secret'] as $code) {
            self::assertFalse(PublicConfigWhitelist::isPublicCode($code), "{$code} 不得作为公开 code");
        }

        foreach (['app_secret', 'accessKeySecret', 'secretKey', 'secret', 'password', 'token', 'aes_key'] as $key) {
            self::assertTrue(PublicConfigWhitelist::isSensitiveKey($key), "{$key} 应识别为敏感键");
            self::assertFalse(PublicConfigWhitelist::isPublicKey($key), "{$key} 不得进入公开键白名单");
        }
        foreach (['site_name', 'site_logo', 'site_url', 'site_open', 'is_wechat_enabled'] as $key) {
            self::assertTrue(PublicConfigWhitelist::isPublicKey($key), "{$key} 应在公开键白名单中");
        }

        $configs = [
            'web_site_setting'     => ['site_name' => 'Madong', 'site_logo' => '/logo.svg', 'secretKey' => 'LEAK'],
            'web_payment_config'   => ['is_wechat_enabled' => 1, 'app_secret' => 'LEAK', 'nested' => ['token' => 'LEAK', 'label' => 'ok']],
            'web_third_party_config' => ['github' => ['app_secret' => 'LEAK']],
            'oss'                  => ['accessKeySecret' => 'LEAK'],
        ];
        $filtered = PublicConfigWhitelist::filterPublicConfigs($configs);
        self::assertSame(['web_site_setting', 'web_payment_config'], array_keys($filtered));
        self::assertSame(['site_name' => 'Madong', 'site_logo' => '/logo.svg'], $filtered['web_site_setting']);
        self::assertSame(['is_wechat_enabled' => 1], $filtered['web_payment_config']);
        self::assertStringNotContainsString('LEAK', json_encode($filtered, JSON_UNESCAPED_UNICODE));
    }

    public function testAnonymousConfigGetByGroupKeepsWhitelistGuard(): void
    {
        foreach ([AdminConfigController::class, ApiConfigController::class, PlatformConfigController::class] as $class) {
            $reflection = new ReflectionClass($class);
            $method     = $reflection->getMethod('getByGroup');
            $anonymous  = $method->getAttributes(AllowAnonymous::class)[0] ?? null;
            self::assertNotNull($anonymous, "{$class}::getByGroup 应保留匿名公开契约");
            self::assertFalse($anonymous->newInstance()->requireToken);
            self::assertFalse($anonymous->newInstance()->requirePermission);

            $source = file_get_contents((string) $reflection->getFileName());
            self::assertStringContainsString('PublicConfigWhitelist', (string) $source, "{$class} 必须接入公开配置白名单");
        }
    }
}
