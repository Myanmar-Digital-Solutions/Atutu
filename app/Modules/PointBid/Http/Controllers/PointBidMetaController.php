<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidDispute;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Models\PointBidReview;
use App\Modules\PointBid\Models\PointBidTrustScore;
use App\Modules\PointBid\Services\PredictionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class PointBidMetaController extends Controller
{
    public function __invoke(PredictionService $predictions): JsonResponse
    {
        $labels = fn (array $values): array => array_map(
            fn (string $value) => ['value' => $value, 'label' => Str::headline($value)],
            $values,
        );

        return response()->json([
            'data' => [
                'currency' => (string) config('atutu.pointbid.currency', 'MMK'),
                'sale_modes' => $labels(MarketplaceListing::SALE_MODES),
                'private_listing_fee' => (int) config('atutu.pointbid.private_listing_fee', 0),
                'sale_commission_bps' => (int) config('atutu.pointbid.sale_commission_bps', 500),
                'prediction_fee_bps' => (int) config('atutu.pointbid.prediction_fee_bps', 500),
                'participant_weight_bps' => (int) config('atutu.pointbid.participant_weight_bps', 5000),
                'confirmation_window_hours' => (int) config('atutu.pointbid.confirmation_window_hours', 72),
                'prediction_default_close_hours' => (int) config('atutu.pointbid.prediction_default_close_hours', 168),
                'min_stake_points' => (int) config('atutu.pointbid.min_stake_points', 1),
                'max_stake_points' => (int) config('atutu.pointbid.max_stake_points', 1000000),
                'offer_message_limit' => (int) config('atutu.pointbid.offer_message_limit', 500),
                'prediction_types' => $labels($predictions->allowedTypes()),
                'offer_statuses' => PointBidPrivateOffer::STATUSES,
                'transaction_statuses' => PointBidPrivateTransaction::STATUSES,
                'prediction_statuses' => PointBidPrediction::STATUSES,
                'auction_min_increment' => (int) config('atutu.pointbid.auction_min_increment', 1000),
                'auction_min_duration_minutes' => (int) config('atutu.pointbid.auction_min_duration_minutes', 10),
                'auction_max_duration_days' => (int) config('atutu.pointbid.auction_max_duration_days', 30),
                'auction_anti_snipe_seconds' => (int) config('atutu.pointbid.auction_anti_snipe_seconds', 120),
                'auction_max_extensions' => (int) config('atutu.pointbid.auction_max_extensions', 10),
                'auction_statuses' => PointBidAuction::STATUSES,
                'auction_bid_statuses' => PointBidAuctionBid::STATUSES,
                'auction_close_reasons' => $labels(PointBidAuction::CLOSE_REASONS),
                'auctions_allow_public_listings' => (bool) config('atutu.pointbid.auctions_allow_public_listings', true),
                'buy_now_enabled' => (bool) config('atutu.pointbid.buy_now_enabled', true),
                'ending_notice_seconds' => (int) config('atutu.pointbid.ending_notice_seconds', 900),
                'insights_windows_days' => array_map(
                    'intval',
                    (array) config('atutu.pointbid.insights_windows_days', [7, 30, 90, 365]),
                ),
                'insights_default_window_days' => (int) config('atutu.pointbid.insights_default_window_days', 30),
                /*
                 * Rating and message limits mirror the clamps the write endpoints
                 * apply, so a client never offers input the API will reject.
                 */
                'reviews' => [
                    'min_rating' => PointBidReview::MIN_RATING,
                    'max_rating' => PointBidReview::MAX_RATING,
                    'positive_from' => PointBidReview::POSITIVE_FROM,
                    'negative_up_to' => PointBidReview::NEGATIVE_UP_TO,
                    'comment_min' => max(1, (int) config('atutu.pointbid.review_comment_min', 10)),
                    'comment_max' => max(10, (int) config('atutu.pointbid.review_comment_max', 2000)),
                    'window_days' => (int) config('atutu.pointbid.review_window_days', 30),
                    'roles' => $labels(PointBidReview::ROLES),
                    'visibilities' => $labels(PointBidReview::VISIBILITIES),
                ],
                'disputes' => [
                    'reasons' => $labels(PointBidDispute::REASONS),
                    'statuses' => $labels(PointBidDispute::STATUSES),
                    'open_statuses' => $labels(PointBidDispute::OPEN_STATUSES),
                    'resolutions' => $labels(PointBidDispute::RESOLUTIONS),
                    'window_days' => (int) config('atutu.pointbid.dispute_window_days', 30),
                    'message_limit' => max(2, (int) config('atutu.pointbid.dispute_message_limit', 5000)),
                ],
                'trust' => [
                    'min' => PointBidTrustScore::MIN,
                    'max' => PointBidTrustScore::MAX,
                    'neutral' => PointBidTrustScore::NEUTRAL,
                    'tiers' => array_map(
                        fn (array $tier): array => $tier + ['label' => Str::headline($tier['value'])],
                        PointBidTrustScore::TIERS,
                    ),
                ],
                'gamification' => [
                    'prediction_win_points' => (int) config('atutu.pointbid.gamification.prediction_win_points', 50),
                    'prediction_loss_points' => (int) config('atutu.pointbid.gamification.prediction_loss_points', 5),
                    'auction_win_points' => (int) config('atutu.pointbid.gamification.auction_win_points', 100),
                    'auction_loss_points' => (int) config('atutu.pointbid.gamification.auction_loss_points', 5),
                    'streak_bonus_points' => (int) config('atutu.pointbid.gamification.streak_bonus_points', 10),
                    'max_streak_bonus' => (int) config('atutu.pointbid.gamification.max_streak_bonus', 50),
                    'leaderboard_limit' => (int) config('atutu.pointbid.gamification.leaderboard_limit', 20),
                ],
            ],
        ]);
    }
}
