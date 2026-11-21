<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Shared\Support\MarketContext;
use App\Modules\Users\Models\User;

class JobPostingAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'jobs';
    }

    public function label(): string
    {
        return 'Jobs';
    }

    public function listFor(User $user): array
    {
        return JobPosting::query()
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('fee_paid', '>', 0)->orWhereNotNull('payment_id'))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (JobPosting $posting) => $this->toDocument($posting, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $posting = JobPosting::query()
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $posting === null ? null : $this->toDocument($posting, $user);
    }

    private function toDocument(JobPosting $posting, User $user): InvoiceDocument
    {
        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $posting->id,
            number: 'JOB-'.str_pad((string) $posting->id, 6, '0', STR_PAD_LEFT),
            status: 'paid',
            title: 'Job posting: '.$posting->title,
            description: $posting->company,
            issuedAt: $this->iso($posting->created_at),
            paidAt: $this->iso($posting->created_at),
            subtotal: (int) $posting->fee_paid,
            discount: 0,
            fee: 0,
            total: (int) $posting->fee_paid,
            currency: app(MarketContext::class)->currencyCode,
            items: [$this->item('Job posting fee', (int) $posting->fee_paid)],
            user: $user,
            meta: [
                'job_id' => $posting->id,
                'payment_id' => $posting->payment_id,
                'expires_at' => $this->iso($posting->expires_at),
                'featured' => (bool) $posting->is_featured,
            ],
        );
    }
}
