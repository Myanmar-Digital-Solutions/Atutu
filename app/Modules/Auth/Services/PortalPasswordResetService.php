<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Mail\PortalPasswordResetMail;
use App\Modules\Auth\Models\PortalPasswordResetToken;
use App\Modules\Mingalarpar\Services\MarketMerchantService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class PortalPasswordResetService
{
    public const PORTAL_ADMIN = 'admin';

    public const PORTAL_MERCHANT = 'merchant';

    /**
     * @var array<string, array{label: string, login_route: string, reset_route: string}>
     */
    private const PORTALS = [
        self::PORTAL_ADMIN => [
            'label' => 'Atutu Admin',
            'login_route' => 'admin.login',
            'reset_route' => 'admin.password.reset',
        ],
        self::PORTAL_MERCHANT => [
            'label' => 'Mingalarpar Merchant',
            'login_route' => 'merchant.login',
            'reset_route' => 'merchant.password.reset',
        ],
    ];

    public function __construct(
        private readonly MarketMerchantService $merchants,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{label: string, login_route: string, reset_route: string}
     */
    public function portal(string $portal): array
    {
        if (! isset(self::PORTALS[$portal])) {
            throw new InvalidArgumentException('Unknown password reset portal.');
        }

        return self::PORTALS[$portal];
    }

    /**
     * Always reports success so the endpoint cannot be used to discover which
     * email addresses belong to portal accounts.
     */
    public function request(string $portal, string $email): void
    {
        $this->portal($portal);
        $email = strtolower(trim($email));

        $user = User::query()->byEmail($email)->first();

        if ($user === null || ! $this->eligible($portal, $user)) {
            return;
        }

        $cooldown = max(1, (int) config('atutu.security.password_reset_cooldown', 60));

        $existing = PortalPasswordResetToken::query()
            ->where('user_id', $user->id)
            ->where('portal', $portal)
            ->first();

        if ($existing?->created_at !== null
            && $existing->created_at->gt(Carbon::now()->subSeconds($cooldown))) {
            return;
        }

        $token = Str::random(64);
        $ttl = max(5, (int) config('atutu.security.password_reset_ttl', 60));

        PortalPasswordResetToken::query()->updateOrCreate(
            ['user_id' => $user->id, 'portal' => $portal],
            ['token_hash' => Hash::make($token), 'created_at' => now()],
        );

        $url = route($this->portal($portal)['reset_route'], [
            'user' => $user->id,
            'token' => $token,
        ]);

        try {
            Mail::to($user->email)->send(new PortalPasswordResetMail(
                $user,
                $url,
                $this->portal($portal)['label'],
                $ttl,
            ));
        } catch (\Throwable $exception) {
            Log::warning('Portal password reset email failed.', [
                'portal' => $portal,
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);
        }

        $this->audit->log('portal.password_reset_requested', null, $user, ['portal' => $portal]);
    }

    public function reset(string $portal, int $userId, string $token, string $password): User
    {
        $this->portal($portal);

        $user = User::query()->find($userId);

        if ($user === null || ! $this->eligible($portal, $user)) {
            throw ValidationException::withMessages([
                'token' => 'This password reset link is invalid or has expired.',
            ]);
        }

        $record = PortalPasswordResetToken::query()
            ->where('user_id', $user->id)
            ->where('portal', $portal)
            ->first();

        $ttl = max(5, (int) config('atutu.security.password_reset_ttl', 60));

        if ($record === null
            || $record->created_at === null
            || $record->created_at->lt(Carbon::now()->subMinutes($ttl))
            || ! Hash::check($token, $record->token_hash)) {
            throw ValidationException::withMessages([
                'token' => 'This password reset link is invalid or has expired.',
            ]);
        }

        DB::transaction(function () use ($user, $record, $password): void {
            $user->forceFill(['password' => $password])->save();

            $record->delete();
            $user->tokens()->delete();

            DB::table('sessions')->where('user_id', $user->id)->delete();
        });

        $this->audit->log('portal.password_reset_completed', $user, $user, ['portal' => $portal]);

        return $user;
    }

    private function eligible(string $portal, User $user): bool
    {
        if ($user->isBanned() || $user->password === null) {
            return false;
        }

        return match ($portal) {
            self::PORTAL_ADMIN => $user->isAdmin(),
            self::PORTAL_MERCHANT => $this->managesMerchant($user),
            default => false,
        };
    }

    private function managesMerchant(User $user): bool
    {
        try {
            $this->merchants->merchantFor($user);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }
}
