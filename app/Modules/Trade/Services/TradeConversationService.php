<?php

namespace App\Modules\Trade\Services;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Trade\Models\TradeRfq;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * RFQ threads live in the existing Chat tables. Nothing here duplicates the
 * messaging system: participants and messages are the Chat module's own rows.
 */
class TradeConversationService
{
    public function __construct(private readonly TradeAccessService $access) {}

    public function forRfq(TradeRfq $rfq): Conversation
    {
        $conversation = $this->existing($rfq);

        if ($conversation !== null) {
            return $conversation;
        }

        return DB::transaction(function () use ($rfq): Conversation {
            $locked = TradeRfq::query()->whereKey($rfq->getKey())->lockForUpdate()->firstOrFail();

            $conversation = $this->existing($locked);

            if ($conversation !== null) {
                return $conversation;
            }

            $conversation = Conversation::query()->create([
                'type' => 'group',
                'title' => mb_substr('RFQ: '.$locked->title, 0, 120),
                'description' => mb_substr('Trade request for quotation #'.$locked->id, 0, 255),
                'created_by' => $locked->buyer_user_id,
            ]);

            $buyerIds = $this->buyerUserIds($locked);

            $conversation->participants()->syncWithoutDetaching(
                $buyerIds->mapWithKeys(fn (int $id) => [
                    $id => ['role' => $id === (int) $locked->buyer_user_id
                        ? Conversation::ROLE_OWNER
                        : Conversation::ROLE_MEMBER],
                ])->all(),
            );

            $locked->forceFill(['conversation_id' => $conversation->id])->save();
            $rfq->setAttribute('conversation_id', $conversation->id);

            return $conversation;
        });
    }

    /**
     * @param  iterable<int>  $userIds
     */
    public function addMembers(TradeRfq $rfq, iterable $userIds): void
    {
        $conversation = $this->forRfq($rfq);

        $ids = collect($userIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $conversation->participants()->syncWithoutDetaching(
            $ids->mapWithKeys(fn (int $id) => [$id => ['role' => Conversation::ROLE_MEMBER]])->all(),
        );
    }

    private function existing(TradeRfq $rfq): ?Conversation
    {
        if ($rfq->conversation_id === null) {
            return null;
        }

        return Conversation::query()->find($rfq->conversation_id);
    }

    /**
     * @return Collection<int, int>
     */
    private function buyerUserIds(TradeRfq $rfq): Collection
    {
        $ids = collect([(int) $rfq->buyer_user_id]);

        if ($rfq->buyer_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $rfq->buyer_org_id));
        }

        return $ids->filter(fn (int $id) => $id > 0)->unique()->values();
    }
}
