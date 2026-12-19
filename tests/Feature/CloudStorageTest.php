<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudFolder;
use App\Modules\Cloud\Models\CloudPlan;
use App\Modules\Cloud\Models\CloudSubscription;
use App\Modules\Cloud\Models\CloudUsage;
use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Cloud\Support\CloudBytes;
use App\Modules\Cloud\Support\CloudStorage;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\MiniAppIconSet;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Payments\Models\Payment;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Storage sold by the gigabyte: 1 GB free, 6,000 ATT a month for each one more, and a
 * locker that keeps a member's own copies even after the record they came from is gone.
 *
 * The assertions that matter here are the ones a member would notice: the allowance they
 * are quoted is the allowance that blocks them, the debit is one debit and not two, a
 * refused upload leaves no orphan bytes behind, and a lapsed window takes the oldest
 * files rather than the ones they marked.
 *
 * Uploads are built with real bytes rather than `create($name, $kb)`, because a fake that
 * only *claims* a size would prove nothing about a locker that meters what the disk holds.
 */
class CloudStorageTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        config([
            'atutu.cloud.enabled' => true,
            'atutu.cloud.disk' => 'local',
            'atutu.cloud.prefix' => 'cloud',
            'atutu.cloud.free_gb' => 1,
            'atutu.cloud.price_per_gb_monthly' => 6000,
            'atutu.cloud.yearly_discount_pct' => 0,
            'atutu.cloud.min_gb' => 1,
            'atutu.cloud.max_gb' => 100,
            'atutu.cloud.max_file_bytes' => 256 * 1024 * 1024,
            'atutu.cloud.max_files' => 20000,
            'atutu.cloud.trash_days' => 30,
            'atutu.cloud.meter' => [
                'docscan' => false,
                'grabit' => false,
                'chat' => false,
                'moments' => false,
                'voice' => false,
                'cache_ttl' => 0,
            ],
            'atutu.cloud.over_quota' => [
                'policy' => 'lock',
                'grace_days' => 30,
                'trim_order' => 'oldest',
                'protect_favorites' => true,
                'batch' => 200,
            ],
            'atutu.cloud.billing' => [
                'auto_renew_default' => true,
                'period_days' => 30,
                'yearly_period_days' => 365,
                'renewal_ahead_days' => 3,
                'grace_days' => 3,
                'max_renewal_failures' => 3,
                'expiry_reminder_days' => [7, 3, 1],
            ],
        ]);

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    public function test_every_member_starts_with_the_free_allowance_and_sees_what_is_counted(): void
    {
        $response = $this->getJson('/api/cloud')->assertOk();

        $response->assertJsonPath('data.allowance_bytes', self::GB)
            ->assertJsonPath('data.used_bytes', 0)
            ->assertJsonPath('data.free_gb', 1)
            ->assertJsonPath('data.rate_per_gb', 6000)
            ->assertJsonPath('data.blocked', false)
            ->assertJsonPath('data.over', false);

        $sources = collect($response->json('data.sources'));

        $this->assertCount(6, $sources);
        $this->assertTrue((bool) $sources->firstWhere('source', 'locker')['counted']);
        // Chat history is excluded unless the deployment says so out loud, and the
        // screen has to show that it was excluded rather than that it was empty.
        $this->assertFalse((bool) $sources->firstWhere('source', 'chat')['counted']);
    }

    public function test_buying_space_debits_the_wallet_once_and_stacks_on_the_free_tier(): void
    {
        $this->fund(20000);

        $this->postJson('/api/cloud/purchase', ['gigabytes' => 2, 'billing_cycle' => 'monthly', 'auto_renew' => false])
            ->assertCreated()
            ->assertJsonPath('data.gigabytes', 2)
            ->assertJsonPath('data.price_paid', 12000)
            ->assertJsonPath('data.allowance_bytes', 3 * self::GB);

        $this->assertSame(8000, $this->balance());
        // The ledger is double-entry, so the promise is one debit *for this member*:
        // the matching credit line belongs to the platform wallet, not to their history.
        $this->assertSame(1, $this->charges(WalletTransaction::REASON_CLOUD_STORAGE)->count());
        $this->assertSame(12000, (int) $this->charges(WalletTransaction::REASON_CLOUD_STORAGE)->value('amount'));

        $subscription = CloudSubscription::query()->sole();

        $this->assertNotNull($subscription->payment_id);
        $this->assertSame(12000, (int) Payment::query()->findOrFail($subscription->payment_id)->amount);
        $this->assertSame(30, (int) $subscription->period_days);
        $this->assertTrue($subscription->ends_at->isFuture());
    }

    public function test_a_purchase_the_wallet_cannot_cover_leaves_no_subscription_behind(): void
    {
        $this->fund(1000);

        $this->postJson('/api/cloud/purchase', ['gigabytes' => 2])
            ->assertStatus(422)
            ->assertJsonPath('errors.wallet.0', 'Insufficient wallet balance.');

        $this->assertSame(0, CloudSubscription::query()->count());
        $this->assertSame(1000, $this->balance());
        $this->assertSame(0, $this->charges(WalletTransaction::REASON_CLOUD_STORAGE)->count());
    }

    public function test_a_yearly_window_is_twelve_months_at_the_monthly_rate_until_a_discount_is_set(): void
    {
        $this->postJson('/api/cloud/quote', ['gigabytes' => 2, 'billing_cycle' => 'yearly'])
            ->assertOk()
            ->assertJsonPath('data.months', 12)
            ->assertJsonPath('data.base_price', 144000)
            ->assertJsonPath('data.price', 144000)
            ->assertJsonPath('data.discount', 0);

        config(['atutu.cloud.yearly_discount_pct' => 20]);

        $this->postJson('/api/cloud/quote', ['gigabytes' => 2, 'billing_cycle' => 'yearly'])
            ->assertOk()
            ->assertJsonPath('data.price', 115200)
            ->assertJsonPath('data.discount', 28800);
    }

    public function test_an_upload_is_charged_the_bytes_the_disk_reports(): void
    {
        $response = $this->postJson('/api/cloud/files', ['file' => $this->bytes('notes.pdf', 320)])
            ->assertCreated()
            ->assertJsonPath('data.name', 'notes.pdf')
            ->assertJsonPath('data.kind', 'document')
            ->assertJsonPath('data.bytes', 320 * 1024)
            // Where the bytes sit is the server's business: a locker row carries no path
            // or disk name out of the API, so a leaked response cannot address the disk.
            ->assertJsonMissingPath('data.path')
            ->assertJsonMissingPath('data.disk');

        // A private disk has no public URL, so the guaranteed way in is the streaming
        // endpoint that re-checks the owner, and nothing handed out may be a `/storage`
        // path that would keep working after the row was purged.
        $this->assertSame('cloud/files/'.$response->json('data.id').'/download', $response->json('data.download_path'));
        $this->assertStringNotContainsString('/storage/', (string) $response->json('data.direct_url'));

        $this->assertSame(320 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));
        $this->assertSame(320 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('metered_bytes'));
        $this->assertSame(320 * 1024, (int) Storage::disk('local')->size($this->lockerPath()));
    }

    public function test_a_write_past_the_allowance_is_refused_with_the_price_of_more_space(): void
    {
        config(['atutu.cloud.free_gb' => 0]);

        $response = $this->postJson('/api/cloud/files', ['file' => $this->bytes('clip.mp4', 400)])
            ->assertStatus(422);

        $message = (string) $response->json('errors.cloud.0');

        $this->assertStringContainsString('You have 0.0 MB of your 0 GB left.', $message);
        $this->assertStringContainsString('Buying 1 GB costs 6,000 ATT a month.', $message);

        $this->assertSame([], Storage::disk('local')->allFiles('cloud'));
        $this->assertSame(0, CloudFile::query()->count());
    }

    public function test_saving_a_message_keeps_a_copy_that_outlives_the_message(): void
    {
        $message = $this->messageWithAttachment('chat/original.jpg', 'holiday.jpg', 'image/jpeg', 2000);

        $first = $this->postJson('/api/cloud/files/save', ['type' => 'message', 'subject_id' => $message->id])
            ->assertCreated()
            ->assertJsonPath('data.name', 'holiday.jpg')
            ->assertJsonPath('data.source', 'chat')
            ->assertJsonPath('data.bytes', 2000);

        $this->postJson('/api/cloud/files/save', ['type' => 'message', 'subject_id' => $message->id])
            ->assertOk()
            ->assertJsonPath('already_saved', true)
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertSame(1, CloudFile::query()->where('user_id', $this->user->id)->count());
        // A second copy of the same bytes is a second copy of rent — the message keeps
        // its own attachment and the locker owns its own path.
        $this->assertNotSame($message->attachment_path, CloudFile::query()->sole()->path);
        $this->assertSame(2000, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));

        $fileId = (int) $first->json('data.id');
        $message->delete();

        $download = $this->getJson('/api/cloud/files/'.$fileId.'/download')->assertOk();

        $this->assertSame(2000, strlen($download->streamedContent()));
    }

    public function test_another_member_cannot_reach_a_locker_file(): void
    {
        $fileId = (int) $this->upload('private.png', 12);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);

        $this->getJson('/api/cloud/files/'.$fileId)->assertNotFound();
        $this->getJson('/api/cloud/files/'.$fileId.'/download')->assertNotFound();
        $this->deleteJson('/api/cloud/files/'.$fileId)->assertNotFound();
        $this->getJson('/api/cloud')->assertOk()->assertJsonPath('data.used_bytes', 0);
    }

    public function test_a_lapsed_window_under_a_trim_policy_removes_the_oldest_files_and_spares_favourites(): void
    {
        config(['atutu.cloud.free_gb' => 0, 'atutu.cloud.over_quota.policy' => 'trim']);
        $this->fund(10000);

        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        $first = (int) $this->upload('first.mp4', 300);
        $second = (int) $this->upload('second.mp4', 300);
        $secondPath = $this->lockerPath($second);

        $this->patchJson('/api/cloud/files/'.$first, ['is_favorite' => true])->assertOk();

        $subscription = CloudSubscription::query()->sole();
        $subscription->forceFill(['ends_at' => now()->subDay(), 'auto_renew' => false, 'grace_ends_at' => now()->subDay()])->save();

        $this->artisan('cloud:expire')->assertSuccessful();

        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->find($first)->status);
        $this->assertSame(CloudFile::STATUS_PURGED, CloudFile::query()->find($second)->status);
        // The row survives so the loss is visible: the name and size stay, the bytes go.
        $this->assertSame(300 * 1024, (int) CloudFile::query()->find($second)->bytes);
        $this->assertSame(0, CloudFile::query()->find($second)->occupies());
        $this->assertFalse(Storage::disk('local')->exists($secondPath));

        $this->getJson('/api/cloud')->assertOk()
            ->assertJsonPath('data.over', true)
            ->assertJsonPath('data.blocked', true)
            ->assertJsonPath('data.allowance_bytes', 0);

        // The row is still theirs, so the answer is "these bytes were taken back", not
        // "no such file" — the distinction is what the storage screen shows.
        $this->getJson('/api/cloud/files/'.$second.'/download')->assertStatus(410);
    }

    public function test_a_grace_period_holds_until_the_overage_date_elapses_it(): void
    {
        config([
            'atutu.cloud.free_gb' => 0,
            'atutu.cloud.over_quota.policy' => 'grace',
            'atutu.cloud.over_quota.grace_days' => 30,
        ]);
        $this->fund(10000);

        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();
        $fileId = (int) $this->upload('keep.pdf', 240);

        CloudSubscription::query()->sole()
            ->forceFill(['ends_at' => now()->subDay(), 'auto_renew' => false, 'grace_ends_at' => now()->subDay()])
            ->save();

        $this->artisan('cloud:expire')->assertSuccessful();

        // Told, but not yet emptied: grace marks the rows that are next to go and keeps
        // every byte readable, which is the whole difference between grace and trim.
        $this->getJson('/api/cloud/files/'.$fileId.'/download')->assertOk();
        $this->assertSame(CloudFile::STATUS_LOCKED, CloudFile::query()->find($fileId)->status);
        $this->assertGreaterThan(0, CloudFile::query()->find($fileId)->occupies());
        $this->assertNotNull(CloudFile::query()->find($fileId)->locked_at);
        $this->assertNotNull(CloudUsage::query()->where('user_id', $this->user->id)->value('over_since'));

        $this->travel(45)->days();

        $this->artisan('cloud:enforce --user='.$this->user->id)->assertSuccessful();

        $this->assertSame(CloudFile::STATUS_PURGED, CloudFile::query()->find($fileId)->status);
    }

    public function test_the_lock_policy_holds_the_bytes_a_trim_would_have_taken(): void
    {
        config(['atutu.cloud.free_gb' => 0]);
        $this->fund(20000);

        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        $oldest = $this->upload('oldest.pdf', 300);
        $starred = $this->upload('starred.pdf', 300);
        $newest = $this->upload('newest.pdf', 300);

        CloudFile::query()->find($starred)->forceFill(['is_favorite' => true])->save();

        // The window lapses with no free tier under it, so 900 KB that were paid for are
        // now a debt. Small files, because the debt is the allowance, not the bytes.
        CloudSubscription::query()->sole()
            ->forceFill(['ends_at' => now()->subDay(), 'auto_renew' => false])
            ->save();

        $this->artisan('cloud:enforce --user='.$this->user->id)->assertSuccessful();

        // Marked as next to go, and every byte they hold is still the member's: `lock`
        // refuses growth, it does not delete.
        $this->assertSame(CloudFile::STATUS_LOCKED, CloudFile::query()->find($oldest)->status);
        $this->assertNotNull(CloudFile::query()->find($oldest)->locked_at);
        $this->assertSame(300 * 1024, CloudFile::query()->find($oldest)->occupies());
        $this->assertSame(CloudFile::STATUS_LOCKED, CloudFile::query()->find($newest)->status);

        // A favourite is spared, which is what that setting exists for.
        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->find($starred)->status);

        // Still readable, and the reading still says the locker is blocked.
        $this->getJson('/api/cloud/files/'.$oldest.'/download')->assertOk();
        $this->getJson('/api/cloud')->assertOk()
            ->assertJsonPath('data.over', true)
            ->assertJsonPath('data.blocked', true);

        // A write is refused while the debt stands.
        $this->uploadResponse('extra.pdf', 10)->assertStatus(422);

        // Buying the debt back releases the marks on the same call, so the member does
        // not wait for the hourly pass to see their files whole again.
        $this->fund(20000);
        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->find($oldest)->status);
        $this->assertNull(CloudFile::query()->find($oldest)->locked_at);
        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->find($newest)->status);
        $this->getJson('/api/cloud')->assertOk()->assertJsonPath('data.over', false);
    }

    public function test_a_replayed_purchase_key_bills_one_window_once(): void
    {
        $this->fund(20000);
        $key = 'cloud-purchase-replay-1';

        $first = $this->postJson('/api/v1/cloud/purchase', ['gigabytes' => 1], ['Idempotency-Key' => $key]);
        $second = $this->postJson('/api/v1/cloud/purchase', ['gigabytes' => 1], ['Idempotency-Key' => $key]);

        $first->assertCreated();
        $second->assertCreated();

        // One window, one debit, one balance change. The second answer is the first one
        // replayed, which is the whole point of the header the client already sends.
        $this->assertSame(1, CloudSubscription::query()->count());
        $this->assertSame(1, $this->charges(WalletTransaction::REASON_CLOUD_STORAGE)->count());
        $this->assertSame(14000, $this->balance());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_a_replayed_upload_key_stores_one_copy_of_the_bytes(): void
    {
        $key = 'cloud-upload-replay-1';

        $first = $this->postJson('/api/v1/cloud/files', ['file' => $this->bytes('receipt.pdf', 300)], ['Idempotency-Key' => $key]);
        $second = $this->postJson('/api/v1/cloud/files', ['file' => $this->bytes('receipt.pdf', 300)], ['Idempotency-Key' => $key]);

        $first->assertCreated();
        $second->assertCreated();

        // A timeout the client could not read is not a second copy of the rent.
        $this->assertSame(1, CloudFile::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_a_key_reused_for_a_different_request_is_refused(): void
    {
        $this->fund(20000);
        $key = 'cloud-purchase-replay-2';

        $this->postJson('/api/v1/cloud/purchase', ['gigabytes' => 1], ['Idempotency-Key' => $key])->assertCreated();

        // The key stands for one request, so a second one carrying it for different
        // gigabytes is a collision the platform must name rather than quietly bill.
        $this->postJson('/api/v1/cloud/purchase', ['gigabytes' => 2], ['Idempotency-Key' => $key])
            ->assertStatus(422);

        $this->assertSame(1, CloudSubscription::query()->count());
        $this->assertSame(14000, $this->balance());
    }

    public function test_renewing_a_window_extends_it_and_bills_the_renewal_reason(): void
    {
        config(['atutu.cloud.billing.renewal_ahead_days' => 5]);
        $this->fund(20000);

        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1, 'auto_renew' => true])
            ->assertCreated();

        $this->assertSame(14000, $this->balance());

        $subscription = CloudSubscription::query()->sole();
        $ends = $subscription->ends_at->copy();
        $subscription->forceFill(['ends_at' => now()->addDays(2)])->save();

        $this->artisan('cloud:renew')->assertSuccessful();

        $renewed = CloudSubscription::query()->sole();

        $this->assertSame(1, (int) $renewed->renewal_count);
        $this->assertTrue($renewed->ends_at->gt($ends));
        $this->assertSame(0, (int) $renewed->renewal_failures);
        $this->assertSame(1, $this->charges(WalletTransaction::REASON_CLOUD_STORAGE_RENEWAL)->count());
        // Renewal stacks onto the window that was still running, so the member is not
        // charged twice for the days they had already bought.
        $this->assertSame(8000, $this->balance());
        $this->assertTrue($renewed->ends_at->gt(now()->addDays(30)));
    }

    public function test_reconcile_rewrites_a_reading_that_stopped_matching_the_rows(): void
    {
        $this->upload('scan.png', 100);

        $usage = CloudUsage::query()->where('user_id', $this->user->id)->sole();
        $usage->forceFill(['locker_bytes' => 999, 'metered_bytes' => 999, 'quota_bytes' => 1])->save();

        $this->artisan('cloud:reconcile --user='.$this->user->id)->assertSuccessful();

        $fresh = CloudUsage::query()->where('user_id', $this->user->id)->sole();

        $this->assertSame(100 * 1024, (int) $fresh->locker_bytes);
        $this->assertSame(100 * 1024, (int) $fresh->metered_bytes);
        $this->assertSame(self::GB, (int) $fresh->quota_bytes);
        // Nothing in this deployment is metered but the locker, and a reading that knows
        // it skipped chat history says so instead of passing off a smaller number as all
        // of it.
        $this->assertFalse((bool) $fresh->is_complete);
    }

    public function test_the_trash_window_holds_bytes_and_emptying_it_returns_them(): void
    {
        config(['atutu.cloud.free_gb' => 0]);
        $this->fund(10000);
        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        $fileId = (int) $this->upload('gone.jpg', 256);

        $this->postJson('/api/cloud/files/'.$fileId.'/trash')->assertOk();
        // Trashed bytes still occupy rent, which is why the gauge has not moved.
        $this->assertSame(256 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));

        $this->postJson('/api/cloud/files/'.$fileId.'/restore')->assertOk()
            ->assertJsonPath('data.status', CloudFile::STATUS_ACTIVE);

        $this->deleteJson('/api/cloud/files/'.$fileId)->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.freed_bytes', 256 * 1024);

        $this->assertSame(0, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));
        $this->assertSame(CloudFile::STATUS_PURGED, CloudFile::query()->find($fileId)->status);
    }

    public function test_emptying_the_trash_says_how_much_it_gave_back(): void
    {
        $first = $this->upload('one.jpg', 240);
        $second = $this->upload('two.jpg', 16);

        $this->postJson('/api/cloud/files/'.$first.'/trash')->assertOk();
        $this->postJson('/api/cloud/files/'.$second.'/trash')->assertOk();

        // Both still pay rent while they sit there, which is the whole reason the button exists.
        $this->assertSame(256 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));

        $this->deleteJson('/api/cloud/trash')->assertOk()
            ->assertJsonPath('data.purged', 2)
            ->assertJsonPath('data.freed', 256 * 1024)
            ->assertJsonPath('data.stuck', 0)
            ->assertJsonPath('data.used_bytes', 0);

        $this->assertSame(0, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));
        $this->assertSame(
            [CloudFile::STATUS_PURGED, CloudFile::STATUS_PURGED],
            CloudFile::query()->orderBy('id')->pluck('status')->all(),
        );
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_emptying_the_trash_reports_the_files_the_disk_would_not_release(): void
    {
        $released = $this->upload('one.jpg', 240);
        $held = $this->upload('two.jpg', 16);
        $path = $this->lockerPath($held);

        $this->postJson('/api/cloud/files/'.$released.'/trash')->assertOk();
        $this->postJson('/api/cloud/files/'.$held.'/trash')->assertOk();

        $storage = $this->refuseDeletes($path);

        // Only the byte that actually left counts as given back, and the pass says how many
        // it could not take rather than reporting an emptied bin.
        $this->deleteJson('/api/v1/cloud/trash')->assertOk()
            ->assertJsonPath('data.purged', 1)
            ->assertJsonPath('data.freed', 240 * 1024)
            ->assertJsonPath('data.stuck', 1)
            ->assertJsonPath('data.used_bytes', 16 * 1024);

        $this->assertSame(
            [CloudFile::STATUS_PURGED, CloudFile::STATUS_TRASHED],
            CloudFile::query()->orderBy('id')->pluck('status')->all(),
        );
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(16 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));

        $audit = AuditLog::query()->where('action', 'cloud.trash_emptied')->latest('id')->first();
        $this->assertSame(1, (int) ($audit->metadata['stuck'] ?? 0));

        // The file is still in the bin, so emptying it again once the disk comes back finishes
        // the job rather than leaving a row the member can never get rid of.
        $storage->refuse = [];

        $this->deleteJson('/api/v1/cloud/trash')->assertOk()
            ->assertJsonPath('data.purged', 1)
            ->assertJsonPath('data.freed', 16 * 1024)
            ->assertJsonPath('data.stuck', 0)
            ->assertJsonPath('data.used_bytes', 0);

        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_a_delete_the_disk_would_not_honour_says_so_and_deletes_nothing(): void
    {
        $fileId = $this->upload('lease.pdf', 96);
        $storage = $this->refuseDeletes($this->lockerPath($fileId));

        // A refusal is a failure the member can retry, not a success with a number attached:
        // the row keeps counting, the bytes stay readable, and no purge is recorded.
        $this->deleteJson('/api/v1/cloud/files/'.$fileId)->assertStatus(503)
            ->assertJsonPath('error.code', 'service_unavailable')
            ->assertJsonPath('error.message', 'The storage service would not release this file. Nothing was deleted; try again.');

        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->find($fileId)->status);
        $this->assertNull(CloudFile::query()->find($fileId)->purged_at);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(96 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));
        $this->assertSame(0, AuditLog::query()->where('action', 'cloud.file_purged')->count());
        $this->getJson('/api/v1/cloud/files/'.$fileId.'/download')->assertOk();

        $storage->refuse = [];

        $this->deleteJson('/api/v1/cloud/files/'.$fileId)->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.freed_bytes', 96 * 1024);

        $this->assertSame(CloudFile::STATUS_PURGED, CloudFile::query()->find($fileId)->status);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->assertSame(0, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));
        $this->assertSame(1, AuditLog::query()->where('action', 'cloud.file_purged')->count());
    }

    public function test_a_folder_holds_files_and_deleting_it_loses_nothing(): void
    {
        $folder = (int) $this->postJson('/api/cloud/folders', ['name' => 'Contracts'])->assertCreated()->json('data.id');

        $fileId = (int) $this->upload('lease.pdf', 60);

        $this->patchJson('/api/cloud/files/'.$fileId, ['folder_id' => $folder, 'name' => 'lease 2026.pdf'])
            ->assertOk()
            ->assertJsonPath('data.folder_id', $folder)
            ->assertJsonPath('data.name', 'lease 2026.pdf');

        $this->getJson('/api/cloud/folders')->assertOk()
            ->assertJsonPath('data.0.files', 1);

        $this->deleteJson('/api/cloud/folders/'.$folder)->assertOk()
            ->assertJsonPath('data.files', 1);

        $this->getJson('/api/cloud/files?folder_id=null')->assertOk()
            ->assertJsonPath('data.0.id', $fileId);

        $this->assertSame(60 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));
    }

    public function test_quota_math_is_one_number_for_the_gauge_and_the_gate(): void
    {
        config(['atutu.cloud.free_gb' => 0, 'atutu.cloud.meter.chat' => true]);
        $this->fund(10000);

        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        // Chat history the member already has fills the space they just paid for, so the
        // locker budget is empty even though the locker itself is.
        $this->messageWithAttachment('chat/heavy.bin', 'heavy.bin', 'application/octet-stream', 1024);

        $response = $this->getJson('/api/cloud')->assertOk();

        $response->assertJsonPath('data.allowance_bytes', self::GB)
            ->assertJsonPath('data.used_bytes', 1024)
            ->assertJsonPath('data.sources.3.counted', true)
            ->assertJsonPath('data.sources.3.bytes', 1024)
            ->assertJsonPath('data.locker_budget_bytes', self::GB - 1024);

        $quota = app(CloudQuotaService::class);

        $this->assertTrue($quota->fits($this->user, self::GB - 2048));
        $this->assertFalse($quota->fits($this->user, self::GB));
    }

    public function test_the_versioned_api_carries_the_same_answers_in_its_envelope(): void
    {
        $this->getJson('/api/v1/cloud')->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.allowance_bytes', self::GB);

        config(['atutu.cloud.free_gb' => 0]);

        $refused = $this->postJson('/api/v1/cloud/files', ['file' => $this->bytes('clip.mp4', 400)])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'validation_error');

        $this->assertStringContainsString(
            'Buying 1 GB costs 6,000 ATT a month.',
            (string) $refused->json('error.details.cloud.0'),
        );
    }

    public function test_the_launcher_tile_reports_the_locker_in_bytes(): void
    {
        $registry = app(ManifestRegistry::class);
        $manifest = $registry->find('cloud-storage');

        $this->assertNotNull($manifest, 'The locker has no launcher tile.');
        $this->assertArrayHasKey($manifest->icon(), MiniAppIconSet::all());

        // The tile line is the allowance a member can act on before opening the app.
        $this->assertSame('0 B of 1.00 GB used', $manifest->statusFor($this->user)['label']);

        $this->upload('clip.mp4', 20 * 1024);
        $this->assertSame('20.0 MB of 1.00 GB used', $manifest->statusFor($this->user)['label']);

        // Over the allowance the tile states the shortfall, not the total it holds.
        config(['atutu.cloud.free_gb' => 0]);
        $over = $manifest->statusFor($this->user);
        $this->assertSame(StatusTone::WARNING, $over['tone']);
        $this->assertSame('20.0 MB over allowance', $over['label']);

        // A purchase moves the same tile line back to a reading the member can plan on.
        $this->fund(20000);
        $this->postJson('/api/cloud/purchase', ['gigabytes' => 2])->assertCreated();
        $this->assertStringContainsString('of 2.00 GB used', $manifest->statusFor($this->user)['label']);

        // Every notice the service sends has a declared place to land.
        $this->assertSame('cloud-storage', $registry->link('cloud-storage.home')?->screen);
    }

    public function test_a_member_stops_and_restarts_a_window_from_the_app(): void
    {
        $this->fund(20000);
        $this->postJson('/api/v1/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        $id = (int) CloudSubscription::query()->sole()->id;

        $this->postJson('/api/v1/cloud/cancel', ['cloud_subscription_id' => $id])
            ->assertOk()
            ->assertJsonPath('data.auto_renew', false);

        $this->assertNotNull(CloudSubscription::query()->sole()->cancelled_at);

        // Cancelling stops the billing; it does not take the disk away mid-period.
        $this->getJson('/api/cloud')->assertOk()->assertJsonPath('data.purchased_gb', 1);

        $this->postJson('/api/v1/cloud/auto-renew', ['cloud_subscription_id' => $id, 'auto_renew' => true])
            ->assertOk()
            ->assertJsonPath('data.auto_renew', true)
            ->assertJsonPath('data.cancelled_at', null);

        // Another member's window reads as missing rather than as forbidden: confirming
        // that an id exists would itself be a leak, and nothing legitimate needs it.
        $foreign = CloudSubscription::query()->create([
            'user_id' => User::factory()->create()->id,
            'gigabytes' => 1,
            'status' => CloudSubscription::STATUS_ACTIVE,
        ]);

        $this->postJson('/api/v1/cloud/cancel', ['cloud_subscription_id' => (int) $foreign->id])->assertNotFound();
        $this->assertNull(CloudSubscription::query()->find($foreign->id)->cancelled_at);
    }

    public function test_a_pack_sells_its_own_gigabytes_at_its_own_price(): void
    {
        $plan = CloudPlan::query()->create([
            'slug' => 'bundle-5gb',
            'name' => 'Bundle 5 GB',
            'gigabytes' => 5,
            'price_monthly' => 25000,
            'is_active' => true,
            'is_public' => true,
        ]);

        $this->fund(30000);

        $this->postJson('/api/v1/cloud/purchase', ['cloud_plan_id' => (int) $plan->id])
            ->assertCreated()
            ->assertJsonPath('data.gigabytes', 5)
            ->assertJsonPath('data.price_paid', 25000)
            ->assertJsonPath('data.allowance_bytes', 6 * self::GB);

        $this->assertSame(5000, $this->balance());

        // A pack with no yearly price is not sold yearly, and says so rather than charging
        // the monthly figure for twelve months.
        $this->postJson('/api/v1/cloud/purchase', ['cloud_plan_id' => (int) $plan->id, 'billing_cycle' => 'yearly'])
            ->assertStatus(422);

        $this->assertSame(1, CloudSubscription::query()->count());
        $this->assertSame(5000, $this->balance());
    }

    public function test_the_lockers_own_ceilings_refuse_with_a_reason_a_member_can_act_on(): void
    {
        config(['atutu.cloud.max_file_bytes' => 1048576, 'atutu.cloud.max_files' => 2]);

        // The size ceiling is the rule the upload route carries, so the refusal is phrased
        // in the unit a member can picture rather than in kilobytes.
        $this->uploadResponse('clip.mp4', 2048)->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'One file may be up to 1.0 MB.');

        $this->upload('a.pdf', 10);
        $this->upload('b.pdf', 10);

        $this->uploadResponse('c.pdf', 10)->assertStatus(422)
            ->assertJsonPath(
                'errors.cloud.0',
                'Your locker holds 2 files. Empty the trash or remove some to add another.',
            );

        // Neither refusal left a byte on the disk, and the count is the count of the two
        // that were accepted.
        $this->assertSame(2, CloudFile::query()->count());
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_a_preview_streams_inline_and_a_download_names_the_file(): void
    {
        $id = $this->upload('photo.jpg', 64);

        $this->get('/api/v1/cloud/files/'.$id.'/download')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="photo.jpg"');

        // A disk that can mint its own URL is handed the seek, so a clip does not hold a
        // PHP worker for its length. `Storage::fake` is exactly such a disk — a real local
        // one cannot sign, which is the next case.
        $this->getJson('/api/v1/cloud/files/'.$id.'/preview')->assertRedirect();

        Storage::disk('local')->buildTemporaryUrlsUsing(function (): string {
            throw new \RuntimeException('This driver does not support creating temporary URLs.');
        });

        // With no URL to point at, the locker streams the bytes itself. The disposition is
        // inline so a browser renders the frame instead of saving it, and it names the file
        // the member chose rather than the storage key behind it.
        $this->get('/api/v1/cloud/files/'.$id.'/preview')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename="photo.jpg"');

        // Both reads were counted, because a locker that cannot say what was opened
        // cannot explain itself to its owner.
        $this->assertSame(3, (int) CloudFile::query()->find($id)->access_count);
        $this->assertNotNull(CloudFile::query()->find($id)->last_access_at);

        // A name in a script a header may not hold raw travels as `filename*`, beside an
        // ASCII fallback for a reader that only understands that one.
        $burmese = $this->upload('ဓာတ်ပုံ.jpg', 32);
        $header = (string) $this->get('/api/v1/cloud/files/'.$burmese.'/download')
            ->assertOk()
            ->headers->get('Content-Disposition');

        $this->assertStringStartsWith('attachment; filename="', $header);
        $this->assertStringContainsString("filename*=UTF-8''".rawurlencode('ဓာတ်ပုံ.jpg'), $header);
        $this->assertStringNotContainsString('ဓာတ်ပုံ', $header);
    }

    public function test_a_folder_answers_the_same_shape_wherever_it_is_read(): void
    {
        $folderId = (int) $this->postJson('/api/v1/cloud/folders', ['name' => 'Receipts'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Receipts')
            ->json('data.id');

        $fileId = $this->upload('a.pdf', 10);
        $this->patchJson('/api/v1/cloud/files/'.$fileId, ['folder_id' => $folderId])->assertOk();

        // The tree, the create answer and the rename answer all carry the count and the
        // bytes, so a screen that adds a node does not draw an empty folder.
        $this->getJson('/api/v1/cloud/folders')->assertOk()
            ->assertJsonPath('data.0.files', 1)
            ->assertJsonPath('data.0.bytes', 10 * 1024);

        $this->patchJson('/api/v1/cloud/folders/'.$folderId, ['name' => 'Scanned receipts'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Scanned receipts')
            ->assertJsonPath('data.files', 1);

        // The same name in the same place is a counter, not an error.
        $second = (int) $this->postJson('/api/v1/cloud/folders', ['name' => 'Scanned receipts'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Scanned receipts (2)')
            ->json('data.id');

        // A real move carries the folder under another one, and the answer says so.
        $this->patchJson('/api/v1/cloud/folders/'.$second, ['parent_id' => $folderId])
            ->assertOk()
            ->assertJsonPath('data.parent_id', $folderId);

        // A folder cannot be moved inside itself — the one shape of a locker that would
        // stop being listable at all — and a parent the member does not own is not there
        // to choose.
        $this->patchJson('/api/v1/cloud/folders/'.$folderId, ['parent_id' => $folderId])
            ->assertStatus(422)
            ->assertJsonPath('error.details.parent_id.0', 'A folder cannot be moved inside itself.');

        $this->patchJson('/api/v1/cloud/folders/'.$folderId, ['parent_id' => 999999])
            ->assertStatus(422);
    }

    public function test_a_deleted_members_locker_is_reported_and_left_alone(): void
    {
        $this->fund(10000);
        $folderId = (int) $this->postJson('/api/cloud/folders', ['name' => 'Final'])->assertCreated()->json('data.id');
        $fileId = $this->upload('last.jpg', 128);
        $this->patchJson('/api/cloud/files/'.$fileId, ['folder_id' => $folderId])->assertOk();
        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        $this->user->forceFill(['deleted_at' => now()->subDays(60)])->save();

        $this->assertSame(0, Artisan::call('cloud:reclaim'));
        $report = trim(Artisan::output());

        $this->assertStringContainsString('member '.$this->user->id.' deleted', $report);
        $this->assertStringContainsString(CloudBytes::format(128 * 1024).' held', $report);
        $this->assertStringContainsString('1 window(s) still paying', $report);
        $this->assertStringContainsString('Nothing was deleted', $report);

        // A report is not a deletion. Until an operator reads it and asks for the bytes
        // back, a member's locker is exactly as they left it — even with no one left to
        // read it, because that is a decision, not a schedule.
        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->find($fileId)->status);
        $this->assertSame(1, CloudFolder::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(0, AuditLog::query()->where('action', 'cloud.reclaimed')->count());
    }

    public function test_a_reclaim_pass_takes_back_the_bytes_a_deleted_member_held(): void
    {
        $this->fund(10000);
        $folderId = (int) $this->postJson('/api/cloud/folders', ['name' => 'Final'])->assertCreated()->json('data.id');
        $fileId = $this->upload('last.jpg', 128);
        $this->patchJson('/api/cloud/files/'.$fileId, ['folder_id' => $folderId])->assertOk();
        $this->postJson('/api/cloud/purchase', ['gigabytes' => 1])->assertCreated();

        $this->user->forceFill(['deleted_at' => now()->subDays(60)])->save();

        $this->assertSame(0, Artisan::call('cloud:reclaim', ['--purge' => true]));
        $report = trim(Artisan::output());

        // The rows survive as purged, the way every removal here does, so the record of
        // what was held outlives the member who held it.
        $row = CloudFile::query()->find($fileId);
        $this->assertSame(CloudFile::STATUS_PURGED, $row->status);
        $this->assertNotNull($row->purged_at);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->assertSame(0, CloudFolder::query()->count());
        $this->assertSame(0, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));

        $audit = AuditLog::query()->where('action', 'cloud.reclaimed')->first();
        $this->assertNotNull($audit);
        $this->assertSame(128 * 1024, (int) $audit->metadata['bytes']);
        $this->assertSame(1, (int) $audit->metadata['still_paid']);
        $this->assertStringContainsString(CloudBytes::format(128 * 1024), $report);

        // Money is not this command's to move: the window it paid for is still running,
        // and refunding it stays a decision a named admin takes in the console.
        $this->assertStringContainsString('refund them from the console', $report);
        $this->assertSame(CloudSubscription::STATUS_ACTIVE, CloudSubscription::query()->first()->status);
        $this->assertSame(1, CloudSubscription::query()->current()->count());
    }

    public function test_the_reclaim_pass_waits_for_the_deletion_to_settle(): void
    {
        $this->upload('fresh.jpg', 64);

        $this->user->forceFill(['deleted_at' => now()->subDays(3)])->save();

        $this->assertSame(0, Artisan::call('cloud:reclaim'));
        $this->assertSame('No deleted account holds a locker.', trim(Artisan::output()));
        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->first()->status);

        // Naming the member is the way past the wait, and it is still only a deleted
        // account this reaches: a living member's locker is not reclaimable by anyone.
        $this->assertSame(0, Artisan::call('cloud:reclaim', ['--user' => $this->user->id, '--purge' => true]));
        $this->assertSame(CloudFile::STATUS_PURGED, CloudFile::query()->first()->status);
    }

    public function test_a_disk_that_refuses_the_delete_leaves_the_row_for_the_next_pass(): void
    {
        $fileId = $this->upload('held.jpg', 96);
        $this->refuseDeletes($this->lockerPath($fileId));

        $this->user->forceFill(['deleted_at' => now()->subDays(60)])->save();

        $this->assertSame(0, Artisan::call('cloud:reclaim', ['--purge' => true]));

        $this->assertStringContainsString('1 file(s) the disk would not release', trim(Artisan::output()));

        // The row keeps counting, so the next pass tries again and no operator is told a
        // byte that is still on the disk came back.
        $this->assertSame(CloudFile::STATUS_ACTIVE, CloudFile::query()->find($fileId)->status);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(96 * 1024, (int) CloudUsage::query()->where('user_id', $this->user->id)->value('locker_bytes'));
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function uploadResponse(string $name, int $kb)
    {
        return $this->postJson('/api/cloud/files', ['file' => $this->bytes($name, $kb)]);
    }

    private function upload(string $name, int $kb): int
    {
        return (int) $this->uploadResponse($name, $kb)->assertCreated()->json('data.id');
    }

    private function bytes(string $name, int $kb): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, str_repeat('a', $kb * 1024));
    }

    private function messageWithAttachment(string $path, string $name, string $mime, int $bytes): Message
    {
        Storage::disk('local')->put($path, str_repeat('a', $bytes));

        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'created_by' => $this->user->id,
        ]);

        $conversation->participants()->attach($this->user->id, ['role' => Conversation::ROLE_OWNER]);

        return Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $this->user->id,
            'type' => 'image',
            'body' => '',
            'attachment_path' => $path,
            'attachment_name' => $name,
            'attachment_mime' => $mime,
            'attachment_size' => $bytes,
        ]);
    }

    private function lockerPath(?int $fileId = null): string
    {
        $query = CloudFile::query()->where('user_id', $this->user->id);

        return (string) ($fileId === null ? $query->orderBy('id')->value('path') : $query->whereKey($fileId)->value('path'));
    }

    /**
     * A disk that will not release the named paths.
     *
     * The refusal is tested against the real service and the real fake disk rather than a
     * mocked return value, so what a pass does with `delete() === false` is what an object
     * store that is having a bad hour would do to it.
     */
    private function refuseDeletes(string ...$paths): CloudStorage
    {
        $storage = new class extends CloudStorage {
            /** @var list<string> */
            public array $refuse = [];

            public function delete(?string $path): bool
            {
                return in_array($path, $this->refuse, true) ? false : parent::delete($path);
            }
        };

        $storage->refuse = array_values($paths);
        $this->instance(CloudStorage::class, $storage);

        return $storage;
    }

    private function fund(int $amount): void
    {
        app(WalletService::class)->credit($this->user, $amount, WalletTransaction::REASON_TOPUP, null, 'Top up');
    }

    private function balance(): int
    {
        return (int) Wallet::query()->where('user_id', $this->user->id)->value('balance');
    }

    /**
     * The member's own side of the ledger: a debit is one line of theirs, whatever the
     * matching credit line looks like on the receiving wallet.
     */
    private function charges(string $reason): Builder
    {
        return WalletTransaction::query()
            ->where('user_id', $this->user->id)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->where('reason', $reason);
    }
}
