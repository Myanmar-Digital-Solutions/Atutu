<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Authorization\Support\PermissionCatalog;
use App\Modules\Authorization\Support\PermissionResolver;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuitePages;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Decides whether the Guide may hand over a door, and what to say when it may not.
 *
 * The rule it applies is the rule the shell applies to the same click —
 * `SuiteAvailability` for the subscription, `SuiteAccess` for the seat's role in
 * the app, `PermissionResolver` for a granular key — and the sentence shown in
 * place of a locked door is `SuiteAvailability::gate()`'s own reason string, not
 * a paraphrase. So the answer to "how do I do X" can never advertise a button the
 * platform would refuse to render, and a locked answer still names the plan or
 * permission standing in the way.
 */
class GuideLink
{
    public const STATE_LINK = 'link';

    public const STATE_PLAN = 'plan_needed';

    public const STATE_UNSUBSCRIBED = 'subscription_needed';

    public const STATE_CLOSED = 'app_closed';

    public const STATE_PERMISSION = 'permission_needed';

    public const STATE_ROLE = 'role_needed';

    public const STATE_MISSING = 'no_screen';

    public function __construct(
        private readonly SuiteAvailability $availability,
        private readonly PermissionResolver $permissions,
    ) {}

    /**
     * @param  array<string, mixed>  $destination
     * @return array{label: string, url: string|null, state: string, notice: string|null, way_out: array{label: string, url: string}|null, screen_ready: bool}
     */
    public function resolve(SuiteContext $context, array $destination): array
    {
        $label = (string) ($destination['label'] ?? $this->label($destination));

        if (isset($destination['route'])) {
            return $this->resolveRoute($context, $destination, $label);
        }

        $app = (string) ($destination['app'] ?? '');
        $page = (string) ($destination['page'] ?? '');

        if (! SuiteApps::has($app) || ! SuitePages::has($app, $page)) {
            // A destination the platform has no page for is a catalogue bug, not a
            // locked door: say nothing rather than link a made-up address.
            return $this->refuse($label, self::STATE_MISSING, null, null);
        }

        $gate = $this->availability->state($context->workspace(), $app);

        if (! $gate['open']) {
            $closed = $gate['locked_reason'] === SuiteAvailability::LOCKED_DISABLED;

            return $this->refuse(
                $label,
                match ($gate['locked_reason']) {
                    SuiteAvailability::LOCKED_PLAN => self::STATE_PLAN,
                    SuiteAvailability::LOCKED_UNSUBSCRIBED => self::STATE_UNSUBSCRIBED,
                    default => self::STATE_CLOSED,
                },
                $this->lockSentence($context, $app),
                // A closed switch is the tenant's own, so its way out is the page
                // that holds the switch; anything the plan does not sell is a
                // commercial question and belongs on Plans & billing.
                $closed ? $this->grant($context, 'Open workspace apps', 'suite.organization') : $this->plans(),
            );
        }

        $member = $context->member();

        if ($member !== null && ! SuiteAccess::allows($member, $app, SuiteAccess::ACTION_READ)) {
            return $this->refuse(
                $label,
                self::STATE_ROLE,
                $this->roleSentence($member, $app),
                $this->grant($context, 'Open Members & roles', 'suite.members'),
            );
        }

        $key = isset($destination['permission']) ? (string) $destination['permission'] : null;

        if ($key !== null && $member !== null && ! $this->permissions->permits($member, $app, $key)) {
            return $this->refuse(
                $label,
                self::STATE_PERMISSION,
                sprintf(
                    'This needs the “%s” permission in %s, which your seat does not hold. An owner or admin grants it from Members & roles.',
                    PermissionCatalog::label($app, $key) ?: $key,
                    SuiteApps::name($app),
                ),
                $this->grant($context, 'Open Members & roles', 'suite.members'),
            );
        }

        return [
            'label' => $label,
            'url' => (string) route('suite.app.page', ['app' => $app, 'page' => $page]),
            'state' => self::STATE_LINK,
            'notice' => null,
            'way_out' => null,
            // The workspace-level screens have a real Blade desk; an app page is
            // still on the mobile-only promise until its SuiteScreen exists.
            'screen_ready' => SuitePages::screen($app) !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $destination
     * @return array<string, mixed>
     */
    private function resolveRoute(SuiteContext $context, array $destination, string $label): array
    {
        $route = (string) $destination['route'];

        if (! Route::has($route)) {
            return $this->refuse($label, self::STATE_MISSING, null, null);
        }

        $role = isset($destination['role']) ? (string) $destination['role'] : null;
        $member = $context->member();

        if ($role !== null && $member !== null && ! $member->atLeast($role)) {
            $ranked = $role === SuiteMember::ROLE_OWNER ? 'the owner' : 'an '.$role;

            return $this->refuse(
                $label,
                self::STATE_ROLE,
                sprintf('This is changed by %s, and your seat is “%s”.', $ranked, $member->role),
                null,
            );
        }

        return [
            'label' => $label,
            'url' => (string) route($route, $destination['params'] ?? []),
            'state' => self::STATE_LINK,
            'notice' => null,
            'way_out' => null,
            'screen_ready' => true,
        ];
    }

    /**
     * The sentence the platform itself puts on a closed app page.
     *
     * Asked for rather than rewritten here: `SuiteAvailability::gate()` aborts with
     * the words the browser shows, so a locked Guide answer and the 403 it stands
     * for cannot drift apart.
     */
    private function lockSentence(SuiteContext $context, string $app): string
    {
        try {
            $this->availability->gate($context->workspace(), $app);
        } catch (HttpException $e) {
            return $e->getMessage();
        }

        return sprintf('%s is not open to this workspace.', SuiteApps::name($app));
    }

    /**
     * The sentence the platform itself puts on a seat whose role is too low.
     *
     * `SuiteAccess::gate()` names the app, the action and the role needed; a
     * paraphrase here would be a second claim about who may read what.
     */
    private function roleSentence(SuiteMember $member, string $app): string
    {
        try {
            SuiteAccess::gate($member, $app, SuiteAccess::ACTION_READ);
        } catch (HttpException $e) {
            return $e->getMessage();
        }

        return sprintf('Your seat in %s cannot open it.', SuiteApps::name($app));
    }

    /**
     * @return array<string, mixed>
     */
    private function refuse(string $label, string $state, ?string $notice, ?array $wayOut): array
    {
        return [
            'label' => $label,
            'url' => null,
            'state' => $state,
            'notice' => $notice,
            'way_out' => $wayOut,
            'screen_ready' => false,
        ];
    }

    /**
     * @return array{label: string, url: string}|null
     */
    private function grant(SuiteContext $context, string $label, string $route): ?array
    {
        $member = $context->member();

        if (! Route::has($route) || $member === null || $member->status !== SuiteMember::STATUS_ACTIVE || ! $member->atLeast(SuiteMember::ROLE_ADMIN)) {
            return null;
        }

        return ['label' => $label, 'url' => (string) route($route)];
    }

    /**
     * @return array{label: string, url: string}|null
     */
    private function plans(): ?array
    {
        return Route::has('suite.plans') ? ['label' => 'See which plans sell it', 'url' => (string) route('suite.plans')] : null;
    }

    /**
     * @param  array<string, mixed>  $destination
     */
    private function label(array $destination): string
    {
        if (isset($destination['route'])) {
            return 'Open '.str_replace(['suite.', '-'], ['', ' '], (string) $destination['route']);
        }

        $app = (string) ($destination['app'] ?? '');

        return sprintf('Open %s › %s', SuiteApps::name($app), SuitePages::name($app, (string) ($destination['page'] ?? '')));
    }
}
