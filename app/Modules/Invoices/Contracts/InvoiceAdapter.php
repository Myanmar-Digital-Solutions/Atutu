<?php

namespace App\Modules\Invoices\Contracts;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

/**
 * Read-only projection of one service's billing records onto the member's
 * invoice registry.
 *
 * This contract is intentionally read-only: an adapter lists and finds the
 * receipts/orders/rides/etc. its owning module already recorded, and never
 * creates a charge, takes payment, or changes state. Checkout, payment and
 * settlement stay with each owning module's own endpoints (for example shop
 * orders, taxi rides, bill payments, membership subscriptions and HireMe
 * invoices), so there is exactly one place per service that moves money.
 * `POST /api/v1/invoices/{service}/{id}/email` only mails a rendered copy of
 * the projection and is the sole non-read action on this surface.
 */
interface InvoiceAdapter
{
    public function key(): string;

    public function label(): string;

    /**
     * @return list<InvoiceDocument>
     */
    public function listFor(User $user): array;

    public function findFor(User $user, string $id): ?InvoiceDocument;
}
