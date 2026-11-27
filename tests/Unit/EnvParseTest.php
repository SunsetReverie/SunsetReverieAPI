<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Config\EnvLoader;
use Tests\TestCase;

/**
 * `.env` 解析的边界：行尾注释、引号、变量展开。
 *
 * 重点守的是「`KEY=   # 说明` 把注释当成值」这个坑 ——
 * 骨架 `.env.example` 里 5 个密钥字段全是这个写法，
 * 照抄的人会拿到中文注释文本当密钥，长度看起来够、能启动，
 * 但可预测且所有项目相同。
 */
final class EnvParseTest extends TestCase
{
    /** @var string 临时 .env 路径 */
    private string $file;

    /**
     * 每个用例用独立的临时文件与键名，避免相互污染。
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/sr-env-' . uniqid('', true) . '.env';
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        @unlink($this->file);

        foreach (['SR_T_EMPTY_COMMENT', 'SR_T_VALUE_COMMENT', 'SR_T_QUOTED', 'SR_T_PLAIN', 'SR_T_INLINE_HASH'] as $key) {
            unset($_ENV[$key]);
            putenv($key);
        }
    }

    /**
     * `KEY=   # 注释` 应解析成空字符串，而不是把注释当成值。
     *
     * @return void
     */
    public function testEmptyValueFollowedByCommentBecomesEmpty(): void
    {
        $this->load(<<<'ENV'
        SR_T_EMPTY_COMMENT=                 # 空=明文 | tls=STARTTLS(587)
        ENV);

        $this->assertSame('', $this->value('SR_T_EMPTY_COMMENT'), '注释不该被当成值');
    }

    /**
     * 有值 + 行尾注释：只保留值。
     *
     * @return void
     */
    public function testInlineCommentAfterValueIsStripped(): void
    {
        $this->load('SR_T_VALUE_COMMENT=smtp   # 走 SMTP 而不是 log');

        $this->assertSame('smtp', $this->value('SR_T_VALUE_COMMENT'));
    }

    /**
     * 引号内的 `#` 是值的一部分，不能被当注释。
     *
     * @return void
     */
    public function testHashInsideQuotesIsPreserved(): void
    {
        $this->load('SR_T_QUOTED="pa#ss word"');

        $this->assertSame('pa#ss word', $this->value('SR_T_QUOTED'));
    }

    /**
     * 紧贴等号的 `#` 也按注释处理（对齐 dotenv 的通用预期）。
     *
     * 真要这个值，必须加引号。
     *
     * @return void
     */
    public function testLeadingHashWithoutSpaceBecomesEmpty(): void
    {
        $this->load('SR_T_INLINE_HASH=#abc');

        $this->assertSame('', $this->value('SR_T_INLINE_HASH'));
    }

    /**
     * 普通值不受影响。
     *
     * @return void
     */
    public function testPlainValueIsUnchanged(): void
    {
        $this->load('SR_T_PLAIN=hello-world');

        $this->assertSame('hello-world', $this->value('SR_T_PLAIN'));
    }

    /**
     * 写临时 .env 并加载。
     *
     * @param string $contents 文件内容
     * @return void
     */
    private function load(string $contents): void
    {
        // heredoc 会带上前导缩进，按第一行对齐去掉
        $lines = explode("\n", $contents);
        $indent = strspn($lines[0], ' ');

        $lines = array_map(
            static fn (string $line): string => substr($line, min($indent, strspn($line, ' '))),
            $lines
        );

        file_put_contents($this->file, implode("\n", $lines) . "\n");
        EnvLoader::load($this->file);
    }

    /**
     * 读取加载后的值。
     *
     * @param string $key 键名
     * @return string 值
     */
    private function value(string $key): string
    {
        return (string) ($_ENV[$key] ?? getenv($key) ?: '');
    }
}
