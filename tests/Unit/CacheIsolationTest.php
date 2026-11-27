<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Api\ApiDomain;
use SunsetReverie\Api\DomainContext;
use SunsetReverie\Cache\CacheManager;
use Tests\TestCase;

/**
 * 缓存的域隔离与共享。
 *
 * 默认给键加 `{域}:` 前缀，防止不同域的键互相覆盖。
 * 但「隔离」和「共享」是两种需求：后台改数据后要让前台缓存失效，
 * 这时两个域必须读写同一个键。
 *
 * 修法不是关掉全局开关（那会引入 id 冲突），而是让 store 能单独声明
 * `isolate_by_domain => false`。
 */
final class CacheIsolationTest extends TestCase
{
    /** @var DomainContext 域上下文 */
    private DomainContext $context;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->context = new DomainContext();
    }

    /**
     * 默认隔离：两个域写入同名键，落在不同的键上。
     *
     * @return void
     */
    public function testDefaultStoreIsIsolatedByDomain(): void
    {
        $manager = $this->manager([
            'stores' => [
                'array' => ['driver' => 'array'],
            ],
        ]);

        $this->context->set(new ApiDomain('admin'));
        $manager->store('array')->put('shared-key', 'from-admin');

        // 切到另一个域：store 会重建，前缀跟着变
        $this->context->set(new ApiDomain('web'));
        $webStore = $manager->store('array');

        $this->assertNull($webStore->get('shared-key'), '不同域的同名键应互相不可见');
    }

    /**
     * store 级关闭隔离：两个域读写同一个键。
     *
     * @return void
     */
    public function testStoreLevelOptOutSharesAcrossDomains(): void
    {
        $manager = $this->manager([
            'stores' => [
                'shared' => [
                    'driver' => 'array',
                    'isolate_by_domain' => false,
                ],
            ],
        ]);

        $this->context->set(new ApiDomain('admin'));
        $manager->store('shared')->put('ver', 5);

        $this->context->set(new ApiDomain('web'));

        $this->assertSame(5, $manager->store('shared')->get('ver'), 'shared store 应跨域可读');
    }

    /**
     * store 级配置优先于顶层配置。
     *
     * @return void
     */
    public function testStoreSettingOverridesGlobal(): void
    {
        $manager = $this->manager([
            'isolate_by_domain' => true,
            'stores' => [
                'shared' => [
                    'driver' => 'array',
                    'isolate_by_domain' => false,
                ],
            ],
        ]);

        $this->context->set(new ApiDomain('admin'));
        $manager->store('shared')->put('k', 'v');

        $this->context->set(new ApiDomain('web'));

        $this->assertSame('v', $manager->store('shared')->get('k'), 'store 级 false 应盖过顶层 true');
    }

    /**
     * 顶层关闭隔离时，所有 store 都不加前缀。
     *
     * @return void
     */
    public function testGlobalOptOutAppliesToAllStores(): void
    {
        $manager = $this->manager([
            'isolate_by_domain' => false,
            'stores' => [
                'array' => ['driver' => 'array'],
            ],
        ]);

        $this->context->set(new ApiDomain('admin'));
        $manager->store('array')->put('k', 'v');

        $this->context->set(new ApiDomain('web'));

        $this->assertSame('v', $manager->store('array')->get('k'));
    }

    /**
     * 构造一个指向内存驱动的 CacheManager。
     *
     * @param array<string, mixed> $config 配置
     * @return CacheManager 管理器
     */
    private function manager(array $config): CacheManager
    {
        return new CacheManager($config, '', $this->context);
    }
}
