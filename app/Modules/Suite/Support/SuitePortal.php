<?php

namespace App\Modules\Suite\Support;

use App\Modules\Suite\Models\SuiteSetting;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The doors a workspace may open to people who hold no seat.
 *
 * Nothing here is public by accident. Each app publishes its own door, and a
 * closed door answers 404 — the same answer a workspace that never existed
 * gives, so guessing slugs teaches a crawler nothing about who is home.
 *
 * The flags live in the same per-app settings row the owner already edits, so
 * opening a portal is a settings change rather than a deploy.
 */
final class SuitePortal
{
    /** Where the middleware parks the resolved workspace for the controller. */
    public const ATTRIBUTE = 'suite.portal.workspace';

    public const FLAG_HELP_CENTER = 'portal_open';

    public const FLAG_DESK = 'public_intake';

    public const FLAG_CRM = 'web_to_lead';

    /**
     * A field no human being fills in.
     *
     * It is deliberately a name a real form might want — a bot fills every field
     * it is handed, a person leaves the hidden one alone. No public form here
     * reads it as data, so a portal that ever wants the caller's website must
     * call it something else.
     */
    public const HONEYPOT = 'company_website';

    /** @var array<string, string> */
    private const FLAGS = [
        SuiteApps::HELP_CENTER => self::FLAG_HELP_CENTER,
        SuiteApps::DESK => self::FLAG_DESK,
        SuiteApps::CRM => self::FLAG_CRM,
    ];

    /**
     * The workspace a public address names, when it is open for business.
     */
    public static function find(string $slug): ?SuiteWorkspace
    {
        return SuiteWorkspace::query()
            ->active()
            ->where('slug', mb_strtolower(trim($slug)))
            ->first();
    }

    /**
     * Whether this app lets a stranger in.
     */
    public static function isOpen(SuiteWorkspace $workspace, string $app): bool
    {
        $flag = self::FLAGS[$app] ?? null;

        return $flag !== null && filter_var(
            self::setting($workspace, $app, $flag, false),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    /**
     * One stored setting for one app of one workspace.
     */
    public static function setting(SuiteWorkspace $workspace, string $app, string $key, mixed $default = null): mixed
    {
        $row = SuiteSetting::query()
            ->where('workspace_id', $workspace->id)
            ->where('app', $app)
            ->first();

        $settings = is_array($row?->settings) ? $row->settings : [];

        return $settings[$key] ?? $default;
    }

    /**
     * Throw away a submission a person did not make.
     *
     * The field is real but hidden, so a bot that fills everything it is given
     * reveals itself. The answer names the field rather than the trick.
     */
    public static function rejectBots(Request $request): void
    {
        if (filled($request->input(self::HONEYPOT))) {
            throw ValidationException::withMessages([
                self::HONEYPOT => ['This form does not accept automated submissions.'],
            ]);
        }
    }

    /**
     * The workspace the portal middleware resolved for this request.
     */
    public static function workspace(Request $request): SuiteWorkspace
    {
        /** @var SuiteWorkspace $workspace */
        $workspace = $request->attributes->get(self::ATTRIBUTE);

        return $workspace;
    }

    /**
     * What a caller may learn before choosing which form to open.
     *
     * @return array<string, mixed>
     */
    public static function brief(SuiteWorkspace $workspace): array
    {
        return [
            'workspace' => [
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'logo_url' => $workspace->logo_url,
                'industry' => $workspace->industry,
                'timezone' => $workspace->timezone,
            ],
            'open' => [
                'help_center' => self::isOpen($workspace, SuiteApps::HELP_CENTER),
                'desk' => self::isOpen($workspace, SuiteApps::DESK),
                'crm' => self::isOpen($workspace, SuiteApps::CRM),
            ],
        ];
    }
}
