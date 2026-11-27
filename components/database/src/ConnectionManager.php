<?php

declare(strict_types=1);

namespace SunsetReverie\Database;

use Closure;
use PDO;
use SunsetReverie\Database\Exception\ConnectionException;

/**
 * 连接管理器：按名称创建并复用连接。
 *
 * 设计要点：
 * - 懒连接：首次 `connection()` 时才建立 PDO；
 * - 可扩展：`extend('sqlsrv', factory)` 注册自定义驱动，不改本类；
 * - 无环依赖：本类不依赖容器，测试可直接 new。
 */
final class ConnectionManager
{
    /** @var array<string, Connection> 已建立的连接 */
    private array $connections = [];

    /** @var array<string, Closure(array<string, mixed>): Connection> 自定义驱动工厂 */
    private array $extensions = [];

    /**
     * @param array<string, mixed> $config 数据库配置（default + connections）
     * @param string $basePath 项目根目录（SQLite 相对路径解析用）
     */
    public function __construct(
        private readonly array $config,
        private readonly string $basePath = '',
    ) {
    }

    /**
     * 获取连接（默认连接取 config.default）。
     *
     * @param string|null $name 连接名
     * @return Connection 连接实例
     * @throws ConnectionException 配置缺失或驱动不支持时抛出
     */
    public function connection(?string $name = null): Connection
    {
        $name ??= (string) ($this->config['default'] ?? 'mysql');

        if (isset($this->connections[$name])) {
            return $this->connections[$name];
        }

        $connection = $this->createConnection($name);
        $this->connections[$name] = $connection;

        return $connection;
    }

    /**
     * 注册自定义驱动。
     *
     * @param string $driver 驱动名（对应 config.driver）
     * @param Closure(array<string, mixed>): Connection $factory 工厂
     * @return self 当前实例
     * @throws ConnectionException 同名驱动已注册时抛出
     */
    public function extend(string $driver, Closure $factory): self
    {
        if (isset($this->extensions[$driver])) {
            throw new ConnectionException(sprintf('驱动 [%s] 已注册，禁止静默覆盖', $driver));
        }

        $this->extensions[$driver] = $factory;

        return $this;
    }

    /**
     * 关闭连接（null 表示全部）。
     *
     * @param string|null $name 连接名
     * @return void
     */
    public function purge(?string $name = null): void
    {
        if ($name === null) {
            $this->connections = [];

            return;
        }

        unset($this->connections[$name]);
    }

    /**
     * 创建连接。
     *
     * @param string $name 连接名
     * @return Connection 连接实例
     * @throws ConnectionException 配置或驱动缺失时抛出
     */
    private function createConnection(string $name): Connection
    {
        $config = $this->config['connections'][$name] ?? null;

        if (!is_array($config)) {
            throw new ConnectionException(sprintf(
                '未找到数据库连接配置 [%s]，请在 config/database.php 中定义',
                $name
            ));
        }

        $driver = (string) ($config['driver'] ?? $name);

        if (isset($this->extensions[$driver])) {
            return ($this->extensions[$driver])($config);
        }

        $pdo = $this->createPdo($driver, $config);

        return new Connection($pdo, $config + ['name' => $name]);
    }

    /**
     * 创建 PDO。
     *
     * @param string $driver 驱动名
     * @param array<string, mixed> $config 连接配置
     * @return PDO PDO 实例
     * @throws ConnectionException 驱动不支持或连接失败时抛出
     */
    private function createPdo(string $driver, array $config): PDO
    {
        $dsn = $this->buildDsn($driver, $config);
        $options = $this->buildOptions($config);

        // 连接超时：避免网络异常时无界等待（默认 5 秒）
        $timeout = (int) ($config['timeout'] ?? 5);

        if ($timeout > 0 && !isset($options[PDO::ATTR_TIMEOUT])) {
            $options[PDO::ATTR_TIMEOUT] = $timeout;

            // MySQL 还有独立的连接超时参数，两者不是一回事：
            // ATTR_TIMEOUT 是读超时，MYSQL_ATTR_CONNECT_TIMEOUT 是握手超时
            if ($driver === 'mysql' && defined('PDO::MYSQL_ATTR_CONNECT_TIMEOUT')) {
                $options[PDO::MYSQL_ATTR_CONNECT_TIMEOUT] = $timeout;
            }
        }

        try {
            $pdo = new PDO(
                $dsn,
                isset($config['username']) ? (string) $config['username'] : null,
                isset($config['password']) ? (string) $config['password'] : null,
                $options,
            );
        } catch (\PDOException $e) {
            throw new ConnectionException(
                sprintf('数据库连接失败 [%s]：%s', $driver, $e->getMessage()),
                $e
            );
        }

        /*
         * 会话时区必须和 PHP 侧一致。
         *
         * 不同步的后果：PHP 的 date('Y-m-d H:i:s') 与数据库的 NOW() 差几小时，
         * 于是「刚写入的记录查不到」（比如 where('published_at', '<=', date(...))）。
         * 这种偏差不会报错，只能靠业务现象反推，极难定位。
         */
        $this->applySessionTimezone($pdo, $driver, $config);

        return $pdo;
    }

    /**
     * 把 PHP 当前时区应用到数据库会话。
     *
     * 三种驱动的处理：
     *
     * - SQLite：没有会话时区概念，跳过
     * - MySQL：用偏移量（`+08:00`）。不用时区名是因为它依赖
     *   `mysql.time_zone_name` 表被导入，很多托管环境没导
     * - PostgreSQL：用时区名，它原生支持 `Asia/Shanghai` 这类标识
     *
     * 失败只吞掉不抛：时区设置不上不该让整个请求挂掉，
     * 但会让 PHP 与 DB 的时钟再次错位——所以用了 error_log，
     * 至少在日志里能查到。
     *
     * @param PDO $pdo 已建立的连接
     * @param string $driver 驱动名
     * @param array<string, mixed> $config 连接配置（可用 timezone 覆盖）
     * @return void
     */
    private function applySessionTimezone(PDO $pdo, string $driver, array $config): void
    {
        if ($driver === 'sqlite') {
            return;
        }

        $timezone = (string) ($config['timezone'] ?? date_default_timezone_get());

        if ($timezone === '') {
            return;
        }

        if ($driver === 'mysql') {
            $sql = sprintf('SET time_zone = %s', $pdo->quote(self::toOffset($timezone)));
        } elseif ($driver === 'pgsql') {
            $sql = sprintf('SET TIME ZONE %s', $pdo->quote($timezone));
        } else {
            return;
        }

        try {
            $pdo->exec($sql);
        } catch (\PDOException $e) {
            error_log(sprintf(
                '[sunsetreverie] 数据库会话时区设置失败（%s / %s）：%s',
                $driver,
                $timezone,
                $e->getMessage()
            ));
        }
    }

    /**
     * 把时区名转成 MySQL 认的偏移量写法（`+08:00`）。
     *
     * 按「当下这个时刻」算偏移——所以有夏令时的时区会得到当季的值。
     * MySQL 的会话时区本身不支持夏令时切换，这里只能取当前快照。
     *
     * @param string $timezone 时区名（Asia/Shanghai）或偏移量（+08:00）
     * @return string 形如 `+08:00`
     */
    private static function toOffset(string $timezone): string
    {
        // 已经是偏移量就直接用，避免 DateTimeZone 解析失败
        if (preg_match('/^[+-]\d{2}:\d{2}$/', $timezone) === 1) {
            return $timezone;
        }

        try {
            $offset = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->getOffset();
        } catch (\Exception) {
            return '+00:00';
        }

        $sign = $offset < 0 ? '-' : '+';
        $abs = abs($offset);

        return sprintf('%s%02d:%02d', $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60));
    }

    /**
     * 构建 DSN。
     *
     * @param string $driver 驱动名
     * @param array<string, mixed> $config 连接配置
     * @return string DSN
     * @throws ConnectionException 不支持的驱动时抛出
     */
    private function buildDsn(string $driver, array $config): string
    {
        return match ($driver) {
            'mysql' => sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $config['host'] ?? '127.0.0.1',
                (int) ($config['port'] ?? 3306),
                $config['database'] ?? '',
                $config['charset'] ?? 'utf8mb4',
            ),
            'pgsql' => sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $config['host'] ?? '127.0.0.1',
                (int) ($config['port'] ?? 5432),
                $config['database'] ?? '',
            ),
            'sqlite' => 'sqlite:' . $this->resolveSqlitePath((string) ($config['database'] ?? ':memory:')),
            default => throw new ConnectionException(sprintf(
                '不支持的数据库驱动 [%s]，可用：mysql / pgsql / sqlite，或通过 extend() 注册',
                $driver
            )),
        };
    }

    /**
     * 解析 SQLite 路径（相对路径基于项目根）。
     *
     * @param string $database 数据库路径
     * @return string 绝对路径或 :memory:
     */
    private function resolveSqlitePath(string $database): string
    {
        if ($database === ':memory:' || str_starts_with($database, '/') || preg_match('/^[A-Za-z]:/', $database) === 1) {
            return $database;
        }

        return $this->basePath === '' ? $database : $this->basePath . '/' . ltrim($database, '/');
    }

    /**
     * 构建 PDO 选项。
     *
     * @param array<string, mixed> $config 连接配置
     * @return array<int, mixed> PDO 选项
     */
    private function buildOptions(array $config): array
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_CASE => PDO::CASE_NATURAL,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        foreach ((array) ($config['options'] ?? []) as $key => $value) {
            $options[(int) $key] = $value;
        }

        return $options;
    }
}
