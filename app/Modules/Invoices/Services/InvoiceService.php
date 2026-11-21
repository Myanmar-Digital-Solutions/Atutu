<?php

namespace App\Modules\Invoices\Services;

use App\Modules\Invoices\Mail\InvoiceMail;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Invoices\Support\InvoicePdf;
use App\Modules\Invoices\Support\InvoiceRegistry;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class InvoiceService
{
    public function __construct(private readonly InvoiceRegistry $registry) {}

    /**
     * @param  array{service?: string, status?: string, q?: string, from?: string, to?: string, page?: int, per_page?: int}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(User $user, array $filters = []): array
    {
        $service = trim((string) ($filters['service'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $search = Str::lower(trim((string) ($filters['q'] ?? '')));
        $from = $this->date($filters['from'] ?? null);
        $to = $this->date($filters['to'] ?? null);

        $documents = [];

        foreach ($this->registry->all() as $key => $adapter) {
            if ($service !== '' && $key !== $service) {
                continue;
            }

            foreach ($adapter->listFor($user) as $document) {
                if ($status !== '' && $document->status !== $status) {
                    continue;
                }

                if (! $this->matchesSearch($document, $search)) {
                    continue;
                }

                if (! $this->withinDates($document, $from, $to)) {
                    continue;
                }

                $documents[] = $document;
            }
        }

        usort($documents, function (InvoiceDocument $a, InvoiceDocument $b): int {
            $left = $a->issuedAt ?? '';
            $right = $b->issuedAt ?? '';

            return strcmp($right, $left) ?: ($b->id <=> $a->id);
        });

        $total = count($documents);
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, max(1, (int) ($filters['page'] ?? 1)));

        $items = array_slice($documents, ($page - 1) * $perPage, $perPage);

        return [
            'data' => array_map(static fn (InvoiceDocument $document): array => $document->toArray(), $items),
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $page < $lastPage,
                'services' => $this->registry->labels(),
            ],
        ];
    }

    public function find(User $user, string $service, string $id): ?InvoiceDocument
    {
        $adapter = $this->registry->get($service);

        if ($adapter === null) {
            return null;
        }

        return $adapter->findFor($user, $id);
    }

    /**
     * Sends the receipt to the account email address and returns the recipient.
     */
    public function email(User $user, InvoiceDocument $document): string
    {
        $recipient = trim((string) $user->email);

        Mail::to($recipient)->send(new InvoiceMail($document, InvoicePdf::render($document)));

        return $recipient;
    }

    private function matchesSearch(InvoiceDocument $document, string $search): bool
    {
        if ($search === '') {
            return true;
        }

        $haystack = Str::lower(implode(' ', [
            $document->number,
            $document->title,
            $document->serviceLabel,
            (string) $document->description,
        ]));

        return str_contains($haystack, $search);
    }

    private function withinDates(InvoiceDocument $document, ?string $from, ?string $to): bool
    {
        if ($from === null && $to === null) {
            return true;
        }

        $issued = $document->issuedAt !== null ? substr($document->issuedAt, 0, 10) : null;

        if ($issued === null) {
            return false;
        }

        if ($from !== null && $issued < $from) {
            return false;
        }

        return ! ($to !== null && $issued > $to);
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
