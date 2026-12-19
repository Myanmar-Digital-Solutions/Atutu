<?php

namespace App\Modules\Notifications\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * One vocabulary for grouping notification types across the API, PWA and
 * admin console. Rules are ordered: the first matching prefix wins, so
 * `business.broadcast*` is a service while other `business.*` types are money.
 */
final class NotificationCategory
{
    public const GROUPS = ['money', 'work', 'social', 'travel', 'services', 'system', 'other'];

    /**
     * @var array<string, string>
     */
    private const LABELS = [
        'money' => 'Money',
        'work' => 'Work',
        'social' => 'Social',
        'travel' => 'Travel',
        'services' => 'Services',
        'system' => 'System',
        'other' => 'Other',
    ];

    /**
     * @var list<array{0: string, 1: string}>
     */
    private const RULES = [
        ['business.broadcast', 'services'],
        ['vendor.sale', 'money'],
        ['reseller.', 'money'],
        ['seller.', 'money'],
        ['shop.return', 'money'],
        ['review.', 'work'],
        ['contract.', 'work'],
        ['crew.', 'work'],
        ['team.', 'work'],
        ['job.', 'work'],
        ['hire.', 'work'],
        ['message', 'social'],
        ['call', 'social'],
        ['moment.', 'social'],
        ['follow.', 'social'],
        ['contact.', 'social'],
        ['meetup.', 'social'],
        ['stay.', 'travel'],
        ['booking.', 'travel'],
        ['trip.', 'travel'],
        ['alert.', 'travel'],
        ['taxi.', 'travel'],
        ['delivery.', 'travel'],
        ['event.', 'travel'],
        ['dining.', 'travel'],
        ['cinema.', 'travel'],
        ['tour.', 'travel'],
        ['wellness.', 'travel'],
        ['mingalarpar.', 'services'],
        ['market.', 'services'],
        ['marketplace.', 'services'],
        ['pointbid.', 'services'],
        ['shop.', 'services'],
        ['vendor.', 'services'],
        ['ad.', 'services'],
        ['lost.', 'services'],
        ['dictionary.', 'services'],
        ['price.', 'services'],
        ['prices.', 'services'],
        ['public.', 'services'],
        ['weather.', 'services'],
        ['business.', 'money'],
        ['wallet.', 'money'],
        ['payment.', 'money'],
        ['order.', 'money'],
        ['invoice.', 'money'],
        ['membership.', 'money'],
        ['donation.', 'money'],
        ['savings.', 'money'],
        ['reward.', 'money'],
        ['loyalty.', 'money'],
        ['refund.', 'money'],
        ['account.', 'system'],
        ['auth.', 'system'],
        ['security.', 'system'],
        ['system', 'system'],
        ['system.', 'system'],
        ['admin.', 'system'],
        ['report.', 'system'],
        ['moderation.', 'system'],
        ['otp.', 'system'],
        ['kyc.', 'system'],
    ];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return self::LABELS;
    }

    public static function for(string $type): string
    {
        foreach (self::RULES as [$prefix, $group]) {
            $matches = str_ends_with($prefix, '.')
                ? str_starts_with($type, $prefix)
                : $type === $prefix;

            if ($matches) {
                return $group;
            }
        }

        return 'other';
    }

    /**
     * @param  Builder<*>|Relation<*, *>  $query
     */
    public static function applyGroup(Builder|Relation $query, string $group): void
    {
        if ($group === 'all' || $group === '') {
            return;
        }

        $prefixes = array_values(array_map(
            fn (array $rule) => $rule[0],
            array_filter(self::RULES, fn (array $rule) => $rule[1] === $group),
        ));

        $query->where(function (Builder $query) use ($prefixes): void {
            if ($prefixes === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            foreach ($prefixes as $prefix) {
                if (str_ends_with($prefix, '.')) {
                    $query->orWhere('type', 'like', $prefix.'%');
                } else {
                    $query->orWhere('type', $prefix);
                }
            }
        });
    }
}
