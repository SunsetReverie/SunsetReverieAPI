<?php

declare(strict_types=1);

namespace SunsetReverie\RateLimit\Middleware;

use Closure;
use SunsetReverie\Config\Config;
use SunsetReverie\Exception\ErrorCode;
use SunsetReverie\Http\Envelope;
use SunsetReverie\Http\Middleware\HasParameters;
use SunsetReverie\Http\Middleware\MiddlewareInterface;
use SunsetReverie\Http\Request;
use SunsetReverie\Http\Response;
use SunsetReverie\RateLimit\RateLimiter;

/**
 * 限流中间件。
 *
 * 规则查找顺序：按路由名匹配 `ratelimit.routes`，未命中则用 `ratelimit.default`。
 * 超限时**直接短路返回 429**（不抛异常），以便精确控制响应头。
 */
final class ThrottleRequests implements MiddlewareInterface, HasParameters
{
    /**
     * @param RateLimiter $limiter 限流器
     * @param Config $config 配置
     */
    /** @var int|null 路由声明的上限（null 表示用配置） */
    private ?int $maxAttempts = null;

    /** @var int|null 路由声明的窗口秒数 */
    private ?int $decaySeconds = null;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly Config $config,
    ) {
    }

    /**
     * 接收路由上的参数：`throttle:300,1` → [300, 1]。
     *
     * @param list<string> $parameters 参数
     * @return static 新实例
     */
    public function withParameters(array $parameters): static
    {
        $clone = clone $this;

        if (isset($parameters[0]) && (int) $parameters[0] > 0) {
            $clone->maxAttempts = (int) $parameters[0];
        }

        if (isset($parameters[1]) && (int) $parameters[1] > 0) {
            $clone->decaySeconds = (int) $parameters[1];
        }

        return $clone;
    }

    /**
     * {@inheritDoc}
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->config->get('ratelimit.enabled', true)) {
            return $next($request);
        }

        $rule = $this->resolveRule($request);
        $limit = $this->limiter->attempt(
            $this->resolveKey($request, $rule),
            (int) ($rule['max_attempts'] ?? 60),
            (int) ($rule['decay_seconds'] ?? 60),
        );

        if (!$limit->allowed) {
            $payload = Envelope::error(
                ErrorCode::TooManyRequests->value,
                ErrorCode::TooManyRequests->message(),
                $request->requestId,
            );

            return Response::json($payload, 429)
                ->withHeader('Retry-After', (string) $limit->retryAfter)
                ->withHeader('X-RateLimit-Limit', (string) $limit->limit)
                ->withHeader('X-RateLimit-Remaining', '0')
                ->withHeader('X-RateLimit-Reset', (string) (time() + $limit->retryAfter));
        }

        return $next($request)
            ->withHeader('X-RateLimit-Limit', (string) $limit->limit)
            ->withHeader('X-RateLimit-Remaining', (string) $limit->remaining)
            ->withHeader('X-RateLimit-Reset', (string) (time() + $limit->retryAfter));
    }

    /**
     * 解析当前请求适用的限流规则。
     *
     * 匹配优先级：精确路由名 → 前缀通配（最长优先）→ default。
     * 通配写法：`admin.*`、`admin.v1.auth.*`（尾部 `*` 表示前缀）。
     *
     * @param Request $request 当前请求
     * @return array<string, mixed> 规则（max_attempts / decay_seconds / by）
     */
    private function resolveRule(Request $request): array
    {
        // 路由上显式声明的参数优先级最高：throttle:5,60
        if ($this->maxAttempts !== null) {
            return [
                'max_attempts' => $this->maxAttempts,
                'decay_seconds' => $this->decaySeconds ?? (int) $this->config->get('ratelimit.default.decay_seconds', 60),
            ];
        }

        $routes = (array) $this->config->get('ratelimit.routes', []);
        $name = (string) $request->attribute('route.name', '');

        if ($name !== '') {
            if (isset($routes[$name]) && is_array($routes[$name])) {
                return $routes[$name];
            }

            $matched = null;
            $matchedLength = -1;

            foreach ($routes as $pattern => $rule) {
                if (!is_array($rule) || !str_ends_with((string) $pattern, '*')) {
                    continue;
                }

                $prefix = substr((string) $pattern, 0, -1);

                // 取最长匹配，保证 `admin.v1.*` 优先于 `admin.*`
                if (str_starts_with($name, $prefix) && strlen($prefix) > $matchedLength) {
                    $matched = $rule;
                    $matchedLength = strlen($prefix);
                }
            }

            if ($matched !== null) {
                return $matched;
            }
        }

        return (array) $this->config->get('ratelimit.default', ['max_attempts' => 60, 'decay_seconds' => 60]);
    }

    /**
     * 构造限流键。
     *
     * @param Request $request 当前请求
     * 支持两种写法。
     *
     * **字符串**（兼容旧配置，语义不变）
     *
     * | 值 | 计数键 | 含义 |
     * | --- | --- | --- |
     * | `ip`（默认） | `{ip}\|{route}` | 每个 IP 每个路由独立配额 |
     * | `route` | `{route}` | 整个路由全局共享 |
     * | `global` | `global` | 全站一个计数器 |
     *
     * **数组**（组合多个维度，本版新增）
     *
     * ```php
     * 'by' => ['ip'],                 // 纯 IP，不分路由
     * 'by' => ['user'],               // 按登录用户
     * 'by' => ['user', 'route'],      // 每个用户每个路由
     * 'by' => ['header:X-Api-Key'],   // 按自定义头
     * ```
     *
     * 可用维度：`ip` / `route` / `global` / `user` / `header:名字`。
     *
     * @param Request $request 当前请求
     * @param array<string, mixed> $rule 规则（by: 字符串或数组）
     * @return string 限流键
     */
    private function resolveKey(Request $request, array $rule): string
    {
        /** @var mixed $by */
        $by = $rule['by'] ?? $this->config->get('ratelimit.by', 'ip');

        // 字符串：旧写法的语义不能变（`ip` 是 ip|route，已写进文档）
        if (!is_array($by)) {
            return $this->resolveLegacyKey($request, (string) $by);
        }

        $parts = [];

        foreach ($by as $dimension) {
            if (!is_string($dimension) || $dimension === '') {
                continue;
            }

            $parts[] = $this->resolveDimension($request, $dimension);
        }

        // 空数组是配置错误，退回默认行为而不是抛异常（限流不该让请求挂掉）
        return $parts === []
            ? $this->resolveLegacyKey($request, 'ip')
            : implode('|', $parts);
    }

    /**
     * 旧写法（字符串）的限流键。
     *
     * `ip` 的语义是「IP + 路由」，不是「纯 IP」——这一点已在
     * ratelimit.md 的表格里写明，改了会影响所有现网配置。
     * 要纯 IP 请用 `['ip']`。
     *
     * @param Request $request 当前请求
     * @param string $by 维度名
     * @return string 限流键
     */
    private function resolveLegacyKey(Request $request, string $by): string
    {
        return match ($by) {
            'route' => $this->resolveDimension($request, 'route'),
            'global' => 'global',
            default => $this->resolveDimension($request, 'ip') . '|' . $this->resolveDimension($request, 'route'),
        };
    }

    /**
     * 解析单个维度。
     *
     * @param Request $request 当前请求
     * @param string $dimension 维度名（ip / route / global / user / header:名字）
     * @return string 该维度的取值
     */
    private function resolveDimension(Request $request, string $dimension): string
    {
        // 自定义头：按 API Key、租户 ID 之类限流时用
        if (str_starts_with($dimension, 'header:')) {
            $name = trim(substr($dimension, strlen('header:')));

            if ($name === '') {
                return 'none';
            }

            $value = (string) ($request->header($name) ?? '');

            // 头缺失时统一成 none，否则每个无头请求会各算一份
            return $value !== '' ? $value : 'none';
        }

        return match ($dimension) {
            'ip' => $request->ip(),
            'route' => $this->routeNameOf($request),
            'global' => 'global',
            'user' => $this->userIdOf($request),
            // 拼错的维度名不该让请求挂掉，退回固定值（等于共享配额）
            default => 'unknown',
        };
    }

    /**
     * 路由名；未命名路由退回 `方法:路径`。
     *
     * @param Request $request 当前请求
     * @return string 路由标识
     */
    private function routeNameOf(Request $request): string
    {
        return (string) $request->attribute('route.name', '')
            ?: $request->method . ':' . $request->path;
    }

    /**
     * 登录用户 ID；未登录统一成 anon。
     *
     * 未登录不能各算一份——那等于没限制（换个 IP 就绕过）。
     * 统一成 anon 后所有匿名请求共享一个配额，需要更细的控制时
     * 应该配合 ip 维度：`'by' => ['user', 'ip']`。
     *
     * 依赖认证中间件先执行（把用户挂到 `auth.user` 属性上）。
     * 顺序错了不会报错，只是所有人都会算作 anon。
     *
     * @param Request $request 当前请求
     * @return string 用户标识
     */
    private function userIdOf(Request $request): string
    {
        $user = $request->attribute('auth.user');

        if (!is_object($user)) {
            return 'anon';
        }

        $id = $user->id ?? null;

        return $id === null || $id === '' ? 'anon' : (string) $id;
    }
}
