<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Auth\Guard\JwtGuard;
use SunsetReverie\Auth\Jwt\JwtCodec;
use SunsetReverie\Cache\Driver\ArrayStore;
use Tests\TestCase;

/**
 * token 版本号键必须按守卫隔离。
 *
 * 背景：管理员和普通用户是两套账号体系，id 都从 1 开始。
 * 如果版本号键只有 `auth:ver:1`：
 *
 *   改用户 1 的密码 → 管理员 1 的 Token 也一起失效
 *
 * 这不是可接受的耦合。加上守卫名后：
 *
 *   auth:ver:admin:1    管理员 1
 *   auth:ver:web:1      用户 1
 */
final class JwtVersionKeyTest extends TestCase
{
    /**
     * 两个守卫的版本号互不影响。
     *
     * @return void
     */
    public function testGuardsHaveIsolatedVersionKeys(): void
    {
        $store = new ArrayStore('t:', 3600);

        $admin = $this->guard($store, 'admin');
        $web = $this->guard($store, 'web');

        $admin->revokeAll('1');

        // 管理员被踢下线，用户 1 不受影响
        $this->assertSame(
            1,
            $store->get('auth:ver:admin:1'),
            'admin 守卫的版本号应为 1'
        );

        $this->assertNull(
            $store->get('auth:ver:web:1'),
            'web 守卫不该被 admin 的操作写入'
        );
    }

    /**
     * 同一守卫内，不同用户互不影响。
     *
     * @return void
     */
    public function testSubjectsAreIsolatedWithinGuard(): void
    {
        $store = new ArrayStore('t:', 3600);
        $guard = $this->guard($store, 'web');

        $guard->revokeAll('1');

        $this->assertSame(1, $store->get('auth:ver:web:1'));
        $this->assertNull($store->get('auth:ver:web:2'));
    }

    /**
     * 连续 revokeAll 应递增（而不是覆盖成 1）。
     *
     * @return void
     */
    public function testRevokeAllIncrements(): void
    {
        $store = new ArrayStore('t:', 3600);
        $guard = $this->guard($store, 'web');

        $guard->revokeAll('7');
        $guard->revokeAll('7');

        $this->assertSame(2, $store->get('auth:ver:web:7'));
    }

    /**
     * 造一个守卫实例。
     *
     * @param ArrayStore $store 缓存
     * @param string $name 守卫名
     * @return JwtGuard 守卫
     */
    private function guard(ArrayStore $store, string $name): JwtGuard
    {
        return new JwtGuard(
            codec: new JwtCodec(str_repeat('k', 32)),
            ttl: 7200,
            claimKey: 'sub',
            domainContext: null,
            enforceAudience: false,
            cache: $store,
            refreshTtl: 2592000,
            refreshGrace: 30,
            enforceVersion: true,
            guardName: $name,
        );
    }
}
