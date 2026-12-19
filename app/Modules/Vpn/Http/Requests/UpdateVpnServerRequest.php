<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Http\Requests;

use App\Modules\Vpn\Models\VpnServer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Retuning a server that already exists: a new name, a different tunnel shape, or — when the
 * operator rotated the password — a replacement link under the same label.
 */
class UpdateVpnServerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'link' => ['sometimes', 'string', 'max:2000'],
            'remark' => ['sometimes', 'string', 'max:180'],
            'mode' => ['sometimes', 'in:'.implode(',', VpnServer::MODES)],
            'bypass_local_networks' => ['sometimes', 'boolean'],
            'dns_through_tunnel' => ['sometimes', 'boolean'],
            'blocked_apps' => ['sometimes', 'array'],
            'blocked_apps.*' => ['string', 'max:200'],
            'bypass_subnets' => ['sometimes', 'array'],
            'bypass_subnets.*' => ['string', 'max:64'],
        ];
    }
}
