<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminContributorBookController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'pending');

        if (! in_array($status, ['all', 'draft', 'pending', 'approved', 'rejected'], true)) {
            $status = 'pending';
        }

        $base = Product::query()
            ->whereNotNull('contributor_id')
            ->whereNull('vendor_id')
            ->where('product_type', Product::TYPE_EBOOK);

        $books = (clone $base)
            ->with([
                'contributor:id,name,phone',
                'publisher:id,name',
                'category:id,name',
                'royaltySplits.user:id,name',
                'royaltySplits.publisher:id,name',
            ])
            ->when($search !== '', fn ($query) => $query->where(
                fn ($query) => $query
                    ->where('name', 'like', '%'.$search.'%')
                    ->orWhere('slug', 'like', '%'.$search.'%')
                    ->orWhereHas('contributor', fn ($query) => $query->where('name', 'like', '%'.$search.'%')),
            ))
            ->when($status === 'draft', fn ($query) => $query
                ->where('submission_status', Product::SUBMISSION_PENDING)
                ->whereNull('submitted_at'))
            ->when($status === 'pending', fn ($query) => $query
                ->where('submission_status', Product::SUBMISSION_PENDING)
                ->whereNotNull('submitted_at'))
            ->when($status === 'approved', fn ($query) => $query
                ->where('submission_status', Product::SUBMISSION_APPROVED))
            ->when($status === 'rejected', fn ($query) => $query
                ->where('submission_status', Product::SUBMISSION_REJECTED))
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.shop.contributors.index', [
            'books' => $books,
            'search' => $search,
            'status' => $status,
            'totals' => [
                'draft' => (clone $base)->where('submission_status', Product::SUBMISSION_PENDING)->whereNull('submitted_at')->count(),
                'pending' => (clone $base)->where('submission_status', Product::SUBMISSION_PENDING)->whereNotNull('submitted_at')->count(),
                'approved' => (clone $base)->where('submission_status', Product::SUBMISSION_APPROVED)->count(),
                'rejected' => (clone $base)->where('submission_status', Product::SUBMISSION_REJECTED)->count(),
            ],
        ]);
    }

    public function approve(Product $product, AuditLogger $audit): RedirectResponse
    {
        $this->assertContributorBook($product);

        if (! $product->hasDigitalFile()) {
            throw ValidationException::withMessages([
                'book' => ['This submission has no book file yet, so it cannot be published.'],
            ]);
        }

        $product->forceFill([
            'submission_status' => Product::SUBMISSION_APPROVED,
            'submitted_at' => $product->submitted_at ?? now(),
            'reviewed_at' => now(),
            'reviewed_by' => request()->user()->id,
            'review_note' => null,
            'is_active' => true,
        ])->save();

        $audit->log('admin.contributor_book_approved', request()->user(), $product, [
            'name' => $product->name,
            'contributor_id' => $product->contributor_id,
        ]);

        return back()->with('status', '"'.$product->name.'" is approved and live.');
    }

    public function reject(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $this->assertContributorBook($product);

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:500'],
        ]);

        $product->forceFill([
            'submission_status' => Product::SUBMISSION_REJECTED,
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
            'review_note' => $validated['note'],
            'is_active' => false,
        ])->save();

        $audit->log('admin.contributor_book_rejected', $request->user(), $product, [
            'name' => $product->name,
            'note' => $validated['note'],
        ]);

        return back()->with('status', '"'.$product->name.'" was sent back to the contributor.');
    }

    private function assertContributorBook(Product $product): void
    {
        if ($product->contributor_id === null || $product->vendor_id !== null || ! $product->isEbook()) {
            abort(404);
        }
    }
}
