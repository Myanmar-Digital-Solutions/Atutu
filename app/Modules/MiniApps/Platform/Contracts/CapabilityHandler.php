<?php

namespace App\Modules\MiniApps\Platform\Contracts;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;

/**
 * The provider side of a mini app to mini app call.
 *
 * A handler belongs to the module that owns the capability, reads the payload
 * through the request's typed accessors and returns a result. It is never called
 * directly by another module — the broker resolves, authorises and records it.
 */
interface CapabilityHandler
{
    /**
     * The namespaced capability this handler answers, e.g. `wallet.charge`.
     */
    public function capability(): string;

    public function handle(CapabilityRequest $request): CapabilityResult;

    /**
     * Validation rules the broker applies before the handler runs.
     *
     * @return array<string, mixed>
     */
    public function rules(): array;
}
