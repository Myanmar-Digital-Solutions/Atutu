<?php

namespace App\Modules\Suite\Support;

use App\Modules\Applications\Services\ApplicationRegistry;
use App\Modules\Subscriptions\Services\EntitlementService;
use App\Modules\Suite\Models\SuiteWorkspace;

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
 * Both sides keep the tolerant rule the launcher already runs on: no enablement
 * rows and no subscription means nothing is restricted, so a workspace predating
 * licensing loses no app until a plan or an explicit switch is attached to it.
 */
final class SuiteAvailability
{
    public const LOCKED_DISABLED = 'disabled';

    public const LOCKED_PLAN = 'plan';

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
        $subscription = $this->entitlements->currentSubscription($workspace);

        $out = [];

        foreach (SuiteApps::slugs() as $app) {
            $inPlan = $subscription === null || $subscription->covers($app);
            $reason = $this->reason(isset($enabled[$app]), $inPlan);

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

        $subscription = $this->entitlements->currentSubscription($workspace);
        $inPlan = $subscription === null || $subscription->covers($app);

        $reason = $this->reason($enabled, $inPlan);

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
     * Refuse a request whose app the workspace cannot open, naming the side that
     * refused it so the caller knows whether to ask an admin or buy the plan.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException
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
            $state['locked_reason'] === self::LOCKED_PLAN
                ? $name.' is not part of this workspace\'s plan. Upgrade to open it.'
                : $name.' is switched off for this workspace. A workspace admin or the owner can turn it back on in Business Suite > Apps.',
        );
    }

    private function reason(bool $enabled, bool $inPlan): ?string
    {
        if (! $enabled) {
            return self::LOCKED_DISABLED;
        }

        return $inPlan ? null : self::LOCKED_PLAN;
    }
}
