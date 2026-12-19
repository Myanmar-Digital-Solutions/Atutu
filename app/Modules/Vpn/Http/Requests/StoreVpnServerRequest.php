<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Http\Requests;

use App\Modules\Vpn\Models\VpnServer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Adding a server the member exported from their own Shadowsocks installation.
 *
 * The request only checks shape. What a link actually *means* — whether it decodes, whether
 * it names a cipher, whether it smuggles a plugin this build cannot run — is the vault's
 * answer, because the same rules have to hold when a link is edited, previewed or imported on
 * a phone with no request object in sight.
 */
class StoreVpnServerRequest extends FormRequest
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
            'link' => ['required', 'string', 'max:2000'],
            'remark' => ['sometimes', 'string', 'max:180'],
            'mode' => ['sometimes', 'in:'.implode(',', VpnServer::MODES)],
            'bypass_local_networks' => ['sometimes', 'boolean'],
            'dns_through_tunnel' => ['sometimes', 'boolean'],
            'blocked_apps' => ['sometimes', 'array'],
            'bypass_subnets' => ['sometimes', 'array'],
        ];
    }
}
