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
namespace app\enum\member;

use core\foundation\interface\IEnum;

/**
 * 会员第三方平台枚举
 */
enum ThirdPartyPlatform: int implements IEnum
{
    case QQ = 1;           // QQ
    case WECHAT = 2;       // 微信开放平台
    case WEIBO = 3;        // 微博
    case DOUYIN = 4;       // 抖音
    case WECHAT_OA = 5;    // 微信公众号（网页授权）
    case WEAPP = 6;        // 微信小程序
    case GITEE = 7;        // Gitee（本地回调调试友好）
    case GITHUB = 8;       // GitHub（本地回调调试友好）

    /**
     * 获取文本描述
     */
    public function text(): string
    {
        return match($this) {
            self::QQ => 'QQ',
            self::WECHAT => '微信',
            self::WEIBO => '微博',
            self::DOUYIN => '抖音',
            self::WECHAT_OA => '微信公众号',
            self::WEAPP => '微信小程序',
            self::GITEE => 'Gitee',
            self::GITHUB => 'GitHub',
        };
    }

    /**
     * 配置键名（与 web_third_party_config 中的平台键一致）
     */
    public function key(): string
    {
        return match($this) {
            self::QQ => 'qq',
            self::WECHAT => 'wechat',
            self::WEIBO => 'weibo',
            self::DOUYIN => 'douyin',
            self::WECHAT_OA => 'wechat_oa',
            self::WEAPP => 'weapp',
            self::GITEE => 'gitee',
            self::GITHUB => 'github',
        };
    }

    /**
     * 默认展示标题（后台可覆盖）
     */
    public function title(): string
    {
        return $this->text();
    }

    /**
     * 默认 Iconify 图标名（后台可覆盖）
     */
    public function icon(): string
    {
        return match($this) {
            self::QQ => 'ri:qq-fill',
            self::WECHAT => 'ri:wechat-fill',
            self::WECHAT_OA, self::WEAPP => 'ri:wechat-2-fill',
            self::WEIBO => 'ri:weibo-fill',
            self::DOUYIN => 'ri:tiktok-fill',
            self::GITEE => 'ri:gitee-fill',
            self::GITHUB => 'ri:github-fill',
        };
    }

    /**
     * 默认按钮颜色（后台可覆盖）
     */
    public function color(): string
    {
        return match($this) {
            self::QQ => '#12b7f5',
            self::WECHAT, self::WECHAT_OA, self::WEAPP => '#07c160',
            self::WEIBO => '#e6162d',
            self::DOUYIN => '#161823',
            self::GITEE => '#c71d23',
            self::GITHUB => '#24292f',
        };
    }

    /**
     * 默认排序（数字越小越靠前）
     */
    public function sort(): int
    {
        return match($this) {
            self::QQ => 10,
            self::WECHAT => 20,
            self::WEIBO => 30,
            self::DOUYIN => 40,
            self::WECHAT_OA => 50,
            self::WEAPP => 60,
            self::GITEE => 70,
            self::GITHUB => 80,
        };
    }

    /**
     * 默认 Web 展示规则：1=展示，0=隐藏，2=仅微信浏览器
     */
    public function webDisplay(): int
    {
        return match($this) {
            self::WEAPP => 0,
            self::WECHAT_OA => 2,
            default => 1,
        };
    }

    /**
     * 按配置键名查找平台
     */
    public static function fromKey(string $key): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->key() === $key) {
                return $case;
            }
        }
        return null;
    }

    /**
     * 实现IEnum接口的label方法
     */
    public function label(): string
    {
        return $this->text();
    }
    
    /**
     * 获取所有枚举值
     */
    public static function all(): array
    {
        return array_column(self::cases(), 'value');
    }
    
    /**
     * 获取所有枚举映射
     */
    public static function map(): array
    {
        $map = [];
        foreach (self::cases() as $case) {
            $map[$case->value] = $case->text();
        }
        return $map;
    }
}
