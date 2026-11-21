<?php

namespace Tests\Feature;

use App\Modules\Mindfulness\Models\MindfulnessItem;
use Database\Seeders\MindfulnessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MindfulnessSeederTest extends TestCase
{
    use RefreshDatabase;

    private const SLUG = 'five-precepts-in-daily-life';

    public function test_it_seeds_the_catalog_including_a_community_guide(): void
    {
        $this->seed(MindfulnessSeeder::class);

        $this->assertSame(10, MindfulnessItem::query()->count());

        $guide = MindfulnessItem::query()->where('slug', 'ten-paramis-daily-checklist')->firstOrFail();
        $this->assertSame(MindfulnessItem::TYPE_GUIDE, $guide->type);
        $this->assertSame(MindfulnessItem::ORIGIN_COMMUNITY, $guide->origin);
        $this->assertSame(MindfulnessItem::STATUS_APPROVED, $guide->status);
        $this->assertTrue($guide->is_published);
        $this->assertNotNull($guide->source_url);
    }

    public function test_rerunning_keeps_live_engagement_and_publish_state(): void
    {
        $this->seed(MindfulnessSeeder::class);

        $item = MindfulnessItem::query()->where('slug', self::SLUG)->firstOrFail();
        $item->forceFill([
            'likes_count' => $item->likes_count + 1,
            'comment_count' => $item->comment_count + 1,
            'is_published' => false,
            'published_at' => null,
            'title' => 'Edited by an admin',
        ])->save();

        $this->seed(MindfulnessSeeder::class);

        $item->refresh();
        $this->assertSame(10, MindfulnessItem::query()->count());
        $this->assertSame(1288, (int) $item->likes_count);
        $this->assertSame(95, (int) $item->comment_count);
        $this->assertFalse((bool) $item->is_published);
        $this->assertNull($item->published_at);
        $this->assertSame('The Five Precepts in Daily Life', $item->title);
    }
}
