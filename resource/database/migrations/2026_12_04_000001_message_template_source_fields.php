<?php

/**
 * 消息模板：支持同 code 多来源共存、种子模板修改留痕与 Webhook 字段模板（多租户适配）
 *
 * 从标准版 2026_12_02_000001 移植，唯一键在租户维度上扩展为：
 *   (tenant_id, source, type, key)
 * 以兼容本仓库 2026_11_04_000001 的租户隔离唯一键uk_tenant_type_key。
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return new class {

    public function up(Builder $schema): void
    {
        if (!$schema->hasTable('sys_message_template')) {
            return;
        }

        if (!$schema->hasColumn('sys_message_template', 'payload_template')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->text('payload_template')->nullable()->comment('Webhook结构化字段模板JSON')->after('content_template');
            });
        }
        if (!$schema->hasColumn('sys_message_template', 'is_modified')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->tinyInteger('is_modified')->default(0)->comment('种子模板是否被后台编辑过')->after('is_system');
            });
        }
        if (!$schema->hasColumn('sys_message_template', 'modified_by')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->bigInteger('modified_by')->nullable()->comment('最后修改人管理员ID')->after('is_modified');
            });
        }
        if (!$schema->hasColumn('sys_message_template', 'seed_snapshot')) {
            $schema->table('sys_message_template', function (Blueprint $table) {
                $table->text('seed_snapshot')->nullable()->comment('首次修改前种子模板字段快照')->after('modified_by');
            });
        }

        if (!$schema->hasColumn('sys_message_template', 'key') || !$schema->hasColumn('sys_message_template', 'source')) {
            return;
        }

        // 兼容历史空 key
        $connection = $schema->getConnection();
        $connection->table('sys_message_template')
            ->whereNull('key')
            ->orWhere('key', '')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($connection) {
                foreach ($rows as $row) {
                    $prefix = !empty($row->template_id) ? $row->template_id . '_' : 'tpl_';
                    $connection->table('sys_message_template')
                        ->where('id', $row->id)
                        ->update(['key' => $prefix . $row->id]);
                }
            });

        $schema->table('sys_message_template', function (Blueprint $table) {
            // 移除旧的租户维度唯一键，替换为含 source 的版本
            try {
                $table->dropUnique('uk_tenant_type_key');
            } catch (\Throwable $e) {
            }
            try {
                $table->unique(['tenant_id', 'source', 'type', 'key'], 'uk_tenant_source_type_key');
            } catch (\Throwable $e) {
            }
        });
    }

    public function down(Builder $schema): void
    {
        if (!$schema->hasTable('sys_message_template')) {
            return;
        }

        $schema->table('sys_message_template', function (Blueprint $table) {
            try {
                $table->dropUnique('uk_tenant_source_type_key');
            } catch (\Throwable $e) {
            }
            try {
                $table->unique(['tenant_id', 'type', 'key'], 'uk_tenant_type_key');
            } catch (\Throwable $e) {
            }
        });

        $dropColumns = array_values(array_filter([
            'payload_template',
            'is_modified',
            'modified_by',
            'seed_snapshot',
        ], fn (string $column) => $schema->hasColumn('sys_message_template', $column)));
        if ($dropColumns) {
            $schema->table('sys_message_template', function (Blueprint $table) use ($dropColumns) {
                $table->dropColumn($dropColumns);
            });
        }
    }
};
