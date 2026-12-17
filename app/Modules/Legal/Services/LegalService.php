<?php

namespace App\Modules\Legal\Services;

use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Legal\Models\LegalCategory;
use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Legal\Models\LegalUpdate;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The case file a lawyer keeps for a client.
 *
 * Money moves twice: the client's retainer is escrowed when the matter opens and is
 * released to the lawyer when the matter ends — or handed back when the client walks
 * away. Everything in between is the running diary the profession actually lives in.
 */
class LegalService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.legal.enabled', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return [
            'enabled' => $this->enabled(),
            'currency' => $this->currency(),
            'categories' => LegalCategory::query()->active()->orderBy('sort_order')->get()
                ->map(fn (LegalCategory $category): array => [
                    'slug' => $category->slug,
                    'name' => $category->name,
                    'requires_court' => (bool) $category->requires_court,
                ])
                ->values()
                ->all(),
            'statuses' => LegalMatter::STATUSES,
            'final_statuses' => LegalMatter::FINAL_STATUSES,
            'update_kinds' => LegalUpdate::KINDS,
            'appearances' => LegalUpdate::APPEARANCES,
            'fee' => [
                'min' => $this->feeMin(),
                'max' => $this->feeMax(),
            ],
            'limits' => [
                'max_open_matters' => $this->maxOpenMatters(),
            ],
            'flow' => [
                'open' => 'The client opens a matter with a lawyer and the retainer is held by Atutu. A matter offered pro bono holds nothing.',
                'work' => 'The lawyer logs notes, filings and hearings against the matter as it runs.',
                'close' => 'When the matter is settled, judged or closed the retainer is paid to the lawyer. If the client withdraws it goes back.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function openMatter(User $client, array $data): LegalMatter
    {
        $this->assertEnabled();

        $kind = (string) ($data['kind'] ?? '');

        if (! array_key_exists($kind, LegalCategory::slugs())) {
            throw ValidationException::withMessages(['kind' => ['Choose the kind of matter.']]);
        }

        $lawyer = $this->resolveLawyer($client, $data);
        $fee = $this->normalizeFee((int) ($data['fee'] ?? 0));

        $open = LegalMatter::query()
            ->where('client_id', $client->id)
            ->active()
            ->count();

        if ($open >= $this->maxOpenMatters()) {
            throw ValidationException::withMessages([
                'title' => ["You already have {$open} open matters. Close one before opening another."],
            ]);
        }

        return DB::transaction(function () use ($client, $lawyer, $data, $kind, $fee): LegalMatter {
            $matter = LegalMatter::query()->create([
                'number' => $this->number(),
                'lawyer_id' => $lawyer->id,
                'client_id' => $client->id,
                'kind' => $kind,
                'title' => $this->clean($data['title'], 160),
                'summary' => isset($data['summary']) ? $this->clean($data['summary'], 4000) : null,
                'forum' => isset($data['forum']) ? $this->clean($data['forum'], 160) : null,
                'fee' => $fee,
                'currency' => $this->currency(),
                'status' => LegalMatter::STATUS_OPEN,
                'opened_at' => now(),
            ]);

            if ($fee > 0) {
                $this->escrowFee($client, $matter);
            }

            $this->notifications->notify(
                $lawyer,
                'legal.opened',
                'A new matter is yours',
                $client->displayName().' opened '.$matter->title.' ('.$matter->number.').',
                ['matter_id' => $matter->id],
            );

            return $matter->refresh();
        });
    }

    /**
     * Matters the viewer is on either side of. Case files are never public, so
     * there is no browse-anything query here.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, has_more: bool, next_before_id: int|null}
     */
    public function myMatters(User $viewer, array $filters): array
    {
        $limit = max(1, min(50, (int) ($filters['limit'] ?? 20)));

        $query = LegalMatter::query()
            ->with(['lawyer', 'client'])
            ->where(function (Builder $builder) use ($viewer, $filters): void {
                $role = (string) ($filters['role'] ?? 'all');

                if ($role === 'lawyer') {
                    $builder->where('lawyer_id', $viewer->id);
                } elseif ($role === 'client') {
                    $builder->where('client_id', $viewer->id);
                } else {
                    $builder->where(fn (Builder $side) => $side
                        ->where('lawyer_id', $viewer->id)
                        ->orWhere('client_id', $viewer->id));
                }
            });

        $status = $filters['status'] ?? null;

        if ($status === 'active') {
            $query->active();
        } elseif (is_string($status) && in_array($status, LegalMatter::STATUSES, true)) {
            $query->where('status', $status);
        }

        if (isset($filters['kind']) && is_string($filters['kind']) && $filters['kind'] !== '') {
            $query->where('kind', $filters['kind']);
        }

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $term = '%'.trim((string) $filters['q']).'%';

            $query->where(fn (Builder $builder) => $builder
                ->where('title', 'like', $term)
                ->orWhere('number', 'like', $term)
                ->orWhere('forum', 'like', $term));
        }

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $matters = $query->latest('id')->limit($limit + 1)->get();
        $hasMore = $matters->count() > $limit;
        $page = $matters->take($limit);

        return [
            'data' => $page
                ->map(fn (LegalMatter $matter): array => $this->presentMatter($matter, $viewer, withUpdates: false))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'next_before_id' => $hasMore ? (int) $page->last()->id : null,
        ];
    }

    public function showMatter(User $viewer, LegalMatter $matter): LegalMatter
    {
        $this->assertEnabled();
        $this->assertParticipant($viewer, $matter);

        $matter->load(['lawyer', 'client', 'updates.author']);

        return $matter;
    }

    /**
     * The diary entry: a note from either side, a document filed, or a hearing
     * put in the diary. Only the lawyer may file or set a hearing.
     *
     * @param  array<string, mixed>  $data
     */
    public function addUpdate(User $actor, LegalMatter $matter, array $data): LegalUpdate
    {
        $this->assertEnabled();
        $this->assertParticipant($actor, $matter);

        $kind = (string) ($data['kind'] ?? LegalUpdate::KIND_NOTE);

        if (! in_array($kind, LegalUpdate::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['Unknown update type.']]);
        }

        $isLawyer = (int) $actor->id === (int) $matter->lawyer_id;

        if (! $isLawyer && $kind !== LegalUpdate::KIND_NOTE) {
            throw ValidationException::withMessages([
                'kind' => ['Only the lawyer on the matter can record this.'],
            ]);
        }

        if ($matter->isFinal()) {
            throw ValidationException::withMessages([
                'body' => ['This matter is '.$matter->statusLabel().' and can no longer be updated.'],
            ]);
        }

        $update = DB::transaction(function () use ($actor, $matter, $data, $kind): LegalUpdate {
            $update = LegalUpdate::query()->create([
                'legal_matter_id' => $matter->id,
                'author_id' => $actor->id,
                'kind' => $kind,
                'body' => $this->clean($data['body'], 4000),
                'hearing_at' => $kind === LegalUpdate::KIND_HEARING
                    ? Carbon::parse($data['hearing_at'])->toDateTimeString()
                    : null,
                'court' => in_array($kind, [LegalUpdate::KIND_HEARING, LegalUpdate::KIND_FILING], true)
                    ? (isset($data['court']) ? $this->clean($data['court'], 160) : null)
                    : null,
                'appearance' => $kind === LegalUpdate::KIND_HEARING
                    ? (string) ($data['appearance'] ?? LegalUpdate::APPEARANCE_IN_PERSON)
                    : null,
            ]);

            $matter->forceFill([
                'updates_count' => (int) $matter->updates_count + 1,
                'status' => $kind === LegalUpdate::KIND_HEARING
                    ? LegalMatter::STATUS_HEARING
                    : $matter->status,
                'court_case_number' => $kind === LegalUpdate::KIND_FILING && ! empty($data['court_case_number'])
                    ? $this->clean($data['court_case_number'], 80)
                    : $matter->court_case_number,
            ])->save();

            return $update;
        });

        $this->notifyCounterpart($actor, $matter->fresh(), $update);

        return $update->load(['author', 'matter']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function closeMatter(User $lawyer, LegalMatter $matter, array $data): LegalMatter
    {
        $this->assertEnabled();

        if ((int) $lawyer->id !== (int) $matter->lawyer_id) {
            abort(403, 'Only the lawyer on the matter can close it.');
        }

        $status = (string) ($data['status'] ?? LegalMatter::STATUS_CLOSED);

        if (! in_array($status, LegalMatter::FINAL_STATUSES, true) || $status === LegalMatter::STATUS_WITHDRAWN) {
            throw ValidationException::withMessages([
                'status' => ['Choose settled, judged or closed.'],
            ]);
        }

        if ($matter->isFinal()) {
            throw ValidationException::withMessages([
                'status' => ['This matter is already '.$matter->statusLabel().'.'],
            ]);
        }

        $closed = DB::transaction(function () use ($lawyer, $matter, $data, $status): LegalMatter {
            $this->releaseFee($matter);

            $matter->forceFill([
                'status' => $status,
                'outcome' => $this->clean($data['outcome'], 4000),
                'closed_at' => now(),
            ])->save();

            if (! empty($data['outcome'])) {
                $matter->updates()->create([
                    'author_id' => $lawyer->id,
                    'kind' => LegalUpdate::KIND_OUTCOME,
                    'body' => $this->clean($data['outcome'], 4000),
                ]);

                $matter->forceFill(['updates_count' => (int) $matter->updates_count + 1])->save();
            }

            return $matter->refresh();
        });

        $this->notifications->notify(
            $closed->client,
            'legal.closed',
            'Your matter is '.$closed->statusLabel(),
            $closed->title.' ('.$closed->number.') is '.$closed->statusLabel().'.',
            ['matter_id' => $closed->id],
        );

        return $closed;
    }

    public function withdrawMatter(User $client, LegalMatter $matter, ?string $reason = null): LegalMatter
    {
        $this->assertEnabled();

        if ((int) $client->id !== (int) $matter->client_id) {
            abort(403, 'Only the client can withdraw a matter.');
        }

        if ($matter->isFinal()) {
            throw ValidationException::withMessages([
                'status' => ['This matter is already '.$matter->statusLabel().'.'],
            ]);
        }

        $withdrawn = DB::transaction(function () use ($client, $matter, $reason): LegalMatter {
            $this->refundFee($matter);

            $matter->forceFill([
                'status' => LegalMatter::STATUS_WITHDRAWN,
                'outcome' => $reason === null ? null : $this->clean($reason, 4000),
                'closed_at' => now(),
            ])->save();

            $matter->updates()->create([
                'author_id' => $client->id,
                'kind' => LegalUpdate::KIND_OUTCOME,
                'body' => $reason === null
                    ? 'The client withdrew this matter.'
                    : 'The client withdrew this matter. '.$this->clean($reason, 3900),
            ]);

            return $matter->refresh();
        });

        $this->notifications->notify(
            $withdrawn->lawyer,
            'legal.closed',
            'A matter was withdrawn',
            $withdrawn->title.' ('.$withdrawn->number.') was withdrawn by the client.',
            ['matter_id' => $withdrawn->id],
        );

        return $withdrawn;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentMatter(LegalMatter $matter, ?User $viewer, bool $withUpdates = true): array
    {
        $matter->loadMissing(['lawyer', 'client']);

        $isLawyer = $viewer !== null && (int) $viewer->id === (int) $matter->lawyer_id;

        return [
            'id' => $matter->id,
            'number' => $matter->number,
            'kind' => $matter->kind,
            'kind_label' => LegalCategory::slugs()[$matter->kind] ?? Str::headline((string) $matter->kind),
            'requires_court' => $matter->requiresCourt(),
            'title' => $matter->title,
            'summary' => $matter->summary,
            'forum' => $matter->forum,
            'court_case_number' => $matter->court_case_number,
            'status' => $matter->status,
            'status_label' => $matter->statusLabel(),
            'fee' => [
                'amount' => (int) $matter->fee,
                'currency' => $matter->currency,
                'held' => $matter->hasHeldFee(),
                'paid' => $matter->fee_released_at !== null,
                'refunded' => $matter->fee_refunded_at !== null,
            ],
            'lawyer' => $this->userSummary($matter->lawyer, $viewer),
            'client' => $this->userSummary($matter->client, $viewer),
            'side' => $isLawyer ? 'lawyer' : 'client',
            'updates_count' => (int) $matter->updates_count,
            'next_hearing_at' => optional($this->nextHearing($matter))->hearing_at?->toIso8601String(),
            'updates' => $withUpdates
                ? collect($matter->updates ?? [])->map(fn (LegalUpdate $update): array => $this->presentUpdate($update))->values()->all()
                : null,
            'can' => $matter->abilitiesFor($viewer),
            'opened_at' => optional($matter->opened_at)->toIso8601String(),
            'closed_at' => optional($matter->closed_at)->toIso8601String(),
            'created_at' => optional($matter->created_at)->toIso8601String(),
            'updated_at' => optional($matter->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentUpdate(LegalUpdate $update): array
    {
        $update->loadMissing('author');

        return [
            'id' => $update->id,
            'matter_id' => (int) $update->legal_matter_id,
            'kind' => $update->kind,
            'body' => $update->body,
            'hearing_at' => optional($update->hearing_at)->toIso8601String(),
            'court' => $update->court,
            'appearance' => $update->appearance,
            'author' => $this->userSummary($update->author, $update->author),
            'created_at' => optional($update->created_at)->toIso8601String(),
        ];
    }

    private function resolveLawyer(User $client, array $data): User
    {
        $lawyerId = (int) ($data['lawyer_id'] ?? 0);

        if ($lawyerId <= 0 || $lawyerId === (int) $client->id) {
            throw ValidationException::withMessages([
                'lawyer_id' => ['Choose the lawyer who will hold this matter.'],
            ]);
        }

        $lawyer = User::query()->find($lawyerId);

        if ($lawyer === null || $lawyer->isBanned() || $lawyer->isDeactivated()) {
            throw ValidationException::withMessages([
                'lawyer_id' => ['That lawyer is not taking matters on Atutu.'],
            ]);
        }

        $practising = HireProfile::query()
            ->where('user_id', $lawyer->id)
            ->where('profession', HireProfile::PROFESSION_LAWYER)
            ->where('status', HireProfile::STATUS_APPROVED)
            ->exists();

        if (! $practising) {
            throw ValidationException::withMessages([
                'lawyer_id' => ['That member is not an approved lawyer. Find one on HireMe first.'],
            ]);
        }

        return $lawyer;
    }

    private function escrowFee(User $client, LegalMatter $matter): void
    {
        if ($client->isBanned() || $client->isDeactivated()) {
            throw ValidationException::withMessages([
                'wallet' => ['This account cannot move retainer money right now.'],
            ]);
        }

        $transaction = $this->wallets->debit(
            $client,
            (int) $matter->fee,
            WalletTransaction::REASON_LEGAL_FEE_ESCROW,
            $matter,
            'Retainer held for '.$matter->number,
            ['matter_id' => $matter->id, 'kind' => $matter->kind],
        );

        $matter->forceFill([
            'fee_escrowed_at' => now(),
            'fee_transaction_id' => $transaction->id,
            'fee_refunded_at' => null,
        ])->save();
    }

    private function releaseFee(LegalMatter $matter): void
    {
        if (! $matter->hasHeldFee()) {
            return;
        }

        $transaction = $this->wallets->credit(
            $matter->lawyer,
            (int) $matter->fee,
            WalletTransaction::REASON_LEGAL_FEE_PAID,
            $matter,
            'Legal fee for '.$matter->number,
            ['matter_id' => $matter->id, 'kind' => $matter->kind],
        );

        $matter->forceFill([
            'fee_released_at' => now(),
            'fee_transaction_id' => $transaction->id,
        ])->save();
    }

    private function refundFee(LegalMatter $matter): void
    {
        if (! $matter->hasHeldFee()) {
            return;
        }

        $this->wallets->credit(
            $matter->client,
            (int) $matter->fee,
            WalletTransaction::REASON_LEGAL_FEE_REFUND,
            $matter,
            'Retainer returned for '.$matter->number,
            ['matter_id' => $matter->id, 'kind' => $matter->kind],
        );

        $matter->forceFill(['fee_refunded_at' => now()])->save();
    }

    private function notifyCounterpart(User $actor, LegalMatter $matter, LegalUpdate $update): void
    {
        $recipient = (int) $actor->id === (int) $matter->lawyer_id
            ? $matter->client
            : $matter->lawyer;

        if ($recipient === null) {
            return;
        }

        $title = match ($update->kind) {
            LegalUpdate::KIND_HEARING => 'A hearing is set',
            LegalUpdate::KIND_FILING => 'A document was filed',
            default => 'An update on your matter',
        };

        $body = $update->isHearing() && $update->hearing_at !== null
            ? $matter->number.' is at '.$update->court.' on '.$update->hearing_at->toDayDateTimeString().'.'
            : $matter->title.' ('.$matter->number.'): '.$update->body;

        $this->notifications->notify(
            $recipient,
            'legal.'.$update->kind,
            $title,
            mb_substr($body, 0, 500),
            ['matter_id' => $matter->id, 'update_id' => $update->id],
        );
    }

    /**
     * The earliest hearing that has not happened yet, from the already loaded
     * diary so the list view costs no extra query.
     */
    private function nextHearing(LegalMatter $matter): ?LegalUpdate
    {
        $updates = $matter->updates;

        if ($updates === null) {
            return null;
        }

        return $updates
            ->filter(fn (LegalUpdate $update): bool => $update->isHearing()
                && $update->hearing_at !== null
                && $update->hearing_at->isFuture())
            ->sortBy('hearing_at')
            ->first();
    }

    private function assertEnabled(): void
    {
        abort_unless($this->enabled(), 404, 'Legal practice is not available.');
    }

    private function assertParticipant(User $actor, LegalMatter $matter): void
    {
        $id = (int) $actor->id;

        abort_unless(in_array($id, [(int) $matter->lawyer_id, (int) $matter->client_id], true), 404);
    }

    private function normalizeFee(int $fee): int
    {
        if ($fee < 0) {
            throw ValidationException::withMessages(['fee' => ['The retainer cannot be negative.']]);
        }

        if ($fee === 0) {
            return 0;
        }

        $min = $this->feeMin();
        $max = $this->feeMax();

        if ($fee < $min || $fee > $max) {
            throw ValidationException::withMessages([
                'fee' => ["The retainer must be between {$min} and {$max} {$this->currency()}, or 0 for pro bono."],
            ]);
        }

        return $fee;
    }

    private function number(): string
    {
        do {
            $number = 'LM-'.now()->format('ymd').strtoupper(Str::random(8));
        } while (LegalMatter::query()->where('number', $number)->exists());

        return $number;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function userSummary(?User $user, ?User $viewer): ?array
    {
        if ($user === null) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->displayName(),
            'username' => $user->username,
            'avatar_url' => app(AvatarStorage::class)->visibleFor(
                $user,
                $viewer,
                $viewer !== null && (int) $viewer->id === (int) $user->id,
            ),
        ];
    }

    private function clean(mixed $value, int $limit): string
    {
        return Str::limit(trim((string) $value), $limit, '');
    }

    private function currency(): string
    {
        return (string) config('atutu.legal.currency', 'MMK');
    }

    private function feeMin(): int
    {
        return max(0, (int) config('atutu.legal.fee_min', 1000));
    }

    private function feeMax(): int
    {
        return max($this->feeMin(), (int) config('atutu.legal.fee_max', 10000000));
    }

    private function maxOpenMatters(): int
    {
        return max(1, (int) config('atutu.legal.max_open_matters', 40));
    }
}
