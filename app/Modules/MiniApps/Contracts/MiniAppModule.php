<?php

namespace App\Modules\MiniApps\Contracts;

use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\Users\Models\User;

/**
 * The contract every mini app declares about itself.
 *
 * A manifest is the single authority for what a mini app is called, where it can
 * be navigated to, which capabilities it offers other mini apps, which ones it
 * borrows, and how its tile reports state. The launcher, the interop broker, the
 * deep-link resolver and the admin console all read this instead of keeping
 * their own copy of the truth.
 */
interface MiniAppModule
{
    public function slug(): string;

    public function name(): string;

    public function description(): string;

    public function icon(): string;

    public function color(): string;

    public function position(): int;

    /**
     * Folder name under app/Modules that owns this mini app.
     */
    public function module(): string;

    public function version(): string;

    /**
     * How the app's screens reach the phone: `native` is compiled into the build, `sdui`
     * is a JSON page spec the kernel renders, `web` is a bundle the kernel runs in a
     * WebView. Dart compiles ahead of time, so only the last two can arrive after the
     * app itself was shipped.
     */
    public function delivery(): string;

    /**
     * True when the app is fetched rather than installed, which is what lets its tile
     * appear on the launcher before a single byte of it has been downloaded.
     */
    public function isDownloadable(): bool;

    /**
     * The oldest host build able to run this app, so a bundle can be published today and
     * simply not offered to a member who has not updated the app yet.
     */
    public function minHostVersion(): ?string;

    /**
     * Capabilities this mini app offers to the rest of the platform, e.g. `wallet.charge`.
     *
     * @return list<string>
     */
    public function provides(): array;

    /**
     * Capabilities this mini app borrows from other mini apps.
     *
     * @return list<string>
     */
    public function consumes(): array;

    /**
     * Facts this mini app tells the rest of the platform when they become true,
     * e.g. `shop.order.paid`. Each one must be namespaced to this app's slug.
     *
     * @return list<string>
     */
    public function publishes(): array;

    /**
     * Named deep links, keyed by link name.
     *
     * @return array<string, MiniAppLink>
     */
    public function links(): array;

    /**
     * Notification types this mini app emits and the link each one opens.
     *
     * @return list<NotificationRoute>
     */
    public function notifications(): array;

    /**
     * Catalogues this mini app contributes to cross-app search.
     *
     * @return list<MiniAppSearch>
     */
    public function searches(): array;

    /**
     * Entity types this mini app publishes, e.g. `shop.order`.
     *
     * @return list<string>
     */
    public function entities(): array;

    /**
     * Mini apps that are worth surfacing whenever one of this app's entities is open.
     *
     * @return list<string>
     */
    public function relatedApps(): array;

    /**
     * Class that renders the member's status line under the tile, when the
     * summary cannot be expressed by the manifest itself.
     */
    public function statusClass(): ?string;

    /**
     * The line drawn under this app's tile for one member, or null for none.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array;

    public function isFinancial(): bool;

    /**
     * False for a module that joins the platform but is not drawn as a tile, such
     * as the inbox or the chat that other apps hand their notifications to.
     */
    public function isLauncherTile(): bool;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
