<?php
declare(strict_types=1);

namespace core\communication\template;

/**
 * 统一消息模板 DTO
 *
 * 所有来源（数据库、事件注册、运营商、插件 Provider、inline）都归一化为该结构。
 */
final class MessageTemplate
{
    public function __construct(
        public readonly string $channel,
        public readonly string $code,
        public readonly string $source,
        public readonly string $origin,
        public readonly bool $managed,
        public readonly int $priority,
        public readonly ?string $title = null,
        public readonly ?string $subject = null,
        public readonly ?string $content = null,
        public readonly ?string $templateId = null,
        public readonly ?string $payloadTemplate = null,
        public readonly ?string $webhookUrl = null,
        public readonly ?string $buttonTemplate = null,
        public readonly ?string $url = null,
        public readonly ?string $uniUrl = null,
        public readonly ?string $image = null,
        public readonly bool $enabled = true,
        public readonly array $extra = []
    ) {
    }

    /**
     * 从数组/数据库模型数组构造
     */
    public static function fromArray(array $data): self
    {
        $channel = (string)($data['channel'] ?? $data['type'] ?? 'system');
        $source  = (string)($data['source'] ?? 'system');
        $payload = $data['payload_template'] ?? $data['payloadTemplate'] ?? null;
        if (is_array($payload)) {
            $payload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        }

        return new self(
            channel: $channel,
            code: (string)($data['code'] ?? $data['key'] ?? ''),
            source: $source,
            origin: (string)($data['origin'] ?? self::deriveOrigin($source)),
            managed: (bool)($data['managed'] ?? $source === 'user'),
            priority: (int)($data['priority'] ?? 100),
            title: self::nullableString($data['title'] ?? null),
            subject: self::nullableString($data['subject'] ?? $data['title'] ?? null),
            content: self::nullableString($data['content'] ?? $data['content_template'] ?? null),
            templateId: self::nullableString($data['template_id'] ?? $data['templateId'] ?? null),
            payloadTemplate: self::nullableString($payload),
            webhookUrl: self::nullableString($data['webhook_url'] ?? null),
            buttonTemplate: self::nullableString($data['button_template'] ?? null),
            url: self::nullableString($data['url'] ?? null),
            uniUrl: self::nullableString($data['uni_url'] ?? null),
            image: self::nullableString($data['image'] ?? null),
            enabled: (bool)($data['enabled'] ?? true),
            extra: (array)($data['extra'] ?? []),
        );
    }

    /**
     * 生成覆盖部分字段后的副本
     */
    public function with(array $overrides): self
    {
        return self::fromArray(array_merge($this->toArray(), $overrides));
    }

    public function toArray(): array
    {
        return [
            'channel'         => $this->channel,
            'code'            => $this->code,
            'source'          => $this->source,
            'origin'          => $this->origin,
            'managed'         => $this->managed,
            'priority'        => $this->priority,
            'title'           => $this->title,
            'subject'         => $this->subject,
            'content'         => $this->content,
            'template_id'     => $this->templateId,
            'payload_template'=> $this->payloadTemplate,
            'webhook_url'     => $this->webhookUrl,
            'button_template' => $this->buttonTemplate,
            'url'             => $this->url,
            'uni_url'         => $this->uniUrl,
            'image'           => $this->image,
            'enabled'         => $this->enabled,
            'extra'           => $this->extra,
        ];
    }

    private static function deriveOrigin(string $source): string
    {
        return match ($source) {
            'inline' => 'inline',
            'operator' => 'operator',
            'user' => 'database',
            default => str_starts_with($source, 'plugin:') ? 'event' : 'custom',
        };
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string)$value;
    }
}
