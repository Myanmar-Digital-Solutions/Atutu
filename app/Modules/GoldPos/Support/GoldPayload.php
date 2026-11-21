<?php

namespace App\Modules\GoldPos\Support;

use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\GoldTicketLine;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\PawnPayment;
use App\Modules\GoldPos\Models\Rate;
use App\Modules\GoldPos\Models\StockMovement;
use App\Modules\Suite\Models\SuiteMember;

/**
 * The JSON shape Gold POS hands out.
 *
 * A weight leaves here twice: as the micrograms the shop is built on, and as the
 * figure a counter actually reads in the unit the trade quotes in. The client
 * never converts anything, because a browser that rounds a kyattha differently to
 * the server is a browser that starts arguing with a customer about weight.
 *
 * Money travels as the whole kyat it is stored as. Formatting it is the screen's
 * job; deciding it is not.
 */
final class GoldPayload
{
    /**
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    public static function lot(Lot $lot, array $units, string $unit = GoldUnits::DEFAULT_UNIT): array
    {
        return [
            'id' => (int) $lot->id,
            'number' => $lot->number,
            'label' => $lot->label,
            'kind' => $lot->kind,
            'status' => $lot->status,
            'source' => $lot->source,
            'fineness' => GoldUnits::fineness((int) $lot->fineness),
            'carat' => GoldUnits::carat((int) $lot->fineness),
            'weight_ug' => (int) $lot->weight_ug,
            'fine_weight_ug' => $lot->fineWeightUg(),
            'pieces' => (int) $lot->quantity,
            'cost' => (int) $lot->cost,
            'is_in_stock' => $lot->isInStock(),
            'branch' => self::branch($lot->branch),
            'item' => $lot->item === null ? null : ['id' => (int) $lot->item->id, 'name' => $lot->item->name],
            'party' => $lot->party === null ? null : ['id' => (int) $lot->party->id, 'name' => $lot->party->name],
            'melted_from' => $lot->meltedFrom === null ? null : ['id' => (int) $lot->meltedFrom->id, 'number' => $lot->meltedFrom->number],
            'note' => $lot->note,
            'created_at' => $lot->created_at?->toIso8601String(),
        ] + self::weight($units, $unit, (int) $lot->weight_ug);
    }

    /**
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    public static function movement(StockMovement $movement, array $units, string $unit = GoldUnits::DEFAULT_UNIT): array
    {
        $weight = (int) $movement->weight_ug;

        return [
            'id' => (int) $movement->id,
            'kind' => $movement->kind,
            'is_stock' => $movement->isStock(),
            'is_custody' => $movement->isCustody(),
            'fineness' => GoldUnits::fineness((int) $movement->fineness),
            'occurred_on' => $movement->occurred_on?->toDateString(),
            'value' => (int) $movement->value,
            'reason' => $movement->reason,
            'branch' => self::branch($movement->branch),
            'lot' => $movement->lot === null ? null : [
                'id' => (int) $movement->lot->id,
                'number' => $movement->lot->number,
                'label' => $movement->lot->label,
                'kind' => $movement->lot->kind,
            ],
            'ticket' => $movement->ticket === null ? null : [
                'id' => (int) $movement->ticket->id,
                'number' => $movement->ticket->number,
                'kind' => $movement->ticket->kind,
            ],
            'pawn' => $movement->pawn === null ? null : ['id' => (int) $movement->pawn->id, 'number' => $movement->pawn->number],
            'actor' => self::member($movement->actor),
        ] + self::weight($units, $unit, $weight);
    }

    /**
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    public static function ticket(GoldTicket $ticket, array $units, string $unit = GoldUnits::DEFAULT_UNIT): array
    {
        return [
            'id' => (int) $ticket->id,
            'number' => $ticket->number,
            'kind' => $ticket->kind,
            'status' => $ticket->status,
            'occurred_on' => $ticket->occurred_on?->toDateString(),
            'currency' => $ticket->currency,
            'wastage_ug' => (int) $ticket->wastage_ug,
            'stock_in_value' => (int) $ticket->stock_in_value,
            'stock_out_cost' => (int) $ticket->stock_out_cost,
            'sell_value' => (int) $ticket->sell_value,
            'making_charge' => (int) $ticket->making_charge,
            'discount' => (int) $ticket->discount,
            'money_in' => (int) $ticket->money_in,
            'money_out' => (int) $ticket->money_out,
            'net_money' => $ticket->netMoney(),
            'payment_method' => $ticket->payment_method,
            'payment_reference' => $ticket->payment_reference,
            'jeweler' => $ticket->jeweler,
            'note' => $ticket->note,
            'voided_at' => $ticket->voided_at?->toIso8601String(),
            'void_reason' => $ticket->void_reason,
            'branch' => self::branch($ticket->branch),
            'target_branch' => self::branch($ticket->targetBranch),
            'party' => $ticket->party === null ? null : ['id' => (int) $ticket->party->id, 'name' => $ticket->party->name],
            'created_by' => self::member($ticket->creator),
            'journal_id' => $ticket->journal_id === null ? null : (int) $ticket->journal_id,
            'created_at' => $ticket->created_at?->toIso8601String(),
            'lines' => $ticket->relationLoaded('lines')
                ? $ticket->lines->map(static fn (GoldTicketLine $line): array => self::line($line, $units, $unit))->all()
                : [],
        ] + self::weight($units, $unit, (int) $ticket->gross_weight_ug) + [
            'fine_weight_ug' => (int) $ticket->fine_weight_ug,
        ];
    }

    /**
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    public static function line(GoldTicketLine $line, array $units, string $unit = GoldUnits::DEFAULT_UNIT): array
    {
        return [
            'id' => (int) $line->id,
            'direction' => $line->direction,
            'label' => $line->label,
            'kind' => $line->kind,
            'fineness' => GoldUnits::fineness((int) $line->fineness),
            'carat' => GoldUnits::carat((int) $line->fineness),
            'pieces' => (int) $line->quantity,
            'rate_per_kyattha' => (int) $line->rate_per_kyattha,
            'making_charge' => (int) $line->making_charge,
            'amount' => (int) $line->amount,
            'cost' => (int) $line->cost,
            'lot' => $line->lot === null ? null : [
                'id' => (int) $line->lot->id,
                'number' => $line->lot->number,
                'label' => $line->lot->label,
                'status' => $line->lot->status,
            ],
        ] + self::weight($units, $unit, (int) $line->weight_ug);
    }

    /**
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    public static function pawn(Pawn $pawn, array $units, string $unit = GoldUnits::DEFAULT_UNIT): array
    {
        return [
            'id' => (int) $pawn->id,
            'number' => $pawn->number,
            'description' => $pawn->description,
            'status' => $pawn->status,
            'is_live' => $pawn->isLive(),
            'is_overdue' => $pawn->isOverdue(),
            'fineness' => GoldUnits::fineness((int) $pawn->fineness),
            'carat' => GoldUnits::carat((int) $pawn->fineness),
            'fine_weight_ug' => (int) $pawn->fine_weight_ug,
            'valuation' => (int) $pawn->valuation,
            'principal' => (int) $pawn->principal,
            'principal_outstanding' => $pawn->principalOutstanding(),
            'principal_repaid' => (int) $pawn->principal_repaid,
            'interest_repaid' => (int) $pawn->interest_repaid,
            'interest_bps' => (int) $pawn->interest_bps,
            'extensions' => (int) $pawn->extensions,
            'start_on' => $pawn->start_on?->toDateString(),
            'due_on' => $pawn->due_on?->toDateString(),
            'closed_at' => $pawn->closed_at?->toIso8601String(),
            'currency' => $pawn->currency,
            'payment_method' => $pawn->payment_method,
            'payment_reference' => $pawn->payment_reference,
            'note' => $pawn->note,
            'branch' => self::branch($pawn->branch),
            'party' => $pawn->party === null ? null : [
                'id' => (int) $pawn->party->id,
                'name' => $pawn->party->name,
                'phone' => $pawn->party->phone,
            ],
            'lot' => $pawn->lot === null ? null : ['id' => (int) $pawn->lot->id, 'number' => $pawn->lot->number, 'label' => $pawn->lot->label],
            'created_by' => self::member($pawn->creator),
            'journal_id' => $pawn->journal_id === null ? null : (int) $pawn->journal_id,
            'payments' => $pawn->relationLoaded('payments')
                ? $pawn->payments->map(static fn (PawnPayment $payment): array => self::payment($payment))->all()
                : [],
        ] + self::weight($units, $unit, (int) $pawn->weight_ug);
    }

    /**
     * @return array<string, mixed>
     */
    public static function payment(PawnPayment $payment): array
    {
        return [
            'id' => (int) $payment->id,
            'kind' => $payment->kind,
            'amount' => (int) $payment->amount,
            'interest_outstanding' => (int) $payment->interest_outstanding,
            'occurred_on' => $payment->occurred_on?->toDateString(),
            'payment_method' => $payment->payment_method,
            'note' => $payment->note,
            'actor' => self::member($payment->actor),
            'journal_id' => $payment->journal_id === null ? null : (int) $payment->journal_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rate(Rate $rate): array
    {
        return [
            'id' => (int) $rate->id,
            'kind' => $rate->kind,
            'is_buy' => $rate->isBuy(),
            'fineness' => GoldUnits::fineness((int) $rate->fineness),
            'carat' => GoldUnits::carat((int) $rate->fineness),
            'price_per_kyattha' => (int) $rate->price_per_kyattha,
            'making_charge_per_kyattha' => (int) $rate->making_charge_per_kyattha,
            'wastage_bps' => (int) $rate->wastage_bps,
            'effective_on' => $rate->effective_on?->toDateString(),
            'note' => $rate->note,
            'branch' => self::branch($rate->branch),
            'created_by' => self::member($rate->creator),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function branch(?Branch $branch): ?array
    {
        if ($branch === null) {
            return null;
        }

        return [
            'id' => (int) $branch->id,
            'name' => $branch->name,
            'code' => $branch->code,
            'is_head_office' => (bool) $branch->is_head_office,
            'is_active' => (bool) $branch->is_active,
            'address' => $branch->address,
            'phone' => $branch->phone,
        ];
    }

    /**
     * A rate card line as the counter reads it, with the fineness it is quoted at
     * beside the carat a customer recognises.
     *
     * @return array<string, mixed>
     */
    public static function card(array $card): array
    {
        return $card + [
            'fineness' => GoldUnits::fineness((int) ($card['rate_fineness'] ?? GoldUnits::PURE)),
            'carat' => GoldUnits::carat((int) ($card['rate_fineness'] ?? GoldUnits::PURE)),
        ];
    }

    /**
     * The shop's own ladder, so a screen can offer the units without being told
     * what a kyattha weighs.
     *
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return list<array<string, mixed>>
     */
    public static function units(array $units): array
    {
        $rows = [];

        foreach ($units as $key => $unit) {
            $rows[] = [
                'key' => $key,
                'name' => $unit['name'],
                'burmese' => $unit['burmese'],
                'ug' => (int) $unit['ug'],
                'grams' => round($unit['ug'] / 1_000_000, 4),
                'is_default' => $key === GoldUnits::DEFAULT_UNIT,
            ];
        }

        return $rows;
    }

    public static function member(?SuiteMember $member): ?array
    {
        if ($member === null) {
            return null;
        }

        return [
            'id' => (int) $member->id,
            'name' => $member->user?->name ?? $member->display_name ?? 'Member '.$member->id,
            'role' => $member->role,
        ];
    }

    /**
     * A weight three ways: the authority in micrograms, the number the shop types
     * and reads, and the string that goes on the slip.
     *
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    public static function weight(array $units, string $unit, int $weightUg): array
    {
        return [
            'weight_ug' => $weightUg,
            'weight_unit' => $unit,
            'quantity' => GoldUnits::quantity($units, $unit, abs($weightUg)) * ($weightUg < 0 ? -1 : 1),
            'weight_label' => GoldUnits::format($units, $unit, abs($weightUg)).($weightUg < 0 ? ' −' : ''),
        ];
    }
}
