<?php

declare(strict_types=1);

namespace SunsetReverie\Cache;

/**
 * 缓存版本号：常用于「数据变了就整体失效」的场景。
 *
 * 典型用法：
 *
 * ```php
 * $key = 'posts:all:' . Cache::version('posts')->current();
 * $posts = Cache::remember($key, 300, fn () => $db->table('posts')->get());
 *
 * // 发布新文章后
 * Cache::version('posts')->bump();       // 旧 key 全部自然失效
 * ```
 *
 * 为什么要封装：直接用 `increment()` 有个隐蔽的坑——
 * 键不存在时 `increment` 从 0 变 1，而读取侧通常写 `get($key, 1)`，
 * 默认值也是 1，于是**第一次失效是空操作**（版本号看起来没变）。
 * 表现是「改了数据，前台要等缓存过期才更新」，很容易被当成偶发问题。
 *
 * 这里的做法是先读一次确保键存在（初始化为 1），再递增，
 * 所以首次 `bump()` 就能从 1 变到 2。
 */
final class CacheVersion
{
    /** 版本号的初始值。不用 0，避免与「未初始化」混淆 */
    private const INITIAL = 1;

    /** 键前缀，与业务缓存键区分开 */
    private const PREFIX = 'cache:ver:';

    /**
     * @param CacheStoreInterface $store 底层存储
     */
    public function __construct(
        private readonly CacheStoreInterface $store,
    ) {
    }

    /**
     * 读当前版本号；不存在时初始化为 1 并写入。
     *
     * 「读时顺便初始化」是关键：否则第一次 bump 只会把
     * 不存在的键变成 1，和读取侧的默认值撞车。
     *
     * @param string $name 版本号名称（如 posts、settings）
     * @return int 当前版本
     */
    public function current(string $name): int
    {
        $key = self::PREFIX . $name;
        $value = $this->store->get($key);

        if (is_int($value) && $value > 0) {
            return $value;
        }

        /*
         * ttl 传 0 = 永不过期。
         *
         * 版本号一旦过期就会回到初始值，等于让所有旧缓存「复活」——
         * 那正是要避免的情况。
         */
        $this->store->put($key, self::INITIAL, 0);

        return self::INITIAL;
    }

    /**
     * 递增版本号并返回新值。
     *
     * 递增前先 `current()` 确保键已存在，所以第一次调用
     * 返回 2（而不是 1），旧缓存从这一刻起就不再被命中。
     *
     * @param string $name 版本号名称
     * @param int $step 步长，默认 1
     * @return int 新版本
     */
    public function bump(string $name, int $step = 1): int
    {
        $this->current($name);

        return $this->store->increment(self::PREFIX . $name, max(1, $step));
    }

    /**
     * 重置为初始值。
     *
     * 只在测试或数据迁移时用——业务上「重置版本号」等于让历史缓存复活。
     *
     * @param string $name 版本号名称
     * @return void
     */
    public function reset(string $name): void
    {
        $this->store->put(self::PREFIX . $name, self::INITIAL, 0);
    }
}
