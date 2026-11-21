<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Party;
use App\Modules\Crm\Models\Lead;
use App\Modules\Desk\Models\Ticket;
use App\Modules\HelpCenter\Models\Article;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuitePortal;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The suite's public face: the answers a shop publishes, the form a customer
 * files without a seat, and the lead a website hands over.
 *
 * These are written from the street inward. Nothing may be readable just
 * because it was guessed — a draft, a private shelf, another workspace's
 * number, somebody's pipeline — and nothing a stranger may send may say more
 * than the shop chose to accept.
 */
class SuitePortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_published_answer_is_readable_from_the_street_and_a_draft_is_not(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $shelf = $this->category('Deliveries');
        $private = $this->category('Driver rota', false);

        $published = $this->article($shelf['id'], 'How late can a parcel arrive?', 'Nine at night, unless the road is shut.', publish: true);
        $also = $this->article($shelf['id'], 'Which days do you deliver?', 'Every morning but Wednesday.', publish: true);
        $draft = $this->article($shelf['id'], 'The refund rule we have not agreed', 'Not for readers yet.');
        $quiet = $this->article($private['id'], 'Where the spare keys live', 'Behind the second drawer.');

        // The door is shut until the shop opens it, and a shut door says nothing.
        $this->getJson($this->portal($workspace, 'help/categories'))->assertNotFound();

        $this->open($workspace, 'help-center', ['portal_open' => true]);

        $front = $this->getJson($this->portal($workspace))->assertOk()->json('data');
        $this->assertSame($workspace->name, $front['workspace']['name']);
        $this->assertTrue($front['open']['help_center']);
        $this->assertFalse($front['open']['desk']);

        $shelves = $this->getJson($this->portal($workspace, 'help/categories'))->assertOk()->json('data.categories');
        $this->assertCount(1, $shelves, 'A shelf written for the team is not on the public list.');
        $this->assertSame('Deliveries', $shelves[0]['name']);
        $this->assertSame(2, $shelves[0]['articles_count'], 'Only published answers count on a shelf.');

        $rows = $this->getJson($this->portal($workspace, 'help/articles'))->assertOk()->json('data');
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]['body'], 'A list carries titles, not the whole answer.');
        $this->assertArrayNotHasKey('author', $rows[0], 'A stranger is not told which staff member wrote it.');

        $found = $this->getJson($this->portal($workspace, 'help/articles?q=parcel'))->assertOk()->json('data');
        $this->assertSame([$published['slug']], array_column($found, 'slug'));

        $this->assertSame(
            [],
            $this->getJson($this->portal($workspace, 'help/articles?q=spare%20keys'))->assertOk()->json('data'),
            'The search must not reach a private shelf.',
        );

        $read = $this->getJson($this->portal($workspace, 'help/articles/'.$published['slug']))
            ->assertOk()
            ->json('data.article');
        $this->assertSame('Nine at night, unless the road is shut.', $read['body']);
        $this->assertSame(1, $read['views']);
        $this->assertSame('Deliveries', $read['category']['name']);

        $again = $this->getJson($this->portal($workspace, 'help/articles/'.$also['slug']))->assertOk();
        $this->assertSame(1, $again->json('data.article.views'));

        // A draft and a private shelf answer as an answer that never existed.
        $this->getJson($this->portal($workspace, 'help/articles/'.$draft['id']))->assertNotFound();
        $this->getJson($this->portal($workspace, 'help/articles/'.$quiet['id']))->assertNotFound();

        // And so does another workspace, even with its own door wide open.
        [$neighbour] = $this->workspace();
        $this->open($neighbour, 'help-center', ['portal_open' => true]);
        $this->getJson($this->portal($neighbour, 'help/articles/'.$published['slug']))->assertNotFound();
        $this->assertSame([], $this->getJson($this->portal($neighbour, 'help/articles'))->assertOk()->json('data'));

        $this->postJson($this->portal($workspace, 'help/articles/'.$published['id'].'/feedback'), ['helpful' => true])
            ->assertOk()
            ->assertJsonPath('data.helpful_count', 1);

        $this->assertSame(1, (int) Article::query()->findOrFail($published['id'])->helpful_count);

        Sanctum::actingAs($owner);
        $this->postJson($this->help('articles/'.$quiet['id'].'/publish'))->assertOk();

        $this->getJson($this->portal($workspace, 'help/articles/'.$quiet['id']))->assertNotFound();
    }

    public function test_a_stranger_files_a_ticket_and_follows_it_with_their_own_address(): void
    {
        [$workspace, $owner] = $this->workspace();

        $this->postJson($this->portal($workspace, 'desk/tickets'), [
            'name' => 'Thida Aung',
            'email' => 'Thida.Aung@example.com',
            'subject' => 'Two chairs arrived broken',
            'body' => 'The legs were snapped inside the carton.',
        ])->assertNotFound();

        $this->open($workspace, 'desk', ['public_intake' => true]);

        $this->postJson($this->portal($workspace, 'desk/tickets'), [
            'name' => 'Thida Aung',
            'email' => 'Thida.Aung@example.com',
            'subject' => 'Two chairs arrived broken',
            'body' => 'The legs were snapped inside the carton.',
            SuitePortal::HONEYPOT => 'http://spam.example',
        ])->assertUnprocessable();

        $this->assertSame(0, Ticket::query()->count());

        $this->postJson($this->portal($workspace, 'desk/tickets'), [
            'name' => 'Thida Aung',
            'email' => 'Thida.Aung@example.com',
            'company' => 'Riverside Cafe',
            'subject' => 'Two chairs arrived broken',
            'body' => 'The legs were snapped inside the carton.',
            // Urgency is the team's call, not the sender's.
            'priority' => 'urgent',
        ])->assertCreated()->assertJsonPath('data.received', true);

        $reference = (string) Ticket::query()->latest('id')->value('number');
        $ticket = Ticket::query()->where('number', $reference)->firstOrFail();

        $this->assertSame(Ticket::CHANNEL_PORTAL, $ticket->channel);
        $this->assertSame(Ticket::PRIORITY_MEDIUM, $ticket->priority, 'A form cannot raise its own urgency.');
        $this->assertNull($ticket->created_by, 'Nobody holding a seat filed this.');
        $this->assertSame('thida.aung@example.com', strtolower((string) $ticket->party?->email));
        $this->assertSame('Riverside Cafe', $ticket->party?->company);

        // The same address writing again is the same contact, not a second row.
        $this->postJson($this->portal($workspace, 'desk/tickets'), [
            'name' => 'Thida Aung',
            'email' => 'THIDA.AUNG@example.com',
            'subject' => 'And the third chair',
            'body' => 'One more leg, same carton.',
        ])->assertCreated();

        $this->assertSame(1, Party::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame(2, Ticket::query()->where('workspace_id', $workspace->id)->count());

        $later = Ticket::query()->where('subject', 'And the third chair')->firstOrFail();
        $this->assertSame((int) $ticket->party_id, (int) $later->party_id);

        Sanctum::actingAs($owner);

        $queue = $this->getJson($this->desk('tickets?channel=portal'))->assertOk()->json('data');
        $this->assertSame(
            ['And the third chair', 'Two chairs arrived broken'],
            collect($queue)->pluck('subject')->sort()->values()->all(),
        );

        $this->postJson($this->desk('tickets/'.$ticket->id.'/threads'), [
            'kind' => 'reply',
            'body' => 'A replacement leaves tomorrow morning.',
        ])->assertCreated();

        $this->postJson($this->desk('tickets/'.$ticket->id.'/threads'), [
            'kind' => 'note',
            'body' => 'The warehouse mislabelled this carton again.',
        ])->assertCreated();

        // The writer reads what was said to them, and only with their own address.
        $track = $this->getJson($this->portal($workspace, 'desk/tickets/'.$reference.'?email=thida.aung@example.com'))
            ->assertOk();

        $this->assertSame('open', $track->json('data.ticket.status'));
        $this->assertSame('A replacement leaves tomorrow morning.', $track->json('data.replies.0.body'));
        $this->assertStringNotContainsString('warehouse', (string) json_encode($track->json('data')));
        $this->assertNull($track->json('data.ticket.resolution'));

        $this->getJson($this->portal($workspace, 'desk/tickets/'.$reference.'?email=nobody@example.com'))
            ->assertNotFound();
        $this->getJson($this->portal($workspace, 'desk/tickets/TCK-999999?email=thida.aung@example.com'))
            ->assertNotFound();
        $this->getJson($this->portal($workspace, 'desk/tickets/'.$ticket->id.'?email=thida.aung@example.com'))
            ->assertNotFound();

        $this->getJson($this->portal($workspace, 'desk/tickets/'.$later->number.'?email=Thida.Aung@example.com'))
            ->assertOk();

        Sanctum::actingAs($owner);
        $this->postJson($this->desk('tickets/'.$ticket->id.'/resolve'), [
            'resolution' => 'Two new chairs sent by the morning van.',
        ])->assertOk();

        $resolved = $this->getJson($this->portal($workspace, 'desk/tickets/'.$reference.'?email=thida.aung@example.com'))
            ->assertOk();

        $this->assertSame('resolved', $resolved->json('data.ticket.status'));
        $this->assertSame('Two new chairs sent by the morning van.', $resolved->json('data.ticket.resolution'));
    }

    public function test_a_web_form_fills_the_pipeline_without_saying_what_is_in_it(): void
    {
        [$workspace, $owner] = $this->workspace();

        $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'Kyaw Min',
            'email' => 'kyaw@example.com',
        ])->assertNotFound();

        $this->open($workspace, 'crm', ['web_to_lead' => true]);

        // An address or a number: a lead nobody can answer is not a lead.
        $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'Kyaw Min',
            'message' => 'Do you deliver to Mandalay?',
        ])->assertUnprocessable();

        $first = $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'Kyaw Min',
            'company' => 'Mann Yadanapon Books',
            'email' => 'kyaw@example.com',
            'phone' => '09770001122',
            'message' => 'Do you deliver to Mandalay?',
        ])->assertCreated();

        // The answer says only that the message arrived.
        $this->assertSame(['received' => true], $first->json('data'));

        $lead = Lead::query()->firstOrFail();
        $this->assertSame('website', $lead->source);
        $this->assertSame(Lead::STATUS_NEW, $lead->status);
        $this->assertNull($lead->owner_member_id);
        $this->assertStringContainsString('Do you deliver to Mandalay?', (string) $lead->notes);

        // The same person pressing send twice is not filed twice, and is not told
        // they had been filed once.
        $again = $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'Kyaw Min',
            'email' => 'kyaw@example.com',
            'message' => 'Still there?',
        ])->assertCreated();

        $this->assertSame($first->json('data'), $again->json('data'));
        $this->assertSame(1, Lead::query()->count());

        // A stranger cannot choose their own source, status or expected value.
        $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'Zaw Win',
            'email' => 'zaw@example.com',
            'source' => 'referral',
            'status' => 'qualified',
            'value' => 900000,
        ])->assertCreated();

        $second = Lead::query()->where('email', 'zaw@example.com')->firstOrFail();
        $this->assertSame('website', $second->source);
        $this->assertSame(Lead::STATUS_NEW, $second->status);
        $this->assertSame(0, (int) $second->value);

        // When the shop names the seat that answers the form, the lead starts there.
        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $this->open($workspace, 'crm', ['web_to_lead' => true, 'web_to_lead_owner' => (int) $agent->id]);

        $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'Hla Hla',
            'email' => 'hlahla@example.com',
        ])->assertCreated();

        $this->assertSame(
            (int) $agent->id,
            (int) Lead::query()->where('email', 'hlahla@example.com')->value('owner_member_id'),
        );

        // A seat that has gone leaves the lead in the queue rather than losing it.
        $this->open($workspace, 'crm', ['web_to_lead' => true, 'web_to_lead_owner' => 999999]);

        $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'Nay Lin',
            'phone' => '09775554433',
        ])->assertCreated();

        $this->assertNull(Lead::query()->where('name', 'Nay Lin')->value('owner_member_id'));

        $this->postJson($this->portal($workspace, 'crm/leads'), [
            'name' => 'A Bot',
            'email' => 'bot@example.com',
            SuitePortal::HONEYPOT => 'click-here.example',
        ])->assertUnprocessable();

        $this->assertSame(4, Lead::query()->count());

        Sanctum::actingAs($owner);
        $this->assertCount(4, $this->getJson($this->crm('leads'))->assertOk()->json('data'));
    }

    public function test_the_public_door_closes_on_a_busy_address(): void
    {
        [$workspace] = $this->workspace();

        $this->open($workspace, 'desk', ['public_intake' => true]);

        config(['atutu.limits.suite_portal_writes' => 2]);

        $body = [
            'name' => 'Soe Lin',
            'email' => 'soe@example.com',
            'subject' => 'The van has not come',
            'body' => 'It was due at eight this morning.',
        ];

        $this->postJson($this->portal($workspace, 'desk/tickets'), $body)->assertCreated();
        $this->postJson($this->portal($workspace, 'desk/tickets'), $body)->assertCreated();

        $this->postJson($this->portal($workspace, 'desk/tickets'), $body)->assertStatus(429);

        $this->assertSame(2, Ticket::query()->count());

        // One form being shouted at does not close the reading room.
        $this->getJson($this->portal($workspace, 'help/articles'))->assertNotFound();
        $this->getJson($this->portal($workspace))->assertOk();
    }

    public function test_a_closed_door_says_the_same_thing_as_a_shop_that_never_was(): void
    {
        [$workspace] = $this->workspace();

        $this->getJson($this->portal($workspace, 'help/articles'))->assertNotFound();
        $this->getJson($this->portal($workspace, 'desk/tickets/TCK-1001?email=a@example.com'))->assertNotFound();
        $this->postJson($this->portal($workspace, 'crm/leads'), ['name' => 'Nobody', 'email' => 'a@b.com'])->assertNotFound();

        // A shop that keeps no public pages still answers its own front desk.
        $this->getJson($this->portal($workspace))->assertOk();

        $this->getJson('/api/v1/suite/portal/there-is-no-shop-here')->assertNotFound();
        $this->getJson('/api/v1/suite/portal/there-is-no-shop-here/help/articles')->assertNotFound();
        $this->postJson('/api/v1/suite/portal/there-is-no-shop-here/crm/leads', ['name' => 'Nobody'])->assertNotFound();
    }

    /**
     * Open one door of one workspace the way its owner would.
     *
     * @param  array<string, mixed>  $settings
     */
    private function open(SuiteWorkspace $workspace, string $app, array $settings): void
    {
        Sanctum::actingAs($workspace->owner);

        $this->patchJson($this->suite('settings/'.$app), ['settings' => $settings])->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function category(string $name, bool $public = true): array
    {
        return $this->postJson($this->help('categories'), [
            'name' => $name,
            'is_public' => $public,
        ])->assertCreated()->json('data.category');
    }

    /**
     * @return array<string, mixed>
     */
    private function article(int $categoryId, string $title, string $body, bool $publish = false): array
    {
        $article = $this->postJson($this->help('articles'), [
            'category_id' => $categoryId,
            'title' => $title,
            'summary' => $title,
            'body' => $body,
        ])->assertCreated()->json('data.article');

        if ($publish) {
            $this->publish((int) $article['id']);
        }

        return $article;
    }

    private function publish(int $id): void
    {
        $this->postJson($this->help('articles/'.$id.'/publish'))->assertOk();
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'portal-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Jetty Fruit Cart',
            'slug' => 'jetty-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => strtoupper((string) config('atutu.suite.currency', 'MMK')),
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner];
    }

    private function seat(SuiteWorkspace $workspace, string $role): SuiteMember
    {
        $user = User::factory()->create([
            'phone' => '0979'.random_int(1000000, 9999999),
            'username' => 'portal-seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    private function portal(SuiteWorkspace $workspace, string $path = ''): string
    {
        return '/api/v1/suite/portal/'.$workspace->slug.($path === '' ? '' : '/'.$path);
    }

    private function suite(string $path = ''): string
    {
        return '/api/v1/suite'.($path === '' ? '' : '/'.$path);
    }

    private function help(string $path = ''): string
    {
        return '/api/v1/suite/help-center'.($path === '' ? '' : '/'.$path);
    }

    private function desk(string $path = ''): string
    {
        return '/api/v1/suite/desk'.($path === '' ? '' : '/'.$path);
    }

    private function crm(string $path = ''): string
    {
        return '/api/v1/suite/crm'.($path === '' ? '' : '/'.$path);
    }
}
