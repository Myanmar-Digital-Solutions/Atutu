<?php

namespace Tests\Feature;

use App\Modules\Organization\Models\Invitation;
use App\Modules\Organization\Services\InvitationService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationInvitationTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private InvitationService $invitations;

    private User $inviter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inviter = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => $this->inviter->id,
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $this->inviter->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->invitations = app(InvitationService::class);
    }

    public function test_an_invitation_stores_a_hash_never_the_token(): void
    {
        [$invitation, $token] = $this->invitations->create(
            $this->workspace,
            ['email' => 'friend@example.test', 'role' => 'agent'],
            $this->inviter,
        );

        $this->assertNotSame($token, $invitation->token_hash);
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertSame(64, mb_strlen($invitation->token_hash));
    }

    public function test_accepting_exchanges_the_token_for_a_seat(): void
    {
        [$invitation, $token] = $this->invitations->create(
            $this->workspace,
            ['email' => 'friend@example.test', 'role' => 'agent'],
            $this->inviter,
        );

        $joiner = User::factory()->create();

        $member = $this->invitations->accept($this->workspace, $token, $joiner);

        $this->assertSame(SuiteMember::ROLE_AGENT, $member->role);
        $this->assertSame(SuiteMember::STATUS_ACTIVE, $member->status);
        $this->assertSame($member->id, $invitation->fresh()->accepted_member_id);
        $this->assertSame(Invitation::STATUS_ACCEPTED, $invitation->fresh()->status);
    }

    public function test_a_token_cannot_be_replayed(): void
    {
        [, $token] = $this->invitations->create(
            $this->workspace,
            ['email' => 'friend@example.test', 'role' => 'viewer'],
            $this->inviter,
        );

        $this->invitations->accept($this->workspace, $token, User::factory()->create());

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->invitations->accept($this->workspace, $token, User::factory()->create());
    }

    public function test_an_expired_invitation_is_not_redeemable(): void
    {
        [$invitation, $token] = $this->invitations->create(
            $this->workspace,
            ['email' => 'friend@example.test', 'role' => 'viewer'],
            $this->inviter,
        );

        $invitation->forceFill(['expires_at' => now()->subDay()])->save();

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->invitations->accept($this->workspace, $token, User::factory()->create());
    }

    public function test_a_revoked_invitation_stops_working(): void
    {
        [$invitation, $token] = $this->invitations->create(
            $this->workspace,
            ['email' => 'friend@example.test', 'role' => 'viewer'],
            $this->inviter,
        );

        $this->invitations->revoke($this->workspace, $invitation);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->invitations->accept($this->workspace, $token, User::factory()->create());
    }

    public function test_an_invitation_cannot_grant_ownership(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->invitations->create(
            $this->workspace,
            ['email' => 'friend@example.test', 'role' => SuiteMember::ROLE_OWNER],
            $this->inviter,
        );
    }
}
