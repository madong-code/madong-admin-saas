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
namespace app\service\admin\system\config;

use app\model\content\message\Template;
use core\business\tenant\context\TenantContext;
use core\communication\email\MailService;
use core\communication\sms\AliSmsService;
use core\communication\sms\DypnsSmsService;
use core\communication\sms\TencentSmsService;
use core\communication\template\MessageTemplateFacade;
use core\foundation\base\BaseService;
use core\foundation\exception\handler\AdminException;
use core\infrastructure\logger\Logger;
use support\Container;
use support\Redis;

/**
 * 系统配置连通性测试服务
 */
class ConfigTestService extends BaseService
{
    private const RATE_LIMIT_TTL = 60;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * 测试邮件配置
     *
     * 模板优先级：所选模板 -> 系统默认邮件模板 -> 内置测试正文。
     */
    public function testEmail(string $email, string $templateKey = ''): array
    {
        $email = $this->normalizeEmail($email);
        if ($email === '') {
            throw new AdminException('请输入测试邮箱');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AdminException('邮箱格式不正确');
        }

        $templateKey = trim($templateKey);
        $this->checkRateLimit('email', $email . '|' . $templateKey);

        $config = $this->getConfig('email');
        if (empty($config['Host']) || empty($config['Username'])) {
            throw new AdminException('邮件服务未配置，请先保存 SMTP 参数');
        }

        /** @var MailService $mailService */
        $mailService = Container::make(MailService::class);
        $fromName    = (string)($config['FromName'] ?? '');
        $vars        = [
            'email'         => $email,
            'code'          => '123456',
            'site_name'     => '',
            'scene_subject' => '系统配置测试邮件',
        ];

        $lastError = '';
        $used      = null;
        foreach ($this->emailTemplateCandidates($templateKey) as $candidate) {
            try {
                if ($candidate['code'] === null) {
                    $subject = '系统配置测试邮件';
                    $content = '<p>这是一封系统配置测试邮件，收到即表示邮件服务配置可用。</p>';
                } else {
                    $rendered = MessageTemplateFacade::render('email', $candidate['code'], $vars);
                    if ($rendered === null || trim((string)($rendered['content'] ?? '')) === '') {
                        throw new AdminException('邮件模板未找到或内容为空');
                    }
                    $subject = (string)($rendered['subject'] ?? '系统配置测试邮件');
                    $content = (string)$rendered['content'];
                }

                $mailService->send($email, $subject, $content, $fromName);
                $used = $candidate;
                break;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                Logger::warning('邮件测试模板发送失败，尝试下一级模板', [
                    'email'    => $this->maskEmail($email),
                    'template' => $candidate['code'] ?? 'fallback',
                    'source'   => $candidate['from'],
                    'error'    => $lastError,
                ]);
            }
        }

        if (!$used) {
            throw new AdminException('邮件发送失败：' . $lastError);
        }

        return [
            'channel'         => 'email',
            'target'          => $this->maskEmail($email),
            'template'        => $used['code'] ?? '',
            'template_source' => $used['from'],
            'message'         => '测试邮件已提交发送',
        ];
    }

    /**
     * 测试短信配置
     *
     * 路由按当前短信平台选择：tencent -> 腾讯云；aliyun + dypns 模式 -> 阿里云号码认证；其他 -> 阿里云 dysms。
     * 模板优先级：所选模板 -> 系统默认短信模板 -> 运营商兜底模板。
     * 上一级发送失败时继续尝试下一级，全部失败才返回错误。
     */
    public function testSms(string $mobile, string $templateKey = ''): array
    {
        $mobile = trim($mobile);
        if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
            throw new AdminException('手机号格式不正确');
        }

        $templateKey = trim($templateKey);
        $this->checkRateLimit('sms', $mobile . '|' . $templateKey);

        $config   = $this->getConfig('sms');
        $platform = strtolower(trim((string)($config['platform'] ?? 'aliyun')));
        $mode     = strtolower(trim((string)($config['mode'] ?? '')));
        $isDypns  = $platform !== 'tencent' && ($mode === 'dypns' || $mode === 'dypns_test');
        $code     = sprintf('%06d', mt_rand(0, 999999));
        $route    = $isDypns ? 'dypns' : ($platform === 'tencent' ? 'tencent' : 'dysms');

        $candidates = $this->smsTemplateCandidates($templateKey, $config, $platform, $isDypns);
        if (!$candidates) {
            throw new AdminException('未找到可用的短信模板，请先配置短信模板或运营商模板编码');
        }

        $lastError = '';
        $used      = null;
        foreach ($candidates as $candidate) {
            try {
                if ($isDypns) {
                    /** @var DypnsSmsService $smsService */
                    $smsService = Container::make(DypnsSmsService::class);
                    $smsService->send($mobile, $code, 10, $candidate['code']);
                } elseif ($platform === 'tencent') {
                    /** @var TencentSmsService $smsService */
                    $smsService = Container::make(TencentSmsService::class);
                    $smsService->send($mobile, $candidate['code'], ['code' => $code]);
                } else {
                    /** @var AliSmsService $smsService */
                    $smsService = Container::make(AliSmsService::class);
                    $smsService->send($mobile, $candidate['code'], ['code' => $code]);
                }
                $used = $candidate;
                break;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                Logger::warning('短信测试模板发送失败，尝试下一级模板', [
                    'mobile'   => $this->maskMobile($mobile),
                    'route'    => $route,
                    'template' => $candidate['code'],
                    'source'   => $candidate['from'],
                    'error'    => $lastError,
                ]);
            }
        }

        if (!$used) {
            throw new AdminException('短信发送失败：' . $this->friendlySmsError($lastError));
        }

        return [
            'channel'         => 'sms',
            'target'          => $this->maskMobile($mobile),
            'route'           => $route,
            'template'        => $used['code'],
            'template_source' => $used['from'],
            'message'         => '测试短信已提交发送',
        ];
    }

    /**
     * 构建邮件模板候选：所选模板 -> 系统默认 -> 内置测试正文
     */
    private function emailTemplateCandidates(string $templateKey): array
    {
        $candidates = [];

        if ($templateKey !== '') {
            $candidates[] = ['code' => $templateKey, 'from' => 'selected'];
        }

        /** @var Template|null $default */
        $default = $this->templateQuery('email')
            ->where(static function ($query) {
                $query->where('is_system', 1)->orWhere('source', 'system');
            })
            ->orderBy('id')
            ->first();
        if ($default) {
            $code = trim((string)($default->key ?? ''));
            if ($code !== '') {
                $candidates[] = ['code' => $code, 'from' => 'system'];
            }
        }

        $defaultCode = trim((string) config('core.communication.template.defaults.email', ''));
        if ($defaultCode !== '') {
            $candidates[] = ['code' => $defaultCode, 'from' => 'system'];
        }

        $candidates[] = ['code' => null, 'from' => 'fallback'];

        $seen   = [];
        $result = [];
        foreach ($candidates as $candidate) {
            $key = $candidate['code'] === null ? '__fallback__' : $candidate['code'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key]  = true;
            $result[]    = $candidate;
        }
        return $result;
    }

    /**
     * 构建短信模板候选：所选模板 -> 系统默认 -> 运营商兜底
     */
    private function smsTemplateCandidates(
        string $templateKey,
        array $config,
        string $platform,
        bool $isDypns
    ): array {
        $candidates = [];
        $dypnsCodes = $isDypns ? $this->dypnsOperatorCodes() : [];

        if ($templateKey !== '') {
            /** @var Template|null $selected */
            $selected = $this->smsTemplateQuery()->where('key', $templateKey)->first();
            if ($selected) {
                $code = trim((string)($selected->template_id ?? ''));
                // dypns 只认号码认证的免申请模板，普通短信模板在该路线下必然报“签名或者模版无效”
                if ($code !== '' && (!$isDypns || in_array($code, $dypnsCodes, true))) {
                    $candidates[] = ['code' => $code, 'from' => 'selected'];
                }
            }
        }

        if ($isDypns) {
            // 号码认证接口对同一号码有 60 秒频控，连续换模板重试会再次触发限流，
            // 因此这里只取一个合法模板：已保存配置优先，否则取第一个免申请模板。
            $configured = trim((string)($config['dypns_template_code'] ?? ''));
            if ($configured !== '' && ($dypnsCodes === [] || in_array($configured, $dypnsCodes, true))) {
                $candidates[] = ['code' => $configured, 'from' => 'operator'];
            } elseif ($dypnsCodes !== []) {
                $candidates[] = ['code' => $dypnsCodes[0], 'from' => 'operator'];
            }
        } else {
            /** @var Template|null $default */
            $default = $this->smsTemplateQuery()
                ->where(static function ($query) {
                    $query->where('is_system', 1)->orWhere('source', 'system');
                })
                ->orderBy('id')
                ->first();
            if ($default) {
                $code = trim((string)($default->template_id ?? ''));
                if ($code !== '') {
                    $candidates[] = ['code' => $code, 'from' => 'system'];
                }
            }

            $operatorCode = trim((string)($config['template_code'] ?? ''));
            if ($operatorCode === '') {
                $gateways = (array) config('core.communication.template.gateways', []);
                $gateway  = $platform === 'tencent' ? 'tencent' : 'aliyun';
                $first    = $gateways[$gateway] ?? [];
                $first    = is_array($first) ? reset($first) : [];
                $operatorCode = trim((string)(is_array($first) ? ($first['template_id'] ?? '') : ''));
            }
            if ($operatorCode !== '') {
                $candidates[] = ['code' => $operatorCode, 'from' => 'operator'];
            }
        }

        $seen   = [];
        $result = [];
        foreach ($candidates as $candidate) {
            if (isset($seen[$candidate['code']])) {
                continue;
            }
            $seen[$candidate['code']] = true;
            $result[] = $candidate;
        }
        return $result;
    }

    /**
     * 号码认证免申请模板编码列表
     */
    private function dypnsOperatorCodes(): array
    {
        $gateways = (array) config('core.communication.template.gateways', []);
        $dypns    = $gateways['dypns'] ?? [];
        $codes    = [];
        foreach ((array) $dypns as $item) {
            $code = trim((string)(is_array($item) ? ($item['template_id'] ?? '') : $item));
            if ($code !== '') {
                $codes[] = $code;
            }
        }
        return array_values(array_unique($codes));
    }

    /**
     * 当前租户下启用的指定类型模板查询
     */
    private function templateQuery(string $type)
    {
        $query = Template::query()->where('type', $type)->where('enabled', 1);
        $tenantId = TenantContext::getTenantId();
        if ($tenantId !== null && $tenantId !== '') {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }
        return $query;
    }

    private function smsTemplateQuery()
    {
        return $this->templateQuery('sms');
    }

    /**
     * 读取已保存配置
     */
    private function getConfig(string $code): array
    {
        $config = $this->configService->config($code, [], ['group_code' => 'default']);
        return is_array($config) ? $config : [];
    }

    /**
     * 简单频控，避免测试入口被滥用
     */
    private function checkRateLimit(string $channel, string $target): void
    {
        $key = 'config_test:' . $channel . ':' . md5($target);
        if (Redis::get($key)) {
            throw new AdminException('测试发送过于频繁，请 60 秒后再试');
        }
        Redis::setex($key, self::RATE_LIMIT_TTL, 1);
    }

    /**
     * 将运营商返回的原始错误转换为用户可读提示，原始错误仅保留在日志中
     */
    private function friendlySmsError(string $error): string
    {
        $error = trim($error);
        if ($error === '') {
            return '短信服务暂时不可用，请稍后重试';
        }

        $normalized = strtolower($error);
        if (str_contains($normalized, 'frequency') || str_contains($normalized, 'rate limit')) {
            return '运营商号码认证频控：同一号码 60 秒内只能发送一次；若持续失败请到号码认证控制台查看频次设置或更换测试号码';
        }
        if (str_contains($error, '签名或者模版无效') || str_contains($normalized, 'invalid')) {
            return '当前模板与短信路线不匹配，请改用号码认证模板或检查模板编码';
        }

        if (preg_match('/[\x{4e00}-\x{9fa5}]/u', $error)) {
            return $error;
        }

        return '短信服务返回异常，请检查短信配置或稍后重试';
    }

    /**
     * 清理粘贴邮箱时常见的全角字符和零宽字符
     */
    private function normalizeEmail(string $email): string
    {
        $email = str_replace(
            ["\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", '＠', '。'],
            ['', '', '', '', '@', '.'],
            $email
        );
        return trim($email);
    }

    private function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return substr($name, 0, 2) . '***@' . $domain;
    }

    private function maskMobile(string $mobile): string
    {
        return substr($mobile, 0, 3) . '****' . substr($mobile, -4);
    }
}
