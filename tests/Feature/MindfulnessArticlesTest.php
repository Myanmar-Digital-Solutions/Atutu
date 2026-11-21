<?php

namespace Tests\Feature;

use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MindfulnessArticlesTest extends TestCase
{
    use RefreshDatabase;

    public function test_articles_appear_in_meta_and_home(): void
    {
        $this->actAsUser();
        $this->seedArticle('path-to-true-happiness');

        $meta = $this->getJson('/api/mindfulness/meta')->assertOk();

        $this->assertTrue(collect($meta->json('types'))->contains(
            fn (array $type) => $type['type'] === MindfulnessItem::TYPE_ARTICLE && $type['count'] === 1,
        ));

        $home = $this->getJson('/api/mindfulness/home')->assertOk();

        $this->assertSame('The Path to True Happiness', $home->json('featured.0.title'));
        $this->assertSame(1, $home->json('total_items'));
    }

    public function test_published_articles_are_browsable_before_and_after_liking(): void
    {
        $user = $this->actAsUser();
        $article = $this->seedArticle('metta-for-beginners', ['excerpt' => 'Begin with yourself.']);

        $this->getJson('/api/mindfulness/items?type=article')
            ->assertOk()
            ->assertJsonPath('data.0.excerpt', 'Begin with yourself.')
            ->assertJsonPath('data.0.liked_by_me', false);

        $this->getJson('/api/mindfulness/items/'.$article->slug)
            ->assertOk()
            ->assertJsonPath('item.slug', 'metta-for-beginners');

        $this->postJson('/api/mindfulness/items/'.$article->id.'/like')->assertOk();

        $this->getJson('/api/mindfulness/items?type=article')
            ->assertOk()
            ->assertJsonPath('data.0.liked_by_me', true);

        $this->assertSame($user->id, $article->refresh()->likes()->first()->user_id ?? null);
    }

    public function test_likes_toggle_once_per_user(): void
    {
        $user = $this->actAsUser();
        $article = $this->seedArticle('path-to-true-happiness');

        $this->postJson('/api/mindfulness/items/'.$article->id.'/like')
            ->assertOk()
            ->assertJsonPath('liked_by_me', true)
            ->assertJsonPath('item.likes_count', 1);

        $this->postJson('/api/mindfulness/items/'.$article->id.'/like')
            ->assertOk()
            ->assertJsonPath('liked_by_me', false)
            ->assertJsonPath('item.likes_count', 0);

        $this->assertDatabaseCount('mindfulness_item_likes', 0);
        $this->assertSame(0, $article->refresh()->likes_count);
        $this->assertNotNull($user);
    }

    public function test_comments_store_delete_and_keep_the_counter_in_step(): void
    {
        $user = $this->actAsUser();
        $other = User::factory()->create();
        $article = $this->seedArticle('five-precepts-in-daily-life');

        $this->postJson('/api/mindfulness/items/'.$article->id.'/comments', ['body' => '  Sadhu, thank you for this.  '])
            ->assertCreated()
            ->assertJsonPath('comment.body', 'Sadhu, thank you for this.')
            ->assertJsonPath('comment.is_mine', true)
            ->assertJsonPath('item.comment_count', 1);

        $this->assertSame(1, $article->refresh()->comment_count);

        $commentId = $this->getJson('/api/mindfulness/items/'.$article->id.'/comments')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.user.id', $user->id)
            ->json('data.0.id');

        Sanctum::actingAs($other);

        $this->deleteJson('/api/mindfulness/items/'.$article->id.'/comments/'.$commentId)
            ->assertForbidden();

        Sanctum::actingAs($user);

        $this->deleteJson('/api/mindfulness/items/'.$article->id.'/comments/'.$commentId)
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('item.comment_count', 0);

        $this->assertSame(0, $article->refresh()->comment_count);
    }

    public function test_engagement_reads_are_public_but_writes_require_authentication(): void
    {
        $article = $this->seedArticle('path-to-true-happiness');

        $this->getJson('/api/mindfulness/items/'.$article->id.'/comments')->assertOk();
        $this->postJson('/api/mindfulness/items/'.$article->id.'/comments', ['body' => 'Anonymous'])->assertUnauthorized();
        $this->postJson('/api/mindfulness/items/'.$article->id.'/like')->assertUnauthorized();
    }

    private function seedArticle(string $slug, array $overrides = []): MindfulnessItem
    {
        return MindfulnessItem::query()->create([
            'type' => MindfulnessItem::TYPE_ARTICLE,
            'slug' => $slug,
            'title' => 'The Path to True Happiness',
            'title_myanmar' => 'အစစ်အမှန် ချမ်းသာမှု',
            'teacher' => 'Atutu Dhamma Library',
            'excerpt' => 'Happiness is found within our own mind.',
            'description' => 'Happiness is not something found outside, but within our own mind.',
            'topic' => 'dhamma',
            'language' => 'en',
            'likes_count' => 0,
            'comment_count' => 0,
            'is_featured' => true,
            'is_published' => true,
            'published_at' => now(),
            ...$overrides,
        ]);
    }

    private function actAsUser(): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        return $user;
    }
}
