<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Http\Resources\AiMessageResource;
use App\Modules\Mindfulness\Models\AiConversation;
use App\Modules\Mindfulness\Models\AiMessage;
use App\Modules\Mindfulness\Support\DhammaAiService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

class DhammaAiController extends Controller
{
    public function __construct(private readonly DhammaAiService $ai) {}

    public function suggested(): JsonResponse
    {
        return response()->json([
            'data' => collect(DhammaAiService::SUGGESTED_QUESTIONS)
                ->map(fn (array $row) => [
                    'question' => $row['question'],
                    'question_en' => $row['question_en'],
                ])
                ->values()
                ->all(),
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $conversations = AiConversation::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (AiConversation $conversation) => [
                'id' => $conversation->id,
                'title' => $conversation->title,
                'last_message_at' => optional($conversation->last_message_at)->toIso8601String(),
            ]);

        return response()->json(['data' => $conversations->values()->all()]);
    }

    public function messages(Request $request, int $conversation): JsonResponse
    {
        $model = AiConversation::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($conversation);

        $messages = $model->messages()
            ->orderBy('id')
            ->limit(200)
            ->get();

        return response()->json([
            'conversation' => [
                'id' => $model->id,
                'title' => $model->title,
                'last_message_at' => optional($model->last_message_at)->toIso8601String(),
            ],
            'data' => AiMessageResource::collection($messages)->resolve($request),
        ]);
    }

    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:2000'],
            'conversation_id' => ['nullable', 'integer', 'exists:mindfulness_ai_conversations,id'],
            'language' => ['nullable', 'string', 'max:8'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $conversation = null;
        if (isset($validated['conversation_id'])) {
            $conversation = AiConversation::query()
                ->where('user_id', $user->id)
                ->findOrFail($validated['conversation_id']);
        }

        try {
            $result = $this->ai->ask(
                $user,
                $conversation,
                $validated['message'],
                $validated['language'] ?? 'my',
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => DhammaAiService::describeFailure($e),
            ], 503);
        }

        return response()->json([
            'conversation' => [
                'id' => $result['conversation']->id,
                'title' => $result['conversation']->title,
                'last_message_at' => optional($result['conversation']->last_message_at)->toIso8601String(),
            ],
            'user_message' => (new AiMessageResource($result['user_message']))->resolve($request),
            'assistant_message' => (new AiMessageResource($result['assistant_message']))->resolve($request),
        ]);
    }

    public function feedback(Request $request, int $message): JsonResponse
    {
        $validated = $request->validate([
            'feedback' => ['required', Rule::in(AiMessage::FEEDBACK)],
        ]);

        $model = $this->ownedMessage($request, $message);
        $model->feedback = $model->feedback === $validated['feedback'] ? null : $validated['feedback'];
        $model->save();

        return response()->json([
            'message' => (new AiMessageResource($model))->resolve($request),
        ]);
    }

    public function toggleSave(Request $request, int $message): JsonResponse
    {
        $model = $this->ownedMessage($request, $message);
        $model->is_saved = ! $model->is_saved;
        $model->save();

        return response()->json([
            'message' => (new AiMessageResource($model))->resolve($request),
        ]);
    }

    public function saved(Request $request): JsonResponse
    {
        $messages = AiMessage::query()
            ->saved()
            ->whereHas('conversation', fn ($query) => $query->where('user_id', $request->user()->id))
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => AiMessageResource::collection($messages)->resolve($request),
        ]);
    }

    private function ownedMessage(Request $request, int $message): AiMessage
    {
        /** @var AiMessage $model */
        $model = AiMessage::query()
            ->whereHas('conversation', fn ($query) => $query->where('user_id', $request->user()->id))
            ->findOrFail($message);

        return $model;
    }
}
