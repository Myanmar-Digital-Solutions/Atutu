<?php

namespace Tests\Feature;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Support\ItemBarcode;
use App\Modules\Users\Models\User;
use ArrayObject;
use Database\Seeders\MarketPricesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * The camera price scanner.
 *
 * Every assertion here is about the rule the feature is built on: the model only
 * ever names a thing, and the number a member sees is the one the quote feed holds.
 */
class PriceScanTest extends TestCase
{
    use RefreshDatabase;

    /** @var ArrayObject<int, string> every prompt the fake provider was asked with */
    private ArrayObject $prompts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prompts = new ArrayObject;
        $this->seed(MarketPricesSeeder::class);
    }

    public function test_a_photo_of_a_banana_returns_the_catalogue_price_for_it(): void
    {
        $this->signIn();
        $this->fakeVision([
            'objects' => [
                ['name' => 'Banana', 'myanmar' => 'ငှက်ပျောသီး', 'confidence' => 0.9],
                ['name' => 'Zxylophone', 'confidence' => 0.8],
            ],
            'note' => 'A bunch of bananas on a market stall',
        ]);

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('banana.jpg', 972, 1280),
        ])->assertOk();

        $response->assertJsonPath('engine', 'vision')
            ->assertJsonPath('vision_ready', true)
            ->assertJsonPath('currency', 'MMK')
            ->assertJsonPath('region.key', 'yangon')
            ->assertJsonPath('note', 'A bunch of bananas on a market stall')
            ->assertJsonPath('results.0.slug', 'banana')
            ->assertJsonPath('results.0.name', 'Banana')
            ->assertJsonPath('results.0.confidence', 0.9)
            ->assertJsonPath('results.0.matched_by', 'Banana');

        $this->assertSame(1, count($response->json('results')), 'a name the catalogue does not hold must not earn a price');
        $this->assertPricedFromFeed($response->json('results.0'), 'banana');

        // The screen sells itself on information around the price, so the payload
        // has to carry it: what it is measured in, how it moved, who reported it.
        $card = $response->json('results.0');
        $this->assertSame('bunch', $card['unit']);
        $this->assertSame('ငှက်ပျောသီး', $card['name_mm']);
        $this->assertSame('fruits', $card['category']['key']);
        $this->assertNotEmpty($card['source_label']);
        $this->assertNotNull($card['updated_on']);
        $this->assertArrayHasKey('description', $card);
        $this->assertArrayHasKey('products', $card['where_to_buy']);
        $this->assertIsArray($response->json('policy'));

        // The guard that keeps a made-up number out of a member's hands travels
        // with the picture, not just in the service's comments.
        $this->assertStringContainsString('Never write a price', (string) $this->prompts[0]);
    }

    public function test_a_myanmar_name_finds_the_item_without_an_english_one(): void
    {
        $this->signIn();
        $this->fakeVision(['objects' => [['myanmar' => 'ငှက်ပျောသီး', 'confidence' => 0.85]]]);

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('banana.jpg', 972, 1280),
        ])->assertOk();

        $this->assertSame('banana', $response->json('results.0.slug'));
        $this->assertSame(1, count($response->json('results')), 'one Myanmar word must not drag in every other Myanmar name');
        $this->assertPricedFromFeed($response->json('results.0'), 'banana');
    }

    public function test_a_weak_reading_is_dropped_instead_of_being_priced(): void
    {
        $this->signIn();
        $this->fakeVision(['objects' => [['name' => 'Banana', 'confidence' => 0.3]]]);

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('blur.jpg', 972, 1280),
        ])->assertOk();

        $this->assertSame([], $response->json('results'));
        $this->assertNotEmpty($response->json('suggestions'), 'a member who cannot be answered still gets prices to tap');
    }

    public function test_typing_a_name_prices_the_item_when_the_provider_cannot_see(): void
    {
        $this->signIn();
        $this->fakeVision([], false);

        $response = $this->postJson('/api/prices/scan', ['q' => 'Banana'])
            ->assertOk()
            ->assertJsonPath('engine', 'text')
            ->assertJsonPath('vision_ready', false)
            ->assertJsonPath('results.0.slug', 'banana');

        $this->assertPricedFromFeed($response->json('results.0'), 'banana');
        $this->assertSame([], $this->prompts->getArrayCopy(), 'a provider that cannot see must not be asked to look');
    }

    public function test_a_provider_that_fails_answers_with_a_reason_and_no_price(): void
    {
        $this->signIn();
        $this->fakeVision([], true, 'cURL error 28: Operation timed out');

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('banana.jpg', 972, 1280),
        ])->assertOk();

        $this->assertSame([], $response->json('results'));
        $this->assertStringContainsString('could not be read', (string) $response->json('reason'));
    }

    public function test_a_photo_is_not_read_when_camera_scanning_is_switched_off(): void
    {
        $this->signIn();
        config(['market_prices.scan_enabled' => false]);
        $this->fakeVision(['objects' => [['name' => 'Banana', 'confidence' => 0.9]]]);

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('banana.jpg', 972, 1280),
        ])->assertOk();

        $this->assertSame('unavailable', $response->json('engine'));
        $this->assertStringContainsString('switched off', (string) $response->json('reason'));
        $this->assertSame([], $response->json('results'));
    }

    public function test_a_photo_larger_than_the_working_cap_is_refused(): void
    {
        $this->signIn();
        config(['market_prices.scan_image_max_kb' => 256]);
        $this->fakeVision(['objects' => [['name' => 'Banana', 'confidence' => 0.9]]]);

        $path = $this->largePhotoPath();

        if ($path === null) {
            $this->markTestSkipped('GD is needed to build an over-sized camera photo.');
        }

        $response = $this->post('/api/prices/scan', [
            'image' => new UploadedFile($path, 'huge.jpg', 'image/jpeg', null, true),
        ])->assertStatus(422)->assertJsonValidationErrors('image');

        @unlink($path);

        // The ceiling exists because a 2.2 MB camera file timed the provider out, so
        // the member is told the number to get under rather than that a rule failed.
        $this->assertStringContainsString('256 kilobytes', (string) $response->json('errors.image.0'));
    }

    public function test_scanning_needs_a_signed_in_member(): void
    {
        $this->fakeVision(['objects' => [['name' => 'Banana', 'confidence' => 0.9]]]);

        $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('banana.jpg', 972, 1280),
        ])->assertUnauthorized();
    }

    public function test_a_scanned_ean_prices_the_item_it_was_printed_on(): void
    {
        $this->signIn();
        $this->fakeVision(['objects' => [['name' => 'Banana', 'confidence' => 0.99]]]);
        $this->barcode('toothpaste', '5901234123457');

        $response = $this->postJson('/api/prices/scan', ['barcode' => '590 1234 123457'])->assertOk();

        $response->assertJsonPath('engine', 'barcode')
            ->assertJsonPath('results.0.slug', 'toothpaste')
            ->assertJsonPath('results.0.matched_by', 'barcode')
            ->assertJsonPath('terms.0', '05901234123457')
            ->assertJsonPath('note', null)
            ->assertJsonPath('reason', null);

        $this->assertSame(1.0, (float) $response->json('results.0.confidence'), 'a printed code is the strongest evidence this feature has');
        $this->assertSame(1, count($response->json('results')));
        $this->assertPricedFromFeed($response->json('results.0'), 'toothpaste');
        $this->assertArrayHasKey('products', $response->json('results.0.where_to_buy'));
        $this->assertSame([], $this->prompts->getArrayCopy(), 'a code is a fact about the catalogue, so the model is never asked about it');
    }

    public function test_the_upc_a_on_a_pack_finds_the_item_stored_under_its_ean_13(): void
    {
        $this->signIn();
        $this->fakeVision(['objects' => []]);
        $this->barcode('soap', '0614141000012');

        // The same bar of soap prints 614141000012 in the US and 0614141000012 here.
        $response = $this->postJson('/api/prices/scan', ['barcode' => '614141000012'])->assertOk();

        $response->assertJsonPath('results.0.slug', 'soap');
        $this->assertPricedFromFeed($response->json('results.0'), 'soap');
    }

    public function test_a_code_the_catalogue_does_not_carry_gives_a_reason_and_prices_to_tap(): void
    {
        $this->signIn();
        $this->fakeVision(['objects' => [['name' => 'Banana', 'confidence' => 0.99]]]);

        $response = $this->postJson('/api/prices/scan', ['barcode' => '4006381333931'])->assertOk();

        $this->assertSame([], $response->json('results'), 'a code nobody has listed earns no number');
        $this->assertStringContainsString('No price-listed item carries that code', (string) $response->json('reason'));
        $this->assertNotEmpty($response->json('suggestions'), 'a member at a till still gets something to tap');
        $this->assertSame([], $this->prompts->getArrayCopy());
    }

    public function test_a_code_that_fails_its_check_digit_is_answered_as_a_question(): void
    {
        $this->signIn();
        $this->fakeVision(['objects' => [['name' => 'Banana', 'confidence' => 0.99]]]);
        $this->barcode('toothpaste', '5901234123457');

        // One digit off is what a camera mis-read looks like. Matching it loosely
        // would price a different product than the one in the member's hand.
        $response = $this->postJson('/api/prices/scan', ['barcode' => '5901234123458'])->assertOk();

        $this->assertSame([], $response->json('results'));
        $this->assertStringContainsString('not a shop barcode', (string) $response->json('reason'));
        $this->assertNotEmpty($response->json('suggestions'));
    }

    /**
     * A browser with no barcode reader sends the frame instead of the digits, so the
     * code has to survive the same check it would have passed on the way in.
     */
    public function test_a_photo_asked_for_its_bars_prices_the_item_the_code_is_printed_on(): void
    {
        $this->signIn();
        $this->fakeVision([
            'objects' => [['name' => 'Banana', 'myanmar' => 'ငှက်ပျောသီး', 'confidence' => 0.99]],
            'barcode' => '5901234123457',
        ]);
        $this->barcode('toothpaste', '5901234123457');

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('pack.jpg', 900, 1200),
            'prefer' => 'barcode',
        ])->assertOk();

        // The code outranks the name: the member held the pack with the bars on it, and
        // a catalogue row keyed on those digits is the strongest evidence there is.
        $response->assertJsonPath('engine', 'barcode')
            ->assertJsonPath('results.0.slug', 'toothpaste')
            ->assertJsonPath('results.0.matched_by', 'barcode');

        $this->assertSame(1.0, (float) $response->json('results.0.confidence'), 'a printed code is the strongest evidence this feature has');

        $this->assertSame(1, count($response->json('results')), 'the name in the same photo must not add a second price');
        $this->assertPricedFromFeed($response->json('results.0'), 'toothpaste');
        $this->assertSame(1, count($this->prompts->getArrayCopy()), 'one look at the photo answers both questions');
        $this->assertStringContainsString('printed under the bars', (string) $this->prompts[0]);
        $this->assertStringContainsString('Never fill in', (string) $this->prompts[0]);
    }

    public function test_a_photo_whose_digits_do_not_add_up_is_priced_by_the_item_it_shows(): void
    {
        $this->signIn();
        $this->fakeVision([
            'objects' => [['name' => 'Banana', 'confidence' => 0.99]],
            'barcode' => '5901234123458',
        ]);
        $this->barcode('toothpaste', '5901234123457');

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('pack.jpg', 900, 1200),
            'prefer' => 'barcode',
        ])->assertOk();

        // One digit off is a misread, not a near match: the neighbouring code is another
        // real product, and the member would be shown its price.
        $response->assertJsonPath('engine', 'vision')
            ->assertJsonPath('results.0.slug', 'banana')
            ->assertJsonPath('results.0.matched_by', 'Banana');

        $this->assertStringContainsString('No printed code', (string) $response->json('note'));
        $this->assertPricedFromFeed($response->json('results.0'), 'banana');
    }

    public function test_a_photo_of_a_code_the_catalogue_does_not_carry_says_so_and_prices_the_name(): void
    {
        $this->signIn();
        $this->fakeVision([
            'objects' => [['name' => 'Banana', 'confidence' => 0.99]],
            'barcode' => '4006381333931',
        ]);

        $response = $this->post('/api/prices/scan', [
            'image' => UploadedFile::fake()->image('pack.jpg', 900, 1200),
            'prefer' => 'barcode',
        ])->assertOk();

        $response->assertJsonPath('engine', 'vision')->assertJsonPath('results.0.slug', 'banana');

        $this->assertStringContainsString('No price-listed item carries that code', (string) $response->json('note'));
        $this->assertPricedFromFeed($response->json('results.0'), 'banana');
    }

    public function test_an_ean_printed_on_a_hidden_item_does_not_leak_a_price(): void
    {
        $this->signIn();
        $this->fakeVision(['objects' => []]);
        $this->barcode('detergent', '96385005');
        MarketPriceItem::query()->where('slug', 'detergent')->update(['is_active' => false]);

        $response = $this->postJson('/api/prices/scan', ['barcode' => '96385005'])->assertOk();

        $this->assertSame([], $response->json('results'));
        $this->assertStringContainsString('no published price', (string) $response->json('reason'));
    }

    private function barcode(string $slug, string $code): void
    {
        MarketPriceItem::query()->where('slug', $slug)->update(['barcode' => ItemBarcode::normalize($code)]);
    }

    private function signIn(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }

    /**
     * @param  array<string, mixed>  $card
     */
    private function assertPricedFromFeed(array $card, string $slug): void
    {
        $feed = $this->feedQuotes($slug);

        $this->assertSame($feed['price'], $card['price'], 'the price must be the feed average, never the model words');
        $this->assertSame($feed['min'], $card['min']);
        $this->assertSame($feed['max'], $card['max']);
        $this->assertSame($feed['shops'], $card['shop_count']);
    }

    /**
     * What the quote feed holds for an item on its newest reported day, so every
     * price below is checked against the database rather than a remembered number.
     *
     * @return array{price: int, min: int, max: int, shops: int}
     */
    private function feedQuotes(string $slug): array
    {
        $item = MarketPriceItem::query()->where('slug', $slug)->firstOrFail();

        $rows = MarketPriceQuote::query()
            ->approved()
            ->where('item_id', $item->id)
            ->where('region', 'yangon')
            ->get()
            ->filter(fn (MarketPriceQuote $quote): bool => $quote->recorded_on !== null);

        $this->assertNotEmpty($rows, 'the seeded catalogue must hold a priced day for '.$slug);

        $day = $rows->max(fn (MarketPriceQuote $quote): string => $quote->recorded_on->toDateString());
        $prices = $rows
            ->filter(fn (MarketPriceQuote $quote): bool => $quote->recorded_on->toDateString() === $day)
            ->map(fn (MarketPriceQuote $quote): int => (int) $quote->price)
            ->values();

        return [
            'price' => (int) round($prices->avg()),
            'min' => (int) $prices->min(),
            'max' => (int) $prices->max(),
            'shops' => $prices->count(),
        ];
    }

    /**
     * A real JPEG above the 256 KB floor the controller always enforces: a flat
     * fake picture compresses too well to trip a size rule, so it is filled with
     * the kind of detail a camera sensor catches.
     */
    private function largePhotoPath(): ?string
    {
        if (! function_exists('imagejpeg')) {
            return null;
        }

        $path = storage_path('app/price-scan-test.jpg');
        $image = imagecreatetruecolor(1200, 1600);

        for ($y = 0; $y < 1600; $y++) {
            for ($x = 0; $x < 1200; $x++) {
                imagesetpixel($image, $x, $y, (int) (((($x * 7 + $y * 131) % 255) << 16) | ((($x * 13 + $y * 17) % 255) << 8) | (($x + $y) % 255)));
            }
        }

        imagejpeg($image, $path, 95);
        imagedestroy($image);

        return is_file($path) && filesize($path) > 256 * 1024 ? $path : null;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function fakeVision(array $answer, bool $ready = true, ?string $failure = null): void
    {
        $prompts = $this->prompts;

        $this->app->bind(AiClient::class, fn () => new class($answer, $ready, $failure, $prompts) implements AiClient, AiVisionClient
        {
            public function __construct(
                private readonly array $answer,
                private readonly bool $ready,
                private readonly ?string $failure,
                private readonly ArrayObject $prompts,
            ) {}

            public function generate(string $prompt): string
            {
                return 'ok';
            }

            public function generateJson(string $prompt): array
            {
                return $this->answer;
            }

            public function driverName(): string
            {
                return 'fake-vision';
            }

            public function supportsVision(): bool
            {
                return $this->ready;
            }

            public function generateJsonFromImage(string $prompt, string $image, string $mime): array
            {
                $this->prompts->append($prompt);

                if ($this->failure !== null) {
                    throw new RuntimeException($this->failure);
                }

                return $this->answer;
            }
        });
    }
}
