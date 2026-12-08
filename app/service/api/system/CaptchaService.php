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
namespace app\service\api\system;

use app\model\system\config\Config;
use app\service\admin\system\config\ConfigService as AdminConfigService;
use core\communication\sms\AliSmsService;
use core\communication\sms\DypnsSmsService;
use core\communication\template\exception\TemplateNotFoundException;
use core\communication\template\MessageTemplateFacade;
use core\foundation\base\BaseService;
use support\Container;
use support\Log;
use support\Redis;
use Webman\Http\Request;

/**
 * 验证码服务
 */
class CaptchaService extends BaseService
{
    /**
     * 获取验证码图片
     */
    public function getCaptchaImage(): array
    {
        // 生成验证码
        $captcha = $this->generateCaptcha();
        
        // 存储验证码到Redis，5分钟过期
        Redis::setex('captcha:' . $captcha['key'], 300, $captcha['code']);
        
        return [
            'code' => 200,
            'msg' => '获取成功',
            'data' => [
                'captcha_key' => $captcha['key'],
                'captcha_image' => $captcha['image'],
                'expire_time' => 300
            ]
        ];
    }

    /**
     * 发送短信验证码
     */
    public function sendSmsCode(string $type): array
    {
        $request = \request();
        $mobile = $request->post('mobile');
        
        if (empty($mobile)) {
            throw new \Exception('手机号不能为空', 400);
        }
        
        // 验证手机号格式
        if (!preg_match('/^1[3-9]\\d{9}$/', $mobile)) {
            throw new \Exception('手机号格式不正确', 400);
        }
        
        // 检查发送频率
        $lastSendTime = Redis::get('sms_last_send:' . $mobile);
        if ($lastSendTime && time() - $lastSendTime < 60) {
            throw new \Exception('发送过于频繁，请稍后再试', 429);
        }
        
        // 生成验证码
        $code = sprintf('%06d', mt_rand(0, 999999));
        
        // 存储验证码到Redis，10分钟过期
        $cacheKey = 'sms_code:' . $mobile;
        Redis::setex($cacheKey, 600, $code);
        
        // 记录发送时间
        Redis::setex('sms_last_send:' . $mobile, 60, time());
        
        // 发送短信（这里应该调用短信服务商API）
        $this->sendSms($mobile, $code, $type);
        
        return [
            'code' => 0,
            'msg' => '验证码发送成功'
        ];
    }

    /**
     * 生成验证码
     */
    private function generateCaptcha(): array
    {
        // 生成随机验证码
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= $chars[mt_rand(0, strlen($chars) - 1)];
        }
        
        // 生成唯一key
        $key = md5(uniqid() . microtime(true));
        
        // 这里应该生成验证码图片，暂时返回模拟数据
        $image = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        
        return [
            'key' => $key,
            'code' => $code,
            'image' => $image
        ];
    }

    /**
     * 发送短信
     */
    private function sendSms(string $mobile, string $code, string $type): void
    {
        $mode = strtolower(trim((string)($this->getSmsConfig()['mode'] ?? '')));

        // 个人开发者测试路线：使用号码认证服务的赠送签名/模板，不需要企业资质
        if ($mode === 'dypns' || $mode === 'dypns_test') {
            $templateCode = '';
            $templateKey  = $this->dypnsTemplateKey($type);
            try {
                $rendered = MessageTemplateFacade::render(
                    'sms',
                    $templateKey,
                    ['code' => $code, 'min' => 10],
                    ['source' => 'system', 'gateway' => 'dypns']
                );
                $templateCode = trim((string)($rendered['template_id'] ?? ''));
            } catch (TemplateNotFoundException) {
                // 默认模板尚未同步时，继续走配置中的 dypns_template_code
            }

            try {
                /** @var DypnsSmsService $smsService */
                $smsService = Container::make(DypnsSmsService::class);
                $smsService->send($mobile, $code, 10, $templateCode !== '' ? $templateCode : null);
                Log::info('短信发送成功', [
                    'mobile'        => $mobile,
                    'scene'         => $type,
                    'mode'          => $mode,
                    'template_code' => $templateCode !== '' ? $templateCode : 'config',
                ]);
            } catch (\Throwable $e) {
                Log::warning('短信网关发送失败，使用本地验证码', [
                    'mobile' => $mobile,
                    'scene'  => $type,
                    'code'   => $code,
                    'error'  => $e->getMessage(),
                ]);
            }
            return;
        }

        // 模板正文由注册模板/数据库种子模板提供，服务层只传场景与变量
        try {
            $rendered = MessageTemplateFacade::render(
                'sms',
                null,
                ['code' => $code],
                ['source' => 'system', 'scene' => $type, 'gateway' => 'aliyun']
            );
        } catch (TemplateNotFoundException) {
            Log::info("短信发送: {$mobile} - 验证码 {$code}，场景 {$type}");
            return;
        }

        if ($rendered === null || empty($rendered['template_id'])) {
            Log::info("短信发送: {$mobile} - 验证码 {$code}，场景 {$type}（无模板，本地记录）");
            return;
        }

        try {
            /** @var AliSmsService $smsService */
            $smsService = Container::make(AliSmsService::class);
            $smsService->send($mobile, (string)$rendered['template_id'], (array)($rendered['data'] ?? []));
            Log::info('短信发送成功', [
                'mobile'      => $mobile,
                'scene'       => $type,
                'template_id' => $rendered['template_id'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('短信网关发送失败，使用本地验证码', [
                'mobile' => $mobile,
                'scene'  => $type,
                'code'   => $code,
                'error'  => $e->getMessage(),
            ]);
        }
    }

    /**
     * 将验证码场景映射到 dypns 默认模板键
     */
    private function dypnsTemplateKey(string $scene): string
    {
        return match ($scene) {
            'register', 'third_party_register' => 'dypns.sms.login',
            'update_phone', 'update_mobile', 'change_mobile' => 'dypns.sms.update_phone',
            'reset_password', 'forgot_password' => 'dypns.sms.reset_password',
            'bind_mobile', 'bind_phone' => 'dypns.sms.bind_mobile',
            'verify_bind_mobile', 'verify_phone' => 'dypns.sms.verify_bind_mobile',
            default => 'dypns.sms.login',
        };
    }

    /**
     * 读取短信配置
     */
    private function getSmsConfig(): array
    {
        /** @var AdminConfigService $configService */
        $configService = Container::make(AdminConfigService::class);
        $config        = $configService->config('sms', [], ['group_code' => 'default']);

        return is_array($config) ? $config : [];
    }
}