<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ResellerProgram;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ResellerService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A shop's side of the reseller programme: which of its products strangers may
 * sell for it, and what those sales have cost it.
 */
class VendorResellerController extends Controller
{
    public function index(Request $request, ResellerService $resellers): JsonResponse
    {
        return response()->json([
            'data' => [
                'enabled' => $resellers->enabled(),
                'min_bps' => $resellers->minBps(),
                'max_bps' => $resellers->maxBps(),
                'default_bps' => $resellers->defaultBps(),
                'require_approval' => $resellers->requiresApproval(),
                'programs' => $resellers->forVendor($this->vendor($request)),
            ],
        ]);
    }

    public function store(Request $request, ResellerService $resellers): JsonResponse
    {
        $validated = $this->validateProgram($request);
        $vendor = $this->vendor($request);
        $product = Product::query()->findOrFail((int) $validated['product_id']);

        $program = $resellers->open(
            $vendor,
            $product,
            $request->user(),
            (int) ($validated['commission_bps'] ?? $resellers->defaultBps()),
            $validated['pitch'] ?? null,
        );

        $program->load(['product', 'vendor']);

        return response()->json(['data' => $program], 201);
    }

    public function update(
        Request $request,
        ResellerProgram $program,
        ResellerService $resellers,
    ): JsonResponse {
        $this->assertMine($request, $program);

        $validated = $request->validate([
            'commission_bps' => ['required', 'integer', 'min:1', 'max:9999'],
            'pitch' => ['nullable', 'string', 'max:280'],
        ]);

        $program = $resellers->update(
            $program,
            (int) $validated['commission_bps'],
            $validated['pitch'] ?? null,
        );

        return response()->json(['data' => $program]);
    }

    public function close(Request $request, ResellerProgram $program, ResellerService $resellers): JsonResponse
    {
        $this->assertMine($request, $program);

        return response()->json(['data' => $resellers->close($program)]);
    }

    public function reopen(Request $request, ResellerProgram $program, ResellerService $resellers): JsonResponse
    {
        $this->assertMine($request, $program);

        return response()->json(['data' => $resellers->reopen($program)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProgram(Request $request): array
    {
        $vendor = $this->vendor($request);

        return $request->validate([
            'product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where(fn ($query) => $query->where('vendor_id', $vendor->id)),
            ],
            'commission_bps' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'pitch' => ['nullable', 'string', 'max:280'],
        ]);
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        return $vendor;
    }

    private function assertMine(Request $request, ResellerProgram $program): void
    {
        if ((int) $program->vendor_id !== (int) $this->vendor($request)->id) {
            abort(403);
        }
    }
}
