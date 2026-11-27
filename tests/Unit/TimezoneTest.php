<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Database\ConnectionManager;
use Tests\TestCase;

/**
 * 数据库会话时区的偏移量换算。
 *
 * 为什么不用时区名：MySQL 的 `SET time_zone = 'Asia/Shanghai'` 依赖
 * `mysql.time_zone_name` 表被导入，很多托管环境没导，会报
 * `Unknown or incorrect time zone`。所以 MySQL 走偏移量（`+08:00`）。
 *
 * PostgreSQL 原生支持时区名，那边直接用 `Asia/Shanghai`，不经过这里。
 */
final class TimezoneTest extends TestCase
{
    /**
     * 常见时区应转成正确的偏移量。
     *
     * @return void
     */
    public function testConvertsCommonTimezones(): void
    {
        $this->assertSame('+08:00', $this->offset('Asia/Shanghai'));
        $this->assertSame('+00:00', $this->offset('UTC'));
        $this->assertSame('+09:00', $this->offset('Asia/Tokyo'));
    }

    /**
     * 半小时偏移的时区不能丢分钟。
     *
     * 印度 +05:30、尼泊尔 +05:45 这类，如果只算小时会错半小时。
     *
     * @return void
     */
    public function testHalfHourOffsetKeepsMinutes(): void
    {
        $this->assertSame('+05:30', $this->offset('Asia/Kolkata'));
    }

    /**
     * 已经是偏移量的输入原样返回。
     *
     * 有些人直接在 .env 里写 `APP_TIMEZONE=+08:00`，
     * 这时不该再去 DateTimeZone 解析（它会失败并回退 UTC）。
     *
     * @return void
     */
    public function testAcceptsRawOffset(): void
    {
        $this->assertSame('+09:30', $this->offset('+09:30'));
        $this->assertSame('-03:00', $this->offset('-03:00'));
    }

    /**
     * 非法时区回退 UTC，不抛异常。
     *
     * 连接已经建立了，因为时区名写错就让整个请求挂掉不合理。
     *
     * @return void
     */
    public function testInvalidTimezoneFallsBackToUtc(): void
    {
        $this->assertSame('+00:00', $this->offset('Not/AZone'));
    }

    /**
     * 调用私有的 toOffset。
     *
     * @param string $timezone 时区名或偏移量
     * @return string 偏移量
     */
    private function offset(string $timezone): string
    {
        $method = new \ReflectionMethod(ConnectionManager::class, 'toOffset');

        return (string) $method->invoke(null, $timezone);
    }
}
