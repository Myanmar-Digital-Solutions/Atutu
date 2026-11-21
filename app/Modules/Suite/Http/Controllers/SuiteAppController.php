<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Applications\Services\ApplicationRegistry;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The workspace's own switchboard: which apps it runs, and which of them this
 * person keeps where they can reach them.
 *
 * The switch is deliberately not an entitlement. Turning CRM on in a workspace
 * whose plan does not sell it leaves the app closed and says so, because two
 * different parties decide those two things and neither one gets to overrule the
 * other from here.
 */
class SuiteAppController extends Controller
{
    public function __construct(
        private readonly ApplicationRegistry $registry,
        private readonly SuiteAvailability $availability,
    ) {}

    /**
     * Switch one app on or off for the whole workspace.
     */
    public function update(Request $request, SuiteContext $context, string $app): JsonResponse
    {
        $this->assertKnown($app);

        $actor = $context->member();

        abort_unless(
            $actor->atLeast(SuiteMember::ROLE_ADMIN),
            403,
            'Only a workspace admin or the owner can switch a suite app on or off.',
        );

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ], [
            'enabled.required' => 'Say whether the app should be switched on or off.',
            'enabled.boolean' => 'Say whether the app should be switched on or off.',
        ]);

        $row = (bool) $validated['enabled']
            ? $this->registry->enable($context->workspace(), $app, $actor)
            : $this->registry->disable($context->workspace(), $app, $actor);

        $state = $this->availability->state($context->workspace(), $app);

        return response()->json([
            'app' => $app,
            'enabled' => $row->isAvailable(),
            'open' => $state['open'],
            'locked_reason' => $state['locked_reason'],
        ]);
    }

    public function favorite(SuiteContext $context, string $app): JsonResponse
    {
        $this->assertKnown($app);

        $this->registry->favorite($context->workspace(), (int) $context->member()->user_id, $app);

        return response()->json(['app' => $app, 'favorite' => true], 201);
    }

    public function unfavorite(SuiteContext $context, string $app): JsonResponse
    {
        $this->assertKnown($app);

        $this->registry->unfavorite($context->workspace(), (int) $context->member()->user_id, $app);

        return response()->json(['app' => $app, 'favorite' => false]);
    }

    private function assertKnown(string $app): void
    {
        if (! SuiteApps::has($app)) {
            abort(404, 'Unknown suite application ['.$app.'].');
        }
    }
}
