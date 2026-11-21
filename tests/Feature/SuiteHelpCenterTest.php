<?php

namespace Tests\Feature;

use App\Modules\HelpCenter\Models\Article;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Support, seen the way a business writes it down: an answer is drafted until
 * it is fit to be read, published when the business stands behind it, and
 * archived when it no longer tells the truth.
 *
 * The counts are the readers' verdict, and a shelf never leaves while an
 * article is still sitting on it.
 */
class SuiteHelpCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_answer_is_drafted_published_and_voted_on(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        // The first shelf exists before anyone asks for it, because an article
        // must sit on a category.
        $started = $this->getJson($this->help('categories'))->assertOk()->json('data.categories');

        $this->assertCount(1, $started);
        $this->assertSame('Getting started', $started[0]['name']);
        $this->assertSame(0, $started[0]['articles_count']);

        $shipping = $this->postJson($this->help('categories'), [
            'name' => 'Shipping',
            'description' => 'Where the parcel is, and when it arrives.',
        ])->assertCreated()->json('data.category');

        $this->assertSame('shipping', $shipping['slug']);
        $this->assertSame(2, $shipping['position']);
        $this->assertTrue($shipping['is_public']);

        $this->assertFieldError($this->postJson($this->help('categories'), [
            'name' => 'Shipping',
        ]), 'name');

        $article = $this->postJson($this->help('articles'), [
            'title' => 'Tracking a parcel',
            'summary' => 'Where to find the tracking number.',
            'body' => 'Open the order, then look under Deliveries.',
            'category_id' => $shipping['id'],
        ])->assertCreated()->json('data.article');

        $this->assertSame(Article::STATUS_DRAFT, $article['status']);
        $this->assertSame('tracking-a-parcel', $article['slug']);
        $this->assertSame('Shipping', $article['category']['name']);
        $this->assertNotNull($article['author']);
        $this->assertSame(0, $article['views']);

        // A blank page is not an answer, so an empty article cannot be published.
        $empty = $this->postJson($this->help('articles'), [
            'title' => 'Returns and refunds',
            'category_id' => $shipping['id'],
        ])->assertCreated()->json('data.article');

        $this->assertFieldError($this->postJson($this->help('articles/'.$empty['id'].'/publish')), 'body');

        $published = $this->postJson($this->help('articles/'.$article['id'].'/publish'))
            ->assertOk()->json('data.article');

        $this->assertSame(Article::STATUS_PUBLISHED, $published['status']);
        $this->assertNotNull($published['published_at']);

        // Only a published article is read, counted, or voted on.
        $this->assertFieldError($this->postJson($this->help('articles/'.$empty['id'].'/view')), 'article');
        $this->assertFieldError($this->postJson($this->help('articles/'.$empty['id'].'/feedback'), [
            'helpful' => true,
        ]), 'article');

        $this->assertSame(1, $this->postJson($this->help('articles/'.$article['id'].'/view'))->assertOk()->json('data.views'));
        $this->assertSame(2, $this->postJson($this->help('articles/'.$article['id'].'/view'))->assertOk()->json('data.views'));

        $votes = $this->postJson($this->help('articles/'.$article['id'].'/feedback'), ['helpful' => true])
            ->assertOk()->json('data');

        $this->assertSame(1, $votes['helpful_count']);
        $this->assertSame(0, $votes['not_helpful_count']);

        $votes = $this->postJson($this->help('articles/'.$article['id'].'/feedback'), ['helpful' => false])
            ->assertOk()->json('data');

        $this->assertSame(1, $votes['helpful_count']);
        $this->assertSame(1, $votes['not_helpful_count']);

        $edited = $this->patchJson($this->help('articles/'.$article['id']), [
            'summary' => 'The tracking number sits under Deliveries.',
        ])->assertOk()->json('data.article');

        $this->assertSame('Tracking a parcel', $edited['title']);
        $this->assertSame('The tracking number sits under Deliveries.', $edited['summary']);

        // Taken back off the shelf, the draft stays.
        $drafted = $this->postJson($this->help('articles/'.$article['id'].'/unpublish'))
            ->assertOk()->json('data.article');

        $this->assertSame(Article::STATUS_DRAFT, $drafted['status']);
    }

    public function test_an_answer_that_no_longer_tells_the_truth_is_archived(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $categoryId = (int) $this->getJson($this->help('categories'))->json('data.categories.0.id');

        $article = $this->postJson($this->help('articles'), [
            'title' => 'Paying by bank transfer',
            'body' => 'Transfer to the account shown at checkout.',
            'category_id' => $categoryId,
        ])->assertCreated()->json('data.article');

        $this->postJson($this->help('articles/'.$article['id'].'/publish'))->assertOk();

        // Publishing is the line that matters: a published article republishes
        // nowhere, and a draft that was never out has nothing to take back.
        $this->assertFieldError($this->postJson($this->help('articles/'.$article['id'].'/publish')), 'article');

        $this->postJson($this->help('articles/'.$article['id'].'/unpublish'))->assertOk();

        $this->assertFieldError($this->postJson($this->help('articles/'.$article['id'].'/unpublish')), 'article');

        $this->postJson($this->help('articles/'.$article['id'].'/publish'))->assertOk();

        $archived = $this->postJson($this->help('articles/'.$article['id'].'/archive'))
            ->assertOk()->json('data.article');

        $this->assertSame(Article::STATUS_ARCHIVED, $archived['status']);

        $this->assertFieldError($this->postJson($this->help('articles/'.$article['id'].'/archive')), 'article');

        $removed = $this->deleteJson($this->help('articles/'.$article['id']))->assertOk();

        $this->assertTrue((bool) $removed->json('data.removed'));
        $this->getJson($this->help('articles/'.$article['id']))->assertNotFound();
    }

    public function test_shelves_are_ordered_and_never_leave_while_articles_sit_on_them(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $started = (int) $this->getJson($this->help('categories'))->json('data.categories.0.id');

        $billing = (int) $this->postJson($this->help('categories'), ['name' => 'Billing'])->assertCreated()->json('data.category')['id'];
        $delivery = (int) $this->postJson($this->help('categories'), ['name' => 'Delivery'])->assertCreated()->json('data.category')['id'];

        $renamed = $this->patchJson($this->help('categories/'.$delivery), [
            'name' => 'Shipping',
        ])->assertOk()->json('data.category');

        $this->assertSame('Shipping', $renamed['name']);

        // A shelf an article sits on cannot be pulled out from under it.
        $this->postJson($this->help('articles'), [
            'title' => 'When parcels leave the depot',
            'body' => 'Parcels leave at noon every weekday.',
            'category_id' => $delivery,
        ])->assertCreated();

        $this->assertFieldError($this->deleteJson($this->help('categories/'.$delivery)), 'category');

        $this->deleteJson($this->help('articles/'.Article::query()->where('category_id', $delivery)->value('id')))
            ->assertOk();

        $this->deleteJson($this->help('categories/'.$delivery))->assertOk();

        $order = $this->postJson($this->help('categories/reorder'), [
            'category_ids' => [$billing, $started],
        ])->assertOk()->json('data.categories');

        $this->assertSame('Billing', $order[0]['name']);
        $this->assertSame('Getting started', $order[1]['name']);

        $this->assertFieldError($this->postJson($this->help('categories/reorder'), [
            'category_ids' => [$billing],
        ]), 'categories');
    }

    public function test_nothing_in_the_help_centre_reads_across_into_another_business(): void
    {
        [$first, $ownerA] = $this->workspace();
        [$second, $ownerB] = $this->workspace();

        Sanctum::actingAs($ownerA);

        $categoryId = (int) $this->getJson($this->help('categories'))->json('data.categories.0.id');

        $articleId = (int) $this->postJson($this->help('articles'), [
            'title' => 'Only my shop writes this',
            'body' => 'An answer nobody else may read or edit.',
            'category_id' => $categoryId,
        ])->assertCreated()->json('data.article')['id'];

        Sanctum::actingAs($ownerB);

        $this->getJson($this->help('articles/'.$articleId))->assertNotFound();
        $this->patchJson($this->help('articles/'.$articleId), ['title' => 'Not yours'])->assertNotFound();
        $this->deleteJson($this->help('articles/'.$articleId))->assertNotFound();
        $this->postJson($this->help('articles/'.$articleId.'/publish'))->assertNotFound();
        $this->postJson($this->help('articles/'.$articleId.'/view'))->assertNotFound();
        $this->postJson($this->help('articles/'.$articleId.'/feedback'), ['helpful' => true])->assertNotFound();

        $this->patchJson($this->help('categories/'.$categoryId), ['name' => 'Stolen'])->assertNotFound();
        $this->deleteJson($this->help('categories/'.$categoryId))->assertNotFound();

        // A foreign shelf inside a body is refused before it can point anywhere.
        Sanctum::actingAs($ownerA);

        $foreign = (int) $this->postJson($this->help('categories'), ['name' => 'Foreign shelf'])
            ->assertCreated()->json('data.category')['id'];

        Sanctum::actingAs($ownerB);

        $this->assertFieldError($this->postJson($this->help('articles'), [
            'title' => 'Borrowed shelf',
            'body' => 'No.',
            'category_id' => $foreign,
        ]), 'category_id');

        Sanctum::actingAs($ownerA);

        $this->assertSame(0, Article::query()->where('workspace_id', $second->id)->count());
    }

    public function test_a_reader_reads_but_only_a_manager_writes_the_answers(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $categoryId = (int) $this->getJson($this->help('categories'))->json('data.categories.0.id');

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->help())->assertOk();
        $this->getJson($this->help('articles'))->assertOk();
        $this->getJson($this->help('categories'))->assertOk();

        $this->postJson($this->help('articles'), [
            'title' => 'A viewer wrote this',
            'body' => 'No.',
            'category_id' => $categoryId,
        ])->assertForbidden();

        // The help centre is written by the people who stand behind the answers.
        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_AGENT)->user);

        $this->postJson($this->help('articles'), [
            'title' => 'An agent wrote this',
            'body' => 'No.',
            'category_id' => $categoryId,
        ])->assertForbidden();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_MANAGER)->user);

        $this->postJson($this->help('articles'), [
            'title' => 'A manager stands behind this',
            'body' => 'Read this when the parcel is late.',
            'category_id' => $categoryId,
        ])->assertCreated();
    }

    public function test_the_dashboard_counts_what_was_written_and_what_is_read(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $categoryId = (int) $this->getJson($this->help('categories'))->json('data.categories.0.id');

        $read = $this->postJson($this->help('articles'), [
            'title' => 'The parcel is late',
            'body' => 'Parcels leave at noon; give it two days.',
            'category_id' => $categoryId,
        ])->assertCreated()->json('data.article');

        $this->postJson($this->help('articles/'.$read['id'].'/publish'))->assertOk();
        $this->postJson($this->help('articles/'.$read['id'].'/view'))->assertOk();
        $this->postJson($this->help('articles/'.$read['id'].'/view'))->assertOk();
        $this->postJson($this->help('articles/'.$read['id'].'/feedback'), ['helpful' => true])->assertOk();

        $this->postJson($this->help('articles'), [
            'title' => 'A draft nobody reads yet',
            'body' => 'Half written.',
            'category_id' => $categoryId,
        ])->assertCreated();

        $gone = $this->postJson($this->help('articles'), [
            'title' => 'An old price list',
            'body' => 'No longer true.',
            'category_id' => $categoryId,
        ])->assertCreated()->json('data.article');

        $this->postJson($this->help('articles/'.$gone['id'].'/publish'))->assertOk();
        $this->postJson($this->help('articles/'.$gone['id'].'/archive'))->assertOk();

        $board = $this->getJson($this->help())->assertOk()->json('data');

        $this->assertSame(3, $board['counts']['articles']);
        $this->assertSame(1, $board['counts']['categories']);
        $this->assertSame(1, $board['counts']['by_status']['draft']);
        $this->assertSame(1, $board['counts']['by_status']['published']);
        $this->assertSame(1, $board['counts']['by_status']['archived']);
        $this->assertSame(2, $board['counts']['views']);
        $this->assertSame(1, $board['counts']['helpful_votes']);

        $this->assertSame('The parcel is late', $board['top'][0]['title']);
        $this->assertSame(2, $board['top'][0]['views']);
        $this->assertSame('Getting started', $board['top'][0]['category']);

        // The shelf lists published answers first, then drafts being written,
        // then retired ones.
        $shelf = $this->getJson($this->help('articles'))->assertOk()->json('data');

        $this->assertSame(Article::STATUS_PUBLISHED, $shelf[0]['status']);
        $this->assertSame(Article::STATUS_DRAFT, $shelf[1]['status']);
        $this->assertSame(Article::STATUS_ARCHIVED, $shelf[2]['status']);

        $search = $this->getJson($this->help('articles?q=parcel'))->assertOk()->json('data');

        $this->assertCount(1, $search);
        $this->assertSame('The parcel is late', $search[0]['title']);
    }

    /**
     * Thrown ValidationExceptions land under error.details.<field>; a handler
     * that returns its own 422 nests them under error.details.fields.<field>.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'help-'.uniqid(),
        ]);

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

    private function seat(SuiteWorkspace $workspace, string $role): SuiteMember
    {
        $user = User::factory()->create([
            'phone' => '0978'.random_int(1000000, 9999999),
            'username' => 'seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    private function help(string $path = ''): string
    {
        return '/api/v1/suite/help-center'.($path === '' ? '' : '/'.$path);
    }
}
