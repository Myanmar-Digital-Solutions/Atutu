<?php

namespace App\Modules\Wallet\Http\Controllers;

use App\Modules\Chat\Http\Resources\MessageResource;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Http\Resources\RedPacketResource;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Services\RedPacketService;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RedPacketController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'state' => ['nullable', 'string', 'in:all,active,finished,expired'],
            'role' => ['nullable', 'string', 'in:all,sent,received'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $limit = (int) ($validated['limit'] ?? 30);

        $query = RedPacket::query()
            ->where(function ($query) use ($user): void {
                $query->where('sender_id', $user->id)
                    ->orWhereHas('claims', fn ($query) => $query
                        ->where('user_id', $user->id))
                    ->orWhereHas('conversation.participants', fn ($query) => $query
                        ->where('users.id', $user->id));
            })
            ->with(['sender', 'claims.user', 'conversation.participants'])
            ->orderByDesc('id')
            ->limit($limit);

        if (($validated['role'] ?? 'all') === 'sent') {
            $query->where('sender_id', $user->id);
        } elseif (($validated['role'] ?? 'all') === 'received') {
            $query->where('sender_id', '!=', $user->id);
        }

        $now = now();

        match ($validated['state'] ?? 'all') {
            'active' => $query->where('status', RedPacket::STATUS_ACTIVE)
                ->where('expires_at', '>', $now),
            'finished' => $query->where('status', RedPacket::STATUS_FINISHED),
            'expired' => $query->where(fn ($query) => $query
                ->where('status', RedPacket::STATUS_EXPIRED)
                ->orWhere(fn ($query) => $query
                    ->where('status', RedPacket::STATUS_ACTIVE)
                    ->where('expires_at', '<=', $now))),
            default => null,
        };

        $packets = $query->get();

        return response()->json([
            'data' => $packets
                ->map(fn (RedPacket $packet) => (new RedPacketResource($packet))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function store(
        Request $request,
        Conversation $conversation,
        RedPacketService $redPackets,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'total_amount' => ['required', 'integer', 'min:1'],
            'count' => ['required', 'integer', 'min:1'],
            'greeting' => ['nullable', 'string', 'max:50'],
            'type' => ['nullable', 'string', 'in:lucky,equal'],
        ]);

        $redPacket = $redPackets->create(
            $request->user(),
            $conversation,
            (int) $validated['total_amount'],
            (int) $validated['count'],
            $validated['greeting'] ?? null,
            $validated['type'] ?? RedPacket::TYPE_LUCKY,
        );

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'red_packet' => (new RedPacketResource($redPacket))->resolve($request),
            'message' => $this->messagePayload($redPacket->message, $request),
        ], 201);
    }

    public function storeShared(
        Request $request,
        RedPacketService $redPackets,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'total_amount' => ['required', 'integer', 'min:1'],
            'count' => ['required', 'integer', 'min:1'],
            'greeting' => ['nullable', 'string', 'max:50'],
            'type' => ['nullable', 'string', 'in:lucky,equal'],
        ]);

        $redPacket = $redPackets->createShareable(
            $request->user(),
            (int) $validated['total_amount'],
            (int) $validated['count'],
            $validated['greeting'] ?? null,
            $validated['type'] ?? RedPacket::TYPE_LUCKY,
        );

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'red_packet' => (new RedPacketResource($redPacket))->resolve($request),
        ], 201);
    }

    public function showByCode(
        Request $request,
        string $code,
        RedPacketService $redPackets,
    ): JsonResponse {
        $redPacket = $redPackets->findByCode($code);

        return response()->json([
            'red_packet' => (new RedPacketResource($redPacket))->resolve($request),
        ]);
    }

    public function claimByCode(
        Request $request,
        string $code,
        RedPacketService $redPackets,
    ): JsonResponse {
        $redPacket = $redPackets->findByCode($code);
        $result = $redPackets->claim($request->user(), $redPacket);

        return response()->json([
            'claim' => [
                'id' => $result['claim']->id,
                'amount' => $result['claim']->amount,
                'created_at' => optional($result['claim']->created_at)->toIso8601String(),
            ],
            'red_packet' => (new RedPacketResource($result['packet']))->resolve($request),
        ]);
    }

    public function show(
        Request $request,
        RedPacket $redPacket,
        RedPacketService $redPackets,
    ): JsonResponse {
        $this->authorizeAccess($request, $redPacket);
        $redPacket = $redPackets->expireIfNeeded($redPacket);

        return response()->json([
            'red_packet' => (new RedPacketResource($redPacket))->resolve($request),
        ]);
    }

    public function claim(
        Request $request,
        RedPacket $redPacket,
        RedPacketService $redPackets,
    ): JsonResponse {
        $this->authorizeAccess($request, $redPacket);

        $result = $redPackets->claim($request->user(), $redPacket);

        return response()->json([
            'claim' => [
                'id' => $result['claim']->id,
                'amount' => $result['claim']->amount,
                'created_at' => optional($result['claim']->created_at)->toIso8601String(),
            ],
            'red_packet' => (new RedPacketResource($result['packet']))->resolve($request),
        ]);
    }

    public function claims(
        Request $request,
        RedPacket $redPacket,
        RedPacketService $redPackets,
    ): JsonResponse {
        $this->authorizeAccess($request, $redPacket);
        $redPacket = $redPackets->expireIfNeeded($redPacket);
        $payload = (new RedPacketResource($redPacket))->resolve($request);

        return response()->json(['data' => $payload['claims']]);
    }

    private function authorizeAccess(Request $request, RedPacket $redPacket): void
    {
        $user = $request->user();

        if ($redPacket->conversation_id === null) {
            // Shareable packets are guarded by their unguessable code. Only
            // the sender and people who already opened one may address it by
            // its sequential id, otherwise ids could be enumerated.
            $hasClaim = $redPacket->claims()
                ->where('user_id', $user->id)
                ->exists();

            if ($redPacket->sender_id !== $user->id && ! $hasClaim) {
                abort(404);
            }

            return;
        }

        $isParticipant = $redPacket->conversation
            ->participants()
            ->whereKey($user->id)
            ->exists();

        if (! $isParticipant) {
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
