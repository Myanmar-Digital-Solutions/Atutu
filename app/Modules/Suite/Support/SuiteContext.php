<?php

namespace App\Modules\Suite\Support;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteSetting;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The workspace the current request is acting inside.
 *
 * EnsureSuiteWorkspace fills it once per request; suite services read it instead of
 * re-resolving the tenant, which is what stops a `workspace_id` from a request body
 * ever reaching a query.
 */
final class SuiteContext
{
    private ?SuiteWorkspace $workspace = null;

    private ?SuiteMember $member = null;

    /** @var array<string, array<string, mixed>> */
    private array $settings = [];

    public function set(SuiteWorkspace $workspace, SuiteMember $member): void
    {
        $this->workspace = $workspace;
        $this->member = $member;
        $this->settings = [];
    }

    public function has(): bool
    {
        return $this->workspace !== null && $this->member !== null;
    }

    public function workspace(): SuiteWorkspace
    {
        if ($this->workspace === null) {
            throw ValidationException::withMessages([
                'workspace_id' => ['No business workspace is selected. Create or join one first.'],
            ]);
        }

        return $this->workspace;
    }

    public function member(): SuiteMember
    {
        if ($this->member === null) {
            abort(403, 'You are not a member of this workspace.');
        }

        return $this->member;
    }

    public function id(): int
    {
        return (int) $this->workspace()->id;
    }

    /**
     * Per-app configuration merged over the app's defaults, cached for the request.
     *
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    public function settings(string $app, array $defaults = []): array
    {
        if (! array_key_exists($app, $this->settings)) {
            $row = SuiteSetting::query()
                ->where('workspace_id', $this->id())
                ->where('app', $app)
                ->first();

            $stored = is_array($row?->settings) ? $row->settings : [];

            $this->settings[$app] = array_replace_recursive($defaults, array_filter(
                $stored,
                static fn ($value): bool => $value !== null,
            ));
        }

        return $this->settings[$app];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function putSettings(string $app, array $settings): SuiteSetting
    {
        $row = SuiteSetting::query()->firstOrNew([
            'workspace_id' => $this->id(),
            'app' => $app,
        ]);

        // Top-level replace, not a recursive merge: array_replace_recursive keeps
        // the old nested keys when the new value is an empty array, so clearing
        // the last restated rung of a weight map would silently leave it behind.
        $row->settings = array_replace(
            is_array($row->settings) ? $row->settings : [],
            array_filter($settings, static fn ($value): bool => $value !== null),
        );
        $row->save();

        unset($this->settings[$app]);

        return $row;
    }

    /**
     * @throws HttpException
     */
    public function require(string $app, string $action): SuiteMember
    {
        SuiteAccess::gate($this->member(), $app, $action);

        return $this->member();
    }
}
