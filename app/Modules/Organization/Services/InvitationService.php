<?php

namespace App\Modules\Organization\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Organization\Models\Invitation;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Users\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inviting a person into a workspace, by email or by phone.
 *
 * The raw token exists only in the moment of creation and inside the response —
 * the database keeps its SHA-256 hash (the coupon rule, ADR-004), so a leaked
 * table cannot be replayed into memberships. Accepting an invitation exchanges
 * the token for a real seat in one transaction.
 */
class InvitationService
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function create(SuiteWorkspace $workspace, array $attributes, User $invitedBy): array
    {
        $email = trim((string) ($attributes['email'] ?? ''));
        $phone = trim((string) ($attributes['phone'] ?? ''));

        if ($email === '' && $phone === '') {
            throw ValidationException::withMessages(['email' => ['Invite by email or by phone.']]);
        }

        $role = (string) ($attributes['role'] ?? SuiteMember::ROLE_VIEWER);

        if (! in_array($role, SuiteMember::ROLES, true) || $role === SuiteMember::ROLE_OWNER) {
            throw ValidationException::withMessages(['role' => ['An invitation cannot grant ownership.']]);
        }

        $token = Str::random(48);
        $now = now();

        $invitation = Invitation::query()->create([
            'email' => $email !== '' ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'role' => $role,
            'job_title' => $attributes['job_title'] ?? null,
            'token_hash' => hash('sha256', $token),
            'status' => Invitation::STATUS_PENDING,
            'expires_at' => $now->copy()->addDays((int) config('atutu.suite.invitation_days', 14)),
            'invited_by' => $invitedBy->id,
            'workspace_id' => $workspace->id,
        ]);

        $this->notifications->notify(
            $invitedBy,
            'suite.invitation',
            'Invitation created',
            'Send the invitation link to '.($email !== '' ? $email : $phone).'.',
            ['invitation_id' => (int) $invitation->id],
        );

        return [$invitation, $token];
    }

    public function accept(SuiteWorkspace $workspace, string $token, User $user): SuiteMember
    {
        $invitation = Invitation::query()
            ->where('workspace_id', $workspace->id)
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if ($invitation === null || ! $invitation->isRedeemable()) {
            throw ValidationException::withMessages(['token' => ['That invitation is no longer valid.']]);
        }

        $member = BusinessSchema::transaction(function () use ($invitation, $workspace, $user): SuiteMember {
            $member = SuiteMember::query()->firstOrCreate([
                'workspace_id' => $workspace->id,
                'user_id' => $user->id,
            ], [
                'role' => $invitation->role,
                'status' => SuiteMember::STATUS_ACTIVE,
                'job_title' => $invitation->job_title,
                'invited_by' => $invitation->invited_by,
                'joined_at' => now(),
            ]);

            $invitation->forceFill([
                'status' => Invitation::STATUS_ACCEPTED,
                'accepted_at' => now(),
                'accepted_member_id' => $member->id,
            ])->save();

            return $member;
        });

        return $member;
    }

    public function revoke(SuiteWorkspace $workspace, Invitation $invitation): void
    {
        if (! $invitation->isRedeemable()) {
            throw ValidationException::withMessages(['invitation' => ['Only a pending invitation can be revoked.']]);
        }

        $invitation->forceFill([
            'status' => Invitation::STATUS_REVOKED,
            'revoked_at' => now(),
        ])->save();
    }
}
