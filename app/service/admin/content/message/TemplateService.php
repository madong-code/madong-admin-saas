<?php
declare(strict_types=1);

/**
 *+------------------
 * madong - 消息模板服务
 *+------------------
 * Copyright (c) https://gitee.com/motion-code  All rights reserved.
 *+------------------
 * Author: Mr. April (405784684@qq.com)
 *+------------------
 * Official Website: https://madong.tech
 */

namespace app\service\admin\content\message;

use app\adminapi\CurrentUser;
use app\dao\content\message\MessageTemplateDao;
use app\enum\content\MessageTemplateType;
use app\model\content\message\DefinitionRel;
use app\model\content\message\Template;
use core\communication\template\MessageTemplateFacade;
use core\foundation\base\BaseService;
use core\foundation\exception\handler\AdminException;
use core\infrastructure\logger\Logger;

/**
 * 消息模板服务
 *
 * 模板是独立实体，通过中间表与消息定义多对多关联。
 * 一套模板可被多个消息定义复用。
 * 后台仅能新建 source=user；框架/插件种子模板可编辑但保留留痕。
 */
class TemplateService extends BaseService
{
    /** 首次编辑种子模板时保存的字段快照 */
    private const SEED_SNAPSHOT_FIELDS = [
        'type',
        'key',
        'template_id',
        'title',
        'content_template',
        'payload_template',
        'button_template',
        'url',
        'uni_url',
        'webhook_url',
        'image',
        'enabled',
        'push_rule',
        'minute',
    ];

    /** 种子模板恢复默认时允许从快照还原的字段 */
    private const SEED_RESTORE_FIELDS = [
        'template_id',
        'title',
        'content_template',
        'payload_template',
        'button_template',
        'url',
        'uni_url',
        'webhook_url',
        'image',
        'enabled',
        'push_rule',
        'minute',
    ];

    public function __construct(
        MessageTemplateDao $dao,
        private readonly CurrentUser $currentUser
    ) {
        $this->dao = $dao;
    }

    /**
     * 检查模板是否可删除（被关联或来源受保护则抛异常）
     *
     * @param array $ids
     * @throws AdminException
     */
    public function checkCanDelete(array $ids): void
    {
        if (empty($ids)) {
            return;
        }

        $protected = Template::whereIn('id', $ids)
            ->where(function ($query) {
                $query->whereNull('source')->orWhere('source', '!=', 'user');
            })
            ->count();
        if ($protected > 0) {
            throw new AdminException('框架/插件种子模板不可删除，仅后台自建模板可删除。');
        }

        $count = DefinitionRel::whereIn('template_id', $ids)->count();
        if ($count > 0) {
            throw new AdminException('该模板已被消息定义关联，无法删除。请先解除关联后再操作。');
        }
    }

    /**
     * 删除模板并清理缓存
     *
     * @param array $ids
     * @return int 删除条数
     */
    public function deleteTemplates(array $ids): int
    {
        $this->checkCanDelete($ids);
        $deleted = Template::whereIn('id', $ids)->delete();
        if ($deleted > 0) {
            MessageTemplateFacade::clearCache();
        }
        return $deleted;
    }

    /**
     * 后台可选的自定义模板：排除后台自建模板，保留框架/插件/自定义 Provider
     *
     * @return array<int,array<string,mixed>>
     */
    public function registeredTemplates(): array
    {
        return array_values(array_filter(
            MessageTemplateFacade::registeredTemplates(),
            static fn (array $item): bool => ($item['source'] ?? '') !== 'user',
        ));
    }

    /**
     * 模板渲染预览：inline 不落库，database/custom 按来源解析已注册模板
     */
    public function preview(array $data): array
    {
        $channel = trim((string)($data['type'] ?? 'system'));
        $allowed = array_map(static fn (MessageTemplateType $type): string => $type->value, MessageTemplateType::cases());
        if (!in_array($channel, $allowed, true)) {
            throw new AdminException('不支持的消息模板类型: ' . $channel);
        }

        $mode = trim((string)($data['mode'] ?? 'database'));
        if (!in_array($mode, ['database', 'inline', 'custom'], true)) {
            throw new AdminException('不支持的模板模式: ' . $mode);
        }

        $vars = $data['vars'] ?? [];
        if (is_string($vars)) {
            $decoded = json_decode($vars, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new AdminException('预览变量不是合法 JSON');
            }
            $vars = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($vars)) {
            $vars = [];
        }
        $vars = array_merge([
            'code'      => '123456',
            'nickname'  => '演示用户',
            'site_name' => 'madong.tech',
            'order_no'  => 'DEMO202612020001',
            'amount'    => '99.00',
            'event'     => 'order.paid',
            'url'       => 'https://madong.tech',
        ], $vars);

        $code = trim((string)($data['key'] ?? ''));
        $options = [];
        if ($mode === 'inline') {
            $content = (string)($data['inline_template'] ?? $data['content_template'] ?? '');
            if (trim($content) === '') {
                throw new AdminException('HTML 字符串模板内容不能为空');
            }
            $title = $data['title'] ?? null;
            $options = [
                'source'           => 'inline',
                'template'         => $content,
                'subject'          => $title,
                'title'            => $title,
                'payload_template' => $data['payload_template'] ?? null,
                'url'              => $data['url'] ?? $data['webhook_url'] ?? null,
            ];
            $code = null;
        } else {
            if ($code === '') {
                throw new AdminException('模板标识不能为空');
            }
            $source = trim((string)($data['source'] ?? ($mode === 'database' ? 'user' : '')));
            if ($source !== '') {
                $options['source'] = $source;
            }
        }

        $rendered = MessageTemplateFacade::render($channel, $code, $vars, $options);
        if ($rendered === null) {
            throw new AdminException('模板未命中，请检查类型、来源和模板标识');
        }

        return [
            'mode'     => $mode,
            'channel'  => $channel,
            'rendered' => $rendered,
        ];
    }

    /**
     * 保存模板（可选同步关联消息定义）
     *
     * @param array $data 模板数据
     * @param string|null $definitionId 可选，关联的消息定义ID
     *
     * @return \app\model\content\message\Template
     */
    public function saveTemplate(array $data, ?string $definitionId = null): \app\model\content\message\Template
    {
        // 移除非模板字段
        unset($data['definition_id']);

        // 后台新建模板固定为 user，禁止通过请求注入来源
        $data['source']     = 'user';
        $data['is_system']  = 0;
        $data['is_modified'] = 0;
        $data['modified_by'] = null;
        $data['seed_snapshot'] = null;

        if (empty($data['key'])) {
            throw new AdminException('模板标识不能为空');
        }

        $data['payload_template'] = $this->normalizePayloadTemplate($data['payload_template'] ?? null);
        $data = $this->normalizeTemplateIdForType($data, (string)($data['type'] ?? 'system'));
        $this->assertUnique($data['key'], $data['type'] ?? 'system', 'user');

        $model = $this->dao->save($data);

        // 如果指定了消息定义，创建中间表关联
        if ($definitionId) {
            DefinitionRel::firstOrCreate([
                'definition_id' => $definitionId,
                'template_id'   => $model->id,
            ]);
        }

        MessageTemplateFacade::clearCache();
        return $model;
    }

    /**
     * 更新模板：按来源决定可编辑范围，并维护种子模板留痕
     *
     * @param string|int $id
     * @param array $data
     * @return \app\model\content\message\Template
     */
    public function update(string|int $id, array $data): \app\model\content\message\Template
    {
        /** @var Template|null $model */
        $model = Template::find($id);
        if (!$model) {
            throw new AdminException('模板不存在');
        }

        unset($data['id'], $data['source'], $data['is_system'], $data['is_modified'], $data['modified_by'], $data['seed_snapshot']);
        if (array_key_exists('payload_template', $data)) {
            $data['payload_template'] = $this->normalizePayloadTemplate($data['payload_template']);
        }

        $source = (string)($model->source ?? 'user');
        if ($source === 'user') {
            $key  = (string)($data['key'] ?? $model->key ?? '');
            $type = (string)($data['type'] ?? $model->type ?? 'system');
            if (empty($key)) {
                throw new AdminException('模板标识不能为空');
            }
            $this->assertUnique($key, $type, 'user', (string)$model->id);
        } else {
            // 种子模板的 key/type 是数据文件同步幂等键，后台只读
            unset($data['key'], $data['type']);
        }

        $effectiveType = $source === 'user' ? $type : (string)$model->type;
        $data = $this->normalizeTemplateIdForType($data, $effectiveType);

        $seedSnapshot = null;
        if ($source !== 'user' && (int)($model->is_modified ?? 0) === 0 && empty($model->seed_snapshot)) {
            $seedSnapshot = $this->buildSeedSnapshot($model);
        }

        foreach ($data as $field => $value) {
            if (in_array($field, self::SEED_SNAPSHOT_FIELDS, true)) {
                $model->{$field} = $value;
            }
        }

        if ($source !== 'user') {
            if ($seedSnapshot !== null) {
                $model->seed_snapshot = $seedSnapshot;
            }
            $model->is_modified = 1;
            $model->modified_by = (string)($this->currentUser->id() ?: 0);
        }

        $model->save();
        MessageTemplateFacade::clearCache();
        return $model;
    }

    /**
     * 恢复种子模板为首次后台编辑前的快照
     *
     * @param string|int $id
     * @return \app\model\content\message\Template
     */
    public function restoreSeed(string|int $id): \app\model\content\message\Template
    {
        /** @var Template|null $model */
        $model = Template::find($id);
        if (!$model) {
            throw new AdminException('模板不存在');
        }

        $source = (string)($model->source ?? 'user');
        if ($source === 'user') {
            throw new AdminException('仅框架/插件种子模板支持恢复默认');
        }
        if (empty($model->seed_snapshot)) {
            throw new AdminException('当前模板没有可恢复的默认快照');
        }

        $snapshot = json_decode((string)$model->seed_snapshot, true);
        if (!is_array($snapshot)) {
            Logger::warning('消息模板快照解析失败', ['id' => $model->id]);
            throw new AdminException('模板默认快照已损坏，无法恢复');
        }

        foreach (self::SEED_RESTORE_FIELDS as $field) {
            if (array_key_exists($field, $snapshot)) {
                $model->{$field} = $snapshot[$field];
            }
        }
        $model->is_modified   = 0;
        $model->modified_by   = null;
        $model->seed_snapshot = null;
        $model->save();

        MessageTemplateFacade::clearCache();
        return $model;
    }

    /**
     * 生成种子模板首次编辑前的字段快照
     */
    private function buildSeedSnapshot(Template $model): string
    {
        $snapshot = [];
        foreach (self::SEED_SNAPSHOT_FIELDS as $field) {
            if (array_key_exists($field, $model->getAttributes())) {
                $snapshot[$field] = $model->getAttribute($field);
            }
        }
        return json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * 校验同一来源下模板 code 唯一
     */
    private function assertUnique(string $key, string $type, string $source, ?string $excludeId = null): void
    {
        $query = Template::where('source', $source)
            ->where('type', $type)
            ->where('key', $key);
        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }
        if ($query->exists()) {
            throw new AdminException('同一来源下已存在相同模板标识，请更换模板 code');
        }
    }

    /**
     * 外部模板ID仅短信模板使用，其它渠道统一清空
     */
    private function normalizeTemplateIdForType(array $data, string $type): array
    {
        if ($type !== MessageTemplateType::SMS->value) {
            $data['template_id'] = null;
        }
        return $data;
    }

    /**
     * Webhook 字段模板统一存为 JSON 字符串
     */
    private function normalizePayloadTemplate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        }
        return is_string($value) ? $value : null;
    }
}
