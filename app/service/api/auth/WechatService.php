<?php
declare(strict_types=1);

/**
 * 微信认证服务（兼容入口）。
 *
 * 公众号网页授权、小程序登录、旧扫码接口统一委托 ThirdPartyAuthService，
 * 不再保留 mock 数据与自建 token。
 */

namespace app\service\api\auth;

use app\enum\member\ThirdPartyPlatform;
use app\service\core\third_party\ThirdPartyConfigService;
use core\foundation\base\BaseService;

class WechatService extends BaseService
{
    public function __construct(
        private readonly ThirdPartyAuthService $thirdPartyAuthService,
        private readonly ThirdPartyConfigService $configService,
    ) {
    }

    /**
     * 微信公众号网页授权登录
     */
    public function wechatLogin(array $data): array
    {
        return $this->thirdPartyAuthService->handleWechatOaLogin($data);
    }

    /**
     * 微信小程序登录
     */
    public function weappLogin(array $data): array
    {
        return $this->thirdPartyAuthService->handleWeappLogin($data);
    }

    /**
     * 微信开放平台扫码登录（兼容旧接口）
     */
    public function generateWechatQrCode(): array
    {
        return $this->thirdPartyAuthService->authorize(ThirdPartyPlatform::WECHAT->value, 'login');
    }

    /**
     * 扫码状态（兼容旧接口）
     */
    public function checkWechatScanStatus(string $sceneId, ?string $tenantId = null): array
    {
        return $this->thirdPartyAuthService->status($sceneId, $tenantId);
    }

    /**
     * 微信登录可用性
     */
    public function checkWechatAvailability(): array
    {
        return [
            'wechat_enabled' => $this->configService->isEnabled(ThirdPartyPlatform::WECHAT_OA),
            'weapp_enabled'  => $this->configService->isEnabled(ThirdPartyPlatform::WEAPP),
        ];
    }
}
