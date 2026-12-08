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
namespace core\communication\email;

use app\service\admin\system\config\ConfigService as AdminConfigService;
use core\communication\template\MessageTemplateFacade;
use core\foundation\exception\handler\AdminException;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use support\Container;

/**
 * 邮件服务
 *
 * @author Mr.April
 * @since  1.0
 */
class MailService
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
     * config 表中存储邮件配置的 code
     */
    const SETTING_CONFIG_CODE = 'email';

    protected ?PHPMailer $mailer;
    protected string $groupCode;
    protected bool $relayConfigured = false;
    protected array $directConfig = [];
    protected bool $directRetryAttempted = false;

    public function __construct($host = null, $username = null, $password = null, $port = null, $encryption = null, string $groupCode = 'default')
    {
        $this->groupCode = $groupCode;
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('PHP OpenSSL extension is not installed or enabled.');
        }
        if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            throw new \RuntimeException('请执行 composer require phpmailer/phpmailer');
        }
        $this->mailer = new PHPMailer(true); // 使用异常处理
        $this->configure($host, $username, $password, $port, $encryption);
    }

    /**
     * 根据 group_code 决议对应的 ConfigService 实例
     */
    private function resolveConfigService(): object
    {
        $class = self::CONFIG_SERVICE_MAP[$this->groupCode] ?? AdminConfigService::class;
        return Container::make($class);
    }

    protected function configure(
        ?string $host = null,
        ?string $username = null,
        ?string $password = null,
        ?string $port = null,
        ?string $encryption = null,
        bool $forceDirect = false
    ): void {
        $configService = $this->resolveConfigService();
        $config        = $configService->config(self::SETTING_CONFIG_CODE, [], ['group_code' => $this->groupCode]);
        if (empty($config) || empty($config['Host']) || empty($config['Username'])) {
            throw new \RuntimeException('邮件服务未配置，请在后台系统设置中配置 SMTP 参数');
        }
        $relayHost = getenv('SMTP_HOST_OVERRIDE') ?: ($_ENV['SMTP_HOST_OVERRIDE'] ?? '');
        $relayPort = getenv('SMTP_PORT_OVERRIDE') ?: ($_ENV['SMTP_PORT_OVERRIDE'] ?? '');

        // 顺序必须与 configure() 参数一致：host, username, password, port, encryption
        $this->directConfig = [
            $host ?? $config['Host'],
            $username ?? $config['Username'],
            $password ?? $config['Password'],
            (string) ($port ?? $config['Port']),
            $encryption ?? $config['SMTPSecure'],
        ];
        $this->relayConfigured = $relayHost !== '' && !$forceDirect;

        $this->mailer->isSMTP(); // 使用 SMTP
        $this->mailer->Host       = $host ?? ($this->relayConfigured ? $relayHost : $config['Host']); // 显式参数 > 本地中继 > 后台配置
        $this->mailer->SMTPAuth   = true; // 启用 SMTP 身份验证
        $this->mailer->Username   = $username ?? $config['Username']; // 默认 SMTP 用户名
        $this->mailer->Password   = $password ?? $config['Password']; // 默认 SMTP 密码
        $this->mailer->SMTPSecure = $encryption ?? $config['SMTPSecure']; // 默认加密方式
        $this->mailer->Port       = (int) ($port ?? ($this->relayConfigured && $relayPort !== '' ? $relayPort : $config['Port'])); // 默认 TCP 端口号
        $this->mailer->Timeout    = 10; // 避免 SMTP 不可达时长时间阻塞调用方
        if ($this->relayConfigured) {
            // 本地中继地址与 SMTP 证书域名不同，保留原主机名做证书校验
            $this->mailer->SMTPOptions = ['ssl' => ['peer_name' => (string) $config['Host']]];
        }
    }

    /**
     * @param string $to       收件人邮箱
     * @param string $subject  主题
     * @param string $content  内容
     * @param string $fromName 发件人显示名称
     *
     * @return true|array
     * @throws \core\foundation\exception\handler\AdminException
     */
    public function send(string $to, string $subject, string $content, string $fromName = ''): true|array
    {
        try {
            // 设置发件人 - 使用SMTP用户名作为发件人地址，$fromName作为显示名称
            $this->mailer->setFrom($this->mailer->Username, $fromName);

            // 收件人
            $this->mailer->addAddress($to);

            // 邮件内容
            $this->mailer->isHTML(true); // 设置邮件格式为 HTML
            $this->mailer->CharSet = 'UTF-8'; // 设置字符编码为 UTF-8
            $this->mailer->Subject = $subject;
            $this->mailer->Body    = $content;

            // 发送邮件
            $this->mailer->send();
            return true; // 发送成功
        } catch (Exception $e) {
            $message = $e->getMessage();
            // 本地中继不可用时，自动回退到后台配置的 SMTP 地址重试一次
            if (
                $this->relayConfigured
                && !$this->directRetryAttempted
                && str_contains($message, 'Could not connect to SMTP host')
            ) {
                $this->directRetryAttempted = true;
                $this->relayConfigured      = false;
                $this->configure(
                    $this->directConfig[0],
                    $this->directConfig[1],
                    $this->directConfig[2],
                    $this->directConfig[3],
                    $this->directConfig[4],
                    true
                );
                $this->mailer->clearAddresses();
                return $this->send($to, $subject, $content, $fromName);
            }
            return throw new AdminException($message);// 发送失败，返回错误信息
        }
    }

    /**
     * 基于统一模板机制发送邮件
     *
     * $code 为 options['template'] 的兼容快捷参数，非 null 时覆盖 options。
     */
    public function sendWithTemplate(string $to, ?string $code, array $vars, array $options = []): true|array
    {
        if ($code !== null) {
            $options['template'] = $code;
        }
        if (isset($options['subject'])) {
            $options['subject'] = (string)$options['subject'];
        }

        $rendered = MessageTemplateFacade::render('email', $code, $vars, $options);
        if ($rendered === null) {
            throw new AdminException('邮件模板未找到');
        }

        return $this->send(
            $to,
            (string)($rendered['subject'] ?? ''),
            (string)($rendered['content'] ?? ''),
            (string)($options['from_name'] ?? '')
        );
    }
}
