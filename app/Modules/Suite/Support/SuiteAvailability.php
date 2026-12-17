<?php

namespace App\Modules\Suite\Support;

use App\Modules\Applications\Services\ApplicationRegistry;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Subscriptions\Services\EntitlementService;
use App\Modules\Suite\Models\SuiteWorkspace;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Whether a workspace may open a suite app at all, before anyone's role is asked.
 *
 * Two authorities decide and both must agree. Enablement is the tenant's own
 * switch — what the workspace turned on for the work it actually does. Plan
 * coverage is the platform's commercial say over the same app. Neither one is
 * derived from the other, so a workspace that enabled Desk but never bought it
 * still cannot open it, and a plan that sells CRM does not reopen a CRM the
 * workspace deliberately closed.
 *
 * The suite is a paid product, so coverage starts from nothing: a workspace holds no
 * app until a subscription pays for it. `atutu.suite.require_paid_plan` is the one
 * switch that restores the older tolerant rule — no subscription at all means
 * nothing was ever bought, so nothing is restricted — which is what fixtures and a
 * staged rollout of the paywall run on. Either way, once a workspace does hold a
 * subscription that row is the whole of its licence, so a plan that ran out never
 * leaves an app open behind it.
 */
final class SuiteAvailability
{
    public const LOCKED_DISABLED = 'disabled';

    public const LOCKED_PLAN = 'plan';

    /** Nothing this workspace holds pays for the suite. */
    public const LOCKED_UNSUBSCRIBED = 'unsubscribed';

    public function __construct(
        private readonly ApplicationRegistry $registry,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * The state of every registered app for one workspace, in launcher order.
     *
     * @return array<string, array{open: bool, enabled: bool, in_plan: bool, locked_reason: string|null}>
     */
    public function forWorkspace(SuiteWorkspace $workspace): array
    {
        $enabled = array_flip($this->registry->enabledApps($workspace));

        // Read the subscription once: `covers()` walks the plan's features and the
        // add-on items, and the launcher asked for six apps at the same price.
        [$licensed, $subscription] = $this->licence($workspace);

        $out = [];

        foreach (SuiteApps::slugs() as $app) {
            $inPlan = $this->covered($licensed, $subscription, $app);
            $reason = $this->reason(isset($enabled[$app]), $inPlan, $licensed);

            $out[$app] = [
                'open' => $reason === null,
                'enabled' => isset($enabled[$app]),
                'in_plan' => $inPlan,
                'locked_reason' => $reason,
            ];
        }

        return $out;
    }

    /**
     * @return array{open: bool, enabled: bool, in_plan: bool, locked_reason: string|null}
     */
    public function state(SuiteWorkspace $workspace, string $app): array
    {
        $enabled = $this->registry->isAvailable($workspace, $app);

        [$licensed, $subscription] = $this->licence($workspace);
        $inPlan = $this->covered($licensed, $subscription, $app);

        $reason = $this->reason($enabled, $inPlan, $licensed);

        return [
            'open' => $reason === null,
            'enabled' => $enabled,
            'in_plan' => $inPlan,
            'locked_reason' => $reason,
        ];
    }

    public function isOpen(SuiteWorkspace $workspace, string $app): bool
    {
        return $this->state($workspace, $app)['open'];
    }

    /**
     * The subscription the suite is trading on right now, if any.
     *
     * @return array{0: bool, 1: SuiteSubscription|null} whether a plan is paying, and which row
     */
    public function licence(SuiteWorkspace $workspace): array
    {
        $subscription = $this->entitlements->currentSubscription($workspace);

        return [$subscription !== null && $subscription->isLicensed(), $subscription];
    }

    /**
     * Refuse a request whose app the workspace cannot open, naming the side that
     * refused it so the caller knows whether to ask an admin, subscribe, or upgrade.
     *
     * @throws HttpException
     */
    public function gate(SuiteWorkspace $workspace, string $app): void
    {
        $state = $this->state($workspace, $app);

        if ($state['open']) {
            return;
        }

        $name = SuiteApps::name($app);

        abort(
            403,
            match ($state['locked_reason']) {
                self::LOCKED_UNSUBSCRIBED => $name.' needs a paid Business Suite plan. Subscribe from Business Suite > Plans to open it.',
                self::LOCKED_PLAN => $name.' is not part of this workspace\'s plan. Upgrade to open it.',
                default => $name.' is switched off for this workspace. A workspace admin or the owner can turn it back on in Business Suite > Apps.',
            },
        );
    }

    /**
     * An app is sold when the licence covers it — or, with the paywall switched off
     * and nothing bought at all, when no plan has been asked to refuse it.
     */
    private function covered(bool $licensed, ?SuiteSubscription $subscription, string $app): bool
    {
        if ($subscription === null) {
            return ! self::requiresPaidPlan();
        }

        return $licensed && $subscription->covers($app);
    }

    public static function requiresPaidPlan(): bool
    {
        return (bool) config('atutu.suite.require_paid_plan', true);
    }

    private function reason(bool $enabled, bool $inPlan, bool $licensed): ?string
    {
        if (! $enabled) {
            return self::LOCKED_DISABLED;
        }

        if (! $licensed && self::requiresPaidPlan()) {
            return self::LOCKED_UNSUBSCRIBED;
        }

        return $inPlan ? null : self::LOCKED_PLAN;
    }
}
