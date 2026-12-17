<?php

namespace App\Modules\Integrations\Ai\Services;

use App\Modules\Integrations\Ai\AiProviders;
use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Layouts\LayoutTargets;
use App\Modules\Integrations\Models\AiLayoutRequest;
use Throwable;

class AiLayoutService
{
    public function __construct(
        private readonly AiClient $ai,
        private readonly LayoutTargets $targets,
    ) {}

    /**
     * Queue one subject. Finished rows are reopened only when $force is set, so a
     * scheduled pass never re-spends calls on subjects that already have a layout.
     */
    public function enqueue(
        string $targetKey,
        int $subjectId = 0,
        string $source = AiLayoutRequest::SOURCE_MANUAL,
        bool $force = false,
    ): ?AiLayoutRequest {
        $target = $this->targets->get($targetKey);

        if ($target === null) {
            return null;
        }

        if ($target->subjectModel() !== null && $target->findSubject($subjectId) === null) {
            return null;
        }

        $request = AiLayoutRequest::query()->firstOrNew([
            'target' => $targetKey,
            'subject_id' => $subjectId,
        ]);

        if ($request->exists && ! $force) {
            return $request;
        }

        $request->forceFill([
            'status' => AiLayoutRequest::STATUS_PENDING,
            'source' => $source,
            'error' => null,
            'applied_at' => null,
        ])->save();

        return $request;
    }

    /**
     * Queue subjects that have no layout yet, oldest rows first.
     *
     * @return array<string, int> target key => rows created
     */
    public function queueCandidates(int $perTarget): array
    {
        $queued = [];

        foreach ($this->targets->all() as $key => $target) {
            $candidates = $target->candidates($perTarget);

            if ($candidates === []) {
                continue;
            }

            $known = AiLayoutRequest::query()
                ->where('target', $key)
                ->whereIn('subject_id', $candidates)
                ->pluck('subject_id')
                ->all();

            $created = 0;

            foreach (array_diff($candidates, $known) as $subjectId) {
                if ($this->enqueue($key, (int) $subjectId, AiLayoutRequest::SOURCE_AUTO) !== null) {
                    $created++;
                }
            }

            if ($created > 0) {
                $queued[$key] = $created;
            }
        }

        return $queued;
    }

    /**
     * @return array{status: string, applied: bool, error: string|null}
     */
    public function process(AiLayoutRequest $request, bool $apply): array
    {
        $target = $this->targets->get($request->target);

        if ($target === null) {
            $this->finish($request, AiLayoutRequest::STATUS_FALLBACK, null, false, 'Unknown layout target.');

            return ['status' => AiLayoutRequest::STATUS_FALLBACK, 'applied' => false, 'error' => 'Unknown layout target.'];
        }

        $subject = $target->subjectModel() === null ? null : $target->findSubject((int) $request->subject_id);
        $error = null;
        $layout = null;

        if ($target->subjectModel() !== null && $subject === null) {
            $error = 'Subject is no longer available.';
        } else {
            $facts = $target->facts($subject);

            try {
                $layout = $target->normalize($this->ai->generateJson($target->prompt($facts)), $facts);

                if ($layout === null) {
                    $error = 'Model output did not match the layout rules.';
                }
            } catch (Throwable $exception) {
                $error = mb_substr($exception->getMessage(), 0, 255);
            }

            if ($layout === null) {
                $layout = $target->fallback($facts);
            }
        }

        $applied = false;

        if ($apply && $error !== 'Subject is no longer available.' && $target->canApply()) {
            try {
                $applied = $target->apply($subject, $layout ?? $target->fallback($target->facts($subject)));
            } catch (Throwable $exception) {
                $error = mb_substr($exception->getMessage(), 0, 255);
            }
        }

        $status = $error === null ? AiLayoutRequest::STATUS_GENERATED : AiLayoutRequest::STATUS_FALLBACK;
        $this->finish($request, $status, $layout, $applied, $error);

        return ['status' => $status, 'applied' => $applied, 'error' => $error];
    }

    /**
     * @return array<int, AiLayoutRequest>
     */
    public function pending(string $targetKey = '', int $limit = 10): array
    {
        return AiLayoutRequest::query()
            ->when($targetKey !== '', static fn ($query) => $query->where('target', $targetKey))
            ->where('status', AiLayoutRequest::STATUS_PENDING)
            ->orderByRaw('(case when source = ? then 0 else 1 end)', [AiLayoutRequest::SOURCE_MANUAL])
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $layout
     */
    private function finish(AiLayoutRequest $request, string $status, ?array $layout, bool $applied, ?string $error): void
    {
        $request->forceFill([
            'status' => $status,
            'layout' => $layout,
            'error' => $error,
            'driver' => $this->ai->driverName(),
            'model' => AiProviders::activeModel(),
            'attempts' => $request->attempts + 1,
            'applied_at' => $applied ? now() : null,
            'generated_at' => now(),
        ])->save();
    }
}
