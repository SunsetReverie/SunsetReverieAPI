<?php

declare(strict_types=1);

namespace Tests\Unit;

use SunsetReverie\Log\LogManager;
use SunsetReverie\Mail\Exception\MailException;
use SunsetReverie\Mail\LogMailer;
use SunsetReverie\Mail\MailManager;
use SunsetReverie\Mail\Message;
use SunsetReverie\Mail\SmtpMailer;
use Tests\TestCase;

/**
 * 邮件：运行时配置 + Reply-To。
 *
 * 两块能力对应两个真实需求：
 *
 * 1. `withConfig()` —— SMTP 参数存在数据库（后台「系统设置 → 邮件」）时，
 *    `config/mail.php` 的静态配置用不上，之前只能绕过 MailManager 直接
 *    `new SmtpMailer(...)`，等于把驱动细节复制到业务层。
 *
 * 2. `Message::replyTo` —— 从 noreply@ 发通知，但用户点「回复」要到客服邮箱。
 */
final class MailRuntimeConfigTest extends TestCase
{
    /** @var string 临时日志目录 */
    private string $logDir;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/sr-mail-' . uniqid('', true);
        mkdir($this->logDir, 0755, true);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach (glob($this->logDir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->logDir);
    }

    /**
     * 按运行时配置造出 SMTP 发送器，参数原样落到位。
     *
     * @return void
     */
    public function testWithConfigBuildsSmtpMailer(): void
    {
        $manager = $this->manager();

        $mailer = $manager->withConfig([
            'driver' => 'smtp',
            'host' => 'smtp.qq.com',
            'port' => 465,
            'encryption' => 'ssl',
            'username' => 'me@qq.com',
            'password' => 'authcode',
            'from' => 'me@qq.com',
            'from_name' => '夕梦',
        ]);

        $this->assertTrue($mailer instanceof SmtpMailer);

        $read = static function (string $name) use ($mailer): mixed {
            return (new \ReflectionClass($mailer))->getProperty($name)->getValue($mailer);
        };

        $this->assertSame('smtp.qq.com', $read('host'));
        $this->assertSame(465, $read('port'));
        $this->assertSame('ssl', $read('encryption'));
        $this->assertSame('me@qq.com', $read('from'));
        $this->assertSame('夕梦', $read('fromName'));
    }

    /**
     * 空字符串的 encryption 归一成 null（表示明文）。
     *
     * @return void
     */
    public function testEmptyEncryptionNormalizesToNull(): void
    {
        $mailer = $this->manager()->withConfig(['driver' => 'smtp', 'encryption' => '']);

        $value = (new \ReflectionClass($mailer))->getProperty('encryption')->getValue($mailer);

        $this->assertNull($value, '空字符串应归一成 null，否则会被当成「未知加密方式」');
    }

    /**
     * 不支持的驱动要抛异常。
     *
     * @return void
     */
    public function testUnsupportedDriverThrows(): void
    {
        $this->assertThrows(
            MailException::class,
            fn () => $this->manager()->withConfig(['driver' => 'ses'])
        );
    }

    /**
     * `withConfig()` 不污染 `mailer()` 的单例。
     *
     * 后台改了 SMTP 配置后，不该影响其他地方用默认发送器。
     *
     * @return void
     */
    public function testWithConfigDoesNotAffectDefaultMailer(): void
    {
        $manager = $this->manager();

        $manager->withConfig(['driver' => 'smtp', 'host' => 'x']);

        $this->assertTrue($manager->mailer() instanceof LogMailer, '默认发送器不该被替换');
    }

    /**
     * `replyTo` 出现在报文头里。
     *
     * @return void
     */
    public function testReplyToAppearsInHeaders(): void
    {
        $mailer = new SmtpMailer(host: '127.0.0.1', fromName: '夕梦');

        $payload = (new \ReflectionMethod($mailer, 'buildPayload'))->invoke(
            $mailer,
            new Message('a@b.c', '测试', '<p>hi</p>', replyTo: 'support@example.com')
        );

        $this->assertStringContains('Reply-To: <support@example.com>', $payload);
    }

    /**
     * 没指定 `replyTo` 时不加这个头。
     *
     * 让客户端退回用 `From` 是更常见的行为，不该强行塞一个空的。
     *
     * @return void
     */
    public function testNoReplyToHeaderWhenEmpty(): void
    {
        $mailer = new SmtpMailer(host: '127.0.0.1');

        $payload = (new \ReflectionMethod($mailer, 'buildPayload'))->invoke(
            $mailer,
            new Message('a@b.c', '测试', '<p>hi</p>')
        );

        $this->assertFalse(str_contains($payload, 'Reply-To'), '未指定时不该出现该头');
    }

    /**
     * 造一个 MailManager（默认 log 驱动）。
     *
     * @return MailManager 管理器
     */
    private function manager(): MailManager
    {
        $log = new LogManager([
            'default' => 'single',
            'channels' => [
                'single' => ['driver' => 'single', 'path' => $this->logDir],
            ],
        ]);

        return new MailManager([
            'default' => 'log',
            'mailers' => ['log' => ['driver' => 'log']],
        ], $log);
    }
}
