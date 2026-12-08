<?php
declare(strict_types=1);

namespace core\communication\template\listener;

use core\communication\template\event\MessageTemplateRegisterEvent;
use core\foundation\base\BaseListener;

/**
 * 框架内置模板注册
 */
final class FrameworkTemplateListener extends BaseListener
{
    protected function process($event): void
    {
        if (!$event instanceof MessageTemplateRegisterEvent) {
            return;
        }

        $base = dirname(__DIR__, 2);
        $files = [
            $base . '/email/templates/verification_code.php',
            $base . '/email/templates/auth_scenes.php',
            $base . '/sms/templates/auth_scenes.php',
            $base . '/sms/templates/dypns_scenes.php',
        ];

        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $data = require $file;
            // 兼容单模板文件与返回模板数组的文件
            $items = isset($data['channel']) ? [$data] : (array)$data;
            foreach ($items as $template) {
                $event->addTemplate($template);
            }
        }
    }
}
