<?php

namespace App\Modules\Integrations\Console\Commands;

use App\Modules\Integrations\Ai\Services\AiLayoutService;
use App\Modules\Integrations\Models\AiLayoutRequest;
use Illuminate\Console\Command;

class GenerateAiLayouts extends Command
{
    protected $signature = 'ai:layouts:generate
        {--target= : Only this layout target (business_page, app_theme, cinema_seats)}
        {--limit= : Maximum AI calls this run (defaults to the configured budget)}
        {--queue : Also queue subjects that have no layout yet}
        {--enqueue= : Queue one subject for this target before generating}
        {--subject=0 : Subject id for --enqueue; 0 for platform-wide targets}
        {--apply : Write accepted layouts onto their records instead of only storing the suggestion}
        {--refresh : Reopen rows that already have a layout}
        {--force : Run even when the automation is switched off}';

    protected $description = 'Ask the AI provider for page, theme and seating layouts and store the results';

    public function handle(AiLayoutService $layouts): int
    {
        $enabled = (bool) config('atutu.ai_layout.enabled', false);

        if (! $enabled && ! $this->option('force')) {
            $this->info('AI layout automation is switched off. Enable it in Settings > Integrations > AI assistant.');

            return self::SUCCESS;
        }

        $target = trim((string) $this->option('target'));
        $apply = (bool) $this->option('apply') || (bool) config('atutu.ai_layout.apply', false);
        $refresh = (bool) $this->option('refresh');

        if (($enqueued = trim((string) $this->option('enqueue'))) !== '') {
            $request = $layouts->enqueue(
                $enqueued,
                (int) $this->option('subject'),
                AiLayoutRequest::SOURCE_MANUAL,
                $refresh,
            );

            if ($request === null) {
                $this->error("Unknown target or missing subject: {$enqueued} #".$this->option('subject'));

                return self::FAILURE;
            }

            $target = $target === '' ? $enqueued : $target;
        }

        if ($this->option('queue') || (bool) config('atutu.ai_layout.auto_queue', false)) {
            $queued = $layouts->queueCandidates((int) config('atutu.ai_layout.queue_per_target', 10));

            foreach ($queued as $key => $count) {
                $this->line("Queued <info>{$count}</info> {$key} subjects.");
            }
        }

        $limit = $this->option('limit') === null
            ? (int) config('atutu.ai_layout.max_per_run', 6)
            : (int) $this->option('limit');

        $pending = $layouts->pending($target, $limit);

        if ($pending === []) {
            $this->info('Nothing to generate.');

            return self::SUCCESS;
        }

        $generated = $fallback = $applied = 0;

        foreach ($pending as $request) {
            if ($limit > 0 && ($generated + $fallback) >= $limit) {
                break;
            }

            $result = $layouts->process($request, $apply);

            if ($result['status'] === 'generated') {
                $generated++;
            } else {
                $fallback++;
            }

            $applied += (int) $result['applied'];

            $this->line(sprintf(
                '%s #%d → %s%s',
                $request->target,
                $request->subject_id,
                $result['status'],
                $result['error'] === null ? '' : ' ('.$result['error'].')',
            ));
        }

        $this->info("AI layouts: {$generated} generated, {$fallback} fell back, {$applied} applied.");

        return self::SUCCESS;
    }
}
