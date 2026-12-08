<?php
declare(strict_types=1);

/**
 * 第三方账号关联登录服务。
 *
 * 统一处理 QQ / 微信开放平台 / 微博 / 抖音 / 微信公众号 / 小程序的授权状态机：
 * scene + state 防篡改、一次性 ticket、绑定/解绑、登录结果签发。
 */

namespace app\service\api\auth;

use app\api\CurrentMember;
use app\dao\member\MemberThirdPartyDao;
use app\enum\common\EnabledStatus;
use app\enum\member\ThirdPartyPlatform;
use app\model\member\Member;
use app\service\api\system\WechatService as SystemWechatService;
use app\service\core\third_party\ThirdPartyConfigService;
use core\business\tenant\context\TenantContext;
use core\foundation\base\BaseService;
use support\Container;
use support\Redis;

class ThirdPartyAuthService extends BaseService
{
    private const SCENE_PREFIX  = 'third_party_scene:';
    private const TICKET_PREFIX = 'third_party_ticket:';
    private const TTL           = 300;

    public function __construct(
        private readonly MemberThirdPartyDao $thirdPartyDao,
        private readonly ThirdPartyConfigService $configService,
        private readonly AuthService $authService,
        private readonly SystemWechatService $systemWechatService,
    ) {
    }

    /**
     * 前台可展示的第三方登录平台（不含密钥）
     */
    public function providers(string $renderScene = ThirdPartyConfigService::SCENE_WEB_LOGIN): array
    {
        return $this->configService->providers($renderScene);
    }

    /**
     * 前台新用户注册验证方式配置
     */
    public function registrationConfig(): array
    {
        return ['verify_method' => $this->configService->registerVerifyMethod()];
    }

    /**
     * 生成授权地址与一次性 scene
     */
    public function authorize(
        int $platformValue,
        string $purpose = 'login',
        int|string|null $memberId = null,
        ?string $renderScene = null
    ): array {
        $platform = ThirdPartyPlatform::tryFrom($platformValue);
        if (!$platform) {
            throw new \Exception('无效的平台类型', 400);
        }
        if (!in_array($purpose, ['login', 'bind'], true)) {
            throw new \Exception('无效的授权场景', 400);
        }

        $renderScene ??= $purpose === 'bind'
            ? ThirdPartyConfigService::SCENE_MEMBER_BIND
            : ThirdPartyConfigService::SCENE_WEB_LOGIN;
        if (!ThirdPartyConfigService::isValidSceneCode($renderScene) || !$this->configService->isSceneEnabled($renderScene)) {
            throw new \Exception('无效的展示场景', 400);
        }
        if ($purpose === 'bind' && !$this->configService->isSceneBindable($renderScene)) {
            throw new \Exception('该场景不支持第三方绑定', 400);
        }
        if (!$this->configService->isEnabled($platform, $renderScene)) {
            throw new \Exception('该第三方登录未启用或未配置', 400);
        }
        if ($purpose === 'bind' && empty($memberId)) {
            throw new \Exception('用户未登录', 401);
        }

        $config       = $this->configService->get($platform);
        // 后台配置优先；留空时由服务端按站点地址自动生成（Gitee/GitHub 可填本地回调）
        $redirectUri  = (string) ($config['redirect_uri'] ?? '') ?: $this->callbackUrl($platform);
        $sceneId      = 's_' . bin2hex(random_bytes(16));
        $authorizeUrl = $this->buildAuthorizeUrl($platform, $config, $redirectUri, $sceneId);

        $this->saveScene($sceneId, [
            'scene_id'     => $sceneId,
            'platform'     => $platform->value,
            'purpose'      => $purpose,
            'render_scene' => $renderScene,
            'tenant_id'    => $this->currentTenantId(),
            'member_id'    => $memberId ? (string) $memberId : null,
            'status'       => 'pending',
            'redirect_uri' => $redirectUri,
            'created_at'   => time(),
        ]);

        return [
            'scene_id'      => $sceneId,
            'authorize_url' => $authorizeUrl,
            'qr_code'       => 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . rawurlencode($authorizeUrl),
            'expires_in'    => self::TTL,
        ];
    }

    /**
     * 查询 scene 状态；非 pending 状态一次性消费
     */
    public function status(string $sceneId, ?string $tenantId = null): array
    {
        $scene = $this->loadScene($sceneId);
        if (!$scene) {
            return ['scene_id' => $sceneId, 'status' => 'expired'];
        }

        $this->assertTenant($scene, $tenantId);

        $status = (string) ($scene['status'] ?? 'pending');
        // pending 状态需要允许前端持续轮询；只有终态才一次性消费
        if ($status !== 'pending') {
            $this->deleteScene($sceneId);
        }
        $result = [
            'scene_id'  => $sceneId,
            'status'    => $status,
            'platform'  => (int) ($scene['platform'] ?? 0),
            'purpose'   => $scene['purpose'] ?? 'login',
        ];

        foreach (['login_result', 'ticket', 'third_party', 'reason'] as $field) {
            if (isset($scene[$field])) {
                $result[$field] = $scene[$field];
            }
        }
        return $result;
    }

    /**
     * 用一次性票据完成绑定（要求当前会员已登录）
     */
    public function bindTicket(string $ticket, ?string $tenantId = null): array
    {
        $currentMember = Container::make(CurrentMember::class);
        $memberId      = $currentMember->id();
        if (empty($memberId)) {
            throw new \Exception('用户未登录', 401);
        }

        $raw        = Redis::get(self::TICKET_PREFIX . $ticket);
        $ticketData = $raw ? json_decode((string) $raw, true) : null;
        if (!is_array($ticketData)) {
            throw new \Exception('绑定凭证已过期或不存在', 400);
        }
        $this->assertTenant($ticketData, $tenantId);

        $platform = ThirdPartyPlatform::tryFrom((int) ($ticketData['platform'] ?? 0));
        $third    = $ticketData['third_party'] ?? [];
        $openid   = (string) ($third['openid'] ?? '');
        if (!$platform || $openid === '') {
            throw new \Exception('绑定凭证无效', 400);
        }

        $this->assertBindable(
            $platform,
            $openid,
            (string) ($third['unionid'] ?? ''),
            (string) $memberId
        );
        $bound = $this->thirdPartyDao->findByOpenid($platform->value, $openid);
        if (!$bound) {
            $this->thirdPartyDao->bind($memberId, $platform->value, $openid, $this->bindData($third));
        }

        Redis::del(self::TICKET_PREFIX . $ticket);
        $member = Member::find($memberId);
        if (!$member || $member->enabled !== EnabledStatus::ENABLED->value) {
            throw new \Exception('用户状态异常', 401);
        }
        return $this->authService->buildLoginResult($member);
    }

    /**
     * 新用户通过邮箱验证码注册并绑定第三方账号
     */
    public function registerWithEmail(array $data, ?string $tenantId = null): array
    {
        $ticket = (string) ($data['ticket'] ?? '');
        $email  = (string) ($data['email'] ?? '');
        $code   = (string) ($data['code'] ?? '');
        if ($ticket === '' || $email === '' || $code === '') {
            throw new \Exception('注册绑定参数不完整', 400);
        }

        $raw        = Redis::get(self::TICKET_PREFIX . $ticket);
        $ticketData = $raw ? json_decode((string) $raw, true) : null;
        if (!is_array($ticketData)) {
            throw new \Exception('绑定凭证已过期或不存在', 400);
        }
        $this->assertTenant($ticketData, $tenantId);

        $platform = ThirdPartyPlatform::tryFrom((int) ($ticketData['platform'] ?? 0));
        $third    = $ticketData['third_party'] ?? [];
        $openid   = (string) ($third['openid'] ?? '');
        if (!$platform || $openid === '') {
            throw new \Exception('绑定凭证无效', 400);
        }

        $this->assertBindable(
            $platform,
            $openid,
            (string) ($third['unionid'] ?? ''),
            ''
        );

        $member = $this->authService->registerWithEmail(
            $email,
            $code,
            (string) ($third['nickname'] ?? ''),
            (string) ($third['avatar'] ?? '')
        );
        $this->thirdPartyDao->bind(
            (string) $member->id,
            $platform->value,
            $openid,
            $this->bindData($third)
        );

        Redis::del(self::TICKET_PREFIX . $ticket);
        return $this->authService->buildLoginResult($member);
    }

    /**
     * 校验注册绑定票据是否仍可用于发送邮箱验证码
     */
    public function validateRegisterTicket(string $ticket, ?string $tenantId = null): void
    {
        if ($ticket === '') {
            throw new \Exception('绑定凭证不能为空', 400);
        }

        $raw        = Redis::get(self::TICKET_PREFIX . $ticket);
        $ticketData = $raw ? json_decode((string) $raw, true) : null;
        if (!is_array($ticketData)) {
            throw new \Exception('绑定凭证已过期或不存在', 400);
        }
        $this->assertTenant($ticketData, $tenantId);

        $platform = ThirdPartyPlatform::tryFrom((int) ($ticketData['platform'] ?? 0));
        $third    = $ticketData['third_party'] ?? [];
        $openid   = (string) ($third['openid'] ?? '');
        if (!$platform || $openid === '') {
            throw new \Exception('绑定凭证无效', 400);
        }

        $this->assertBindable(
            $platform,
            $openid,
            (string) ($third['unionid'] ?? ''),
            ''
        );
    }

    /**
     * 新用户通过手机号验证码注册并绑定第三方账号
     */
    public function registerWithMobile(array $data, ?string $tenantId = null): array
    {
        $ticket = (string) ($data['ticket'] ?? '');
        $mobile = (string) ($data['mobile'] ?? '');
        $code   = (string) ($data['code'] ?? '');
        if ($ticket === '' || $mobile === '' || $code === '') {
            throw new \Exception('注册绑定参数不完整', 400);
        }

        $this->validateRegisterTicket($ticket, $tenantId);

        $raw        = Redis::get(self::TICKET_PREFIX . $ticket);
        $ticketData = $raw ? json_decode((string) $raw, true) : [];
        $third      = is_array($ticketData) ? ($ticketData['third_party'] ?? []) : [];
        $platform   = ThirdPartyPlatform::tryFrom((int) ($ticketData['platform'] ?? 0));
        $openid     = (string) ($third['openid'] ?? '');
        if (!$platform || $openid === '') {
            throw new \Exception('绑定凭证无效', 400);
        }

        $member = $this->authService->registerWithMobileForThirdParty(
            $mobile,
            $code,
            (string) ($third['nickname'] ?? ''),
            (string) ($third['avatar'] ?? '')
        );
        $this->thirdPartyDao->bind(
            (string) $member->id,
            $platform->value,
            $openid,
            $this->bindData($third)
        );

        Redis::del(self::TICKET_PREFIX . $ticket);
        return $this->authService->buildLoginResult($member);
    }

    /**
     * 兼容旧接口：不再接受任意 openid，仅接受服务端签发的 ticket
     */
    public function bindThirdParty(array $data): array
    {
        $ticket = (string) ($data['ticket'] ?? '');
        if ($ticket === '') {
            throw new \Exception('请通过第三方授权完成绑定', 400);
        }
        return $this->bindTicket($ticket, $this->currentTenantId());
    }

    /**
     * 解绑第三方账号
     */
    public function unbindThirdParty(int $platform): void
    {
        if (!ThirdPartyPlatform::tryFrom($platform)) {
            throw new \Exception('无效的平台类型', 400);
        }

        $currentMember = Container::make(CurrentMember::class);
        $memberId      = $currentMember->id();
        if (empty($memberId)) {
            throw new \Exception('用户未登录', 401);
        }

        $thirdParty = $this->thirdPartyDao->findByMemberAndPlatform($memberId, $platform);
        if (!$thirdParty) {
            throw new \Exception('未找到绑定记录', 404);
        }
        $this->thirdPartyDao->unbind($thirdParty);
    }

    /**
     * 会员中心绑定列表（含平台开关）
     */
    public function getThirdPartyList(
        string $renderScene = ThirdPartyConfigService::SCENE_MEMBER_BIND
    ): array {
        if (!ThirdPartyConfigService::isValidSceneCode($renderScene) || !$this->configService->isSceneBindable($renderScene)) {
            $renderScene = ThirdPartyConfigService::SCENE_MEMBER_BIND;
        }
        if (!$this->configService->isSceneBindable($renderScene)) {
            return [];
        }

        $currentMember = Container::make(CurrentMember::class);
        $memberId      = $currentMember->id();
        if (empty($memberId)) {
            throw new \Exception('用户未登录', 401);
        }

        $bound = [];
        foreach ($this->thirdPartyDao->getMemberThirdParties($memberId) as $item) {
            $bound[(int) ($item['platform'] ?? 0)] = $item;
        }

        $result = [];
        foreach (ThirdPartyPlatform::cases() as $platform) {
            $item    = $bound[$platform->value] ?? null;
            $display = $this->configService->displayForScene($platform, $renderScene);
            $entry   = array_merge([
                'type'     => $platform->key(),
                'name'     => $platform->text(),
                'platform'  => $platform->value,
                'bind_mode' => $this->bindMode($platform),
                'enabled'   => $this->configService->isEnabled($platform, $renderScene) ? 1 : 0,
                'binded'    => $item !== null,
            ], $display);
            if (!$this->shouldDisplayBinding($entry)) {
                continue;
            }
            if ($item) {
                $entry['info'] = [
                    'account' => $item['nickname'] ?: ($item['openid'] ?? ''),
                    'avatar'  => $item['avatar'] ?? '',
                    'gender'  => (int) ($item['gender'] ?? 0),
                    'openid'  => $item['openid'] ?? '',
                ];
                $entry['bind_time'] = $this->formatBindTime(
                    $item['updated_at'] ?? ($item['created_at'] ?? null)
                );
            }
            $result[] = $entry;
        }

        usort($result, static function (array $a, array $b): int {
            return [$a['sort'], $a['platform']] <=> [$b['sort'], $b['platform']];
        });

        return $result;
    }

    /**
     * 会员中心只展示后台启用且当前端可见的平台。
     */
    private function shouldDisplayBinding(array $entry): bool
    {
        return ($entry['enabled'] ?? 0) === 1 && ($entry['web_visible'] ?? 0) === 1;
    }

    /**
     * 兼容 datetime 字符串与 Unix 时间戳，避免把日期字符串当时间戳。
     */
    private function formatBindTime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $timestamp = (int) $value;
        } else {
            $timestamp = strtotime((string) $value);
        }

        return $timestamp ? date('Y-m-d H:i:s', $timestamp) : '';
    }

    /**
     * 会员绑定方式：仅微信开放平台支持标准扫码绑定，其余平台走 OAuth 跳转
     */
    private function bindMode(ThirdPartyPlatform $platform): string
    {
        return ThirdPartyConfigService::bindMode($platform);
    }

    /**
     * 生成会员中心绑定二维码（复用统一 authorize）
     */
    public function generateBindQrCode(array $data): array
    {
        $platform = (int) ($data['platform'] ?? 0);
        $case     = ThirdPartyPlatform::tryFrom($platform);
        if (!$case || $this->bindMode($case) !== 'qr') {
            throw new \Exception('该平台不支持扫码绑定', 400);
        }
        $current  = Container::make(CurrentMember::class);
        $memberId = $current->id();
        if (empty($memberId)) {
            throw new \Exception('用户未登录', 401);
        }
        $renderScene = (string) ($data['render_scene'] ?? ThirdPartyConfigService::SCENE_MEMBER_BIND);
        return $this->authorize($platform, 'bind', $memberId, $renderScene);
    }

    /**
     * 兼容旧绑定轮询接口
     */
    public function checkBindQrStatus(string $sceneId): array
    {
        return $this->status($sceneId, $this->currentTenantId());
    }

    /**
     * 前端转交回调（多租户）：第三方回调落到租户前端页面后，由前端带 X-Tenant-Id 转交。
     * 与后端直连回调共用 handleCallback，但额外校验请求租户与 scene 快照、回调地址归属。
     */
    public function relayCallback(string $scene, string $code, ?string $tenantId = null): string
    {
        $tenantId ??= $this->currentTenantId();
        $sceneData = $this->loadScene($scene);
        if (!$sceneData) {
            throw new \Exception('授权已过期或不存在', 400);
        }
        $this->assertTenant($sceneData, $tenantId);

        // 第三方回调 URL 只有 code+state，平台从 scene 快照推导，不信任前端传参。
        $platform = ThirdPartyPlatform::tryFrom((int) ($sceneData['platform'] ?? 0));
        if (!$platform) {
            throw new \Exception('授权平台无效', 400);
        }
        $this->assertRedirectUriOwnership($sceneData, $platform->key());

        return $this->handleCallback($platform->key(), $scene, $code);
    }

    /**
     * 校验 scene 中快照的 redirect_uri 属于请求租户当前配置（防跨租户 scene 被利用）。
     * 单体模式不做校验，与标准版行为一致。
     */
    private function assertRedirectUriOwnership(array $sceneData, string $platformKey): void
    {
        if (TenantContext::isSingleMode()) {
            return;
        }
        $sceneRedirect = (string) ($sceneData['redirect_uri'] ?? '');
        if ($sceneRedirect === '') {
            throw new \Exception('授权场景缺少回调地址', 403);
        }
        $case = ThirdPartyPlatform::fromKey($platformKey);
        $configured = $case ? (string) ($this->configService->get($case)['redirect_uri'] ?? '') : '';
        if ($configured !== '' && $configured !== $sceneRedirect) {
            throw new \Exception('授权回调地址与当前租户配置不匹配', 403);
        }
    }

    /**
     * 网页授权回调：校验 state、解析第三方身份并写入 scene
     */
    public function handleCallback(string $platformKey, string $scene, string $code): string
    {
        $platform = ThirdPartyPlatform::fromKey($platformKey);
        if (!$platform) {
            throw new \Exception('无效的平台类型', 400);
        }

        $sceneData = $this->loadScene($scene);
        if (!$sceneData) {
            throw new \Exception('授权已过期或不存在', 400);
        }
        if ((int) ($sceneData['platform'] ?? 0) !== $platform->value) {
            throw new \Exception('授权平台不匹配', 400);
        }

        try {
            $userInfo = $this->fetchUserInfo($platform, $code, (string) ($sceneData['redirect_uri'] ?? ''));
            if (empty($userInfo['openid'])) {
                throw new \Exception('获取第三方用户信息失败', 400);
            }
            $sceneData = $this->resolveIdentity($sceneData, $userInfo);
        } catch (\Throwable $e) {
            $sceneData['status'] = 'failed';
            $sceneData['reason'] = $e->getMessage();
        }

        $this->saveScene($scene, $sceneData);
        return $this->frontendCallbackUrl($sceneData);
    }

    public function handleQqCallback(string $scene, string $code): string
    {
        return $this->handleCallback('qq', $scene, $code);
    }

    public function handleWechatCallback(string $scene, string $code): string
    {
        return $this->handleCallback('wechat', $scene, $code);
    }

    public function handleWeiboCallback(string $scene, string $code): string
    {
        return $this->handleCallback('weibo', $scene, $code);
    }

    public function handleDouyinCallback(string $scene, string $code): string
    {
        return $this->handleCallback('douyin', $scene, $code);
    }

    public function handleWechatOaCallback(string $scene, string $code): string
    {
        return $this->handleCallback('wechat_oa', $scene, $code);
    }

    public function handleGiteeCallback(string $scene, string $code): string
    {
        return $this->handleCallback('gitee', $scene, $code);
    }

    public function handleGithubCallback(string $scene, string $code): string
    {
        return $this->handleCallback('github', $scene, $code);
    }

    /**
     * 小程序登录：无浏览器回调，直接解析 code
     */
    public function handleWeappLogin(array $data): array
    {
        $code = (string) ($data['code'] ?? '');
        if ($code === '') {
            throw new \Exception('登录 code 不能为空', 400);
        }
        $platform = ThirdPartyPlatform::WEAPP;
        if (!$this->configService->isEnabled($platform)) {
            throw new \Exception('小程序登录未启用或未配置', 400);
        }

        $userInfo = $this->fetchWeappUserInfo(
            $code,
            (string) ($data['encrypted_data'] ?? ''),
            (string) ($data['iv'] ?? '')
        );
        $scene = [
            'scene_id'  => 'weapp_' . bin2hex(random_bytes(12)),
            'platform'  => $platform->value,
            'purpose'   => 'login',
            'tenant_id' => $this->currentTenantId(),
            'member_id' => null,
            'status'    => 'pending',
        ];
        return $this->resolveIdentity($scene, $userInfo);
    }

    /**
     * 公众号网页授权 code 直接登录（微信浏览器内）
     */
    public function handleWechatOaLogin(array $data): array
    {
        $code = (string) ($data['code'] ?? '');
        if ($code === '') {
            throw new \Exception('授权码不能为空', 400);
        }
        $platform = ThirdPartyPlatform::WECHAT_OA;
        if (!$this->configService->isEnabled($platform)) {
            throw new \Exception('公众号登录未启用或未配置', 400);
        }

        $userInfo = $this->fetchUserInfo($platform, $code, '');
        $scene    = [
            'scene_id'  => 'wechat_oa_' . bin2hex(random_bytes(12)),
            'platform'  => $platform->value,
            'purpose'   => 'login',
            'tenant_id' => $this->currentTenantId(),
            'member_id' => null,
            'status'    => 'pending',
        ];
        return $this->resolveIdentity($scene, $userInfo);
    }

    /**
     * 根据第三方资料命中会员则登录，否则签发一次性绑定票据
     */
    private function resolveIdentity(array $scene, array $userInfo): array
    {
        $platform = ThirdPartyPlatform::tryFrom((int) ($scene['platform'] ?? 0));
        if (!$platform) {
            throw new \Exception('无效的平台类型', 400);
        }

        $openid  = (string) ($userInfo['openid'] ?? '');
        $unionid = (string) ($userInfo['unionid'] ?? '');

        // 会员中心主动绑定：scene 已快照当前登录会员，授权成功后直接写入绑定关系
        if (($scene['purpose'] ?? '') === 'bind' && !empty($scene['member_id'])) {
            $this->assertBindable($platform, $openid, $unionid, (string) $scene['member_id']);
            $bound = $this->thirdPartyDao->findByOpenid($platform->value, $openid);
            if (!$bound) {
                $this->thirdPartyDao->bind(
                    (string) $scene['member_id'],
                    $platform->value,
                    $openid,
                    $this->bindData($userInfo)
                );
            }
            $scene['status'] = 'success';
            return $scene;
        }

        $member  = $this->thirdPartyDao->findMemberByThirdParty($platform->value, $openid);
        if (!$member && $unionid !== '') {
            $member = $this->thirdPartyDao->findMemberByUnionId($unionid);
        }

        if ($member && $member->enabled === EnabledStatus::ENABLED->value) {
            $scene['status']       = 'success';
            $scene['login_result'] = $this->authService->buildLoginResult($member);
            return $scene;
        }

        $ticket = 't_' . bin2hex(random_bytes(16));
        Redis::setex(self::TICKET_PREFIX . $ticket, self::TTL, json_encode([
            'ticket'      => $ticket,
            'platform'    => $platform->value,
            'tenant_id'   => $scene['tenant_id'] ?? null,
            'third_party' => $userInfo,
            'created_at'  => time(),
        ], JSON_UNESCAPED_UNICODE));

        $scene['status']      = 'need_bind';
        $scene['ticket']      = $ticket;
        $scene['third_party'] = [
            'platform' => $platform->value,
            'name'     => $userInfo['nickname'] ?? '',
            'avatar'   => $userInfo['avatar'] ?? '',
            'openid'   => $openid,
        ];
        return $scene;
    }

    /**
     * 写入绑定前校验 openid / unionid 未被其他会员占用
     */
    private function assertBindable(ThirdPartyPlatform $platform, string $openid, string $unionid, string $memberId): void
    {
        $bound = $this->thirdPartyDao->findByOpenid($platform->value, $openid);
        if ($bound && (string) $bound->member_id !== $memberId) {
            throw new \Exception('该第三方账号已被其他用户绑定', 400);
        }

        if ($unionid !== '') {
            $byUnion = $this->thirdPartyDao->query()
                ->where('platform', $platform->value)
                ->where('unionid', $unionid)
                ->where('enabled', EnabledStatus::ENABLED->value)
                ->first();
            if ($byUnion && (string) $byUnion->member_id !== $memberId) {
                throw new \Exception('该第三方账号已被其他用户绑定', 400);
            }
        }
    }

    private function bindData(array $userInfo): array
    {
        return [
            'openid'        => $userInfo['openid'] ?? '',
            'unionid'       => $userInfo['unionid'] ?? '',
            'nickname'      => $userInfo['nickname'] ?? '',
            'avatar'        => $userInfo['avatar'] ?? '',
            'gender'        => (int) ($userInfo['gender'] ?? 0),
            'country'       => $userInfo['country'] ?? '',
            'province'      => $userInfo['province'] ?? '',
            'city'          => $userInfo['city'] ?? '',
            'access_token'  => $userInfo['access_token'] ?? '',
            'refresh_token' => $userInfo['refresh_token'] ?? '',
        ];
    }

    private function fetchUserInfo(ThirdPartyPlatform $platform, string $code, string $redirectUri): array
    {
        return match ($platform) {
            ThirdPartyPlatform::QQ        => $this->getQqUserInfo($code, $redirectUri),
            ThirdPartyPlatform::WECHAT    => $this->getWechatUserInfo($code, $redirectUri),
            ThirdPartyPlatform::WEIBO     => $this->getWeiboUserInfo($code, $redirectUri),
            ThirdPartyPlatform::DOUYIN    => $this->getDouyinUserInfo($code, $redirectUri),
            ThirdPartyPlatform::WECHAT_OA => $this->systemWechatService->getUserInfoByCode(
                $code,
                $this->configService->get(ThirdPartyPlatform::WECHAT_OA)
            ),
            ThirdPartyPlatform::WEAPP     => $this->fetchWeappUserInfo($code),
            ThirdPartyPlatform::GITEE     => $this->getGiteeUserInfo($code, $redirectUri),
            ThirdPartyPlatform::GITHUB    => $this->getGithubUserInfo($code, $redirectUri),
        };
    }

    private function getQqUserInfo(string $code, string $redirectUri): array
    {
        $config = $this->configService->get(ThirdPartyPlatform::QQ);
        $params = [
            'grant_type'    => 'authorization_code',
            'client_id'     => $config['app_id'],
            'client_secret' => $config['app_secret'],
            'code'          => $code,
            'redirect_uri'  => $redirectUri ?: ($config['redirect_uri'] ?: $this->callbackUrl(ThirdPartyPlatform::QQ)),
        ];
        $response = $this->httpGet('https://graph.qq.com/oauth2.0/token', $params);
        parse_str($response, $tokenData);
        $accessToken = (string) ($tokenData['access_token'] ?? '');
        if ($accessToken === '') {
            throw new \Exception('QQ 授权失败', 400);
        }

        $openIdResponse = $this->httpGet('https://graph.qq.com/oauth2.0/me', ['access_token' => $accessToken]);
        $openIdText     = trim(preg_replace('/^callback\(|\);$/', '', trim($openIdResponse)) ?? '');
        $openIdData     = json_decode($openIdText, true);
        $openid         = (string) ($openIdData['openid'] ?? '');

        $userResponse = $this->httpGet('https://graph.qq.com/user/get_user_info', [
            'access_token'       => $accessToken,
            'oauth_consumer_key' => $config['app_id'],
            'openid'             => $openid,
        ]);
        $user = json_decode($userResponse, true);
        if (!is_array($user) || (int) ($user['ret'] ?? -1) !== 0 || $openid === '') {
            throw new \Exception('获取 QQ 用户信息失败', 400);
        }

        return [
            'openid'       => $openid,
            'unionid'      => '',
            'nickname'     => $user['nickname'] ?? '',
            'avatar'       => $user['figureurl_qq_2'] ?? $user['figureurl_qq_1'] ?? '',
            'gender'       => $this->convertGender((string) ($user['gender'] ?? '')),
            'province'     => $user['province'] ?? '',
            'city'         => $user['city'] ?? '',
            'access_token' => $accessToken,
        ];
    }

    private function getWechatUserInfo(string $code, string $redirectUri): array
    {
        $config = $this->configService->get(ThirdPartyPlatform::WECHAT);
        $data   = json_decode($this->httpGet('https://api.weixin.qq.com/sns/oauth2/access_token', [
            'appid'      => $config['app_id'],
            'secret'     => $config['app_secret'],
            'code'       => $code,
            'grant_type' => 'authorization_code',
        ]), true);
        $accessToken = (string) ($data['access_token'] ?? '');
        $openid      = (string) ($data['openid'] ?? '');
        if ($accessToken === '' || $openid === '') {
            throw new \Exception('微信授权失败', 400);
        }

        $user = json_decode($this->httpGet('https://api.weixin.qq.com/sns/userinfo', [
            'access_token' => $accessToken,
            'openid'       => $openid,
            'lang'         => 'zh_CN',
        ]), true);

        return [
            'openid'        => $openid,
            'unionid'       => (string) ($data['unionid'] ?? ''),
            'nickname'      => $user['nickname'] ?? '',
            'avatar'        => $user['headimgurl'] ?? '',
            'gender'        => (int) ($user['sex'] ?? 0),
            'country'       => $user['country'] ?? '',
            'province'      => $user['province'] ?? '',
            'city'          => $user['city'] ?? '',
            'access_token'  => $accessToken,
            'refresh_token' => $data['refresh_token'] ?? '',
        ];
    }

    private function getWeiboUserInfo(string $code, string $redirectUri): array
    {
        $config = $this->configService->get(ThirdPartyPlatform::WEIBO);
        $data   = json_decode($this->httpPost('https://api.weibo.com/oauth2/access_token', [
            'client_id'     => $config['app_id'],
            'client_secret' => $config['app_secret'],
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $redirectUri ?: ($config['redirect_uri'] ?: $this->callbackUrl(ThirdPartyPlatform::WEIBO)),
        ]), true);
        $accessToken = (string) ($data['access_token'] ?? '');
        $uid         = (string) ($data['uid'] ?? '');
        if ($accessToken === '' || $uid === '') {
            throw new \Exception('微博授权失败', 400);
        }

        $user = json_decode($this->httpGet('https://api.weibo.com/2/users/show.json', [
            'access_token' => $accessToken,
            'uid'          => $uid,
        ]), true);

        return [
            'openid'       => $uid,
            'unionid'      => '',
            'nickname'     => $user['screen_name'] ?? '',
            'avatar'       => $user['avatar_large'] ?? '',
            'gender'       => $this->convertGender((string) ($user['gender'] ?? '')),
            'access_token' => $accessToken,
        ];
    }

    private function getDouyinUserInfo(string $code, string $redirectUri): array
    {
        $config = $this->configService->get(ThirdPartyPlatform::DOUYIN);
        $data   = json_decode($this->httpPost('https://open.douyin.com/oauth/access_token/', [
            'client_key'    => $config['app_id'],
            'client_secret' => $config['app_secret'],
            'code'          => $code,
            'grant_type'    => 'authorization_code',
        ]), true);
        $accessToken = (string) ($data['access_token'] ?? '');
        $openid      = (string) ($data['open_id'] ?? '');
        if ($accessToken === '' || $openid === '') {
            throw new \Exception('抖音授权失败', 400);
        }

        $user = json_decode($this->httpGet('https://open.douyin.com/oauth/userinfo/', [
            'access_token' => $accessToken,
            'open_id'      => $openid,
        ]), true);

        return [
            'openid'        => $openid,
            'unionid'       => (string) ($user['union_id'] ?? ''),
            'nickname'      => $user['nickname'] ?? '',
            'avatar'        => $user['avatar'] ?? '',
            'gender'        => (int) ($user['gender'] ?? 0),
            'access_token'  => $accessToken,
            'refresh_token' => $data['refresh_token'] ?? '',
        ];
    }

    /**
     * Gitee OAuth：token + 用户信息
     */
    private function getGiteeUserInfo(string $code, string $redirectUri): array
    {
        $config   = $this->configService->get(ThirdPartyPlatform::GITEE);
        $response = $this->httpPost('https://gitee.com/oauth/token', [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'client_id'     => $config['app_id'],
            'client_secret' => $config['app_secret'],
            'redirect_uri'  => $redirectUri ?: $this->callbackUrl(ThirdPartyPlatform::GITEE),
        ]);
        $data        = json_decode($response, true);
        $accessToken = is_array($data) ? (string) ($data['access_token'] ?? '') : '';
        if ($accessToken === '') {
            $detail = '';
            if (is_array($data)) {
                $detail = (string) ($data['error_description'] ?? ($data['message'] ?? ($data['error'] ?? '')));
            }
            throw new \Exception(
                $detail !== '' ? 'Gitee 授权失败：' . $detail : 'Gitee 授权失败：无法连接 Gitee 授权服务器',
                400
            );
        }

        $user = json_decode($this->httpGet('https://gitee.com/api/v5/user', [
            'access_token' => $accessToken,
        ]), true);
        if (!is_array($user) || empty($user['id'])) {
            throw new \Exception('获取 Gitee 用户信息失败', 400);
        }

        return [
            'openid'       => (string) $user['id'],
            'unionid'      => '',
            'nickname'     => (string) ($user['name'] ?? $user['login'] ?? ''),
            'avatar'       => (string) ($user['avatar_url'] ?? ''),
            'gender'       => 0,
            'access_token' => $accessToken,
        ];
    }

    /**
     * GitHub OAuth：token + 用户信息
     */
    private function getGithubUserInfo(string $code, string $redirectUri): array
    {
        $config   = $this->configService->get(ThirdPartyPlatform::GITHUB);
        $response = $this->httpPost('https://github.com/login/oauth/access_token', [
            'client_id'     => $config['app_id'],
            'client_secret' => $config['app_secret'],
            'code'          => $code,
            'redirect_uri'  => $redirectUri ?: $this->callbackUrl(ThirdPartyPlatform::GITHUB),
        ], ['Accept: application/json']);

        $data = json_decode($response, true);
        if (!is_array($data)) {
            parse_str($response, $data);
        }
        $accessToken = (string) ($data['access_token'] ?? '');
        if ($accessToken === '') {
            throw new \Exception('GitHub 授权失败', 400);
        }

        $user = json_decode($this->httpGet('https://api.github.com/user', [], [
            'Accept: application/vnd.github+json',
            'Authorization: Bearer ' . $accessToken,
            'User-Agent: madong',
            'X-GitHub-Api-Version: 2022-11-28',
        ]), true);
        if (!is_array($user) || empty($user['id'])) {
            throw new \Exception('获取 GitHub 用户信息失败', 400);
        }

        return [
            'openid'       => (string) $user['id'],
            'unionid'      => '',
            'nickname'     => (string) ($user['name'] ?? $user['login'] ?? ''),
            'avatar'       => (string) ($user['avatar_url'] ?? ''),
            'gender'       => 0,
            'access_token' => $accessToken,
        ];
    }

    private function fetchWeappUserInfo(string $code, string $encryptedData = '', string $iv = ''): array
    {
        $config = $this->configService->get(ThirdPartyPlatform::WEAPP);
        $data   = json_decode($this->httpGet('https://api.weixin.qq.com/sns/jscode2session', [
            'appid'      => $config['app_id'],
            'secret'     => $config['app_secret'],
            'js_code'    => $code,
            'grant_type' => 'authorization_code',
        ]), true);

        $openid = (string) ($data['openid'] ?? '');
        if ($openid === '') {
            throw new \Exception('小程序登录失败', 400);
        }

        $profile = [];
        if ($encryptedData !== '' && $iv !== '' && !empty($data['session_key'])) {
            $profile = $this->decryptWeappData($encryptedData, (string) $data['session_key'], $iv);
        }

        return [
            'openid'   => $openid,
            'unionid'  => (string) ($data['unionid'] ?? ''),
            'nickname' => $profile['nickName'] ?? '',
            'avatar'   => $profile['avatarUrl'] ?? '',
            'gender'   => (int) ($profile['gender'] ?? 0),
        ];
    }

    private function decryptWeappData(string $encryptedData, string $sessionKey, string $iv): array
    {
        $key  = base64_decode($sessionKey, true);
        $iv   = base64_decode($iv, true);
        $data = base64_decode($encryptedData, true);
        if ($key === false || $iv === false || $data === false) {
            return [];
        }
        $decrypted = openssl_decrypt($data, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($decrypted === false) {
            return [];
        }
        $result = json_decode($decrypted, true);
        return is_array($result) ? $result : [];
    }

    private function buildAuthorizeUrl(ThirdPartyPlatform $platform, array $config, string $redirectUri, string $sceneId): string
    {
        $encodedRedirect = rawurlencode($redirectUri);
        $appId           = rawurlencode((string) ($config['app_id'] ?? ''));

        return match ($platform) {
            ThirdPartyPlatform::QQ => 'https://graph.qq.com/oauth2.0/show?which=Login&display=pc&response_type=code'
                . '&client_id=' . $appId . '&redirect_uri=' . $encodedRedirect
                . '&state=' . $sceneId . '&scope=get_user_info',
            ThirdPartyPlatform::WECHAT => 'https://open.weixin.qq.com/connect/qrconnect?appid=' . $appId
                . '&redirect_uri=' . $encodedRedirect . '&response_type=code&scope=snsapi_login'
                . '&state=' . $sceneId . '#wechat_redirect',
            ThirdPartyPlatform::WEIBO => 'https://api.weibo.com/oauth2/authorize?client_id=' . $appId
                . '&response_type=code&redirect_uri=' . $encodedRedirect . '&state=' . $sceneId,
            ThirdPartyPlatform::DOUYIN => 'https://open.douyin.com/oauth2/authorize?client_key=' . $appId
                . '&response_type=code&redirect_uri=' . $encodedRedirect . '&scope=user_info&state=' . $sceneId,
            ThirdPartyPlatform::WECHAT_OA => 'https://open.weixin.qq.com/connect/oauth2/authorize?appid=' . $appId
                . '&redirect_uri=' . $encodedRedirect . '&response_type=code&scope=snsapi_userinfo'
                . '&state=' . $sceneId . '#wechat_redirect',
            ThirdPartyPlatform::WEAPP => throw new \Exception('小程序请在客户端调用 /api/auth/weapp', 400),
            ThirdPartyPlatform::GITEE => 'https://gitee.com/oauth/authorize?client_id=' . $appId
                . '&redirect_uri=' . $encodedRedirect . '&response_type=code'
                . '&scope=user_info&state=' . $sceneId,
            ThirdPartyPlatform::GITHUB => 'https://github.com/login/oauth/authorize?client_id=' . $appId
                . '&redirect_uri=' . $encodedRedirect . '&scope=read:user%20user:email'
                . '&state=' . $sceneId,
        };
    }

    private function callbackUrl(ThirdPartyPlatform $platform): string
    {
        $slug = $platform === ThirdPartyPlatform::WECHAT_OA ? 'wechat-oa' : $platform->key();
        return $this->baseUrl() . '/api/auth/' . $slug . '/callback';
    }

    private function frontendCallbackUrl(array $scene): string
    {
        $prefix = '';
        $request = request();
        if ($request && method_exists($request, 'pathPrefix')) {
            $prefix = rtrim((string) $request->pathPrefix(), '/');
        }

        // 多租户：优先用 scene 快照的租户前端回调地址推导根域名，
        // 避免回调转交时（后端请求 Host 可能是平台域名）跳错租户前端。
        $base = $this->baseUrl();
        $redirect = (string) ($scene['redirect_uri'] ?? '');
        if ($redirect !== '' && ($parts = parse_url($redirect)) !== false && isset($parts['scheme'], $parts['host'])) {
            $base = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }

        $params = ['scene' => (string) ($scene['scene_id'] ?? '')];
        foreach (['purpose', 'platform', 'render_scene'] as $key) {
            $value = $scene[$key] ?? null;
            if ($value !== null && $value !== '') {
                $params[$key] = $value;
            }
        }

        return $base . $prefix . '/auth/third-party?' . http_build_query($params);
    }

    /**
     * 站点绝对地址：优先后台/app.url 配置，未配置时从当前请求推导
     */
    private function baseUrl(): string
    {
        $configured = rtrim((string) config('app.url', ''), '/');
        if ($configured !== '') {
            return $configured;
        }

        $request = request();
        if (!$request) {
            return '';
        }
        $scheme = method_exists($request, 'getProto') ? $request->getProto() : 'http';
        $host   = $request->host();
        return $host ? $scheme . '://' . $host : '';
    }

    private function currentTenantId(): ?string
    {
        // 多租户下统一以 TenantContext 为准（中间件已从 X-Tenant-Id / 参数 / 域名注入），
        // 单体模式返回 null，与标准版行为一致。
        if (TenantContext::isSingleMode()) {
            return null;
        }
        $tenantId = TenantContext::getTenantId();
        return $tenantId !== null && $tenantId !== '' ? (string) $tenantId : null;
    }

    private function assertTenant(array $data, ?string $tenantId): void
    {
        $sceneTenant = $data['tenant_id'] ?? null;
        if (!TenantContext::isSingleMode() && (empty($sceneTenant) || empty($tenantId))) {
            throw new \Exception('授权场景缺少租户信息', 403);
        }
        if (!empty($sceneTenant) && !empty($tenantId) && (string) $sceneTenant !== (string) $tenantId) {
            throw new \Exception('授权场景与当前租户不匹配', 403);
        }
    }

    private function saveScene(string $sceneId, array $data): void
    {
        Redis::setex(self::SCENE_PREFIX . $sceneId, self::TTL, json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    private function loadScene(string $sceneId): ?array
    {
        $raw = Redis::get(self::SCENE_PREFIX . $sceneId);
        if (!$raw) {
            return null;
        }
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : null;
    }

    private function deleteScene(string $sceneId): void
    {
        Redis::del(self::SCENE_PREFIX . $sceneId);
    }

    private function convertGender(string $gender): int
    {
        return match ($gender) {
            '男', 'm', 'male'   => 1,
            '女', 'f', 'female' => 2,
            default            => 0,
        };
    }

    private function httpGet(string $url, array $params = [], array $headers = []): string
    {
        if ($params) {
            $url .= '?' . http_build_query($params);
        }
        $relayed = $this->relayRequest('GET', $url, '', $headers);
        if ($relayed !== null) {
            return $relayed;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT        => 15,
        ]);
        if ($headers !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $response = curl_exec($ch);
        curl_close($ch);
        return is_string($response) ? $response : '';
    }

    private function httpPost(string $url, array $params = [], array $headers = []): string
    {
        $body    = http_build_query($params);
        $headers = array_merge(['Content-Type: application/x-www-form-urlencoded'], $headers);
        $relayed = $this->relayRequest('POST', $url, $body, $headers);
        if ($relayed !== null) {
            return $relayed;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT        => 15,
        ]);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        curl_close($ch);
        return is_string($response) ? $response : '';
    }

    /**
     * 可选本地 HTTPS 中继：用于 PHP/OpenSSL 无法与部分 OAuth 站点完成 TLS 握手的开发环境。
     */
    private function relayRequest(string $method, string $url, string $body, array $headers): ?string
    {
        $relay = getenv('THIRD_PARTY_HTTP_RELAY')
            ?: ($_ENV['THIRD_PARTY_HTTP_RELAY'] ?? ($_SERVER['THIRD_PARTY_HTTP_RELAY'] ?? ''));
        if (!$relay) {
            return null;
        }

        $headerMap = [];
        foreach ($headers as $header) {
            $position = strpos($header, ':');
            if ($position === false) {
                continue;
            }
            $headerMap[trim(substr($header, 0, $position))] = trim(substr($header, $position + 1));
        }

        $payload = json_encode([
            'method'  => $method,
            'url'     => $url,
            'headers' => $headerMap,
            'body'    => $body,
        ], JSON_UNESCAPED_UNICODE);
        if (!$payload) {
            return '';
        }

        $ch = curl_init(rtrim((string) $relay, '/') . '/relay');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_NOPROXY        => '127.0.0.1,localhost',
        ]);
        $response = curl_exec($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if (!is_string($response) || $response === '') {
            throw new \Exception('HTTPS 中继无响应' . ($error !== '' ? '：' . $error : ''));
        }
        $data = json_decode($response, true);
        if (!is_array($data)) {
            throw new \Exception('HTTPS 中继响应格式错误');
        }
        if (isset($data['error'])) {
            throw new \Exception('HTTPS 中继失败：' . (string) $data['error']);
        }

        return isset($data['body']) && is_string($data['body']) ? $data['body'] : '';
    }
}
