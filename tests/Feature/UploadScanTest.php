<?php

namespace Tests\Feature;

use App\Modules\Shared\Uploads\MediaScanService;
use App\Modules\Shared\Uploads\Models\MediaScan;
use App\Modules\Shared\Uploads\Scanning\ClamAvScanner;
use App\Modules\Shared\Uploads\Scanning\MalwareScanner;
use App\Modules\Shared\Uploads\Scanning\ScanResult;
use App\Modules\Shared\Uploads\UploadValidator;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UploadScanTest extends TestCase
{
    use RefreshDatabase;

    private function enableScan(): void
    {
        config()->set('atutu.uploads.scan.enabled', true);
        config()->set('atutu.uploads.scan.driver', 'fake');
    }

    private function fakeScanner(string $status = 'clean', ?string $signature = null): MalwareScanner
    {
        $scanner = new class($status, $signature) implements MalwareScanner
        {
            public function __construct(public string $status, public ?string $signature) {}

            public function scan(string $absolutePath): ScanResult
            {
                return match ($this->status) {
                    'infected' => ScanResult::infected($this->signature ?? 'Eicar-Test-Signature'),
                    'error' => ScanResult::error('engine unavailable'),
                    default => ScanResult::clean(),
                };
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        $this->app->instance(MalwareScanner::class, $scanner);

        return $scanner;
    }

    public function test_a_clean_upload_is_scanned_and_kept(): void
    {
        Storage::fake('local');
        $this->enableScan();
        $this->fakeScanner('clean');
        Storage::disk('local')->put('media/photo.jpg', 'fake-image-bytes');

        $scan = app(MediaScanService::class)->queueScan('local', 'media/photo.jpg');

        $this->assertNotNull($scan);
        $this->assertSame(MediaScan::STATUS_CLEAN, $scan->fresh()->status);
        $this->assertSame('fake', $scan->fresh()->scanner);
        Storage::disk('local')->assertExists('media/photo.jpg');
    }

    public function test_an_infected_upload_is_quarantined_and_admins_are_notified(): void
    {
        Storage::fake('local');
        $this->enableScan();
        $this->fakeScanner('infected', 'Eicar-Test-Signature');
        $admin = User::factory()->admin()->create();
        Storage::disk('local')->put('media/virus.jpg', 'infected-bytes');

        $scan = app(MediaScanService::class)->queueScan('local', 'media/virus.jpg');

        $fresh = $scan->fresh();
        $this->assertSame(MediaScan::STATUS_INFECTED, $fresh->status);
        $this->assertSame('Eicar-Test-Signature', $fresh->signature);

        // The infected file is removed from the media disk.
        Storage::disk('local')->assertMissing('media/virus.jpg');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $admin->id,
            'type' => 'media.infected',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'media.infected',
        ]);
    }

    public function test_scanning_is_disabled_by_default(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('media/photo.jpg', 'bytes');

        $scan = app(MediaScanService::class)->queueScan('local', 'media/photo.jpg');

        $this->assertNull($scan);
        $this->assertSame(0, MediaScan::query()->count());
        Storage::disk('local')->assertExists('media/photo.jpg');
    }

    public function test_a_scanner_error_keeps_the_file_and_is_recoverable(): void
    {
        Storage::fake('local');
        $this->enableScan();
        $scanner = $this->fakeScanner('error');
        Storage::disk('local')->put('media/photo.jpg', 'bytes');

        $scan = app(MediaScanService::class)->queueScan('local', 'media/photo.jpg');

        $this->assertSame(MediaScan::STATUS_ERROR, $scan->fresh()->status);
        Storage::disk('local')->assertExists('media/photo.jpg');

        // The engine comes back and the relay recovers the errored scan.
        $scanner->status = 'clean';
        $this->artisan('media:scan-pending')->assertExitCode(0);

        $this->assertSame(MediaScan::STATUS_CLEAN, $scan->fresh()->status);
    }

    public function test_queue_scan_is_idempotent_per_disk_and_path(): void
    {
        Storage::fake('local');
        $this->enableScan();
        $this->fakeScanner('clean');
        Storage::disk('local')->put('media/photo.jpg', 'bytes');

        $service = app(MediaScanService::class);
        $first = $service->queueScan('local', 'media/photo.jpg');
        $second = $service->queueScan('local', 'media/photo.jpg');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, MediaScan::query()->count());
    }

    public function test_an_avatar_upload_queues_a_scan_when_enabled(): void
    {
        Storage::fake('local');
        $this->enableScan();
        $this->fakeScanner('clean');
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('me.jpg'),
        ])->assertOk();

        $stored = (string) $user->fresh()->avatar_url;

        $this->assertDatabaseHas('media_scans', [
            'disk' => 'local',
            'path' => $stored,
            'status' => MediaScan::STATUS_CLEAN,
        ]);
        Storage::disk('local')->assertExists($stored);
    }

    public function test_an_infected_avatar_is_quarantined(): void
    {
        Storage::fake('local');
        $this->enableScan();
        $this->fakeScanner('infected', 'Eicar-Test-Signature');
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->image('me.jpg'),
        ])->assertOk();

        $stored = (string) $user->fresh()->avatar_url;

        $this->assertDatabaseHas('media_scans', [
            'disk' => 'local',
            'path' => $stored,
            'status' => MediaScan::STATUS_INFECTED,
        ]);
        Storage::disk('local')->assertMissing($stored);
    }

    public function test_central_validation_accepts_images_and_rejects_other_mimes(): void
    {
        $validator = app(UploadValidator::class);

        $this->assertTrue($validator->isValid(UploadedFile::fake()->image('photo.jpg'), 'image'));
        $this->assertFalse($validator->isValid(
            UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'),
            'image',
        ));
    }

    public function test_central_validation_enforces_size(): void
    {
        $validator = app(UploadValidator::class);

        $small = UploadedFile::fake()->create('ok.jpg', 100, 'image/jpeg');
        $large = UploadedFile::fake()->create('big.jpg', 20480, 'image/jpeg');

        $this->assertTrue($validator->isValid($small, 'image', 10240));
        $this->assertFalse($validator->isValid($large, 'image', 10240));
    }

    public function test_clamav_fails_safe_when_the_daemon_is_unreachable(): void
    {
        $path = sys_get_temp_dir().'/atutu-clamav-'.uniqid().'.txt';
        file_put_contents($path, 'scan me');

        try {
            $scanner = new ClamAvScanner(socket: '/nonexistent/atutu-clamav.sock', timeout: 1);
            $result = $scanner->scan($path);

            // An unreachable engine must never report a silent "clean".
            $this->assertFalse($result->isClean());
            $this->assertSame(ScanResult::ERROR, $result->status);
        } finally {
            @unlink($path);
        }
    }
}
