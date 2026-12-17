<?php

declare(strict_types=1);

namespace App\Modules\Territory\Services;

use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Models\TerritoryBusinessLink;
use App\Modules\Territory\Models\TerritoryChangeRequest;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The route a refused action takes instead of dead-ending.
 *
 * A representative is told "no" in three different ways and only one of them is the
 * platform's fault: the record belongs to somebody else, the record is the platform's
 * own, or the change is destructive enough to need a second decision. All three stop
 * the agent at the same place, so all three file the same row here — the guard that
 * stopped them (`reason_code`), what the record said at the moment they were refused
 * (`condition_snapshot`, read off the row rather than typed in by the person who wants
 * it changed), and what they wanted it to say (`proposed_payload`).
 *
 * Deciding is the mirror image. An approved edit is applied by this service and by
 * nothing else, against the same field whitelist and the same rules the admin screens
 * use, so a "yes" in the queue cannot write something the console would have refused.
 * A removal is the exception, and deliberately so: approving it records the decision,
 * and carrying it out is a second click by a second person, because the agent was
 * refused precisely because the change cannot be undone.
 */
class TerritoryChangeRequestService
{
    /**
     * Which columns each record type may be asked to change.
     *
     * The list is the answer to "what is an agent's business to ask about" — a shop's
     * name, where it is, and how to reach it. Ownership, moderation state, ratings and
     * money fields are not here because a representative asking for them is asking for
     * something they are not positioned to know.
     *
     * @var array<string, list<string>>
     */
    public const FIELDS = [
        TerritoryChangeRequest::ENTITY_BUSINESS => ['name', 'name_local', 'description', 'phone', 'address', 'landmark', 'area_id', 'latitude', 'longitude', 'is_active'],
        TerritoryChangeRequest::ENTITY_AREA => ['name', 'city', 'geo_division_id', 'latitude', 'longitude', 'is_active'],
        TerritoryChangeRequest::ENTITY_GEO_DIVISION => ['name', 'name_local', 'latitude', 'longitude', 'is_active'],
        TerritoryChangeRequest::ENTITY_LINK => ['contact_name', 'contact_phone', 'note', 'status'],
    ];

    /**
     * @var array<string, class-string<Model>>
     */
    private const MODELS = [
        TerritoryChangeRequest::ENTITY_BUSINESS => Business::class,
        TerritoryChangeRequest::ENTITY_AREA => Area::class,
        TerritoryChangeRequest::ENTITY_GEO_DIVISION => GeoDivision::class,
        TerritoryChangeRequest::ENTITY_LINK => TerritoryBusinessLink::class,
    ];

    /**
     * File what the agent could not do themselves.
     *
     * @param  array<string, mixed>  $proposed
     */
    public function file(
        User $user,
        ?TerritoryAgent $seat,
        string $entityType,
        ?int $entityId,
        string $action,
        string $reasonCode,
        ?string $note,
        array $proposed = [],
    ): TerritoryChangeRequest {
        if (! isset(self::MODELS[$entityType])) {
            throw ValidationException::withMessages(['entity_type' => ['That record type cannot be asked about.']]);
        }

        if (! in_array($action, TerritoryChangeRequest::ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => ['Unknown action.']]);
        }

        if (! isset(TerritoryChangeRequest::REASONS[$reasonCode])) {
            throw ValidationException::withMessages(['reason_code' => ['The platform has no such reason on file.']]);
        }

        $row = $entityId === null ? null : self::MODELS[$entityType]::query()->find($entityId);

        if ($entityId !== null && $row === null) {
            throw ValidationException::withMessages(['entity_id' => ['That record no longer exists.']]);
        }

        $proposed = $this->onlyProposed($entityType, $action, $proposed);

        if ($proposed !== [] && $row instanceof Model) {
            // Checked at filing as well as at approval, so a person is not told a
            // request is in the queue for something the queue would refuse on the spot.
            $this->validate($entityType, $proposed);
        }

        if ($proposed === [] && in_array($action, [TerritoryChangeRequest::ACTION_EDIT, TerritoryChangeRequest::ACTION_MOVE], true)) {
            throw ValidationException::withMessages([
                'note' => ['Say what should be different. A request that asks for no change cannot be carried out when it is approved.'],
            ]);
        }

        $open = TerritoryChangeRequest::query()
            ->where('status', TerritoryChangeRequest::STATUS_PENDING)
            ->where('user_id', $user->id)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('action', $action)
            ->first();

        if ($open !== null) {
            throw ValidationException::withMessages([
                'request_note' => ['You already have a request about this with Atutu (#'.$open->id.'). Wait for the answer before asking again.'],
            ]);
        }

        $request = TerritoryChangeRequest::query()->create([
            'user_id' => $user->id,
            'agent_id' => $seat?->id,
            'territory_id' => $seat?->territory_id,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'entity_name' => $this->nameOf($row, $proposed),
            'action' => $action,
            'reason_code' => $reasonCode,
            'status' => TerritoryChangeRequest::STATUS_PENDING,
            'request_note' => $note,
            'condition_note' => $this->conditionNote($entityType, $action, $row),
            'condition_snapshot' => $row === null ? null : $this->snapshot($entityType, $row),
            'proposed_payload' => $proposed === [] ? null : $proposed,
            'requested_at' => now(),
        ]);

        return $request;
    }

    /**
     * Answer the ask. `approved` writes the change first and only then marks the row,
     * so a request that failed to apply is still sitting in the queue with its error.
     */
    public function decide(TerritoryChangeRequest $request, User $admin, string $status, ?string $note): TerritoryChangeRequest
    {
        if (! $request->isPending()) {
            throw ValidationException::withMessages([
                'status' => ['Only a request still waiting for an answer can be decided.'],
            ]);
        }

        if (! in_array($status, TerritoryChangeRequest::DECISIONS, true)) {
            throw ValidationException::withMessages(['status' => ['That is not a decision an admin makes.']]);
        }

        $appliedNow = $status === TerritoryChangeRequest::STATUS_APPROVED && ! $this->isDestructive($request);

        if ($appliedNow) {
            $this->apply($request, $admin);
        }

        $request->forceFill([
            'status' => $status,
            'decided_by' => $admin->id,
            'decided_at' => now(),
            'decision_note' => $note,
            'applied_at' => $appliedNow ? now() : $request->applied_at,
        ])->save();

        return $request;
    }

    /**
     * Carry out a removal that has already been approved.
     *
     * The gap between the two clicks is the control: a decision to delete a merchant
     * or retire a territory is written down by one admin and executed by a second
     * action, which is the reason the agent was sent here instead of being allowed to
     * do it themselves.
     */
    public function carryOut(TerritoryChangeRequest $request, User $admin, ?string $note = null): TerritoryChangeRequest
    {
        if ($request->status !== TerritoryChangeRequest::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'status' => ['Approve the request before carrying it out.'],
            ]);
        }

        if ($request->applied_at !== null) {
            throw ValidationException::withMessages([
                'status' => ['This has already been carried out.'],
            ]);
        }

        $this->apply($request, $admin);

        $request->forceFill([
            'applied_at' => now(),
            // The approval note is what the agent was told; a carry-out note is the
            // second person's word on it. Both belong in the sentence they read, and
            // the column is 280 characters, so the joined text is cut to fit it.
            'decision_note' => $note === null
                ? $request->decision_note
                : Str::limit(trim((string) $request->decision_note).' — carried out: '.$note, 280, ''),
        ])->save();

        return $request;
    }

    /**
     * Take an unanswered request back out of the queue.
     */
    public function withdraw(TerritoryChangeRequest $request, User $user): TerritoryChangeRequest
    {
        if ((int) $request->user_id !== (int) $user->id) {
            abort(403, 'That is not your request.');
        }

        if (! $request->isPending()) {
            throw ValidationException::withMessages([
                'status' => ['It has already been answered.'],
            ]);
        }

        $request->forceFill(['status' => TerritoryChangeRequest::STATUS_WITHDRAWN])->save();

        return $request;
    }

    public function isDestructive(TerritoryChangeRequest $request): bool
    {
        return $request->action === TerritoryChangeRequest::ACTION_DELETE;
    }

    /**
     * Write the change. Returns the row touched, or null when the ask needs a human
     * at the record itself — a new listing is created by the screens that own it, not
     * by a queue row inventing one.
     */
    private function apply(TerritoryChangeRequest $request, User $admin): ?Model
    {
        if ($request->action === TerritoryChangeRequest::ACTION_CREATE) {
            throw ValidationException::withMessages([
                'proposed_payload' => ['A new record is made from the screen that owns it. Approve this and carry out the change there.'],
            ]);
        }

        $model = self::MODELS[$request->entity_type] ?? null;

        if ($model === null || $request->entity_id === null) {
            throw ValidationException::withMessages([
                'entity_id' => ['The record this asked about is gone; nothing can be applied.'],
            ]);
        }

        $row = $model::query()->find($request->entity_id);

        if ($row === null) {
            throw ValidationException::withMessages([
                'entity_id' => ['The record is no longer on the platform.'],
            ]);
        }

        $payload = $this->onlyProposed($request->entity_type, $request->action, (array) ($request->proposed_payload ?? []));

        if ($request->action === TerritoryChangeRequest::ACTION_DELETE) {
            $this->retire($row);

            return $row;
        }

        if ($payload === []) {
            throw ValidationException::withMessages([
                'proposed_payload' => ['Nothing was asked for, so there is nothing to apply.'],
            ]);
        }

        $validated = $this->validate($request->entity_type, $payload);

        // Blank means cleared, which is what the agent asked for; a key they never
        // mentioned is left exactly as the record has it.
        $row->fill(array_intersect_key($validated, $payload));
        $row->save();

        if ($row instanceof GeoDivision) {
            GeoDivision::forgetSubtreeCache();
        }

        return $row;
    }

    /**
     * Removal, per record type. Nothing here hard-deletes: a listing is soft-deleted,
     * a territory retires, and an agent's note about a merchant is archived. The
     * platform keeps the history even when the answer was yes.
     */
    private function retire(Model $row): void
    {
        if ($row instanceof Business) {
            $row->delete();

            return;
        }

        if ($row instanceof TerritoryBusinessLink) {
            $row->forceFill(['status' => TerritoryBusinessLink::STATUS_ARCHIVED])->save();

            return;
        }

        $row->forceFill(['is_active' => false])->save();

        if ($row instanceof GeoDivision) {
            GeoDivision::forgetSubtreeCache();
        }
    }

    /**
     * The ask reduced to the columns this record type may be asked about, and the
     * changes that are actually changes.
     *
     * @param  array<string, mixed>  $proposed
     * @return array<string, mixed>
     */
    private function onlyProposed(string $entityType, string $action, array $proposed): array
    {
        $allowed = self::FIELDS[$entityType] ?? [];

        if ($action === TerritoryChangeRequest::ACTION_DELETE) {
            return [];
        }

        if ($action === TerritoryChangeRequest::ACTION_MOVE && $entityType === TerritoryChangeRequest::ENTITY_BUSINESS) {
            $allowed = ['area_id'];
        }

        // An area moving is the bridge being corrected, which is the only thing about
        // it a representative can honestly know — the rest of the row belongs to the
        // mini-app that created it.
        if ($action === TerritoryChangeRequest::ACTION_MOVE && $entityType === TerritoryChangeRequest::ENTITY_AREA) {
            $allowed = ['geo_division_id'];
        }

        // Moving a rung of the ladder is not offered here: the shape of the ladder is
        // checked against the rungs above and below it when it is saved, and a queue
        // row cannot see that. An admin does it from the Territories screen.
        if ($action === TerritoryChangeRequest::ACTION_MOVE && $entityType === TerritoryChangeRequest::ENTITY_GEO_DIVISION) {
            return [];
        }

        return array_filter(
            array_intersect_key($proposed, array_flip($allowed)),
            fn ($value): bool => $value !== null && $value !== ''
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validate(string $entityType, array $payload): array
    {
        $rules = [];

        foreach ($payload as $field => $value) {
            $rules[$field] = self::ruleFor($entityType, (string) $field);
        }

        return Validator::make($payload, $rules)->validate();
    }

    /**
     * @return list<\Closure|string>
     */
    private function ruleFor(string $entityType, string $field): array
    {
        return match (true) {
            in_array($field, ['latitude'], true) => ['required', 'numeric', 'between:-90,90'],
            in_array($field, ['longitude'], true) => ['required', 'numeric', 'between:-180,180'],
            $field === 'area_id' => ['required', 'integer', Rule::exists('areas', 'id')],
            $field === 'geo_division_id' => ['required', 'integer', Rule::exists('geo_divisions', 'id')],
            $field === 'is_active' => ['required', 'boolean'],
            $field === 'status' => ['required', Rule::in(TerritoryBusinessLink::STATUSES)],
            $field === 'description' => ['required', 'string', 'max:2000'],
            $field === 'note' => ['required', 'string', 'max:500'],
            $field === 'name_local' => ['required', 'string', 'max:180'],
            $field === 'landmark' => ['required', 'string', 'max:255'],
            $field === 'city' => ['required', 'string', 'max:120'],
            default => ['required', 'string', 'max:180'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(string $entityType, Model $row): array
    {
        $out = [];

        foreach (self::FIELDS[$entityType] ?? [] as $field) {
            $value = $row->getAttribute($field);

            if (is_array($value) || (is_object($value) && ! $value instanceof \BackedEnum)) {
                continue;
            }

            $out[$field] = $value === null ? null : (string) $value;
        }

        return $out;
    }

    private function nameOf(?Model $row, array $proposed): ?string
    {
        foreach (['name', 'entity_name', 'contact_name'] as $field) {
            if (is_string($proposed[$field] ?? null) && trim($proposed[$field]) !== '') {
                return Str::limit(trim($proposed[$field]), 160);
            }
        }

        foreach (['name', 'contact_name'] as $field) {
            if (is_string($row?->getAttribute($field) ?? null)) {
                return Str::limit((string) $row->getAttribute($field), 160);
            }
        }

        return $row === null ? null : (string) $row->getKey();
    }

    /**
     * The circumstances in the platform's own words, so the queue says what the record
     * looked like when the write was refused without anyone having to remember.
     */
    private function conditionNote(string $entityType, string $action, ?Model $row): ?string
    {
        if ($row === null) {
            return $action === TerritoryChangeRequest::ACTION_CREATE ? 'Nothing like it exists yet.' : null;
        }

        if ($row instanceof Business) {
            return sprintf(
                'Listing %s in %s, %s, last checked %s.',
                $row->trashed() ? 'is already removed' : 'is live',
                $row->area?->name ?? 'no mapped area',
                $row->is_active ? 'active' : 'hidden',
                $row->last_verified_at?->format('Y-m-d') ?? 'never',
            );
        }

        if ($row instanceof Area) {
            return sprintf(
                'Area %s, %d listings, %s on the ladder.',
                $row->is_active ? 'active' : 'hidden',
                $row->businesses()->count(),
                $row->geo_division_id === null ? 'not bridged' : 'bridged to territory '.$row->geo_division_id,
            );
        }

        if ($row instanceof GeoDivision) {
            return sprintf(
                '%s with %d territories below, %d live representatives, %s.',
                $row->levelLabel(),
                max(0, count(GeoDivision::subtreeIds([(int) $row->id])) - 1),
                $row->agents()->live()->count(),
                $row->boundary === null ? 'no fence drawn' : 'fence drawn from '.$row->boundary->sourceLabel(),
            );
        }

        if ($row instanceof TerritoryBusinessLink) {
            return sprintf('Book entry as %s, %s, since %s.', $row->role, $row->status, $row->since_at?->format('Y-m-d') ?? 'not recorded');
        }

        return null;
    }
}
