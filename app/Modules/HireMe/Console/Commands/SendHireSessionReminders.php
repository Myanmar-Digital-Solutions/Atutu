<?php

namespace App\Modules\HireMe\Console\Commands;

use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\Notifications\Services\NotificationService;
use Illuminate\Console\Command;

class SendHireSessionReminders extends Command
{
    protected $signature = 'hire:session-reminders';

    protected $description = 'Remind both parties about upcoming HireMe! sessions';

    public function handle(NotificationService $notifications): int
    {
        $now = now();
        $withinDay = $now->copy()->addDay();
        $withinHour = $now->copy()->addHour();
        $sent = 0;

        HireJobSession::query()
            ->where('status', HireJobSession::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_start_at')
            ->where('scheduled_start_at', '>', $now)
            ->where('scheduled_start_at', '<=', $withinDay)
            ->with('request')
            ->orderBy('id')
            ->chunkById(100, function ($sessions) use ($notifications, $now, $withinHour, &$sent): void {
                foreach ($sessions as $session) {
                    $serviceRequest = $session->request;

                    if ($serviceRequest === null || $serviceRequest->isTerminal()) {
                        continue;
                    }

                    $metadata = $session->metadata ?? [];
                    $startsAt = $session->scheduled_start_at;

                    if ($startsAt->lessThanOrEqualTo($now)) {
                        continue;
                    }

                    if ($startsAt->lessThanOrEqualTo($withinHour) && empty($metadata['reminder_1h_at'])) {
                        $window = '1h';
                        $metadata['reminder_1h_at'] = $now->toIso8601String();
                        $metadata['reminder_24h_at'] ??= $now->toIso8601String();
                    } elseif (empty($metadata['reminder_24h_at'])) {
                        $window = '24h';
                        $metadata['reminder_24h_at'] = $now->toIso8601String();
                    } else {
                        continue;
                    }

                    $session->forceFill(['metadata' => $metadata])->save();

                    $body = 'Session '.$session->sequence.' for '.$serviceRequest->title
                        .' starts at '.$startsAt->format('d M Y H:i').'.';

                    foreach ([
                        (int) $serviceRequest->customer_id,
                        (int) $serviceRequest->professional_id,
                    ] as $userId) {
                        $notifications->notify(
                            $userId,
                            'hire.session_reminder',
                            'HireMe! session reminder',
                            $body,
                            [
                                'service_request_id' => $serviceRequest->id,
                                'session_id' => $session->id,
                                'scheduled_start_at' => $startsAt->toIso8601String(),
                                'window' => $window,
                            ],
                        );
                    }

                    $sent++;
                }
            });

        $this->info("Sent {$sent} HireMe! session reminder(s).");

        return self::SUCCESS;
    }
}
