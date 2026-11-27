<?php

declare(strict_types=1);

namespace SunsetReverie\Mail;

use SunsetReverie\Log\LogManager;
use SunsetReverie\Mail\Exception\MailException;

/**
 * 邮件管理器。
 *
 * 配置（config/mail.php）：
 *
 *   'default' => env('MAIL_MAILER', 'log'),
 *   'mailers' => [
 *       'log'   => ['driver' => 'log'],
 *       'smtp'  => ['driver' => 'smtp', 'host' => ..., 'port' => ..., ...],
 *   ],
 */
final class MailManager
{
    /** @var array<string, MailerInterface> 已创建的发送器 */
    private array $mailers = [];

    /**
     * @param array<string, mixed> $config 邮件配置
     * @param LogManager $log 日志（log 驱动使用）
     */
    public function __construct(
        private readonly array $config,
        private readonly LogManager $log,
    ) {
    }

    /**
     * 取发送器。
     *
     * @param string|null $name 名称（null 表示默认）
     * @return MailerInterface 发送器
     * @throws MailException 配置不存在时抛出
     */
    public function mailer(?string $name = null): MailerInterface
    {
        $name ??= (string) ($this->config['default'] ?? 'log');

        if (isset($this->mailers[$name])) {
            return $this->mailers[$name];
        }

        $mailerConfig = (array) ($this->config['mailers'][$name] ?? []);

        if ($mailerConfig === []) {
            throw new MailException(sprintf('未配置邮件发送器 [%s]，请在 config/mail.php 中定义', $name));
        }

        $this->mailers[$name] = $this->buildMailer($mailerConfig);

        return $this->mailers[$name];
    }

    /**
     * 用**运行时配置**构造一个发送器（不入缓存，不改单例）。
     *
     * 解决什么问题：SMTP 参数存在数据库里（后台「系统设置 → 邮件」）时，
     * 只靠 config/mail.php 的静态配置发不了信。之前只能绕过 MailManager
     * 直接 `new SmtpMailer(...)`，等于把驱动细节复制到业务层。
     *
     * ```php
     * $settings = $db->table('settings')->where('key', 'sys_mail')->first();
     *
     * $mailer = Mail::withConfig([
     *     'driver' => 'smtp',
     *     'host' => $settings['host'],
     *     'port' => (int) $settings['port'],
     *     'encryption' => $settings['encryption'],   // 空 / tls / ssl
     *     'username' => $settings['username'],
     *     'password' => $settings['password'],
     *     'from' => $settings['from'],
     *     'from_name' => $settings['from_name'],
     * ]);
     *
     * $mailer->send(new Message(...));
     * ```
     *
     * 为什么不缓存：配置来自数据库，可能随时改。缓存起来会让「改了设置不生效」，
     * 而那正是后台设置页最容易让人困惑的地方。
     *
     * @param array<string, mixed> $config 与 config/mail.php 里 mailers.* 同结构
     * @return MailerInterface 发送器
     * @throws MailException 驱动不支持时抛出
     */
    public function withConfig(array $config): MailerInterface
    {
        return $this->buildMailer($config);
    }

    /**
     * 按配置构造发送器实例。
     *
     * @param array<string, mixed> $config 发送器配置
     * @return MailerInterface 发送器
     * @throws MailException 驱动不支持时抛出
     */
    private function buildMailer(array $config): MailerInterface
    {
        return match ((string) ($config['driver'] ?? 'log')) {
            'log' => new LogMailer($this->log),
            'smtp' => new SmtpMailer(
                host: (string) ($config['host'] ?? '127.0.0.1'),
                port: (int) ($config['port'] ?? 25),
                username: (string) ($config['username'] ?? ''),
                password: (string) ($config['password'] ?? ''),
                from: (string) ($config['from'] ?? 'noreply@example.com'),
                fromName: (string) ($config['from_name'] ?? ''),
                timeout: (int) ($config['timeout'] ?? 10),
                // null / 'ssl'（465）/ 'tls'（587）；空字符串归一成 null
                encryption: $this->normalizeEncryption($config['encryption'] ?? null),
                verifyPeer: (bool) ($config['verify_peer'] ?? true),
            ),
            default => throw new MailException(sprintf(
                '不支持的邮件驱动 [%s]，可用：log / smtp',
                (string) ($config['driver'] ?? '')
            )),
        };
    }

    /**
     * 直接发送。
     *
     * @param Message $message 邮件
     * @param string|null $mailer 发送器名
     * @return void
     */
    public function send(Message $message, ?string $mailer = null): void
    {
        $this->mailer($mailer)->send($message);
    }

    /**
     * 替换发送器（测试用）。
     *
     * @param string $name 名称
     * @param MailerInterface $mailer 发送器
     * @return self 当前实例
     */
    public function extend(string $name, MailerInterface $mailer): self
    {
        $this->mailers[$name] = $mailer;

        return $this;
    }

    /**
     * 归一化加密配置。
     *
     * `.env` 里没设置时读到的是空字符串（`MAIL_ENCRYPTION=`），
     * 直接传给 SmtpMailer 会被当成「不支持的值」报错。
     * 这里把空串、空格归一成 null（明文连接）。
     *
     * @param mixed $value 配置值
     * @return string|null null / 'ssl' / 'tls'
     */
    private function normalizeEncryption(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));

        return $normalized === '' ? null : $normalized;
    }
}
