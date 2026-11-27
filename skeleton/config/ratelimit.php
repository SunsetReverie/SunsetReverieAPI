<?php

declare(strict_types=1);

/*
 * 限流配置。
 *
 * 计数复用缓存驱动（默认 file）；跨机部署时请把 store 指向 redis 等共享驱动。
 */

return [
    'enabled' => env('RATELIMIT_ENABLED', true),

    // 使用的缓存驱动名；留空表示用 cache.default
    'store' => env('RATELIMIT_STORE', ''),

    // 键前缀（多项目共用缓存时用于隔离）
    'prefix' => 'rl:',

    /*
     * 默认限流维度。
     *
     * 字符串写法（旧）：
     *   ip      {ip}|{route}   每个 IP 每个路由独立配额（默认）
     *   route   {route}        整个路由共享一个配额
     *   global  global         全站一个计数器
     *
     * 数组写法（可组合多个维度）：
     *   ['ip']                 纯 IP，不分路由
     *   ['user']               按登录用户（未登录统一算 anon）
     *   ['user', 'route']      每个用户每个路由
     *   ['header:X-Api-Key']   按自定义请求头
     *
     * 注意 `'ip'`（字符串）是「IP + 路由」，不是「纯 IP」——
     * 想要纯 IP 请写 `['ip']`。
     */
    'by' => 'ip',

    // 默认规则
    'default' => [
        'max_attempts' => 60,
        'decay_seconds' => 60,
    ],

    // 按路由名覆盖规则
    // - 精确匹配优先：'admin.v1.auth.login'
    // - 支持前缀通配：'admin.*'、'admin.v1.auth.*'（多个命中时取最长）
    'routes' => [
        // 'admin.v1.auth.login' => ['max_attempts' => 5, 'decay_seconds' => 60],
        // 'admin.*' => ['max_attempts' => 120, 'decay_seconds' => 60],
    ],
];
