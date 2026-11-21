<?php

declare(strict_types=1);

use App\Modules\Contacts\Models\Contact;
use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Services\MomentFriendship;
use App\Modules\Moments\Services\MomentVisibility;
use App\Modules\Moments\Support\MomentMedia;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// This file must be the php -S router to keep every request on the isolated database and disks.
function fixtureRequire(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function fixturePath(string $path): string
{
    return str_replace('\\', '/', $path);
}

function fixtureExists(string $path): bool
{
    return file_exists($path) || is_link($path);
}

function fixtureDirectory(string $path, bool $create): void
{
    $parent = dirname($path);
    fixtureRequire(is_dir($parent) && fixturePath((string) realpath($parent)) === $parent,
        'Unsafe or missing parent directory: '.$parent);
    if (! fixtureExists($path) && $create) {
        fixtureRequire(mkdir($path, 0700), 'Cannot create fixture directory: '.$path);
    }
    fixtureRequire(! is_link($path) && is_dir($path) && fixturePath((string) realpath($path)) === $path,
        'Unsafe or missing fixture directory: '.$path);
}

function fixtureFile(string $path): void
{
    fixtureRequire(! is_link($path) && is_file($path) && fixturePath((string) realpath($path)) === $path,
        'Unsafe or missing fixture file: '.$path);
    $stat = stat($path);
    fixtureRequire($stat !== false && $stat['nlink'] <= 1, 'Refusing a hard-linked fixture file: '.$path);
}

function fixtureWriteNew(string $path, string $contents): void
{
    fixtureDirectory(dirname($path), false);
    $handle = @fopen($path, 'xb');
    fixtureRequire($handle !== false, 'Refusing to overwrite fixture file: '.$path);
    try {
        fixtureRequire(fwrite($handle, $contents) === strlen($contents) && fflush($handle),
            'Could not finish writing fixture file: '.$path);
    } finally {
        fclose($handle);
    }
    fixtureRequire(chmod($path, 0600), 'Cannot restrict fixture file permissions: '.$path);
}

function fixtureGuardDatabase(array $paths): void
{
    fixtureDirectory(dirname($paths['database']), false);
    fixtureFile($paths['database']);
    fixtureRequire(app()->environment('testing') && config('database.default') === 'sqlite'
        && array_keys(config('database.connections')) === ['sqlite']
        && config('database.connections.sqlite.driver') === 'sqlite'
        && config('database.connections.sqlite.database') === $paths['database']
        && config('database.connections.sqlite.url') === null,
        'Database guard rejected the runtime configuration; no migrations permitted.');
    $connection = DB::connection('sqlite');
    fixtureRequire($connection->getDriverName() === 'sqlite'
        && $connection->getDatabaseName() === $paths['database'], 'Database connection guard failed.');
    $databases = $connection->select('PRAGMA database_list');
    foreach ($databases as $database) {
        fixtureRequire($database->name === 'temp'
            || ($database->name === 'main' && fixturePath((string) realpath($database->file)) === $paths['database']),
            'SQLite has an unexpected database attached; refusing to continue.');
    }
}

function fixtureSeed(array $paths): array
{
    return DB::transaction(function () use ($paths): array {
        $users = [];
        $credentials = [];
        foreach (['owner', 'friend', 'excluded'] as $index => $role) {
            $user = User::factory()->create([
                'name' => 'Moments Web '.ucfirst($role),
                'username' => 'moments_web_'.$role,
                'phone' => '+95999000000'.($index + 1),
                'moments_visible_days' => 0,
                'push_notifications' => false,
            ]);
            // AuthController uses the mobile ability. Current middleware has no device-ID binding.
            $deviceName = 'moments-web-'.$role;
            $token = $user->createToken($deviceName, ['mobile']);
            $users[$role] = $user;
            $credentials[$role] = [
                'id' => $user->id,
                'phone' => $user->phone,
                'token_id' => $token->accessToken->id,
                'token' => $token->plainTextToken,
                'device_name' => $deviceName,
            ];
        }

        foreach (['friend', 'excluded'] as $role) {
            foreach ([[$users['owner'], $users[$role]], [$users[$role], $users['owner']]] as [$first, $second]) {
                Contact::query()->create([
                    'user_id' => $first->id,
                    'phone' => $second->phone,
                    'name' => $second->name,
                    'matched_user_id' => $second->id,
                    'last_synced_at' => now(),
                ]);
            }
        }

        $publicIds = [];
        for ($index = 1; $index <= 26; $index++) {
            $moment = new Moment([
                'user_id' => $users['owner']->id,
                'body' => sprintf('Owner paging moment %02d of 26%s', $index, $index === 1 ? ' — oldest, pinned' : ''),
                'visibility' => Moment::VISIBILITY_PUBLIC,
                'pinned_at' => $index === 1 ? now() : null,
            ]);
            $moment->created_at = now()->subMinutes(60 - $index);
            $moment->updated_at = $moment->created_at;
            $moment->save();
            $publicIds[] = $moment->id;
        }
        $private = Moment::query()->create([
            'user_id' => $users['owner']->id,
            'body' => 'Private owner moment — only the owner may see this.',
            'visibility' => Moment::VISIBILITY_PRIVATE,
        ]);
        $exclude = Moment::query()->create([
            'user_id' => $users['owner']->id,
            'body' => 'Owner and mutual friend can see this; excluded friend cannot.',
            'visibility' => Moment::VISIBILITY_EXCLUDE,
        ]);
        $exclude->audience()->sync([$users['excluded']->id]);
        $friendMoment = Moment::query()->create([
            'user_id' => $users['friend']->id,
            'body' => 'Friend moment with a real PNG and 33 visible comments.',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);
        $commentIds = [];
        for ($index = 1; $index <= 33; $index++) {
            $commentIds[] = $friendMoment->comments()->create([
                'user_id' => $users[$index % 2 === 0 ? 'owner' : 'friend']->id,
                'body' => sprintf('Visible detail comment %02d of 33', $index),
            ])->id;
        }
        $friendMoment->update(['comments_count' => count($commentIds)]);

        // Actual PNG bytes on disk, not UploadedFile::fake() or Storage::fake().
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWPUmJbHwMDAxMDAwMDAAAAN9AEwX9uTyQAAAABJRU5ErkJggg==', true);
        fixtureRequire(is_string($png) && getimagesizefromstring($png) !== false, 'Invalid embedded PNG.');
        $uploadPath = $paths['runtime'].'/fixture-upload.png';
        fixtureWriteNew($uploadPath, $png);
        try {
            fixtureDirectory($paths['private'].'/moments', true);
            fixtureDirectory($paths['private'].'/moments/'.$users['friend']->id, true);
            $file = new UploadedFile($uploadPath, 'fixture.png', 'image/png', UPLOAD_ERR_OK, true);
            $storedPath = app(MomentMedia::class)->store($file, $users['friend']->id);
            $media = $friendMoment->media()->create([
                'path' => $storedPath,
                'mime' => 'image/png',
                'type' => 'image',
                'size' => strlen($png),
                'width' => 2,
                'height' => 2,
                'position' => 0,
            ]);
        } finally {
            // Only this run's exclusively-created temporary upload is removed.
            unlink($uploadPath);
        }

        return [
            'users' => $credentials,
            'moments' => [
                'owner_public_ids' => $publicIds,
                'oldest_pinned_id' => $publicIds[0],
                'private_id' => $private->id,
                'exclude_id' => $exclude->id,
                'friend_id' => $friendMoment->id,
            ],
            'comments' => ['moment_id' => $friendMoment->id, 'ids' => $commentIds, 'visible_count' => 33],
            'media' => [
                'id' => $media->id,
                'moment_id' => $friendMoment->id,
                'disk' => 'local',
                'path' => $storedPath,
                'absolute_path' => $paths['private'].'/'.$storedPath,
                'sha256' => hash('sha256', $png),
                'api_path' => '/api/moments/media/'.$media->id,
            ],
        ];
    });
}

function fixtureValidate(array $fixture, array $paths): void
{
    fixtureRequire(($fixture['schema_version'] ?? null) === 1 && ($fixture['paths'] ?? null) === $paths,
        'Fixture JSON version or paths do not match this workspace.');
    $users = [];
    foreach (['owner', 'friend', 'excluded'] as $role) {
        $entry = $fixture['users'][$role] ?? [];
        $token = PersonalAccessToken::findToken((string) ($entry['token'] ?? ''));
        $user = User::query()->find($entry['id'] ?? 0);
        fixtureRequire($user !== null && ! $user->isBanned() && $user->deactivated_at === null
            && $token !== null && $token->tokenable_type === $user->getMorphClass()
            && (int) $token->tokenable_id === $user->id && $token->id === ($entry['token_id'] ?? null)
            && $token->can('mobile') && ($token->expires_at === null || $token->expires_at->isFuture()),
            'Fixture user or token is no longer valid: '.$role);
        fixtureRequire($user->phone === ($entry['phone'] ?? null), 'Fixture encryption key or identity mismatch.');
        $users[$role] = $user;
    }
    $friendship = app(MomentFriendship::class);
    foreach (['friend', 'excluded'] as $role) {
        fixtureRequire($friendship->areFriends($users['owner'], $users[$role]), 'Missing mutual fixture contacts.');
    }
    $ids = $fixture['moments']['owner_public_ids'] ?? [];
    fixtureRequire(count($ids) >= 24 && Moment::query()->whereIn('id', $ids)
        ->where('user_id', $users['owner']->id)->where('visibility', Moment::VISIBILITY_PUBLIC)->count() === count($ids),
        'Owner paging moments are missing or changed.');
    $pin = Moment::query()->find($fixture['moments']['oldest_pinned_id'] ?? 0);
    $private = Moment::query()->find($fixture['moments']['private_id'] ?? 0);
    $exclude = Moment::query()->find($fixture['moments']['exclude_id'] ?? 0);
    $friend = Moment::query()->find($fixture['moments']['friend_id'] ?? 0);
    fixtureRequire($pin !== null && $pin->isPinned() && $pin->id === min($ids)
        && $private !== null && $private->user_id === $users['owner']->id && $private->visibility === Moment::VISIBILITY_PRIVATE
        && $exclude !== null && $exclude->visibility === Moment::VISIBILITY_EXCLUDE
        && $friend !== null && $friend->user_id === $users['friend']->id, 'Fixture moment references are invalid.');
    $visibility = app(MomentVisibility::class);
    fixtureRequire($visibility->canView($exclude, $users['friend']) && ! $visibility->canView($exclude, $users['excluded'])
        && ! $visibility->canView($private, $users['friend']) && $visibility->canView($friend, $users['owner'])
        && $visibility->visibleCommentsQuery($friend, $users['owner'])->count() >= 33
        && $friend->comments_count === $friend->comments()->count(), 'Fixture visibility or comment totals are invalid.');
    $media = $friend->media()->find($fixture['media']['id'] ?? 0);
    fixtureRequire($media !== null && $media->path === ($fixture['media']['path'] ?? null)
        && ($fixture['media']['absolute_path'] ?? null) === $paths['private'].'/'.$media->path,
        'Fixture attachment reference is invalid.');
    fixtureFile($fixture['media']['absolute_path']);
    fixtureRequire(hash_file('sha256', $fixture['media']['absolute_path']) === ($fixture['media']['sha256'] ?? null)
        && app(MomentMedia::class)->exists($media->path), 'Fixture PNG is missing or changed.');
    // Header sniffing alone does not detect a corrupt PNG IDAT/CRC.
    $pixels = @imagecreatefrompng($fixture['media']['absolute_path']);
    fixtureRequire($pixels !== false, 'Fixture PNG cannot be decoded.');
    fixtureRequire(imagesx($pixels) === $media->width && imagesy($pixels) === $media->height, 'Fixture image dimensions do not match.');
    imagedestroy($pixels);
}

function fixtureCheckHttp(array $fixture): void
{
    $kernel = app(HttpKernel::class);
    $get = function (string $role, string $path, int $status = 200) use ($kernel, $fixture) {
        app('auth')->forgetGuards();
        $request = Request::create('http://127.0.0.1:8011'.$path, 'GET', server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['users'][$role]['token'],
            'REMOTE_ADDR' => '127.0.0.1',
        ]);
        $response = $kernel->handle($request);
        fixtureRequire($response->getStatusCode() === $status, 'HTTP fixture check failed: '.$path.' ('.$response->getStatusCode().')');
        $kernel->terminate($request, $response);

        return $response;
    };
    $json = fn ($response) => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    foreach (['owner', 'friend', 'excluded'] as $role) {
        fixtureRequire($json($get($role, '/api/me'))['id'] === $fixture['users'][$role]['id'], 'Bearer authentication check failed.');
    }
    $first = $json($get('owner', '/api/moments'));
    fixtureRequire(count($first['data']) === 20 && $first['has_more'], 'Feed first-page check failed.');
    $cursor = end($first['data'])['id'];
    $second = $json($get('owner', '/api/moments?before_id='.$cursor));
    fixtureRequire(count($second['data']) >= 8 && ! array_intersect(array_column($first['data'], 'id'), array_column($second['data'], 'id')),
        'Feed continuation check failed.');
    $wall = '/api/users/'.$fixture['users']['owner']['id'].'/moments';
    $pin = $fixture['moments']['oldest_pinned_id'];
    fixtureRequire($json($get('owner', $wall.'?limit=1'))['data'][0]['id'] === $pin, 'Pinned wall check failed.');
    fixtureRequire(count($json($get('owner', $wall.'?limit=20&before_id='.$pin))['data']) === 20, 'Pinned cursor continuation failed.');
    $get('friend', '/api/moments/'.$fixture['moments']['private_id'], 404);
    $get('excluded', '/api/moments/'.$fixture['moments']['exclude_id'], 404);
    $get('friend', '/api/moments/'.$fixture['moments']['exclude_id']);
    $detail = $json($get('owner', '/api/moments/'.$fixture['moments']['friend_id']));
    fixtureRequire($detail['comments_count'] === 33, 'Detail visible comment count failed.');
    $commentsPath = '/api/moments/'.$fixture['moments']['friend_id'].'/comments';
    $comments = $json($get('owner', $commentsPath));
    fixtureRequire(count($comments['data']) === 30 && $comments['has_more'], 'Comment first-page check failed.');
    $after = end($comments['data'])['id'];
    $more = $json($get('owner', $commentsPath.'?after_id='.$after));
    fixtureRequire(count($more['data']) === 3 && ! $more['has_more'], 'Comment continuation check failed.');
    $image = $get('owner', $fixture['media']['api_path']);
    ob_start();
    $image->sendContent();
    $bytes = ob_get_clean();
    fixtureRequire(hash('sha256', $bytes) === $fixture['media']['sha256'], 'Authenticated PNG stream check failed.');
    $get('excluded', $fixture['media']['api_path'], 404);
}

$serving = PHP_SAPI === 'cli-server';
$initialBuffer = ob_get_level();
try {
    fixtureRequire(PHP_SAPI === 'cli' || $serving, 'Use CLI or the loopback PHP development server only.');
    fixtureRequire(PHP_VERSION_ID >= 80200 && extension_loaded('pdo_sqlite') && extension_loaded('gd'),
        'PHP 8.2+ with pdo_sqlite and gd is required.');
    fixtureRequire($serving || array_slice($argv, 1) === [] || array_slice($argv, 1) === ['--check'],
        'Usage: php scripts/ci/moments-web-fixture.php [--check]. There is no reset or force option.');
    umask(0077);
    $root = fixturePath((string) realpath(dirname(__DIR__, 2)));
    $testing = $root.'/storage/framework/testing';
    $mediaRoot = $testing.'/moments-web-media';
    $paths = [
        'database' => $testing.'/moments-web.sqlite',
        'json' => $testing.'/moments-web-fixture.json',
        'private' => $mediaRoot.'/private',
        'public' => $mediaRoot.'/public',
        'runtime' => $mediaRoot.'/runtime',
    ];
    foreach ([$root.'/storage', $root.'/storage/framework'] as $parent) {
        fixtureDirectory($parent, false);
    }
    fixtureDirectory($testing, ! $serving);
    $databaseExisted = fixtureExists($paths['database']);
    $jsonExisted = fixtureExists($paths['json']);
    fixtureRequire($databaseExisted === $jsonExisted,
        'Incomplete existing fixture; refusing to overwrite or migrate its database.');
    fixtureRequire(! $serving || $databaseExisted, 'Build the fixture with the CLI script before serving.');
    $fixture = null;
    if ($databaseExisted) {
        fixtureFile($paths['database']);
        fixtureFile($paths['json']);
        $fixture = json_decode(file_get_contents($paths['json']), true, flags: JSON_THROW_ON_ERROR);
        fixtureRequire(is_array($fixture) && ($fixture['schema_version'] ?? null) === 1 && ($fixture['paths'] ?? null) === $paths,
            'Existing fixture JSON is invalid for this workspace; database left untouched.');
    }
    foreach ([$mediaRoot, $paths['private'], $paths['public'], $paths['runtime'], $paths['runtime'].'/cache', $paths['runtime'].'/views'] as $directory) {
        fixtureDirectory($directory, ! $databaseExisted && ! $serving);
    }

    $environment = [
        'APP_ENV' => 'testing',
        'APP_DEBUG' => 'false',
        'APP_URL' => 'http://127.0.0.1:8011',
        // Stable, deliberately local-only encryption key: never reads the live APP_KEY or PII key.
        'APP_KEY' => 'base64:'.base64_encode(hash('sha256', 'atutu:moments-web-fixture:v1:local-only', true)),
        'APP_PREVIOUS_KEYS' => '',
        'ATUTU_BLIND_INDEX_KEY' => 'moments-web-fixture-local-only',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $paths['database'],
        'DB_URL' => '',
        'BROADCAST_CONNECTION' => 'null',
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'array',
        'SESSION_DRIVER' => 'array',
        'LOG_CHANNEL' => 'null',
        'FILESYSTEM_DISK' => 'local',
        'ATUTU_MOMENT_MEDIA_DISK' => 'local',
        'ATUTU_AVATAR_DISK' => 'local',
        'ATUTU_FORCE_HTTPS' => 'false',
        'SANCTUM_TOKEN_EXPIRATION' => '0',
    ];
    foreach (['CONFIG', 'ROUTES', 'EVENTS', 'SERVICES', 'PACKAGES'] as $cache) {
        $path = $paths['runtime'].'/cache/'.strtolower($cache).'.php';
        if (in_array($cache, ['CONFIG', 'ROUTES', 'EVENTS'], true)) {
            fixtureRequire(! fixtureExists($path), 'Refusing cached fixture configuration/routes/events: '.$path);
        }
        $environment['APP_'.$cache.'_CACHE'] = $path;
    }
    foreach ($environment as $name => $value) {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
    require $root.'/vendor/autoload.php';

    if ($serving) {
        fixtureRequire(in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            && ($_SERVER['SERVER_PORT'] ?? '') === '8011'
            && ($_SERVER['HTTP_HOST'] ?? '') === '127.0.0.1:8011', 'Only http://127.0.0.1:8011 is allowed.');
        $uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
        fixtureRequire(! str_contains($uri, '\\') && ! str_contains($uri, "\0") && ! in_array('..', explode('/', $uri), true),
            'Invalid request path.');
        if ($uri === '/web') {
            header('Location: /web/', true, 302);

            return;
        }
        // Never fall through to public/index.php or the live public/storage symlink.
        $staticRoot = str_starts_with($uri, '/storage/') ? $paths['public'] : $root.'/public';
        $relative = str_starts_with($uri, '/storage/') ? substr($uri, 9) : ltrim($uri, '/');
        $relative = $uri === '/web/' ? 'web/index.html' : $relative;
        $static = realpath($staticRoot.'/'.$relative);
        $types = ['html' => 'text/html', 'js' => 'application/javascript', 'css' => 'text/css',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon', 'webmanifest' => 'application/manifest+json', 'txt' => 'text/plain',
            'woff' => 'font/woff', 'woff2' => 'font/woff2'];
        $extension = pathinfo($relative, PATHINFO_EXTENSION);
        if ($static !== false && is_file($static) && str_starts_with(fixturePath($static), $staticRoot.'/') && isset($types[$extension])) {
            (new BinaryFileResponse($static, headers: ['Content-Type' => $types[$extension], 'Cache-Control' => 'no-store']))
                ->prepare(Request::capture())->send();

            return;
        }
        if ($uri === '/storage' || str_starts_with($uri, '/storage/')) {
            http_response_code(404);

            return;
        }
    }

    $createdDatabase = false;
    if (! $databaseExisted) {
        fixtureWriteNew($paths['database'], '');
        $createdDatabase = true;
    }
    ob_start(); // Suppress framework/migration chatter and any accidental credential output.
    $app = require $root.'/bootstrap/app.php';
    // Laravel otherwise treats Windows drive-letter cache paths as relative paths.
    $app->addAbsoluteCachePathPrefix($root.'/');
    // Dotenv must never consult .env or .env.testing in the application directory.
    foreach (['.env', '.env.testing'] as $file) {
        fixtureRequire(! fixtureExists($paths['runtime'].'/'.$file), 'Unexpected fixture environment file.');
    }
    $app->useEnvironmentPath($paths['runtime']);
    $app->useStoragePath($paths['runtime']);
    $isolate = function ($app) use ($paths): void {
        $app['config']->set([
            'app.env' => 'testing',
            'database.default' => 'sqlite',
            'database.connections' => ['sqlite' => [
                'driver' => 'sqlite', 'url' => null, 'database' => $paths['database'],
                'prefix' => '', 'foreign_key_constraints' => true, 'busy_timeout' => 5000,
            ]],
            'broadcasting.default' => 'null',
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'array',
            'session.driver' => 'array',
            'logging.default' => 'null',
            'sanctum.expiration' => null,
            'view.compiled' => $paths['runtime'].'/views',
            'filesystems.default' => 'local',
            'filesystems.disks' => [
                'local' => ['driver' => 'local', 'root' => $paths['private'], 'throw' => true, 'serve' => false],
                'public' => ['driver' => 'local', 'root' => $paths['public'], 'throw' => true,
                    'visibility' => 'public', 'url' => 'http://127.0.0.1:8011/storage'],
            ],
            'filesystems.links' => [],
            'atutu.moments.media_disk' => 'local',
            'atutu.moments.feed_limit' => 20,
            'atutu.avatars.disk' => 'local',
            'atutu.uploads.scan.enabled' => false,
            'atutu.realtime.enabled' => false,
            'atutu.security.force_https' => false,
            'services.push.driver' => 'log',
            'services.sms.driver' => 'log',
            'services.webhooks.endpoints' => [],
        ]);
    };
    // Runs before providers (including those querying settings), not merely after boot.
    $app->afterBootstrapping(LoadConfiguration::class, $isolate);
    if ($serving) {
        // Match HttpKernel::handle(): providers must see the current request during boot.
        $app->instance('request', Request::capture());
    }
    $kernel = $app->make($serving ? HttpKernel::class : ConsoleKernel::class);
    $kernel->bootstrap();
    $isolate($app); // Saved settings may overlay defaults during provider boot.
    fixtureGuardDatabase($paths);

    if ($createdDatabase) {
        // This is the ONLY migration call; existing databases never reach it, even if empty.
        fixtureRequire(! $databaseExisted && ! $jsonExisted && ! $serving
            && DB::selectOne("SELECT COUNT(*) AS total FROM sqlite_master WHERE type = 'table'")->total === 0,
            'Fresh migration requires an empty dedicated database created by this invocation.');
        fixtureGuardDatabase($paths);
        fixtureRequire($kernel->call('migrate:fresh', ['--database' => 'sqlite', '--force' => true], new NullOutput) === 0,
            'Fixture migrations failed; the partial database has been preserved.');
        fixtureGuardDatabase($paths);
        $fixture = [
            'schema_version' => 1,
            'created_at' => gmdate(DATE_ATOM),
            'paths' => $paths,
            'environment' => $environment,
            'browser' => ['url' => 'http://127.0.0.1:8011/web/', 'local_storage_token_key' => 'atutu.token',
                'device_id_required' => false],
        ] + fixtureSeed($paths);
        fixtureValidate($fixture, $paths);
        fixtureWriteNew($paths['json'], json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
    } elseif (! $serving) {
        fixtureValidate($fixture, $paths); // Read-only reuse: no migrations, reseeding, or token rotation.
    }
    if (! $serving && in_array('--check', $argv, true)) {
        fixtureCheckHttp($fixture);
    }
    ob_end_clean();

    if ($serving) {
        $request = Request::capture();
        $response = $kernel->handle($request);
        $response->send();
        $kernel->terminate($request, $response);

        return;
    }

    fwrite(STDOUT, 'Fixture JSON: '.$paths['json'].PHP_EOL.'SQLite DB: '.$paths['database'].PHP_EOL
        .'Private media: '.$paths['private'].PHP_EOL.'Public media: '.$paths['public'].PHP_EOL);
    foreach ($environment as $name => $value) {
        fwrite(STDOUT, $name.'='.$value.PHP_EOL);
    }
    fwrite(STDOUT, 'Server (router applies all isolation; do not use artisan serve):'.PHP_EOL
        .'"'.fixturePath(PHP_BINARY).'" -S 127.0.0.1:8011 -t "'.$root.'/public" "'.fixturePath(__FILE__).'"'.PHP_EOL);
} catch (Throwable $exception) {
    while (ob_get_level() > $initialBuffer) {
        ob_end_clean();
    }
    // SQL exceptions may contain token bindings; report their class, not SQL or a stack trace.
    $message = get_class($exception) === RuntimeException::class ? $exception->getMessage()
        : get_class($exception).' at '.fixturePath($exception->getFile()).':'.$exception->getLine();
    $message = 'Moments fixture refused: '.$message.PHP_EOL
        .'No existing DB is reset. Stop any fixture server, manually archive the dedicated moments-web.sqlite,'
        .' moments-web-fixture.json and moments-web-media directory together, then rerun this script.'.PHP_EOL;
    if ($serving) {
        http_response_code(500);
        echo 'Local fixture unavailable. Run the fixture CLI to validate it.';
    } else {
        fwrite(STDERR, $message);
    }
    exit(1);
}
