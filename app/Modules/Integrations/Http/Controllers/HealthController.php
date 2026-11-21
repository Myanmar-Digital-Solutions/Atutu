<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::select('select 1')),
            'cache' => $this->check(function () {
                Cache::put('atutu.health', 'ok', 10);

                return Cache::get('atutu.health') === 'ok';
            }),
            'queue' => $this->check(fn () => $this->queueReady()),
            'storage' => $this->check(fn () => $this->storageReady()),
            'broadcast' => $this->broadcastReady(),
            'sms' => $this->smsReady(),
            'push' => $this->pushReady(),
            'payments' => $this->paymentsReady(),
        ];

        if ((bool) config('atutu.health.scheduler_check', false)) {
            $checks['scheduler'] = $this->check(fn () => $this->schedulerReady());
        }

        $healthy = ! in_array(false, $checks, true);

        $payload = [
            'status' => $healthy ? 'ok' : 'degraded',
            'time' => now()->toIso8601String(),
            'services' => [
                'queue' => (string) config('queue.default'),
                'broadcast' => (string) (config('broadcasting.default') ?: 'null'),
                'sms' => (string) config('services.sms.driver', 'log'),
                'push' => (string) config('services.push.driver', 'log'),
                'payments' => (string) config('atutu.payments.driver', 'mock'),
            ],
            'checks' => $checks,
        ];

        // Uptime probes only need the pass/fail summary; environment names,
        // queue depth and failure counts are diagnostics for operators.
        if ($this->diagnosticsVisible()) {
            $payload['name'] = config('app.name');
            $payload['environment'] = (string) config('app.env');
            $payload['details'] = $this->details();
        }

        return response()->json($payload, $healthy ? 200 : 503);
    }

    private function diagnosticsVisible(): bool
    {
        if (config('app.env') !== 'production') {
            return true;
        }

        try {
            $user = auth('sanctum')->user();
        } catch (\Throwable) {
            return false;
        }

        return $user !== null && $user->isAdmin();
    }

    private function queueReady(): bool
    {
        $driver = (string) config('queue.default', 'sync');

        if ($driver === 'sync') {
            return true;
        }

        if ($driver === 'database') {
            $table = (string) config('queue.connections.database.table', 'jobs');

            return Schema::hasTable($table);
        }

        // Redis and other drivers open a connection lazily; size() forces it.
        Queue::connection()->size();

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function details(): array
    {
        $details = [];

        try {
            $driver = (string) config('queue.default', 'sync');

            if ($driver !== 'sync') {
                $details['queue_size'] = Queue::connection()->size();
            }
        } catch (\Throwable) {
            $details['queue_size'] = null;
        }

        try {
            $table = (string) config('queue.failed.table', 'failed_jobs');
            $details['failed_jobs'] = Schema::hasTable($table)
                ? DB::table($table)->count()
                : 0;
        } catch (\Throwable) {
            $details['failed_jobs'] = null;
        }

        $heartbeat = Cache::get('atutu.health.scheduler');

        $details['scheduler_last_seen_at'] = is_numeric($heartbeat)
            ? now()->setTimestamp((int) $heartbeat)->toIso8601String()
            : null;

        return $details;
    }

    private function schedulerReady(): bool
    {
        $heartbeat = Cache::get('atutu.health.scheduler');

        return is_numeric($heartbeat) && (int) $heartbeat > now()->subMinutes(2)->getTimestamp();
    }

    private function paymentsReady(): bool
    {
        $driver = (string) config('atutu.payments.driver', 'mock');

        if ($driver === 'mock'
            && app()->isProduction()
            && ! (bool) config('atutu.payments.allow_mock', false)) {
            return false;
        }

        return $this->hostedPaymentReady();
    }

    private function hostedPaymentReady(): bool
    {
        $hosted = (array) config('atutu.payments.hosted', []);
        $driver = (string) ($hosted['driver'] ?? '');

        if ($driver === '' || ($hosted[$driver]['enabled'] ?? false) !== true) {
            return true;
        }

        return match ($driver) {
            'wave' => filled($hosted[$driver]['merchant_id'] ?? null)
                && filled($hosted[$driver]['secret'] ?? null)
                && filled($hosted[$driver]['frontend_result_url'] ?? null)
                && filled($hosted[$driver]['backend_result_url'] ?? null),
            default => false,
        };
    }

    private function storageReady(): bool
    {
        $disk = Storage::disk((string) config('filesystems.default', 'local'));
        $path = 'health/'.Str::uuid().'.txt';

        if (! $disk->put($path, 'ok')) {
            return false;
        }

        $contents = $disk->get($path);
        $disk->delete($path);

        return $contents === 'ok';
    }

    private function broadcastReady(): bool
    {
        $driver = (string) (config('broadcasting.default') ?: 'null');
        $connection = config("broadcasting.connections.{$driver}");

        if (! is_array($connection)) {
            return false;
        }

        return match ($driver) {
            'null', 'log' => true,
            'reverb' => filled($connection['key'] ?? null) && filled($connection['secret'] ?? null),
            'pusher' => filled($connection['key'] ?? null)
                && filled($connection['secret'] ?? null)
                && filled($connection['app_id'] ?? null),
            default => true,
        };
    }

    private function smsReady(): bool
    {
        return match ((string) config('services.sms.driver', 'log')) {
            'log' => true,
            'twilio' => filled(config('services.sms.twilio.sid'))
                && filled(config('services.sms.twilio.token'))
                && filled(config('services.sms.twilio.from')),
            'firebase' => filled(config('services.firebase.project_id'))
                && filled(config('services.firebase.api_key')),
            default => false,
        };
    }

    private function pushReady(): bool
    {
        if ((string) config('services.push.driver', 'log') !== 'fcm') {
            return (string) config('services.push.driver', 'log') === 'log';
        }

        $json = config('services.push.fcm.credentials_json');

        if (is_string($json) && $json !== '') {
            $decoded = json_decode($json, true);

            return is_array($decoded)
                && filled($decoded['project_id'] ?? null)
                && filled($decoded['private_key'] ?? null);
        }

        $path = config('services.push.fcm.credentials_path');

        return is_string($path) && $path !== '' && is_file($path);
    }

    private function check(callable $callback): bool
    {
        try {
            return (bool) $callback();
        } catch (\Throwable) {
            return false;
        }
    }
}
