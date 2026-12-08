<?php
declare(strict_types=1);

namespace core\communication\template\event;

use core\communication\template\contract\TemplateProviderInterface;
use core\communication\template\MessageTemplate;
use core\foundation\base\BaseEvent;

/**
 * 消息模板注册事件
 *
 * 框架与插件通过监听器向该事件注册静态模板或自定义 Provider。
 */
final class MessageTemplateRegisterEvent extends BaseEvent
{
    public const EVENT_NAME = 'communication.template.register';

    /** @var MessageTemplate[] */
    private array $templates = [];

    /** @var TemplateProviderInterface[] */
    private array $providers = [];

    public function getEventName(): string
    {
        return self::EVENT_NAME;
    }

    public function addTemplate(MessageTemplate|array $template): void
    {
        $item = $template instanceof MessageTemplate ? $template : MessageTemplate::fromArray($template);
        $this->templates[$item->channel . '|' . $item->source . '|' . $item->code] = $item;
    }

    /** @param TemplateProviderInterface|class-string $provider */
    public function addProvider(TemplateProviderInterface|string $provider): void
    {
        if (is_string($provider)) {
            $provider = new $provider();
        }
        if (!$provider instanceof TemplateProviderInterface) {
            throw new \InvalidArgumentException('模板 Provider 必须实现 TemplateProviderInterface');
        }
        $source = $provider->source();
        if (isset($this->providers[$source])) {
            throw new \InvalidArgumentException('模板来源重复注册: ' . $source);
        }
        $this->providers[$source] = $provider;
    }

    /** @return MessageTemplate[] */
    public function getTemplates(): array
    {
        return array_values($this->templates);
    }

    /** @return TemplateProviderInterface[] */
    public function getProviders(): array
    {
        return array_values($this->providers);
    }
}
