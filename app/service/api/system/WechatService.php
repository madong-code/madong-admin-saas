<?php
declare(strict_types=1);

/**
 * 微信公共服务（公众号网页授权 / JSSDK）。
 *
 * 配置以后台 web_third_party_config 为准，config/wechat.php 仅作环境变量兜底。
 */

namespace app\service\api\system;

use app\enum\member\ThirdPartyPlatform;
use app\service\core\third_party\ThirdPartyConfigService;
use core\foundation\base\BaseService;
use support\Redis;

class WechatService extends BaseService
{
    public function __construct(private readonly ThirdPartyConfigService $configService)
    {
    }

    /**
     * 获取微信公众号网页授权地址
     */
    public function getWechatAuthCode(array $params): array
    {
        $redirectUrl = (string) ($params['redirect_url'] ?? '');
        if ($redirectUrl === '') {
            throw new \Exception('回调URL不能为空', 400);
        }

        $config = $this->configService->get(ThirdPartyPlatform::WECHAT_OA);
        if (($config['app_id'] ?? '') === '') {
            throw new \Exception('微信配置未完成', 500);
        }

        $state = bin2hex(random_bytes(16));
        $url   = 'https://open.weixin.qq.com/connect/oauth2/authorize?' . http_build_query([
            'appid'         => $config['app_id'],
            'redirect_uri'  => $redirectUrl,
            'response_type' => 'code',
            'scope'         => 'snsapi_userinfo',
            'state'         => $state,
        ]) . '#wechat_redirect';

        return [
            'code' => 200,
            'msg'  => '获取成功',
            'data' => ['auth_url' => $url, 'state' => $state],
        ];
    }

    /**
     * 同步微信用户信息（兼容旧路径）
     */
    public function syncWechatUserInfo(array $params): array
    {
        $code = (string) ($params['code'] ?? '');
        if ($code === '') {
            throw new \Exception('授权码不能为空', 400);
        }
        return [
            'code' => 200,
            'msg'  => '同步成功',
            'data' => $this->getUserInfoByCode($code),
        ];
    }

    /**
     * 公众号 code 换取标准化用户信息（供第三方登录复用）
     */
    public function getUserInfoByCode(string $code, array $config = []): array
    {
        if ($config === []) {
            $config = $this->configService->get(ThirdPartyPlatform::WECHAT_OA);
        }
        if (empty($config['app_id']) || empty($config['app_secret'])) {
            throw new \Exception('微信公众号配置未完成', 500);
        }

        $token = $this->getAccessTokenByCode($code, (string) $config['app_id'], (string) $config['app_secret']);
        $user  = $this->getUserInfoByToken((string) $token['access_token'], (string) $token['openid']);

        return [
            'openid'        => (string) ($token['openid'] ?? ''),
            'unionid'       => (string) ($token['unionid'] ?? $user['unionid'] ?? ''),
            'nickname'      => $user['nickname'] ?? '',
            'avatar'        => $user['headimgurl'] ?? '',
            'gender'        => (int) ($user['sex'] ?? 0),
            'country'       => $user['country'] ?? '',
            'province'      => $user['province'] ?? '',
            'city'          => $user['city'] ?? '',
            'access_token'  => (string) ($token['access_token'] ?? ''),
            'refresh_token' => (string) ($token['refresh_token'] ?? ''),
        ];
    }

    /**
     * 获取微信 JSSDK 配置
     */
    public function getWechatJssdkConfig(array $params): array
    {
        $url = (string) ($params['url'] ?? '');
        if ($url === '') {
            throw new \Exception('URL不能为空', 400);
        }

        $config = $this->configService->get(ThirdPartyPlatform::WECHAT_OA);
        $appId  = (string) ($config['app_id'] ?? '');
        if ($appId === '') {
            throw new \Exception('微信配置未完成', 500);
        }

        $ticket    = $this->getJsapiTicket();
        $nonceStr  = $this->generateNonceStr();
        $timestamp = time();

        return [
            'code' => 200,
            'msg'  => '获取成功',
            'data' => [
                'appId'     => $appId,
                'timestamp' => $timestamp,
                'nonceStr'  => $nonceStr,
                'signature' => $this->generateSignature($ticket, $nonceStr, $timestamp, $url),
                'url'       => $url,
            ],
        ];
    }

    private function getAccessTokenByCode(string $code, string $appId, string $appSecret): array
    {
        $data = json_decode($this->httpGet('https://api.weixin.qq.com/sns/oauth2/access_token', [
            'appid'      => $appId,
            'secret'     => $appSecret,
            'code'       => $code,
            'grant_type' => 'authorization_code',
        ]), true);
        if (!is_array($data) || empty($data['access_token']) || empty($data['openid'])) {
            throw new \Exception('微信授权失败：' . ($data['errmsg'] ?? '未知错误'), 400);
        }
        return $data;
    }

    private function getUserInfoByToken(string $accessToken, string $openid): array
    {
        $data = json_decode($this->httpGet('https://api.weixin.qq.com/sns/userinfo', [
            'access_token' => $accessToken,
            'openid'       => $openid,
            'lang'         => 'zh_CN',
        ]), true);
        if (!is_array($data) || empty($data['openid'])) {
            throw new \Exception('获取微信用户信息失败', 400);
        }
        return $data;
    }

    private function getJsapiTicket(): string
    {
        $cacheKey = 'wechat_jsapi_ticket';
        $ticket   = Redis::get($cacheKey);
        if ($ticket) {
            return (string) $ticket;
        }

        $data = json_decode($this->httpGet('https://api.weixin.qq.com/cgi-bin/ticket/getticket', [
            'access_token' => $this->getAccessToken(),
            'type'         => 'jsapi',
        ]), true);
        if (!is_array($data) || (int) ($data['errcode'] ?? -1) !== 0 || empty($data['ticket'])) {
            throw new \Exception('获取 JSSDK ticket 失败', 500);
        }

        Redis::setex($cacheKey, 7200, (string) $data['ticket']);
        return (string) $data['ticket'];
    }

    private function getAccessToken(): string
    {
        $cacheKey    = 'wechat_access_token';
        $accessToken = Redis::get($cacheKey);
        if ($accessToken) {
            return (string) $accessToken;
        }

        $config = $this->configService->get(ThirdPartyPlatform::WECHAT_OA);
        if (empty($config['app_id']) || empty($config['app_secret'])) {
            throw new \Exception('微信公众号配置未完成', 500);
        }

        $data = json_decode($this->httpGet('https://api.weixin.qq.com/cgi-bin/token', [
            'grant_type' => 'client_credential',
            'appid'      => $config['app_id'],
            'secret'     => $config['app_secret'],
        ]), true);
        if (!is_array($data) || empty($data['access_token'])) {
            throw new \Exception('获取微信 access_token 失败', 500);
        }

        Redis::setex($cacheKey, 7200, (string) $data['access_token']);
        return (string) $data['access_token'];
    }

    private function generateNonceStr(int $length = 16): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $str   = '';
        for ($i = 0; $i < $length; $i++) {
            $str .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $str;
    }

    private function generateSignature(string $ticket, string $nonceStr, int $timestamp, string $url): string
    {
        $string = "jsapi_ticket={$ticket}&noncestr={$nonceStr}&timestamp={$timestamp}&url={$url}";
        return sha1($string);
    }

    private function httpGet(string $url, array $params = []): string
    {
        if ($params) {
            $url .= '?' . http_build_query($params);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        return is_string($response) ? $response : '';
    }
}
