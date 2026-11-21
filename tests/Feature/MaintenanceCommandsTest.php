<?php

namespace Tests\Feature;

use App\Modules\Calls\Events\CallEnded;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Moments\Models\Moment;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MaintenanceCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_ringing_calls_are_ended_and_broadcast(): void
    {
        Event::fake([CallEnded::class]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();

        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($caller->id, $callee->id),
            'created_by' => $caller->id,
        ]);

        $conversation->participants()->attach([
            $caller->id => ['role' => Conversation::ROLE_OWNER],
            $callee->id => ['role' => Conversation::ROLE_MEMBER],
        ]);

        $call = Call::create([
            'conversation_id' => $conversation->id,
            'type' => Call::TYPE_DIRECT,
            'caller_id' => $caller->id,
            'callee_id' => $callee->id,
            'status' => Call::STATUS_RINGING,
            'media' => Call::MEDIA_AUDIO,
        ]);

        $call->participants()->attach([
            $caller->id => ['status' => Call::PARTICIPANT_JOINED],
            $callee->id => ['status' => Call::PARTICIPANT_INVITED],
        ]);

        $call->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->artisan('calls:expire-stale')->assertExitCode(0);

        $call->refresh();

        $this->assertSame(Call::STATUS_ENDED, $call->status);
        $this->assertSame('timeout', $call->ended_reason);
        $this->assertNotNull($call->ended_at);
        $this->assertSame(Call::PARTICIPANT_LEFT, $call->participantStatus($callee->id));
        Event::assertDispatched(CallEnded::class);
    }

    public function test_active_calls_are_ended_after_the_configured_maximum_duration(): void
    {
        Event::fake([CallEnded::class]);

        config(['atutu.calls.max_duration_minutes' => 5]);

        $caller = User::factory()->create();
        $callee = User::factory()->create();

        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($caller->id, $callee->id),
            'created_by' => $caller->id,
        ]);

        $conversation->participants()->attach([
            $caller->id => ['role' => Conversation::ROLE_OWNER],
            $callee->id => ['role' => Conversation::ROLE_MEMBER],
        ]);

        $call = Call::create([
            'conversation_id' => $conversation->id,
            'type' => Call::TYPE_DIRECT,
            'caller_id' => $caller->id,
            'callee_id' => $callee->id,
            'status' => Call::STATUS_ACTIVE,
            'media' => Call::MEDIA_AUDIO,
            'answered_at' => now()->subMinutes(10),
        ]);

        $call->participants()->attach([
            $caller->id => ['status' => Call::PARTICIPANT_JOINED],
            $callee->id => ['status' => Call::PARTICIPANT_JOINED],
        ]);

        $this->artisan('calls:expire-stale')->assertExitCode(0);

        $call->refresh();

        $this->assertSame(Call::STATUS_ENDED, $call->status);
        $this->assertSame('ended', $call->ended_reason);
        $this->assertNotNull($call->ended_at);
        $this->assertSame(Call::PARTICIPANT_LEFT, $call->participantStatus($callee->id));
        Event::assertDispatched(CallEnded::class);
    }

    public function test_removed_moments_are_purged_with_their_media_after_grace(): void
    {
        $disk = (string) config('atutu.moments.media_disk', 'local');
        Storage::fake($disk);

        $user = User::factory()->create();

        $stale = Moment::create([
            'user_id' => $user->id,
            'body' => 'stale',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);

        $staleMedia = $stale->media()->create([
            'path' => 'moments/'.$user->id.'/stale.jpg',
            'mime' => 'image/jpeg',
            'type' => 'image',
            'position' => 0,
        ]);

        Storage::disk($disk)->put($staleMedia->path, 'media');

        $stale->delete();
        $stale->forceFill(['deleted_at' => now()->subDays(10)])->save();

        $recent = Moment::create([
            'user_id' => $user->id,
            'body' => 'recently removed',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);
        $recent->delete();

        $active = Moment::create([
            'user_id' => $user->id,
            'body' => 'still live',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);

        $this->artisan('moments:purge-deleted', ['--grace-days' => 7])->assertExitCode(0);

        $this->assertNull(Moment::withTrashed()->find($stale->id));
        Storage::disk($disk)->assertMissing($staleMedia->path);
        $this->assertSoftDeleted('moments', ['id' => $recent->id]);
        $this->assertNotNull(Moment::find($active->id));
    }
}
