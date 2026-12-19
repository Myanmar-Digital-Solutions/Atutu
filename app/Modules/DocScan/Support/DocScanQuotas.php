<?php

namespace App\Modules\DocScan\Support;

use App\Modules\MiniApps\Platform\Entitlement;
use App\Modules\MiniApps\Platform\EntitlementService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Arr;

/**
 * How far a member may go before the scanner asks for a plan.
 *
 * CamScanner's premium list is a subscription; Atutu already has two tier systems
 * (Mingalarpar cards and membership plans) and the platform deliberately flattens both
 * into an entitlement rank so no app decides eligibility alone. So the scanner asks for a
 * rank and never names a price. A deployment with no plans at all sets premium_rank to 0,
 * which makes every ceiling the premium one and the gate invisible.
 *
 * The numbers themselves live in config/atutu.php under `docscan.free` and
 * `docscan.premium` because they are an operator's decision, not a constant: the amount of
 * identity-document storage a shared server can carry depends on the disk it runs on.
 */
final class DocScanQuotas
{
    /** @var list<string> */
    public const KEYS = [
        'documents',
        'storage_mb',
        'pages_per_document',
        'collaborators_per_document',
        'share_links_per_document',
        'ocr_pages_per_day',
    ];

    /** @var list<string> */
    public const FLAGS = ['passcode', 'watermark_free', 'batch_export'];

    public function __construct(private readonly EntitlementService $entitlements) {}

    public function entitlementFor(User $user): Entitlement
    {
        return $this->entitlements->for($user);
    }

    public function isPremium(User $user): bool
    {
        $rank = (int) config('atutu.docscan.premium_rank', 1);

        // A gate set to zero is no gate: a deployment without plans should not show a
        // member a wall they cannot buy their way past.
        return $rank <= 0 || $this->entitlements->reaches($user, $rank);
    }

    /**
     * @return array<string, int|bool>
     */
    public function limits(User $user): array
    {
        $free = (array) config('atutu.docscan.free', []);
        $premium = (array) config('atutu.docscan.premium', []);
        $row = $this->isPremium($user) ? array_merge($free, $premium) : $free;

        $limits = [];

        foreach (self::KEYS as $key) {
            $limits[$key] = max(0, (int) Arr::get($row, $key, 0));
        }

        foreach (self::FLAGS as $flag) {
            $limits[$flag] = (bool) Arr::get($row, $flag, false);
        }

        return $limits;
    }

    /**
     * The refusal a member reads, in the same words whatever ceiling they hit.
     */
    public function ceilingName(string $key): string
    {
        return match ($key) {
            'documents' => 'saved documents',
            'storage_mb' => 'storage',
            'pages_per_document' => 'pages in one document',
            'collaborators_per_document' => 'collaborators on one document',
            'share_links_per_document' => 'share links on one document',
            'ocr_pages_per_day' => 'text extractions today',
            'passcode' => 'passcode-locked documents',
            'watermark_free' => 'exports without the Atutu watermark',
            'batch_export' => 'multi-document exports',
            default => str_replace('_', ' ', $key),
        };
    }

    /**
     * @param  array<string, int|float>  $used
     * @return array<string, mixed>
     */
    public function plan(User $user, array $used = []): array
    {
        $limits = $this->limits($user);
        $entitlement = $this->entitlementFor($user);

        return [
            'premium' => $this->isPremium($user),
            'source' => $entitlement->source,
            'label' => $entitlement->label,
            'rank' => $entitlement->rank,
            'premium_rank' => (int) config('atutu.docscan.premium_rank', 1),
            'expires_at' => $entitlement->expiresAt?->toIso8601String(),
            'limits' => $limits,
            'used' => (object) $used,
        ];
    }
}
