<?php

namespace Tests\Feature;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Mindfulness\Models\AiConversation;
use App\Modules\Mindfulness\Models\AiMessage;
use App\Modules\Mindfulness\Models\MonkQuestion;
use App\Modules\Mindfulness\Support\DhammaAiService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DhammaAiTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_generates_answer_with_citations_and_disclaimer(): void
    {
        $this->bindFakeAi(<<<'ANSWER'
သစ္စာလေးပါးသည် မြတ်စွာဘုရား၏ ပထမဆုံးတရားတော်ဖြစ်သည်။
ဒုက္ခ၊ သမုဒယ၊ နိရောဓ၊ မဂ္ဂ တို့ဖြစ်သည်။

⚠️ ဤအဖြေသည် AI မှ ဖန်တီးသောအဖြေဖြစ်ပြီး ဆရာတော်များ၏ အတည်ပြုချက် မဟုတ်ပါ။

Citations:
- ဒီဃနိကာယ၊ သမ္မာသမ္ဗုဒ္ဓသုတ္တန် (Dhammacakkappavattana Sutta)
- သံယုတ္တနိကာယ၊ သစ္စာသံယုတ်
ANSWER);

        $user = $this->actAsUser();

        $response = $this->postJson('/api/mindfulness/ai/chat', [
            'message' => 'သစ္စာလေးပါးဆိုတာ ဘာလဲ။',
            'language' => 'my',
        ])->assertOk();

        $assistant = $response->json('assistant_message');
        $this->assertSame(AiMessage::ROLE_ASSISTANT, $assistant['role']);
        $this->assertStringNotContainsString('Citations:', $assistant['content']);
        $this->assertStringContainsString('မြတ်စွာဘုရား', $assistant['content']);
        $this->assertSame(
            ['ဒီဃနိကာယ၊ သမ္မာသမ္ဗုဒ္ဓသုတ္တန် (Dhammacakkappavattana Sutta)', 'သံယုတ္တနိကာယ၊ သစ္စာသံယုတ်'],
            $assistant['citations'],
        );
        $this->assertSame('သစ္စာလေးပါးဆိုတာ ဘာလဲ။', $response->json('user_message.content'));
        $this->assertSame('သစ္စာလေးပါးဆိုတာ ဘာလဲ။', $response->json('conversation.title'));

        $this->assertSame(2, AiMessage::query()->count());
        $this->assertSame(1, AiConversation::query()->count());
    }

    public function test_chat_continues_an_existing_conversation(): void
    {
        $this->bindFakeAi('မေတ္တာဘာဝနာသည် အားလုံးကို ချစ်ခြင်းဖြစ်သည်။ Citations: - none');

        $user = $this->actAsUser();

        $first = $this->postJson('/api/mindfulness/ai/chat', ['message' => 'မေတ္တာဘာဝနာကို ဘယ်လိုပွားများရမလဲ။'])->assertOk();
        $conversationId = $first->json('conversation.id');

        $second = $this->postJson('/api/mindfulness/ai/chat', [
            'message' => 'ဒီတရားရဲ့ အကျိုးကျေးဇူးက ဘာလဲ။',
            'conversation_id' => $conversationId,
        ])->assertOk();

        $this->assertSame($conversationId, $second->json('conversation.id'));
        $this->assertSame(4, AiMessage::query()->where('conversation_id', $conversationId)->count());

        $this->getJson('/api/mindfulness/ai/conversations/'.$conversationId.'/messages')
            ->assertOk()
            ->assertJsonCount(4, 'data');
    }

    public function test_chat_is_scoped_to_the_owner(): void
    {
        $this->bindFakeAi('အဖြေ။ Citations: - none');

        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $conversationId = $this->postJson('/api/mindfulness/ai/chat', ['message' => 'ကံနှင့် ကံ၏အကျိုးကို ရှင်းပြပေးပါ။'])
            ->assertOk()
            ->json('conversation.id');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/mindfulness/ai/conversations/'.$conversationId.'/messages')->assertNotFound();

        $this->postJson('/api/mindfulness/ai/chat', [
            'message' => 'ဆက်ဖြေပါ။',
            'conversation_id' => $conversationId,
        ])->assertNotFound();
    }

    public function test_feedback_and_save_toggle_work_on_owned_messages(): void
    {
        $this->bindFakeAi('အဖြေ။ Citations: - none');

        $user = $this->actAsUser();

        $assistantId = $this->postJson('/api/mindfulness/ai/chat', ['message' => 'ငါးပါးသီလဆိုတာ ဘာတွေလဲ။'])
            ->assertOk()
            ->json('assistant_message.id');

        $this->postJson('/api/mindfulness/ai/messages/'.$assistantId.'/feedback', ['feedback' => 'helpful'])
            ->assertOk()
            ->assertJsonPath('message.feedback', 'helpful');

        $this->postJson('/api/mindfulness/ai/messages/'.$assistantId.'/feedback', ['feedback' => 'helpful'])
            ->assertOk()
            ->assertJsonPath('message.feedback', null);

        $this->postJson('/api/mindfulness/ai/messages/'.$assistantId.'/save')->assertOk()
            ->assertJsonPath('message.is_saved', true);

        $this->getJson('/api/mindfulness/ai/saved')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/mindfulness/ai/messages/'.$assistantId.'/save')->assertNotFound();
    }

    public function test_chat_returns_503_when_the_ai_driver_is_unavailable(): void
    {
        $this->app->bind(AiClient::class, fn () => new class implements AiClient
        {
            public function generate(string $prompt): string
            {
                throw new \RuntimeException('The Gemini API key is not configured. Set it in Settings > Integrations > AI assistant.');
            }

            public function generateJson(string $prompt): array
            {
                throw new \RuntimeException('The Gemini API key is not configured. Set it in Settings > Integrations > AI assistant.');
            }

            public function driverName(): string
            {
                return 'gemini';
            }
        });

        $this->actAsUser();

        $this->postJson('/api/mindfulness/ai/chat', ['message' => 'ဓမ္မမေးခွန်း'])
            ->assertStatus(503)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'not configured'));
    }

    public function test_suggested_questions_list_the_curated_dhamma_questions(): void
    {
        $this->actAsUser();

        $response = $this->getJson('/api/mindfulness/ai/suggested')
            ->assertOk()
            ->assertJsonCount(count(DhammaAiService::SUGGESTED_QUESTIONS), 'data');

        $this->assertSame('သစ္စာလေးပါးဆိုတာ ဘာလဲ။', $response->json('data.0.question'));
    }

    public function test_monk_questions_can_be_asked_listed_and_published(): void
    {
        $user = $this->actAsUser();

        $asked = $this->postJson('/api/mindfulness/monk/questions', [
            'question' => 'ဝိပဿနာတရား ဘယ်လို စတင်ထိုင်ရမလဲ။',
            'category' => 'meditation',
        ])->assertCreated()->json('question');

        $this->assertSame('pending', $asked['status']);
        $this->assertTrue($asked['is_mine']);

        $this->getJson('/api/mindfulness/monk/questions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.pending', 1)
            ->assertJsonPath('meta.answered', 0);

        $this->getJson('/api/mindfulness/monk/answers')->assertOk()->assertJsonPath('meta.total', 0);

        $admin = User::factory()->admin()->create();
        $question = MonkQuestion::query()->findOrFail($asked['id']);
        $question->fill([
            'answer' => 'အာနာပါနဿတိမှ စတင်ပါ။',
            'answered_by' => $admin->id,
            'answered_at' => now(),
            'status' => MonkQuestion::STATUS_ANSWERED,
            'is_public' => true,
        ])->save();

        Sanctum::actingAs($user);

        $this->getJson('/api/mindfulness/monk/answers')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.answer', 'အာနာပါနဿတိမှ စတင်ပါ။');

        $this->getJson('/api/mindfulness/monk/questions')
            ->assertOk()
            ->assertJsonPath('meta.answered', 1)
            ->assertJsonPath('data.0.answer', 'အာနာပါနဿတိမှ စတင်ပါ။');
    }

    public function test_unanswered_questions_stay_out_of_the_public_feed(): void
    {
        $this->actAsUser();

        MonkQuestion::query()->create([
            'user_id' => User::factory()->create()->id,
            'question' => 'မေးခွန်း',
            'status' => MonkQuestion::STATUS_PENDING,
            'is_public' => false,
        ]);

        $this->getJson('/api/mindfulness/monk/answers')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_monk_endpoints_require_authentication(): void
    {
        $this->getJson('/api/mindfulness/monk/questions')->assertUnauthorized();
        $this->postJson('/api/mindfulness/monk/questions', ['question' => 'မေးခွန်းတစ်ခု'])->assertUnauthorized();
        $this->getJson('/api/mindfulness/monk/answers')->assertUnauthorized();
    }

    private function bindFakeAi(string $answer): void
    {
        $this->app->bind(AiClient::class, fn () => new class($answer) implements AiClient
        {
            public function __construct(private readonly string $answer) {}

            public function generate(string $prompt): string
            {
                return $this->answer;
            }

            public function generateJson(string $prompt): array
            {
                return [];
            }

            public function driverName(): string
            {
                return 'fake';
            }
        });
    }

    private function actAsUser(): User
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        return $user;
    }
}
