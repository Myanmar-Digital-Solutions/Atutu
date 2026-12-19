<?php

namespace Tests\Feature\Assistant;

use App\Modules\Assistant\Models\AssistantThread;
use App\Modules\Assistant\Models\AssistantTurn;
use App\Modules\Assistant\Support\GuideLink;
use App\Modules\Assistant\Support\HelpCatalog;
use App\Modules\Authorization\Services\PermissionService;
use App\Modules\Authorization\Support\PermissionCatalog;
use App\Modules\People\Services\AttendanceService;
use App\Modules\People\Services\LeaveService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The guide desk as a person standing in a workspace meets it.
 *
 * What matters is not that an answer arrives but that it arrives honestly: the
 * thread belongs to the seat that asked for it, a figure is the number the screen
 * itself shows, and a door the seat cannot open is described instead of linked.
 */
class GuideDeskTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // The guide reads app screens, and a workspace holding no subscription has
        // none open; everything here but the paywall test is about the desk itself.
        config(['atutu.suite.require_paid_plan' => false]);

        Cache::flush();

        $this->owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => $this->owner->id,
        ]);

        $this->seat($this->owner, SuiteMember::ROLE_OWNER);

        $this->actingAs($this->owner);
    }

    public function test_the_desk_opens_without_a_thread_and_offers_only_answers_it_has(): void
    {
        $page = $this->get('/suite/helper')->assertOk()->assertSee('Guide', false);

        foreach (HelpCatalog::suggestions() as $suggestion) {
            $page->assertSee($suggestion, false);
        }

        $this->assertSame(0, AssistantThread::query()->count(), 'Opening the desk must not mint a thread.');
    }

    public function test_the_guide_is_reachable_by_a_workspace_the_suite_would_otherwise_turn_away(): void
    {
        config(['atutu.suite.require_paid_plan' => true]);

        // Nothing here holds a plan: an app desk is bounced to the launcher with the
        // commercial reason…
        $this->get('/suite/app/'.SuiteApps::PEOPLE)
            ->assertRedirect(route('suite.home'))
            ->assertSessionHas('suite_notice', SuiteApps::name(SuiteApps::PEOPLE).' needs a paid Business Suite plan. Choose one from Plans and billing.');

        // …and the guide, which is how a person finds out what to buy, is not.
        $this->get('/suite/helper')
            ->assertOk()
            ->assertSee('No model, no network, no keys', false);
    }

    public function test_a_question_kept_on_a_thread_is_read_back_with_its_doors_decided_again(): void
    {
        $this->post('/suite/helper/ask', ['question' => 'How do I approve a leave request?'])
            ->assertRedirect(route('suite.helper', ['t' => AssistantThread::query()->sole()->id]));

        $turn = AssistantTurn::query()->sole();

        $this->assertSame('How do I approve a leave request?', $turn->question);
        $this->assertSame('approve-leave', $turn->entry_key);
        $this->assertNotEmpty($turn->payload['steps']);
        $this->assertArrayNotHasKey('links', $turn->payload, 'A door may not be stored; it is decided when the thread is read.');

        $this->get('/suite/helper?t='.$turn->thread_id)
            ->assertOk()
            ->assertSee('Approve or reject a leave request', false)
            ->assertSee('Open People', false);
    }

    public function test_a_figure_is_the_number_the_screen_shows_not_one_the_guide_composed(): void
    {
        $answer = $this->ask('How many people are on leave today?');

        $this->assertSame('data', $answer['kind']);
        $this->assertSame('on_leave', $answer['key']);
        $this->assertSame('screen', $answer['read_from']);

        // The same words and the same count the People desk quotes, from the one
        // service that counts them, cut on the one clock that desk uses. The
        // workspace runs its own timezone (AttendanceService::today), so asking
        // bare now() here compares the answer against the UTC day and disagrees
        // with the screen for hours on either side of local midnight.
        $context = app(SuiteContext::class);
        $context->set($this->workspace, SuiteMember::query()->where('user_id', $this->owner->id)->sole());

        $approved = app(LeaveService::class)->approvedOn(app(AttendanceService::class)->today($context));

        $this->assertSame($approved['predicate'], $answer['predicate']);
        $this->assertSame((string) $approved['count'], $answer['metrics'][0]['value']);
    }

    public function test_an_enhanced_form_gets_one_finished_row_and_learns_the_thread_it_belongs_to(): void
    {
        $reply = $this->post('/suite/helper/ask', [
            'question' => 'How do I send an invoice?',
            'partial' => '1',
        ])->assertOk();

        $this->assertSame((string) AssistantThread::query()->sole()->id, $reply->headers->get('X-Guide-Thread'));

        $reply->assertSee('guide-answer', false)->assertDontSee('suite-canvas', false);
    }

    public function test_a_client_rendering_its_own_screen_is_handed_the_answer_as_data(): void
    {
        $json = $this->postJson('/suite/helper/ask', ['question' => 'How do I add someone to the roster?'])
            ->assertOk()
            ->json();

        $this->assertSame('How do I add someone to the roster?', $json['turn']['question']);
        $this->assertSame('add-employee', $json['turn']['answer']['key']);
        $this->assertNotEmpty($json['turn']['answer']['links']);
        $this->assertSame(AssistantThread::query()->sole()->id, $json['thread']['id']);
    }

    public function test_a_seat_that_lost_a_permission_is_told_which_one_and_where_to_get_it(): void
    {
        // Once a workspace grants a key to some roles, the roles without one lose it.
        $permissions = app(PermissionService::class);
        $permissions->syncCatalogue();
        $permissions->grant($this->workspace, SuiteApps::BOOKS, SuiteMember::ROLE_AGENT, 'ledger.post');

        $manager = User::factory()->create();
        $this->seat($manager, SuiteMember::ROLE_MANAGER);
        $admin = User::factory()->create();
        $this->seat($admin, SuiteMember::ROLE_ADMIN);

        $locked = collect($this->askAs($manager, 'How do I post a journal entry by hand?'))
            ->firstWhere('state', GuideLink::STATE_PERMISSION);

        $this->assertNotNull($locked, 'A key granted to agents only should lock this seat out.');
        $this->assertNull($locked['url']);
        $this->assertStringContainsString(
            (string) PermissionCatalog::label(SuiteApps::BOOKS, 'ledger.post'),
            $locked['notice'],
        );

        // A manager cannot reach the permissions desk, so the guide names the key and
        // stops there rather than printing a button this seat would only bounce off.
        $this->assertNull($locked['way_out']);

        $escalated = collect($this->askAs($admin, 'How do I post a journal entry by hand?'))
            ->firstWhere('state', GuideLink::STATE_PERMISSION);

        $this->assertSame(route('suite.members'), $escalated['way_out']['url']);
    }

    public function test_an_app_the_plan_does_not_sell_is_named_with_the_way_to_buy_it(): void
    {
        config(['atutu.suite.require_paid_plan' => true]);

        $answer = $this->ask('How do I file a tax period?');

        $locked = collect($answer['links'])->firstWhere('url', null);

        $this->assertNotNull($locked);
        $this->assertStringContainsString('paid Business Suite plan', $locked['notice']);
        $this->assertSame(route('suite.plans'), $locked['way_out']['url']);
    }

    public function test_a_question_this_build_has_no_entry_for_answers_with_what_it_does_know(): void
    {
        $answer = $this->ask('what is the weather in Manila');

        $this->assertSame('capabilities', $answer['kind']);
        $this->assertNotEmpty($answer['capabilities']);
        $this->assertSame(route('suite.home'), $answer['links'][0]['url']);
        $this->assertStringContainsString('will not guess', $answer['summary']);
    }

    public function test_the_guide_never_asks_anything_outside_this_machine(): void
    {
        Http::fake();

        $this->get('/suite/helper')->assertOk();
        $this->ask('How do I approve a leave request?');
        $this->ask('How many people are on leave today?');

        Http::assertNothingSent();
    }

    public function test_a_thread_belongs_to_the_seat_that_asked_and_to_nobody_else(): void
    {
        $this->post('/suite/helper/ask', ['question' => 'How do I approve a leave request?']);
        $mine = AssistantThread::query()->sole();

        $stranger = User::factory()->create();
        $this->seat($stranger, SuiteMember::ROLE_OWNER);

        $this->actingAs($stranger)->get('/suite/helper?t='.$mine->id)
            ->assertOk()
            ->assertDontSee('Approve or reject a leave request', false);
    }

    public function test_starting_over_forgets_ones_own_thread_and_no_other(): void
    {
        $this->post('/suite/helper/ask', ['question' => 'How do I approve a leave request?']);
        $kept = AssistantThread::query()->create(['member_id' => AssistantTurn::query()->sole()->member_id]);
        $thread = AssistantThread::query()->whereKeyNot($kept->id)->sole();

        $this->delete('/suite/helper/thread', ['thread' => $thread->id])
            ->assertRedirect(route('suite.helper'));

        // The transcripts live on the tenant schema, so that is where the row is gone.
        $this->assertDatabaseMissing('assistant_threads', ['id' => $thread->id], 'business');
        $this->assertDatabaseHas('assistant_threads', ['id' => $kept->id], 'business');
    }

    public function test_a_question_too_long_or_blank_is_refused_before_it_reaches_the_guide(): void
    {
        // A browser form is sent back to the box it came from rather than answered
        // with a status code; the thread count is what proves nothing was written.
        $this->post('/suite/helper/ask', ['question' => str_repeat('leave ', 200)])
            ->assertRedirect()
            ->assertSessionHasErrors('question');

        $this->post('/suite/helper/ask', ['question' => '   '])
            ->assertRedirect()
            ->assertSessionHasErrors('question');

        $this->assertSame(0, AssistantThread::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(string $question, ?User $as = null): array
    {
        $call = $this->actingAs($as ?? $this->owner)->postJson('/suite/helper/ask', ['question' => $question]);

        return $call->assertOk()->json('turn.answer');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function askAs(User $as, string $question): array
    {
        return (array) ($this->ask($question, $as)['links'] ?? []);
    }

    private function seat(User $user, string $role): SuiteMember
    {
        return SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }
}
