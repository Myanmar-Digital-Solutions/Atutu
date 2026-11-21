<?php

namespace App\Modules\Invoices\Contracts;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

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
