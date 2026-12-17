<?php

namespace App\Modules\Wellness\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Wellness\Models\WellnessAppointment;

/**
 * Gyms, yoga, spa and massage appointments.
 */
final class WellnessManifest extends AbstractMiniAppModule
{
    protected string $slug = 'wellness';

    protected string $name = 'Wellness';

    protected string $description = 'Book gym sessions, yoga classes, spa and massage.';

    protected string $icon = 'spa';

    protected string $color = '#16A34A';

    protected int $position = 29;

    protected string $module = 'Wellness';

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'wellness', label: 'Wellness'),
            'appointment' => MiniAppLink::make('appointment', 'wellness', [
                'id',
                'appointment_id',
                'business_id',
                'appointment_date',
            ], label: 'Appointment'),
        ];
    }

    public function entities(): array
    {
        return ['wellness.appointment'];
    }

    public function relatedApps(): array
    {
        return ['businesses', 'mindfulness', 'hireme'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $appointment = WellnessAppointment::query()
            ->where('user_id', $user->id)
            ->where('status', WellnessAppointment::STATUS_CONFIRMED)
            ->whereDate('appointment_date', '>=', today())
            ->orderBy('appointment_date')
            ->orderBy('start_time')
            ->first();

        if ($appointment?->appointment_date === null) {
            return null;
        }

        $day = $this->dayLabel($appointment->appointment_date);
        $label = $day === 'today' && $appointment->start_time
            ? 'Appt '.substr((string) $appointment->start_time, 0, 5)
            : 'Appt '.$day;

        return $this->entry($label, StatusTone::INFO);
    }
}
