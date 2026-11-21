<?php

namespace App\Modules\Trade\Console\Commands;

use App\Modules\Trade\Models\TradeAuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;

/**
 * Recomputes the hash chain written by TradeAuditService, one chain per
 * subject. Any mutation of an audit row breaks its own hash or the link to
 * the following event.
 */
class VerifyTradeAudit extends Command
{
    protected $signature = 'trade:verify-audit
        {--subject-type= : Only verify events for this morph type}
        {--json : Output findings as JSON}';

    protected $description = 'Verify trade audit events against their hash chain.';

    public function handle(): int
    {
        $findings = [];
        $checked = 0;

        $subjects = TradeAuditEvent::query()
            ->when($this->option('subject-type'), fn ($query, $type) => $query->where('subject_type', $type))
            ->selectRaw('subject_type, subject_id')
            ->distinct()
            ->orderBy('subject_type')
            ->orderBy('subject_id')
            ->get();

        foreach ($subjects as $subject) {
            $previous = null;

            TradeAuditEvent::query()
                ->where('subject_type', $subject->subject_type)
                ->where('subject_id', $subject->subject_id)
                ->orderBy('id')
                ->chunk(500, function ($events) use (&$previous, &$findings, &$checked): void {
                    foreach ($events as $event) {
                        $checked++;

                        if ((string) $event->previous_hash !== (string) $previous) {
                            $findings[] = [
                                'check' => 'previous_hash_mismatch',
                                'event_id' => (int) $event->id,
                                'subject_type' => $event->subject_type,
                                'subject_id' => (int) $event->subject_id,
                                'expected' => $previous,
                                'actual' => $event->previous_hash,
                            ];
                        }

                        $expected = hash('sha256', ((string) $previous).'|'.$this->payload($event));

                        if ($expected !== $event->hash) {
                            $findings[] = [
                                'check' => 'hash_mismatch',
                                'event_id' => (int) $event->id,
                                'subject_type' => $event->subject_type,
                                'subject_id' => (int) $event->subject_id,
                                'action' => $event->action,
                                'expected' => $expected,
                                'actual' => $event->hash,
                            ];
                        }

                        $previous = $event->hash;
                    }
                });
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $findings === [],
                'checked' => $checked,
                'findings' => $findings,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($findings === []) {
            $this->info('Verified '.$checked.' trade audit event(s) with no mismatches.');
        } else {
            foreach ($findings as $finding) {
                $this->error(json_encode($finding, JSON_UNESCAPED_SLASHES));
            }
        }

        return $findings === [] ? self::SUCCESS : self::FAILURE;
    }

    private function payload(TradeAuditEvent $event): string
    {
        return (string) json_encode([
            'subject_type' => $event->subject_type,
            'subject_id' => (int) $event->subject_id,
            'action' => $event->action,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'actor_id' => $event->actor_user_id === null ? null : (int) $event->actor_user_id,
            'organization_id' => $event->organization_id === null ? null : (int) $event->organization_id,
            'reason' => $event->reason,
            'metadata' => Arr::sortRecursive($event->metadata ?? []),
            'created_at' => $event->created_at?->toIso8601String(),
        ], JSON_THROW_ON_ERROR);
    }
}
