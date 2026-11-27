<?php

declare(strict_types=1);

/*
 * 缓存配置。
 *
 * array 驱动仅进程内有效（测试用）；file 驱动单机可用；跨机共享需扩展 redis 等驱动。
 */

return [
    'default' => env('CACHE_DRIVER', 'file'),

    // 键前缀：同一台机器上跑多个项目时避免互相覆盖
    'prefix' => env('CACHE_PREFIX', 'sr:'),

    // 默认存活秒数（0 表示永久）
    'ttl' => (int) env('CACHE_TTL', 3600),

    /*
     * 多域项目默认给键加 `{域}:` 前缀，防止不同域的键互相覆盖。
     *
     * 但「隔离」和「共享」是两种需求，不能一刀切：
     *
     *   - 域内私有（保持 true）：限流计数、验证码、表单去重
     *   - 跨域共享（用下面的 shared store）：后台改数据后让前台缓存失效
     *
     * 如果只隔离不共享，典型症状是「后台发布了文章，前台还是旧内容」——
     * 因为后台写的是 admin:cache:ver:post，前台读的是 web:cache:ver:post。
     *
     * 需要跨域时不要关掉这个全局开关（会引入 id 冲突等新问题），
     * 而是显式用 shared store：
     *
     *   Cache::store('shared')->put(...)
     *   Cache::version('posts', 'shared')->bump()
     */
    'isolate_by_domain' => true,

    'stores' => [
        'array' => [
            'driver' => 'array',
        ],

        // Redis：多机部署首选；键前缀自动隔离，flush 不会影响同库其他应用
        'redis' => [
            'driver' => 'redis',
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'password' => env('REDIS_PASSWORD', ''),
            'database' => (int) env('REDIS_DB', 0),
            // 连接超时（秒），避免 Redis 不可达时无界等待
            'timeout' => (float) env('REDIS_TIMEOUT', 1.5),
        ],

        // APCu：单机共享内存，零外部依赖；多机部署不适用
        'apcu' => [
            'driver' => 'apcu',
        ],

        'file' => [
            'driver' => 'file',
            'path' => 'storage/cache',
        ],

        /*
         * 跨域共享的存储：不加 {域}: 前缀。
         *
         * 用于「一个域写入、另一个域必须看到」的数据，最典型的是缓存版本号：
         * 后台发布文章后 bump 版本，前台的列表缓存立刻失效。
         *
         * 注意：既然是共享的，键名要自己带上业务区分，别让不同业务撞车。
         * 建议只放版本号这类「短小、跨域必须一致」的值，业务数据仍走默认 store。
         */
        'shared' => [
            'driver' => 'file',
            'path' => 'storage/cache',
            'isolate_by_domain' => false,
        ],
    ],
];
