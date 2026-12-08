<?php
/**
 * 第三方登录默认配置。
 *
 * 注意：这里只提供安装默认值与环境变量兜底，运行时以后台「网站设置 → 第三方登录」
 * 保存的 sys_config/web_third_party_config 为准。后台保存后无需修改本文件。
 */
return [
    'qq' => [
        'app_id'       => env('THIRD_PARTY_QQ_APP_ID', ''),
        'app_secret'   => env('THIRD_PARTY_QQ_APP_SECRET', ''),
        'redirect_uri' => env('THIRD_PARTY_QQ_REDIRECT_URI', ''),
    ],
    'wechat' => [
        'app_id'       => env('THIRD_PARTY_WECHAT_APP_ID', ''),
        'app_secret'   => env('THIRD_PARTY_WECHAT_APP_SECRET', ''),
        'redirect_uri' => env('THIRD_PARTY_WECHAT_REDIRECT_URI', ''),
    ],
    'weibo' => [
        'app_id'       => env('THIRD_PARTY_WEIBO_APP_ID', ''),
        'app_secret'   => env('THIRD_PARTY_WEIBO_APP_SECRET', ''),
        'redirect_uri' => env('THIRD_PARTY_WEIBO_REDIRECT_URI', ''),
    ],
    'douyin' => [
        'app_id'       => env('THIRD_PARTY_DOUYIN_APP_ID', ''),
        'app_secret'   => env('THIRD_PARTY_DOUYIN_APP_SECRET', ''),
        'redirect_uri' => env('THIRD_PARTY_DOUYIN_REDIRECT_URI', ''),
    ],
    'gitee' => [
        'app_id'       => env('THIRD_PARTY_GITEE_APP_ID', ''),
        'app_secret'   => env('THIRD_PARTY_GITEE_APP_SECRET', ''),
        'redirect_uri' => env('THIRD_PARTY_GITEE_REDIRECT_URI', ''),
    ],
    'github' => [
        'app_id'       => env('THIRD_PARTY_GITHUB_APP_ID', ''),
        'app_secret'   => env('THIRD_PARTY_GITHUB_APP_SECRET', ''),
        'redirect_uri' => env('THIRD_PARTY_GITHUB_REDIRECT_URI', ''),
    ],
];
