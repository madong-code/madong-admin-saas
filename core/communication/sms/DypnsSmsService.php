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
namespace core\communication\sms;

use app\service\admin\system\config\ConfigService as AdminConfigService;
use core\foundation\exception\handler\AdminException;
use support\Container;

/**
 * 短信认证服务-号码认证（个人开发者路线）
 *
 * 使用 dypnsapi 的 SendSmsVerifyCode，系统赠送签名与模板，
 * 不需要企业资质，也不需要使用 dysmsapi 的短信签名。
 */
class DypnsSmsService
{
    private const ENDPOINT = 'https://dypnsapi.aliyuncs.com/';
    private const VERSION  = '2017-05-25';

    /**
     * 发送验证码短信
     *
     * @param string      $mobile       手机号
     * @param string      $code         验证码，4~6 位数字
     * @param int         $validMinutes 有效期（分钟）
     * @param null|string $templateCode 覆盖配置中的运营商模板编码
     */
    public function send(
        string $mobile,
        string $code,
        int $validMinutes = 10,
        ?string $templateCode = null
    ): array {
        $config       = $this->getConfig();
        $accessKey    = trim((string)($config['access_key'] ?? $config['app_id'] ?? ''));
        $secretKey    = trim((string)($config['secret_key'] ?? $config['app_key'] ?? ''));
        $signName     = trim((string)($config['dypns_sign_name'] ?? $config['sign_name'] ?? ''));
        $overrideCode = $templateCode === null ? '' : trim($templateCode);
        $templateCode = $overrideCode !== ''
            ? $overrideCode
            : trim((string)($config['dypns_template_code'] ?? $config['template_code'] ?? ''));

        if ($accessKey === '' || $secretKey === '' || $signName === '' || $templateCode === '') {
            throw new AdminException('短信认证配置不完整：access_key/secret_key/dypns_sign_name/dypns_template_code');
        }

        if (!preg_match('/^\d{4,6}$/', $code)) {
            throw new AdminException('短信验证码必须是 4~6 位数字');
        }

        $params = [
            'Action'           => 'SendSmsVerifyCode',
            'Version'          => self::VERSION,
            'RegionId'         => 'cn-hangzhou',
            'AccessKeyId'      => $accessKey,
            'Timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
            'SignatureMethod'  => 'HMAC-SHA1',
            'SignatureVersion' => '1.0',
            'SignatureNonce'   => bin2hex(random_bytes(8)),
            'PhoneNumber'      => $mobile,
            'CountryCode'      => '86',
            'SignName'         => $signName,
            'TemplateCode'     => $templateCode,
            'TemplateParam'    => json_encode([
                'code' => $code,
                'min'  => (string)$validMinutes,
            ], JSON_UNESCAPED_UNICODE),
            'CodeType'         => 1,
            'CodeLength'       => strlen($code),
            'ValidTime'        => $validMinutes * 60,
            'Interval'         => 60,
            'DuplicatePolicy'  => 1,
            'ReturnVerifyCode' => 'false',
        ];

        $result = $this->request($params, $accessKey, $secretKey);
        if (($result['Code'] ?? '') !== 'OK') {
            throw new AdminException((string)($result['Message'] ?? '短信发送失败'));
        }

        return $result;
    }

    /**
     * 读取短信配置
     */
    private function getConfig(): array
    {
        /** @var AdminConfigService $configService */
        $configService = Container::make(AdminConfigService::class);
        $config        = $configService->config('sms', [], ['group_code' => 'default']);

        return is_array($config) ? $config : [];
    }

    /**
     * 发起阿里云 RPC 请求
     */
    private function request(array $params, string $accessKey, string $secretKey): array
    {
        ksort($params);
        $query = implode('&', array_map(
            static fn(string $key, mixed $value): string => rawurlencode($key) . '=' . rawurlencode((string)$value),
            array_keys($params),
            array_values($params)
        ));

        $stringToSign = 'POST&' . rawurlencode('/') . '&' . rawurlencode($query);
        $signature    = base64_encode(hash_hmac('sha1', $stringToSign, $secretKey . '&', true));
        $body         = $query . '&Signature=' . rawurlencode($signature);

        $curl = curl_init(self::ENDPOINT);
        curl_setopt_array($curl, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($curl);
        if ($response === false) {
            $error = curl_error($curl);
            curl_close($curl);
            throw new AdminException('短信认证请求失败：' . $error);
        }
        curl_close($curl);

        return $this->parseResponse((string)$response);
    }

    /**
     * 阿里云返回可能是 JSON，也可能是 XML
     */
    private function parseResponse(string $response): array
    {
        $decoded = json_decode($response, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $previous = libxml_use_internal_errors(true);
        $xml      = simplexml_load_string($response);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            return ['Message' => $response];
        }

        return json_decode(json_encode($xml), true) ?: [];
    }
}
