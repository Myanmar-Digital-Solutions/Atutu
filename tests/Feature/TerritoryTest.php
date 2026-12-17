<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Models\TerritoryBusinessLink;
use App\Modules\Territory\Services\TerritoryAgentService;
use App\Modules\Territory\Services\TerritoryBusinessLinkService;
use App\Modules\Territory\Support\TerritoryContext;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The promise the territory module exists to keep: "အပိုင်စား" means one
 * representative per piece of ground, and an agent's own records stay their own.
 */
class TerritoryTest extends TestCase
{
    use RefreshDatabase;

    private function region(string $name = 'Yangon'): GeoDivision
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
        ]);
    }

    private function agent(User $user, GeoDivision $territory, string $kind = TerritoryAgent::KIND_EXCLUSIVE, string $status = TerritoryAgent::STATUS_ACTIVE): TerritoryAgent
    {
        return TerritoryAgent::query()->create([
            'user_id' => $user->id,
            'territory_id' => $territory->id,
            'kind' => $kind,
            'status' => $status,
            'requested_at' => now()->subDay(),
            'appointed_at' => $status === TerritoryAgent::STATUS_ACTIVE ? now() : null,
        ]);
    }

    private function merchant(GeoDivision $township, string $name = 'Shwe Mann Grocery'): Business
    {
        $area = Area::query()->create([
            'name' => $name.' area',
            'slug' => 'area-'.strtolower(str_replace(' ', '-', $name)),
            'geo_division_id' => $township->id,
            'latitude' => 16.8,
            'longitude' => 96.2,
        ]);

        return Business::query()->create([
            'name' => $name,
            'slug' => 'biz-'.strtolower(str_replace(' ', '-', $name)),
            'category' => Business::CATEGORY_OTHER,
            'area_id' => $area->id,
        ]);
    }

    public function test_the_snapshot_imports_the_ladder_once_and_rebridges_areas_on_a_rerun(): void
    {
        $this->artisan('territory:import-geography')->assertSuccessful();

        $regions = GeoDivision::query()->level(GeoDivision::LEVEL_REGION)->count();
        $townships = GeoDivision::query()->level(GeoDivision::LEVEL_TOWNSHIP)->count();
        $bridged = Area::query()->whereNotNull('geo_division_id')->count();

        $this->assertGreaterThan(14, $regions, 'Every state and region should arrive.');
        $this->assertGreaterThan(300, $townships, 'The township ladder should arrive with them.');

        $this->artisan('territory:import-geography')->assertSuccessful();

        $this->assertSame($regions, GeoDivision::query()->level(GeoDivision::LEVEL_REGION)->count(), 'A re-run must not duplicate a region.');
        $this->assertSame($townships, GeoDivision::query()->level(GeoDivision::LEVEL_TOWNSHIP)->count(), 'A re-run must not duplicate a township.');
        $this->assertSame($bridged, Area::query()->whereNotNull('geo_division_id')->count(), 'A re-run must not re-map areas twice.');

        $this->assertSame(
            GeoDivision::query()->count(),
            GeoDivision::query()->distinct('slug')->count('slug'),
            'Slugs stay unique across the ladder.'
        );
    }

    public function test_a_district_an_operator_draws_survives_the_next_import(): void
    {
        $this->artisan('territory:import-geography')->assertSuccessful();

        $region = GeoDivision::query()->level(GeoDivision::LEVEL_REGION)->where('name', 'Yangon')->first();
        $this->assertNotNull($region, 'The snapshot should carry Yangon.');

        $district = GeoDivision::query()->create([
            'level' => GeoDivision::LEVEL_DISTRICT,
            'parent_id' => $region->id,
            'name' => 'Hanthawaddy District',
            'slug' => 'hanthawaddy-district',
        ]);

        $this->artisan('territory:import-geography')->assertSuccessful();

        $this->assertNotNull(GeoDivision::query()->find($district->id), 'An operator-drawn rung must not be swept away.');
        $this->assertSame(GeoDivision::LEVEL_DISTRICT, GeoDivision::query()->find($district->id)->level);
    }

    public function test_a_second_exclusive_holder_cannot_take_the_same_township(): void
    {
        $township = $this->township($this->region());
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->agent($first, $township);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('which covers this ground');

        app(TerritoryAgentService::class)->apply($second, $township, TerritoryAgent::KIND_EXCLUSIVE, 'I know the shopkeepers here myself.');
    }

    public function test_an_exclusive_state_hold_covers_the_townships_inside_it(): void
    {
        $region = $this->region();
        $township = $this->township($region);
        $holder = User::factory()->create();
        $asker = User::factory()->create();

        $this->agent($holder, $region);

        $this->expectException(ValidationException::class);

        app(TerritoryAgentService::class)->apply($asker, $township, TerritoryAgent::KIND_EXCLUSIVE, 'The state holder has never been here.');
    }

    public function test_a_township_hold_taken_first_blocks_the_state_application_above_it(): void
    {
        $region = $this->region();
        $township = $this->township($region);
        $holder = User::factory()->create();
        $asker = User::factory()->create();

        $this->agent($holder, $township);

        $this->expectException(ValidationException::class);

        app(TerritoryAgentService::class)->apply($asker, $region, TerritoryAgent::KIND_EXCLUSIVE, 'I would rather represent the whole region.');
    }

    public function test_an_associate_may_work_ground_an_exclusive_holder_covers(): void
    {
        $township = $this->township($this->region());
        $exclusive = User::factory()->create();
        $associate = User::factory()->create();

        $this->agent($exclusive, $township);

        $application = app(TerritoryAgentService::class)
            ->apply($associate, $township, TerritoryAgent::KIND_ASSOCIATE, 'I bring in shops the exclusive holder has no time for.');

        $this->assertSame(TerritoryAgent::STATUS_PENDING, $application->status);
        $this->assertNull($application->exclusive_key, 'Only an exclusive hold takes the lock.');
    }

    public function test_the_first_approval_of_two_rival_applications_takes_the_ground(): void
    {
        $township = $this->township($this->region());
        $first = User::factory()->create();
        $second = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $service = app(TerritoryAgentService::class);

        // Two asks for the same ground both sit under review: nothing is promised
        // until a decision, so the queue may legitimately hold rivals.
        $chosen = $service->apply($first, $township, TerritoryAgent::KIND_EXCLUSIVE, 'First ask.');
        $late = $service->apply($second, $township, TerritoryAgent::KIND_EXCLUSIVE, 'Second ask.');

        $service->approve($chosen, $admin, 'Granted.', null);

        $this->assertSame('territory-'.$township->id, $chosen->fresh()->exclusive_key);
        $this->assertNull($late->fresh()->exclusive_key, 'An application under review holds nothing.');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already the exclusive representative');

        $service->approve($late, $admin, 'Also granted.', null);
    }

    public function test_an_expired_holder_loses_the_lock_before_the_next_person_is_approved(): void
    {
        $township = $this->township($this->region());
        $lapsed = User::factory()->create();
        $newcomer = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $old = $this->agent($lapsed, $township);
        $old->forceFill(['expires_at' => now()->subMinute()])->save();
        // The lock already slides off the moment the date passes, because the
        // model writes it from isLive().
        $this->assertNull($old->fresh()->exclusive_key);

        $application = app(TerritoryAgentService::class)->apply($newcomer, $township, TerritoryAgent::KIND_EXCLUSIVE, 'The previous holder left the post.');

        app(TerritoryAgentService::class)->approve($application, $admin, 'Granted after the lapse.', null);

        $this->assertSame(TerritoryAgent::STATUS_EXPIRED, $old->fresh()->status, 'The lapsed row is recorded as expired.');
        $this->assertNull($old->fresh()->exclusive_key, 'The lock moves off the expired row.');
        $this->assertSame('territory-'.$township->id, $application->fresh()->exclusive_key);
    }

    public function test_a_rejected_application_can_be_asked_again_and_then_granted(): void
    {
        $township = $this->township($this->region());
        $asker = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $service = app(TerritoryAgentService::class);

        $refused = $service->apply($asker, $township, TerritoryAgent::KIND_EXCLUSIVE, 'My first attempt.');
        $service->reject($refused, $admin, 'No proof you live there.');

        $this->assertSame(TerritoryAgent::STATUS_REJECTED, $refused->fresh()->status);
        $this->assertSame($admin->id, $refused->fresh()->decided_by);

        $again = $service->apply($asker, $township, TerritoryAgent::KIND_EXCLUSIVE, 'Here is my household registration.');
        $service->approve($again, $admin, 'Granted on the second ask.', null);

        $this->assertSame($refused->id, $again->id, 'A person has one application per territory and kind, reopened rather than stacked.');
        $this->assertSame(1, TerritoryAgent::query()->count());
        $this->assertSame('Here is my household registration.', $again->fresh()->application_note);
        $this->assertSame(TerritoryAgent::STATUS_ACTIVE, $again->fresh()->status);
        $this->assertSame($admin->id, $again->fresh()->decided_by);
    }

    public function test_a_suspended_holder_lets_somebody_else_take_the_ground(): void
    {
        $township = $this->township($this->region());
        $holder = User::factory()->create();
        $replacement = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $service = app(TerritoryAgentService::class);

        $held = $service->apply($holder, $township, TerritoryAgent::KIND_EXCLUSIVE, 'Ask.');
        $service->approve($held, $admin, 'Granted.', null);

        $service->suspend($held, $admin, 'Stopped for a complaint.');
        $this->assertNull($held->fresh()->exclusive_key, 'A suspended hold does not keep the lock.');

        $next = $service->apply($replacement, $township, TerritoryAgent::KIND_EXCLUSIVE, 'Ask after the suspension.');
        $service->approve($next, $admin, 'Granted.', null);

        $this->assertSame('territory-'.$township->id, $next->fresh()->exclusive_key);

        // Reinstating now collides with the person who took the ground over.
        $this->expectException(ValidationException::class);
        $service->reinstate($held, $admin, 'Try to reopen.');
    }

    public function test_an_agent_sees_only_their_own_book_of_merchants(): void
    {
        $township = $this->township($this->region());
        $mine = User::factory()->create();
        $theirs = User::factory()->create();
        $merchant = $this->merchant($township);

        $mySeat = $this->agent($mine, $township);
        $theirSeat = $this->agent($theirs, $township, TerritoryAgent::KIND_ASSOCIATE);

        app(TerritoryBusinessLinkService::class)->record($mySeat, $merchant, TerritoryBusinessLink::ROLE_MANAGED, ['contact_name' => 'U Aung']);
        app(TerritoryBusinessLinkService::class)->record($theirSeat, $merchant, TerritoryBusinessLink::ROLE_REFERRED, ['contact_name' => 'Daw Kyi']);

        $this->actingAs($mine);
        $this->app->make(TerritoryContext::class)->set($mySeat);

        // Ground first: a seat sees what is filed on its own territory, including a
        // colleague's rows there, because the roster of a township is shared.
        $this->assertCount(2, TerritoryBusinessLink::query()->get());

        // Then ownership: the book is only the agent's own side of each relationship.
        $own = TerritoryBusinessLink::query()->mine($mySeat->id)->get();

        $this->assertCount(1, $own);
        $this->assertSame($mySeat->id, $own->first()->agent_id);
        $this->assertSame('U Aung', $own->first()->contact_name);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        TerritoryBusinessLink::query()->mine($mySeat->id)->findOrFail($theirSeat->businessLinks()->first()->id);
    }

    public function test_a_seat_never_sees_ground_it_does_not_represent(): void
    {
        $region = $this->region();
        $mine = $this->township($region, 'Hmawbi Township');
        $elsewhere = $this->township($region, 'Insein Township');

        $mySeat = $this->agent(User::factory()->create(), $mine);
        $otherSeat = $this->agent(User::factory()->create(), $elsewhere);

        app(TerritoryBusinessLinkService::class)->record($mySeat, $this->merchant($mine), TerritoryBusinessLink::ROLE_MANAGED);
        app(TerritoryBusinessLinkService::class)->record($otherSeat, $this->merchant($elsewhere, 'Insein Gold Shop'), TerritoryBusinessLink::ROLE_MANAGED);

        $this->app->make(TerritoryContext::class)->set($mySeat);

        $this->assertCount(1, TerritoryBusinessLink::query()->get());
        $this->assertSame($mine->id, TerritoryBusinessLink::query()->sole()->territory_id);
    }

    public function test_a_merchant_outside_the_seat_s_ground_is_refused_rather_than_refiled(): void
    {
        $region = $this->region();
        $mine = $this->township($region, 'Hmawbi Township');
        $theirs = $this->township($region, 'Insein Township');

        $seat = $this->agent(User::factory()->create(), $mine);
        $stray = $this->merchant($theirs, 'Insein Gold Shop');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('outside the territory you represent');

        app(TerritoryBusinessLinkService::class)->record($seat, $stray, TerritoryBusinessLink::ROLE_MANAGED);
    }

    public function test_a_link_is_filed_under_the_township_the_merchant_actually_sits_in(): void
    {
        $region = $this->region();
        $township = $this->township($region);
        $seat = $this->agent(User::factory()->create(), $township);
        $merchant = $this->merchant($township);

        $link = app(TerritoryBusinessLinkService::class)->record($seat, $merchant, TerritoryBusinessLink::ROLE_VERIFIED, ['note' => 'Checked the signboard.']);

        $this->assertSame($township->id, $link->territory_id);
        $this->assertSame($seat->id, $link->agent_id);

        // Re-filing the same merchant in the same role edits the row and keeps the
        // first day of service.
        $again = app(TerritoryBusinessLinkService::class)->record($seat, $merchant, TerritoryBusinessLink::ROLE_VERIFIED, ['note' => 'Second visit.']);

        $this->assertSame($link->id, $again->id);
        $this->assertSame('Second visit.', $again->note);
        $this->assertSame($link->since_at->toDateString(), $again->since_at->toDateString());
        $this->assertSame(1, TerritoryBusinessLink::query()->count());
    }

    public function test_the_console_refuses_a_signed_in_person_with_no_live_hold(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('agent.home'))
            ->assertRedirect(route('agent.apply'));

        $this->actingAs($user)->get(route('agent.apply'))
            ->assertOk()
            ->assertSee('Ask for a territory', false);
    }

    public function test_a_suspended_seat_falls_back_to_the_person_s_other_ground(): void
    {
        $region = $this->region();
        $township = $this->township($region, 'Hmawbi Township');
        $other = $this->township($region, 'Insein Township');
        $user = User::factory()->create();

        $this->agent($user, $township, TerritoryAgent::KIND_ASSOCIATE, TerritoryAgent::STATUS_SUSPENDED);
        $live = $this->agent($user, $other, TerritoryAgent::KIND_ASSOCIATE);

        $this->actingAs($user)->get(route('agent.home'))->assertOk();

        $this->assertSame($live->id, TerritoryAgent::resolveSeat($user->id, null)->id);

        // A hand-typed id for somebody else's seat is ignored, not honoured.
        $stranger = $this->agent(User::factory()->create(), $township);
        $this->assertNotSame($stranger->id, TerritoryAgent::resolveSeat($user->id, $stranger->id)->id);
    }

    public function test_an_agent_asks_for_ground_from_the_apply_screen(): void
    {
        $township = $this->township($this->region());
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('agent.apply.store'), [
                'territory_id' => $township->id,
                'kind' => TerritoryAgent::KIND_EXCLUSIVE,
                'note' => 'I run a delivery route through Hmawbi every day.',
            ])
            ->assertRedirect(route('agent.apply'));

        $application = TerritoryAgent::query()->where('user_id', $user->id)->sole();

        $this->assertSame(TerritoryAgent::STATUS_PENDING, $application->status);
        $this->assertNull($application->exclusive_key, 'Asking does not take the lock; approving does.');
        $this->assertNotNull($application->requested_at);
    }

    public function test_the_admin_lands_a_territory_and_appoints_from_the_roster(): void
    {
        $admin = User::factory()->admin()->create();
        $this->artisan('territory:import-geography')->assertSuccessful();

        $region = GeoDivision::query()->level(GeoDivision::LEVEL_REGION)->where('name', 'Yangon')->first();
        $township = $this->township($region, 'Kawmular Township');
        $agent = User::factory()->create();

        $this->actingAs($admin)->get(route('admin.territory.divisions'))->assertOk()->assertSee('Kawmular Township');

        $this->actingAs($admin)
            ->post(route('admin.territory.agents.appoint'), [
                'user_id' => $agent->id,
                'territory_id' => $township->id,
                'kind' => TerritoryAgent::KIND_EXCLUSIVE,
                'note' => 'Met at the township meet.',
            ])
            ->assertRedirect(route('admin.territory.agents'));

        $seat = TerritoryAgent::query()->where('user_id', $agent->id)->sole();
        $this->assertSame(TerritoryAgent::STATUS_ACTIVE, $seat->status);
        $this->assertSame($admin->id, $seat->decided_by);
        $this->assertSame('territory-'.$township->id, $seat->exclusive_key);

        $this->actingAs($admin)->get(route('admin.territory.agents'))->assertOk()->assertSee($agent->name);
    }

    public function test_the_admin_review_queue_and_the_ladder_editor_render(): void
    {
        $admin = User::factory()->admin()->create();
        $township = $this->township($this->region());
        $asker = User::factory()->create();

        app(TerritoryAgentService::class)->apply($asker, $township, TerritoryAgent::KIND_EXCLUSIVE, 'I have the contacts here.');

        $this->actingAs($admin)->get(route('admin.territory.applications'))->assertOk()->assertSee('Under review');
        $this->actingAs($admin)->get(route('admin.territory.divisions'))->assertOk()->assertSee('Hmawbi Township');

        // A township filed under another township is refused by the ladder, not saved.
        $this->actingAs($admin)
            ->patch(route('admin.territory.divisions.update', $township), [
                'level' => GeoDivision::LEVEL_TOWNSHIP,
                'parent_id' => $township->id,
                'name' => 'Hmawbi Township',
            ])
            ->assertSessionHasErrors('parent_id');
    }

    public function test_the_agent_book_screen_lists_and_edits_through_the_http_surface(): void
    {
        $township = $this->township($this->region());
        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $merchant = $this->merchant($township, 'Hmawbi Tea Leaf');

        $service = app(TerritoryAgentService::class);
        $application = $service->apply($user, $township, TerritoryAgent::KIND_EXCLUSIVE, 'I live two streets away.');
        $service->approve($application, $admin, 'Granted.', null);

        $this->actingAs($user)
            ->post(route('agent.book.store'), [
                'business_id' => $merchant->id,
                'role' => TerritoryBusinessLink::ROLE_MANAGED,
                'contact_name' => 'Sayar Thura',
                'contact_phone' => '09-700000000',
                'note' => 'Opens at six.',
            ])
            ->assertRedirect(route('agent.book'));

        $this->actingAs($user)->get(route('agent.book'))->assertOk()->assertSee('Hmawbi Tea Leaf');

        $link = TerritoryBusinessLink::query()->sole();

        $this->actingAs($user)
            ->patch(route('agent.book.update', $link), ['note' => 'Now opens at five.'])
            ->assertRedirect(route('agent.book'));

        $link->refresh();
        $this->assertSame('Now opens at five.', $link->note);
        $this->assertSame('Sayar Thura', $link->contact_name, 'A drawer editing one field must not blank the others.');
        $this->assertSame('09-700000000', $link->contact_phone);

        $this->actingAs($user)
            ->delete(route('agent.book.archive', $link))
            ->assertRedirect();

        $this->assertSame(TerritoryBusinessLink::STATUS_ARCHIVED, $link->fresh()->status);
    }

    public function test_an_agent_console_page_for_another_person_s_link_is_not_found(): void
    {
        $township = $this->township($this->region());
        $mine = User::factory()->create();
        $theirs = User::factory()->create();
        $merchant = $this->merchant($township);

        $mySeat = $this->agent($mine, $township);
        $theirSeat = $this->agent($theirs, $township, TerritoryAgent::KIND_ASSOCIATE);

        $link = app(TerritoryBusinessLinkService::class)->record($theirSeat, $merchant, TerritoryBusinessLink::ROLE_MANAGED);

        $this->actingAs($mine)
            ->patch(route('agent.book.update', $link), ['note' => 'Mine now.'])
            ->assertNotFound();
    }
}
