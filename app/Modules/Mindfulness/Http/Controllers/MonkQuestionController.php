<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Http\Resources\MonkQuestionResource;
use App\Modules\Mindfulness\Models\MonkQuestion;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

class MonkQuestionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $questions = MonkQuestion::query()
            ->where('user_id', $request->user()->id)
            ->with('answerer:id,name')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => MonkQuestionResource::collection($questions)->resolve($request),
            'meta' => [
                'pending' => (int) MonkQuestion::query()->where('user_id', $request->user()->id)->pending()->count(),
                'answered' => (int) MonkQuestion::query()->where('user_id', $request->user()->id)->answered()->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:5', 'max:2000'],
            'category' => ['nullable', Rule::in(MonkQuestion::CATEGORIES)],
        ]);

        $question = MonkQuestion::query()->create([
            'user_id' => $request->user()->id,
            'question' => trim($validated['question']),
            'category' => $validated['category'] ?? 'general',
            'status' => MonkQuestion::STATUS_PENDING,
        ]);

        return response()->json([
            'question' => (new MonkQuestionResource($question))->resolve($request),
        ], 201);
    }

    public function publicIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', Rule::in(MonkQuestion::CATEGORIES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 15);
        $page = (int) ($validated['page'] ?? 1);

        $query = MonkQuestion::query()
            ->public()
            ->with('answerer:id,name')
            ->when(isset($validated['category']), fn (Builder $query) => $query->where('category', $validated['category']))
            ->orderByDesc('answered_at')
            ->orderByDesc('id');

        $total = (clone $query)->count();

        return response()->json([
            'data' => MonkQuestionResource::collection(
                $query->forPage($page, $limit)->get(),
            )->resolve($request),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'has_more' => $page * $limit < $total,
            ],
        ]);
    }
}
