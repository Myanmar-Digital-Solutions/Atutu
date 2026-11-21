<?php

namespace App\Modules\Settings\Support;

use Illuminate\Http\Request;

class ApiUrlResolver
{
    private const AF_INET = 2;

    /**
     * Build the API base URL clients should use. The address the admin console
     * was opened with wins; browsing over loopback falls back to the first
     * active non-loopback IPv4 so phones on the LAN can reach the API.
     */
    public function generate(?Request $request = null): string
    {
        $request ??= request();

        $scheme = $request->isSecure() ? 'https' : 'http';
        $host = $this->host($request);
        $port = $request->getPort();

        $authority = str_contains($host, ':') ? '['.trim($host, '[]').']' : $host;

        if ($port !== null && ! $this->isDefaultPort($scheme, $port)) {
            $authority .= ':'.$port;
        }

        return $scheme.'://'.$authority.'/api';
    }

    private function host(Request $request): string
    {
        $host = $request->getHost();

        if (! $this->isLoopback($host)) {
            return $host;
        }

        return $this->localAddress() ?? $host;
    }

    private function localAddress(): ?string
    {
        if (! function_exists('net_get_interfaces')) {
            return null;
        }

        $fallback = null;

        foreach (net_get_interfaces() ?: [] as $interface) {
            if (empty($interface['up'])) {
                continue;
            }

            foreach ($interface['unicast'] ?? [] as $address) {
                $ip = $address['address'] ?? '';

                if (($address['family'] ?? null) !== self::AF_INET) {
                    continue;
                }

                if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    continue;
                }

                if ($this->isLoopback($ip) || str_starts_with($ip, '169.254.')) {
                    continue;
                }

                if ($this->isPrivate($ip)) {
                    return $ip;
                }

                $fallback ??= $ip;
            }
        }

        return $fallback;
    }

    private function isLoopback(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return $host === 'localhost'
            || $host === '::1'
            || $host === '0.0.0.0'
            || str_starts_with($host, '127.');
    }

    private function isPrivate(string $ip): bool
    {
        return str_starts_with($ip, '10.')
            || str_starts_with($ip, '192.168.')
            || preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip) === 1;
    }

    private function isDefaultPort(string $scheme, int $port): bool
    {
        return ($scheme === 'https' && $port === 443)
            || ($scheme === 'http' && $port === 80);
    }
}
