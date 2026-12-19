<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Support\MateAvatar;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The avatar wardrobe: browse a layer, buy a piece, wear it.
 *
 * Buying and wearing are separate calls because they are separate intentions. A member tries a hat
 * on before they pay for it on every other social app, and here the try-on is free only after
 * purchase — so `equip` refuses an unowned piece instead of quietly renting it, which is the one
 * rule that keeps a paid cosmetic worth anything.
 */
class MateAvatarController extends Controller
{
    public function __construct(private readonly MateAvatar $avatar) {}

    /**
     * GET /api/v1/mate/avatar
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->avatar->wardrobe($request->user())]);
    }

    /**
     * POST /api/v1/mate/avatar/{item}
     */
    public function buy(Request $request, int $item): JsonResponse
    {
        return response()->json(['data' => $this->avatar->buy($request->user(), $item)], 201);
    }

    /**
     * PATCH /api/v1/mate/avatar
     *
     * A map of layer => code; an empty string clears that layer. Anything the member has not
     * unlocked answers as a validation error naming the piece.
     */
    public function equip(Request $request): JsonResponse
    {
        $data = $request->validate([
            'equipped' => ['required', 'array', 'max:7'],
        ]);

        return response()->json([
            'data' => ['equipped' => $this->avatar->equip($request->user(), (array) $data['equipped'])],
        ]);
    }

    /**
     * POST /api/v1/mate/avatar/restyle
     *
     * The free half of identity: a new generated face from the same seed space, no diamonds.
     */
    public function restyle(Request $request): JsonResponse
    {
        $data = $request->validate([
            'seed' => ['sometimes', 'integer', 'min:1', 'max:4294967295'],
        ]);

        return response()->json([
            'data' => ['avatar_seed' => $this->avatar->restyle($request->user(), isset($data['seed']) ? (int) $data['seed'] : null)],
        ]);
    }
}
