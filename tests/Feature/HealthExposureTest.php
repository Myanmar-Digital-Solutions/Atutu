<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HealthExposureTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_probe_hides_operator_diagnostics(): void
    {
        config(['app.env' => 'production']);

        $response = $this->getJson('/api/health')->assertOk()->json();

        $this->assertArrayNotHasKey('environment', $response);
        $this->assertArrayNotHasKey('details', $response);
        $this->assertArrayNotHasKey('name', $response);
        $this->assertSame('ok', $response['status']);
        $this->assertTrue($response['checks']['database']);
    }

    public function test_admin_probe_in_production_still_sees_diagnostics(): void
    {
        config(['app.env' => 'production']);

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('environment', 'production')
            ->assertJsonStructure(['details' => ['failed_jobs', 'scheduler_last_seen_at']]);
    }

    public function test_member_probe_in_production_stays_minimal(): void
    {
        config(['app.env' => 'production']);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonMissingPath('details');
    }

    public function test_non_production_probe_keeps_diagnostics(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('environment', 'testing')
            ->assertJsonStructure(['details' => ['failed_jobs', 'scheduler_last_seen_at']]);
    }
}
