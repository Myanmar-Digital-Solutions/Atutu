<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PruneDanglingNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function directConversation(): Conversation
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($a->id, $b->id),
            'created_by' => $a->id,
        ]);

        $conversation->participants()->attach([$a->id, $b->id]);

        return $conversation;
    }

    private function notify(User $user, string $type, array $data): UserNotification
    {
        return UserNotification::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'title' => 'title',
            'body' => 'body',
            'data' => $data,
        ]);
    }

    public function test_a_notification_that_still_points_at_a_live_row_is_kept(): void
    {
        $conversation = $this->directConversation();
        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->created_by,
            'body' => 'hi',
            'type' => 'text',
        ]);
        $me = User::query()->find($conversation->created_by);

        $kept = $this->notify($me, 'message', ['conversation_id' => $conversation->id, 'message_id' => $message->id]);
        $untouched = $this->notify($me, 'wallet.topup', ['wallet_id' => 7]);

        Artisan::call('notifications:prune-dangling');

        $this->assertDatabaseHas('user_notifications', ['id' => $kept->id]);
        $this->assertDatabaseHas('user_notifications', ['id' => $untouched->id]);
    }

    public function test_notifications_for_a_deleted_message_call_or_conversation_are_removed(): void
    {
        $conversation = $this->directConversation();
        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->created_by,
            'body' => 'hi',
            'type' => 'text',
        ]);
        $me = User::query()->find($conversation->created_by);

        // The same shape the last-participant delete leaves behind: the conversation row is
        // gone, so its messages and calls are gone with it.
        $deadMessage = $this->notify($me, 'message', ['conversation_id' => $conversation->id, 'message_id' => $message->id + 900]);
        $deadCall = $this->notify($me, 'call', ['call_id' => $message->id + 901, 'conversation_id' => $conversation->id]);
        $live = $this->notify($me, 'message', ['conversation_id' => $conversation->id, 'message_id' => $message->id]);

        Artisan::call('notifications:prune-dangling');

        $this->assertDatabaseMissing('user_notifications', ['id' => $deadMessage->id]);
        $this->assertDatabaseMissing('user_notifications', ['id' => $deadCall->id]);
        $this->assertDatabaseHas('user_notifications', ['id' => $live->id]);
    }

    public function test_a_message_deleted_for_one_side_still_owns_its_notification(): void
    {
        $conversation = $this->directConversation();
        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->created_by,
            'body' => 'hi',
            'type' => 'text',
        ]);
        $me = User::query()->find($conversation->created_by);
        $notification = $this->notify($me, 'message', ['conversation_id' => $conversation->id, 'message_id' => $message->id]);

        $message->delete();

        Artisan::call('notifications:prune-dangling');

        $this->assertDatabaseHas('user_notifications', ['id' => $notification->id]);
    }

    public function test_a_deleted_conversation_removes_notifications_that_only_referenced_it(): void
    {
        $conversation = $this->directConversation();
        $me = User::query()->find($conversation->created_by);
        $notification = $this->notify($me, 'hire.bid_received', ['conversation_id' => $conversation->id, 'bid_id' => 3]);

        Conversation::query()->whereKey($conversation->id)->delete();

        Artisan::call('notifications:prune-dangling');

        $this->assertDatabaseMissing('user_notifications', ['id' => $notification->id]);
    }

    public function test_dry_run_reports_the_dead_rows_and_deletes_nothing(): void
    {
        $conversation = $this->directConversation();
        $me = User::query()->find($conversation->created_by);
        $dead = $this->notify($me, 'message', ['message_id' => 424242]);
        $live = $this->notify($me, 'message', ['conversation_id' => $conversation->id]);

        Artisan::call('notifications:prune-dangling', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('Dangling notifications: 1.', $output);
        $this->assertStringContainsString('message_id: 1', $output);
        $this->assertDatabaseHas('user_notifications', ['id' => $dead->id]);
        $this->assertDatabaseHas('user_notifications', ['id' => $live->id]);
    }

    public function test_a_second_sweep_has_nothing_left_to_do(): void
    {
        $me = User::factory()->create();
        $this->notify($me, 'call', ['call_id' => 5150]);

        Artisan::call('notifications:prune-dangling');

        $this->assertSame(0, UserNotification::query()->count());

        Artisan::call('notifications:prune-dangling');

        $this->assertStringContainsString('Pruned 0 notifications', Artisan::output());
    }
}
