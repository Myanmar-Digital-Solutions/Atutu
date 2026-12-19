<?php

namespace App\Modules\EBooks\Http\Controllers;

use App\Modules\EBooks\Models\EBookPrintEdition;
use App\Modules\EBooks\Services\EBookPrintService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Wun Zinn to Home": the paper copy of the book a member is reading on screen.
 *
 * Ordering one adds the linked physical product to the ordinary Shop cart instead of opening a
 * second checkout, so stock, addresses, the courier board and refunds keep working the way they
 * do for every other object sold here. The delivery-fee promise belongs to the print edition,
 * which is why it is echoed back with the cart summary rather than recomputed by the client.
 */
class EBookPrintController extends Controller
{
    public function __construct(
        private readonly EBookPrintService $print,
        private readonly CartService $cart,
    ) {}

    public function show(Request $request, Product $product): JsonResponse
    {
        $edition = $this->print->edition($product);

        if ($edition === null) {
            return response()->json([
                'edition' => null,
                'enabled' => (bool) config('atutu.ebooks.print.enabled', true),
            ]);
        }

        return response()->json([
            'edition' => $edition,
            'enabled' => (bool) config('atutu.ebooks.print.enabled', true),
            'free_delivery' => (bool) config('atutu.ebooks.print.free_delivery', true),
        ]);
    }

    /**
     * Every title on a page that has a paper version, so a reader sees "also in print" on the
     * shelf rather than only after opening one book.
     */
    public function rail(Request $request): JsonResponse
    {
        $rows = EBookPrintEdition::query()
            ->orderable()
            ->with(['physical:id,name,price,sale_price,currency,image_url,stock_quantity,track_stock,is_active,product_type,submission_status', 'product:id,name,author_name,image_url,submission_status'])
            ->latest('id')
            ->limit(40)
            ->get();

        return response()->json([
            'enabled' => (bool) config('atutu.ebooks.print.enabled', true),
            'data' => $rows
                ->filter(fn (EBookPrintEdition $edition): bool => $edition->product instanceof Product)
                ->map(fn (EBookPrintEdition $edition): array => $edition->payload() + [
                    'digital_id' => (int) $edition->product_id,
                    'name' => $edition->physical?->name ?: $edition->product?->name,
                    'digital_name' => $edition->product?->name,
                    'author' => $edition->product?->authorLine(),
                    'cover_url' => $edition->physical?->image_url ?: $edition->product?->image_url,
                    'price' => $edition->physical === null ? null : (int) $edition->physical->effectivePrice(),
                    'currency' => $edition->physical?->currency ?: config('atutu.ebooks.currency', 'MMK'),
                    'in_stock' => $edition->physical instanceof Product && $edition->physical->inStock(),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function order(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $user = $request->user();

        abort_if($user === null, 401);

        return response()->json(
            $this->print->order($user, $product, (int) ($validated['quantity'] ?? 1)),
            201,
        );
    }

    /**
     * The cart as it stands, so the print sheet can show what the member now owes without
     * making them walk to the shop to find out.
     */
    public function cart(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_if($user === null, 401);

        return response()->json($this->cart->summary($user));
    }
}
