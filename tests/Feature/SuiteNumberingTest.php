<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Document;
use App\Modules\Desk\Models\Ticket;
use App\Modules\HelpCenter\Models\Article;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The numbers a business hands out, and the counts it reports on.
 *
 * A document, a payment and a ticket each carry a number the workspace has to be
 * able to rely on: it must be unique, it must never be handed out twice, and it
 * must survive the row that first held it. Reading the highest number off the
 * table cannot promise that, because two requests can read the same highest
 * number and then both write the next one. These tests pin the counter, not the
 * query, as the source of the sequence — and pin the view counter as a write
 * that cannot lose a reader.
 */
class SuiteNumberingTest extends TestCase
{
    use RefreshDatabase;

    public function test_numbers_are_drawn_from_a_counter_and_never_given_out_twice(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $party = $this->partyId();

        $first = $this->invoice($party);
        $second = $this->invoice($party);

        $this->assertSame('INV-0001', $first['number']);
        $this->assertSame('INV-0002', $second['number']);

        // The counter, not the rows, decides the next number. Removing the first
        // document therefore retires its number rather than returning it to the
        // pool — a reissued invoice number is a dispute waiting to happen.
        Document::query()->whereKey($first['id'])->delete();

        $third = $this->invoice($party);

        $this->assertSame('INV-0003', $third['number']);
        $this->assertSame(2, (int) Document::query()->where('workspace_id', $workspace->id)->count());

        // Each kind keeps its own series, so an estimate never steps on an invoice.
        $estimate = $this->postJson($this->books('documents'), [
            'kind' => 'estimate',
            'party_id' => $party,
            'items' => [['description' => 'Shelving for the mezzanine', 'quantity' => 1, 'unit_price' => 40000]],
        ])->assertCreated()->json('data.document');

        $this->assertSame('EST-0001', $estimate['number']);
    }

    public function test_each_workspace_runs_its_own_series(): void
    {
        [$first, $firstOwner] = $this->workspace();
        [$second, $secondOwner] = $this->workspace();

        Sanctum::actingAs($firstOwner);
        $this->assertSame('INV-0001', $this->invoice($this->partyId())['number']);

        // A neighbour business is not a continuation of this one's numbering.
        Sanctum::actingAs($secondOwner);
        $this->assertSame('INV-0001', $this->invoice($this->partyId())['number']);

        $this->assertSame(2, (int) SuiteWorkspace::query()->count());
        $this->assertSame(
            ['INV-0001', 'INV-0001'],
            Document::query()->orderBy('workspace_id')->pluck('number')->all(),
        );
    }

    public function test_a_series_picks_up_from_the_numbers_already_on_file(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $party = $this->partyId();

        // A workspace that was numbered before the counter existed must carry on
        // from its own history rather than collide with it on the first issue.
        Document::query()->create([
            'workspace_id' => $workspace->id,
            'kind' => Document::KIND_INVOICE,
            'direction' => 'in',
            'number' => 'INV-0042',
            'status' => Document::STATUS_DRAFT,
            'issue_date' => now()->toDateString(),
        ]);

        $this->assertSame('INV-0043', $this->invoice($party)['number']);
    }

    public function test_ticket_numbers_do_not_depend_on_the_tickets_still_on_file(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $ticket = $this->postJson($this->desk('tickets'), [
            'subject' => 'Power cut during a live stream',
            'party_id' => $this->partyId(),
        ])->assertCreated()->json('data.ticket');

        $this->assertSame('TKT-0001', $ticket['number']);

        Ticket::query()->whereKey($ticket['id'])->delete();

        $next = $this->postJson($this->desk('tickets'), [
            'subject' => 'Second power cut, same router',
            'party_id' => $this->partyId(),
        ])->assertCreated()->json('data.ticket');

        $this->assertSame('TKT-0002', $next['number']);
    }

    public function test_every_read_of_an_answer_is_counted(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $category = $this->getJson($this->support('categories'))->assertOk()->json('data.categories.0.id');

        $article = $this->postJson($this->support('articles'), [
            'title' => 'How to reopen a closed shop',
            'category_id' => $category,
            'body' => 'Open the desk, sign in, and resume trading from the shop tab.',
        ])->assertCreated()->json('data.article');

        $this->postJson($this->support('articles/'.$article['id'].'/publish'))->assertOk();

        for ($read = 0; $read < 5; $read++) {
            $this->postJson($this->support('articles/'.$article['id'].'/view'))->assertOk();
        }

        for ($vote = 0; $vote < 3; $vote++) {
            $this->postJson($this->support('articles/'.$article['id'].'/feedback'), ['helpful' => true])->assertOk();
        }

        $this->postJson($this->support('articles/'.$article['id'].'/feedback'), ['helpful' => false])->assertOk();

        $fresh = Article::query()->find($article['id']);

        // Counting in SQL is what keeps each read and each vote; a value read into
        // PHP and written back would overwrite whichever reader arrived second.
        $this->assertSame(5, (int) $fresh->views);
        $this->assertSame(3, (int) $fresh->helpful_count);
        $this->assertSame(1, (int) $fresh->not_helpful_count);
    }

    public function test_two_workspaces_named_alike_get_different_addresses(): void
    {
        $owner = $this->user();

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/suite/workspaces', ['name' => 'Golden Land Trading'])->assertCreated();
        $this->postJson('/api/v1/suite/workspaces', ['name' => 'Golden Land Trading'])->assertCreated();

        $slugs = SuiteWorkspace::query()->pluck('slug')->sort()->values()->all();

        $this->assertSame(['golden-land-trading', 'golden-land-trading-2'], $slugs);
        $this->assertSame(2, (int) SuiteMember::query()->where('user_id', $owner->id)->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(int $party): array
    {
        return $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $party,
            'items' => [['description' => 'Teak shelving', 'quantity' => 2, 'unit_price' => 15000]],
        ])->assertCreated()->json('data.document');
    }

    private function partyId(): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => 'Riverboard Hotel',
        ])->assertCreated()->json('data.party.id');
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    private function desk(string $path = ''): string
    {
        return '/api/v1/suite/desk'.($path === '' ? '' : '/'.$path);
    }

    private function support(string $path = ''): string
    {
        return '/api/v1/suite/help-center'.($path === '' ? '' : '/'.$path);
    }

    private function user(): User
    {
        return User::factory()->create([
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'numbers-'.uniqid(),
        ]);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = $this->user();

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Teak Town',
            'slug' => 'teak-town-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner];
    }
}
