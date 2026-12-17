<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Games\Models\GameScore;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Jobs\Models\Gig;
use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Models\MonkQuestion;
use App\Modules\Moments\Models\Moment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Reports\Models\Report;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletWithdrawal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The two questions an admin console answers before any graph: what is waiting
 * on me, and where did the money come from.
 */
class AdminAttentionService
{
    /**
     * Queues of work a person has to act on. Each one counts with the same
     * query the page behind it uses, so the tile and the list agree. Rows that
     * are empty drop out, and a queue whose page was uninstalled drops too.
     *
     * @return list<array{key: string, icon: string, label: string, hint: string, count: int, amount: int, href: string}>
     */
    public function queues(): array
    {
        $rows = [];

        foreach ($this->queueSpecs() as $spec) {
            if (! Route::has($spec['route'])) {
                continue;
            }

            $column = $spec['amount'];
            $aggregate = $column === null
                ? 'COUNT(*) as aggregate_count'
                : 'COUNT(*) as aggregate_count, COALESCE(SUM('.$column.'), 0) as aggregate_amount';

            $found = $spec['query']()->selectRaw($aggregate)->first();
            $count = (int) ($found->aggregate_count ?? 0);

            if ($count === 0) {
                continue;
            }

            $rows[] = [
                'key' => $spec['key'],
                'icon' => $spec['icon'],
                'label' => $spec['label'],
                'hint' => $spec['hint'],
                'count' => $count,
                'amount' => (int) ($found->aggregate_amount ?? 0),
                'href' => route($spec['route'], $spec['params'] ?? []),
            ];
        }

        usort($rows, fn (array $left, array $right): int => $right['count'] <=> $left['count']);

        return $rows;
    }

    /**
     * @return list<array{key: string, icon: string, label: string, hint: string, route: string, params?: array<string, string|int>, amount: ?string, query: callable}>
     */
    private function queueSpecs(): array
    {
        return [
            [
                'key' => 'topups',
                'icon' => 'wallet',
                'label' => 'Top-ups to review',
                'hint' => 'manual payments waiting on a receipt check',
                'route' => 'admin.approvals.index',
                'params' => ['tab' => 'topups'],
                'amount' => 'amount',
                'query' => fn (): Builder => Payment::query()
                    ->where('gateway', 'manual')
                    ->where('status', Payment::STATUS_PENDING),
            ],
            [
                'key' => 'withdrawals',
                'icon' => 'receipt',
                'label' => 'Payouts to send',
                'hint' => 'withdrawal requests members are waiting on',
                'route' => 'admin.approvals.index',
                'params' => ['tab' => 'withdrawals'],
                'amount' => 'amount',
                'query' => fn (): Builder => WalletWithdrawal::query()
                    ->where('status', WalletWithdrawal::STATUS_PENDING),
            ],
            [
                'key' => 'methods',
                'icon' => 'card',
                'label' => 'Payment methods to verify',
                'hint' => 'bank and mobile accounts claimed by members',
                'route' => 'admin.approvals.index',
                'params' => ['tab' => 'methods'],
                'amount' => null,
                'query' => fn (): Builder => PaymentMethod::query()
                    ->where('status', PaymentMethod::STATUS_PENDING_REVIEW),
            ],
            [
                'key' => 'reports',
                'icon' => 'alert',
                'label' => 'Reports to moderate',
                'hint' => 'open and reviewing, newest first',
                'route' => 'admin.reports.index',
                'params' => ['status' => 'queue'],
                'amount' => null,
                'query' => fn (): Builder => Report::query()
                    ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING]),
            ],
            [
                'key' => 'ads',
                'icon' => 'campaign',
                'label' => 'Ad campaigns to approve',
                'hint' => 'paid placements waiting to go live',
                'route' => 'admin.ads.pending',
                'amount' => null,
                'query' => fn (): Builder => AdCampaign::query()
                    ->where('status', AdCampaign::STATUS_PENDING),
            ],
            [
                'key' => 'vendors',
                'icon' => 'store',
                'label' => 'Vendor applications',
                'hint' => 'seller storefronts awaiting review',
                'route' => 'admin.vendors.index',
                'params' => ['status' => 'pending'],
                'amount' => null,
                'query' => fn (): Builder => Vendor::query()
                    ->where('status', Vendor::STATUS_PENDING),
            ],
            [
                'key' => 'orders',
                'icon' => 'clipboard',
                'label' => 'Orders to fulfil',
                'hint' => 'paid or placed, not shipped yet',
                'route' => 'admin.shop.orders.index',
                'amount' => 'total',
                'query' => fn (): Builder => Order::query()
                    ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED]),
            ],
            [
                'key' => 'gigs',
                'icon' => 'briefcase',
                'label' => 'Gigs to review',
                'hint' => 'job posts waiting to go live',
                'route' => 'admin.approvals.index',
                'params' => ['tab' => 'gigs'],
                'amount' => null,
                'query' => fn (): Builder => Gig::query()->awaitingReview(),
            ],
            [
                'key' => 'disputes',
                'icon' => 'shield',
                'label' => 'HireMe disputes',
                'hint' => 'invoices held while both sides are heard',
                'route' => 'admin.hireme.disputes.index',
                'amount' => 'total',
                'query' => fn (): Builder => HireInvoice::query()
                    ->where('status', HireInvoice::STATUS_DISPUTED),
            ],
            [
                'key' => 'scores',
                'icon' => 'audit',
                'label' => 'Game score claims',
                'hint' => 'leaderboard entries waiting on points',
                'route' => 'admin.games.scores',
                'params' => ['status' => 'pending'],
                'amount' => null,
                'query' => fn (): Builder => GameScore::query()
                    ->where('status', GameScore::STATUS_PENDING),
            ],
            [
                'key' => 'claims',
                'icon' => 'search',
                'label' => 'Lost & Found claims',
                'hint' => 'people saying they own a found item',
                'route' => 'admin.lost-found.index',
                'params' => ['claim_status' => 'pending'],
                'amount' => null,
                'query' => fn (): Builder => LostFoundClaim::query()
                    ->where('status', LostFoundClaim::STATUS_PENDING),
            ],
            [
                'key' => 'questions',
                'icon' => 'chat',
                'label' => 'Dhamma questions',
                'hint' => 'asked by members, not yet answered',
                'route' => 'admin.mindfulness.questions',
                'params' => ['state' => 'pending'],
                'amount' => null,
                'query' => fn (): Builder => MonkQuestion::query()->pending(),
            ],
            [
                'key' => 'offerings',
                'icon' => 'book',
                'label' => 'Community offerings',
                'hint' => 'Mindfulness items waiting on review',
                'route' => 'admin.mindfulness.contributions',
                'params' => ['state' => 'pending'],
                'amount' => null,
                'query' => fn (): Builder => MindfulnessItem::query()->community()
                    ->where('status', MindfulnessItem::STATUS_PENDING),
            ],
            [
                'key' => 'webhooks',
                'icon' => 'webhook',
                'label' => 'Failed webhooks',
                'hint' => 'deliveries an integrator never received',
                'route' => 'admin.webhooks.failed',
                'amount' => null,
                'query' => fn (): Builder => WebhookDelivery::query()
                    ->where('status', 'failed'),
            ],
        ];
    }

    /**
     * The window's profit split by the reason each entry was booked, so the
     * number in the profit panel can be traced back to the streams that made
     * it. Reversals net against their own stream.
     *
     * @return list<array{label: string, value: int, share: int}>
     */
    public function revenueBySource(?Wallet $wallet, Carbon $since, int $limit = 7): array
    {
        if ($wallet === null) {
            return [];
        }

        $streams = DB::table('wallet_transactions')
            ->selectRaw(
                'reason, SUM(CASE WHEN type = ? THEN amount ELSE -amount END) as net',
                [WalletTransaction::TYPE_CREDIT],
            )
            ->where('wallet_id', $wallet->id)
            ->where('created_at', '>=', $since)
            ->groupBy('reason')
            ->orderByDesc('net')
            ->get()
            ->filter(fn (object $row): bool => (int) $row->net > 0)
            ->map(fn (object $row): array => [
                'label' => Str::headline((string) ($row->reason ?: 'other')),
                'value' => (int) $row->net,
            ])
            ->values();

        $shown = $streams->take($limit)->all();
        $rest = (int) $streams->slice($limit)->sum('value');

        if ($rest > 0) {
            $shown[] = ['label' => 'Everything else', 'value' => $rest];
        }

        $total = array_sum(array_column($shown, 'value'));

        return array_map(fn (array $stream): array => [
            'label' => $stream['label'],
            'value' => $stream['value'],
            'share' => $total > 0 ? (int) round($stream['value'] / $total * 100) : 0,
        ], $shown);
    }

    /**
     * Doors to the busiest desks, with the size of what is behind each one.
     *
     * @return list<array{label: string, hint: string, icon: string, count: int, href: string}>
     */
    public function desks(): array
    {
        $desks = [
            ['label' => 'Members', 'hint' => 'accounts', 'icon' => 'users', 'route' => 'admin.users.index', 'query' => fn (): int => User::query()->count()],
            ['label' => 'Conversations', 'hint' => 'threads', 'icon' => 'chat', 'route' => 'admin.conversations.index', 'query' => fn (): int => Conversation::query()->count()],
            ['label' => 'Shop', 'hint' => 'products', 'icon' => 'catalog', 'route' => 'admin.shop.index', 'query' => fn (): int => Product::query()->count()],
            ['label' => 'Orders', 'hint' => 'placed', 'icon' => 'clipboard', 'route' => 'admin.shop.orders.index', 'query' => fn (): int => Order::query()->count()],
            ['label' => 'Marketplace', 'hint' => 'listings', 'icon' => 'catalog', 'route' => 'admin.marketplace.index', 'query' => fn (): int => MarketplaceListing::query()->count()],
            ['label' => 'Places', 'hint' => 'businesses', 'icon' => 'pin', 'route' => 'admin.miniapps.businesses', 'query' => fn (): int => Business::query()->count()],
            ['label' => 'Moments', 'hint' => 'posts', 'icon' => 'clock', 'route' => 'admin.moments.index', 'query' => fn (): int => Moment::query()->count()],
            ['label' => 'Advertise', 'hint' => 'campaigns', 'icon' => 'campaign', 'route' => 'admin.ads.index', 'query' => fn (): int => AdCampaign::query()->count()],
            ['label' => 'Wallets', 'hint' => 'accounts', 'icon' => 'wallet', 'route' => 'admin.wallets.index', 'query' => fn (): int => Wallet::query()->count()],
        ];

        $rows = [];

        foreach ($desks as $desk) {
            if (! Route::has($desk['route'])) {
                continue;
            }

            $rows[] = [
                'label' => $desk['label'],
                'hint' => $desk['hint'],
                'icon' => $desk['icon'],
                'count' => $desk['query'](),
                'href' => route($desk['route']),
            ];
        }

        return $rows;
    }
}
