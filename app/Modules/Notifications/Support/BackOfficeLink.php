<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Support\Facades\Route;

/**
 * Which back-office screen a stored notification should open.
 *
 * `NotificationTarget` answers for the member app, whose screens are declared in the
 * mini app manifests. A desk surface has no manifest, so the console bells read this
 * table instead: an exact type first, then ordered prefixes, with the record id taken
 * from the notification payload. Rules that name a route the install does not have are
 * skipped, so a module can be switched off without the bell pointing at a dead link.
 */
final class BackOfficeLink
{
    /**
     * Admin console rules, in match order. Each row is
     * [type or prefix, route name, {url key: payload key}].
     *
     * @var list<array{0: string, 1: string, 2: array<string, string>}>
     */
    private const ADMIN = [
        ['report.created', 'admin.reports.show', ['report' => 'report_id']],
        ['ad.review_pending', 'admin.ads.show', ['ad' => 'ad_id']],
        ['taxi.issue', 'admin.taxi.rides.show', ['ride' => 'ride_id']],
        ['taxi.sos', 'admin.taxi.rides.show', ['ride' => 'ride_id']],
        ['trade.verification_pending', 'admin.trades.verifications', []],
        ['trade.sanctions_screening', 'admin.trades.sanctions', []],
        ['seller.application_pending', 'admin.vendors.show', ['vendor' => 'vendor_id']],
        ['artist.application', 'admin.shop.contributors.index', []],
        ['award.application.needs_review', 'admin.awards.index', []],
        ['mindfulness.contribution_pending', 'admin.mindfulness.contributions', []],
        ['lost_found.dispute_opened', 'admin.lost-found.claims.show', ['claim' => 'claim_id']],
        ['hire.commission_reconcile', 'admin.hireme.invoices.show', ['invoice' => 'invoice_id']],
        ['media.infected', 'admin.audit.index', []],

        ['report.', 'admin.reports.index', []],
        ['moderation.', 'admin.reports.index', []],
        ['trade.', 'admin.trades.index', []],
        ['lost_found.', 'admin.lost-found.index', []],
        ['lost.', 'admin.lost-found.index', []],
        ['award.', 'admin.awards.index', []],
        ['mindfulness.', 'admin.mindfulness.index', []],
        ['taxi.', 'admin.taxi.index', []],
        ['ad.', 'admin.ads.pending', []],
        ['seller.', 'admin.vendors.index', []],
        ['vendor.', 'admin.vendors.index', []],
        ['artist.', 'admin.shop.contributors.index', []],
        ['shop.', 'admin.shop.index', []],
        ['hire.', 'admin.hireme.index', []],
        ['wallet.', 'admin.approvals.index', []],
        ['payment.', 'admin.payments.index', []],
        ['refund.', 'admin.payments.index', []],
        ['media.', 'admin.audit.index', []],
        ['security.', 'admin.audit.index', []],
        ['system.', 'admin.system.health', []],
    ];

    /**
     * Per-surface rules and the page a bell falls back to. The desk surfaces other
     * than the console work one queue that is already their home page, so an
     * unmatched notification there lands on the queue rather than a guess.
     *
     * @var array<string, array{rules: list<array{0: string, 1: string, 2: array<string, string>}>, fallback: string}>
     */
    private const SURFACES = [
        'admin' => ['rules' => self::ADMIN, 'fallback' => 'admin.notifications.feed'],
        'merchant' => ['rules' => [], 'fallback' => 'merchant.dashboard'],
        'partner' => ['rules' => [], 'fallback' => 'partner.dashboard'],
        'suite' => ['rules' => [], 'fallback' => 'suite.home'],
    ];

    public static function for(UserNotification $notification, string $surface): ?string
    {
        return self::resolve(
            (string) $notification->type,
            is_array($notification->data) ? $notification->data : [],
            $surface,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function resolve(string $type, array $data, string $surface): ?string
    {
        $config = self::SURFACES[$surface] ?? null;

        if ($config === null) {
            return null;
        }

        foreach ($config['rules'] as [$pattern, $route, $keys]) {
            $matched = str_ends_with($pattern, '.')
                ? str_starts_with($type, $pattern)
                : $type === $pattern;

            if ($matched && ($url = self::url($route, $keys, $data)) !== null) {
                return $url;
            }
        }

        return Route::has($config['fallback']) ? route($config['fallback']) : null;
    }

    /**
     * Build the target only when every id the route needs is in the payload; a
     * half-filled payload is a reason to keep looking, not to emit a broken link.
     *
     * @param  array<string, string>  $keys
     * @param  array<string, mixed>  $data
     */
    private static function url(string $route, array $keys, array $data): ?string
    {
        if (! Route::has($route)) {
            return null;
        }

        $arguments = [];

        foreach ($keys as $urlKey => $payloadKey) {
            $value = $data[$payloadKey] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            $arguments[$urlKey] = $value;
        }

        return route($route, $arguments);
    }
}
