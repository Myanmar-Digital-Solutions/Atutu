<?php

namespace App\Modules\Settings\Console\Commands;

use App\Modules\Settings\Services\MailDiagnostics;
use Illuminate\Console\Command;

class TestMailCommand extends Command
{
    protected $signature = 'mail:test {email : Recipient address}';

    protected $description = 'Send a test email through the effective mail transport';

    public function handle(MailDiagnostics $mail): int
    {
        $email = trim((string) $this->argument('email'));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email address.');

            return self::FAILURE;
        }

        $snapshot = $mail->snapshot();

        $target = $snapshot['driver'];

        if ($snapshot['driver'] === 'smtp') {
            $target .= ' ('.$snapshot['host'].':'.$snapshot['port'].', '.$snapshot['scheme'].')';
        }

        $this->line('Transport: '.$target);

        foreach ($snapshot['warnings'] as $warning) {
            if ($warning['level'] === 'error') {
                $this->error($warning['message']);
            } else {
                $this->warn($warning['message']);
            }
        }

        $result = $mail->sendTest($email);

        if (! $result['ok']) {
            $this->error('Test email failed: '.$result['error']);

            return self::FAILURE;
        }

        $this->info('Test email sent to '.$email.'.');

        return self::SUCCESS;
    }
}
