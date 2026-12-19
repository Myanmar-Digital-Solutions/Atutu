<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Http\Resources;

use App\Modules\Vpn\Models\VpnServer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A server as the member's own screens see it: everything about the hop except its password.
 *
 * `masked_link` is deliberately a string that cannot be connected with. The QR card, the
 * share sheet and the "copy" button all ask for the real link through `vpn/servers/{id}/link`,
 * which exists for that one moment — so a list response, which is what a client caches and a
 * support screenshot contains, never carries the secret.
 */
class VpnServerResource extends JsonResource
{
    public function __construct(private readonly VpnServer $model)
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->model->id,
            'remark' => (string) $this->model->remark,
            'host' => (string) $this->model->host,
            'port' => (int) $this->model->port,
            'cipher' => (string) $this->model->cipher,
            'transport' => $this->model->transport,
            'ipv6' => (bool) $this->model->is_ipv6,
            'endpoint' => ($this->model->is_ipv6 ? '['.$this->model->host.']' : (string) $this->model->host)
                .':'.$this->model->port,
            'masked_link' => $this->model->maskedLink(),
            'decryptable' => $this->model->isDecryptable(),
            'tunnel' => $this->model->tunnelOptions(),
            'is_default' => (bool) $this->model->is_default,
            'sort_order' => (int) $this->model->sort_order,
            'connect_count' => (int) $this->model->connect_count,
            'last_connected_at' => $this->model->last_connected_at?->toIso8601String(),
            'diagnostics' => $this->model->diagnostics(),
            'created_at' => $this->model->created_at?->toIso8601String(),
            'updated_at' => $this->model->updated_at?->toIso8601String(),
        ];
    }
}
