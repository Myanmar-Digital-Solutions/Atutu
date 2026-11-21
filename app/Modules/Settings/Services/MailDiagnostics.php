<?php

namespace App\Modules\Settings\Services;

use App\Modules\Settings\Mail\TestMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Read-only view of the effective mail transport plus a guarded test send.
 * The effective transport is the config after SettingsConfigurator has
 * overlaid saved settings, so this reflects what real mail will use.
 */
class MailDiagnostics
{
    public const LAST_TEST_KEY = 'atutu.mail.last_test';

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * @return array{
     *     driver: string,
     *     host: string,
     *     port: int,
     *     scheme: string,
     *     username: string,
     *     from_address: string,
     *     from_name: string,
     *     reply_to_address: string,
     *     password_set: bool,
     *     warnings: list<array{level: string, message: string}>,
     *     last_test: array<string, mixed>|null
     * }
     */
    public function snapshot(): array
    {
        $driver = (string) config('mail.default', 'log');

        return [
            'driver' => $driver,
            'host' => (string) config('mail.mailers.smtp.host', ''),
            'port' => (int) config('mail.mailers.smtp.port', 0),
            'scheme' => (string) (config('mail.mailers.smtp.scheme') ?: 'auto'),
            'username' => (string) config('mail.mailers.smtp.username', ''),
            'from_address' => (string) config('mail.from.address', ''),
            'from_name' => (string) config('mail.from.name', ''),
            'reply_to_address' => (string) config('mail.reply_to.address', ''),
            'password_set' => $this->settings->has('mail.password'),
            'warnings' => $this->warnings($driver),
            'last_test' => $this->lastTest(),
        ];
    }

    /**
     * @return array{ok: bool, error: string|null}
     */
    public function sendTest(string $recipient, ?int $userId = null): array
    {
        try {
            Mail::to($recipient)->send(new TestMail);
            $result = ['ok' => true, 'error' => null];
        } catch (Throwable $exception) {
            $result = ['ok' => false, 'error' => $exception->getMessage()];
        }

        try {
            Cache::put(self::LAST_TEST_KEY, [
                'ok' => $result['ok'],
                'recipient' => $recipient,
                'error' => $result['error'] === null ? null : mb_substr($result['error'], 0, 500),
                'at' => now()->toIso8601String(),
                'user_id' => $userId,
            ], now()->addDays(30));
        } catch (Throwable) {
            // Diagnostics must never make a send look failed.
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastTest(): ?array
    {
        try {
            $value = Cache::get(self::LAST_TEST_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * @return list<array{level: string, message: string}>
     */
    private function warnings(string $driver): array
    {
        $warnings = [];

        if ($driver === 'log') {
            $warnings[] = [
                'level' => 'warn',
                'message' => 'The mailer is set to log: messages are written to the log file and never delivered.',
            ];
        } elseif ($driver === 'array') {
            $warnings[] = [
                'level' => 'warn',
                'message' => 'The array mailer discards every message. Choose SMTP to deliver real email.',
            ];
        } elseif ($driver === 'sendmail' && PHP_OS_FAMILY === 'Windows') {
            $warnings[] = [
                'level' => 'error',
                'message' => 'Sendmail is not available on Windows. Choose SMTP instead.',
            ];
        } elseif ($driver === 'smtp') {
            $warnings = array_merge($warnings, $this->smtpWarnings());
        }

        return $warnings;
    }

    /**
     * @return list<array{level: string, message: string}>
     */
    private function smtpWarnings(): array
    {
        $warnings = [];

        $host = trim((string) config('mail.mailers.smtp.host', ''));
        $username = trim((string) config('mail.mailers.smtp.username', ''));
        $scheme = config('mail.mailers.smtp.scheme');

        if ($host === '') {
            $warnings[] = ['level' => 'error', 'message' => 'No SMTP host is saved.'];
        }

        if ($scheme !== null && $scheme !== '' && ! in_array($scheme, ['smtp', 'smtps'], true)) {
            $warnings[] = [
                'level' => 'error',
                'message' => 'Encryption value "'.$scheme.'" is not supported. Choose Auto, STARTTLS or SSL.',
            ];
        }

        if ($username !== '' && ! $this->settings->has('mail.password')) {
            $warnings[] = [
                'level' => 'error',
                'message' => 'An SMTP username is set but no password is saved. Add the password under Transport.',
            ];
        }

        $from = trim((string) config('mail.from.address', ''));

        if ($from === '' || $from === 'hello@example.com') {
            $warnings[] = [
                'level' => 'warn',
                'message' => 'The sender address is still the placeholder. Set the From address to a mailbox the transport is allowed to send for.',
            ];
        }

        return $warnings;
    }
}
