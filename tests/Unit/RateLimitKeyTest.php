<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Cache\CacheManager;
use SunsetReverie\Config\Config;
use SunsetReverie\Http\Request;
use SunsetReverie\RateLimit\Middleware\ThrottleRequests;
use SunsetReverie\RateLimit\RateLimiter;
use Tests\TestCase;

/**
 * 限流计数键的维度组合。
 *
 * 守两件事：
 *
 * 1. **旧写法语义不能变** —— `'by' => 'ip'` 一直是 `{ip}|{route}`，
 *    已写进 ratelimit.md 的表格。改成纯 IP 会让所有现网配置
 *    从「每路由独立」变成「所有路由共享」，是静默的行为变更。
 *
 * 2. **数组写法能组合维度** —— 按用户、按 API Key、按用户+路由等。
 */
final class RateLimitKeyTest extends TestCase
{
    /** @var ThrottleRequests 中间件实例（只用来调 resolveKey） */
    private ThrottleRequests $middleware;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $config = new Config([
            'ratelimit' => [
                'enabled' => true,
                'by' => 'ip',
                'default' => ['max_attempts' => 60, 'decay_seconds' => 60],
            ],
        ]);

        $cache = new CacheManager([
            'default' => 'array',
            'stores' => ['array' => ['driver' => 'array']],
        ]);

        $this->middleware = new ThrottleRequests(new RateLimiter($cache), $config);
    }

    /**
     * 旧写法：`ip` 仍然是 IP + 路由。
     *
     * @return void
     */
    public function testLegacyIpIncludesRoute(): void
    {
        $this->assertSame('127.0.0.1|api.upload', $this->key([], $this->request()));
    }

    /**
     * 旧写法：`route` 与 `global`。
     *
     * @return void
     */
    public function testLegacyRouteAndGlobal(): void
    {
        $request = $this->request();

        $this->assertSame('api.upload', $this->key(['by' => 'route'], $request));
        $this->assertSame('global', $this->key(['by' => 'global'], $request));
    }

    /**
     * 数组写法：`['ip']` 是**纯 IP**，不含路由。
     *
     * 这正是旧 `'ip'` 做不到的事——需要「所有接口共用一个 IP 配额」时用。
     *
     * @return void
     */
    public function testArrayIpIsPureIp(): void
    {
        $this->assertSame('127.0.0.1', $this->key(['by' => ['ip']], $this->request()));
    }

    /**
     * 数组写法：组合多个维度。
     *
     * @return void
     */
    public function testArrayCombinesDimensions(): void
    {
        $this->assertSame(
            '127.0.0.1|api.upload',
            $this->key(['by' => ['ip', 'route']], $this->request()),
            '组合结果应与旧 ip 写法等价'
        );
    }

    /**
     * `user` 维度：登录按 ID，未登录统一 anon。
     *
     * 未登录不能各算一份——那等于没限制（换个 IP 就绕过）。
     *
     * @return void
     */
    public function testUserDimension(): void
    {
        $anonymous = $this->request(['auth.user' => null]);

        $this->assertSame('anon', $this->key(['by' => ['user']], $anonymous));

        $loggedIn = $this->request(['auth.user' => $this->user(42)]);

        $this->assertSame('42', $this->key(['by' => ['user']], $loggedIn));
    }

    /**
     * `user` + `route`：每个用户每个路由独立配额。
     *
     * @return void
     */
    public function testUserCombinedWithRoute(): void
    {
        $request = $this->request(['auth.user' => $this->user(7)]);

        $this->assertSame('7|api.upload', $this->key(['by' => ['user', 'route']], $request));
    }

    /**
     * `header:名字` 维度：按 API Key、租户 ID 限流。
     *
     * @return void
     */
    public function testHeaderDimension(): void
    {
        $withKey = $this->request([], ['X-Api-Key' => 'k-abc']);

        $this->assertSame('k-abc', $this->key(['by' => ['header:X-Api-Key']], $withKey));

        // 头缺失统一成 none，否则每个无头请求各占一份配额
        $withoutKey = $this->request();

        $this->assertSame('none', $this->key(['by' => ['header:X-Api-Key']], $withoutKey));
    }

    /**
     * 配置写错时不抛异常。
     *
     * 限流是横切能力，配置笔误不该让整个请求 500——
     * 退回默认行为（或固定值）比挂掉更合理。
     *
     * @return void
     */
    public function testMalformedConfigFallsBack(): void
    {
        $request = $this->request();

        $this->assertSame(
            '127.0.0.1|api.upload',
            $this->key(['by' => []], $request),
            '空数组应退回默认的 ip|route'
        );

        $this->assertSame(
            'unknown',
            $this->key(['by' => ['bogus']], $request),
            '拼错的维度名应退回固定值（等于共享配额）'
        );
    }

    /**
     * 调私有的 resolveKey。
     *
     * @param array<string, mixed> $rule 规则
     * @param Request $request 请求
     * @return string 限流键
     */
    private function key(array $rule, Request $request): string
    {
        $method = new \ReflectionMethod($this->middleware, 'resolveKey');

        return (string) $method->invoke($this->middleware, $request, $rule);
    }

    /**
     * 造一个带路由名的请求。
     *
     * @param array<string, mixed> $attributes 请求属性
     * @param array<string, string> $headers 请求头
     * @return Request 请求
     */
    private function request(array $attributes = [], array $headers = []): Request
    {
        $request = Request::create('GET', '/api/admin/v1/upload', headers: $headers)
            ->withAttribute('route.name', 'api.upload');

        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $request;
    }

    /**
     * 造一个只有 id 的用户对象。
     *
     * @param int $id 用户 ID
     * @return object 用户
     */
    private function user(int $id): object
    {
        return new class ($id) {
            public function __construct(public int $id)
            {
            }
        };
    }
}
