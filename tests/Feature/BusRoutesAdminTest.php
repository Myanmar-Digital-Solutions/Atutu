<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class BusRoutesAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    private function busRoute(array $attributes = []): BusRoute
    {
        return BusRoute::query()->create(array_merge([
            'line_number' => '1',
            'origin' => 'Sule',
            'destination' => 'Hlaing',
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    private function csv(string ...$lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('routes.csv', implode("\n", $lines)."\n");
    }

    public function test_admin_page_filters_and_summarises_routes(): void
    {
        $this->busRoute([
            'line_number' => '7',
            'origin' => 'Alpha Market',
            'destination' => 'Bravo Terminal',
            'fare' => 600,
            'stops' => ['Alpha Market', 'Bravo Terminal'],
            'position' => 1,
        ]);
        $hidden = $this->busRoute([
            'line_number' => '8',
            'origin' => 'Charlie Point',
            'destination' => 'Delta End',
            'position' => 2,
            'is_active' => false,
        ]);

        $this->get(route('admin.miniapps.bus-routes'))
            ->assertOk()
            ->assertSee('With details')
            ->assertSee('Alpha Market');

        $this->get(route('admin.miniapps.bus-routes', ['q' => '8']))
            ->assertOk()
            ->assertSee('Charlie Point')
            ->assertDontSee('Alpha Market');

        $this->get(route('admin.miniapps.bus-routes', ['state' => 'hidden']))
            ->assertOk()
            ->assertSee($hidden->destination);

        $this->get(route('admin.miniapps.bus-routes', ['sort' => 'line']))
            ->assertOk();

        $this->get(route('admin.miniapps.bus-routes', ['edit' => $hidden->id]))
            ->assertOk()
            ->assertSee('Edit bus route');
    }

    public function test_store_assigns_the_next_position_and_rejects_duplicates(): void
    {
        $this->busRoute(['position' => 4]);

        $this->post(route('admin.miniapps.bus-routes.store'), [
            'line_number' => ' 9 ',
            'origin' => '  Insein   Market ',
            'destination' => 'Sule',
            'fare' => 300,
            'service_start' => '05:30',
            'service_end' => '21:00',
            'stops' => "Insein Market\nSule",
            'notes' => '  Express  ',
        ])->assertRedirect(route('admin.miniapps.bus-routes'));

        $route = BusRoute::query()->where('line_number', '9')->firstOrFail();

        $this->assertSame('Insein Market', $route->origin);
        $this->assertSame(5, $route->position);
        $this->assertTrue($route->is_active);
        $this->assertSame(300, $route->fare);
        $this->assertSame(['Insein Market', 'Sule'], $route->stops);
        $this->assertSame('Express', $route->notes);

        $this->post(route('admin.miniapps.bus-routes.store'), [
            'line_number' => '9',
            'origin' => 'Insein Market',
            'destination' => 'Sule',
        ])->assertSessionHasErrors('line_number');

        $this->assertSame(2, BusRoute::query()->count());
    }

    public function test_export_streams_the_current_filter(): void
    {
        $this->busRoute([
            'line_number' => '7',
            'stops' => ['A', 'Market', 'B'],
            'fare' => 600,
            'service_start' => '05:00',
            'service_end' => '21:00',
        ]);
        $this->busRoute([
            'line_number' => '8',
            'origin' => 'C',
            'destination' => 'D',
            'position' => 2,
        ]);

        $response = $this->get(route('admin.miniapps.bus-routes.export', ['q' => '7']));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $body = $response->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim($body))));

        $this->assertStringContainsString('Line number', $lines[0]);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('A | Market | B', $lines[1]);
        $this->assertStringNotContainsString('"8"', $lines[1]);
    }

    public function test_import_creates_and_updates_routes_from_aliased_headers(): void
    {
        $existing = $this->busRoute([
            'line_number' => '7',
            'origin' => 'A',
            'destination' => 'B',
            'fare' => 300,
            'position' => 3,
        ]);

        $file = $this->csv(
            'Line,From,To,Fare,Start time,End time,Stops,Notes,Visibility',
            '7,A,B,600,5:00,21:30,A | Market | B,Evening only,Active',
            '9,C,D,300,06:15,20:45,C;E;D,,Hidden',
        );

        $this->post(route('admin.miniapps.bus-routes.import'), ['file' => $file])
            ->assertRedirect(route('admin.miniapps.bus-routes'))
            ->assertSessionHas('status');

        $existing->refresh();

        $this->assertSame(600, $existing->fare);
        $this->assertSame('05:00', $existing->service_start);
        $this->assertSame('21:30', $existing->service_end);
        $this->assertSame(['A', 'Market', 'B'], $existing->stops);
        $this->assertSame('Evening only', $existing->notes);
        $this->assertSame(3, $existing->position);

        $created = BusRoute::query()->where('line_number', '9')->firstOrFail();

        $this->assertSame(['C', 'E', 'D'], $created->stops);
        $this->assertFalse($created->is_active);
        $this->assertSame(4, $created->position);
        $this->assertSame(2, BusRoute::query()->count());
    }

    public function test_import_is_atomic_and_reports_row_errors(): void
    {
        $this->busRoute(['line_number' => '7']);

        $file = $this->csv(
            'line_number,origin,destination,fare,service_start',
            '7,Sule,Hlaing,600,05:00',
            '8,A,B,not-a-number,25:99',
            '9,C,D,300,06:00',
        );

        $this->post(route('admin.miniapps.bus-routes.import'), ['file' => $file])
            ->assertSessionHasErrors('file');

        $this->assertSame(1, BusRoute::query()->count());
        $this->assertNull(BusRoute::query()->where('line_number', '7')->value('fare'));
        $this->assertNull(BusRoute::query()->where('line_number', '9')->first());
    }

    public function test_import_rejects_duplicate_rows_and_missing_headers(): void
    {
        $duplicate = $this->csv(
            'line_number,origin,destination',
            '10,A,B',
            '10,A,B',
        );

        $this->post(route('admin.miniapps.bus-routes.import'), ['file' => $duplicate])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, BusRoute::query()->count());

        $missing = $this->csv('line_number,origin', '10,A');

        \Illuminate\Support\Facades\Cache::flush();

        $this->post(route('admin.miniapps.bus-routes.import'), ['file' => $missing])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, BusRoute::query()->count());
    }

    public function test_import_rejects_non_csv_uploads(): void
    {
        $this->post(route('admin.miniapps.bus-routes.import'), [
            'file' => UploadedFile::fake()->create('routes.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('file');
    }

    public function test_non_admins_cannot_reach_the_console(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.miniapps.bus-routes'))->assertForbidden();
        $this->get(route('admin.miniapps.bus-routes.export'))->assertForbidden();
        $this->post(route('admin.miniapps.bus-routes.import'), [
            'file' => $this->csv('line_number,origin,destination', '1,A,B'),
        ])->assertForbidden();
    }
}
