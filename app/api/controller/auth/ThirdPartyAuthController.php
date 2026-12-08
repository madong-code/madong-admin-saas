<?php
declare(strict_types=1);

/**
 *+------------------
 * madong
 *+------------------
 * Copyright (c) https://gitee.com/motion-code  All rights reserved.
 *+------------------
 * Author: Mr. April (405784684@qq.com)
 *+------------------
 * Official Website: http://www.madong.tech
 */
namespace app\api\controller\auth;

use app\api\controller\Base;
use app\api\CurrentMember;
use app\api\validate\auth\ThirdPartyAuthValidate;
use app\service\api\auth\ThirdPartyAuthService;
use app\service\api\system\CaptchaService;
use core\foundation\tool\Json;
use madong\swagger\annotation\response\SimpleResponse;
use madong\swagger\attribute\AllowAnonymous;
use OpenApi\Attributes as OA;
use support\Container;
use support\Request;
use support\Response;

/**
 * 第三方认证控制器
 */
class ThirdPartyAuthController extends Base
{
    public function __construct(
        ThirdPartyAuthService $service,
        ThirdPartyAuthValidate $validate,
    ) {
        $this->service  = $service;
        $this->validate = $validate;
    }

    #[OA\Get(path: '/auth/third-party/providers', summary: '可用第三方登录平台', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function providers(Request $request): Response
    {
        try {
            $renderScene = (string) ($request->get('render_scene') ?: 'web_login');
            return Json::success('ok', $this->service->providers($renderScene));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage());
        }
    }

    #[OA\Get(path: '/auth/third-party/registration-config', summary: '新用户注册验证方式配置', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function registrationConfig(): Response
    {
        return Json::success('ok', $this->service->registrationConfig());
    }

    #[OA\Post(path: '/auth/third-party/authorize', summary: '发起第三方授权', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function authorize(Request $request): Response
    {
        try {
            $data = $request->post();
            if (!$this->validate->scene('authorize')->check($data)) {
                throw new \Exception($this->validate->getError());
            }
            $memberId = Container::make(CurrentMember::class)->id();
            $result   = $this->service->authorize(
                (int) $data['platform'],
                (string) $data['purpose'],
                $memberId ?: null,
                (string) ($data['render_scene'] ?? '')
            );
            return Json::success('ok', $result);
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Get(path: '/auth/third-party/status', summary: '查询第三方授权状态', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function status(Request $request): Response
    {
        try {
            $data = $request->get();
            if (!$this->validate->scene('status')->check($data)) {
                throw new \Exception($this->validate->getError());
            }
            return Json::success('ok', $this->service->status((string) $data['scene_id'], $this->currentTenant()));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Post(path: '/auth/third-party/callback', summary: '前端转交第三方回调（多租户：携带租户头完成 code 换身份）', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口（需携带 X-Tenant-Id）')]
    public function relayCallback(Request $request): Response
    {
        try {
            $data = $request->post();
            if (!$this->validate->scene('relay')->check($data)) {
                throw new \Exception($this->validate->getError());
            }
            $url = $this->service->relayCallback(
                (string) $data['state'],
                (string) $data['code'],
                $this->currentTenant(),
            );
            return Json::success('ok', ['redirect_url' => $url]);
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Post(path: '/auth/third-party/bind-ticket', summary: '绑定未关联的第三方账号', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    public function bindTicket(Request $request): Response
    {
        try {
            $data = $request->post();
            if (!$this->validate->scene('bindTicket')->check($data)) {
                throw new \Exception($this->validate->getError());
            }
            return Json::success('绑定成功', $this->service->bindTicket(
                (string) $data['ticket'],
                $this->currentTenant()
            ));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Post(path: '/auth/third-party/register-email', summary: '邮箱验证码注册并绑定第三方账号', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function registerWithEmail(Request $request): Response
    {
        try {
            $data = $request->post();
            return Json::success('绑定成功', $this->service->registerWithEmail(
                $data,
                $this->currentTenant()
            ));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Post(path: '/auth/third-party/send-mobile-code', summary: '第三方注册绑定场景发送短信验证码', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function sendMobileCode(Request $request): Response
    {
        try {
            $data = $request->post();
            $ticket = (string) ($data['ticket'] ?? '');
            $this->service->validateRegisterTicket($ticket, $this->currentTenant());

            /** @var CaptchaService $captchaService */
            $captchaService = Container::make(CaptchaService::class);
            $result = $captchaService->sendSmsCode('third_party_register');
            return Json::success('success', $result);
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Post(path: '/auth/third-party/register-mobile', summary: '手机号验证码注册并绑定第三方账号', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function registerWithMobile(Request $request): Response
    {
        try {
            $data = $request->post();
            return Json::success('绑定成功', $this->service->registerWithMobile(
                $data,
                $this->currentTenant()
            ));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Get(path: '/auth/qq/callback', summary: 'QQ回调', tags: ['第三方认证'])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function qqCallback(Request $request): Response
    {
        return $this->callback($request, 'qq');
    }

    #[OA\Get(path: '/auth/wechat/callback', summary: '微信开放平台回调', tags: ['第三方认证'])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function wechatCallback(Request $request): Response
    {
        return $this->callback($request, 'wechat');
    }

    #[OA\Get(path: '/auth/weibo/callback', summary: '微博回调', tags: ['第三方认证'])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function weiboCallback(Request $request): Response
    {
        return $this->callback($request, 'weibo');
    }

    #[OA\Get(path: '/auth/douyin/callback', summary: '抖音回调', tags: ['第三方认证'])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function douyinCallback(Request $request): Response
    {
        return $this->callback($request, 'douyin');
    }

    #[OA\Get(path: '/auth/wechat-oa/callback', summary: '微信公众号网页授权回调', tags: ['第三方认证'])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function wechatOaCallback(Request $request): Response
    {
        return $this->callback($request, 'wechat_oa');
    }

    #[OA\Get(path: '/auth/gitee/callback', summary: 'Gitee回调', tags: ['第三方认证'])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function giteeCallback(Request $request): Response
    {
        return $this->callback($request, 'gitee');
    }

    #[OA\Get(path: '/auth/github/callback', summary: 'GitHub回调', tags: ['第三方认证'])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function githubCallback(Request $request): Response
    {
        return $this->callback($request, 'github');
    }

    #[OA\Get(path: '/auth/third-party/list', summary: '获取第三方绑定列表', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    public function getThirdPartyList(Request $request): Response
    {
        try {
            $renderScene = (string) ($request->get('render_scene') ?: 'member_bind');
            return Json::success('ok', $this->service->getThirdPartyList($renderScene));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Post(path: '/auth/third-party/bind', summary: '绑定第三方账号（凭服务端票据）', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    public function bindThirdParty(Request $request): Response
    {
        try {
            return Json::success('绑定成功', $this->service->bindThirdParty($request->post()));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Delete(path: '/auth/third-party/unbind/{platform}', summary: '解绑第三方账号', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    public function unbindThirdParty(Request $request, int $platform): Response
    {
        try {
            $this->service->unbindThirdParty($platform);
            return Json::success('解绑成功');
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Post(path: '/auth/third-party/qr-code', summary: '生成第三方绑定二维码', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    public function generateBindQrCode(Request $request): Response
    {
        try {
            $data = $request->post();
            if (!$this->validate->scene('qrCode')->check($data)) {
                throw new \Exception($this->validate->getError());
            }
            return Json::success('生成成功', $this->service->generateBindQrCode([
                'platform'     => (int) $data['platform'],
                'render_scene' => (string) ($data['render_scene'] ?? 'member_bind'),
            ]));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    #[OA\Get(path: '/auth/third-party/qr-status', summary: '检查绑定二维码状态', tags: ['第三方认证'])]
    #[SimpleResponse(schema: [], example: [])]
    public function checkBindQrStatus(Request $request): Response
    {
        try {
            $data = $request->get();
            if (!$this->validate->scene('status')->check($data)) {
                throw new \Exception($this->validate->getError());
            }
            return Json::success('ok', $this->service->checkBindQrStatus((string) $data['scene_id']));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    private function callback(Request $request, string $platform): Response
    {
        try {
            $state = $request->input('state') ?: $request->input('scene');
            $code  = $request->input('code');
            if (empty($state) || empty($code)) {
                throw new \Exception('回调参数错误', 400);
            }
            return redirect($this->service->handleCallback($platform, (string) $state, (string) $code));
        } catch (\Throwable $e) {
            return Json::fail($e->getMessage(), [], $this->errorCode($e));
        }
    }

    private function errorCode(\Throwable $e): int
    {
        $code = (int) $e->getCode();
        return $code >= 400 && $code <= 599 ? $code : -1;
    }

    /**
     * 当前租户（多租户以 TenantContext 为准；单体返回 null）
     */
    private function currentTenant(): ?string
    {
        $tenantId = \core\business\tenant\context\TenantContext::getTenantId();
        return $tenantId !== null && $tenantId !== '' ? (string) $tenantId : null;
    }
}
