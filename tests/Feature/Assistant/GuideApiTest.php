<?php

namespace Tests\Feature\Assistant;

use App\Modules\Assistant\Models\AssistantThread;
use App\Modules\Assistant\Models\AssistantTurn;
use App\Modules\Assistant\Support\GuideLink;
use App\Modules\Assistant\Support\HelpCatalog;
use App\Modules\Authorization\Services\PermissionService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The guide as a phone meets it.
 *
 * The point of these tests is that there is only one guide: a client with its own
 * rendering gets the same entry, the same figure and the same refusal the browser
 * desk does, because both ask the same service. Anything the API added on its own
 * would be a second description of the platform free to drift from the first.
 */
class GuideApiTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // Most of what is under test is the answer, not the entitlement; the paywall
        // case sets this back on for itself.
        config(['atutu.suite.require_paid_plan' => false]);

        Cache::flush();

        $this->owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => $this->owner->id,
        ]);

        $this->seat($this->owner, SuiteMember::ROLE_OWNER);

        // The keys the doors name have to exist before anything reads them: an
        // unknown key is remembered as unknown for a while, so a catalogue synced
        // afterwards would look like a permission nobody has ever configured.
        app(PermissionService::class)->syncCatalogue();

        Sanctum::actingAs($this->owner);
    }

    public function test_a_phone_is_told_what_the_guide_can_answer(): void
    {
        $body = $this->getJson('/api/v1/suite/assistant/topics')->assertOk()->json('data');

        $this->assertSame(HelpCatalog::suggestions(), $body['suggestions']);
        $this->assertSame([], $body['threads'], 'Asking what can be answered must not read a conversation.');
        $this->assertNull($body['thread']);

        $named = collect($body['topics'])->flatMap(fn (array $shelf): array => $shelf['items']);

        $this->assertSame(collect(HelpCatalog::all())->pluck('title')->sort()->values()->all(), $named->pluck('title')->sort()->values()->all());
        $this->assertSame(collect(array_keys(HelpCatalog::all()))->sort()->values()->all(), $named->pluck('key')->sort()->values()->all());
    }

    public function test_a_question_is_answered_by_the_same_service_the_desk_uses(): void
    {
        $asked = $this->postJson('/api/v1/suite/assistant/ask', [
            'question' => 'How do I approve a leave request?',
            'app' => SuiteApps::PEOPLE,
        ])->assertOk()->json('data');

        $answer = $asked['turn']['answer'];

        $this->assertSame('approve-leave', $answer['key']);
        $this->assertSame('task', $answer['kind']);
        $this->assertSame('How do I approve a leave request?', $asked['turn']['question']);
        $this->assertNotEmpty($answer['steps']);
        $this->assertNotEmpty($answer['links']);

        // The thread is the seat's own, so the next question can be asked against it.
        $this->assertSame(AssistantThread::query()->sole()->id, $asked['thread']['id']);
        $this->assertSame(1, AssistantThread::query()->sole()->turns()->count());
    }

    public function test_the_two_surfaces_cannot_describe_the_platform_differently(): void
    {
        $question = 'How do I add someone to the roster?';

        $onPhone = $this->postJson('/api/v1/suite/assistant/ask', ['question' => $question])
            ->assertOk()
            ->json('data.turn.answer');

        // `Sanctum::actingAs()` makes the API guard the default one, so the same seat
        // is the one standing at the desk: any difference below is the surfaces
        // disagreeing, never two people asking.
        $onDesk = $this->postJson('/suite/helper/ask', ['question' => $question])
            ->assertOk()
            ->json('turn.answer');

        foreach (['key', 'kind', 'title', 'summary', 'steps', 'predicate', 'source', 'read_from'] as $field) {
            $this->assertSame($onDesk[$field] ?? null, $onPhone[$field] ?? null, $field.' differs between phone and desk.');
        }

        $this->assertSame(
            collect($onDesk['links'])->map(fn (array $door): array => [$door['label'], $door['url'], $door['state']])->all(),
            collect($onPhone['links'])->map(fn (array $door): array => [$door['label'], $door['url'], $door['state']])->all(),
            'The same seat was offered different doors on two screens.',
        );
    }

    public function test_an_answer_carries_no_link_the_asking_seat_cannot_open(): void
    {
        $viewer = User::factory()->create();
        $seat = $this->seat($viewer, SuiteMember::ROLE_VIEWER);

        $permissions = app(PermissionService::class);
        $permissions->override($this->workspace, $seat, SuiteApps::BOOKS, 'ledger.post', 'deny');

        Sanctum::actingAs($viewer);

        $links = $this->postJson('/api/v1/suite/assistant/ask', [
            'question' => 'How do I post a journal entry by hand?',
            'app' => SuiteApps::BOOKS,
        ])->assertOk()->json('data.turn.answer.links');

        $locked = collect($links)->first(fn (array $door): bool => $door['url'] === null);

        $this->assertNotNull($locked, 'A seat denied a key should not be handed its screen.');
        $this->assertNotSame(GuideLink::STATE_LINK, $locked['state']);
        $this->assertNotSame('', (string) $locked['notice']);
    }

    public function test_a_thread_belongs_to_the_seat_that_asked_and_to_nobody_else(): void
    {
        $this->postJson('/api/v1/suite/assistant/ask', ['question' => 'How do I approve a leave request?'])
            ->assertOk();

        $mine = AssistantThread::query()->sole();

        $colleague = User::factory()->create();
        $this->seat($colleague, SuiteMember::ROLE_OWNER);
        Sanctum::actingAs($colleague);

        $topics = $this->getJson('/api/v1/suite/assistant/topics?thread='.$mine->id)->assertOk()->json('data');

        $this->assertNull($topics['thread'], 'Another seat’s transcript opened on this token.');
        $this->assertSame([], $topics['threads']);

        // Asking against a thread that is not yours starts your own rather than
        // appending to, or echoing back, somebody else's.
        $answered = $this->postJson('/api/v1/suite/assistant/ask', [
            'question' => 'How many people are on leave today?',
            'thread' => $mine->id,
        ])->assertOk()->json('data');

        $this->assertNotSame($mine->id, $answered['thread']['id']);
        $this->assertSame(1, AssistantTurn::query()->where('thread_id', $answered['thread']['id'])->count());
        $this->assertSame(1, AssistantTurn::query()->where('thread_id', $mine->id)->count());
    }

    public function test_a_conversation_can_be_read_back_with_its_doors_decided_again(): void
    {
        // A manager, not the owner: ownership holds every key by definition, so a
        // deny written against it would prove nothing about when the door is read.
        $manager = User::factory()->create();
        $seat = $this->seat($manager, SuiteMember::ROLE_MANAGER);
        Sanctum::actingAs($manager);

        $permissions = app(PermissionService::class);

        $asked = $this->postJson('/api/v1/suite/assistant/ask', ['question' => 'How do I approve a leave request?'])
            ->assertOk()
            ->json('data');

        $permissions->override($this->workspace, $seat, SuiteApps::PEOPLE, 'leave.review', 'deny');

        $read = $this->getJson('/api/v1/suite/assistant/topics?thread='.$asked['thread']['id'])
            ->assertOk()
            ->json('data.thread');

        $this->assertSame($asked['thread']['id'], $read['id']);
        $this->assertCount(1, $read['turns']);
        $this->assertSame('How do I approve a leave request?', $read['turns'][0]['question']);

        $locked = collect($read['turns'][0]['answer']['links'])
            ->firstWhere('state', GuideLink::STATE_PERMISSION);

        $this->assertNotNull($locked, 'A door closed after the question was asked must read closed now.');
        $this->assertNull($locked['url']);
    }

    public function test_the_guide_is_reachable_without_a_plan_and_never_leaves_the_machine(): void
    {
        config(['atutu.suite.require_paid_plan' => true]);
        Http::fake();

        // An app desk is a commercial question, so its API route answers 403…
        $this->getJson('/api/v1/suite/people')->assertForbidden();

        // …and the guide, which is how a person finds that answer out, does not.
        $this->getJson('/api/v1/suite/assistant/topics')->assertOk();
        $this->postJson('/api/v1/suite/assistant/ask', ['question' => 'How do I subscribe to a plan?'])
            ->assertOk()
            ->assertJsonPath('data.turn.answer.key', 'subscribe-plan');

        Http::assertNothingSent();
    }

    public function test_a_seat_in_no_workspace_has_nothing_to_ask_about(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/suite/assistant/topics')->assertForbidden();
        $this->postJson('/api/v1/suite/assistant/ask', ['question' => 'How do I approve a leave request?'])->assertForbidden();

        $this->assertSame(0, AssistantThread::query()->count());
    }

    public function test_a_question_too_long_to_be_a_question_is_refused(): void
    {
        // The API envelope carries field errors under error.details, not the Laravel
        // default errors bag.
        $this->postJson('/api/v1/suite/assistant/ask', ['question' => str_repeat('leave ', 200)])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['question']]]);

        $this->postJson('/api/v1/suite/assistant/ask', [])->assertStatus(422);

        // A box of spaces is not a question, and it must not leave an empty
        // conversation behind for the seat to wonder about.
        $this->postJson('/api/v1/suite/assistant/ask', ['question' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('error.details.question.0', 'The question field is required.');

        $this->assertSame(0, AssistantThread::query()->count(), 'A rejected question must not start a transcript.');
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
