<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Cache\CacheVersion;
use SunsetReverie\Cache\Driver\ArrayStore;
use Tests\TestCase;

/**
 * 缓存版本号。
 *
 * 守的核心行为：**首次 bump 必须真的改变版本号**。
 *
 * 直接用 `increment()` 时，键不存在会从 0 变 1，而读取侧通常写
 * `get($key, 1)` —— 默认值与结果相同，于是「第一次失效是空操作」。
 * 症状是「改了数据，前台要等缓存过期才更新」，看起来像偶发问题。
 */
final class CacheVersionTest extends TestCase
{
    /**
     * 每个用例用独立名称。
     *
     * `ArrayStore` 的存储是 **static** 的，同一进程内所有实例共享——
     * 直接写死 'posts' 会让用例之间互相污染（前一个 bump 过，
     * 后一个的首次 bump 就从 3 开始）。
     *
     * @return string 唯一名称
     */
    private function uniqueName(): string
    {
        return 'v' . bin2hex(random_bytes(6));
    }

    /**
     * 首次 current() 返回 1，并写入底层存储。
     *
     * @return void
     */
    public function testCurrentInitializesToOne(): void
    {
        $store = new ArrayStore('t:', 3600);
        $version = new CacheVersion($store);
        $name = $this->uniqueName();

        $this->assertSame(1, $version->current($name));

        // 关键：值真的写进去了，不是每次现算
        $this->assertSame(1, $store->get('cache:ver:' . $name));
    }

    /**
     * **首次 bump 必须得到 2**。
     *
     * 这条是 FW-009 的回归点：修复前首次 bump 得到 1，
     * 与读取侧默认值 1 相同，等于没失效。
     *
     * @return void
     */
    public function testFirstBumpReturnsTwo(): void
    {
        $version = new CacheVersion(new ArrayStore('t:', 3600));

        $this->assertSame(2, $version->bump($this->uniqueName()), '首次 bump 必须是 2，否则第一次失效无效');
    }

    /**
     * 连续 bump 逐个递增。
     *
     * @return void
     */
    public function testBumpIncrementsSequentially(): void
    {
        $version = new CacheVersion(new ArrayStore('t:', 3600));
        $name = $this->uniqueName();

        $this->assertSame(2, $version->bump($name));
        $this->assertSame(3, $version->bump($name));
        $this->assertSame(3, $version->current($name));
    }

    /**
     * 不同名称的版本号互不影响。
     *
     * @return void
     */
    public function testNamesAreIndependent(): void
    {
        $version = new CacheVersion(new ArrayStore('t:', 3600));
        $a = $this->uniqueName();
        $b = $this->uniqueName();

        $version->bump($a);
        $version->bump($a);

        $this->assertSame(3, $version->current($a));
        $this->assertSame(1, $version->current($b), '另一个名称应仍是初始值');
    }

    /**
     * bump 支持自定义步长。
     *
     * @return void
     */
    public function testCustomStep(): void
    {
        $version = new CacheVersion(new ArrayStore('t:', 3600));

        $this->assertSame(11, $version->bump($this->uniqueName(), 10), '从 1 递增 10 应得 11');
    }

    /**
     * reset 回到初始值。
     *
     * @return void
     */
    public function testReset(): void
    {
        $version = new CacheVersion(new ArrayStore('t:', 3600));
        $name = $this->uniqueName();

        $version->bump($name);
        $version->reset($name);

        $this->assertSame(1, $version->current($name));
    }

    /**
     * 对照：直接用 increment() 的旧写法确实会撞车。
     *
     * 这个用例不是测框架功能，而是把「为什么要封装」钉在测试里——
     * 以后有人想简化成 `increment()` 时，会看到这段说明。
     *
     * @return void
     */
    public function testRawIncrementCollidesWithDefaultValue(): void
    {
        $store = new ArrayStore('t:', 3600);
        $key = 'cache:ver:raw' . bin2hex(random_bytes(4));

        $this->assertSame(1, $store->increment($key), 'increment 在键不存在时得到 1');
        $this->assertSame(
            1,
            $store->get($key, 1),
            '读取侧默认值也是 1，所以「版本没变」——这就是 FW-009'
        );
    }
}
