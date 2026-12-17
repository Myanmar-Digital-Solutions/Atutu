<?php

namespace Tests\Feature;

use App\Modules\Suite\Http\Middleware\EnsureSuiteWebWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Business Suite as a browser sees it: who gets in, which tenant they land
 * in, and what a seat there is allowed to reach.
 */
class SuiteWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_is_sent_to_the_seller_sign_in_not_the_admin_console(): void
    {
        $this->get('/suite')->assertRedirect(route('merchant.login'));
    }

    public function test_a_person_without_a_workspace_is_asked_to_open_one(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/suite')
            ->assertRedirect(route('suite.create'));
    }

    public function test_a_workspace_opened_from_the_browser_lands_on_the_launcher(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)
            ->post('/suite/create', ['name' => 'Shwe Swan Trading', 'category' => 'wholesale'])
            ->assertRedirect(route('suite.home'));

        $launcher = $this->actingAs($owner)->get('/suite')->assertOk();

        $launcher->assertSee('Shwe Swan Trading');
        $launcher->assertSee('Owner');
        // The two apps a wholesaler opens with, and one shelf heading.
        $launcher->assertSee(SuiteApps::name(SuiteApps::BOOKS));
        $launcher->assertSee(SuiteApps::name(SuiteApps::CRM));
        // A promised app with nothing behind it must not read as available.
        $launcher->assertSee('Not open yet');
    }

    public function test_a_seat_in_one_workspace_cannot_be_pointed_at_another(): void
    {
        $mine = $this->workspace('My Shop');
        $theirs = $this->workspace('Somebody Else');

        $this->actingAs($mine->owner)
            ->get('/suite?workspace='.$theirs->workspace->id)
            ->assertRedirect(route('suite.home'));

        $this->actingAs($mine->owner)
            ->get('/suite')
            ->assertOk()
            ->assertSee('My Shop')
            ->assertDontSee('Somebody Else');
    }

    public function test_an_app_the_workspace_never_opened_refuses_its_screen(): void
    {
        $seat = $this->workspace('Counter Shop', 'retail');

        // A retail profile opens Books, the counter and CRM — not the help desk.
        $this->actingAs($seat->owner)
            ->get('/suite/app/'.SuiteApps::DESK)
            ->assertRedirect(route('suite.home'))
            ->assertSessionHas('suite_notice');

        $this->actingAs($seat->owner)
            ->get('/suite/app/'.SuiteApps::CRM)
            ->assertOk()
            ->assertSee(SuiteApps::name(SuiteApps::CRM));
    }

    public function test_a_viewer_cannot_give_somebody_a_seat(): void
    {
        $seat = $this->workspace('Ledger House');

        $viewer = User::factory()->create();
        SuiteMember::query()->create([
            'workspace_id' => $seat->workspace->id,
            'user_id' => $viewer->id,
            'role' => SuiteMember::ROLE_VIEWER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        $this->actingAs($viewer)
            ->post('/suite/members', ['username' => 'someone', 'role' => 'admin'])
            ->assertSessionHasErrors('member');

        // Two seats: the owner and the viewer. The refused invite added no third.
        $this->assertSame(2, SuiteMember::query()->where('workspace_id', $seat->workspace->id)->count());
    }

    public function test_a_viewer_cannot_move_an_app_switch(): void
    {
        $seat = $this->workspace('Quiet Shop');

        $viewer = User::factory()->create();
        SuiteMember::query()->create([
            'workspace_id' => $seat->workspace->id,
            'user_id' => $viewer->id,
            'role' => SuiteMember::ROLE_VIEWER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        $this->actingAs($viewer)
            ->post('/suite/apps/'.SuiteApps::CRM.'/toggle', ['open' => '0'])
            ->assertForbidden();

        $this->assertTrue(
            DB::connection('business')->table('organization_applications')
                ->where('workspace_id', $seat->workspace->id)
                ->where('app', SuiteApps::CRM)
                ->where('status', 'enabled')
                ->exists()
        );
    }

    public function test_an_owner_closes_an_app_and_it_stops_opening(): void
    {
        $seat = $this->workspace('Trim Shop');

        $this->actingAs($seat->owner)
            ->post('/suite/apps/'.SuiteApps::CRM.'/toggle', ['open' => '0'])
            ->assertRedirect();

        $this->actingAs($seat->owner)
            ->get('/suite/app/'.SuiteApps::CRM)
            ->assertRedirect(route('suite.home'));

        // The tile stays on the shelf — an owner has to see it to open it again.
        $this->actingAs($seat->owner)->get('/suite')->assertOk()->assertSee('Switched off');
    }

    public function test_app_settings_are_saved_and_read_back_by_the_app(): void
    {
        $seat = $this->workspace('Form Shop');

        $this->actingAs($seat->owner)
            ->patch('/suite/settings/'.SuiteApps::CRM, [
                'settings' => ['web_to_lead' => '1', 'web_to_lead_owner' => '4'],
            ])
            ->assertRedirect();

        $row = DB::table('suite_settings')
            ->where('workspace_id', $seat->workspace->id)
            ->where('app', SuiteApps::CRM)
            ->first();

        $this->assertNotNull($row);
        $stored = json_decode((string) $row->settings, true);
        $this->assertTrue((bool) $stored['web_to_lead']);
        $this->assertSame(4, (int) $stored['web_to_lead_owner']);
    }

    public function test_a_setting_the_app_never_promised_is_refused(): void
    {
        $seat = $this->workspace('Typo Shop');

        $this->actingAs($seat->owner)
            ->patch('/suite/settings/'.SuiteApps::CRM, [
                'settings' => ['nonsense_key' => 'yes'],
            ])
            ->assertSessionHasErrors('settings');
    }

    public function test_an_app_keeps_its_options_in_the_app_has_nothing_to_set_here(): void
    {
        $seat = $this->workspace('Journal Shop');

        // Books stores its configuration in real columns, so the schema is empty
        // and the screen says that instead of offering a bag of loose JSON.
        $this->actingAs($seat->owner)
            ->get('/suite/settings/'.SuiteApps::BOOKS)
            ->assertOk()
            ->assertSee('nothing to set from here');
    }

    public function test_starring_an_app_brings_it_into_the_front_row(): void
    {
        $seat = $this->workspace('Busy Shop');

        $this->assertStringNotContainsString('Your apps', $this->actingAs($seat->owner)->get('/suite')->content());

        $this->actingAs($seat->owner)
            ->post('/suite/apps/'.SuiteApps::CRM.'/favorite', ['favorite' => '1'])
            ->assertRedirect();

        $this->actingAs($seat->owner)->get('/suite')->assertOk()->assertSee('Your apps');

        $this->actingAs($seat->owner)
            ->post('/suite/apps/'.SuiteApps::CRM.'/favorite', ['favorite' => '0'])
            ->assertRedirect();

        $this->assertStringNotContainsString('Your apps', $this->actingAs($seat->owner)->get('/suite')->content());
    }

    public function test_the_apps_page_shelves_everything_the_suite_promises(): void
    {
        $seat = $this->workspace('Shelf Shop');

        $page = $this->actingAs($seat->owner)->get('/suite/apps')->assertOk();

        // The six that run, and the ones that only have an API behind them.
        $page->assertSee(SuiteApps::name(SuiteApps::BOOKS))
            ->assertSee(SuiteApps::name(SuiteApps::HELP_CENTER))
            ->assertSee('Recruit')
            ->assertSee('Uptime')
            ->assertSee('AI Assistant');

        // Every promise is listed, so the page says how many there are.
        $page->assertSee((string) count(SuiteApps::CATALOG));
    }

    public function test_the_apps_page_narrows_to_what_a_member_types(): void
    {
        $seat = $this->workspace('Search Shop');

        // "counter" is in the Gold POS blurb, and in nothing the HR shelf sells.
        $this->actingAs($seat->owner)
            ->get('/suite/apps?q=counter')
            ->assertOk()
            ->assertSee(SuiteApps::name(SuiteApps::GOLD_POS))
            ->assertDontSee('Recruit');
    }

    public function test_the_apps_page_keeps_an_app_that_is_not_open_reachable(): void
    {
        $seat = $this->workspace('Quiet Desk');

        // The rail sends a closed app here rather than refusing it outright.
        $this->actingAs($seat->owner)
            ->get('/suite/apps?app='.SuiteApps::DESK)
            ->assertOk()
            ->assertSee(SuiteApps::name(SuiteApps::DESK))
            ->assertSee('All apps');
    }

    public function test_every_screen_the_shell_offers_renders(): void
    {
        $seat = $this->workspace('Whole Shop');

        foreach ([
            '/suite',
            '/suite/apps',
            '/suite/apps?'.http_build_query(['q' => 'ledger', 'shelf' => 'finance', 'app' => SuiteApps::BOOKS]),
            '/suite/members',
            '/suite/organization',
            '/suite/plans',
            '/suite/settings/'.SuiteApps::CRM,
            '/suite/app/'.SuiteApps::BOOKS,
        ] as $path) {
            $this->actingAs($seat->owner)->get($path)->assertOk();
        }
    }

    public function test_a_promised_app_opens_its_own_honest_page(): void
    {
        $seat = $this->workspace('Promise Shop');
        $soon = SuiteApps::planned()[0];

        // A tile is never a dead end, and the page it opens says plainly that the
        // app is a promise: it holds no figures, because no query stands behind it.
        $html = $this->actingAs($seat->owner)->get('/suite/preview/'.$soon)->assertOk()->content();

        $this->assertStringContainsString('Not open yet', $html);
        $this->assertStringContainsString('Planned', $html);
        $this->assertStringNotContainsString('su-table', $html);

        // The shelf links the same way, so the launcher and the rail agree.
        $this->assertStringContainsString(
            'href="'.route('suite.preview', ['promise' => $soon]).'"',
            $this->actingAs($seat->owner)->get('/suite')->content(),
        );

        // A name Atutu has not promised is refused, and a built app is sent to the
        // app itself rather than served twice under two addresses.
        $this->actingAs($seat->owner)->get('/suite/preview/never-offered-here')->assertNotFound();
        $this->actingAs($seat->owner)->get('/suite/preview/'.SuiteApps::BOOKS)
            ->assertRedirect('/suite/app/'.SuiteApps::BOOKS);
    }

    public function test_the_shell_carries_the_rail_the_module_menu_and_four_numbers(): void
    {
        $seat = $this->workspace('Rail Shop');

        $html = $this->actingAs($seat->owner)->get('/suite')->content();
        $doc = $this->dom($html);

        // The rail is icons only: Dashboard, the guide, the whole promise list, the
        // apps that run here, the three the suite has only promised so far, and the
        // account the avatar menu opens under them.
        $this->assertSame(
            4 + count(SuiteApps::slugs()) + count(SuiteApps::planned()),
            $this->tally($doc, 'rail-item')
        );
        $this->assertSame(4, $this->tally($doc, 'stat'));

        // An icon rail with no labels names itself two ways: for the pointer in
        // data-tip, which the shell script turns into the floating bubble, and for
        // the keyboard in aria-label. A native title tooltip would sit beside both.
        $this->assertStringNotContainsString(' title="', $this->between($html, '<aside', '</aside>'));
        $this->assertStringContainsString('data-tip="All apps"', $html);
        $this->assertStringContainsString('aria-label="All apps"', $html);

        // The four numbers and the rail are drawn, not left to a font.
        $this->assertStringContainsString('<svg', $this->between($html, 'class="stat-grid', '</section>'));
        $this->assertStringContainsString('<svg', $this->between($html, 'suite-rail-nav', 'suite-rail-foot'));
    }

    public function test_a_desk_holding_a_token_hands_its_member_straight_into_the_suite(): void
    {
        $seat = $this->workspace('Golden Valley');

        $this->freshDesk();

        $entry = $this->postJson('/api/v1/suite/web-entry', [], [
            'Authorization' => 'Bearer '.$this->bearer($seat->owner),
        ])->assertOk()->json('data.url');

        // The token that cut the ticket is put down before it is spent, so what
        // opens the launcher can only be the session the ticket started.
        $this->freshDesk();

        $this->get($entry)->assertRedirect(route('suite.home'));
        $this->assertAuthenticatedAs($seat->owner);

        $this->freshDesk();

        $this->get('/suite')->assertOk()->assertSee('Golden Valley');
    }

    public function test_a_hand_off_ticket_is_good_for_exactly_one_read(): void
    {
        $seat = $this->workspace('Valley Two');

        $this->freshDesk();

        $entry = $this->postJson('/api/v1/suite/web-entry', [], [
            'Authorization' => 'Bearer '.$this->bearer($seat->owner),
        ])->assertOk()->json('data.url');

        $this->freshDesk();
        $this->get($entry)->assertRedirect(route('suite.home'));

        // A tab left on the address, a browser history entry, a paste to a
        // friend: the second ask gets the sign-in door, never a second session.
        $this->freshDesk();
        $this->get($entry)->assertRedirect(route('merchant.login'));
    }

    public function test_a_forged_ticket_opens_nothing_and_signs_nobody_in(): void
    {
        $this->get('/suite/entry/'.str_repeat('ab', 32))
            ->assertRedirect(route('merchant.login'));

        $this->assertGuest();
    }

    public function test_the_hand_off_lands_on_the_workspace_the_desk_was_showing(): void
    {
        $seat = $this->workspace('My Shop');

        // The newer shop is the one the suite would pick on its own, so the
        // pointer below only lands on My Shop if the ticket really carried it.
        $this->actingAs($seat->owner)
            ->post('/suite/create', ['name' => 'Second Shop'])
            ->assertRedirect(route('suite.home'));

        $first = SuiteWorkspace::query()->where('name', 'My Shop')->firstOrFail();

        $this->freshDesk();

        $entry = $this->postJson('/api/v1/suite/web-entry', ['workspace' => $first->id], [
            'Authorization' => 'Bearer '.$this->bearer($seat->owner),
        ])->assertOk()->json('data.url');

        $this->freshDesk();
        $this->get($entry)->assertRedirect(route('suite.home'));

        // The pointer is what the ticket carried; the switcher on the launcher
        // would list both of this person's shops whatever it says.
        $this->assertSame((int) $first->id, (int) session(EnsureSuiteWebWorkspace::SESSION_KEY));

        $this->freshDesk();

        $this->get('/suite')
            ->assertOk()
            ->assertSee('My Shop');
    }

    public function test_a_ticket_cannot_be_cut_for_a_workspace_the_caller_has_no_seat_in(): void
    {
        $mine = $this->workspace('Own Counter');
        $theirs = $this->workspace('Somebody Else');

        $this->freshDesk();

        $this->postJson('/api/v1/suite/web-entry', ['workspace' => $theirs->workspace->id], [
            'Authorization' => 'Bearer '.$this->bearer($mine->owner),
        ])->assertForbidden();
    }

    public function test_a_desk_with_no_token_cannot_cut_a_ticket(): void
    {
        $this->postJson('/api/v1/suite/web-entry')->assertUnauthorized();
    }

    /**
     * Put the test process back to how a browser starts one: no guard already
     * resolved, and the session guard as the default rather than whichever one
     * the last request happened to authenticate through.
     */
    private function freshDesk(): void
    {
        $this->app['auth']->shouldUse('web');
        $this->app['auth']->forgetGuards();
    }

    private function dom(string $html): \DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $doc;
    }

    /**
     * How many elements carry this exact class, counted the way the sheet targets them.
     */
    private function tally(\DOMDocument $doc, string $class): int
    {
        $xp = new \DOMXPath($doc);

        return $xp->query('//*[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]')->length;
    }

    private function between(string $haystack, string $from, string $to): string
    {
        $start = strpos($haystack, $from);
        $this->assertIsInt($start, 'The markup has no ['.$from.'] to count from.');
        $end = strpos($haystack, $to, $start);
        $this->assertIsInt($end, 'The markup never closes ['.$to.'].');

        return substr($haystack, $start, $end - $start + strlen($to));
    }

    /**
     * A real bearer token, the way the web shell holds one. Sanctum's acting-as
     * double would leave the person authenticated for the web requests too, and
     * the whole point of a hand-off is that only the ticket opens the door.
     */
    private function bearer(User $user): string
    {
        return $user->createToken('atutu-web')->plainTextToken;
    }

    /**
     * A workspace plus the person who owns it, shaped the way the create screen
     * leaves it: the apps the profile opened, the owner seat, the starter set.
     */
    private function workspace(string $name, string $category = 'services'): object
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)->post('/suite/create', [
            'name' => $name,
            'category' => $category,
        ])->assertRedirect(route('suite.home'));

        $workspace = SuiteWorkspace::query()->where('name', $name)->firstOrFail();
        $member = SuiteMember::query()->where('workspace_id', $workspace->id)->firstOrFail();

        return (object) ['owner' => $owner, 'workspace' => $workspace, 'member' => $member];
    }
}
