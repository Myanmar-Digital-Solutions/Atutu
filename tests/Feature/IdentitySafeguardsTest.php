<?php

namespace Tests\Feature;

use App\Modules\Security\Support\BlindIndexGuard;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class IdentitySafeguardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guard_passes_when_the_key_matches(): void
    {
        User::factory()->create(['phone' => '+959111222333']);

        $this->assertNull(BlindIndexGuard::problem());
    }

    public function test_guard_detects_a_rotated_key(): void
    {
        User::factory()->create(['phone' => '+959111222333']);

        config(['atutu.blind_index_key' => 'a-different-key']);

        $this->assertNotNull(BlindIndexGuard::problem());
    }

    public function test_check_command_fails_after_key_rotation(): void
    {
        User::factory()->create(['phone' => '+959111222333']);

        config(['atutu.blind_index_key' => 'a-different-key']);

        $this->artisan('identity:check-key')->assertFailed();
    }

    public function test_reindex_rewrites_indexes_for_a_rotated_key(): void
    {
        User::factory()->create(['phone' => '+959111222333', 'name' => 'Daw Mya']);

        config(['atutu.blind_index_key' => 'a-different-key']);

        $this->artisan('identity:reindex')->assertSuccessful();
        $this->artisan('identity:check-key')->assertSuccessful();

        $user = User::query()->firstOrFail();
        $this->assertSame('+959111222333', $user->phone);
        $this->assertSame('Daw Mya', $user->name);
    }

    public function test_reindex_dry_run_does_not_write(): void
    {
        User::factory()->create(['phone' => '+959111222333']);

        config(['atutu.blind_index_key' => 'a-different-key']);

        $this->artisan('identity:reindex', ['--dry-run' => true])->assertSuccessful();
        $this->artisan('identity:check-key')->assertFailed();
    }

    public function test_export_writes_member_data_as_json(): void
    {
        $user = User::factory()->create(['phone' => '+959444555666', 'name' => 'Ko Aung']);

        $exitCode = Artisan::call('data:export', ['user' => $user->id]);

        $this->assertSame(0, $exitCode);

        $payload = json_decode(Artisan::output(), true);

        $this->assertIsArray($payload);
        $this->assertSame($user->id, $payload['user']['id']);
        $this->assertSame('+959444555666', $payload['user']['phone']);
        $this->assertSame('Ko Aung', $payload['user']['name']);
        $this->assertArrayNotHasKey('password', $payload['user']);
        $this->assertArrayNotHasKey('wallet_pin_hash', $payload['user']);
    }

    public function test_export_can_target_a_file(): void
    {
        $user = User::factory()->create(['phone' => '+959777888999']);
        $path = storage_path('app/export-test-'.uniqid().'.json');

        try {
            $this->artisan('data:export', ['user' => $user->phone, '--path' => $path])->assertSuccessful();

            $this->assertFileExists($path);

            $payload = json_decode((string) file_get_contents($path), true);
            $this->assertSame($user->id, $payload['user']['id']);
        } finally {
            @unlink($path);
        }
    }
}
