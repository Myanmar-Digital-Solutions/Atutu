<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HireRequestEvent extends Model
{
    public const TYPE_REQUEST_CREATED = 'request.created';

    public const TYPE_BID_PLACED = 'bid.placed';

    public const TYPE_BID_WITHDRAWN = 'bid.withdrawn';

    public const TYPE_BID_ACCEPTED = 'bid.accepted';

    public const TYPE_PRO_EN_ROUTE = 'pro.en_route';

    public const TYPE_PRO_ARRIVED = 'pro.arrived';

    public const TYPE_WORK_STARTED = 'work.started';

    public const TYPE_WORK_COMPLETED = 'work.completed';

    public const TYPE_REQUEST_CANCELLED = 'request.cancelled';

    public const TYPE_INVOICE_ISSUED = 'invoice.issued';

    public const TYPE_REVIEW_RECEIVED = 'review.received';

    public const TYPE_REVIEW_REPLIED = 'review.replied';

    public const TYPE_REVIEW_HIDDEN = 'review.hidden';

    public const TYPE_REVIEW_UNHIDDEN = 'review.unhidden';

    public const TYPE_REQUEST_LOCKED = 'request.locked';

    public const TYPE_REQUEST_EXPIRED = 'request.expired';

    public const TYPE_POSTING_FEE_PAID = 'posting_fee.paid';

    public const TYPE_POSTING_FEE_REFUNDED = 'posting_fee.refunded';

    public const TYPE_OFFER_CREATED = 'offer.created';

    public const TYPE_OFFER_ACCEPTED = 'offer.accepted';

    public const TYPE_OFFER_REJECTED = 'offer.rejected';

    public const TYPE_OFFER_WITHDRAWN = 'offer.withdrawn';

    public const TYPE_OFFER_SUPERSEDED = 'offer.superseded';

    public const TYPE_OFFER_EXPIRED = 'offer.expired';

    public const TYPE_SESSION_STARTED = 'session.started';

    public const TYPE_SESSION_COMPLETED = 'session.completed';

    public const TYPE_SESSION_APPROVED = 'session.approved';

    public const TYPE_SESSION_REWORK = 'session.rework_requested';

    public const TYPE_SESSION_CANCELLED = 'session.cancelled';

    public const TYPE_SESSION_MISSED = 'session.missed';

    public const TYPE_SESSION_RESCHEDULED = 'session.rescheduled';

    public const TYPE_INVOICE_PAYMENT_SENT = 'invoice.payment_sent';

    public const TYPE_INVOICE_PAID = 'invoice.paid';

    public const TYPE_INVOICE_DISPUTED = 'invoice.disputed';

    public const TYPE_INVOICE_VOID = 'invoice.void';

    public const TYPE_INVOICE_REFUNDED = 'invoice.refunded';

    public const TYPE_INVOICE_RELEASED = 'invoice.released';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'service_request_id',
        'session_id',
        'actor_id',
        'type',
        'message',
        'latitude',
        'longitude',
        'correlation_id',
        'ip_address',
        'data',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'data' => 'array',
        ];
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(HireServiceRequest::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(HireJobSession::class, 'session_id');
    }
}
