<?php
declare(strict_types=1);

use app\model\system\admin\Admin;
use PHPUnit\Framework\TestCase;

/**
 * 平台管理员类型判定回归测试。
 *
 * is_super 仅代表租户内超级管理员，单独不能作为跨租户切换/跳过隔离的依据；
 * 跳过隔离还要求 platform/root 类型且显式开启 admin_bypass。
 */
final class AdminPlatformAdminTypeTest extends TestCase
{
    public function testPlatformTypesAreRecognized(): void
    {
        self::assertTrue(Admin::isPlatformAdminTypes(['platform']));
        self::assertTrue(Admin::isPlatformAdminTypes(['root']));
        self::assertTrue(Admin::isPlatformAdminTypes([['code' => 'platform']]));
    }

    public function testTenantSuperFlagIsNotPlatformAuthority(): void
    {
        self::assertFalse(Admin::isPlatformAdminTypes([]));
        self::assertFalse(Admin::isPlatformAdminTypes(['admin']));
        self::assertFalse(Admin::isPlatformAdminTypes(['is_super' => 1]));
    }

    public function testSwitchTenantUsesPlatformTypeCheck(): void
    {
        $source = file_get_contents(__DIR__ . '/../../app/service/admin/system/admin/AdminService.php');
        self::assertIsString($source);
        self::assertStringContainsString('$admin->isPlatformAdmin();', $source);
        self::assertStringNotContainsString('$admin->isSuperAdmin() || $admin->hasType(\'platform\')', $source);
    }

    public function testAdminMiddlewareUsesSharedHelperWithIsSuperGate(): void
    {
        $source = file_get_contents(__DIR__ . '/../../app/adminapi/middleware/AccessTokenMiddleware.php');
        self::assertIsString($source);
        self::assertStringContainsString('!empty($ext[\'is_super\'])', $source);
        self::assertStringContainsString('Admin::isPlatformAdminTypes($adminTypes)', $source);
        self::assertStringContainsString('config(\'tenant.field_isolation.admin_bypass\', false)', $source);
    }
}
