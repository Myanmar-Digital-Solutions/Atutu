<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shop\Models\ResellerLink;
use App\Modules\Shop\Models\ResellerProgram;
use App\Modules\Shop\Services\ResellerService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The reseller shelf: what a member may sell for other shops, the link they
 * share, and what those links have paid.
 */
class ResellerController extends Controller
{
    public function overview(Request $request, ResellerService $resellers): JsonResponse
    {
        return response()->json(['data' => $resellers->overview($request->user())]);
    }

    public function catalogue(Request $request, ResellerService $resellers): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json([
            'data' => $resellers->catalogue(
                $request->user(),
                $validated['q'] ?? null,
                (int) ($validated['limit'] ?? 20),
            ),
        ]);
    }

    public function join(
        Request $request,
        ResellerProgram $program,
        ResellerService $resellers,
    ): JsonResponse {
        $validated = $request->validate([
            'channel' => ['nullable', Rule::in(ResellerLink::CHANNELS)],
        ]);

        $link = $resellers->join(
            $program,
            $request->user(),
            (string) ($validated['channel'] ?? ResellerLink::CHANNEL_LINK),
        );

        $link->load('program.product');

        return response()->json(['data' => $link], 201);
    }

    public function stop(Request $request, ResellerLink $link, ResellerService $resellers): JsonResponse
    {
        $this->assertMine($request, $link);

        $link = $request->boolean('resume')
            ? $resellers->resume($link)
            : $resellers->pause($link);

        return response()->json(['data' => $link]);
    }

    public function track(string $link, ResellerService $resellers): JsonResponse
    {
        $share = $resellers->findByToken($link);

        if ($share === null || $share->program === null || ! $share->isOpen()) {
            abort(404);
        }

        $resellers->recordClick($share);

        $program = $share->program;
        $product = $program->product;

        return response()->json([
            'data' => [
                'token' => (string) $share->uuid,
                'commission_label' => ResellerService::percent((int) $program->commission_bps),
                'pitch' => $program->pitch,
                'product' => $product === null ? null : [
                    'id' => $product->id,
                    'name' => (string) $product->name,
                    'price' => (int) $product->effectivePrice(),
                    'currency' => (string) $product->currency,
                    'image' => $product->image_url,
                    'orderable' => $product->isOrderable(),
                ],
                'shop' => $program->vendor === null ? null : [
                    'id' => $program->vendor->id,
                    'name' => (string) $program->vendor->name,
                ],
            ],
        ]);
    }

    private function assertMine(Request $request, ResellerLink $link): void
    {
        if ((int) $link->user_id !== (int) $request->user()->id) {
            abort(403);
        }
    }
}
