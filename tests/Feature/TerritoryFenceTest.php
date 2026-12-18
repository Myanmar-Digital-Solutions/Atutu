<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Models\TerritoryBoundary;
use App\Modules\Territory\Models\TerritoryBusinessLink;
use App\Modules\Territory\Models\TerritoryChangeRequest;
use App\Modules\Territory\Services\TerritoryBoundaryService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The fence, and the door it opens onto.
 *
 * A representative's authority is only real if something can say "this point is not
 * in your ground" — and that saying is only fair if the person refused is told why and
 * given a way to argue. So these tests walk the whole length of it: a ring decides
 * containment, an outline an operator drew outranks the snapshot that would overwrite
 * it, a refusal becomes a queue row carrying its reason, and a decision either lands
 * the change or waits for the second click a removal needs.
 */
class TerritoryFenceTest extends TestCase
{
    use RefreshDatabase;

    /** A rough square around Hmawbi: 16.6–17.0 N, 96.0–96.4 E. */
    private const RING = [
        [96.0, 16.6],
        [96.4, 16.6],
        [96.4, 17.0],
        [96.0, 17.0],
    ];

    private function region(string $name = 'Yangon Region'): GeoDivision
    {
        return GeoDivision::query()->create([
            'level' => GeoDivision::LEVEL_REGION,
            'kind' => 'region',
            'name' => $name,
            'slug' => 'geo-'.strtolower(str_replace(' ', '-', $name)),
        ]);
    }

    private function township(GeoDivision $parent, string $name = 'Hmawbi Township'): GeoDivision
    {
        return GeoDivision::query()->create([
            'level' => GeoDivision::LEVEL_TOWNSHIP,
            'parent_id' => $parent->id,
            'name' => $name,
            'slug' => 'geo-'.strtolower(str_replace(' ', '-', $name)),
            'latitude' => 16.8,
            'longitude' => 96.2,
        ]);
    }

    private function seat(User $user, GeoDivision $territory): TerritoryAgent
    {
        return TerritoryAgent::query()->create([
            'user_id' => $user->id,
            'territory_id' => $territory->id,
            'kind' => TerritoryAgent::KIND_EXCLUSIVE,
            'status' => TerritoryAgent::STATUS_ACTIVE,
            'requested_at' => now()->subDay(),
            'appointed_at' => now(),
        ]);
    }

    private function merchant(GeoDivision $township, string $name, float $lat, float $lng): Business
    {
        $area = Area::query()->create([
            'name' => $name.' area',
            'slug' => 'area-'.strtolower(str_replace(' ', '-', $name)),
            'geo_division_id' => $township->id,
            'latitude' => $lat,
            'longitude' => $lng,
        ]);

        return Business::query()->create([
            'name' => $name,
            'slug' => 'biz-'.strtolower(str_replace(' ', '-', $name)),
            'category' => Business::CATEGORY_OTHER,
            'area_id' => $area->id,
            'phone' => '09-500000000',
            'address' => 'Main road, '.$township->name,
            'latitude' => $lat,
            'longitude' => $lng,
        ]);
    }

    private function fence(GeoDivision $territory, array $ring = self::RING, string $source = TerritoryBoundary::SOURCE_DRAWN): TerritoryBoundary
    {
        return app(TerritoryBoundaryService::class)->put($territory, $ring, $source);
    }

    public function test_a_fence_decides_which_side_of_the_line_a_point_is_on(): void
    {
        $township = $this->township($this->region());
        $this->fence($township);

        $service = app(TerritoryBoundaryService::class);

        $this->assertSame($township->id, $service->divisionFor(16.75, 96.15)?->id, 'A point inside the square is this township.');
        $this->assertNull($service->divisionFor(17.4, 96.15), 'A point past the line belongs to no fence on file.');
        $this->assertTrue($township->fresh()->boundary->containsPoint(16.75, 96.15));
        $this->assertFalse($township->fresh()->boundary->containsPoint(16.55, 96.15), 'Being inside the bounding box is not being inside the ring.');
    }

    public function test_a_fence_narrows_a_seat_but_an_undrawn_one_never_revokes_it(): void
    {
        $service = app(TerritoryBoundaryService::class);
        $region = $this->region();
        $holder = $this->seat(User::factory()->create(), $this->township($region));

        $this->assertFalse($service->seatHasFence($holder), 'Nothing is on the map yet.');

        $held = $this->township($region, 'North Dagon');
        $this->fence($held);
        $seat = $this->seat(User::factory()->create(), $held);

        $this->assertTrue($service->seatHasFence($seat));
        $this->assertTrue($service->coversSeat($seat, 16.9, 96.1));
        $this->assertFalse($service->coversSeat($seat, 16.2, 97.9), 'A shop two townships over is not this seat\'s ground.');
    }

    public function test_an_import_never_overwrites_a_fence_an_operator_drew(): void
    {
        $township = $this->township($this->region());
        $this->fence($township);
        $before = $township->fresh()->boundary;

        $path = base_path('storage/framework/testing/boundaries.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'fetched_at' => now()->toIso8601String(),
            'boundaries' => [
                $township->slug => [
                    'osm_relation_id' => 123456,
                    'islands' => 1,
                    'ring' => [[96.0, 16.0], [97.0, 16.0], [97.0, 17.5], [96.0, 17.5]],
                ],
            ],
        ]));

        $this->artisan('territory:import-boundaries', ['--file' => $path])
            ->expectsOutputToContain('operator-drawn kept')
            ->assertSuccessful();

        $this->assertSame($before->ring_hash, $township->fresh()->boundary->ring_hash, 'A hand-traced border outranks the snapshot.');

        // The same file with --overdraw is the operator saying the line was wrong.
        $this->artisan('territory:import-boundaries', ['--file' => $path, '--overdraw' => true])->assertSuccessful();

        $after = $township->fresh()->boundary;
        $this->assertSame(TerritoryBoundary::SOURCE_OSM, $after->source);
        $this->assertSame(123456, (int) $after->osm_relation_id);

        File::delete($path);
    }

    public function test_the_import_skips_a_ring_that_is_already_exactly_right(): void
    {
        $township = $this->township($this->region());
        $this->fence($township, self::RING, TerritoryBoundary::SOURCE_OSM);
        $updated = $township->fresh()->boundary->updated_at;

        $path = base_path('storage/framework/testing/boundaries-again.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'boundaries' => [$township->slug => ['islands' => 1, 'ring' => self::RING]],
        ]));

        $this->artisan('territory:import-boundaries', ['--file' => $path])
            ->expectsOutputToContain('already exact')
            ->assertSuccessful();

        $this->assertTrue($township->fresh()->boundary->updated_at->eq($updated), 'Byte-identical geometry is not rewritten.');

        File::delete($path);
    }

    public function test_the_admin_draws_a_fence_and_the_line_lands_on_the_territory(): void
    {
        $admin = User::factory()->admin()->create();
        $township = $this->township($this->region());
        $this->merchant($township, 'Hmawbi Tea Leaf', 16.8, 96.2);

        $this->actingAs($admin)
            ->get(route('admin.territory.boundaries', ['edit' => $township->id]))
            ->assertOk()
            ->assertSee('Hmawbi Township')
            ->assertSee('Hmawbi Tea Leaf');

        $this->actingAs($admin)
            ->patch(route('admin.territory.boundaries.save', $township), [
                'ring' => json_encode(self::RING),
            ])
            ->assertRedirect();

        $boundary = TerritoryBoundary::query()->sole();
        $this->assertSame(TerritoryBoundary::SOURCE_DRAWN, $boundary->source);
        $this->assertSame($admin->id, (int) $boundary->revised_by);
        $this->assertSame(5, (int) $boundary->vertex_count, 'The ring is stored closed, so four corners become five points.');
        $this->assertTrue($township->fresh()->boundary->containsPoint(16.9, 96.3));

        $this->actingAs($admin)
            ->delete(route('admin.territory.boundaries.clear', $township))
            ->assertRedirect();

        $this->assertSame(0, TerritoryBoundary::query()->count());
    }

    public function test_the_editor_receives_neighbour_rings_in_display_order(): void
    {
        $admin = User::factory()->admin()->create();
        $region = $this->region();
        $drawn = $this->township($region, 'Hmawbi Township');
        $sibling = $this->township($region, 'Taikkyi Township');
        $this->fence($drawn);
        $this->fence($sibling);

        // The stored ring is [lng, lat]; the editor draws Leaflet, which wants the
        // opposite. latLngRing() applies that flip once, so the payload the Blade
        // receives must already read latitude-first — a second flip in the view
        // would place a Yangon township at 96N, and fitBounds would then zoom the
        // whole map out until the fence being edited is a speck.
        $this->actingAs($admin)
            ->get(route('admin.territory.boundaries', ['edit' => $drawn->id]))
            ->assertOk()
            ->assertViewHas('neighbours', function (array $neighbours): bool {
                $this->assertNotEmpty($neighbours, 'A sibling township with a fence must be offered as a neighbour.');

                $pair = $neighbours[0]['ring'][0];
                $this->assertEqualsWithDelta(16.6, (float) $pair[0], 0.001, 'Neighbour rings must reach Leaflet as [lat, lng].');
                $this->assertEqualsWithDelta(96.0, (float) $pair[1], 0.001);

                return true;
            });
    }

    public function test_a_ring_with_too_few_corners_is_refused_rather_than_saved(): void
    {
        $admin = User::factory()->admin()->create();
        $township = $this->township($this->region());

        $this->actingAs($admin)
            ->patch(route('admin.territory.boundaries.save', $township), [
                'ring' => json_encode([[96.0, 16.6], [96.4, 17.0]]),
            ])
            ->assertSessionHasErrors('ring');

        $this->assertSame(0, TerritoryBoundary::query()->count());
    }

    public function test_a_fence_excludes_a_shop_from_the_book_and_says_why(): void
    {
        $township = $this->township($this->region());
        $this->fence($township);
        $stray = $this->merchant($township, 'Edge Of Ground Shop', 16.65, 95.9);
        $inside = $this->merchant($township, 'Inside Line Shop', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        // Same ward, same ladder, different side of the line.
        $this->actingAs($seat->user)
            ->post(route('agent.book.store'), ['business_id' => $stray->id, 'role' => TerritoryBusinessLink::ROLE_MANAGED])
            ->assertSessionHasErrors('business_id');

        $this->assertSame(0, TerritoryBusinessLink::query()->count());

        $this->actingAs($seat->user)
            ->post(route('agent.book.store'), ['business_id' => $inside->id, 'role' => TerritoryBusinessLink::ROLE_MANAGED])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, TerritoryBusinessLink::query()->count());
    }

    public function test_an_undrawn_fence_leaves_the_ladder_in_charge(): void
    {
        $township = $this->township($this->region());
        $stray = $this->merchant($township, 'Edge Of Ground Shop', 16.65, 95.9);
        $seat = $this->seat(User::factory()->create(), $township);

        // No outline on file is not a fence that excludes anybody.
        $this->actingAs($seat->user)
            ->post(route('agent.book.store'), ['business_id' => $stray->id, 'role' => TerritoryBusinessLink::ROLE_MANAGED])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, TerritoryBusinessLink::query()->count());
    }

    public function test_an_agent_ask_becomes_a_queue_row_carrying_why_it_was_refused(): void
    {
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), [
                'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
                'entity_id' => $merchant->id,
                'action' => TerritoryChangeRequest::ACTION_EDIT,
                'reason_code' => 'seller_owned',
                'note' => 'The shop closed its old line; this is the number on the new signboard.',
                'phone' => '09-99887766',
            ])
            ->assertRedirect(route('agent.requests'));

        $ask = TerritoryChangeRequest::query()->sole();
        $this->assertSame('seller_owned', $ask->reason_code);
        $this->assertSame($seat->id, (int) $ask->agent_id, 'The seat the ask went through is on the row.');
        $this->assertSame($township->id, (int) $ask->territory_id);
        $this->assertSame('Shwe Mann Grocery', $ask->entity_name);
        $this->assertSame(['name' => 'Shwe Mann Grocery', 'phone' => '09-500000000'], array_intersect_key((array) $ask->condition_snapshot, ['name' => 1, 'phone' => 1]), 'The snapshot is read off the row, not typed in by the asker.');
        $this->assertSame(['phone' => '09-99887766'], (array) $ask->proposed_payload, 'A field nobody mentioned is not asked about.');
        $this->assertStringContainsString('Listing is live', (string) $ask->condition_note);
    }

    public function test_a_refused_write_can_become_an_ask_about_the_fence_instead(): void
    {
        $township = $this->township($this->region());
        $this->fence($township);
        $stray = $this->merchant($township, 'Edge Of Ground Shop', 16.65, 95.9);
        $seat = $this->seat(User::factory()->create(), $township);

        // Inside the ladder, outside the line: the disagreement itself is what gets filed.
        $this->assertFalse(app(TerritoryBoundaryService::class)->coversSeat($seat, 16.65, 95.9));

        $this->actingAs($seat->user)->get(route('agent.fence'))
            ->assertOk()
            ->assertSee('On my ground, outside my line')
            ->assertSee('Edge Of Ground Shop');

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), [
                'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
                'entity_id' => $stray->id,
                'action' => TerritoryChangeRequest::ACTION_EDIT,
                'reason_code' => 'outside_fence',
                'note' => 'My fence excludes this shop, but it has traded here for years.',
                'address' => '34 Hmawbi road',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('outside_fence', TerritoryChangeRequest::query()->sole()->reason_code);
    }

    public function test_an_ask_about_somebody_else_s_ground_is_refused(): void
    {
        $region = $this->region();
        $mine = $this->township($region, 'Hmawbi Township');
        $theirs = $this->township($region, 'Kawmu Township');
        $outsider = $this->merchant($theirs, 'Kawmu provision shop', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $mine);

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), [
                'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
                'entity_id' => $outsider->id,
                'action' => TerritoryChangeRequest::ACTION_EDIT,
                'reason_code' => 'seller_owned',
                'note' => 'I would like to correct this shop over there.',
                'phone' => '09-12345678',
            ])
            ->assertSessionHasErrors('entity_id');

        $this->assertSame(0, TerritoryChangeRequest::query()->count());
    }

    public function test_an_ask_to_bring_a_shop_onto_my_ground_is_allowed(): void
    {
        $region = $this->region();
        $mine = $this->township($region, 'Hmawbi Township');
        $theirs = $this->township($region, 'Kawmu Township');
        $shop = $this->merchant($theirs, 'Border Provision Store', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $mine);

        $myArea = Area::query()->create([
            'name' => 'Hmawbi Market',
            'slug' => 'area-hmawbi-market',
            'geo_division_id' => $mine->id,
            'latitude' => 16.81,
            'longitude' => 96.21,
        ]);

        $payload = [
            'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
            'entity_id' => $shop->id,
            'action' => TerritoryChangeRequest::ACTION_MOVE,
            'reason_code' => 'outside_fence',
            'note' => 'This shop is on my side of the river; the area it is filed under is wrong.',
            'area_id' => $myArea->id,
        ];

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), $payload)
            ->assertSessionHasNoErrors();

        $ask = TerritoryChangeRequest::query()->sole();
        $this->assertSame('move', $ask->action);
        $this->assertSame(['area_id' => (string) $myArea->id], array_map('strval', (array) $ask->proposed_payload), 'A move asks about the area only.');

        // A colleague whose ground the move target is not may not file the same ask.
        $stranger = $this->seat(User::factory()->create(), $this->township($region, 'South Dagon'));

        $this->actingAs($stranger->user)
            ->post(route('agent.requests.store'), array_merge($payload, ['note' => 'I would like this shop too, on the other side.']))
            ->assertSessionHasErrors('entity_id');

        $this->assertSame(1, TerritoryChangeRequest::query()->count());
    }

    public function test_an_ask_that_asks_for_no_change_is_not_taken(): void
    {
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), [
                'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
                'entity_id' => $merchant->id,
                'action' => TerritoryChangeRequest::ACTION_EDIT,
                'reason_code' => 'seller_owned',
                'note' => 'Something is wrong here, I am not sure what.',
            ])
            ->assertSessionHasErrors('note');

        $this->assertSame(0, TerritoryChangeRequest::query()->count());
    }

    public function test_an_ask_is_checked_against_the_rules_the_approval_would_use(): void
    {
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), [
                'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
                'entity_id' => $merchant->id,
                'action' => TerritoryChangeRequest::ACTION_EDIT,
                'reason_code' => 'imported_field',
                'note' => 'The pin is in the middle of a paddy field.',
                'latitude' => '121.5',
            ])
            ->assertSessionHasErrors('latitude');

        $this->assertSame(0, TerritoryChangeRequest::query()->count());
    }

    public function test_a_second_identical_ask_is_refused_until_the_first_is_answered(): void
    {
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $payload = [
            'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
            'entity_id' => $merchant->id,
            'action' => TerritoryChangeRequest::ACTION_EDIT,
            'reason_code' => 'seller_owned',
            'note' => 'The phone on the listing is a number that has never rung.',
            'phone' => '09-11112222',
        ];

        $this->actingAs($seat->user)->post(route('agent.requests.store'), $payload)->assertSessionHasNoErrors();

        // A word-for-word repeat is caught by the double-submit guard before it reaches
        // the queue, so this asks again in different words — the case the queue itself
        // has to refuse.
        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), array_merge($payload, ['note' => 'Still the same phone number on the listing, please fix it.']))
            ->assertSessionHasErrors('request_note');

        $this->assertSame(1, TerritoryChangeRequest::query()->count());

        $ask = TerritoryChangeRequest::query()->sole();

        // Taking it back out is the agent's own word, and it frees the same ask again.
        $this->actingAs($seat->user)
            ->patch(route('agent.requests.withdraw', $ask))
            ->assertRedirect();

        $this->assertSame(TerritoryChangeRequest::STATUS_WITHDRAWN, $ask->fresh()->status);

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), array_merge($payload, ['note' => 'Asking again now the first one is off the queue.']))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, TerritoryChangeRequest::query()->count());
    }

    public function test_somebody_else_cannot_withdraw_an_ask(): void
    {
        $region = $this->region();
        $township = $this->township($region);
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)->post(route('agent.requests.store'), [
            'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
            'entity_id' => $merchant->id,
            'action' => TerritoryChangeRequest::ACTION_EDIT,
            'reason_code' => 'seller_owned',
            'note' => 'The listing phone is not the shop phone.',
            'phone' => '09-11112222',
        ])->assertSessionHasNoErrors();

        $ask = TerritoryChangeRequest::query()->sole();

        // A colleague with their own live seat reaches the console but not this row.
        $colleague = $this->seat(User::factory()->create(), $this->township($region, 'Kawmu Township'));

        $this->actingAs($colleague->user)
            ->patch(route('agent.requests.withdraw', $ask))
            ->assertForbidden();

        $this->assertSame(TerritoryChangeRequest::STATUS_PENDING, $ask->fresh()->status);

        // Somebody with no seat at all is turned back before the console.
        $this->actingAs(User::factory()->create())
            ->patch(route('agent.requests.withdraw', $ask))
            ->assertRedirect(route('agent.apply'));
    }

    public function test_an_approved_edit_lands_the_change_the_agent_asked_for(): void
    {
        $admin = User::factory()->admin()->create();
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)->post(route('agent.requests.store'), [
            'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
            'entity_id' => $merchant->id,
            'action' => TerritoryChangeRequest::ACTION_EDIT,
            'reason_code' => 'seller_owned',
            'note' => 'The shop told me itself; the number on Atutu is an old one.',
            'phone' => '09-44445555',
            'address' => 'No 12, Hmawbi main road',
        ])->assertSessionHasNoErrors();

        $ask = TerritoryChangeRequest::query()->sole();

        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), [
                'decision' => TerritoryChangeRequest::STATUS_APPROVED,
                'note' => 'Confirmed with the shop.',
            ])
            ->assertRedirect();

        $merchant->refresh();
        $ask->refresh();

        $this->assertSame('09-44445555', $merchant->phone);
        $this->assertSame('No 12, Hmawbi main road', $merchant->address);
        $this->assertSame('Shwe Mann Grocery', $merchant->name, 'Only what was asked for changes.');
        $this->assertSame(TerritoryChangeRequest::STATUS_APPROVED, $ask->status);
        $this->assertNotNull($ask->applied_at, 'A yes that writes is a yes that says it wrote.');

        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), [
                'decision' => TerritoryChangeRequest::STATUS_REJECTED,
                'note' => 'Changed my mind.',
            ])
            ->assertSessionHasErrors('status');
    }

    public function test_a_removal_waits_for_a_second_click_before_it_lands(): void
    {
        $admin = User::factory()->admin()->create();
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Closed Down Shop', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)->post(route('agent.requests.store'), [
            'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
            'entity_id' => $merchant->id,
            'action' => TerritoryChangeRequest::ACTION_DELETE,
            'reason_code' => 'needs_second_pair',
            'note' => 'The shutters have been down since the flood; nobody has taken the listing down.',
        ])->assertSessionHasNoErrors();

        $ask = TerritoryChangeRequest::query()->sole();
        $this->assertSame([], (array) $ask->proposed_payload, 'A removal asks for nothing but the removal.');

        // Carrying out before deciding is refused.
        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.carry', $ask), ['confirm' => 'yes'])
            ->assertSessionHasErrors('status');
        $this->assertFalse($merchant->fresh()->trashed());

        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), [
                'decision' => TerritoryChangeRequest::STATUS_APPROVED,
                'note' => 'Agreed, it is gone.',
            ])
            ->assertRedirect();

        $ask->refresh();
        $this->assertNull($ask->applied_at, 'An approved removal is not yet a removal.');
        $this->assertFalse($merchant->fresh()->trashed());

        $this->actingAs($admin)->get(route('admin.territory.requests', ['status' => TerritoryChangeRequest::STATUS_APPROVED]))
            ->assertOk()
            ->assertSee('awaits carry-out');

        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.carry', $ask), ['confirm' => 'yes', 'note' => 'Removed from the map layer too.'])
            ->assertRedirect();

        $this->assertTrue($merchant->fresh()->trashed());
        $this->assertNotNull($ask->fresh()->applied_at);
        $this->assertStringContainsString('carried out', (string) $ask->fresh()->decision_note);

        // A word-for-word repeat never reaches the service: the double-submit guard
        // answers it, so a stuck button cannot carry an already-done removal out twice.
        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.carry', $ask), ['confirm' => 'yes'])
            ->assertSessionHas('status', 'That request was already processed.');

        // A second, differently worded click does reach the queue, which refuses it.
        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.carry', $ask), ['confirm' => 'yes', 'note' => 'Nothing further to do here.'])
            ->assertSessionHasErrors('status');

        $this->assertTrue($merchant->fresh()->trashed());
    }

    public function test_refusing_an_ask_without_saying_why_is_refused_back(): void
    {
        $admin = User::factory()->admin()->create();
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)->post(route('agent.requests.store'), [
            'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
            'entity_id' => $merchant->id,
            'action' => TerritoryChangeRequest::ACTION_EDIT,
            'reason_code' => 'seller_owned',
            'note' => 'The name spelling on Atutu is not the one on the board.',
            'name' => 'Shwe Mann Grocery & Sons',
        ])->assertSessionHasNoErrors();

        $ask = TerritoryChangeRequest::query()->sole();

        // A refusal with no reason given is not a refusal an agent can act on.
        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), ['decision' => 'rejected'])
            ->assertSessionHasErrors('note');

        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), ['decision' => 'rejected', 'note' => 'no'])
            ->assertSessionHasErrors('note');

        // Nor is a decision the platform has no name for.
        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), ['decision' => 'wrong'])
            ->assertSessionHasErrors('decision');

        $this->assertSame(TerritoryChangeRequest::STATUS_PENDING, $ask->fresh()->status);
        $this->assertSame('Shwe Mann Grocery', $merchant->fresh()->name);
    }

    public function test_the_admin_queue_branches_by_reason_and_the_agent_reads_the_answer(): void
    {
        $admin = User::factory()->admin()->create();
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)->post(route('agent.requests.store'), [
            'entity_type' => TerritoryChangeRequest::ENTITY_BUSINESS,
            'entity_id' => $merchant->id,
            'action' => TerritoryChangeRequest::ACTION_EDIT,
            'reason_code' => 'imported_field',
            'note' => 'The pin sits in the river, not at the shop door.',
            'latitude' => '16.8123',
            'longitude' => '96.2345',
        ])->assertSessionHasNoErrors();

        $ask = TerritoryChangeRequest::query()->sole();

        $this->actingAs($admin)->get(route('admin.territory.requests'))
            ->assertOk()
            ->assertSee('Outside the boundary you represent')
            ->assertSee('Shwe Mann Grocery')
            ->assertSee('Field comes from the map snapshot');

        $this->actingAs($admin)->get(route('admin.territory.requests', ['reason' => 'imported_field']))
            ->assertOk()
            ->assertSee('Field comes from the map snapshot');

        $this->actingAs($admin)->get(route('admin.territory.requests', ['reason' => 'seller_owned']))
            ->assertOk()
            ->assertDontSee('Listing · Shwe Mann Grocery');

        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), [
                'decision' => TerritoryChangeRequest::STATUS_NEEDS_INFO,
                'note' => 'Which door? A photo of the signboard would settle it.',
            ])
            ->assertRedirect();

        $this->actingAs($seat->user)->get(route('agent.requests'))
            ->assertOk()
            ->assertSee('More information asked')
            ->assertSee('A photo of the signboard would settle it')
            ->assertSee('Ask again with the answer');
    }

    public function test_the_agent_fence_screen_reads_the_map_it_is_given(): void
    {
        $township = $this->township($this->region());
        $seat = $this->seat(User::factory()->create(), $township);
        $this->merchant($township, 'Inside Line Shop', 16.8, 96.2);

        $this->actingAs($seat->user)->get(route('agent.fence'))
            ->assertOk()
            ->assertSee('No fence on the map yet')
            ->assertSee('Atutu can draw it from the OpenStreetMap border');

        $this->fence($township);

        $this->actingAs($seat->user)->get(route('agent.fence'))
            ->assertOk()
            ->assertSee('fence-map')
            ->assertSee('Inside Line Shop');
    }

    public function test_the_requests_screen_offers_the_record_a_refusal_pointed_at(): void
    {
        $township = $this->township($this->region());
        $merchant = $this->merchant($township, 'Shwe Mann Grocery', 16.8, 96.2);
        $seat = $this->seat(User::factory()->create(), $township);

        $this->actingAs($seat->user)->get(route('agent.requests'))
            ->assertOk()
            ->assertSee('no record picked yet');

        $this->actingAs($seat->user)->get(route('agent.requests', ['business' => $merchant->id]))
            ->assertOk()
            ->assertSee('Shwe Mann Grocery area')
            ->assertSee('The listing belongs to its seller')
            ->assertSee('What the record says now');

        $this->actingAs($seat->user)->get(route('agent.requests', ['area' => $merchant->area_id]))
            ->assertOk()
            ->assertSee('Bridge it to one of my territories')
            ->assertDontSee('Phone, if wrong');
    }

    public function test_an_agent_can_ask_for_an_area_to_be_bridged_to_their_ground(): void
    {
        $admin = User::factory()->admin()->create();
        $region = $this->region();
        $mine = $this->township($region, 'Hmawbi Township');
        $unbridged = Area::query()->create([
            'name' => 'Htet Kyi Din Street',
            'slug' => 'area-htet-kyi-din',
            'geo_division_id' => null,
            'latitude' => 16.8,
            'longitude' => 96.2,
        ]);
        $seat = $this->seat(User::factory()->create(), $mine);

        $this->actingAs($seat->user)
            ->post(route('agent.requests.store'), [
                'entity_type' => TerritoryChangeRequest::ENTITY_AREA,
                'entity_id' => $unbridged->id,
                'action' => TerritoryChangeRequest::ACTION_MOVE,
                'reason_code' => 'platform_owned',
                'note' => 'This street is in my township and no area map of mine has it.',
                'geo_division_id' => $mine->id,
            ])
            ->assertSessionHasNoErrors();

        $ask = TerritoryChangeRequest::query()->sole();
        $this->assertStringContainsString('not bridged', (string) $ask->condition_note);

        $this->actingAs($admin)
            ->patch(route('admin.territory.requests.decide', $ask), ['decision' => TerritoryChangeRequest::STATUS_APPROVED])
            ->assertRedirect();

        $this->assertSame($mine->id, (int) $unbridged->fresh()->geo_division_id);
        $this->assertNotNull($ask->fresh()->applied_at);
    }
}
