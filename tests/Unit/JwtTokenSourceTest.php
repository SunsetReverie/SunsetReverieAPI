<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Auth\Guard\JwtGuard;
use SunsetReverie\Auth\Jwt\JwtCodec;
use SunsetReverie\Http\Request;
use Tests\TestCase;

/**
 * token 来源可配：header / cookie / auto。
 *
 * 背景：Web 端为了防 XSS，token 必须放 HttpOnly Cookie（JS 读不到），
 * 而移动端 / 第三方走 Authorization 头。
 *
 * 之前只认头，于是每个 Web 项目都得写 Provider 去改
 * `$_SERVER['HTTP_AUTHORIZATION']` —— 那是「预订请求」的绕路做法。
 */
final class JwtTokenSourceTest extends TestCase
{
    /** @var string 测试用密钥 */
    private const SECRET = 'test-secret-key-for-unit-tests-32b';

    /**
     * 只在 cookie 里带 token 时，cookie 与 auto 应能识别。
     *
     * @return void
     */
    public function testCookieSource(): void
    {
        $token = $this->token('7');
        $request = Request::create('GET', '/api/web/me', cookies: ['access_token' => $token]);

        $this->assertNull($this->guard('header')->tryUser($request), 'header 模式不该读 cookie');
        $this->assertSame('7', $this->guard('cookie')->tryUser($request)?->id);
        $this->assertSame('7', $this->guard('auto')->tryUser($request)?->id);
    }

    /**
     * 只在 header 里带 token 时，header 与 auto 应能识别。
     *
     * @return void
     */
    public function testHeaderSource(): void
    {
        $token = $this->token('7');
        $request = Request::create('GET', '/api/web/me', headers: ['Authorization' => 'Bearer ' . $token]);

        $this->assertSame('7', $this->guard('header')->tryUser($request)?->id);
        $this->assertNull($this->guard('cookie')->tryUser($request), 'cookie 模式不该读 header');
        $this->assertSame('7', $this->guard('auto')->tryUser($request)?->id);
    }

    /**
     * auto 模式下 header 优先。
     *
     * 这条很重要：如果 cookie 优先，攻击者可以通过设置 cookie 覆盖掉
     * 正常请求的 Authorization 头。
     *
     * @return void
     */
    public function testAutoPrefersHeader(): void
    {
        $request = Request::create(
            'GET',
            '/api/web/me',
            headers: ['Authorization' => 'Bearer ' . $this->token('99')],
            cookies: ['access_token' => $this->token('7')],
        );

        $this->assertSame('99', $this->guard('auto')->tryUser($request)?->id, 'auto 应优先 header');
    }

    /**
     * 自定义 cookie 名。
     *
     * @return void
     */
    public function testCustomCookieName(): void
    {
        $token = $this->token('7');
        $request = Request::create('GET', '/x', cookies: ['my_token' => $token]);

        $this->assertSame('7', $this->guard('cookie', 'my_token')->tryUser($request)?->id);
        $this->assertNull($this->guard('cookie', 'other')->tryUser($request), 'cookie 名不匹配时不该识别');
    }

    /**
     * Request 的 cookie 读取。
     *
     * @return void
     */
    public function testRequestCookieAccessor(): void
    {
        $request = Request::create('GET', '/x', cookies: ['a' => '1']);

        $this->assertSame('1', $request->cookie('a'));
        $this->assertNull($request->cookie('missing'));
        $this->assertSame('fallback', $request->cookie('missing', 'fallback'));
        $this->assertSame(['a' => '1'], $request->cookies());
    }

    /**
     * 造一个守卫。
     *
     * @param string $source 来源模式
     * @param string $cookieName cookie 名
     * @return JwtGuard 守卫
     */
    private function guard(string $source, string $cookieName = 'access_token'): JwtGuard
    {
        return new JwtGuard(
            codec: new JwtCodec(self::SECRET),
            ttl: 7200,
            claimKey: 'sub',
            domainContext: null,
            enforceAudience: false,
            cache: null,
            refreshTtl: 2592000,
            refreshGrace: 30,
            enforceVersion: false,
            guardName: 'web',
            tokenSource: $source,
            cookieName: $cookieName,
        );
    }

    /**
     * 签一个 token。
     *
     * @param string $sub 主体标识
     * @return string JWT
     */
    private function token(string $sub): string
    {
        return (new JwtCodec(self::SECRET))->encode(['sub' => $sub, 'exp' => time() + 600]);
    }
}
