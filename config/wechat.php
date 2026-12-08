<?php
/**
 * 微信默认配置（公众号网页授权 / JSSDK / 小程序）。
 *
 * 后台「网站设置 → 第三方登录」保存的 web_third_party_config 优先于这里的值；
 * 本文件仅提供环境变量兜底，禁止在此写入真实密钥。
 */
return [
    'app_id'       => env('WECHAT_OA_APP_ID', ''),
    'app_secret'   => env('WECHAT_OA_APP_SECRET', ''),
    'token'        => env('WECHAT_OA_TOKEN', ''),
    'aes_key'      => env('WECHAT_OA_AES_KEY', ''),
    'redirect_uri' => env('WECHAT_OA_REDIRECT_URI', ''),

    'mini_program' => [
        'app_id'     => env('WECHAT_MINI_APP_ID', ''),
        'app_secret' => env('WECHAT_MINI_APP_SECRET', ''),
    ],
];
