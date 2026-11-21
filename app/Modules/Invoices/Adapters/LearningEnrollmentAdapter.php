<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Users\Models\User;

class LearningEnrollmentAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'learning';
    }

    public function label(): string
    {
        return 'Learning';
    }

    public function listFor(User $user): array
    {
        return CourseEnrollment::query()
            ->with('course')
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('price_paid', '>', 0)->orWhereNotNull('payment_id'))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (CourseEnrollment $enrollment) => $this->toDocument($enrollment, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $enrollment = CourseEnrollment::query()
            ->with('course')
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $enrollment === null ? null : $this->toDocument($enrollment, $user);
    }

    private function toDocument(CourseEnrollment $enrollment, User $user): InvoiceDocument
    {
        $course = $enrollment->course?->title ?? 'Course enrollment';

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $enrollment->id,
            number: 'LRN-'.str_pad((string) $enrollment->id, 6, '0', STR_PAD_LEFT),
            status: 'paid',
            title: $course,
            description: 'Course enrollment',
            issuedAt: $this->iso($enrollment->enrolled_at ?? $enrollment->created_at),
            paidAt: $this->iso($enrollment->enrolled_at),
            subtotal: (int) $enrollment->price_paid,
            discount: 0,
            fee: 0,
            total: (int) $enrollment->price_paid,
            currency: (string) $enrollment->currency,
            items: [$this->item($course, (int) $enrollment->price_paid)],
            user: $user,
            meta: [
                'course_id' => $enrollment->course_id,
                'payment_id' => $enrollment->payment_id,
                'completed_at' => $this->iso($enrollment->completed_at),
            ],
        );
    }
}
