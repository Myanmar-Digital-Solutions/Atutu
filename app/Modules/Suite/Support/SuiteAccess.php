<?php

namespace App\Modules\Suite\Support;

use App\Modules\Suite\Models\SuiteMember;

/**
 * The single authorization rule the suite controllers use: a member of the
 * workspace holding at least the app role the action asks for.
 *
 * Read is open to every member because a workspace is shared by design; writing
 * and managing are the two floors that actually differ per app.
 */
final class SuiteAccess
{
    public const ACTION_READ = 'read';

    public const ACTION_WRITE = 'write';

    public const ACTION_MANAGE = 'manage';

    public static function requiredRole(string $app, string $action): string
    {
        return match ($action) {
            self::ACTION_MANAGE => SuiteApps::manageRole($app),
            self::ACTION_WRITE => SuiteApps::writeRole($app),
            default => SuiteMember::ROLE_VIEWER,
        };
    }

    public static function allows(SuiteMember $member, string $app, string $action): bool
    {
        return $member->canInApp($app, self::requiredRole($app, $action));
    }

    /**
     * Aborts with 403 and a message that names the app and the missing role.
     */
    public static function gate(SuiteMember $member, string $app, string $action): void
    {
        if (self::allows($member, $app, $action)) {
            return;
        }

        abort(403, sprintf(
            'Your %s role in this workspace is not high enough to %s. You need %s.',
            SuiteApps::name($app),
            $action,
            self::requiredRole($app, $action),
        ));
    }
}
