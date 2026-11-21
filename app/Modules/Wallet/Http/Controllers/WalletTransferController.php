<?php

namespace App\Modules\Wallet\Http\Controllers;

use App\Modules\Chat\Http\Resources\MessageResource;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Http\Resources\WalletTransferResource;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Services\WalletSecurityService;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Services\WalletTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletTransferController extends Controller
{
    public function index(Request $request, WalletService $wallet): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'direction' => ['nullable', 'in:all,in,out'],
            'status' => ['nullable', 'in:pending,accepted,returned,expired'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);
        $userId = $request->user()->id;

        $query = WalletTransfer::query()
            ->with(['sender', 'recipient'])
            ->where(function ($builder) use ($userId): void {
                $builder->where('sender_id', $userId)->orWhere('recipient_id', $userId);
            })
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        if (($validated['direction'] ?? 'all') === 'in') {
            $query->where('recipient_id', $userId);
        } elseif (($validated['direction'] ?? 'all') === 'out') {
            $query->where('sender_id', $userId);
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $transfers = $query->limit($limit + 1)->get();
        $hasMore = $transfers->count() > $limit;

        return response()->json([
            'data' => $transfers
                ->take($limit)
                ->map(fn (WalletTransfer $transfer) => (new WalletTransferResource($transfer))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function resolve(
        Request $request,
        WalletTransferService $transfers,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'recipient' => ['required', 'string', 'max:80'],
        ]);

        $recipient = $transfers->resolveRecipient($request->user(), $validated['recipient']);

        return response()->json([
            'recipient' => (new UserResource($recipient))->resolve($request),
            'wallet_number' => $wallet->accountNumber($recipient),
        ]);
    }

    public function instant(
        Request $request,
        WalletTransferService $transfers,
        WalletService $wallet,
        WalletSecurityService $security,
    ): JsonResponse {
        $validated = $request->validate([
            'recipient_id' => ['nullable', 'integer', 'exists:users,id', 'required_without:recipient'],
            'recipient' => ['nullable', 'string', 'max:80', 'required_without:recipient_id'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:100'],
            'pin' => ['nullable', 'digits_between:4,6'],
        ]);

        $sender = $request->user();
        $security->verify($sender, $validated['pin'] ?? null);

        $recipient = isset($validated['recipient_id'])
            ? User::query()->findOrFail((int) $validated['recipient_id'])
            : $transfers->resolveRecipient($sender, (string) $validated['recipient']);

        $transfer = $transfers->instant(
            $sender,
            $recipient,
            (int) $validated['amount'],
            $validated['note'] ?? null,
        );

        return response()->json([
            'wallet' => $wallet->summary($sender),
            'transfer' => (new WalletTransferResource($transfer))->resolve($request),
            'fee' => (int) $transfer->fee,
        ], 201);
    }

    public function store(
        Request $request,
        WalletTransferService $transfers,
        WalletService $wallet,
        WalletSecurityService $security,
    ): JsonResponse {
        $validated = $request->validate([
            'recipient_id' => ['nullable', 'integer', 'exists:users,id', 'required_without:recipient'],
            'recipient' => ['nullable', 'string', 'max:80', 'required_without:recipient_id'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:100'],
            'conversation_id' => ['nullable', 'integer', 'exists:conversations,id'],
            'pin' => ['nullable', 'digits_between:4,6'],
        ]);

        $sender = $request->user();
        $security->verify($sender, $validated['pin'] ?? null);

        $recipient = isset($validated['recipient_id'])
            ? User::query()->findOrFail((int) $validated['recipient_id'])
            : $transfers->resolveRecipient($sender, (string) $validated['recipient']);

        $conversation = isset($validated['conversation_id'])
            ? Conversation::query()->findOrFail($validated['conversation_id'])
            : null;

        $transfer = $transfers->create(
            $request->user(),
            $recipient,
            (int) $validated['amount'],
            $validated['note'] ?? null,
            $conversation,
        );

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'transfer' => (new WalletTransferResource($transfer))->resolve($request),
            'message' => $this->messagePayload($transfer->message, $request),
        ], 201);
    }

    public function show(
        Request $request,
        WalletTransfer $transfer,
        WalletTransferService $transfers,
    ): JsonResponse {
        $this->authorizeParticipant($request, $transfer);
        $transfer = $transfers->expireIfNeeded($transfer);

        return response()->json([
            'transfer' => (new WalletTransferResource($transfer))->resolve($request),
        ]);
    }

    public function accept(
        Request $request,
        WalletTransfer $transfer,
        WalletTransferService $transfers,
        WalletService $wallet,
    ): JsonResponse {
        $transfer = $transfers->accept($request->user(), $transfer);

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'transfer' => (new WalletTransferResource($transfer))->resolve($request),
            'message' => $this->messagePayload($transfer->message, $request),
        ]);
    }

    public function returnTransfer(
        Request $request,
        WalletTransfer $transfer,
        WalletTransferService $transfers,
        WalletService $wallet,
    ): JsonResponse {
        $transfer = $transfers->returnTransfer($request->user(), $transfer);

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'transfer' => (new WalletTransferResource($transfer))->resolve($request),
            'message' => $this->messagePayload($transfer->message, $request),
        ]);
    }

    private function authorizeParticipant(Request $request, WalletTransfer $transfer): void
    {
        if (! in_array($request->user()->id, [$transfer->sender_id, $transfer->recipient_id], true)) {
            abort(404);
        }
    }

    private function messagePayload(?Message $message, Request $request): ?array
    {
        if ($message === null) {
            return null;
        }

        $message->load(['sender', 'reactions', 'replyTo.sender', 'reference']);

        return (new MessageResource($message))->resolve($request);
    }
}
