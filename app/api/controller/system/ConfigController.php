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

namespace app\api\controller\system;

use app\api\controller\Base;
use app\api\middleware\ApiAccessTokenMiddleware;
use app\api\schema\request\system\ConfigQueryRequest;
use app\api\schema\request\system\ConfigValueRequest;
use app\service\api\system\ConfigService;
use core\foundation\config\PublicConfigWhitelist;
use core\foundation\tool\Json;
use core\security\jwt\JwtToken;
use madong\swagger\annotation\response\SimpleResponse;
use madong\swagger\attribute\AllowAnonymous;
use OpenApi\Attributes as OA;
use support\annotation\Middleware;
use support\Request;
use WebmanTech\Swagger\DTO\SchemaConstants;

//#[Middleware(ApiAccessTokenMiddleware::class)]
final class ConfigController extends Base
{
    public function __construct(ConfigService $service)
    {
        $this->service = $service;
    }

    #[OA\Get(
        path: "/system/config/code/{code}",
        summary: "按code获取配置",
        tags: ["系统配置"],
        x: [
            SchemaConstants::X_SCHEMA_REQUEST => ConfigQueryRequest::class,
        ]
    )]
    #[OA\Parameter(
        name: "code",
        description: "配置编码",
        in: "path",
        required: true,
        schema: new OA\Schema(type: "string"),
    )]
    #[SimpleResponse(schema: [], example: ' {"site_open": "1","site_url": "http://127.0.0.1:8001"}')]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function getByCode(Request $request, string $code): \support\Response
    {
        try {
            if (empty($code)) {
                return Json::fail('配置编码不能为空');
            }

            $anonymous = $this->isAnonymous();
            if ($anonymous && !PublicConfigWhitelist::isPublicCode($code)) {
                return Json::success('操作成功', []);
            }

            // 先查指定分组（如果有），再自动回退到 default 分组
            $groupCode = $request->input('group_code', '');
            $options   = [];
            if (!empty($groupCode)) {
                $options['group_code'] = $groupCode;
                $options['fallback_groups'] = ['default'];
            }
            // 站点配置：追加存储运行时信息（upload_mode / cdn_url / is_private / storage_prefix），
            // 前端据此决定资源地址是直接拼接还是换取签名直链
            // site_setting=ERP 后台自身；web_site_setting=web 前台门户（web 端 stores/config.ts 消费）
            if (in_array($code, ['site_setting', 'web_site_setting'], true)) {
                $options['with_upload_info'] = true;
            }
            $result = $this->service->config($code, [], $options);
            if ($anonymous) {
                $result = is_array($result) ? PublicConfigWhitelist::filterPublicKeys($result) : [];
            }
            return Json::success('操作成功', $result);
        } catch (\Exception $e) {
            return Json::fail($e->getMessage());
        }
    }

    /**
     * 获取特定配置项的特定键值
     *
     * @param Request $request
     * @param string  $code
     *
     * @return \support\Response
     * @throws \Exception
     */
    #[OA\Get(
        path: "/system/config/{code}/value",
        summary: "获取特定配置项的特定键值",
        tags: ["系统配置"],
        x: [
            SchemaConstants::X_SCHEMA_REQUEST => ConfigValueRequest::class,
        ]
    )]
    #[SimpleResponse(schema: [], example: [])]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function getValue(Request $request, string $code): \support\Response
    {
        try {
            if (empty($code)) {
                return Json::fail('配置项编码不能为空');
            }

            $key = $request->input('key');
            if (empty($key)) {
                return Json::fail('配置键不能为空');
            }

            if ($this->isAnonymous()
                && (!PublicConfigWhitelist::isPublicCode($code) || !PublicConfigWhitelist::isPublicKey((string) $key))) {
                return Json::success('操作成功', null);
            }

            // 自动在指定分组（如有）和 default 分组中查找
            $groupCode = $request->input('group_code', '');
            $options   = ['search_groups' => ['default']];
            if (!empty($groupCode)) {
                array_unshift($options['search_groups'], $groupCode);
            }
            $result = $this->service->getValue($code, $key, null, $options);
            return Json::success('操作成功', $result);
        } catch (\Exception $e) {
            return Json::fail($e->getMessage());
        }
    }

    /**
     * 获取所有配置并按分组整理
     *
     * @param Request $request
     *
     * @return \support\Response
     * @throws \Exception
     */
    #[OA\Get(
        path: "/system/config/all-grouped",
        summary: "获取所有配置并按分组整理",
        tags: ["系统配置"],
    )]
    #[OA\Parameter(
        name: "enabled_only",
        description: "是否只获取启用的配置项",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "boolean", default: true),
    )]
    #[OA\Parameter(
        name: "group_filter",
        description: "分组过滤，多个分组用逗号分隔",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "string"),
    )]
    #[OA\Parameter(
        name: "with_metadata",
        description: "是否包含配置项的完整元数据",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "boolean", default: false),
    )]
    #[OA\Parameter(
        name: "key_by",
        description: "按指定字段作为键名（'code' 或 'id'）",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "string", enum: ["code", "id"]),
    )]
    #[OA\Parameter(
        name: "sort_groups",
        description: "是否对分组进行排序",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "boolean", default: false),
    )]
    #[OA\Parameter(
        name: "sort_configs",
        description: "是否对配置项进行排序",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "boolean", default: false),
    )]
    #[SimpleResponse(schema: [], example: '{"site": {"site_name": "网站名称"}, "oss": {"accessKeyId": "xxx"}}')]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function getAllGrouped(Request $request): \support\Response
    {
        try {
            $options = [
                'enabled_only'  => $request->input('enabled_only', true),
                'with_metadata' => $request->input('with_metadata', false),
                'key_by'        => $request->input('key_by', null),
                'sort_groups'   => $request->input('sort_groups', false),
                'sort_configs'  => $request->input('sort_configs', false),
            ];

            // 处理分组过滤参数
            $groupFilter = $request->input('group_filter', '');
            $anonymous   = $this->isAnonymous();
            if ($anonymous) {
                $options['enabled_only']  = true;
                $options['with_metadata'] = false;
                $allowedGroups            = array_filter(
                    explode(',', (string) $groupFilter),
                    static fn (string $g): bool => PublicConfigWhitelist::isPublicGroup(trim($g))
                );
                $options['group_filter'] = array_values(array_map('trim', $allowedGroups));
            } elseif (!empty($groupFilter)) {
                $options['group_filter'] = explode(',', $groupFilter);
            }

            $result = $this->service->getAllGrouped($options);
            if ($anonymous) {
                $result = PublicConfigWhitelist::filterPublicGrouped($result);
            }
            return Json::success('操作成功', $result);
        } catch (\Exception $e) {
            return Json::fail($e->getMessage());
        }
    }

    /**
     * 按分组获取配置
     *
     * @param Request $request
     * @param string  $groupCode 配置分组编码
     *
     * @return \support\Response
     * @throws \ReflectionException
     */
    #[OA\Get(
        path: "/system/config/group/{groupCode}",
        summary: "按分组获取配置",
        tags: ["系统配置"],
    )]
    #[OA\Parameter(
        name: "groupCode",
        description: "配置分组编码",
        in: "path",
        required: true,
        schema: new OA\Schema(type: "string"),
    )]
    #[OA\Parameter(
        name: "enabled_only",
        description: "是否只获取启用的配置项",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "boolean", default: true),
    )]
    #[OA\Parameter(
        name: "with_metadata",
        description: "是否包含配置项的完整元数据",
        in: "query",
        required: false,
        schema: new OA\Schema(type: "boolean", default: false),
    )]
    #[SimpleResponse(schema: [], example: '{"site_name": "官网", "site_logo": "/logo.png"}')]
    #[AllowAnonymous(requireToken: false, requirePermission: false, description: '公共接口')]
    public function getByGroup(Request $request, string $groupCode): \support\Response
    {
        try {
            if (empty($groupCode)) {
                return Json::fail('配置分组编码不能为空');
            }
            $anonymous = $this->isAnonymous();
            if ($anonymous && !PublicConfigWhitelist::isPublicGroup($groupCode)) {
                return Json::success('操作成功', []);
            }
            $options = [
                'enabled_only'  => $anonymous ? true : $request->input('enabled_only', true),
                'with_metadata' => $anonymous ? false : $request->input('with_metadata', false),
            ];
            $result = $this->service->getByGroup($groupCode, [], $options);
            if ($anonymous) {
                $result = PublicConfigWhitelist::filterPublicConfigs($result);
            }
            return Json::success('操作成功', $result);
        } catch (\Exception $e) {
            return Json::fail($e->getMessage());
        }
    }

    private function isAnonymous(): bool
    {
        try {
            return empty((new JwtToken())->id());
        } catch (\Throwable) {
            return true;
        }
    }
}