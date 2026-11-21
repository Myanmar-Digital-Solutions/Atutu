<?php

namespace App\Modules\HireMe\Support\Manifests;

use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * On-demand professionals: requests, bids, offers, sessions, invoices and reviews.
 *
 * Each stage keeps its own screen, and the notification routes below are what decide
 * which one a member lands on, so the client carries no stage-to-screen table.
 */
final class HireMeManifest extends AbstractMiniAppModule
{
    protected string $slug = 'hireme';

    protected string $name = 'HireMe!';

    protected string $description = 'Hire verified professionals on demand or find work with live bids.';

    protected string $icon = 'handyman';

    protected string $color = '#7C3AED';

    protected int $position = 30;

    protected string $module = 'HireMe';

    protected bool $financial = true;

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'wallet.balance', 'chat.share', 'notifications.send', 'rewards.award'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'hireme', label: 'HireMe!'),
            'profile' => MiniAppLink::make('profile', 'hire_profile', ['profile_id', 'id'], label: 'Professional'),
            'request' => MiniAppLink::make('request', 'hire_request', ['service_request_id', 'status'], label: 'Job'),
            'offer' => MiniAppLink::make('offer', 'hire_offer', [
                'offer_id',
                'bid_id',
                'request_id',
                'service_request_id',
                'conversation_id',
            ], label: 'Offer'),
            'session' => MiniAppLink::make('session', 'hire_session', ['service_request_id', 'session_id'], label: 'Work session'),
            'invoice' => MiniAppLink::make('invoice', 'hire_invoice', ['service_request_id', 'invoice_id'], label: 'Invoice'),
            'review' => MiniAppLink::make('review', 'hire_review', [
                'service_request_id',
                'invoice_id',
                'review_id',
            ], label: 'Review'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('hire.rework_requested', 'hireme.session', ['service_request_id', 'session_id']),
            NotificationRoute::for('hire.commission_collected', 'hireme.invoice', ['service_request_id', 'invoice_id']),
            NotificationRoute::prefixed('hire.profile_', 'hireme.profile', ['profile_id']),
            NotificationRoute::prefixed('hire.bid_', 'hireme.offer', [
                'offer_id',
                'bid_id',
                'request_id',
                'service_request_id',
                'conversation_id',
            ]),
            NotificationRoute::prefixed('hire.offer_', 'hireme.offer', [
                'offer_id',
                'bid_id',
                'request_id',
                'service_request_id',
                'conversation_id',
            ]),
            NotificationRoute::prefixed('hire.work_', 'hireme.session', ['service_request_id', 'session_id']),
            NotificationRoute::prefixed('hire.session_', 'hireme.session', ['service_request_id', 'session_id']),
            NotificationRoute::prefixed('hire.invoice_', 'hireme.invoice', ['service_request_id', 'invoice_id']),
            NotificationRoute::prefixed('hire.payment_', 'hireme.invoice', ['service_request_id', 'invoice_id']),
            NotificationRoute::prefixed('hire.review_', 'hireme.review', [
                'service_request_id',
                'invoice_id',
                'review_id',
            ]),
            NotificationRoute::prefixed('hire.', 'hireme.request', ['service_request_id', 'status']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'profiles',
                'Professionals',
                HireProfile::class,
                ['headline', 'business_name', 'profession', 'bio'],
                'profile',
                'headline',
                ['profile_id' => 'id'],
                'profession',
                'approved',
            ),
        ];
    }

    public function entities(): array
    {
        return ['hire.service_request', 'hire.offer', 'hire.invoice'];
    }

    public function relatedApps(): array
    {
        return ['jobs', 'wallet', 'income'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $offers = HireOffer::query()
            ->where('professional_id', $user->id)
            ->pending()
            ->count();

        if ($offers > 0) {
            return $this->entry($this->count($offers, 'offer'), StatusTone::INFO, $offers);
        }

        $active = HireServiceRequest::query()
            ->where('customer_id', $user->id)
            ->whereIn('status', [
                'assigned',
                'en_route',
                'arrived',
                'in_progress',
                'work_completed',
                'awaiting_payment',
                'payment_pending',
            ])
            ->count();

        return $active > 0 ? $this->entry($active.' in progress', StatusTone::ACTIVE) : null;
    }
}
