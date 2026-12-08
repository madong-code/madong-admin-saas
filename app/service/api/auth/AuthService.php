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
namespace app\service\api\auth;

use app\api\CurrentMember;
use app\dao\member\MemberDao;
use app\enum\common\EnabledStatus;
use app\model\member\Member;
use app\service\api\system\ConfigService;
use core\business\tenant\context\TenantContext;
use core\foundation\base\BaseService;
use core\security\jwt\JwtToken;
use support\Container;
use support\Redis;
use Webman\RedisQueue\Client;

/**
 * 认证服务
 */
class AuthService extends BaseService
{

    public function __construct(MemberDao $dao){
        $this->dao = $dao;
    }
    /**
     * 统一构建前台会员登录结果（更新登录信息 + JWT + 权限码）。
     * 账密登录、第三方关联登录共用，避免各登录入口返回结构漂移。
     */
    public function buildLoginResult(Member $member): array
    {
        $this->updateLoginInfo($member);
        $userInfo = [
            'id'          => $member->id,
            'username'    => $member->username,
            'nickname'    => $member->nickname,
            'avatar'      => $member->avatar,
            'phone'       => $member->phone,
            'email'       => $member->email,
            'client'      => 'web',
            'access_exp'  => 7200,
            'refresh_exp' => 604800,
        ];

        $jwt      = new JwtToken();
        $tokenObj = $jwt->generate((string) $member->id, 'api', $userInfo);
        $token    = [
            'access_token'  => $tokenObj->accessToken,
            'refresh_token' => $tokenObj->refreshToken,
            'expires_in'    => $tokenObj->expiresIn,
        ];

        return array_merge($token, [
            'user_info'   => [
                'id'       => $member->id,
                'username' => $member->username,
                'nickname' => $member->nickname,
                'avatar'   => $member->avatar,
                'phone'    => $member->phone,
                'email'    => $member->email,
                'points'   => $member->points,
                'balance'  => $member->balance,
            ],
            'permissions' => $this->getMemberPermissions($member),
        ]);
    }

    /**
     * 用户登录
     *
     * @throws \Exception
     */
    public function login(array $data): array
    {
        // 验证参数
        if (empty($data['username']) || empty($data['password'])) {
            throw new \Exception('用户名和密码不能为空', 400);
        }

        // 查找用户（支持用户名、手机号、邮箱登录）
        $member = $this->dao->query()
            ->where(function ($query) use ($data) {
                $query->where('username', $data['username'])
                    ->orWhere('phone', $data['username'])
                    ->orWhere('email', $data['username']);
            })->first();

        if (!$member) {
            throw new \Exception('用户不存在', 401);
        }

        // 验证用户状态
        if ($member->enabled !== EnabledStatus::ENABLED->value) {
            throw new \Exception('用户已被禁用', 401);
        }

        // 验证密码
        if (!$member->verifyPassword($data['password'])) {
            throw new \Exception('密码错误', 401);
        }

        return $this->buildLoginResult($member);
    }

    public function loginWithMobile(array $data): array
    {
        if (empty($data['mobile']) || empty($data['code'])) {
            throw new \Exception('手机号和验证码不能为空', 400);
        }

        // 验证验证码
        $this->verifySmsCode($data['mobile'], $data['code']);

        // 查找用户
        $member = $this->dao->query()->where('phone', $data['mobile'])->first();

        if (!$member) {
            // 自动注册
            $member = $this->autoRegisterWithMobile($data['mobile']);
        }

        // 验证用户状态
        if ($member->enabled !== EnabledStatus::ENABLED->value) {
            throw new \Exception('用户已被禁用', 401);
        }

        // 更新登录信息
        $this->updateLoginInfo($member);

        // 生成token
        $userInfo = [
            'id'          => $member->id,
            'username'    => $member->username,
            'nickname'    => $member->nickname,
            'avatar'      => $member->avatar,
            'phone'       => $member->phone,
            'email'       => $member->email,
            'client'      => 'web',
            'access_exp'  => 7200,
            'refresh_exp' => 604800,
        ];
        // 使用新的 JwtToken 生成 token
        $jwt = new JwtToken();
        $tokenObj = $jwt->generate((string)$member->id, 'api', $userInfo);
        $token = [
            'access_token' => $tokenObj->accessToken,
            'refresh_token' => $tokenObj->refreshToken,
            'expires_in' => $tokenObj->expiresIn
        ];

        // 获取会员权限码
        $permissions = $this->getMemberPermissions($member);

        return [
            'token'       => $token,
            'user_info'   => [
                'id'       => $member->id,
                'username' => $member->username,
                'nickname' => $member->nickname,
                'avatar'   => $member->avatar,
                'phone'    => $member->phone,
                'email'    => $member->email,
                'points'   => $member->points,
                'balance'  => $member->balance,
            ],
            'permissions' => $permissions,
        ];
    }

    /**
     * 用户退出登录
     */
    public function logout(): array
    {
        $request = \request();
        $token   = $request->header('Authorization');

        if ($token) {
            // 处理 token 前缀
            if (str_starts_with($token, 'Bearer ')) {
                $token = substr($token, 7);
            }
            // 退出登录，将 token 加入黑名单防止被复用
            $loggedOut = (new JwtToken())->logout($token);
            if (!$loggedOut) {
                // logout 内部已记录错误日志，此处不阻塞退出流程
            }
        }

        return [
            'message' => '退出成功',
        ];
    }

    /**
     * 用户注册
     */
    public function register(array $data): array
    {
        if (empty($data['email']) || empty($data['email_code'])) {
            throw new \Exception('邮箱和邮箱验证码不能为空', 400);
        }

        $cacheKey   = 'email_code:' . $data['email'];
        $cachedCode = Redis::get($cacheKey);
        if (!$cachedCode || $cachedCode !== (string)$data['email_code']) {
            throw new \Exception('邮箱验证码错误或已过期', 400);
        }

        // 创建用户
        $memberData = [
            'username' => $data['username'],
            'password' => $data['password'],
            'nickname' => $data['username'],
            'phone'    => $data['mobile'] ?? '',
            'email'    => $data['email'] ?? null,
            'enabled'  => EnabledStatus::ENABLED->value,
        ];
        $member = $this->dao->save($memberData);
        Redis::del($cacheKey);

        return $this->buildLoginResult($member);
    }

    /**
     * 手机号注册
     */
    public function registerWithMobile(array $data): array
    {
        if (empty($data['mobile']) || empty($data['code']) || empty($data['password'])) {
            throw new \Exception('手机号、验证码和密码不能为空', 400);
        }

        // 验证验证码
        $this->verifySmsCode($data['mobile'], $data['code']);

        // 检查手机号是否已存在
        if ($this->dao->query()->where('phone', $data['mobile'])->exists()) {
            throw new \Exception('手机号已存在', 400);
        }

        // 创建用户
        $memberData = [
            'username' => 'user_' . substr($data['mobile'], -4),
            'password' => $data['password'],
            'nickname' => '用户_' . substr($data['mobile'], -4),
            'phone'    => $data['mobile'],
            'enabled'  => EnabledStatus::ENABLED->value,
        ];

        $member = $this->dao->create($memberData);

        return [
            'user_id' => $member->id,
        ];
    }

    /**
     * 邮箱验证码注册（第三方登录新用户绑定场景）
     *
     * 密码随机生成，用户后续可通过邮箱验证码找回/重置密码。
     *
     * @throws \Exception
     */
    public function registerWithEmail(
        string $email,
        string $code,
        string $nickname = '',
        string $avatar = ''
    ): Member {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \Exception('邮箱格式不正确', 400);
        }
        if ($code === '') {
            throw new \Exception('邮箱验证码不能为空', 400);
        }

        $cacheKey   = 'email_code:' . $email;
        $cachedCode = Redis::get($cacheKey);
        if (!$cachedCode || $cachedCode !== $code) {
            throw new \Exception('邮箱验证码错误或已过期', 400);
        }
        if ($this->dao->query()->where('email', $email)->exists()) {
            throw new \Exception('该邮箱已注册', 400);
        }

        $localPart = explode('@', $email)[0];
        $member    = $this->dao->save([
            'username' => 'user_' . substr(md5($email . microtime(true)), 0, 10),
            'password' => bin2hex(random_bytes(16)),
            'nickname' => $nickname !== '' ? $nickname : ('用户_' . $localPart),
            'email'    => $email,
            'avatar'   => $avatar,
            'enabled'  => EnabledStatus::ENABLED->value,
        ]);
        if (!$member instanceof Member) {
            throw new \Exception('会员创建失败', 500);
        }

        Redis::del($cacheKey);
        return $member;
    }

    /**
     * 手机号验证码注册（第三方登录新用户绑定场景）
     */
    public function registerWithMobileForThirdParty(
        string $mobile,
        string $code,
        string $nickname = '',
        string $avatar = ''
    ): Member {
        if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
            throw new \Exception('手机号格式不正确', 400);
        }
        $this->verifySmsCode($mobile, $code);
        if ($this->dao->query()->where('phone', $mobile)->exists()) {
            throw new \Exception('该手机号已注册', 400);
        }

        $member = $this->dao->save([
            'username' => 'user_' . substr($mobile, -4),
            'password' => bin2hex(random_bytes(16)),
            'nickname' => $nickname !== '' ? $nickname : ('用户_' . substr($mobile, -4)),
            'phone'    => $mobile,
            'avatar'   => $avatar,
            'enabled'  => EnabledStatus::ENABLED->value,
        ]);
        if (!$member instanceof Member) {
            throw new \Exception('会员创建失败', 500);
        }

        return $member;
    }

    /**
     * 绑定手机号
     */
    public function bindMobile(array $data): array
    {
        if (empty($data['mobile']) || empty($data['code'])) {
            throw new \Exception('手机号和验证码不能为空', 400);
        }

        // 验证验证码
        $this->verifySmsCode($data['mobile'], $data['code']);

        // 获取当前用户
        $memberId = $this->getCurrentMemberId();
        $member   = $this->dao->find($memberId);

        if (!$member) {
            throw new \Exception('用户不存在', 401);
        }

        // 检查手机号是否已被其他用户绑定
        $existingMember = $this->dao->query()
            ->where('phone', $data['mobile'])
            ->where('id', '!=', $memberId)
            ->first();

        if ($existingMember) {
            throw new \Exception('手机号已被其他用户绑定', 400);
        }

        // 更新手机号
        $member->phone = $data['mobile'];
        $member->save();

        return [
            'message' => '绑定成功',
        ];
    }

    /**
     * 更新登录信息
     */
    private function updateLoginInfo(Member $member): void
    {
        $member->last_login_time = time();
        $member->last_login_ip   = \request()->getRealIp();
        $member->login_count     = $member->login_count + 1;
        $member->save();
    }

    /**
     * 生成token
     */
    private function generateToken(int $memberId): string
    {
        $token      = md5(uniqid() . $memberId . microtime(true));
        $expireTime = 7 * 24 * 3600; // 7天过期

        // 存储token到Redis
        Redis::setex('user_token:' . md5($token), $expireTime, json_encode([
            'member_id'  => $memberId,
            'login_time' => time(),
        ]));

        return $token;
    }

    /**
     * 验证短信验证码
     */
    private function verifySmsCode(string $mobile, string $code): void
    {
        $cacheKey   = 'sms_code:' . $mobile;
        $cachedCode = Redis::get($cacheKey);

        if (!$cachedCode || $cachedCode !== $code) {
            throw new \Exception('验证码错误或已过期', 400);
        }

        // 验证成功后删除验证码
        Redis::del($cacheKey);
    }

    /**
     * 验证邮箱和验证码（忘记密码第一步）
     *
     * @throws \Exception
     */
    public function verifyEmail(array $data): array
    {
        // 验证参数
        if (empty($data['email']) || empty($data['code'])) {
            throw new \Exception('邮箱和验证码不能为空', 400);
        }

        // 验证验证码
        if (isset($data['captcha_key']) && isset($data['captcha_code'])) {
            $this->verifyCaptcha($data['captcha_key'], $data['captcha_code']);
        }

        // 检查邮箱是否存在
        $member = $this->dao->query()->where('email', $data['email'])->first();
        if (!$member) {
            throw new \Exception('该邮箱未注册', 404);
        }

        // 生成临时token用于第二步密码重置
        $resetToken = $this->generateResetToken($member->id);

        return [
            'reset_token' => $resetToken,
            'email'       => $member->email,
        ];
    }

    /**
     * 重置密码（忘记密码第二步）
     *
     * @throws \Exception
     */
    public function forgetPassword(array $data): void
    {
        // 验证参数
        if (empty($data['email']) || empty($data['code']) || empty($data['new_password'])) {
            throw new \Exception('邮箱、验证码和新密码不能为空', 400);
        }

        // 验证新密码和确认密码是否一致
        if (isset($data['confirm_password']) && $data['new_password'] !== $data['confirm_password']) {
            throw new \Exception('两次输入的密码不一致', 400);
        }

        // 验证重置token（如果使用）
        if (isset($data['reset_token'])) {
            $this->validateResetToken($data['reset_token']);
        }

        // 查找用户
        $member = $this->dao->query()->where('email', $data['email'])->first();
        if (!$member) {
            throw new \Exception('用户不存在', 404);
        }

        // 验证用户状态
        if ($member->enabled !== EnabledStatus::ENABLED->value) {
            throw new \Exception('用户已被禁用', 401);
        }

        // 验证邮箱验证码
        $cacheKey   = 'email_code:' . $data['email'];
        $cachedCode = Redis::get($cacheKey);

        if (!$cachedCode || $cachedCode !== $data['code']) {
            throw new \Exception('邮箱验证码错误或已过期', 400);
        }

        // 更新密码
        $member->password = $data['new_password'];
        $member->save();

        // 清除验证码
        Redis::del($cacheKey);
    }

    /**
     * 验证图片验证码
     *
     * @throws \Exception
     */
    private function verifyCaptcha(string $key, string $code): void
    {
        $cachedCode = Redis::get('captcha:' . $key);

        if (!$cachedCode || strtoupper($cachedCode) !== strtoupper($code)) {
            throw new \Exception('验证码错误', -1);
        }
        // 验证成功后删除验证码
        Redis::del('captcha:' . $key);
    }

    /**
     * 生成密码重置token
     */
    private function generateResetToken(int $memberId): string
    {
        $token = md5(uniqid() . $memberId . microtime(true));

        // 存储token到Redis，有效期30分钟
        Redis::setex('password_reset:' . $token, 1800, json_encode([
            'member_id' => $memberId,
            'expire'    => time() + 1800,
        ]));

        return $token;
    }

    /**
     * 验证密码重置token
     *
     * @throws \Exception
     */
    private function validateResetToken(string $token): void
    {
        $tokenData = Redis::get('password_reset:' . $token);
        if (!$tokenData) {
            throw new \Exception('重置链接已过期，请重新获取', 400);
        }
        $data = json_decode($tokenData, true);
        if ($data['expire'] < time()) {
            Redis::del('password_reset:' . $token);
            throw new \Exception('重置链接已过期，请重新获取', 400);
        }
    }

    /**
     * 发送邮箱验证码
     *
     * @throws \Exception
     */
    public function sendEmailCode(string $email, string $scene = 'reset_password'): void
    {
        // 验证邮箱格式
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \Exception('邮箱格式不正确', 400);
        }

        $member = $this->dao->query()->where('email', $email)->first();
        if (in_array($scene, ['register', 'third_party_register', 'update_email'], true)) {
            // 注册、第三方注册及改绑邮箱场景只允许未注册邮箱
            if ($member) {
                throw new \Exception('该邮箱已注册，请登录并绑定', 400);
            }
            $nickname = explode('@', $email)[0];
        } else {
            // 登录/找回密码场景必须指向已注册邮箱
            if (!$member) {
                throw new \Exception('该邮箱未注册', 404);
            }
            $nickname = (string) ($member->nickname ?: $member->username);
        }

        // 检查是否频繁发送
        $cacheKey = 'email_code_limit:' . $email;
        $lastSend = Redis::get($cacheKey);

        if ($lastSend && (time() - $lastSend) < 60) {
            throw new \Exception('发送过于频繁，请稍后再试', 400);
        }

        // 生成验证码
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // 存储验证码到Redis，有效期5分钟
        Redis::setex('email_code:' . $email, 300, $code);

        // 记录发送时间
        Redis::setex('email_code_limit:' . $email, 60, time());

        // 获取系统配置
        $configService = Container::make(ConfigService::class);
        $siteConfig    = $configService->config('web_site_setting');
        $siteName      = $siteConfig['site_name'] ?? 'madong.tech';

        // 模板正文由注册模板/数据库种子模板提供，服务层只传场景与变量
        $vars = [
            'code'      => $code,
            'nickname'  => $nickname,
            'site_name' => $siteName,
            'year'      => date('Y'),
        ];

        // SMTP 投递可能较慢，交给队列异步发送，避免验证码接口被邮件服务拖超时
        Client::send('send-email-code', [
            'email'     => $email,
            'scene'     => $scene,
            'nickname'  => $vars['nickname'],
            'site_name' => $vars['site_name'],
            'year'      => $vars['year'],
            'tenant_id' => TenantContext::getTenantId(),
        ]);
    }

    /**
     * 通过手机号自动注册
     */
    private function autoRegisterWithMobile(string $mobile): Member
    {
        $memberData = [
            'username' => 'user_' . substr($mobile, -4),
            'password' => substr(md5(uniqid()), 0, 8),
            'nickname' => '用户_' . substr($mobile, -4),
            'phone'    => $mobile,
            'enabled'  => EnabledStatus::ENABLED->value,
        ];

        return $this->dao->create($memberData);
    }

    /**
     * 获取当前用户ID
     */
    private function getCurrentMemberId(): int
    {
        try {
            // 使用新的 JwtToken 获取当前用户ID
            $jwt = new JwtToken();
            $mid = $jwt->id();
            return $mid ?? 0;
        } catch (\Exception $e) {
            throw new \Exception('登录已过期', 401);
        }
    }

    /**
     * 获取会员权限码列表（通过标签获取菜单权限码）
     *
     * @param Member $member
     * @return array 权限码数组
     */
    private function getMemberPermissions(Member $member): array
    {
        try {
            $permissions = [];
            $tags = $member->tags()->with('permissions')->where('enabled', 1)->get();
            foreach ($tags as $tag) {
                foreach ($tag->permissions as $permission) {
                    if (!empty($permission->code)) {
                        $permissions[] = $permission->code;
                    }
                }
            }
            return array_unique($permissions);
        } catch (\Exception $e) {
            // 获取权限失败不影响登录
            return [];
        }
    }
}