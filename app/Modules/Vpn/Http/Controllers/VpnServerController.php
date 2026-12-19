<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Vpn\Http\Requests\StoreVpnServerRequest;
use App\Modules\Vpn\Http\Requests\UpdateVpnServerRequest;
use App\Modules\Vpn\Http\Resources\VpnServerResource;
use App\Modules\Vpn\Models\VpnServer;
use App\Modules\Vpn\Services\VpnProfileVault;
use App\Modules\Vpn\Support\ShadowsocksLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * A member's own servers, and nothing anyone else's.
 *
 * Every query starts from the authenticated user, so a profile that is not theirs answers 404
 * rather than 403: an id in a URL should not confirm that someone else has a server with that
 * number. The list never carries a password — `masked_link` is a display string and the real
 * one is reachable only through `link()`, the endpoint a tunnel calls when it is about to
 * start.
 *
 * The platform does not connect to anything on a member's behalf. There is deliberately no
 * reachability or latency route here: an endpoint that opens a socket to an address the caller
 * chose is an SSRF against whoever runs this server, and the delay test that members actually
 * want happens inside the tunnel, on the device.
 */
class VpnServerController extends Controller
{
    /**
     * Ranges a tunnel should never carry, because they are the member's own network: the
     * printer, the LAN share, the router, and the metadata address a cloud instance answers on.
     *
     * @var list<string>
     */
    public const LOCAL_CIDRS = [
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
    ];

    public function __construct(private readonly VpnProfileVault $vault) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->user($request);

        return VpnServerResource::collection(
            VpnServer::query()->for($user)->ordered()->get(),
        )->additional([
            'meta' => [
                'limits' => [
                    'servers' => max(1, (int) config('atutu.vpn.max_servers', 24)),
                    'bypass_apps' => max(1, (int) config('atutu.vpn.max_bypass_apps', 128)),
                    'bypass_subnets' => max(1, (int) config('atutu.vpn.max_bypass_subnets', 64)),
                ],
                'modes' => [
                    ['key' => VpnServer::MODE_VPN, 'label' => 'VPN mode', 'hint' => 'Routes the whole device through this server.'],
                    ['key' => VpnServer::MODE_PROXY, 'label' => 'Proxy only', 'hint' => 'Starts a local SOCKS5 port; an app is pointed at it.'],
                ],
                'ciphers' => ShadowsocksLink::AEAD,
                'local_cidrs' => self::LOCAL_CIDRS,
            ],
        ]);
    }

    /**
     * Parse-and-assess without saving, which is what the paste box does before it commits a
     * password to a library. Nothing is written and no socket is opened.
     */
    public function preview(Request $request): JsonResponse
    {
        $link = trim((string) $request->input('link', ''));

        if ($link === '' || strlen($link) > 2000) {
            throw ValidationException::withMessages(['link' => 'Paste a ss:// link to check it.']);
        }

        try {
            $parsed = ShadowsocksLink::parse($link);
        } catch (\InvalidArgumentException $error) {
            throw ValidationException::withMessages(['link' => $error->getMessage()]);
        }

        return response()->json([
            'data' => [
                'remark' => $parsed->remark,
                'host' => $parsed->host,
                'port' => $parsed->port,
                'cipher' => $parsed->cipher,
                'transport' => $parsed->transport,
                'ipv6' => $parsed->isIpv6,
                'masked_link' => $parsed->masked(),
                'diagnostics' => $parsed->diagnostics(),
            ],
        ]);
    }

    public function store(StoreVpnServerRequest $request): JsonResponse
    {
        $server = $this->vault->create($this->user($request), $request->validated());

        return (new VpnServerResource($server))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $server): VpnServerResource
    {
        return new VpnServerResource($this->owned($request, $server));
    }

    public function update(UpdateVpnServerRequest $request, int $server): VpnServerResource
    {
        return new VpnServerResource($this->vault->update($this->owned($request, $server), $request->validated()));
    }

    public function destroy(Request $request, int $server): JsonResponse
    {
        $model = $this->owned($request, $server);
        $user = $this->user($request);
        $wasDefault = (bool) $model->is_default;
        $model->delete();

        // A library that loses its default would otherwise leave the next tunnel to whatever
        // order the remaining rows come back in.
        if ($wasDefault) {
            VpnServer::query()->for($user)->ordered()->first()?->forceFill(['is_default' => true])->save();
        }

        return response()->json(['ok' => true]);
    }

    /**
     * The one response that carries a password, for a client that is about to tunnel.
     *
     * Throttled harder than the rest because it is the only endpoint whose answer is worth
     * stealing: a leaked bearer token plus this route is every server the member owns.
     */
    public function link(Request $request, int $server): JsonResponse
    {
        $model = $this->owned($request, $server);

        return response()->json([
            'data' => [
                'link' => $this->vault->reveal($model),
                'tunnel' => $model->tunnelOptions(),
            ],
        ]);
    }

    public function setDefault(Request $request, int $server): VpnServerResource
    {
        return new VpnServerResource($this->vault->makeDefault($this->user($request), $server));
    }

    public function reorder(Request $request): JsonResponse
    {
        $order = $request->input('order', []);

        if (! is_array($order)) {
            throw ValidationException::withMessages(['order' => 'Send the server ids as a list.']);
        }

        $this->vault->reorder($this->user($request), array_values(array_map('intval', $order)));

        return response()->json(['ok' => true]);
    }

    /**
     * A tunnel that reached CONNECTED counts itself here, so the profile list can show which
     * server a member actually uses and when. The device reports the traffic; nothing here
     * watches it.
     */
    public function connected(Request $request, int $server): VpnServerResource
    {
        $model = $this->owned($request, $server);
        $this->vault->recordConnect($model);

        return new VpnServerResource($model);
    }

    private function owned(Request $request, int $server): VpnServer
    {
        return VpnServer::query()->for($this->user($request))->findOrFail($server);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
