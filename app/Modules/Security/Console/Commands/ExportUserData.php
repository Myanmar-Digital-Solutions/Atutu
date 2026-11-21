<?php

namespace App\Modules\Security\Console\Commands;

use App\Modules\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Produces a portable JSON export of everything the platform holds about one
 * member. Deletion already anonymises; export completes the data-subject
 * rights pair.
 */
class ExportUserData extends Command
{
    protected $signature = 'data:export
        {user : User id, phone, username or email}
        {--path= : Write the JSON to this file instead of stdout}';

    protected $description = 'Export one member\'s stored data as JSON';

    public function handle(): int
    {
        $identifier = trim((string) $this->argument('user'));

        $user = ctype_digit($identifier)
            ? User::withTrashed()->find((int) $identifier)
            : User::withTrashed()->matchingSearch($identifier)->first();

        if ($user === null) {
            $this->error('No user matches that identifier.');

            return self::FAILURE;
        }

        $payload = [
            'schema_version' => 1,
            'exported_at' => now()->toIso8601String(),
            'user' => $this->profile($user),
            'devices' => $this->rows('devices', $user->id, [
                'id', 'install_id', 'platform', 'device_name', 'device_model', 'manufacturer',
                'os_version', 'app_version', 'app_build', 'locale', 'timezone', 'is_tablet',
                'first_seen_at', 'last_seen_at', 'created_at',
            ]),
            'wallet' => $this->wallet($user->id),
            'wallet_transactions' => $this->rows('wallet_transactions', $user->id, null, 'id'),
            'payments' => $this->rows('payments', $user->id, null, 'id'),
            'orders' => $this->orders($user->id),
            'membership_subscriptions' => $this->rows('membership_subscriptions', $user->id, null, 'id'),
            'loyalty' => $this->rows('loyalty_accounts', $user->id),
            'loyalty_transactions' => $this->rows('loyalty_transactions', $user->id, null, 'id'),
            'market_redemptions' => $this->rows('mingalarpar_market_redemptions', $user->id, null, 'id'),
            'market_savings' => $this->rows('mingalarpar_market_savings', $user->id),
            'market_savings_transactions' => $this->rows('mingalarpar_market_savings_transactions', $user->id, null, 'id'),
            'notifications' => $this->rows('user_notifications', $user->id, null, 'id', 1000),
        ];

        $json = json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if ($json === false) {
            $this->error('Failed to encode the export.');

            return self::FAILURE;
        }

        $path = $this->option('path');

        if (is_string($path) && $path !== '') {
            if (file_put_contents($path, $json."\n") === false) {
                $this->error('Unable to write '.$path);

                return self::FAILURE;
            }

            $this->info("Exported user {$user->id} to {$path}");

            return self::SUCCESS;
        }

        $this->line($json);

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(User $user): array
    {
        $fields = [
            'id', 'name', 'phone', 'email', 'username', 'about', 'date_of_birth', 'gender',
            'location', 'website', 'discoverable', 'message_privacy', 'call_privacy',
            'last_seen_visibility', 'profile_photo_visibility', 'location_privacy',
            'moments_visible_days',
            'read_receipts', 'push_notifications', 'push_previews', 'verified_at',
            'last_seen_at', 'deactivated_at', 'created_at', 'updated_at', 'deleted_at',
        ];

        $profile = [];

        foreach ($fields as $field) {
            $value = $user->getAttribute($field);

            $profile[$field] = $value instanceof \DateTimeInterface
                ? $value->format(DATE_ATOM)
                : $value;
        }

        return $profile;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function wallet(int $userId): ?array
    {
        if (! Schema::hasTable('wallets')) {
            return null;
        }

        $wallet = DB::table('wallets')->where('user_id', $userId)->first();

        return $wallet === null ? null : (array) $wallet;
    }

    /**
     * @param  list<string>|null  $columns
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, int $userId, ?array $columns = null, string $orderBy = 'created_at', int $limit = 0): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $query = DB::table($table)->where('user_id', $userId);

        if ($columns !== null) {
            $query->select($columns);
        }

        if (Schema::hasColumn($table, $orderBy)) {
            $query->orderBy($orderBy);
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get()->map(fn ($row) => (array) $row)->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orders(int $userId): array
    {
        if (! Schema::hasTable('orders')) {
            return [];
        }

        $orders = DB::table('orders')
            ->where('user_id', $userId)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        if ($orders === [] || ! Schema::hasTable('order_items')) {
            return $orders;
        }

        $items = DB::table('order_items')
            ->whereIn('order_id', array_column($orders, 'id'))
            ->orderBy('id')
            ->get()
            ->groupBy('order_id');

        foreach ($orders as $index => $order) {
            $orders[$index]['items'] = $items->get($order['id'], collect())
                ->map(fn ($row) => (array) $row)
                ->values()
                ->all();
        }

        return $orders;
    }
}
