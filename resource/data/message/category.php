<?php
/**
 *+------------------
 * madong - 消息分类/模块种子数据
 *+------------------
 * Copyright (c) https://gitee.com/motion-code  All rights reserved.
 *+------------------
 * Author: Mr. April (405784684@qq.com)
 *+------------------
 * Official Website: https://madong.tech
 *
 * sys_message_category 采用 pid 模式（同菜单）。
 * - pid=0 为顶级分类
 * - definitions 数组为消息定义（子级），定义内可嵌套 templates 声明消息模板
 *
 * 格式示例：
 * [
 *   ['key' => 'cat_key', 'name' => '分类名', 'sort' => 10, 'definitions' => [
 *     ['key' => 'def_key', 'name' => '定义名', 'nav_type' => 'router', 'templates' => [
 *       ['type' => 'system', 'key' => 'tpl_key', 'title' => '标题', 'content_template' => '内容'],
 *     ]],
 *   ]],
 * ]
 *
 * 安装时由 core\business\install\traits\MessageTrait 导入（source=system），运行时以 DB 为主数据源。
 * 插件可在 plugin/{name}/resource/data/message/category.php 中以相同格式定义（source=plugin:{name}），
 * 插件卸载时按 source 精确清理，不影响系统数据与后台自建数据。
 *
 * 幂等键：分类 source+key，定义 category_id+key，模板 type+key。
 */

return [
    [
        'key'         => 'daily',
        'name'        => '日常通知',
        'icon'        => 'bell',
        'description' => '系统日常通知消息',
        'sort'        => 10,
        'definitions' => [
            [
                'key'         => 'daily_notice',
                'name'        => '日常提醒',
                'description' => '日常提醒类消息',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 10,
            ],
            [
                'key'         => 'daily_news',
                'name'        => '新闻动态',
                'description' => '新闻动态类消息',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 20,
            ],
        ],
    ],
    [
        'key'         => 'attendance',
        'name'        => '考勤打卡',
        'icon'        => 'clock',
        'description' => '考勤相关通知',
        'sort'        => 20,
        'definitions' => [
            [
                'key'         => 'attendance_remind',
                'name'        => '打卡提醒',
                'description' => '打卡提醒通知',
                'default_on'  => true,
                'nav_type'    => 'router',
                'nav_value'   => '/content/attendance',
                'sort'        => 10,
            ],
            [
                'key'         => 'attendance_leave',
                'name'        => '请假审批',
                'description' => '请假审批通知',
                'default_on'  => true,
                'nav_type'    => 'router',
                'nav_value'   => '/content/attendance/leave',
                'sort'        => 20,
            ],
        ],
    ],
    [
        'key'         => 'approval',
        'name'        => 'OA审批',
        'icon'        => 'file-text',
        'description' => '审批流程通知',
        'sort'        => 30,
        'definitions' => [
            [
                'key'         => 'approval_wait',
                'name'        => '待审批',
                'description' => '待审批事项通知',
                'default_on'  => true,
                'nav_type'    => 'router',
                'nav_value'   => '/content/approval/wait',
                'sort'        => 10,
            ],
            [
                'key'         => 'approval_result',
                'name'        => '审批结果',
                'description' => '审批结果通知',
                'default_on'  => true,
                'nav_type'    => 'router',
                'nav_value'   => '/content/approval/result',
                'sort'        => 20,
            ],
        ],
    ],
    [
        'key'         => 'system',
        'name'        => '系统通知',
        'icon'        => 'alert-triangle',
        'description' => '系统级别通知',
        'sort'        => 40,
        'definitions' => [
            [
                'key'         => 'system_upgrade',
                'name'        => '系统升级',
                'description' => '系统升级通知',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 10,
            ],
            [
                'key'         => 'system_maintenance',
                'name'        => '维护通知',
                'description' => '系统维护通知',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 20,
            ],
        ],
    ],
    [
        'key'         => 'verification',
        'name'        => '验证码通知',
        'icon'        => 'shield-check',
        'description' => '登录、绑定与密码重置验证码短信',
        'sort'        => 50,
        'definitions' => [
            [
                'key'         => 'verify_login',
                'name'        => '登录/注册验证',
                'description' => '会员登录与注册验证码',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 10,
                'templates'   => [
                    [
                        'type'             => 'sms',
                        'key'              => 'dypns.sms.login',
                        'template_id'      => '100001',
                        'title'            => '登录/注册模板',
                        'content_template' => '您的验证码为${code}，尊敬的客户，以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                        'enabled'          => 1,
                    ],
                ],
            ],
            [
                'key'         => 'verify_update_phone',
                'name'        => '修改绑定手机号',
                'description' => '修改已绑定手机号验证码',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 20,
                'templates'   => [
                    [
                        'type'             => 'sms',
                        'key'              => 'dypns.sms.update_phone',
                        'template_id'      => '100002',
                        'title'            => '修改绑定手机号模板',
                        'content_template' => '尊敬的客户，您正在进行修改手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                        'enabled'          => 1,
                    ],
                ],
            ],
            [
                'key'         => 'verify_reset_password',
                'name'        => '重置密码',
                'description' => '找回或重置密码验证码',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 30,
                'templates'   => [
                    [
                        'type'             => 'sms',
                        'key'              => 'dypns.sms.reset_password',
                        'template_id'      => '100003',
                        'title'            => '重置密码模板',
                        'content_template' => '尊敬的客户，您正在进行重置密码操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                        'enabled'          => 1,
                    ],
                ],
            ],
            [
                'key'         => 'verify_bind_mobile',
                'name'        => '绑定新手机号',
                'description' => '首次绑定手机号验证码',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 40,
                'templates'   => [
                    [
                        'type'             => 'sms',
                        'key'              => 'dypns.sms.bind_mobile',
                        'template_id'      => '100004',
                        'title'            => '绑定新手机号模板',
                        'content_template' => '尊敬的客户，您正在进行绑定新手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                        'enabled'          => 1,
                    ],
                ],
            ],
            [
                'key'         => 'verify_bound_mobile',
                'name'        => '验证绑定手机号',
                'description' => '已绑定手机号验证验证码',
                'default_on'  => true,
                'nav_type'    => 'none',
                'nav_value'   => '',
                'sort'        => 50,
                'templates'   => [
                    [
                        'type'             => 'sms',
                        'key'              => 'dypns.sms.verify_bind_mobile',
                        'template_id'      => '100005',
                        'title'            => '验证绑定手机号模板',
                        'content_template' => '尊敬的客户，您正在进行验证绑定手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
                        'enabled'          => 1,
                    ],
                ],
            ],
        ],
    ],
];
