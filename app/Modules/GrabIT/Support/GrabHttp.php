<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Support;

use App\Modules\GrabIT\Exceptions\GrabFailed;

/*
 * The only socket this module opens.
 *
 * Three jobs, deliberately different: read a page, ask a file what it weighs,
 * and move bytes. A page may be gzipped and is refused after a few megabytes; a
 * byte stream may never be compressed, because a resume offset is a position in
 * the raw file and a gzipped body has no such thing. That difference is why this
 * class exists instead of one `Http::get()` borrowed from the rest of the app.
 *
 * Every entry point re-validates its own address, follows redirects by hand so
 * each hop is checked and pinned too, and turns transport noise into a
 * GrabFailed the queue can show a member instead of a stack trace.
 */
final class GrabHttp
{
    /**
     * Read a page — HTML or JSON — and stop when it stops being a page.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, type: string, charset: string, length: int, final: string}
     */
    public function page(string $url, array $headers = []): array
    {
        return $this->document(Uris::normalize($url), $headers, []);
    }

    /**
     * Ask an API endpoint a question and read the JSON it answers with.
     *
     * The endpoints YouTube's own apps talk to take a POST with a JSON body and
     * nothing else that differs from a page fetch, so the same caps, hop checks
     * and size limit apply to the answer.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    public function post(string $url, array $body, array $headers = []): array
    {
        $answer = $this->document(Uris::normalize($url), $headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode(
                $body,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ),
        ]);

        return $this->decode($answer);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<int, mixed>  $extra
     * @return array{status: int, body: string, type: string, charset: string, length: int, final: string}
     */
    private function document(string $attempt, array $headers, array $extra): array
    {
        $max = max(65536, (int) config('grabit.limits.page_max_bytes', 4194304));
        $hops = 0;

        while (true) {
            $body = '';
            $flags = ['status' => 0, 'headers' => [], 'head' => false];

            $result = $this->perform($attempt, $flags, array_merge([
                'Accept' => 'text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8',
                'Accept-Language' => (string) config('grabit.accept_language', 'en-US,en;q=0.9,my;q=0.8'),
            ], $headers), function (string $chunk) use (&$body, $max): int {
                if (strlen($body) + strlen($chunk) > $max) {
                    return 0;
                }

                $body .= $chunk;

                return strlen($chunk);
            }, $extra + [
                CURLOPT_ENCODING => '',
            ]);

            if ($result['write_aborted']) {
                throw GrabFailed::siteChanged('That page is larger than a page should be.', 'It may be a stream, not a post.');
            }

            $this->failOnTransport($result, $attempt);

            if ($this->isRedirect($flags['status'])) {
                $attempt = $this->next($flags['headers'], $attempt, $hops);

                continue;
            }

            if ($flags['status'] >= 400) {
                throw GrabFailed::http($flags['status'], Uris::hostOf($attempt));
            }

            if ($flags['status'] < 200) {
                throw GrabFailed::network('That host opened a connection but sent no answer.');
            }

            return [
                'status' => $flags['status'],
                'body' => $body,
                'type' => $this->header($flags, 'content-type'),
                'charset' => $this->charsetOf($this->header($flags, 'content-type')),
                'length' => strlen($body),
                'final' => $attempt,
            ];
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    public function json(string $url, array $headers = []): array
    {
        return $this->decode($this->page($url, $headers + [
            'Accept' => 'application/json, text/javascript;q=0.9, */*;q=0.5',
        ]));
    }

    /**
     * A body that says it is JSON, in the charset it was sent in.
     *
     * @param  array{body: string, charset: string}  $answer
     * @return array<string, mixed>
     */
    private function decode(array $answer): array
    {
        $body = $answer['body'];

        if ($answer['charset'] !== '' && ! in_array($answer['charset'], ['utf-8', 'utf8'], true)) {
            $body = (string) @iconv($answer['charset'], 'UTF-8//IGNORE', $body);
        }

        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            throw GrabFailed::siteChanged('That site answered, but not with what this grab needed.', 'It may have changed its page.');
        }

        return $decoded;
    }

    /**
     * Ask a file what it is before committing to it.
     *
     * A HEAD is tried first because it costs nothing; a host that refuses HEAD —
     * and several CDNs do — gets a one-byte ranged GET, which is also the only
     * honest way to learn whether ranges are honoured at all.
     *
     * The headers travel with both attempts, because a social CDN that wants a
     * referer from its own site wants it on the question as much as on the
     * download, and a probe that is refused tells the caller nothing.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, bytes: int, type: string, name: string, ranges: bool, final: string}
     */
    public function probe(string $url, array $headers = []): array
    {
        $attempt = Uris::normalize($url);
        $way = 'HEAD';
        $hops = 0;

        while (true) {
            $flags = ['status' => 0, 'headers' => [], 'head' => false];

            $result = $this->perform($attempt, $flags, $headers, null, [
                CURLOPT_NOBODY => $way === 'HEAD',
                CURLOPT_CUSTOMREQUEST => $way,
                CURLOPT_ENCODING => 'identity',
                CURLOPT_TIMEOUT => 20,
                CURLOPT_RANGE => $way === 'GET' ? '0-0' : null,
            ]);

            $this->failOnTransport($result, $attempt);

            if ($way === 'HEAD' && in_array($flags['status'], [400, 403, 405, 501], true)) {
                $way = 'GET';

                continue;
            }

            if ($flags['status'] >= 400) {
                throw GrabFailed::http($flags['status'], Uris::hostOf($attempt));
            }

            if ($this->isRedirect($flags['status'])) {
                $attempt = $this->next($flags['headers'], $attempt, $hops);
                $way = 'HEAD';

                continue;
            }

            if ($flags['status'] < 200) {
                throw GrabFailed::network('That host would not describe the file.');
            }

            return [
                'status' => $flags['status'],
                'bytes' => $this->sizeOf($flags),
                'type' => $this->header($flags, 'content-type'),
                'name' => $this->dispositionName($this->header($flags, 'content-disposition')),
                'ranges' => $flags['status'] === 206
                    || strtolower($this->header($flags, 'accept-ranges')) === 'bytes',
                'final' => $attempt,
            ];
        }
    }

    /**
     * Move bytes into a callback, with the caps that keep a box safe.
     *
     * `$onHead` runs once the response headers are complete and before a single
     * body byte is handed over, which is the only moment a caller can still
     * cheaply say "this is not the range I asked for" or "that is over my cap".
     * `$onBody` answers `false` when it has had enough — past its slice, past
     * the cap, cancelled by the member — and the transfer stops without another
     * request. Nothing here knows about files or rows; that is the engine.
     *
     * @param  array<string, string>  $headers
     * @param  callable(int, array<string, list<string>>, string): void  $onHead
     * @param  callable(string): bool  $onBody
     * @return array{status: int, bytes: int, final: string, headers: array<string, list<string>>, aborted: bool}
     */
    public function stream(
        string $url,
        array $headers,
        callable $onHead,
        callable $onBody,
        int $timeoutSeconds = 0,
    ): array {
        $attempt = Uris::normalize($url);
        $hops = 0;
        $written = 0;
        $timeout = max(5, $timeoutSeconds > 0 ? $timeoutSeconds : (int) config('grabit.limits.pump_seconds', 8));

        while (true) {
            $flags = ['status' => 0, 'headers' => [], 'head' => false];
            $stop = false;

            $result = $this->perform($attempt, $flags, $headers, function (string $chunk) use ($onBody, &$written, &$stop): int {
                $stop = ! $onBody($chunk);
                $written += strlen($chunk);

                return $stop ? 0 : strlen($chunk);
            }, [
                // Never compressed: a Range offset is a position in the raw file.
                CURLOPT_ENCODING => 'identity',
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_LOW_SPEED_LIMIT => 1024,
                CURLOPT_LOW_SPEED_TIME => max(5, (int) config('grabit.limits.read_stall_seconds', 45)),
            ], function (int $status, array $headers) use ($onHead, &$flags, $attempt): void {
                $onHead($status, $headers, $attempt);
            });

            if ($this->isRedirect($flags['status'])) {
                if ($written > 0) {
                    throw GrabFailed::siteChanged('That file link moved after the transfer started.', 'Atutu will re-resolve it on the next attempt.');
                }

                $attempt = $this->next($flags['headers'], $attempt, $hops);

                continue;
            }

            if ($flags['status'] >= 400) {
                throw GrabFailed::http($flags['status'], Uris::hostOf($attempt));
            }

            $this->failOnTransport($result, $attempt);

            return [
                'status' => $flags['status'],
                'bytes' => $written,
                'final' => $attempt,
                'headers' => $flags['headers'],
                'aborted' => $stop,
            ];
        }
    }

    /**
     * One request: checked, pinned, and never followed automatically.
     *
     * @param  array{status: int, headers: array<string, list<string>>, head: bool}  $flags
     * @param  array<string, string>  $headers
     * @param  (callable(string): int)|null  $onBody
     * @param  array<int, mixed>  $extra
     * @param  (callable(int, array<string, list<string>>): void)|null  $onHead
     * @return array{errno: int, error: string, write_aborted: bool}
     */
    private function perform(
        string $url,
        array &$flags,
        array $headers,
        ?callable $onBody,
        array $extra,
        ?callable $onHead = null,
    ): array {
        $handle = curl_init();

        if ($handle === false) {
            throw GrabFailed::network('Atutu could not open a connection.');
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $this->headerLines($headers),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => max(2, (int) config('grabit.limits.connect_timeout_seconds', 12)),
            CURLOPT_TIMEOUT => max(5, (int) config('grabit.limits.page_timeout_seconds', 25)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FAILONERROR => false,
            CURLOPT_NOSIGNAL => 1,
            // Without a writer of its own the body must not reach the output;
            // a queue worker that prints a video is a broken queue worker.
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$flags, $onHead): int {
                $this->collect($line, $flags);

                // The blank line closes the header block, and that is the first
                // moment every response header really is there.
                if ($onHead !== null && ! $flags['head'] && $flags['status'] !== 0
                    && ($line === "\r\n" || $line === "\n")) {
                    $flags['head'] = true;
                    $onHead($flags['status'], $flags['headers']);
                }

                return strlen($line);
            },
        ];

        if ($onBody !== null) {
            $options[CURLOPT_RETURNTRANSFER] = false;
            $options[CURLOPT_WRITEFUNCTION] = $onBody;
        }

        foreach ($extra as $constant => $value) {
            if ($value !== null) {
                $options[$constant] = $value;
            }
        }

        $pins = Uris::guard($url);

        if ($pins !== []) {
            $options[CURLOPT_RESOLVE] = $pins;
        }

        $proxy = trim((string) config('grabit.proxy', ''));

        if ($proxy !== '') {
            $options[CURLOPT_PROXY] = $proxy;
            $options[CURLOPT_PROXYTYPE] = $this->proxyType($proxy);
        }

        $agent = $this->userAgent($headers) ?: trim((string) config('grabit.user_agent'));

        if ($agent !== '') {
            // Set as an option, not a header line: a request that carries both
            // sends two User-Agent lines and some hosts read the first one.
            $options[CURLOPT_USERAGENT] = $agent;
        }

        curl_setopt_array($handle, $options);
        curl_exec($handle);

        $errno = (int) curl_errno($handle);
        $error = (string) curl_error($handle);

        curl_close($handle);

        return [
            'errno' => $errno,
            'error' => $error,
            'write_aborted' => $errno === CURLE_WRITE_ERROR && $onBody !== null,
        ];
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function next(array $headers, string $from, int &$hops): string
    {
        $location = trim((string) ($headers['location'][0] ?? ''));

        if ($location === '') {
            throw GrabFailed::unavailable('That link pointed nowhere.');
        }

        if (++$hops > max(1, (int) config('grabit.limits.max_redirects', 6))) {
            throw GrabFailed::siteChanged('That link bounced too many times before answering.');
        }

        $target = Uris::follow($location, $from);

        if (str_starts_with(strtolower($from), 'https://') && ! str_starts_with(strtolower($target), 'https://')) {
            throw GrabFailed::downgrade();
        }

        return $target;
    }

    /**
     * @param  array<string, string>  $headers
     * @return list<string>
     */
    private function headerLines(array $headers): array
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            // These three are curl's business: a second User-Agent or
            // Accept-Encoding line on the same request is a request a host may
            // answer differently than the one we asked for.
            if (in_array(strtolower((string) $name), ['user-agent', 'accept-encoding'], true)) {
                continue;
            }

            if (is_string($name) && $value !== '' && preg_match('/^[A-Za-z0-9-]+$/', $name) === 1) {
                $lines[] = $name.': '.str_replace(["\r", "\n", "\0"], '', $value);
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function userAgent(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (is_string($name) && strtolower($name) === 'user-agent') {
                return trim(str_replace(["\r", "\n", "\0"], '', (string) $value));
            }
        }

        return '';
    }

    /**
     * @param  array{status: int, headers: array<string, list<string>>}  $flags
     */
    private function header(array $flags, string $key): string
    {
        return (string) ($flags['headers'][$key][0] ?? '');
    }

    /**
     * One status line or one header line at a time, into the caller's flags.
     *
     * The `Connection established` line is skipped on purpose: with an HTTP
     * proxy in front of an https host, curl reports the tunnel before the real
     * response, and a transfer that believed that 200 never sees the file.
     *
     * @param  array{status: int, headers: array<string, list<string>>, head?: bool}  $flags
     */
    private function collect(string $line, array &$flags): void
    {
        if (preg_match('#^HTTP/[\d.]+[ ]+(\d{3})[ ]*([^\r\n]*)#', $line, $match) === 1) {
            if (str_starts_with(trim($match[2]), 'Connection')) {
                return;
            }

            $flags['status'] = (int) $match[1];
            $flags['headers'] = [];
            $flags['head'] = false;

            return;
        }

        if (! str_contains($line, ':')) {
            return;
        }

        [$name, $value] = explode(':', $line, 2);
        $key = strtolower(trim($name));
        $value = trim(str_replace(["\r", "\n", "\0"], '', $value));

        if ($key === '') {
            return;
        }

        $flags['headers'][$key] = $flags['headers'][$key] ?? [];

        if ($key !== 'set-cookie' || $flags['headers'][$key] === []) {
            $flags['headers'][$key][] = $value;
        }
    }

    private function isRedirect(int $status): bool
    {
        return in_array($status, [301, 302, 303, 307, 308], true);
    }

    /**
     * @param  array{status: int, headers: array<string, list<string>>}  $flags
     */
    private function sizeOf(array $flags): int
    {
        if ($flags['status'] === 206 && preg_match('#/(\d+)$#', $this->header($flags, 'content-range'), $match) === 1) {
            return (int) $match[1];
        }

        return max(0, (int) $this->header($flags, 'content-length'));
    }

    private function dispositionName(string $disposition): string
    {
        if ($disposition === '' || ! str_contains(strtolower($disposition), 'filename')) {
            return '';
        }

        if (preg_match("/filename\*=UTF-8''([^;]+)/i", $disposition, $match) === 1) {
            return rawurldecode(trim($match[1], '"'));
        }

        return preg_match('/filename="?([^";]+)"?/i', $disposition, $match) === 1
            ? trim($match[1])
            : '';
    }

    private function charsetOf(string $contentType): string
    {
        preg_match('/charset=([A-Za-z0-9._-]+)/', $contentType, $match);

        return strtolower((string) ($match[1] ?? ''));
    }

    /**
     * A transport failure is never a member's fault, so it says so and stays
     * retryable — except when a reader stopped the body on purpose.
     *
     * @param  array{errno: int, error: string, write_aborted: bool}  $result
     */
    private function failOnTransport(array $result, string $url): void
    {
        if ($result['errno'] === 0 || $result['write_aborted']) {
            return;
        }

        $host = Uris::hostOf($url);

        if (in_array($result['errno'], [CURLE_OPERATION_TIMEDOUT, CURLE_PARTIAL_FILE, CURLE_RECV_ERROR], true)) {
            throw GrabFailed::timeout();
        }

        if (in_array($result['errno'], [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR], true)) {
            throw GrabFailed::network("{$host} would not answer".($result['error'] === '' ? '.' : " ({$result['error']})."));
        }

        throw GrabFailed::network($result['error'] === '' ? "The connection to {$host} failed." : $result['error']);
    }

    private function proxyType(string $proxy): int
    {
        return match (true) {
            str_starts_with($proxy, 'socks5h://') => CURLPROXY_SOCKS5_HOSTNAME,
            str_starts_with($proxy, 'socks5://') => CURLPROXY_SOCKS5,
            str_starts_with($proxy, 'socks4://') => CURLPROXY_SOCKS4,
            default => CURLPROXY_HTTP,
        };
    }
}
