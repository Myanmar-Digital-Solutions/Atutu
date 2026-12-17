<?php

namespace App\Modules\Integrations\Console\Commands;

use App\Modules\Integrations\Push\VapidKeys;
use Illuminate\Console\Command;
use Throwable;

class GenerateWebPushKeys extends Command
{
    protected $signature = 'web-push:keys
        {--force : Replace the current pair, which invalidates every browser subscription}';

    protected $description = 'Create the VAPID key pair the web app needs to send browser push';

    public function handle(): int
    {
        $path = (string) config('services.push.web.keys_path');
        $publicKey = VapidKeys::publicKey();

        if ($publicKey !== null && ! $this->option('force')) {
            $this->info('Web push keys already exist at '.$path.'.');
            $this->line('Public key: '.$publicKey);

            return self::SUCCESS;
        }

        if ($publicKey !== null) {
            $this->warn('Replacing the pair invalidates every registered browser subscription.');
        }

        try {
            $keys = VapidKeys::generate();
        } catch (Throwable $exception) {
            $this->error('The VAPID pair could not be created: '.$exception->getMessage());

            foreach ($this->opensslRemedy() as $line) {
                $this->line($line);
            }

            return self::FAILURE;
        }

        $this->info('Wrote the key pair to '.$path.'.');
        $this->line('Public key: '.$keys['publicKey']);
        $this->line('The web app reads it from the push block of /api/v1/app/config; nothing else to configure.');

        return self::SUCCESS;
    }

    /**
     * A PHP build without an OpenSSL config file refuses to create an EC key, and
     * OpenSSL reads that variable when the extension boots, so it has to be set
     * before PHP starts. Naming a config file the machine actually has turns a
     * dead end into one copied command.
     *
     * @return list<string>
     */
    private function opensslRemedy(): array
    {
        if (getenv('OPENSSL_CONF') !== false) {
            return ['The OPENSSL_CONF in use ('.getenv('OPENSSL_CONF').') is not readable by PHP.'];
        }

        $config = collect([
            str_replace('\\', '/', dirname(PHP_BINARY)).'/extras/openssl/openssl.cnf',
            'C:/xampp/php/extras/openssl/openssl.cnf',
        ])->first(fn (string $file) => is_readable($file));

        if ($config === null) {
            return ['Point OPENSSL_CONF at a readable openssl.cnf and run this command again.'];
        }

        return [
            'On this machine, run it as:',
            '  cmd:  set OPENSSL_CONF='.$config.' && php artisan web-push:keys',
            '  bash: OPENSSL_CONF='.$config.' php artisan web-push:keys',
        ];
    }
}
