<?php

namespace App\Modules\Accounting\Console\Commands;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Services\DocumentCommunicationService;
use App\Modules\Accounting\Services\TemplateService;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Console\Command;

/**
 * The chasing half of a template.
 *
 * Zoho Books nudges a customer for you; here the nudge is a document event like
 * any other, so it lands in the same history a merchant reads and a failed mail
 * is as visible as a sent one. What counts as due is decided by the document
 * against its template (`Document::reminderDue`), so one rule covers "remind me
 * three days early, then weekly, then stop" without this command knowing any
 * dates itself.
 */
class SendDocumentReminders extends Command
{
    protected $signature = 'books:send-reminders {--workspace= : Only this workspace} {--dry-run : Report what would go out without sending it}';

    protected $description = 'Send the payment reminders that each workspace\'s document templates ask for';

    public function handle(TemplateService $templates, DocumentCommunicationService $communication): int
    {
        if (! (bool) config('atutu.suite.documents.reminders_enabled', false)) {
            $this->info('Reminders are switched off (set ATUTU_SUITE_DOCUMENT_REMINDERS=true to enable them).');

            return self::SUCCESS;
        }

        $only = $this->option('workspace');
        $dryRun = (bool) $this->option('dry-run');
        $now = now();

        $workspaces = SuiteWorkspace::query()
            ->active()
            ->when($only, fn ($query) => $query->whereKey((int) $only))
            ->orderBy('id')
            ->get();

        $sent = 0;
        $failed = 0;

        foreach ($workspaces as $workspace) {
            $documents = Document::query()
                ->where('workspace_id', $workspace->id)
                ->open()
                ->where('balance', '>', 0)
                ->whereNotNull('due_date')
                ->orderBy('due_date')
                ->orderBy('id')
                ->get();

            foreach ($documents as $document) {
                $template = $templates->chooseFor($document);

                if (! $document->reminderDue($template, $now)) {
                    continue;
                }

                if ($dryRun) {
                    $this->line(sprintf('Would remind %s (%s) to %s', $document->number, $document->party?->name ?? 'no contact', $document->party?->email ?? 'no address'));
                    $sent++;

                    continue;
                }

                // No human is behind a scheduled nudge, so the event records the
                // schedule as its author rather than borrowing the merchant's name.
                $event = $communication->remind($document);

                $event->isFailure() ? $failed++ : $sent++;
            }
        }

        $this->info($dryRun
            ? $sent.' reminders due.'
            : $sent.' reminders sent'.($failed > 0 ? ', '.$failed.' failed.' : '.'));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
