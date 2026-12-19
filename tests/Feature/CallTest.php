<?php

namespace Tests\Feature;

use App\Modules\Calls\Events\CallAnswered;
use App\Modules\Calls\Events\CallEnded;
use App\Modules\Calls\Events\CallParticipantUpdated;
use App\Modules\Calls\Events\CallSignal;
use App\Modules\Calls\Events\CallStarted;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CallTest extends TestCase
{
    use RefreshDatabase;

    private function conversationBetween(User $me, User $peer): int
    {
        Sanctum::actingAs($me);

        $response = $this->postJson('/api/conversations', ['user_id' => $peer->id])
            ->assertSuccessful();

        return $response->json('data.id') ?? $response->json('id');
    }

    public function test_two_users_can_complete_a_signaled_audio_call(): void
    {
        Event::fake([CallStarted::class, CallAnswered::class, CallSignal::class, CallEnded::class]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $started = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->assertJsonPath('status', 'ringing')
            ->assertJsonPath('caller_id', $caller->id)
            ->assertJsonPath('callee_id', $callee->id)
            ->assertJsonPath('caller.id', $caller->id)
            ->assertJsonPath('callee.id', $callee->id);

        $callId = $started->json('id');

        Event::assertDispatched(
            CallStarted::class,
            fn (CallStarted $event) => $event->call->id === $callId
                && $event->call->callee_id === $callee->id,
        );

        Sanctum::actingAs($callee);
        $this->getJson("/api/calls/{$callId}")
            ->assertOk()
            ->assertJsonPath('status', 'ringing');

        $this->postJson("/api/calls/{$callId}/accept")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->assertNotNull(Call::find($callId)->answered_at);

        Event::assertDispatched(
            CallAnswered::class,
            fn (CallAnswered $event) => $event->call->id === $callId
                && $event->call->caller_id === $caller->id,
        );

        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'answer',
            'payload' => ['sdp' => 'v=0 fake answer'],
        ])->assertNoContent();

        Event::assertDispatched(
            CallSignal::class,
            fn (CallSignal $event) => $event->call->id === $callId
                && $event->fromUserId === $callee->id
                && $event->toUserId === $caller->id
                && $event->type === 'answer',
        );

        Sanctum::actingAs($caller);
        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'offer',
            'payload' => ['sdp' => 'v=0 fake offer'],
        ])->assertNoContent();

        $this->postJson("/api/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('status', 'ended')
            ->assertJsonPath('ended_reason', 'ended');

        $this->assertDatabaseHas('calls', [
            'id' => $callId,
            'status' => Call::STATUS_ENDED,
            'ended_reason' => 'ended',
        ]);

        Event::assertDispatched(
            CallEnded::class,
            fn (CallEnded $event) => $event->call->id === $callId
                && $event->endedBy === $caller->id,
        );
    }

    public function test_a_call_can_request_video_media_and_rejects_unknown_media(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);

        $this->postJson("/api/conversations/{$conversationId}/calls", ['media' => 'video'])
            ->assertCreated()
            ->assertJsonPath('media', 'video');

        $this->assertDatabaseHas('calls', [
            'conversation_id' => $conversationId,
            'caller_id' => $caller->id,
            'media' => 'video',
        ]);

        $this->postJson("/api/conversations/{$conversationId}/calls", ['media' => 'hologram'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('media');
    }

    public function test_video_calls_are_rejected_when_disabled(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        config(['atutu.calls.video_enabled' => false]);

        Sanctum::actingAs($caller);

        $this->postJson("/api/conversations/{$conversationId}/calls", ['media' => 'video'])
            ->assertForbidden()
            ->assertJsonPath('code', 'video_disabled');

        $this->assertDatabaseCount('calls', 0);

        $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->assertJsonPath('media', 'audio');
    }

    public function test_callee_can_reject_a_ringing_call(): void
    {
        Event::fake([CallStarted::class, CallEnded::class]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/reject")
            ->assertOk()
            ->assertJsonPath('status', 'ended')
            ->assertJsonPath('ended_reason', 'rejected');

        Event::assertDispatched(CallEnded::class);
    }

    public function test_caller_cancel_is_recorded_as_cancelled(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        $this->postJson("/api/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('ended_reason', 'cancelled');
    }

    public function test_busy_callee_rejects_new_calls(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $other = User::factory()->create();

        $conversationId = $this->conversationBetween($caller, $callee);
        $otherConversationId = $this->conversationBetween($other, $callee);

        Sanctum::actingAs($other);
        $callId = $this->postJson("/api/conversations/{$otherConversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        Sanctum::actingAs($caller);
        $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertStatus(409)
            ->assertJsonPath('code', 'busy');
    }

    public function test_signaling_preserves_sdp_line_endings(): void
    {
        Event::fake([CallStarted::class, CallAnswered::class, CallSignal::class]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        $sdp = "v=0\r\na=ssrc:1 msid:stream track\r\n";
        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'answer',
            'payload' => ['sdp' => $sdp],
        ])->assertNoContent();

        Event::assertDispatched(
            CallSignal::class,
            fn (CallSignal $event) => $event->payload['sdp'] === $sdp,
        );
    }

    public function test_outsiders_cannot_inspect_or_signal_a_call(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $outsider = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        Sanctum::actingAs($outsider);
        $this->getJson("/api/calls/{$callId}")->assertForbidden();
        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'offer',
            'payload' => ['sdp' => 'v=0'],
        ])->assertForbidden();
        $this->postJson("/api/calls/{$callId}/end")->assertForbidden();
        $this->postJson("/api/conversations/{$conversationId}/calls")->assertForbidden();
    }

    public function test_signaling_requires_valid_type_and_payload(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'bogus',
            'payload' => [],
        ])->assertStatus(422);

        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'offer',
            'payload' => [],
        ])->assertStatus(422);
    }

    private function groupConversation(User $owner, User ...$members): Conversation
    {
        $conversation = Conversation::create([
            'type' => 'group',
            'title' => 'Weekend crew',
            'created_by' => $owner->id,
        ]);

        $pivots = [$owner->id => ['role' => Conversation::ROLE_OWNER]];

        foreach ($members as $member) {
            $pivots[$member->id] = ['role' => Conversation::ROLE_MEMBER];
        }

        $conversation->participants()->attach($pivots);

        return $conversation;
    }

    public function test_group_call_rings_every_member_and_allows_targeted_signalling(): void
    {
        Event::fake([
            CallStarted::class,
            CallAnswered::class,
            CallParticipantUpdated::class,
            CallSignal::class,
            CallEnded::class,
        ]);

        $caller = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $outsider = User::factory()->create();
        $conversation = $this->groupConversation($caller, $first, $second);

        Sanctum::actingAs($caller);

        $started = $this->postJson("/api/conversations/{$conversation->id}/calls", [
            'media' => 'video',
        ])
            ->assertCreated()
            ->assertJsonPath('type', 'group')
            ->assertJsonPath('status', 'ringing')
            ->assertJsonPath('callee_id', null)
            ->assertJsonPath('conversation_title', 'Weekend crew')
            ->assertJsonPath('participants.0.id', $caller->id)
            ->assertJsonPath('participants.1.call_status', 'invited')
            ->assertJsonPath('participants.2.call_status', 'invited');

        $callId = $started->json('id');

        Event::assertDispatched(
            CallStarted::class,
            fn (CallStarted $event) => $event->call->id === $callId
                && $event->call->isGroup()
                && count($event->call->invitedUserIds()) === 2,
        );

        Sanctum::actingAs($first);
        $this->postJson("/api/calls/{$callId}/accept")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'offer',
            'to_user_id' => $caller->id,
            'payload' => ['sdp' => 'v=0 group offer'],
        ])->assertNoContent();

        Event::assertDispatched(
            CallSignal::class,
            fn (CallSignal $event) => $event->toUserId === $caller->id
                && $event->fromUserId === $first->id,
        );

        Sanctum::actingAs($second);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'offer',
            'to_user_id' => $first->id,
            'payload' => ['sdp' => 'v=0 mesh offer'],
        ])->assertNoContent();

        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'offer',
            'to_user_id' => $outsider->id,
            'payload' => ['sdp' => 'v=0'],
        ])->assertStatus(422);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/calls/{$callId}")->assertForbidden();

        Sanctum::actingAs($caller);
        $this->postJson("/api/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('status', 'ended');

        Event::assertDispatched(CallEnded::class);

        Sanctum::actingAs($second);
        $this->getJson("/api/calls/{$callId}")
            ->assertOk()
            ->assertJsonPath('status', 'ended');
    }

    public function test_group_members_can_decline_and_leave_without_ending_the_call(): void
    {
        Event::fake([CallStarted::class, CallAnswered::class, CallParticipantUpdated::class, CallEnded::class]);

        $caller = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $conversation = $this->groupConversation($caller, $first, $second);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversation->id}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($second);
        $this->postJson("/api/calls/{$callId}/reject")
            ->assertOk()
            ->assertJsonPath('status', 'ringing');

        Event::assertDispatched(
            CallParticipantUpdated::class,
            fn (CallParticipantUpdated $event) => $event->userId === $second->id
                && $event->action === 'declined',
        );

        Sanctum::actingAs($first);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        $this->postJson("/api/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('status', 'ended');

        $this->assertDatabaseHas('call_participants', [
            'call_id' => $callId,
            'user_id' => $first->id,
            'status' => Call::PARTICIPANT_LEFT,
        ]);
    }

    public function test_last_invitee_declining_ends_a_group_call(): void
    {
        $caller = User::factory()->create();
        $member = User::factory()->create();
        $conversation = $this->groupConversation($caller, $member);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversation->id}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($member);
        $this->postJson("/api/calls/{$callId}/reject")
            ->assertOk()
            ->assertJsonPath('status', 'ended')
            ->assertJsonPath('ended_reason', 'no_answer')
            ->assertJsonPath('outcome', Call::OUTCOME_DECLINED);
    }

    public function test_call_history_labels_outcomes_for_both_sides_of_a_call(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $answered = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->assertJsonPath('outcome', Call::OUTCOME_LIVE)
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$answered}/accept")->assertOk();
        Call::findOrFail($answered)
            ->forceFill(['answered_at' => now()->subSeconds(95)])
            ->save();

        $this->postJson("/api/calls/{$answered}/end")
            ->assertOk()
            ->assertJsonPath('outcome', Call::OUTCOME_ANSWERED)
            ->assertJsonPath('duration_seconds', 95);

        Sanctum::actingAs($caller);
        $dialled = $this->postJson("/api/conversations/{$conversationId}/calls", ['media' => 'video'])
            ->assertCreated()
            ->json('id');
        $this->postJson("/api/calls/{$dialled}/end")
            ->assertOk()
            ->assertJsonPath('ended_reason', 'cancelled')
            ->assertJsonPath('outcome', Call::OUTCOME_MISSED)
            ->assertJsonPath('media', 'video')
            ->assertJsonPath('duration_seconds', null);

        Sanctum::actingAs($callee);
        $this->getJson("/api/calls/{$dialled}")
            ->assertOk()
            ->assertJsonPath('outcome', Call::OUTCOME_MISSED);

        Sanctum::actingAs($caller);
        $declined = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$declined}/reject")
            ->assertOk()
            ->assertJsonPath('outcome', Call::OUTCOME_DECLINED);

        Sanctum::actingAs($caller);
        $this->getJson('/api/calls')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $declined)
            ->assertJsonPath('data.1.id', $dialled)
            ->assertJsonPath('data.2.id', $answered)
            ->assertJsonPath('data.2.duration_seconds', 95);
    }

    public function test_group_call_history_is_visible_to_every_invited_member(): void
    {
        $caller = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $outsider = User::factory()->create();
        $conversation = $this->groupConversation($caller, $first, $second);

        Sanctum::actingAs($caller);
        $this->postJson("/api/conversations/{$conversation->id}/calls")->assertCreated();

        Sanctum::actingAs($second);
        $this->getJson('/api/calls')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'group')
            ->assertJsonPath('data.0.conversation_id', $conversation->id);

        Sanctum::actingAs($outsider);
        $this->getJson('/api/calls')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_ended_calls_cannot_be_signaled_again(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        $this->postJson("/api/calls/{$callId}/end")->assertOk();

        $this->postJson("/api/calls/{$callId}/signal", [
            'type' => 'offer',
            'payload' => ['sdp' => 'v=0'],
        ])->assertForbidden();
    }

    public function test_duplicate_start_requests_create_only_one_call(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $this->postJson("/api/conversations/{$conversationId}/calls")->assertCreated();

        $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertStatus(409)
            ->assertJsonPath('code', 'busy');

        $this->assertDatabaseCount('calls', 1);

        Sanctum::actingAs($callee);
        $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertStatus(409)
            ->assertJsonPath('code', 'busy');

        $this->assertDatabaseCount('calls', 1);
    }

    public function test_duplicate_accept_requests_are_idempotent(): void
    {
        Event::fake([CallStarted::class, CallAnswered::class]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->postJson("/api/calls/{$callId}/accept")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        Event::assertDispatchedTimes(CallAnswered::class, 1);
        $this->assertDatabaseCount('calls', 1);
    }

    public function test_duplicate_end_requests_are_idempotent_and_broadcast_once(): void
    {
        Event::fake([CallStarted::class, CallAnswered::class, CallEnded::class]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        $this->postJson("/api/calls/{$callId}/end")->assertOk();
        $this->postJson("/api/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('status', 'ended');

        Event::assertDispatchedTimes(CallEnded::class, 1);
    }

    public function test_callee_retries_after_caller_cancels_resolve_without_duplicate_events(): void
    {
        Event::fake([CallStarted::class, CallAnswered::class, CallEnded::class]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        $this->postJson("/api/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('ended_reason', 'cancelled');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")
            ->assertStatus(409);

        $this->postJson("/api/calls/{$callId}/reject")
            ->assertOk()
            ->assertJsonPath('status', 'ended')
            ->assertJsonPath('ended_reason', 'cancelled');

        Event::assertNotDispatched(CallAnswered::class);
        Event::assertDispatchedTimes(CallEnded::class, 1);
    }

    public function test_hidden_caller_identity_is_redacted_in_call_payloads(): void
    {
        $caller = User::factory()->create([
            'name' => 'Hidden Hla',
            'username' => 'hiddenhla',
            'caller_identity' => User::CALLER_IDENTITY_HIDDEN,
        ]);
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->assertJsonPath('caller.is_anonymous', true)
            ->assertJsonPath('caller.name', null)
            ->assertJsonPath('caller.username', null)
            ->assertJsonPath('caller.id', $caller->id)
            ->json('id');

        Sanctum::actingAs($callee);
        $this->getJson("/api/calls/{$callId}")
            ->assertOk()
            ->assertJsonPath('caller.is_anonymous', true)
            ->assertJsonPath('caller.name', null)
            ->assertJsonPath('caller.username', null)
            ->assertJsonPath('caller.avatar_url', null)
            ->assertJsonPath('caller.id', $caller->id);

        // The full profile stays intact outside the call surface.
        $this->getJson("/api/users/{$caller->id}")
            ->assertOk()
            ->assertJsonPath('name', 'Hidden Hla');
    }

    public function test_name_only_caller_identity_keeps_name_but_strips_username_and_avatar(): void
    {
        $caller = User::factory()->create([
            'name' => 'Name Only Nyi',
            'username' => 'nameonlynyi',
            'caller_identity' => User::CALLER_IDENTITY_NAME,
        ]);
        $callee = User::factory()->create();
        $conversationId = $this->conversationBetween($caller, $callee);

        Sanctum::actingAs($caller);
        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->getJson("/api/calls/{$callId}")
            ->assertOk()
            ->assertJsonPath('caller.id', $caller->id)
            ->assertJsonPath('caller.name', 'Name Only Nyi')
            ->assertJsonPath('caller.username', null)
            ->assertJsonPath('caller.avatar_url', null)
            ->assertJsonPath('caller.is_anonymous', false);
    }
}
