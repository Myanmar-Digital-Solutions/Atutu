<?php

namespace App\Modules\GoldPos\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One piece of gold crossing the counter, and the rate it crossed at.
 *
 * The line keeps the rate the merchant confirmed, not the one on the card today:
 * a ticket read next year must say what was paid for it, and a shop that rewrites
 * its price list must not rewrite the week's takings along with it.
 *
 * The cost travels with a line going out, because the only honest answer to
 * "what did that sale earn?" is the price the shop itself paid for that metal.
 */
class GoldTicketLine extends Model
{
    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    public const DIRECTIONS = [self::DIRECTION_IN, self::DIRECTION_OUT];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_ticket_lines';

    protected $fillable = [
        'workspace_id',
        'ticket_id',
        'lot_id',
        'direction',
        'label',
        'kind',
        'fineness',
        'weight_ug',
        'quantity',
        'rate_per_kyattha',
        'making_charge',
        'amount',
        'cost',
        'position',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(GoldTicket::class, 'ticket_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class, 'lot_id');
    }

    public function isIn(): bool
    {
        return $this->direction === self::DIRECTION_IN;
    }

    /** What the metal earned before the bench work and before any discount. */
    public function metalAmount(): int
    {
        return max(0, (int) $this->amount - (int) $this->making_charge);
    }
}
