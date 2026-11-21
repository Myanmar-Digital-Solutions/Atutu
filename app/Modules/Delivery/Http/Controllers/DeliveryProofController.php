<?php

namespace App\Modules\Delivery\Http\Controllers;

use App\Modules\Delivery\Models\DeliveryProof;
use App\Modules\Delivery\Support\DeliveryProofStorage;
use App\Modules\Shared\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeliveryProofController extends Controller
{
    public function show(DeliveryProof $proof, DeliveryProofStorage $storage): StreamedResponse
    {
        return $storage->response($proof);
    }
}
