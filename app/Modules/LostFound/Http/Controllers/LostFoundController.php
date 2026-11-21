<?php

namespace App\Modules\LostFound\Http\Controllers;

use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\LostFound\Services\LostFoundService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LostFoundController extends Controller
{
    public function meta(LostFoundService $lostFound): JsonResponse
    {
        return response()->json($lostFound->meta());
    }

    public function index(Request $request, LostFoundService $lostFound): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', 'in:lost,found'],
            'category' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:80'],
            'reward_only' => ['nullable', 'boolean'],
            'claimed' => ['nullable', 'boolean'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:100'],
        ]);

        return response()->json(
            $lostFound->browse($request->user(), $validated),
        );
    }

    public function mine(Request $request, LostFoundService $lostFound, WalletService $wallet): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', 'in:lost,found'],
            'category' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:80'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json(
            $lostFound->myPosts($request->user(), $validated) + [
                'wallet' => $wallet->summary($request->user()),
            ],
        );
    }

    public function store(
        Request $request,
        LostFoundService $lostFound,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'type' => ['required', 'in:lost,found'],
            'category' => ['nullable', 'string', 'max:32'],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:5000'],
            'location_label' => ['required', 'string', 'max:200'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:today'],
            'reward_amount' => ['nullable', 'integer', 'min:0'],
            'contact_note' => ['nullable', 'string', 'max:255'],
            'photo' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.(int) config('atutu.lost_found.photo_max_kb', 4096),
            ],
        ]);

        $post = $lostFound->createPost($request->user(), $validated, $request->file('photo'));

        return response()->json([
            'post' => $lostFound->presentPost($post, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ], 201);
    }

    public function show(
        Request $request,
        LostFoundPost $post,
        LostFoundService $lostFound,
    ): JsonResponse {
        $post = $lostFound->showPost($post, $request->user());

        return response()->json([
            'post' => $lostFound->presentPost($post, $request->user()),
        ]);
    }

    public function update(
        Request $request,
        LostFoundPost $post,
        LostFoundService $lostFound,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'type' => ['sometimes', 'in:lost,found'],
            'category' => ['sometimes', 'string', 'max:32'],
            'title' => ['sometimes', 'string', 'max:160'],
            'description' => ['sometimes', 'string', 'max:5000'],
            'location_label' => ['sometimes', 'string', 'max:200'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'occurred_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'reward_amount' => ['sometimes', 'integer', 'min:0'],
            'contact_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'remove_photo' => ['sometimes', 'boolean'],
            'photo' => [
                'sometimes',
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.(int) config('atutu.lost_found.photo_max_kb', 4096),
            ],
        ]);

        $removePhoto = (bool) ($validated['remove_photo'] ?? false);
        unset($validated['remove_photo']);

        $updated = $lostFound->updatePost(
            $request->user(),
            $post,
            $validated,
            $request->file('photo'),
            $removePhoto,
        );

        return response()->json([
            'post' => $lostFound->presentPost($updated, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function cancel(
        Request $request,
        LostFoundPost $post,
        LostFoundService $lostFound,
        WalletService $wallet,
    ): JsonResponse {
        $cancelled = $lostFound->cancelPost($request->user(), $post);

        return response()->json([
            'post' => $lostFound->presentPost($cancelled, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function claim(
        Request $request,
        LostFoundPost $post,
        LostFoundService $lostFound,
    ): JsonResponse {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'proof_note' => ['nullable', 'string', 'max:2000'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'reward_amount' => ['nullable', 'integer', 'min:0'],
        ]);

        $claim = $lostFound->submitClaim($request->user(), $post, $validated);

        return response()->json([
            'claim' => $lostFound->presentClaim($claim, $request->user()),
            'post' => $lostFound->presentPost($claim->post, $request->user()),
        ], 201);
    }

    public function postClaims(
        Request $request,
        LostFoundPost $post,
        LostFoundService $lostFound,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json(
            $lostFound->claimsOnPost($request->user(), $post, $validated),
        );
    }

    public function claims(Request $request, LostFoundService $lostFound): JsonResponse
    {
        $validated = $request->validate([
            'role' => ['nullable', 'in:all,claimant,poster'],
            'status' => ['nullable', 'string', 'max:20'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json(
            $lostFound->claimsFor($request->user(), $validated),
        );
    }

    public function showClaim(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
        WalletService $wallet,
    ): JsonResponse {
        $this->authorizeParticipant($request, $claim);

        return response()->json([
            'claim' => $lostFound->presentClaim($claim, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function accept(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
        WalletService $wallet,
    ): JsonResponse {
        $accepted = $lostFound->acceptClaim($request->user(), $claim);

        return response()->json([
            'claim' => $lostFound->presentClaim($accepted, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function reject(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $rejected = $lostFound->rejectClaim(
            $request->user(),
            $claim,
            $validated['reason'] ?? null,
        );

        return response()->json([
            'claim' => $lostFound->presentClaim($rejected, $request->user()),
        ]);
    }

    public function withdraw(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
    ): JsonResponse {
        $withdrawn = $lostFound->withdrawClaim($request->user(), $claim);

        return response()->json([
            'claim' => $lostFound->presentClaim($withdrawn, $request->user()),
        ]);
    }

    public function cancelHandover(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
        WalletService $wallet,
    ): JsonResponse {
        $cancelled = $lostFound->cancelHandover($request->user(), $claim);

        return response()->json([
            'claim' => $lostFound->presentClaim($cancelled, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function confirm(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'handover_code' => ['required', 'string', 'max:12'],
        ]);

        $completed = $lostFound->confirmHandover(
            $request->user(),
            $claim,
            (string) $validated['handover_code'],
        );

        return response()->json([
            'claim' => $lostFound->presentClaim($completed, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function dispute(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $disputed = $lostFound->disputeClaim(
            $request->user(),
            $claim,
            (string) $validated['reason'],
        );

        return response()->json([
            'claim' => $lostFound->presentClaim($disputed, $request->user()),
        ]);
    }

    private function authorizeParticipant(Request $request, LostFoundClaim $claim): void
    {
        $userId = (int) $request->user()->id;
        $post = $claim->post;

        if ($post === null || ! in_array($userId, [(int) $claim->claimant_id, (int) $post->user_id], true)) {
            abort(404);
        }
    }
}
