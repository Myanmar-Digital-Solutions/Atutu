<?php

namespace App\Modules\DocScan\Platform;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Do I have a scan of that?" — another mini app searching the member's own paper.
 *
 * Bills, Jobs and the counter all want to attach a document without making the member browse
 * for it again, and none of them should learn that scanner rows exist at all. So the result
 * carries ids and titles, never a picture, and the passcode rule is stated per row rather
 * than applied silently: a locked scan is listed so the member can go unlock it themselves.
 */
final class FindScans implements CapabilityHandler
{
    public function capability(): string
    {
        return 'doc-scanner.find';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:120'],
            'doc_type' => ['nullable', 'string', 'in:'.implode(',', DocScanDocument::TYPES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $actor = $request->actor;

        if (! $actor instanceof User) {
            return CapabilityResult::denied('A signed-in member is needed to search a scanner library.');
        }

        $term = trim((string) $request->required('q'));
        $limit = max(1, min(20, (int) ($request->int('limit') ?? 5)));

        $rows = DocScanDocument::query()
            ->where('user_id', $actor->id)
            ->when($request->string('doc_type'), fn (Builder $query, string $type): Builder => $query->where('doc_type', $type))
            ->where(function (Builder $query) use ($term): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

                $query->where('title', 'like', $like)
                    ->orWhere('number', 'like', $like)
                    ->orWhereHas('pages', fn (Builder $pages): Builder => $pages->where('ocr_text', 'like', $like));
            })
            ->latest('updated_at')
            ->limit($limit)
            ->get();

        return CapabilityResult::ok([
            'term' => $term,
            'count' => $rows->count(),
            'documents' => $rows->map(fn (DocScanDocument $document): array => [
                'id' => (int) $document->id,
                'number' => (string) $document->number,
                'title' => (string) $document->title,
                'doc_type' => (string) $document->doc_type,
                'page_count' => (int) $document->page_count,
                'has_text' => (int) $document->ocr_chars > 0,
                'locked' => $document->hasPasscode(),
                'is_credential' => $document->isCredential(),
                'updated_at' => $document->updated_at?->toIso8601String(),
            ])->values()->all(),
        ], $rows->isEmpty() ? 'No scan matches that search.' : 'Scans found.');
    }
}
