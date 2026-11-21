<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\BusRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusStopImportTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'ybs-snapshot-');
    }

    protected function tearDown(): void
    {
        if (is_string($this->path) && is_file($this->path)) {
            unlink($this->path);
        }

        parent::tearDown();
    }

    /**
     * @param  list<string>  $names
     */
    private function writeSnapshot(array $names, string $line = '1'): void
    {
        $stops = [];

        foreach ($names as $index => $name) {
            $stop = ['name' => $name];

            if ($index === 0) {
                $stop += ['road' => 'Road One', 'township' => 'Town', 'lat' => 16.5, 'lng' => 96.2];
            }

            if ($index === count($names) - 1) {
                $stop += ['name_en' => 'Terminal'];
            }

            $stops[] = $stop;
        }

        file_put_contents($this->path, json_encode([
            'meta' => ['source' => 'test source'],
            'stops' => $stops,
            'routes' => [[
                'line_number' => $line,
                'origin' => 'Alpha',
                'destination' => 'Bravo',
                'stops' => array_keys($stops),
            ]],
        ], JSON_UNESCAPED_UNICODE));
    }

    private function route(array $attributes = []): BusRoute
    {
        return BusRoute::query()->create(array_merge([
            'line_number' => '1',
            'origin' => 'Alpha',
            'destination' => 'Bravo',
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    public function test_import_fills_stops_and_details_for_matching_routes(): void
    {
        $route = $this->route();
        $untouched = $this->route([
            'line_number' => '2',
            'origin' => 'Other',
            'destination' => 'End',
            'position' => 1,
        ]);

        $this->writeSnapshot(['Alpha', 'Middle', 'Bravo']);

        $this->artisan('ybs:import-stops', ['--path' => $this->path])
            ->expectsOutputToContain('Updated 1 route')
            ->assertSuccessful();

        $route->refresh();

        $this->assertSame(['Alpha', 'Middle', 'Bravo'], $route->stops);
        $this->assertSame([
            ['name' => 'Alpha', 'road' => 'Road One', 'township' => 'Town', 'lat' => 16.5, 'lng' => 96.2],
            ['name' => 'Middle'],
            ['name' => 'Bravo', 'name_en' => 'Terminal'],
        ], $route->stopDetails());

        $this->assertNull($untouched->fresh()->stop_details);
        $this->assertNull($untouched->fresh()->stops);
    }

    public function test_existing_details_are_only_replaced_with_force(): void
    {
        $route = $this->route();

        $this->writeSnapshot(['Alpha', 'Bravo']);
        $this->artisan('ybs:import-stops', ['--path' => $this->path])->assertSuccessful();

        $this->writeSnapshot(['Alpha', 'Changed', 'Bravo']);

        $this->artisan('ybs:import-stops', ['--path' => $this->path])
            ->expectsOutputToContain('skipped 1')
            ->assertSuccessful();

        $this->assertSame(['Alpha', 'Bravo'], $route->fresh()->stops);

        $this->artisan('ybs:import-stops', ['--path' => $this->path, '--force' => true])
            ->assertSuccessful();

        $this->assertSame(['Alpha', 'Changed', 'Bravo'], $route->fresh()->stops);
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $route = $this->route();

        $this->writeSnapshot(['Alpha', 'Bravo']);

        $this->artisan('ybs:import-stops', ['--path' => $this->path, '--dry-run' => true])
            ->expectsOutputToContain('Would update 1 route')
            ->assertSuccessful();

        $this->assertNull($route->fresh()->stops);
        $this->assertNull($route->fresh()->stop_details);
    }

    public function test_missing_snapshot_fails_cleanly(): void
    {
        $this->artisan('ybs:import-stops', ['--path' => $this->path.'-missing'])
            ->expectsOutputToContain('Snapshot not found')
            ->assertFailed();
    }
}
