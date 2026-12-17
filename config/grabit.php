<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| GrabIT — universal grabber
|--------------------------------------------------------------------------
|
| A member pastes a link and Atutu fetches the file for them: a video, a song
| pulled out of a video, a PDF, an archive, an installer. The engine runs here
| because a browser cannot open someone else's CDN socket, and because the copy
| has to survive the tab being closed — a grab keeps its bytes and its place in
| the file until it finishes.
|
| Three rules hold the whole thing back:
|
|  1. A grab only ever talks to a public host. A member pastes arbitrary text,
|     so the URL is parsed before it is touched: scheme must be http(s), no
|     credentials, the host must resolve outside loopback, private, link-local
|     and the cloud metadata ranges, and every redirect hop is re-checked. This
|     is a download service, which makes it an SSRF request by construction.
|  2. Nothing is written outside its own row. A grab lives under
|     `{path}/{user_id}/{grab_id}…` on `disk`; the filename the member sees is
|     rebuilt from the title with the slashes, control characters and reserved
|     names stripped, and never used to build a path.
|  3. Copies are temporary. `retention_days` says how long a finished file stays
|     before `grabit:sweep` deletes it, and a member may delete their own copy
|     sooner. Every byte that leaves this box was asked for by one account, so
|     the budgets in `quota` are per member, and the caps in `limits` are per
|     file. A host that answers with more than `max_file_bytes` is stopped
|     mid-stream, not buffered.
|
| Sources are individually switchable. `sources.youtube` and its cousins below
| gate the platform resolvers: a host that changes its page can be turned off
| from the admin settings page without switching GrabIT off, which is what a
| service that reads other people's pages needs.
*/

return [

    'enabled' => (bool) env('ATUTU_GRABIT_ENABLED', true),

    /*
     * The identity sent to a site. A media host answers a bare script client
     * with a 403 or a login wall, so the default is an ordinary browser: the
     * same Chrome user agent the reference client uses, with a browser Accept
     * header. It is a request identity, not an impersonation — no cookies, no
     * session, nothing that reads a member's own account.
     */
    'user_agent' => (string) env(
        'ATUTU_GRABIT_USER_AGENT',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
        .'(KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
    ),

    'accept_language' => (string) env('ATUTU_GRABIT_ACCEPT_LANGUAGE', 'en-US,en;q=0.9'),

    // Outbound proxy for hosts unreachable from this region, mirroring the AI
    // and harvest egress settings. Empty means connect directly.
    'proxy' => (string) env('ATUTU_GRABIT_PROXY', env('ATUTU_HARVEST_PROXY', '')),

    'sources' => [
        // A link that points straight at a file: a PDF, an archive, an
        // installer, or a bare video/audio URL. This is the spine of the
        // module and needs no third-party page.
        'direct' => (bool) env('ATUTU_GRABIT_DIRECT', true),

        // A page that is not a known platform: read its HTML for
        // og:video / og:audio / a direct media link and offer what is found.
        // Off by default — a page may carry anything, and a member who wants
        // that file usually has a link to the file itself.
        'sniff' => (bool) env('ATUTU_GRABIT_SNIFF', false),

        'youtube' => (bool) env('ATUTU_GRABIT_YOUTUBE', true),

        // YouTube's own apps ask with a client version and a key that ship
        // inside the APK, and Google rotates them. Both are configurable
        // because the day a resolver starts answering with an empty ladder,
        // updating these two strings is the whole fix — no code deploy.
        'youtube_client_version' => (string) env('ATUTU_GRABIT_YOUTUBE_VERSION', '19.09.37'),
        'youtube_api_key' => (string) env('ATUTU_GRABIT_YOUTUBE_KEY', 'AIzaSyA8eiZmM1FaDVjRy-df2KTyQ_vz_yYM39w'),

        'tiktok' => (bool) env('ATUTU_GRABIT_TIKTOK', true),
        'facebook' => (bool) env('ATUTU_GRABIT_FACEBOOK', true),
        'x' => (bool) env('ATUTU_GRABIT_X', true),

        // In-app search. YouTube's own search page is the only catalogue the
        // engine reads; with this off the search screen still finds Atutu
        // music, books and shorts, just no external results.
        'search' => (bool) env('ATUTU_GRABIT_SEARCH', true),

        // How many YouTube search hits one query may return, and how long a
        // result list is held so repeated browsing does not re-read the page.
        'search_limit' => min(25, max(1, (int) env('ATUTU_GRABIT_SEARCH_LIMIT', 18))),
        'search_cache_seconds' => max(0, (int) env('ATUTU_GRABIT_SEARCH_CACHE', 300)),

        // A playlist longer than this is cut, and the card says so: the entry
        // list is stored as JSON on one row, so a 5,000-video playlist would be
        // a payload nobody can render.
        'max_playlist_entries' => max(10, (int) env('ATUTU_GRABIT_MAX_PLAYLIST_ENTRIES', 200)),

        // How long ago a resolved stream URL may be. TikTok, Facebook and
        // YouTube all hand out links that expire within hours, so a queued job
        // re-resolves instead of trusting a stale address.
        'stream_ttl_seconds' => max(60, (int) env('ATUTU_GRABIT_STREAM_TTL', 900)),
    ],

    /*
     * What the engine may read, and what it may pull.
     *
     * `page_max_bytes` is a ceiling on an HTML document, not on a file: a page
     * that reports larger is refused rather than buffered. `pump_seconds` and
     * `pump_bytes` bound one step of one grab, which is what keeps a request
     * worker inside its PHP time limit — the transfer continues on the next
     * pump from the byte offset recorded on the row.
     */
    'limits' => [
        'page_timeout_seconds' => max(5, (int) env('ATUTU_GRABIT_PAGE_TIMEOUT', 25)),
        'page_max_bytes' => max(262144, (int) env('ATUTU_GRABIT_PAGE_MAX_BYTES', 4194304)),
        'connect_timeout_seconds' => max(2, (int) env('ATUTU_GRABIT_CONNECT_TIMEOUT', 12)),
        'max_redirects' => min(10, max(0, (int) env('ATUTU_GRABIT_MAX_REDIRECTS', 6))),
        'max_file_bytes' => max(1048576, (int) env('ATUTU_GRABIT_MAX_FILE_MB', 512) * 1048576),
        'pump_seconds' => max(2, (int) env('ATUTU_GRABIT_PUMP_SECONDS', 8)),
        'pump_bytes' => max(262144, (int) env('ATUTU_GRABIT_PUMP_BYTES', 8388608)),
        'read_stall_seconds' => max(5, (int) env('ATUTU_GRABIT_READ_STALL', 45)),
        // A failed attempt is retried this many times before the row is marked
        // failed, with a backoff that grows: a rate-limited host usually
        // recovers, and hammering it is how the whole IP gets throttled.
        'max_attempts' => max(1, (int) env('ATUTU_GRABIT_MAX_ATTEMPTS', 4)),
        'retry_backoff_seconds' => max(5, (int) env('ATUTU_GRABIT_RETRY_BACKOFF', 30)),
    ],

    /*
     * Parallelism. Reference defaults, kept because they were measured on
     * handset links: four slices is where an ordinary connection stops paying
     * for the extra handshakes, and twelve is the most any one file may use.
     * One connection is the plain single-stream path, so a stored 1 turns the
     * parallel engine off rather than being rounded up.
     */
    'parallel' => [
        'default_slices' => max(1, (int) env('ATUTU_GRABIT_SLICES', 4)),
        'max_slices' => max(1, (int) env('ATUTU_GRABIT_MAX_SLICES', 12)),
        // A host that answers a Range request with a 200 and the whole body is
        // demoted to one connection; this is how many probes are remembered.
        'min_bytes_per_slice' => max(65536, (int) env('ATUTU_GRABIT_MIN_SLICE_BYTES', 1048576)),
        'range_memory_seconds' => max(60, (int) env('ATUTU_GRABIT_RANGE_MEMORY', 3600)),
    ],

    /*
     * Per-member budgets. `daily_jobs` and `monthly_bytes` are what a grab
     * costs one account per period; `active_jobs` is how many may run at the
     * same time, which is the same number the member sees in their settings.
     * Zero means unlimited, and the platform still enforces `limits`.
     */
    'quota' => [
        'daily_jobs' => max(0, (int) env('ATUTU_GRABIT_DAILY_JOBS', 60)),
        'monthly_bytes' => max(0, (int) env('ATUTU_GRABIT_MONTHLY_GB', 20) * 1073741824),
        'active_jobs' => max(1, (int) env('ATUTU_GRABIT_ACTIVE_JOBS', 3)),
    ],

    // Stored copies are temporary. A finished file is kept this long so the
    // member can pull it onto their device, then `grabit:sweep` deletes it.
    'retention_days' => max(1, (int) env('ATUTU_GRABIT_RETENTION_DAYS', 7)),

    // How long a download link handed to the browser stays valid. The link is
    // signed, so it is a short-lived door rather than a secret to keep.
    'download_ttl_seconds' => max(60, (int) env('ATUTU_GRABIT_DOWNLOAD_TTL', 3600)),

    /*
     * Where a copy lives. `local` is the private disk, which is the only place
     * a member's file should be: it is not world-readable, and the route that
     * serves it authorizes the owner before a byte moves.
     */
    'disk' => (string) env('ATUTU_GRABIT_DISK', env('FILESYSTEM_DISK', 'local')),
    'path' => (string) env('ATUTU_GRABIT_PATH', 'grabit'),

    // Thumbnails are metadata, not the member's copy, so they are re-served
    // from Atutu under an unguessable token instead of hotlinked: the CDNs a
    // grab reads from usually refuse a request whose referrer is not their own.
    'thumbnail_max_bytes' => max(32768, (int) env('ATUTU_GRABIT_THUMB_MAX_BYTES', 327680)),

    /*
     * File types. `allowed` is what a grab may finish as; anything else is
     * refused before the body moves, because a downloader that accepts every
     * extension is a file host nobody audited. `denied` is checked first, so an
     * operator can pull one format out of the list without rewriting the rest.
     *
     * Windows binaries are denied by default even though the reference client
     * accepts them: a phone or a TV is where these files land, and an .exe
     * delivered through a national super-app is a malware delivery channel. An
     * operator who wants them can clear the list.
     */
    'extensions' => [
        'allowed' => array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'ATUTU_GRABIT_EXTENSIONS',
                'pdf,epub,zip,rar,7z,tar,gz,bz2,xz,zst,apk,xapk,ipa,dmg,pkg,deb,rpm,iso,img,bin,'
                .'txt,csv,tsv,json,xml,md,doc,docx,ppt,xlsx,xls,rtf,odt,ods,'
                .'jpg,jpeg,png,webp,gif,avif,heic,svg,'
                .'mp3,m4a,aac,opus,ogg,wav,flac,aiff,'
                .'mp4,m4v,webm,mov,mkv,avi,flv,3gp,ts,mpeg,mpg',
            )),
        )))),

        'denied' => array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) env('ATUTU_GRABIT_DENY_EXTENSIONS', 'exe,msi,scr,cmd,bat,com,pif,jsp,wsf,vbs,vbe,jse,hta,dll,sys,reg,sh,bash')),
        )))),

        // A response whose Content-Type is one of these is refused whatever it
        // is called — an HTML page is not a file, and a member who pasted a
        // login wall should be told that instead of being handed a 4 KB page.
        'denied_content_types' => [
            'text/html',
            'application/x-httpd-php',
            'application/javascript',
            'text/javascript',
        ],
    ],

    /*
     * Escape hatch for a developer machine, where the point of the test is a
     * file served from 127.0.0.1. Off in production: with it on, a member can
     * aim this app at whatever your server can reach.
     */
    'allow_private_hosts' => (bool) env('ATUTU_GRABIT_ALLOW_PRIVATE_HOSTS', false),

    // Hosts a grab may never be pointed at, whatever the DNS says. The list is
    // matched on the resolved host and on any host a redirect lands on.
    'blocked_hosts' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', (string) env('ATUTU_GRABIT_BLOCKED_HOSTS', '')),
    )))),

    // A grab that has not advanced for this long is considered dropped: the
    // sweep closes it, keeps the part file for one retry, then deletes it.
    'stale_grab_seconds' => max(120, (int) env('ATUTU_GRABIT_STALE_SECONDS', 900)),
];
