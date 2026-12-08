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
use core\communication\template\MessageTemplateFacade;
use core\foundation\exception\handler\AdminException;
use Overtrue\EasySms\EasySms;
use Overtrue\EasySms\Exceptions\NoGatewayAvailableException;
use support\Container;

/**
 * 短信发送-腾讯
 *
 * @author Mr.April
 * @since  1.0
 */
class TencentSmsService
{

    /**
     * group_code → ConfigService 类名映射
     */
    private const CONFIG_SERVICE_MAP = [
        'default'  => AdminConfigService::class,
        'platform' => AdminConfigService::class,
        'setting'  => AdminConfigService::class,
    ];

    /**
     * config 表中存储短信配置的 code
     */
    const SETTING_CONFIG_CODE = 'sms';
    protected ?EasySms $easySms;
    protected string $groupCode;

    /**
     * @param string $groupCode 配置作用域，默认 'default'（后台短信设置），兼容 'setting'/'platform'
     */
    public function __construct(string $groupCode = 'default')
    {
        $this->groupCode = $groupCode;
        $configService   = $this->resolveConfigService();
        $config          = $configService->config(self::SETTING_CONFIG_CODE, [], ['group_code' => $this->groupCode]);
        if ($this->groupCode === 'default' && empty($config['access_key']) && empty($config['app_id'])) {
            $config = $configService->config(self::SETTING_CONFIG_CODE, [], ['group_code' => 'setting']);
        }
        $sdkAppId        = trim((string)($config['sdk_app_id'] ?? $config['app_id'] ?? ''));
        $secretId        = trim((string)($config['secret_id'] ?? $config['access_key'] ?? ''));
        $secretKey       = trim((string)($config['secret_key'] ?? $config['app_key'] ?? ''));
        $signName        = trim((string)($config['sign_name'] ?? ''));
        $this->easySms   = new EasySms([
            'default' => [
                'gateways' => ['qcloud'],
            ],
            'gateways' => [
                'qcloud' => [
                    'sdk_app_id' => $sdkAppId,//腾讯云短信 Sdk App ID
                    'secret_id'  => $secretId,//腾讯云 SecretId
                    'secret_key' => $secretKey,//腾讯云 SecretKey
                    'sign_name'  => $signName,//短信签名
                ],
            ],
        ]);
    }

    /**
     * 根据 group_code 决议对应的 ConfigService 实例
     */
    private function resolveConfigService(): object
    {
        $class = self::CONFIG_SERVICE_MAP[$this->groupCode] ?? AdminConfigService::class;
        return Container::make($class);
    }

    /**
     * @param string|int $to       手机号码
     * @param string     $template 短信模板CODE
     * @param array      $data     ['变量1' => '值1','变量2' => '值2']
     *
     * @return array
     */
    public function send(string|int $to, string $template, array $data = []): array
    {
        try {
            return $this->easySms->send($to, [
                'template' => $template,
                'data'     => $data,
            ]);
        } catch (NoGatewayAvailableException $e) {
            $details = [];
            foreach ($e->getExceptions() as $gateway => $exception) {
                $details[] = $gateway . ': ' . $exception->getMessage();
            }
            throw new AdminException($details ? implode('; ', $details) : $e->getMessage());
        } catch (\Exception $e) {
            throw new AdminException($e->getMessage());
        }
    }

    /**
     * 基于统一模板机制发送腾讯云短信
     *
     * $code 非 null 时覆盖 options['template']；未指定模板码时按配置优先级回退。
     */
    public function sendWithTemplate(string|int $to, ?string $code, array $vars, array $options = []): array
    {
        if ($code !== null) {
            $options['template'] = $code;
        }
        $options['gateway'] = $options['gateway'] ?? 'tencent';

        $rendered = MessageTemplateFacade::render('sms', $code, $vars, $options);
        if ($rendered === null || empty($rendered['template_id'])) {
            throw new AdminException('短信模板未找到');
        }

        return $this->send($to, (string)$rendered['template_id'], (array)($rendered['data'] ?? []));
    }
}
