<?php

namespace App\Modules\Attendance\Support\Manifests;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Staff check-in and check-out for the work day.
 *
 * Nested by design: the mobile launcher surfaces it in the Essential Apps rail
 * (`_essentialApps`), which opens `AttendancePage`, and the suite's team board is the
 * staff-side entry. There is no launcher tile so the web client never draws a
 * placeholder for a screen it does not carry.
 */
final class AttendanceManifest extends AbstractMiniAppModule
{
    protected string $slug = 'attendance';

    protected string $name = 'Attendance';

    protected string $description = 'Staff check-in and check-out for the work day.';

    protected string $icon = 'work';

    protected string $color = '#1E40AF';

    protected int $position = 65;

    protected string $module = 'Attendance';

    protected bool $tile = false;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'attendance', label: 'Attendance'),
            'history' => MiniAppLink::make('history', 'attendance-history', label: 'Attendance history'),
            'team' => MiniAppLink::make('team', 'attendance-team', label: 'Team attendance'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['attendance.record'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['suite', 'calendar', 'income'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $record = AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', today())
            ->latest('id')
            ->first();

        if ($record === null || $record->check_in_at === null) {
            return null;
        }

        if ($record->check_out_at === null) {
            return $this->entry('On the clock', StatusTone::POSITIVE);
        }

        return $this->entry('Checked out today', StatusTone::NEUTRAL);
    }
}
