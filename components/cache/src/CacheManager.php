<?php

declare(strict_types=1);

namespace SunsetReverie\Cache;

use Closure;
use SunsetReverie\Api\DomainContext;
use SunsetReverie\Cache\Driver\ArrayStore;
use SunsetReverie\Cache\Driver\ApcuStore;
use SunsetReverie\Cache\Driver\FileStore;
use SunsetReverie\Cache\Driver\RedisStore;
use SunsetReverie\Cache\Exception\CacheException;

/**
 * 缓存管理器：按配置选驱动，懒加载并复用实例。
 *
 * 与数据库连接管理器保持同一种模式（driver/getDefaultDriver/extend/purge），
 * 扩展者只需记住一种写法。
 */
final class CacheManager
{
    /**
     * 内置默认驱动。
     *
     * 只放"无外部依赖"的两种：array（进程内）与 file（本地磁盘）。
     * redis / apcu **必须显式配置**——否则会静默连到 localhost:6379，
     * 在开发机上看起来一切正常，上线后连错实例才发现。
     */
    private const DEFAULT_STORES = [
        'array' => ['driver' => 'array'],
        'file' => ['driver' => 'file', 'path' => 'storage/cache'],
    ];

    /** @var array<string, CacheStoreInterface> 已创建的驱动实例 */
    private array $stores = [];

    /**
     * 当前实例是按哪个域创建的。
     *
     * 长驻运行时（测试、常驻进程）同一进程会处理多个域的请求，
     * 域变化后必须重建驱动，否则 B 域会读到 A 域的键。
     */
    private string $builtForDomain = '';

    /** @var array<string, Closure(array<string, mixed>): CacheStoreInterface> 自定义驱动工厂 */
    private array $extensions = [];

    /** @var array<string, mixed> 缓存配置（已合并内置默认驱动） */
    private array $config;

    /**
     * @param array<string, mixed> $config 缓存配置（default + prefix + stores）
     * @param string $basePath 项目根目录（文件缓存路径解析用）
     * @param DomainContext|null $domainContext 域上下文（配置了域时自动加前缀隔离）
     */
    public function __construct(
        array $config,
        private readonly string $basePath = '',
        private readonly ?DomainContext $domainContext = null,
    ) {
        $this->config = $config + ['stores' => []];
        $this->config['stores'] = array_merge(self::DEFAULT_STORES, (array) ($config['stores'] ?? []));
    }

    /**
     * 获取缓存驱动。
     *
     * @param string|null $name 驱动名，null 表示默认驱动
     * @return CacheStoreInterface 驱动实例
     * @throws CacheException 驱动不存在时抛出
     */
    /**
     * 取某个名称的版本号操作器。
     *
     * ```php
     * $key = 'posts:all:' . Cache::version('posts')->current();
     * Cache::version('posts')->bump();     // 发布文章后让旧 key 失效
     * ```
     *
     * @param string $name 版本号名称
     * @param string|null $storeName 用哪个存储（默认走 default）
     * @return CacheVersion 版本号操作器
     */
    public function version(string $name, ?string $storeName = null): CacheVersion
    {
        return new CacheVersion($this->store($storeName));
    }

    public function store(?string $name = null): CacheStoreInterface
    {
        $name ??= (string) ($this->config['default'] ?? 'file');

        $domain = $this->domainContext?->name() ?? '';

        if ($domain !== $this->builtForDomain) {
            $this->stores = [];
            $this->builtForDomain = $domain;
        }

        if (isset($this->stores[$name])) {
            return $this->stores[$name];
        }

        $store = $this->createStore($name);
        $this->stores[$name] = $store;

        return $store;
    }

    /**
     * 注册自定义驱动。
     *
     * @param string $driver 驱动名
     * @param Closure(array<string, mixed>): CacheStoreInterface $factory 工厂
     * @return self 当前实例
     * @throws CacheException 同名驱动已注册时抛出
     */
    /**
     * 未定义的方法转发到默认驱动（供 Cache 门面使用）。
     *
     * @param string $method 方法名
     * @param array<int, mixed> $arguments 参数
     * @return mixed 调用结果
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->store()->{$method}(...$arguments);
    }

    public function extend(string $driver, Closure $factory): self
    {
        if (isset($this->extensions[$driver])) {
            throw new CacheException(sprintf('缓存驱动 [%s] 已注册，禁止静默覆盖', $driver));
        }

        $this->extensions[$driver] = $factory;

        return $this;
    }

    /**
     * 清除已创建的驱动实例。
     *
     * @param string|null $name 驱动名，null 表示全部
     * @return void
     */
    public function purge(?string $name = null): void
    {
        if ($name === null) {
            $this->stores = [];

            return;
        }

        unset($this->stores[$name]);
    }

    /**
     * 创建驱动实例。
     *
     * @param string $name 驱动名
     * @return CacheStoreInterface 驱动实例
     * @throws CacheException 配置或驱动缺失时抛出
     */
    private function createStore(string $name): CacheStoreInterface
    {
        $config = $this->config['stores'][$name] ?? null;

        if (!is_array($config)) {
            throw new CacheException(sprintf(
                '未找到缓存驱动配置 [%s]，请在 config/cache.php 中定义',
                $name
            ));
        }

        $driver = (string) ($config['driver'] ?? $name);

        if (isset($this->extensions[$driver])) {
            return ($this->extensions[$driver])($config);
        }

        /*
         * 键前缀：basePrefix + {domain}: ，多个域共用一份缓存也不会互相覆盖。
         *
         * 但**隔离与共享是两种需求**，不能一刀切：
         *
         *   域内私有（默认）：rate limit 计数、captcha、表单去重
         *   跨域共享：后台改数据后要让前台缓存的版本号失效
         *
         * 全部隔离会导致「后台发布、前台仍读旧缓存」；全部关闭又会让
         * 不同域的同名键互相覆盖（比如管理员和用户 id 都是 1 时，
         * auth:ver:1 会互相踩）。
         *
         * 所以支持 **store 级覆盖**：在 config/cache.php 里单独定义一个
         * `isolate_by_domain => false` 的 store，需要跨域时显式用它：
         *
         *   Cache::store('shared')->increment('cache:ver:post');
         */
        $prefix = (string) ($this->config['prefix'] ?? '');
        $domain = $this->domainContext?->name() ?? '';
        $isolate = (bool) ($config['isolate_by_domain'] ?? $this->config['isolate_by_domain'] ?? true);

        if ($domain !== '' && $isolate) {
            $prefix .= $domain . ':';
        }

        $ttl = (int) ($config['ttl'] ?? 3600);

        return match ($driver) {
            'array' => new ArrayStore($prefix, $ttl),
            'file' => new FileStore($this->resolvePath((string) ($config['path'] ?? 'storage/cache')), $prefix, $ttl),
            'redis' => new RedisStore($config, $prefix, $ttl),
            'apcu' => new ApcuStore($prefix, $ttl),
            default => throw new CacheException(sprintf(
                '不支持的缓存驱动 [%s]，可用：array / file / redis / apcu，或通过 extend() 注册',
                $driver
            )),
        };
    }

    /**
     * 解析相对路径为绝对路径。
     *
     * @param string $path 路径
     * @return string 绝对路径
     */
    private function resolvePath(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            return $path;
        }

        return $this->basePath === '' ? $path : $this->basePath . '/' . ltrim($path, '/');
    }
}
