<?php

use App\Http\Middleware\RejectBannedUsers;
use App\Modules\Accounting\Http\Controllers\BankController;
use App\Modules\Accounting\Http\Controllers\BankRuleController;
use App\Modules\Accounting\Http\Controllers\BookController;
use App\Modules\Accounting\Http\Controllers\BooksReportController;
use App\Modules\Accounting\Http\Controllers\BudgetController;
use App\Modules\Accounting\Http\Controllers\DocumentController;
use App\Modules\Accounting\Http\Controllers\ItemController;
use App\Modules\Accounting\Http\Controllers\JournalController;
use App\Modules\Accounting\Http\Controllers\PartyController;
use App\Modules\Accounting\Http\Controllers\PaymentController;
use App\Modules\Accounting\Http\Controllers\PortalAccessController;
use App\Modules\Accounting\Http\Controllers\PortalController;
use App\Modules\Accounting\Http\Controllers\PriceListController;
use App\Modules\Accounting\Http\Controllers\PurchaseOrderController;
use App\Modules\Accounting\Http\Controllers\RecurringController;
use App\Modules\Accounting\Http\Controllers\StockController;
use App\Modules\Accounting\Http\Controllers\TaxPeriodController;
use App\Modules\Accounting\Http\Controllers\TaxRateController;
use App\Modules\Accounting\Http\Controllers\TemplateController;
use App\Modules\Accounting\Http\Controllers\TradeReportController;
use App\Modules\Ads\Http\Controllers\AdCampaignController;
use App\Modules\Ads\Http\Controllers\AdDeliveryController;
use App\Modules\Assistant\Http\Controllers\AssistantApiController;
use App\Modules\Attendance\Http\Controllers\AttendanceController;
use App\Modules\Auth\Http\Controllers\AuthController;
use App\Modules\Awards\Http\Controllers\AwardApplicationController;
use App\Modules\Awards\Http\Controllers\AwardCatalogController;
use App\Modules\Awards\Http\Controllers\AwardFeedController;
use App\Modules\Awards\Http\Controllers\BallotController;
use App\Modules\Awards\Http\Middleware\EnsureAwardsEnabled;
use App\Modules\Bills\Http\Controllers\BillController;
use App\Modules\Bookings\Http\Controllers\EventCatalogController;
use App\Modules\Bookings\Http\Controllers\EventLiveController;
use App\Modules\Bookings\Http\Controllers\StayBookingController;
use App\Modules\Bookings\Http\Controllers\StayCatalogController;
use App\Modules\Bookings\Http\Controllers\TicketOrderController;
use App\Modules\Bookings\Http\Controllers\TicketOrganizerController;
use App\Modules\Bookings\Http\Middleware\EnsureBookingsEnabled;
use App\Modules\Bookings\Http\Middleware\EnsureLiveEnabled;
use App\Modules\Bookings\Http\Middleware\EnsureTicketsEnabled;
use App\Modules\BusinessAccounts\Http\Controllers\BusinessAccountAdminController;
use App\Modules\BusinessAccounts\Http\Controllers\BusinessAccountController;
use App\Modules\BusinessAccounts\Http\Controllers\BusinessAnalyticsController;
use App\Modules\BusinessAccounts\Http\Controllers\BusinessBroadcastController;
use App\Modules\Calendar\Http\Controllers\CalendarController;
use App\Modules\Calendar\Http\Middleware\ResolveCalendarSeat;
use App\Modules\Calls\Http\Controllers\CallController;
use App\Modules\Chat\Http\Controllers\ConversationController;
use App\Modules\Chat\Http\Controllers\ConversationSettingsController;
use App\Modules\Chat\Http\Controllers\GroupController;
use App\Modules\Chat\Http\Controllers\LocationShareController;
use App\Modules\Chat\Http\Controllers\MessageController;
use App\Modules\Chat\Http\Controllers\SyncController;
use App\Modules\Cinema\Http\Controllers\CinemaCatalogController;
use App\Modules\Cinema\Http\Controllers\CinemaOrderController;
use App\Modules\Cinema\Http\Controllers\CinemaProviderController;
use App\Modules\Cinema\Http\Controllers\CinemaWaitlistController;
use App\Modules\Cinema\Http\Controllers\CinemaWatchlistController;
use App\Modules\Cinema\Http\Middleware\EnsureCinemaEnabled;
use App\Modules\Contacts\Http\Controllers\ContactController;
use App\Modules\Crm\Http\Controllers\ActivityController;
use App\Modules\Crm\Http\Controllers\AssignmentRuleController;
use App\Modules\Crm\Http\Controllers\CrmDashboardController;
use App\Modules\Crm\Http\Controllers\CrmReportController;
use App\Modules\Crm\Http\Controllers\DealController;
use App\Modules\Crm\Http\Controllers\ForecastController;
use App\Modules\Crm\Http\Controllers\LeadController;
use App\Modules\Crm\Http\Controllers\LeadSettingController;
use App\Modules\Crm\Http\Controllers\PipelineController;
use App\Modules\Crm\Http\Controllers\StageGateController;
use App\Modules\Crm\Http\Controllers\WebToLeadController;
use App\Modules\Delivery\Http\Controllers\CourierPartnerAdminController;
use App\Modules\Delivery\Http\Controllers\CourierPartnerController;
use App\Modules\Delivery\Http\Controllers\DeliveryController;
use App\Modules\Delivery\Http\Controllers\DeliveryPartnerController;
use App\Modules\Desk\Http\Controllers\CannedResponseController;
use App\Modules\Desk\Http\Controllers\DeskDashboardController;
use App\Modules\Desk\Http\Controllers\DeskPortalController;
use App\Modules\Desk\Http\Controllers\SlaPolicyController;
use App\Modules\Desk\Http\Controllers\ThreadController;
use App\Modules\Desk\Http\Controllers\TicketController;
use App\Modules\Devices\Http\Controllers\DeviceController;
use App\Modules\Dictionary\Http\Controllers\DictionaryController;
use App\Modules\Dining\Http\Controllers\DiningCatalogController;
use App\Modules\Dining\Http\Controllers\DiningReservationController;
use App\Modules\Dining\Http\Middleware\EnsureDiningEnabled;
use App\Modules\DocScan\Http\Controllers\DocScanCollaborateController;
use App\Modules\DocScan\Http\Controllers\DocScanDocumentController;
use App\Modules\DocScan\Http\Controllers\DocScanExportController;
use App\Modules\DocScan\Http\Controllers\DocScanFolderController;
use App\Modules\DocScan\Http\Controllers\DocScanLinkController;
use App\Modules\DocScan\Http\Controllers\DocScanPageController;
use App\Modules\DocScan\Http\Controllers\DocScanSignatureController;
use App\Modules\DocScan\Http\Controllers\DocScanTextController;
use App\Modules\DocScan\Http\Middleware\EnsureDocScanEnabled;
use App\Modules\EBooks\Http\Controllers\EBookPrintController;
use App\Modules\EBooks\Http\Controllers\EBookReaderController;
use App\Modules\EBooks\Http\Controllers\EBookRentalController;
use App\Modules\EBooks\Http\Controllers\EBookSeriesController;
use App\Modules\EBooks\Http\Controllers\EBookStoreController;
use App\Modules\EBooks\Http\Middleware\EnsureEBooksEnabled;
use App\Modules\Donations\Http\Controllers\DonationAdminController;
use App\Modules\Donations\Http\Controllers\DonationCampaignController;
use App\Modules\Donations\Http\Controllers\DonationController;
use App\Modules\Donations\Http\Controllers\DonationRecurringController;
use App\Modules\Economy\Http\Controllers\DiscoveryController;
use App\Modules\Economy\Http\Controllers\GoController;
use App\Modules\Economy\Http\Controllers\IncomeController;
use App\Modules\Expo\Http\Controllers\ExpoDeskController;
use App\Modules\Expo\Http\Controllers\ExpoPublicController;
use App\Modules\Expo\Http\Middleware\EnsureExpoEnabled;
use App\Modules\FlightRadar\Http\Controllers\FlightRadarController;
use App\Modules\FlightRadar\Http\Middleware\EnsureFlightRadarEnabled;
use App\Modules\Games\Http\Controllers\GamesHubController;
use App\Modules\Games\Http\Middleware\EnsureGamesEnabled;
use App\Modules\GoldPos\Http\Controllers\GoldBranchController;
use App\Modules\GoldPos\Http\Controllers\GoldCounterController;
use App\Modules\GoldPos\Http\Controllers\GoldLotController;
use App\Modules\GoldPos\Http\Controllers\GoldPawnController;
use App\Modules\GoldPos\Http\Controllers\GoldRateController;
use App\Modules\GoldPos\Http\Controllers\GoldReportController;
use App\Modules\GoldPos\Http\Controllers\GoldStockController;
use App\Modules\GoldPos\Http\Controllers\GoldTicketController;
use App\Modules\GrabIT\Http\Controllers\GrabController;
use App\Modules\GrabIT\Http\Controllers\LinkController;
use App\Modules\GrabIT\Http\Controllers\MetaController;
use App\Modules\GrabIT\Http\Controllers\PrefController;
use App\Modules\GrabIT\Http\Controllers\SearchController;
use App\Modules\GrabIT\Http\Controllers\ThumbController;
use App\Modules\GrabIT\Http\Middleware\EnsureGrabitEnabled;
use App\Modules\GuestRequests\Http\Controllers\GuestRequestController;
use App\Modules\HelpCenter\Http\Controllers\ArticleController;
use App\Modules\HelpCenter\Http\Controllers\CategoryController;
use App\Modules\HelpCenter\Http\Controllers\DashboardController as HelpCenterDashboardController;
use App\Modules\HelpCenter\Http\Controllers\HelpPortalController;
use App\Modules\HireMe\Http\Controllers\HireAdminController;
use App\Modules\HireMe\Http\Controllers\HireBidController;
use App\Modules\HireMe\Http\Controllers\HireEarningsController;
use App\Modules\HireMe\Http\Controllers\HireInvoiceController;
use App\Modules\HireMe\Http\Controllers\HireOfferController;
use App\Modules\HireMe\Http\Controllers\HireProfileController;
use App\Modules\HireMe\Http\Controllers\HireRequestController;
use App\Modules\HireMe\Http\Controllers\HireReviewController;
use App\Modules\HireMe\Http\Controllers\HireSessionController;
use App\Modules\Integrations\Http\Controllers\HealthController;
use App\Modules\Integrations\Push\Http\Controllers\DeviceTokenController;
use App\Modules\Integrations\Push\Http\Controllers\WebPushSubscriptionController;
use App\Modules\Invoices\Http\Controllers\InvoiceController;
use App\Modules\Jobs\Http\Controllers\GigController;
use App\Modules\Jobs\Http\Controllers\JobApplicationController;
use App\Modules\Jobs\Http\Controllers\JobCandidateController;
use App\Modules\Jobs\Http\Controllers\JobCompanyController;
use App\Modules\Jobs\Http\Controllers\JobDiscoveryController;
use App\Modules\Jobs\Http\Controllers\JobPipelineController;
use App\Modules\Jobs\Http\Controllers\JobPostingController;
use App\Modules\Jobs\Http\Controllers\JobShareController;
use App\Modules\Jobs\Http\Controllers\JobTeamController;
use App\Modules\Jobs\Http\Controllers\TeamEngagementController;
use App\Modules\Learning\Http\Controllers\CertificateController;
use App\Modules\Learning\Http\Controllers\CourseController;
use App\Modules\Learning\Http\Controllers\EnrollmentController;
use App\Modules\Learning\Http\Controllers\InstructorController;
use App\Modules\Learning\Http\Controllers\InstructorCurriculumController;
use App\Modules\Legal\Http\Controllers\LegalController;
use App\Modules\Legal\Http\Middleware\EnsureLegalEnabled;
use App\Modules\Live\Http\Controllers\LiveHubController;
use App\Modules\Live\Http\Middleware\EnsureLiveHubEnabled;
use App\Modules\LostFound\Http\Controllers\AdminLostFoundController;
use App\Modules\LostFound\Http\Controllers\LostFoundController;
use App\Modules\LostFound\Http\Middleware\EnsureLostFoundEnabled;
use App\Modules\Marketplace\Http\Controllers\MarketplaceListingController;
use App\Modules\Marketplace\Http\Controllers\MarketplaceOfferController;
use App\Modules\MarketPrices\Http\Controllers\MarketPriceAlertController;
use App\Modules\MarketPrices\Http\Controllers\MarketPriceController;
use App\Modules\MarketPrices\Http\Controllers\MarketPriceReportController;
use App\Modules\MarketPrices\Http\Controllers\MarketPriceWatchController;
use App\Modules\MarketPrices\Http\Controllers\PriceScanController;
use App\Modules\MarketPrices\Http\Middleware\EnsureMarketPricesEnabled;
use App\Modules\Markets\Http\Controllers\MarketController;
use App\Modules\Meetup\Http\Controllers\MeetupAdminController;
use App\Modules\Meetup\Http\Controllers\MeetupDiscoverController;
use App\Modules\Meetup\Http\Controllers\MeetupEventController;
use App\Modules\Meetup\Http\Controllers\MeetupGroupController;
use App\Modules\Meetup\Http\Controllers\MeetupPostController;
use App\Modules\Meetup\Http\Middleware\EnsureMeetupEnabled;
use App\Modules\Mate\Http\Controllers\MateAvatarController;
use App\Modules\Mate\Http\Controllers\MateDeskController;
use App\Modules\Mate\Http\Controllers\MateFeedController;
use App\Modules\Mate\Http\Controllers\MateGiftController;
use App\Modules\Mate\Http\Controllers\MateRoomController;
use App\Modules\Mate\Http\Controllers\MateSoulController;
use App\Modules\Mate\Http\Controllers\MateVoiceController;
use App\Modules\Mate\Http\Controllers\MateWalletController;
use App\Modules\Mate\Http\Middleware\EnsureMateEnabled;
use App\Modules\Memberships\Http\Controllers\MembershipController;
use App\Modules\Mindfulness\Http\Controllers\ArticleEngagementController;
use App\Modules\Mindfulness\Http\Controllers\DhammaAiController;
use App\Modules\Mindfulness\Http\Controllers\MeditationSessionController;
use App\Modules\Mindfulness\Http\Controllers\MindfulnessContributionController;
use App\Modules\Mindfulness\Http\Controllers\MindfulnessController;
use App\Modules\Mindfulness\Http\Controllers\MindfulnessMediaController;
use App\Modules\Mindfulness\Http\Controllers\MonkQuestionController;
use App\Modules\Mindfulness\Http\Controllers\PadedSessionController;
use App\Modules\Mingalarpar\Http\Controllers\MarketAdminController;
use App\Modules\Mingalarpar\Http\Controllers\MarketCatalogController;
use App\Modules\Mingalarpar\Http\Controllers\MarketFavoriteController;
use App\Modules\Mingalarpar\Http\Controllers\MarketMerchantController;
use App\Modules\Mingalarpar\Http\Controllers\MarketOfferController;
use App\Modules\Mingalarpar\Http\Controllers\MarketRedemptionController;
use App\Modules\Mingalarpar\Http\Controllers\MarketSavingsController;
use App\Modules\Mingalarpar\Http\Controllers\MarketWalletController;
use App\Modules\Mingalarpar\Http\Controllers\MingalarparAdminController;
use App\Modules\Mingalarpar\Http\Controllers\MingalarparController;
use App\Modules\Mingalarpar\Http\Controllers\MingalarparPartnerController;
use App\Modules\Mingalarpar\Http\Middleware\EnsureMarketEnabled;
use App\Modules\MiniApps\Http\Controllers\AreaController;
use App\Modules\MiniApps\Http\Controllers\BusinessController;
use App\Modules\MiniApps\Http\Controllers\BusinessReviewController;
use App\Modules\MiniApps\Http\Controllers\BusJourneyController;
use App\Modules\MiniApps\Http\Controllers\BusRouteController;
use App\Modules\MiniApps\Http\Controllers\MiniAppController;
use App\Modules\MiniApps\Http\Controllers\MiniAppPlatformController;
use App\Modules\MiniApps\Http\Controllers\MiniAppReleaseController;
use App\Modules\MiniApps\Http\Controllers\NearbyController;
use App\Modules\MiniApps\Http\Controllers\PromotionController;
use App\Modules\Moments\Http\Controllers\MomentController;
use App\Modules\Moments\Http\Controllers\MomentInteractionController;
use App\Modules\MusicPlayer\Http\Controllers\MusicLibraryController;
use App\Modules\MusicPlayer\Http\Controllers\MusicPlaylistController;
use App\Modules\Notifications\Http\Controllers\NotificationController;
use App\Modules\Payments\Http\Controllers\AdminSettlementController;
use App\Modules\Payments\Http\Controllers\PaymentMethodController;
use App\Modules\Payments\Http\Controllers\SettlementController;
use App\Modules\Payments\Http\Controllers\WaveCallbackController;
use App\Modules\Payments\Http\Controllers\WebhookController;
use App\Modules\People\Http\Controllers\PeopleController;
use App\Modules\PointBid\Http\Controllers\PointBidAdminController;
use App\Modules\PointBid\Http\Controllers\PointBidAuctionController;
use App\Modules\PointBid\Http\Controllers\PointBidDisputeController;
use App\Modules\PointBid\Http\Controllers\PointBidGamificationController;
use App\Modules\PointBid\Http\Controllers\PointBidMetaController;
use App\Modules\PointBid\Http\Controllers\PointBidOfferController;
use App\Modules\PointBid\Http\Controllers\PointBidPredictionController;
use App\Modules\PointBid\Http\Controllers\PointBidReviewController;
use App\Modules\PointBid\Http\Controllers\PointBidSellerController;
use App\Modules\PointBid\Http\Controllers\PointBidTransactionController;
use App\Modules\PublicServices\Http\Controllers\PublicServiceController;
use App\Modules\Reports\Http\Controllers\ReportController;
use App\Modules\Savings\Http\Controllers\SavingsController;
use App\Modules\Settings\Http\Controllers\ClientConfigController;
use App\Modules\Shared\Http\Middleware\ResolveOptionalViewer;
use App\Modules\Shop\Http\Controllers\AdminReturnController;
use App\Modules\Shop\Http\Controllers\ArtistStudioController;
use App\Modules\Shop\Http\Controllers\BusinessShopController;
use App\Modules\Shop\Http\Controllers\CartController;
use App\Modules\Shop\Http\Controllers\CatalogController;
use App\Modules\Shop\Http\Controllers\ContributorBookController;
use App\Modules\Shop\Http\Controllers\EbookLibraryController;
use App\Modules\Shop\Http\Controllers\MusicController;
use App\Modules\Shop\Http\Controllers\MyReviewController;
use App\Modules\Shop\Http\Controllers\OrderController;
use App\Modules\Shop\Http\Controllers\OrderTrackingController;
use App\Modules\Shop\Http\Controllers\ResellerController;
use App\Modules\Shop\Http\Controllers\RestaurantController;
use App\Modules\Shop\Http\Controllers\ReturnController;
use App\Modules\Shop\Http\Controllers\ReviewController;
use App\Modules\Shop\Http\Controllers\ReviewInteractionController;
use App\Modules\Shop\Http\Controllers\ShopAccountController;
use App\Modules\Shop\Http\Controllers\ShopFollowController;
use App\Modules\Shop\Http\Controllers\ShopHomeController;
use App\Modules\Shop\Http\Controllers\ShopPromotionController;
use App\Modules\Shop\Http\Controllers\ShopRecommendationController;
use App\Modules\Shop\Http\Controllers\VendorAnalyticsController;
use App\Modules\Shop\Http\Controllers\VendorController;
use App\Modules\Shop\Http\Controllers\VendorCouponController;
use App\Modules\Shop\Http\Controllers\VendorInventoryController;
use App\Modules\Shop\Http\Controllers\VendorMenuCategoryController;
use App\Modules\Shop\Http\Controllers\VendorOrderController;
use App\Modules\Shop\Http\Controllers\VendorProductController;
use App\Modules\Shop\Http\Controllers\VendorProductOptionController;
use App\Modules\Shop\Http\Controllers\VendorResellerController;
use App\Modules\Shop\Http\Controllers\VendorRestaurantController;
use App\Modules\Shop\Http\Controllers\VendorReturnController;
use App\Modules\Shop\Http\Controllers\VendorRoyaltyController;
use App\Modules\Shop\Http\Controllers\WishlistController;
use App\Modules\Shorts\Http\Controllers\ShortController;
use App\Modules\Shorts\Http\Controllers\ShortEarningController;
use App\Modules\Shorts\Http\Controllers\ShortInteractionController;
use App\Modules\Shorts\Http\Middleware\EnsureShortsEnabled;
use App\Modules\Subscriptions\Http\Controllers\SuiteBillingController;
use App\Modules\Suite\Http\Controllers\ActivityFeedController;
use App\Modules\Suite\Http\Controllers\AttachmentController;
use App\Modules\Suite\Http\Controllers\AutomationController;
use App\Modules\Suite\Http\Controllers\CustomFieldController;
use App\Modules\Suite\Http\Controllers\ReportController as SuiteReportController;
use App\Modules\Suite\Http\Controllers\SuiteAppController;
use App\Modules\Suite\Http\Controllers\SuiteController;
use App\Modules\Suite\Http\Controllers\SuitePortalController;
use App\Modules\Suite\Http\Controllers\TagController as SuiteTagController;
use App\Modules\Suite\Http\Controllers\ViewController;
use App\Modules\Taxi\Http\Controllers\TaxiAdminController;
use App\Modules\Taxi\Http\Controllers\TaxiAdminPromotionController;
use App\Modules\Taxi\Http\Controllers\TaxiAdminSafetyController;
use App\Modules\Taxi\Http\Controllers\TaxiController;
use App\Modules\Taxi\Http\Controllers\TaxiDriverController;
use App\Modules\Taxi\Http\Controllers\TaxiInsightsController;
use App\Modules\Taxi\Http\Controllers\TaxiInvoiceController;
use App\Modules\Taxi\Http\Controllers\TaxiIssueController;
use App\Modules\Taxi\Http\Controllers\TaxiPromotionController;
use App\Modules\Taxi\Http\Controllers\TaxiSafetyController;
use App\Modules\Taxi\Http\Middleware\EnsureTaxiEnabled;
use App\Modules\Tours\Http\Controllers\TourBookingController;
use App\Modules\Tours\Http\Controllers\TourCatalogController;
use App\Modules\Tours\Http\Middleware\EnsureToursEnabled;
use App\Modules\Trade\Http\Controllers\TradeAnalyticsController;
use App\Modules\Trade\Http\Controllers\TradeCatalogController;
use App\Modules\Trade\Http\Controllers\TradeContractController;
use App\Modules\Trade\Http\Controllers\TradeController;
use App\Modules\Trade\Http\Controllers\TradeDashboardController;
use App\Modules\Trade\Http\Controllers\TradeDisputeController;
use App\Modules\Trade\Http\Controllers\TradeESignatureController;
use App\Modules\Trade\Http\Controllers\TradeFavoriteController;
use App\Modules\Trade\Http\Controllers\TradeFxController;
use App\Modules\Trade\Http\Controllers\TradeG2gAgreementController;
use App\Modules\Trade\Http\Controllers\TradeInquiryController;
use App\Modules\Trade\Http\Controllers\TradeInspectionController;
use App\Modules\Trade\Http\Controllers\TradeLeadController;
use App\Modules\Trade\Http\Controllers\TradeNegotiationController;
use App\Modules\Trade\Http\Controllers\TradeOrderController;
use App\Modules\Trade\Http\Controllers\TradeOrganizationController;
use App\Modules\Trade\Http\Controllers\TradeProductController;
use App\Modules\Trade\Http\Controllers\TradeQuoteController;
use App\Modules\Trade\Http\Controllers\TradeRecommendationController;
use App\Modules\Trade\Http\Controllers\TradeReviewController;
use App\Modules\Trade\Http\Controllers\TradeRfqController;
use App\Modules\Trade\Http\Controllers\TradeSampleController;
use App\Modules\Trade\Http\Controllers\TradeSearchController;
use App\Modules\Trade\Http\Controllers\TradeShipmentController;
use App\Modules\Trade\Http\Controllers\TradeTenderAwardController;
use App\Modules\Trade\Http\Controllers\TradeTenderBidController;
use App\Modules\Trade\Http\Controllers\TradeTenderController;
use App\Modules\Trade\Http\Controllers\TradeTenderEvaluationController;
use App\Modules\TripAlerts\Http\Controllers\TripAlertController;
use App\Modules\TripAlerts\Http\Middleware\EnsureTripAlertsEnabled;
use App\Modules\Users\Http\Controllers\AccountController;
use App\Modules\Users\Http\Controllers\AddressController;
use App\Modules\Users\Http\Controllers\AvatarController;
use App\Modules\Users\Http\Controllers\BlockController;
use App\Modules\Users\Http\Controllers\MeController;
use App\Modules\Users\Http\Controllers\SessionController;
use App\Modules\Users\Http\Controllers\UserProfileController;
use App\Modules\Users\Http\Controllers\UserSearchController;
use App\Modules\Users\Http\Middleware\TouchLastSeen;
use App\Modules\Voice\Http\Controllers\VoicePreferencesController;
use App\Modules\Voice\Http\Controllers\VoiceRecordingController;
use App\Modules\Vpn\Http\Controllers\VpnServerController;
use App\Modules\Vpn\Http\Middleware\EnsureVpnEnabled;
use App\Modules\Wallet\Http\Controllers\CurrencyController;
use App\Modules\Wallet\Http\Controllers\RedPacketController;
use App\Modules\Wallet\Http\Controllers\WalletController;
use App\Modules\Wallet\Http\Controllers\WalletSecurityController;
use App\Modules\Wallet\Http\Controllers\WalletTransferController;
use App\Modules\Weather\Http\Controllers\WeatherController;
use App\Modules\Wellness\Http\Controllers\WellnessAppointmentController;
use App\Modules\Wellness\Http\Controllers\WellnessCatalogController;
use App\Modules\Wellness\Http\Middleware\EnsureWellnessEnabled;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'service' => config('app.name'),
        'version' => 'v1',
        'status' => 'ok',
        'health' => url('/api/v1/health'),
        'time' => now()->toIso8601String(),
    ]);
})->middleware('throttle:api');

Route::get('health', HealthController::class)->middleware('throttle:api');

Route::prefix('auth')->group(function () {
    Route::get('config', [ClientConfigController::class, 'authConfig'])->middleware('throttle:api');
    Route::post('otp/request', [AuthController::class, 'requestOtp'])->middleware('throttle:otp-request');
    Route::post('otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
    Route::post('email-otp/request', [AuthController::class, 'requestEmailOtp'])->middleware('throttle:otp-request');
    Route::post('email-otp/verify', [AuthController::class, 'verifyEmailOtp'])->middleware('throttle:otp-verify');
    Route::post('firebase/verify', [AuthController::class, 'verifyFirebase'])->middleware('throttle:otp-verify');

    // Pre-provisioned accounts sign in with a PIN — no SMS round-trip, so this
    // works on a LAN with no internet at all. The PIN is set while online (or
    // seeded by the account's admin).
    Route::post('pin/login', [AuthController::class, 'loginWithPin'])->middleware('throttle:pin-login');
    Route::post('pin', [AuthController::class, 'setPin'])->middleware(['auth:sanctum', 'token.ability:mobile', RejectBannedUsers::class, 'throttle:user-api']);
    Route::delete('pin', [AuthController::class, 'removePin'])->middleware(['auth:sanctum', 'token.ability:mobile', RejectBannedUsers::class, 'throttle:user-api']);
});

// Refresh tokens are a distinct ability: an access token cannot mint new
// sessions, and a refresh token cannot call any other mobile endpoint.
Route::post('auth/refresh', [AuthController::class, 'refresh'])
    ->middleware(['auth:sanctum', 'token.ability:refresh', RejectBannedUsers::class, TouchLastSeen::class, 'throttle:auth-refresh']);

// Logout accepts either token so a client whose access token already expired
// can still revoke the whole session with its refresh token.
Route::post('auth/logout', [AuthController::class, 'logout'])
    ->middleware(['auth:sanctum', 'token.ability:mobile,refresh', RejectBannedUsers::class, 'throttle:user-api']);

Route::post('devices/install', [DeviceController::class, 'install'])->middleware('throttle:api');
Route::post('devices/uninstall', [DeviceController::class, 'uninstall'])->middleware('throttle:api');

// Public disaster report for the Natural Disasters & Alerts mini app (no personal data).
Route::get('weather', [WeatherController::class, 'show'])
    ->middleware(['throttle:catalog-read', 'cache.public:120']);

// Flight Radar: areas, reference fields and the day's lookup allowance.
Route::prefix('flight-radar')->middleware(['throttle:catalog-read', EnsureFlightRadarEnabled::class])->group(function () {
    Route::get('meta', [FlightRadarController::class, 'meta'])
        ->middleware('cache.public:300');
    // One shared snapshot per area; the short cache is what keeps the upstream
    // quota intact when many clients open the screen at once.
    Route::get('/', [FlightRadarController::class, 'show'])
        ->middleware('cache.public:60');
});

// Public Services mini app: service guides and office directory (reference data).
Route::prefix('public-services')->middleware(['throttle:catalog-read', 'cache.public:600'])->group(function () {
    Route::get('meta', [PublicServiceController::class, 'meta']);
    Route::get('/', [PublicServiceController::class, 'index']);
    Route::get('offices', [PublicServiceController::class, 'offices']);
    Route::get('{slug}', [PublicServiceController::class, 'show'])
        ->where('slug', '[a-z0-9-]+');
});

// Mindfulness media is free Dhamma content served without a bearer token so
// <audio>/<video>/PDF elements can load it directly. Unpublished items 404.
Route::prefix('mindfulness')->middleware('throttle:api')->group(function () {
    Route::get('items/{item}/media', [MindfulnessMediaController::class, 'media'])->whereNumber('item');
    Route::get('items/{item}/cover', [MindfulnessMediaController::class, 'cover'])->whereNumber('item');
    Route::get('items/{item}/comments', [ArticleEngagementController::class, 'comments'])->whereNumber('item');
});

// Markets: country/city directory and the market this request resolved to.
Route::get('markets', [MarketController::class, 'index'])
    ->middleware(['throttle:catalog-read', 'cache.public:600']);
Route::get('market', [MarketController::class, 'current'])
    ->middleware(['throttle:catalog-read', 'cache.public:600']);

// Daily market prices (banana, cigarettes, snacks, fuel, gold, …). Public
// reference data; a bearer token only personalises saved price alerts.
Route::prefix('prices')->middleware(['throttle:catalog-read', 'cache.public:60', EnsureMarketPricesEnabled::class])->group(function () {
    Route::get('meta', [MarketPriceController::class, 'meta']);
    Route::get('items', [MarketPriceController::class, 'index']);
    Route::get('items/{item}/history', [MarketPriceController::class, 'history'])
        ->where('item', '[a-z0-9-]+');
    Route::get('items/{item}', [MarketPriceController::class, 'show'])
        ->where('item', '[a-z0-9-]+');
    Route::get('nearby', [MarketPriceController::class, 'nearby']);
});

// Currency registry is reference data (codes, symbols, minor units) for clients.
Route::get('currencies', [CurrencyController::class, 'index'])
    ->middleware(['throttle:catalog-read', 'cache.public:600']);
Route::get('currencies/rates', [CurrencyController::class, 'rates'])
    ->middleware(['throttle:catalog-read', 'cache.public:300']);

// Campaign browsing is public so the app can show the donation feed before login.
Route::get('donation-campaigns', [DonationCampaignController::class, 'index'])
    ->middleware(['throttle:catalog-read', 'cache.public:60']);
Route::get('donation-campaigns/{campaign}', [DonationCampaignController::class, 'show'])
    ->whereNumber('campaign')
    ->middleware(['throttle:catalog-read', 'cache.public:60']);
Route::get('donation-campaigns/{campaign}/updates', [DonationCampaignController::class, 'updates'])
    ->whereNumber('campaign')
    ->middleware(['throttle:catalog-read', 'cache.public:60']);
Route::get('donation-campaigns/{campaign}/leaderboard', [DonationCampaignController::class, 'leaderboard'])
    ->whereNumber('campaign')
    ->middleware(['throttle:catalog-read', 'cache.public:60']);

// Stays and event ticketing browse without login; booking requires a token.
Route::prefix('stays')->middleware(['throttle:booking-search', 'cache.public:120', EnsureBookingsEnabled::class])->group(function () {
    Route::get('meta', [StayCatalogController::class, 'meta']);
    Route::get('properties', [StayCatalogController::class, 'index']);
    Route::get('properties/{property:slug}', [StayCatalogController::class, 'show'])
        ->where('property', '[a-z0-9-]+');
    Route::get('properties/{property:slug}/availability', [StayCatalogController::class, 'availability'])
        ->where('property', '[a-z0-9-]+');
    Route::post('properties/{property:slug}/quote', [StayCatalogController::class, 'quote'])
        ->where('property', '[a-z0-9-]+');
});

Route::prefix('events')->middleware(['throttle:booking-search', 'cache.public:120', EnsureTicketsEnabled::class])->group(function () {
    Route::get('meta', [EventCatalogController::class, 'meta']);
    Route::get('/', [EventCatalogController::class, 'index']);
    Route::get('{event:slug}', [EventCatalogController::class, 'show'])
        ->where('event', '[a-z0-9-]+');
    Route::get('{event:slug}/tickets', [EventCatalogController::class, 'tickets'])
        ->where('event', '[a-z0-9-]+');
    Route::post('{event:slug}/quote', [EventCatalogController::class, 'quote'])
        ->where('event', '[a-z0-9-]+');
});

// A simulcast needs no ticketing to be watched, so the live door is mounted apart
// from the sales one: switching ticketing off must not black out a broadcast night.
// Never response-cached — the answer is per-viewer, and a shared cache entry would
// hand one member's playback address to a viewer who has not paid for it.
Route::prefix('events')->middleware(['throttle:booking-search', EnsureLiveEnabled::class])->group(function () {
    Route::get('{event:slug}/live', [EventLiveController::class, 'show'])
        ->where('event', '[a-z0-9-]+');
});

// The shortlist and the running tally are the part of an award show anybody may
// watch, so they are public and cacheable. Only the sealed envelope is not.
Route::prefix('awards')->middleware(['throttle:booking-search', 'cache.public:120', EnsureAwardsEnabled::class])->group(function () {
    Route::get('meta', [AwardCatalogController::class, 'meta']);
    Route::get('/', [AwardCatalogController::class, 'index']);
    Route::get('categories/{category}', [AwardCatalogController::class, 'category'])
        ->whereNumber('category');
    // The archive only ever holds ceremonies whose envelopes are already open, so the
    // catalogue cache cannot spoil anything here. It must stay above the slug route,
    // which would otherwise read "hall" as a ceremony slug.
    Route::get('hall', [AwardFeedController::class, 'hall']);
    Route::get('{edition:slug}', [AwardCatalogController::class, 'show'])
        ->where('edition', '[a-z0-9-]+');
});

// Standings answer differently for a sealed and an open envelope, so they sit outside
// the cached catalogue block: a result that leaks from a stale cache is a spoiled show.
// The envelope wall and a nominee's own page carry the same winner flag, so neither
// is cacheable either, and both read id or slug the way a deep link sends it.
Route::prefix('awards')->middleware(['throttle:booking-search', EnsureAwardsEnabled::class])->group(function () {
    Route::get('categories/{category}/standings', [AwardCatalogController::class, 'standings'])
        ->whereNumber('category');
    // A certificate check is a read about one credential, not about the member asking, so
    // it stays public and unthrottled-by-identity — but never cached, or a revoked code
    // would keep passing for the length of a page cache.
    Route::get('certificates/{code}', [AwardApplicationController::class, 'verify'])
        ->where('code', '[A-Za-z0-9\-]+')
        ->middleware('throttle:media');
    Route::get('nominees/{nominee}', [AwardFeedController::class, 'nominee'])
        ->whereNumber('nominee');
    Route::get('{edition:slug}/results', [AwardFeedController::class, 'results'])
        ->where('edition', '[a-z0-9-]+');
});

// A fixture list is what the broadcaster advertises, so the running order is public
// and cacheable. What one viewer may press play on is not: the match page and the
// watch ping read a bearer token only to decide the door, and are never cached, or a
// members-only simulcast's feed address would be served to the next caller.
Route::prefix('live')->middleware(['throttle:catalog-read', 'cache.public:60', EnsureLiveHubEnabled::class])->group(function () {
    Route::get('/', [LiveHubController::class, 'index']);
});

Route::prefix('live')->middleware(['throttle:catalog-read', ResolveOptionalViewer::class, EnsureLiveHubEnabled::class])->group(function () {
    Route::get('{match:slug}', [LiveHubController::class, 'show'])
        ->where('match', '[a-z0-9-]+');
    Route::post('{match:slug}/watch', [LiveHubController::class, 'watch'])
        ->where('match', '[a-z0-9-]+')
        ->middleware('throttle:live-watch');
});

// Shorts browsing is public — a clip is how a creator is found — but its audience rule
// is enforced on the bytes as well, so the media route resolves the optional viewer
// instead of handing out a URL that outlives a follow.
Route::prefix('shorts')->middleware(['throttle:catalog-read', ResolveOptionalViewer::class, EnsureShortsEnabled::class])->group(function () {
    Route::get('/', [ShortController::class, 'feed']);
    Route::get('creators/{creator}', [ShortController::class, 'creator'])
        ->whereNumber('creator');
    Route::get('{short}', [ShortController::class, 'show'])
        ->whereNumber('short');
    Route::get('{short}/comments', [ShortInteractionController::class, 'comments'])
        ->whereNumber('short');
    Route::get('media/{short}', [ShortController::class, 'media'])
        ->whereNumber('short');
    Route::post('{short}/view', [ShortController::class, 'view'])
        ->whereNumber('short')
        ->middleware('throttle:shorts-views');
});

// The games shelf is the makers' own advertising copy, so it is readable without a
// token — but it is never response-cached, because a member's shelf also carries what
// they last opened and what they have waiting on the review desk. Opening a game writes
// a play row and hands back the maker's address, so it is the least cacheable call here.
// Filing a score claim needs a signed-in member and is mounted in the authed group.
Route::prefix('games')->middleware(['throttle:catalog-read', ResolveOptionalViewer::class, EnsureGamesEnabled::class])->group(function () {
    Route::get('/', [GamesHubController::class, 'index']);
    Route::get('{game:slug}/leaderboard', [GamesHubController::class, 'leaderboard'])
        ->where('game', '[a-z0-9-]+');
    Route::get('{game:slug}', [GamesHubController::class, 'show'])
        ->where('game', '[a-z0-9-]+');
    Route::post('{game:slug}/play', [GamesHubController::class, 'play'])
        ->where('game', '[a-z0-9-]+')
        ->middleware('throttle:games-play');
});

// Dining reservations, cinema showtimes, tours and wellness appointments are
// browsable without a token; creating a booking requires authentication.
Route::prefix('dining')->middleware(['throttle:booking-search', 'cache.public:120', EnsureDiningEnabled::class])->group(function () {
    Route::get('meta', [DiningCatalogController::class, 'meta']);
    Route::get('venues', [DiningCatalogController::class, 'index']);
    Route::get('venues/{venue:slug}', [DiningCatalogController::class, 'show'])
        ->where('venue', '[a-z0-9-]+');
    Route::get('venues/{venue:slug}/availability', [DiningCatalogController::class, 'availability'])
        ->where('venue', '[a-z0-9-]+');
    Route::post('venues/{venue:slug}/quote', [DiningCatalogController::class, 'quote'])
        ->where('venue', '[a-z0-9-]+');
});

Route::prefix('cinema')->middleware(['throttle:booking-search', 'cache.public:60', EnsureCinemaEnabled::class])->group(function () {
    Route::get('meta', [CinemaCatalogController::class, 'meta']);
    Route::get('venues', [CinemaCatalogController::class, 'venues']);
    Route::get('venues/{venue:slug}', [CinemaCatalogController::class, 'venue'])
        ->where('venue', '[a-z0-9-]+');
    Route::get('movies', [CinemaCatalogController::class, 'index']);
    Route::get('movies/{movie:slug}', [CinemaCatalogController::class, 'show'])
        ->where('movie', '[a-z0-9-]+');
    Route::get('movies/{movie:slug}/showtimes', [CinemaCatalogController::class, 'showtimes'])
        ->where('movie', '[a-z0-9-]+');
    Route::get('showtimes/{showtime}/seats', [CinemaCatalogController::class, 'seatMap'])
        ->whereNumber('showtime');
    Route::post('movies/{movie:slug}/quote', [CinemaCatalogController::class, 'quote'])
        ->where('movie', '[a-z0-9-]+');
});

Route::prefix('tours')->middleware(['throttle:booking-search', 'cache.public:300', EnsureToursEnabled::class])->group(function () {
    Route::get('meta', [TourCatalogController::class, 'meta']);
    Route::get('/', [TourCatalogController::class, 'index']);
    Route::get('{tour:slug}', [TourCatalogController::class, 'show'])
        ->where('tour', '[a-z0-9-]+');
    Route::get('{tour:slug}/departures', [TourCatalogController::class, 'departures'])
        ->where('tour', '[a-z0-9-]+');
    Route::post('{tour:slug}/quote', [TourCatalogController::class, 'quote'])
        ->where('tour', '[a-z0-9-]+');
});

Route::prefix('wellness')->middleware(['throttle:booking-search', 'cache.public:300', EnsureWellnessEnabled::class])->group(function () {
    Route::get('meta', [WellnessCatalogController::class, 'meta']);
    Route::get('venues', [WellnessCatalogController::class, 'index']);
    Route::get('venues/{venue:slug}', [WellnessCatalogController::class, 'show'])
        ->where('venue', '[a-z0-9-]+');
    Route::get('venues/{venue:slug}/availability', [WellnessCatalogController::class, 'availability'])
        ->where('venue', '[a-z0-9-]+');
    Route::post('venues/{venue:slug}/quote', [WellnessCatalogController::class, 'quote'])
        ->where('venue', '[a-z0-9-]+');
});

// Public job-share preview for deep links. Only the posting preview and the
// sharer's public display name are returned.
Route::get('job-shares/{token}', [JobShareController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{20,40}')
    ->middleware(['throttle:api', 'cache.public:30']);

// Public reseller-link preview so a shared post can show the product and count
// the visit. Returns only what a buyer would see on the product page.
Route::get('reseller/links/{link}', [ResellerController::class, 'track'])
    ->where('link', '[A-Za-z0-9]{20,40}')
    ->middleware('throttle:api');

// Provider callbacks are authenticated by a signed payload, never by a user token.
Route::post('payments/wave/callback', WaveCallbackController::class)
    ->middleware('throttle:api');

// Generic inbound webhook: the provider is resolved from the path and the
// payload signature is verified by that provider's adapter. Idempotent.
Route::post('webhooks/{provider}', WebhookController::class)
    ->where('provider', '[a-z0-9_]+')
    ->middleware('throttle:api');

// Mingalarpar marketplace browsing is public; a bearer token only personalises the response.
Route::prefix('mingalarpar/market')->middleware(['throttle:catalog-read', 'cache.public:120', EnsureMarketEnabled::class])->group(function () {
    Route::get('home', [MarketCatalogController::class, 'home']);
    Route::get('categories', [MarketCatalogController::class, 'categories']);
    Route::get('categories/{slug}', [MarketCatalogController::class, 'category']);
    Route::get('categories/{slug}/offers', [MarketCatalogController::class, 'categoryOffers']);
    Route::get('offers', [MarketCatalogController::class, 'offers']);
    Route::get('offers/{slug}', [MarketCatalogController::class, 'offer']);
    Route::get('merchants', [MarketCatalogController::class, 'merchants']);
    Route::get('merchants/{slug}', [MarketCatalogController::class, 'merchant']);
    Route::get('merchants/{slug}/offers', [MarketCatalogController::class, 'merchantOffers']);
    Route::get('merchants/{slug}/locations', [MarketCatalogController::class, 'merchantLocations']);
    Route::get('promotions', [MarketCatalogController::class, 'promotions']);
    Route::get('search', [MarketCatalogController::class, 'search']);
    Route::get('search/suggestions', [MarketCatalogController::class, 'suggestions']);
});

// The e-book shelf is browsable without a token — a cover and a price are how a bookshop
// advertises — but nothing here is response-cached: the same URL answers differently for a
// member, because every card carries whether they own it, owe it back, or got to page 88.
// Writing anything (borrowing, marks, downloads) is mounted in the authenticated group.
Route::prefix('ebooks')->middleware(['throttle:catalog-read', ResolveOptionalViewer::class, EnsureEBooksEnabled::class])->group(function () {
    Route::get('home', [EBookStoreController::class, 'home']);
    Route::get('search', [EBookStoreController::class, 'browse']);
    Route::get('free-day', [EBookStoreController::class, 'freeDay']);
    Route::get('authors', [EBookStoreController::class, 'authors']);
    Route::get('authors/{author}', [EBookStoreController::class, 'author'])->where('author', '[^/]+');
    Route::get('rental-plans', [EBookRentalController::class, 'plans']);
    Route::get('print', [EBookPrintController::class, 'rail']);
    Route::get('series', [EBookSeriesController::class, 'index']);
    Route::get('series/{series}', [EBookSeriesController::class, 'show'])->whereNumber('series');
    Route::get('series/{series}/episodes', [EBookSeriesController::class, 'show'])->whereNumber('series');
    Route::get('episodes/{episode}', [EBookSeriesController::class, 'episode'])->whereNumber('episode');
    // Kept last of the single-segment paths so a word like `shelf` still reaches its own route.
    Route::get('{product}', [EBookStoreController::class, 'show'])->whereNumber('product');
    Route::get('{product}/open', [EBookStoreController::class, 'open'])->whereNumber('product');
    Route::get('{product}/print', [EBookPrintController::class, 'show'])->whereNumber('product');
    Route::get('{product}/series', [EBookSeriesController::class, 'forProduct'])->whereNumber('product');
    Route::get('{product}/rental-quote', [EBookRentalController::class, 'quote'])->whereNumber('product');
});

Route::prefix('trade')->middleware(['throttle:api'])->group(function () {
    Route::post('esign/callback', [TradeESignatureController::class, 'callback']);
});

Route::get('taxi/share/{token}', [TaxiSafetyController::class, 'publicShare'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:api', EnsureTaxiEnabled::class]);

Route::get('taxi/invoices/{token}', [TaxiInvoiceController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:api', EnsureTaxiEnabled::class]);

Route::get('taxi/invoices/{token}/pdf', [TaxiInvoiceController::class, 'pdf'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware(['throttle:api', EnsureTaxiEnabled::class]);

// A frame has to load in an image tag, which carries no bearer token, so the
// unguessable token written at resolve time is the whole credential.
Route::get('grabit/thumb/{token}', [ThumbController::class, 'show'])
    ->where('token', '[0-9a-f]{32}')
    ->middleware(['throttle:grabit-thumbs', EnsureGrabitEnabled::class]);

Route::middleware(['auth:sanctum', 'token.ability:mobile', RejectBannedUsers::class, TouchLastSeen::class, 'throttle:user-api'])->group(function () {
    Route::get('app/config', ClientConfigController::class);

    Route::get('me', [MeController::class, 'show']);
    Route::patch('me', [MeController::class, 'update']);
    Route::post('me/avatar', [AvatarController::class, 'store']);
    Route::delete('me/avatar', [AvatarController::class, 'destroy']);

    Route::get('me/sessions', [SessionController::class, 'index']);
    Route::delete('me/sessions', [SessionController::class, 'destroyOthers']);
    Route::delete('me/sessions/{token}', [SessionController::class, 'destroy']);

    Route::post('account/deactivate', [AccountController::class, 'deactivate']);
    Route::delete('account', [AccountController::class, 'destroy']);

    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::get('invoices/{service}/{id}', [InvoiceController::class, 'show'])
        ->where('service', '[a-z_]+')->whereNumber('id');
    Route::get('invoices/{service}/{id}/document', [InvoiceController::class, 'document'])
        ->where('service', '[a-z_]+')->whereNumber('id');
    Route::get('invoices/{service}/{id}/pdf', [InvoiceController::class, 'pdf'])
        ->where('service', '[a-z_]+')->whereNumber('id');
    Route::post('invoices/{service}/{id}/email', [InvoiceController::class, 'email'])
        ->where('service', '[a-z_]+')->whereNumber('id')
        ->middleware('throttle:invoices-email');

    Route::get('blocks', [BlockController::class, 'index']);
    Route::post('blocks', [BlockController::class, 'store']);
    Route::delete('blocks/{user}', [BlockController::class, 'destroy']);

    // Staff attendance for the LAN deployment: punch in/out per work day,
    // read your own history; managers get the day sheet.
    Route::prefix('attendance')->group(function () {
        Route::get('today', [AttendanceController::class, 'today']);
        Route::post('check-in', [AttendanceController::class, 'checkIn']);
        Route::post('check-out', [AttendanceController::class, 'checkOut']);
        Route::get('history', [AttendanceController::class, 'history']);
        Route::get('team', [AttendanceController::class, 'team'])->middleware('admin.api');
    });

    // Guest / service request board for hotels and offices: any account raises
    // a request, staff accounts work the shared board.
    Route::prefix('guest-requests')->group(function () {
        Route::get('', [GuestRequestController::class, 'mine']);
        Route::post('', [GuestRequestController::class, 'store']);
        Route::get('board', [GuestRequestController::class, 'board'])->middleware('admin.api');
        Route::patch('{guestRequest}', [GuestRequestController::class, 'update'])->whereNumber('guestRequest');
    });

    /*
     * Meetup: interest groups, the events their organisers schedule, the seat list for each
     * one and the wall in between. Discovery reads are open to any signed-in member because
     * a public group is a shopfront; private groups answer 403 through MeetupAccess, and the
     * whole vertical 404s when the operator has not switched it on.
     */
    Route::prefix('meetup')->middleware(EnsureMeetupEnabled::class)->group(function () {
        Route::get('feed', [MeetupDiscoverController::class, 'feed']);
        Route::get('categories', [MeetupDiscoverController::class, 'categories']);
        Route::get('events', [MeetupDiscoverController::class, 'events']);
        Route::get('groups', [MeetupDiscoverController::class, 'groups']);
        Route::get('places', [MeetupDiscoverController::class, 'places']);

        Route::post('photos', [MeetupGroupController::class, 'upload'])
            ->middleware('throttle:media')->middleware('idempotent');

        Route::post('groups', [MeetupGroupController::class, 'store'])->middleware('idempotent');
        Route::get('groups/{group}', [MeetupGroupController::class, 'show']);
        Route::patch('groups/{group}', [MeetupGroupController::class, 'update']);
        Route::post('groups/{group}/archive', [MeetupGroupController::class, 'archive']);
        Route::post('groups/{group}/join', [MeetupGroupController::class, 'join'])->middleware('idempotent');
        Route::post('groups/{group}/leave', [MeetupGroupController::class, 'leave'])->middleware('idempotent');
        Route::get('groups/{group}/members', [MeetupGroupController::class, 'members']);
        Route::post('groups/{group}/invite', [MeetupGroupController::class, 'invite']);
        Route::post('groups/{group}/members/{member}/decide', [MeetupGroupController::class, 'decide'])
            ->whereNumber('member');
        Route::patch('groups/{group}/members/{member}/role', [MeetupGroupController::class, 'setRole'])
            ->whereNumber('member');
        Route::delete('groups/{group}/members/{member}', [MeetupGroupController::class, 'remove'])
            ->whereNumber('member');
        Route::post('members/{user}/message', [MeetupGroupController::class, 'message'])
            ->whereNumber('user')->middleware('idempotent');

        Route::post('events', [MeetupEventController::class, 'store'])->middleware('idempotent');
        Route::get('events/{event}', [MeetupEventController::class, 'show'])->whereNumber('event');
        Route::patch('events/{event}', [MeetupEventController::class, 'update'])->whereNumber('event');
        Route::delete('events/{event}', [MeetupEventController::class, 'destroy'])->whereNumber('event');
        Route::post('events/{event}/cancel', [MeetupEventController::class, 'cancel'])->whereNumber('event');
        Route::put('events/{event}/respond', [MeetupEventController::class, 'respond'])
            ->whereNumber('event')->middleware('idempotent');
        Route::post('events/{event}/respond', [MeetupEventController::class, 'respond'])
            ->whereNumber('event')->middleware('idempotent');
        Route::put('events/{event}/save', [MeetupEventController::class, 'save'])->whereNumber('event');
        Route::delete('events/{event}/save', [MeetupEventController::class, 'save'])->whereNumber('event');
        Route::get('events/{event}/attendees', [MeetupEventController::class, 'attendees'])->whereNumber('event');

        Route::get('posts', [MeetupPostController::class, 'index']);
        Route::post('posts', [MeetupPostController::class, 'store'])->middleware('idempotent');
        Route::post('posts/{post}/react', [MeetupPostController::class, 'react'])->whereNumber('post');
        Route::post('posts/{post}/pin', [MeetupPostController::class, 'pin'])->whereNumber('post');
        Route::delete('posts/{post}', [MeetupPostController::class, 'destroy'])->whereNumber('post');

        Route::prefix('admin')->middleware('admin.api')->group(function () {
            Route::get('overview', [MeetupAdminController::class, 'overview']);
            Route::get('groups', [MeetupAdminController::class, 'groups']);
            Route::get('events', [MeetupAdminController::class, 'events']);
            Route::post('groups/{group}/feature', [MeetupAdminController::class, 'feature']);
            Route::post('groups/{group}/retire', [MeetupAdminController::class, 'retire']);
            Route::post('posts/{post}/remove', [MeetupAdminController::class, 'removePost'])->whereNumber('post');
        });
    });

    Route::get('addresses', [AddressController::class, 'index']);
    Route::post('addresses', [AddressController::class, 'store']);
    Route::patch('addresses/{address}', [AddressController::class, 'update'])->whereNumber('address');
    Route::delete('addresses/{address}', [AddressController::class, 'destroy'])->whereNumber('address');
    Route::post('addresses/{address}/default', [AddressController::class, 'setDefault'])->whereNumber('address');

    Route::get('users/search', UserSearchController::class);
    Route::get('users/{user}', UserProfileController::class);

    Route::post('device-tokens', [DeviceTokenController::class, 'store']);
    Route::delete('device-tokens', [DeviceTokenController::class, 'destroy']);

    Route::post('web-push/subscriptions', [WebPushSubscriptionController::class, 'store']);
    Route::delete('web-push/subscriptions', [WebPushSubscriptionController::class, 'destroy']);

    Route::get('devices', [DeviceController::class, 'index']);
    Route::post('devices/claim', [DeviceController::class, 'claim']);
    Route::post('devices/heartbeat', [DeviceController::class, 'heartbeat']);
    Route::post('devices/events', [DeviceController::class, 'events'])
        ->middleware('throttle:device-events');
    Route::post('devices/locations', [DeviceController::class, 'locations'])
        ->middleware('throttle:device-events');
    Route::delete('devices/{device}', [DeviceController::class, 'destroy']);

    Route::prefix('trip-alerts')->middleware(EnsureTripAlertsEnabled::class)->group(function () {
        Route::get('/', [TripAlertController::class, 'index']);
        Route::post('/', [TripAlertController::class, 'store'])
            ->middleware(['idempotent', 'throttle:trip-alert-writes']);
        Route::post('ping', [TripAlertController::class, 'ping'])
            ->middleware('throttle:trip-alert-pings');
        Route::delete('{alert}', [TripAlertController::class, 'destroy'])
            ->whereNumber('alert')
            ->middleware('throttle:trip-alert-writes');
    });

    Route::post('contacts/sync', [ContactController::class, 'sync']);
    Route::get('contacts', [ContactController::class, 'index']);
    Route::delete('contacts', [ContactController::class, 'destroyAll']);
    Route::delete('contacts/{contact}', [ContactController::class, 'destroy']);

    Route::get('messages/search', [MessageController::class, 'searchAll']);
    Route::get('messages/sync', SyncController::class);

    Route::get('conversations', [ConversationController::class, 'index']);
    Route::post('conversations', [ConversationController::class, 'store']);
    Route::get('conversations/{conversation}', [ConversationController::class, 'show']);
    Route::delete('conversations/{conversation}', [ConversationController::class, 'destroy']);
    Route::patch('conversations/{conversation}/settings', [ConversationSettingsController::class, 'update']);
    Route::post('conversations/{conversation}/read', [ConversationController::class, 'read']);
    Route::post('conversations/{conversation}/delivered', [ConversationController::class, 'delivered']);
    Route::post('conversations/{conversation}/typing', [MessageController::class, 'typing'])
        ->middleware('throttle:typing');

    Route::patch('conversations/{conversation}', [GroupController::class, 'update']);
    Route::post('conversations/{conversation}/avatar', [GroupController::class, 'avatar']);
    Route::get('conversations/{conversation}/participants', [GroupController::class, 'participants']);
    Route::post('conversations/{conversation}/participants', [GroupController::class, 'addParticipants']);
    Route::delete('conversations/{conversation}/participants/{user}', [GroupController::class, 'removeParticipant']);
    Route::post('conversations/{conversation}/participants/{user}/promote', [GroupController::class, 'promote']);
    Route::delete('conversations/{conversation}/participants/{user}/promote', [GroupController::class, 'demote']);

    Route::get('conversations/{conversation}/media-summary', [MessageController::class, 'mediaSummary']);
    Route::get('conversations/{conversation}/media', [MessageController::class, 'media']);
    Route::get('conversations/{conversation}/messages', [MessageController::class, 'index']);
    Route::get('conversations/{conversation}/messages/search', [MessageController::class, 'search']);
    Route::post('conversations/{conversation}/messages', [MessageController::class, 'store'])
        ->middleware('throttle:messages');
    Route::post('conversations/{conversation}/messages/media', [MessageController::class, 'storeMedia'])
        ->middleware('throttle:media');
    Route::patch('conversations/{conversation}/messages/{message}', [MessageController::class, 'edit']);
    Route::delete('conversations/{conversation}/messages/{message}', [MessageController::class, 'destroy']);
    Route::post('conversations/{conversation}/messages/{message}/reactions', [MessageController::class, 'react']);
    Route::delete('conversations/{conversation}/messages/{message}/reactions', [MessageController::class, 'unreact']);
    Route::post('conversations/{conversation}/messages/{message}/forward', [MessageController::class, 'forward']);
    Route::post('conversations/{conversation}/pin', [MessageController::class, 'pin']);
    Route::delete('conversations/{conversation}/pin', [MessageController::class, 'unpin']);

    Route::get('conversations/{conversation}/locations', [LocationShareController::class, 'indexForConversation']);
    Route::post('conversations/{conversation}/locations', [LocationShareController::class, 'storeForConversation'])
        ->middleware('throttle:locations');

    Route::get('location-shares', [LocationShareController::class, 'index']);
    Route::post('location-shares', [LocationShareController::class, 'store'])
        ->middleware('throttle:locations');
    Route::get('location-shares/{share}', [LocationShareController::class, 'show'])
        ->whereNumber('share');
    Route::post('location-shares/{share}/updates', [LocationShareController::class, 'update'])
        ->whereNumber('share')
        ->middleware('throttle:location-updates');
    Route::post('location-shares/{share}/stop', [LocationShareController::class, 'stop'])
        ->whereNumber('share');

    Route::post('conversations/{conversation}/calls', [CallController::class, 'store']);
    Route::get('calls', [CallController::class, 'index']);
    Route::get('calls/history', [CallController::class, 'index']);
    Route::get('calls/ice-credentials', [CallController::class, 'iceCredentials'])->middleware('throttle:catalog-read');
    Route::get('calls/{call}', [CallController::class, 'show']);
    Route::post('calls/{call}/accept', [CallController::class, 'accept']);
    Route::post('calls/{call}/reject', [CallController::class, 'reject']);
    Route::post('calls/{call}/signal', [CallController::class, 'signal']);
    Route::post('calls/{call}/end', [CallController::class, 'end']);

    Route::get('payment-methods', [PaymentMethodController::class, 'index']);
    Route::post('payment-methods', [PaymentMethodController::class, 'store'])
        ->middleware('throttle:payments');
    Route::patch('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update']);
    Route::delete('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'destroy']);
    Route::post('payment-methods/{paymentMethod}/default', [PaymentMethodController::class, 'setDefault']);
    Route::get('payments', [PaymentMethodController::class, 'payments']);

    Route::get('savings/plans', [SavingsController::class, 'plans']);
    Route::get('savings', [SavingsController::class, 'index']);
    Route::post('savings/accounts', [SavingsController::class, 'store'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('savings/accounts/{account}', [SavingsController::class, 'show'])
        ->whereNumber('account');
    Route::post('savings/accounts/{account}/deposits', [SavingsController::class, 'deposit'])
        ->whereNumber('account')
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('savings/accounts/{account}/withdrawals', [SavingsController::class, 'withdraw'])
        ->whereNumber('account')
        ->middleware(['throttle:payments', 'idempotent']);

    Route::prefix('taxi')->middleware(EnsureTaxiEnabled::class)->group(function () {
        Route::get('meta', [TaxiController::class, 'meta']);
        Route::get('places', [TaxiController::class, 'placeSearch'])
            ->middleware('throttle:taxi-places');
        Route::get('places/reverse', [TaxiController::class, 'placeReverse'])
            ->middleware('throttle:taxi-places');
        Route::get('route', [TaxiController::class, 'route'])
            ->middleware('throttle:taxi-places');
        Route::get('nearby', [TaxiController::class, 'nearby'])
            ->middleware('throttle:taxi-location');
        Route::post('quotes', [TaxiController::class, 'quote'])
            ->middleware('throttle:taxi-quotes');
        Route::get('routes', [TaxiController::class, 'fixedRoutes']);

        Route::get('saved-places', [TaxiController::class, 'savedPlaces']);
        Route::post('saved-places', [TaxiController::class, 'storeSavedPlace']);
        Route::delete('saved-places/{place}', [TaxiController::class, 'destroySavedPlace'])
            ->whereNumber('place');

        Route::get('promotions', [TaxiPromotionController::class, 'index']);
        Route::post('promotions/validate', [TaxiPromotionController::class, 'validateCode'])
            ->middleware('throttle:taxi-quotes');

        Route::get('safety/contacts', [TaxiSafetyController::class, 'contacts']);
        Route::post('safety/contacts', [TaxiSafetyController::class, 'storeContact']);
        Route::patch('safety/contacts/{contact}', [TaxiSafetyController::class, 'updateContact'])
            ->whereNumber('contact');
        Route::delete('safety/contacts/{contact}', [TaxiSafetyController::class, 'destroyContact'])
            ->whereNumber('contact');
        Route::get('safety/events', [TaxiSafetyController::class, 'events']);
        Route::post('safety/sos', [TaxiSafetyController::class, 'sos'])
            ->middleware('throttle:taxi-location');

        Route::get('issues', [TaxiIssueController::class, 'index']);
        Route::post('rides/{ride}/issues', [TaxiIssueController::class, 'store'])
            ->whereNumber('ride');

        Route::get('insights/demand', [TaxiInsightsController::class, 'demand'])
            ->middleware('throttle:taxi-location');

        Route::get('stats', [TaxiController::class, 'stats']);
        Route::get('rides', [TaxiController::class, 'index']);
        Route::get('rides/active', [TaxiController::class, 'active']);
        Route::post('rides', [TaxiController::class, 'store'])
            ->middleware(['throttle:taxi-bookings', 'idempotent']);
        Route::get('rides/{ride}', [TaxiController::class, 'show'])
            ->whereNumber('ride');
        Route::post('rides/{ride}/cancel', [TaxiController::class, 'cancel'])
            ->whereNumber('ride')
            ->middleware('idempotent');
        Route::post('rides/{ride}/rate', [TaxiController::class, 'rate'])
            ->whereNumber('ride')
            ->middleware('throttle:reviews');
        Route::get('rides/{ride}/track', [TaxiController::class, 'track'])
            ->whereNumber('ride');
        Route::get('rides/{ride}/receipt', [TaxiController::class, 'receipt'])
            ->whereNumber('ride');
        Route::post('rides/{ride}/invoice/share', [TaxiInvoiceController::class, 'share'])
            ->whereNumber('ride');
        Route::delete('rides/{ride}/invoice/share', [TaxiInvoiceController::class, 'revoke'])
            ->whereNumber('ride');
        Route::post('rides/{ride}/invoice/email', [TaxiInvoiceController::class, 'email'])
            ->whereNumber('ride')
            ->middleware('throttle:invoices-email');
        Route::post('rides/{ride}/share', [TaxiSafetyController::class, 'share'])
            ->whereNumber('ride');
        Route::delete('rides/{ride}/share', [TaxiSafetyController::class, 'revokeShare'])
            ->whereNumber('ride');
        Route::post('rides/{ride}/offer', [TaxiController::class, 'updateOffer'])
            ->whereNumber('ride');
        Route::post('rides/{ride}/tip', [TaxiController::class, 'tip'])
            ->whereNumber('ride')
            ->middleware('idempotent');
        Route::post('counters/{counter}/accept', [TaxiController::class, 'acceptCounter'])
            ->whereNumber('counter')
            ->middleware('idempotent');
        Route::post('counters/{counter}/decline', [TaxiController::class, 'declineCounter'])
            ->whereNumber('counter');

        Route::prefix('driver')->group(function () {
            Route::get('/', [TaxiDriverController::class, 'dashboard']);
            Route::post('/', [TaxiDriverController::class, 'apply']);
            Route::patch('/', [TaxiDriverController::class, 'update']);
            Route::post('status', [TaxiDriverController::class, 'status']);
            Route::post('location', [TaxiDriverController::class, 'location'])
                ->middleware('throttle:taxi-location');
            Route::post('destination', [TaxiDriverController::class, 'destination']);
            Route::delete('destination', [TaxiDriverController::class, 'destination']);

            Route::get('offers', [TaxiDriverController::class, 'offers']);
            Route::post('offers/{offer}/accept', [TaxiDriverController::class, 'accept'])
                ->whereNumber('offer')
                ->middleware('idempotent');
            Route::post('offers/{offer}/decline', [TaxiDriverController::class, 'decline'])
                ->whereNumber('offer');

            Route::get('active-ride', [TaxiDriverController::class, 'activeRide']);
            Route::get('rides', [TaxiDriverController::class, 'rides']);
            Route::get('stats', [TaxiDriverController::class, 'stats']);
            Route::get('metrics', [TaxiDriverController::class, 'metrics']);

            Route::post('rides/{ride}/ping', [TaxiDriverController::class, 'ping'])
                ->whereNumber('ride')
                ->middleware('throttle:taxi-location');
            Route::post('rides/{ride}/arrive', [TaxiDriverController::class, 'arrive'])
                ->whereNumber('ride');
            Route::post('rides/{ride}/start', [TaxiDriverController::class, 'start'])
                ->whereNumber('ride');
            Route::post('rides/{ride}/complete', [TaxiDriverController::class, 'complete'])
                ->whereNumber('ride')
                ->middleware('idempotent');
            Route::post('rides/{ride}/counter', [TaxiDriverController::class, 'counter'])
                ->whereNumber('ride');
            Route::post('rides/{ride}/stops/{stop}', [TaxiDriverController::class, 'updateStop'])
                ->whereNumber('ride')
                ->whereNumber('stop');
            Route::post('rides/{ride}/no-show', [TaxiDriverController::class, 'noShow'])
                ->whereNumber('ride')
                ->middleware('idempotent');
            Route::post('rides/{ride}/cancel', [TaxiDriverController::class, 'cancel'])
                ->whereNumber('ride');
        });
    });

    Route::prefix('delivery')->group(function () {
        Route::get('meta', [DeliveryController::class, 'meta']);
        Route::get('quote', [DeliveryController::class, 'quote']);
        Route::get('slots', [DeliveryController::class, 'slots']);
        Route::get('deliveries', [DeliveryController::class, 'index']);
        Route::post('deliveries', [DeliveryController::class, 'store'])->middleware('idempotent');
        Route::get('deliveries/{delivery}', [DeliveryController::class, 'show'])
            ->whereNumber('delivery');
        Route::post('deliveries/{delivery}/cancel', [DeliveryController::class, 'cancel'])
            ->whereNumber('delivery')
            ->middleware('idempotent');
        Route::post('deliveries/{delivery}/reschedule', [DeliveryController::class, 'reschedule'])
            ->whereNumber('delivery');
        Route::post('deliveries/{delivery}/rate', [DeliveryController::class, 'rate'])
            ->whereNumber('delivery')
            ->middleware('idempotent');
        Route::post('deliveries/{delivery}/receipt', [DeliveryController::class, 'receipt'])
            ->whereNumber('delivery')
            ->middleware('idempotent');
        Route::get('deliveries/{delivery}/tracking', [DeliveryController::class, 'tracking'])
            ->whereNumber('delivery');
        Route::get('track', [DeliveryController::class, 'track']);
        Route::get('courier-partner', [CourierPartnerController::class, 'show']);
        Route::post('courier-partner', [CourierPartnerController::class, 'store'])
            ->middleware('idempotent');
        Route::patch('courier-partner', [CourierPartnerController::class, 'update']);

        Route::prefix('partner')->group(function () {
            Route::get('/', [DeliveryPartnerController::class, 'dashboard']);
            Route::get('jobs', [DeliveryPartnerController::class, 'jobs']);
            Route::post('sync', [DeliveryPartnerController::class, 'sync']);
            Route::get('deliveries/{delivery}', [DeliveryPartnerController::class, 'show'])
                ->whereNumber('delivery');
            Route::post('deliveries/{delivery}/accept', [DeliveryPartnerController::class, 'accept'])
                ->whereNumber('delivery')
                ->middleware('idempotent');
            Route::post('deliveries/{delivery}/reject', [DeliveryPartnerController::class, 'reject'])
                ->whereNumber('delivery');
            Route::post('deliveries/{delivery}/pickup', [DeliveryPartnerController::class, 'pickup'])
                ->whereNumber('delivery');
            Route::post('deliveries/{delivery}/transit', [DeliveryPartnerController::class, 'transit'])
                ->whereNumber('delivery');
            Route::post('deliveries/{delivery}/arrive', [DeliveryPartnerController::class, 'arrive'])
                ->whereNumber('delivery');
            Route::post('deliveries/{delivery}/delay', [DeliveryPartnerController::class, 'delay'])
                ->whereNumber('delivery');
            Route::post('deliveries/{delivery}/deliver', [DeliveryPartnerController::class, 'deliver'])
                ->whereNumber('delivery')
                ->middleware('idempotent');
            Route::post('deliveries/{delivery}/fail', [DeliveryPartnerController::class, 'fail'])
                ->whereNumber('delivery');
            Route::post('deliveries/{delivery}/stops/{stop}', [DeliveryPartnerController::class, 'stop'])
                ->whereNumber('delivery')
                ->whereNumber('stop');
            Route::post('deliveries/{delivery}/location', [DeliveryPartnerController::class, 'location'])
                ->whereNumber('delivery')
                ->middleware('throttle:delivery-location');
        });
    });

    Route::prefix('prices')->middleware(EnsureMarketPricesEnabled::class)->group(function () {
        /*
         * A photo costs an AI call, so scanning is a signed-in feature with its own
         * limit. The picture itself is never stored — see PriceScanController.
         */
        Route::post('scan', [PriceScanController::class, 'store'])
            ->middleware(['throttle:price-scan']);
        Route::get('alerts', [MarketPriceAlertController::class, 'index']);
        Route::post('alerts', [MarketPriceAlertController::class, 'store'])->middleware('idempotent');
        Route::delete('alerts/{alert}', [MarketPriceAlertController::class, 'destroy'])
            ->whereNumber('alert');
        Route::get('submissions', [MarketPriceReportController::class, 'index']);
        Route::post('items/{item}/reports', [MarketPriceReportController::class, 'store'])
            ->where('item', '[a-z0-9-]+')
            ->middleware(['idempotent', 'throttle:price-reports']);

        /*
         * A pin is a member's own arrangement of the board, so it is server-backed and
         * reads on every device they sign in from, and it sits outside the public cache
         * that `cache.public` puts on the unauthenticated board.
         */
        Route::get('watch', [MarketPriceWatchController::class, 'index']);
        Route::put('watch/order', [MarketPriceWatchController::class, 'order']);
        Route::put('watch/notify', [MarketPriceWatchController::class, 'notify']);
        Route::post('watch', [MarketPriceWatchController::class, 'store'])
            ->middleware('throttle:price-reports');
        Route::delete('watch/{item}', [MarketPriceWatchController::class, 'destroy'])
            ->where('item', '[a-z0-9-]+');

        Route::get('notify-prefs', [MarketPriceWatchController::class, 'prefs']);
        Route::put('notify-prefs', [MarketPriceWatchController::class, 'setPrefs']);
    });

    /*
     * GrabIT. Reading a paste costs a fetch of somebody else's page, so the three
     * actions that ask a site a question carry their own bucket; the queue reads that
     * only touch this platform's own rows ride the member's general allowance. The
     * engine is never reached from here — an API request starts work by writing a row,
     * and the pump command is the only thing that moves bytes.
     */
    Route::prefix('grabit')->middleware(EnsureGrabitEnabled::class)->group(function () {
        Route::get('meta', [MetaController::class, 'show']);
        Route::get('search', [SearchController::class, 'index'])->middleware('throttle:grabit-search');

        Route::get('prefs', [PrefController::class, 'show']);
        Route::patch('prefs', [PrefController::class, 'update']);

        Route::get('links', [LinkController::class, 'index']);
        Route::post('links', [LinkController::class, 'store'])->middleware('throttle:grabit-reads');
        Route::get('links/{link}', [LinkController::class, 'show'])->whereNumber('link');
        Route::post('links/{link}/retry', [LinkController::class, 'retry'])
            ->whereNumber('link')
            ->middleware('throttle:grabit-reads');
        Route::delete('links/{link}', [LinkController::class, 'destroy'])->whereNumber('link');

        Route::get('grabs', [GrabController::class, 'index']);
        Route::post('grabs', [GrabController::class, 'store'])->middleware('throttle:grabit-reads');
        Route::get('grabs/{grab}', [GrabController::class, 'show'])->whereNumber('grab');
        Route::get('grabs/{grab}/file', [GrabController::class, 'file'])->whereNumber('grab');
        Route::post('grabs/{grab}/cancel', [GrabController::class, 'cancel'])->whereNumber('grab');
        Route::post('grabs/{grab}/retry', [GrabController::class, 'retry'])
            ->whereNumber('grab')
            ->middleware('throttle:grabit-reads');
        Route::post('grabs/{grab}/purge', [GrabController::class, 'purge'])->whereNumber('grab');
        Route::delete('grabs/{grab}', [GrabController::class, 'destroy'])->whereNumber('grab');
    });

    Route::prefix('dictionary')->group(function () {
        Route::get('meta', [DictionaryController::class, 'meta']);
        Route::get('favorites', [DictionaryController::class, 'favorites']);
        Route::get('suggest', [DictionaryController::class, 'suggest']);
        Route::get('quiz', [DictionaryController::class, 'quiz']);
        Route::get('quiz/history', [DictionaryController::class, 'quizHistory']);
        Route::post('quiz/results', [DictionaryController::class, 'submitQuizResult'])->middleware('idempotent');
        Route::get('/', [DictionaryController::class, 'index']);
        Route::get('{entry}', [DictionaryController::class, 'show'])->whereNumber('entry');
        Route::post('{entry}/favorite', [DictionaryController::class, 'toggleFavorite'])
            ->whereNumber('entry')
            ->middleware('idempotent');
    });

    Route::prefix('mindfulness')->group(function () {
        Route::get('meta', [MindfulnessController::class, 'meta']);
        Route::get('home', [MindfulnessController::class, 'home']);
        Route::get('items', [MindfulnessController::class, 'index']);
        Route::get('items/{item}', [MindfulnessController::class, 'show'])
            ->where('item', '[a-z0-9-]+');

        // Anyone may offer a book, talk, video, practice or guide to the library;
        // an editor decides when the offering becomes readable.
        Route::get('contributions/meta', [MindfulnessContributionController::class, 'meta']);
        Route::get('contributions', [MindfulnessContributionController::class, 'index']);
        Route::post('contributions', [MindfulnessContributionController::class, 'store'])
            ->middleware('idempotent');

        Route::post('items/{item}/like', [ArticleEngagementController::class, 'toggleLike'])
            ->whereNumber('item');
        Route::post('items/{item}/comments', [ArticleEngagementController::class, 'storeComment'])
            ->whereNumber('item');
        Route::delete('items/{item}/comments/{comment}', [ArticleEngagementController::class, 'destroyComment'])
            ->whereNumber('item')
            ->whereNumber('comment');

        Route::get('paded/sessions', [PadedSessionController::class, 'index']);
        Route::post('paded/sessions', [PadedSessionController::class, 'store'])
            ->middleware('idempotent');
        Route::get('paded/stats', [PadedSessionController::class, 'stats']);

        Route::get('meditation/sessions', [MeditationSessionController::class, 'index']);
        Route::post('meditation/sessions', [MeditationSessionController::class, 'store'])
            ->middleware('idempotent');
        Route::get('meditation/stats', [MeditationSessionController::class, 'stats']);

        Route::prefix('ai')->middleware('throttle:12,1')->group(function () {
            Route::get('suggested', [DhammaAiController::class, 'suggested']);
            Route::get('conversations', [DhammaAiController::class, 'conversations']);
            Route::get('conversations/{conversation}/messages', [DhammaAiController::class, 'messages'])
                ->whereNumber('conversation');
            Route::post('chat', [DhammaAiController::class, 'chat']);
            Route::post('messages/{message}/feedback', [DhammaAiController::class, 'feedback'])
                ->whereNumber('message');
            Route::post('messages/{message}/save', [DhammaAiController::class, 'toggleSave'])
                ->whereNumber('message');
            Route::get('saved', [DhammaAiController::class, 'saved']);
        });

        Route::get('monk/questions', [MonkQuestionController::class, 'index']);
        Route::post('monk/questions', [MonkQuestionController::class, 'store']);
        Route::get('monk/answers', [MonkQuestionController::class, 'publicIndex']);
    });

    Route::prefix('admin/taxi')->middleware('admin.api')->group(function () {
        Route::get('overview', [TaxiAdminController::class, 'overview']);

        Route::get('drivers', [TaxiAdminController::class, 'drivers']);
        Route::get('drivers/{driver}', [TaxiAdminController::class, 'driver'])
            ->whereNumber('driver');
        Route::post('drivers/{driver}/approve', [TaxiAdminController::class, 'approveDriver'])
            ->whereNumber('driver')
            ->middleware('idempotent');
        Route::post('drivers/{driver}/reject', [TaxiAdminController::class, 'rejectDriver'])
            ->whereNumber('driver')
            ->middleware('idempotent');
        Route::post('drivers/{driver}/suspend', [TaxiAdminController::class, 'suspendDriver'])
            ->whereNumber('driver')
            ->middleware('idempotent');

        Route::get('rides/export', [TaxiAdminController::class, 'exportRides']);
        Route::get('rides', [TaxiAdminController::class, 'rides']);
        Route::get('rides/{ride}', [TaxiAdminController::class, 'ride'])
            ->whereNumber('ride');

        Route::get('settlements/export', [TaxiAdminController::class, 'exportSettlements']);
        Route::get('settlements', [TaxiAdminController::class, 'settlements']);

        Route::get('vehicle-types', [TaxiAdminController::class, 'vehicleTypes']);
        Route::patch('vehicle-types/{vehicleType}', [TaxiAdminController::class, 'updateVehicleType'])
            ->whereNumber('vehicleType');
        Route::post('vehicle-types/{vehicleType}/toggle', [TaxiAdminController::class, 'toggleVehicleType'])
            ->whereNumber('vehicleType')
            ->middleware('idempotent');

        Route::get('fixed-routes', [TaxiAdminController::class, 'fixedRoutes']);
        Route::post('fixed-routes', [TaxiAdminController::class, 'storeFixedRoute'])
            ->middleware('idempotent');
        Route::patch('fixed-routes/{fixedRoute}', [TaxiAdminController::class, 'updateFixedRoute'])
            ->whereNumber('fixedRoute');
        Route::post('fixed-routes/{fixedRoute}/toggle', [TaxiAdminController::class, 'toggleFixedRoute'])
            ->whereNumber('fixedRoute')
            ->middleware('idempotent');

        Route::get('promotions', [TaxiAdminPromotionController::class, 'index']);
        Route::post('promotions', [TaxiAdminPromotionController::class, 'store'])
            ->middleware('idempotent');
        Route::patch('promotions/{promotion}', [TaxiAdminPromotionController::class, 'update'])
            ->whereNumber('promotion');
        Route::post('promotions/{promotion}/toggle', [TaxiAdminPromotionController::class, 'toggle'])
            ->whereNumber('promotion')
            ->middleware('idempotent');

        Route::get('issues', [TaxiAdminSafetyController::class, 'issues']);
        Route::post('issues/{issue}/resolve', [TaxiAdminSafetyController::class, 'resolveIssue'])
            ->whereNumber('issue')
            ->middleware('idempotent');

        Route::get('safety-events', [TaxiAdminSafetyController::class, 'events']);
        Route::post('safety-events/{event}/resolve', [TaxiAdminSafetyController::class, 'resolveEvent'])
            ->whereNumber('event')
            ->middleware('idempotent');

        Route::get('pricing', [TaxiAdminController::class, 'pricing']);
        Route::put('pricing', [TaxiAdminController::class, 'updatePricing'])
            ->middleware('idempotent');
    });

    Route::prefix('admin/settlements')->middleware('admin.api')->group(function () {
        Route::get('export', [AdminSettlementController::class, 'export']);
        Route::get('summary', [AdminSettlementController::class, 'summary']);
        Route::get('/', [AdminSettlementController::class, 'index']);
        Route::get('{settlement}', [AdminSettlementController::class, 'show'])
            ->whereNumber('settlement');
        Route::post('{settlement}/retry', [AdminSettlementController::class, 'retry'])
            ->whereNumber('settlement')
            ->middleware('idempotent');
    });

    Route::get('wallet', [WalletController::class, 'show']);
    Route::get('wallet/transactions', [WalletController::class, 'transactions']);
    Route::get('wallet/transactions/{transaction}', [WalletController::class, 'transaction'])
        ->whereNumber('transaction');
    Route::get('wallet/transactions/{transaction}/receipt', [WalletController::class, 'receipt'])
        ->whereNumber('transaction');
    Route::get('wallet/topup-info', [WalletController::class, 'topUpInfo']);
    Route::get('wallet/deposit-options', [WalletController::class, 'depositOptions']);
    Route::get('wallet/deposits', [WalletController::class, 'deposits']);
    Route::post('wallet/deposits', [WalletController::class, 'storeDeposit'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('wallet/deposits/{payment}', [WalletController::class, 'showDeposit'])
        ->whereNumber('payment');
    Route::get('wallet/deposits/{payment}/receipt', [WalletController::class, 'depositReceipt'])
        ->whereNumber('payment');
    Route::post('wallet/deposits/{payment}/cancel', [WalletController::class, 'cancelDeposit'])
        ->whereNumber('payment')
        ->middleware('throttle:payments');
    Route::get('wallet/pending', [WalletController::class, 'pending']);
    Route::post('wallet/topups', [WalletController::class, 'topUp'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('wallet/topups/wave', [WalletController::class, 'topUpWithWave'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('wallet/withdrawals', [WalletController::class, 'withdrawals']);
    Route::post('wallet/withdrawals', [WalletController::class, 'withdraw'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('wallet/withdrawals/quote', [WalletController::class, 'withdrawalQuote'])
        ->middleware('throttle:payments');
    Route::get('wallet/withdrawals/{withdrawal}', [WalletController::class, 'showWithdrawal'])
        ->whereNumber('withdrawal');
    Route::post('wallet/withdrawals/{withdrawal}/cancel', [WalletController::class, 'cancelWithdrawal'])
        ->whereNumber('withdrawal')
        ->middleware('throttle:payments');
    Route::get('wallet/pay-code', [WalletController::class, 'payCode']);
    Route::post('wallet/pay-code/resolve', [WalletController::class, 'resolvePayCode'])
        ->middleware('throttle:pay-code');
    Route::post('wallet/qr/resolve', [WalletController::class, 'resolveQr'])
        ->middleware('throttle:pay-code');
    Route::post('wallet/pay', [WalletController::class, 'pay'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('wallet/pin', [WalletSecurityController::class, 'show']);
    Route::post('wallet/pin', [WalletSecurityController::class, 'store'])
        ->middleware('throttle:wallet-pin');
    Route::delete('wallet/pin', [WalletSecurityController::class, 'destroy'])
        ->middleware('throttle:wallet-pin');
    Route::get('wallet/transfers', [WalletTransferController::class, 'index']);
    Route::post('wallet/transfers/resolve', [WalletTransferController::class, 'resolve'])
        ->middleware('throttle:pay-code');
    Route::post('wallet/transfers/instant', [WalletTransferController::class, 'instant'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('wallet/transfers', [WalletTransferController::class, 'store'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('wallet/transfers/{transfer}', [WalletTransferController::class, 'show'])
        ->whereNumber('transfer');
    Route::post('wallet/transfers/{transfer}/accept', [WalletTransferController::class, 'accept'])
        ->whereNumber('transfer')
        ->middleware('throttle:payments');
    Route::post('wallet/transfers/{transfer}/return', [WalletTransferController::class, 'returnTransfer'])
        ->whereNumber('transfer')
        ->middleware('throttle:payments');

    Route::prefix('lost-found')->middleware(EnsureLostFoundEnabled::class)->group(function () {
        Route::get('meta', [LostFoundController::class, 'meta']);
        Route::get('mine', [LostFoundController::class, 'mine']);
        Route::get('claims', [LostFoundController::class, 'claims']);
        Route::get('claims/{claim}', [LostFoundController::class, 'showClaim'])
            ->whereNumber('claim');
        Route::post('claims/{claim}/accept', [LostFoundController::class, 'accept'])
            ->whereNumber('claim')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('claims/{claim}/reject', [LostFoundController::class, 'reject'])
            ->whereNumber('claim');
        Route::post('claims/{claim}/withdraw', [LostFoundController::class, 'withdraw'])
            ->whereNumber('claim');
        Route::post('claims/{claim}/cancel', [LostFoundController::class, 'cancelHandover'])
            ->whereNumber('claim')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('claims/{claim}/confirm', [LostFoundController::class, 'confirm'])
            ->whereNumber('claim')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('claims/{claim}/dispute', [LostFoundController::class, 'dispute'])
            ->whereNumber('claim');
        Route::get('/', [LostFoundController::class, 'index']);
        Route::post('/', [LostFoundController::class, 'store'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::get('{post}', [LostFoundController::class, 'show'])
            ->whereNumber('post');
        Route::patch('{post}', [LostFoundController::class, 'update'])
            ->whereNumber('post')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('{post}/cancel', [LostFoundController::class, 'cancel'])
            ->whereNumber('post')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::get('{post}/claims', [LostFoundController::class, 'postClaims'])
            ->whereNumber('post');
        Route::post('{post}/claims', [LostFoundController::class, 'claim'])
            ->whereNumber('post')
            ->middleware(['throttle:payments', 'idempotent']);
    });

    Route::prefix('admin/lost-found')->middleware('admin.api')->group(function () {
        Route::get('stats', [AdminLostFoundController::class, 'stats']);
        Route::get('claims', [AdminLostFoundController::class, 'claims']);
        Route::get('/', [AdminLostFoundController::class, 'index']);
        Route::post('claims/{claim}/resolve', [AdminLostFoundController::class, 'resolve'])
            ->whereNumber('claim')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('{post}/cancel', [AdminLostFoundController::class, 'cancelPost'])
            ->whereNumber('post')
            ->middleware(['throttle:payments', 'idempotent']);
    });

    Route::prefix('legal')->middleware(EnsureLegalEnabled::class)->group(function () {
        Route::get('meta', [LegalController::class, 'meta']);
        Route::get('mine', [LegalController::class, 'mine']);
        Route::post('matters', [LegalController::class, 'store'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::get('matters/{matter}', [LegalController::class, 'show'])
            ->whereNumber('matter');
        Route::post('matters/{matter}/updates', [LegalController::class, 'log'])
            ->whereNumber('matter');
        Route::post('matters/{matter}/close', [LegalController::class, 'close'])
            ->whereNumber('matter')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('matters/{matter}/withdraw', [LegalController::class, 'withdraw'])
            ->whereNumber('matter')
            ->middleware(['throttle:payments', 'idempotent']);
    });

    Route::get('settlements', [SettlementController::class, 'index']);
    Route::get('settlements/{settlement}', [SettlementController::class, 'show'])
        ->whereNumber('settlement');

    Route::prefix('bills')->group(function () {
        Route::get('/', [BillController::class, 'index']);
        Route::get('providers/{provider}', [BillController::class, 'provider'])
            ->whereNumber('provider');
        Route::post('quotes', [BillController::class, 'quote'])
            ->middleware('throttle:bills-lookup');
        Route::get('payments', [BillController::class, 'payments']);
        Route::post('payments', [BillController::class, 'pay'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::get('payments/{payment}', [BillController::class, 'payment'])
            ->whereNumber('payment');
        Route::get('accounts', [BillController::class, 'accounts']);
        Route::post('accounts', [BillController::class, 'storeAccount'])
            ->middleware('throttle:payments');
        Route::delete('accounts/{account}', [BillController::class, 'destroyAccount'])
            ->whereNumber('account');
    });

    Route::post('conversations/{conversation}/red-packets', [RedPacketController::class, 'store'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('red-packets', [RedPacketController::class, 'storeShared'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('red-packets', [RedPacketController::class, 'index']);
    // No format constraint here: a mistyped code must reach the controller and
    // produce a normal "not found" answer instead of a raw route-not-found 404.
    Route::get('red-packets/code/{code}', [RedPacketController::class, 'showByCode']);
    Route::post('red-packets/code/{code}/claim', [RedPacketController::class, 'claimByCode'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('red-packets/{redPacket}', [RedPacketController::class, 'show'])
        ->whereNumber('redPacket');
    Route::post('red-packets/{redPacket}/claim', [RedPacketController::class, 'claim'])
        ->whereNumber('redPacket')
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('red-packets/{redPacket}/claims', [RedPacketController::class, 'claims'])
        ->whereNumber('redPacket');

    Route::get('ads/options', [AdCampaignController::class, 'options']);
    Route::get('ads/quote', [AdCampaignController::class, 'quote']);
    Route::get('ads/mine', [AdCampaignController::class, 'index']);
    Route::get('ads/serve', [AdDeliveryController::class, 'serve']);
    Route::post('ads', [AdCampaignController::class, 'store'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('ads/{ad}', [AdCampaignController::class, 'show'])
        ->whereNumber('ad');
    Route::post('ads/{ad}/cancel', [AdCampaignController::class, 'cancel'])
        ->whereNumber('ad')
        ->middleware('throttle:payments');
    Route::post('ads/{ad}/pause', [AdCampaignController::class, 'pause'])
        ->whereNumber('ad')
        ->middleware('throttle:payments');
    Route::post('ads/{ad}/resume', [AdCampaignController::class, 'resume'])
        ->whereNumber('ad')
        ->middleware('throttle:payments');
    Route::get('ads/{ad}/stats', [AdCampaignController::class, 'stats'])
        ->whereNumber('ad');
    Route::post('ads/{ad}/click', [AdDeliveryController::class, 'click'])
        ->whereNumber('ad');

    Route::get('donations', [DonationController::class, 'index']);
    Route::get('donations/{donation}', [DonationController::class, 'show'])
        ->whereNumber('donation');
    Route::post('donations', [DonationController::class, 'store'])
        ->middleware(['throttle:payments', 'idempotent']);

    Route::get('donation-recurring', [DonationRecurringController::class, 'index']);
    Route::post('donation-recurring', [DonationRecurringController::class, 'store'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::patch('donation-recurring/{plan}', [DonationRecurringController::class, 'update'])
        ->whereNumber('plan');
    Route::post('donation-recurring/{plan}/pause', [DonationRecurringController::class, 'pause'])
        ->whereNumber('plan');
    Route::post('donation-recurring/{plan}/resume', [DonationRecurringController::class, 'resume'])
        ->whereNumber('plan');
    Route::post('donation-recurring/{plan}/cancel', [DonationRecurringController::class, 'cancel'])
        ->whereNumber('plan');

    Route::prefix('admin/donations')->middleware('admin.api')->group(function () {
        Route::get('campaigns', [DonationAdminController::class, 'campaigns']);
        Route::post('campaigns', [DonationAdminController::class, 'storeCampaign'])
            ->middleware('idempotent');
        Route::patch('campaigns/{campaign}', [DonationAdminController::class, 'updateCampaign'])
            ->whereNumber('campaign');
        Route::post('campaigns/{campaign}/status', [DonationAdminController::class, 'updateCampaignStatus'])
            ->whereNumber('campaign')
            ->middleware('idempotent');
        Route::post('campaigns/{campaign}/updates', [DonationAdminController::class, 'storeUpdate'])
            ->whereNumber('campaign');
        Route::delete('updates/{update}', [DonationAdminController::class, 'destroyUpdate'])
            ->whereNumber('update');
        Route::get('recurring', [DonationAdminController::class, 'recurring']);
        Route::get('metrics', [DonationAdminController::class, 'metrics']);
        Route::get('export', [DonationAdminController::class, 'export']);
        Route::get('/', [DonationAdminController::class, 'index']);
        Route::post('{donation}/refund', [DonationAdminController::class, 'refund'])
            ->whereNumber('donation')
            ->middleware('idempotent');
    });

    Route::prefix('admin/business')->middleware('admin.api')->group(function () {
        Route::get('plans', [BusinessAccountAdminController::class, 'plans']);
        Route::post('plans', [BusinessAccountAdminController::class, 'storePlan'])
            ->middleware('idempotent');
        Route::patch('plans/{plan}', [BusinessAccountAdminController::class, 'updatePlan'])
            ->whereNumber('plan');
        Route::post('plans/{plan}/status', [BusinessAccountAdminController::class, 'planStatus'])
            ->whereNumber('plan')
            ->middleware('idempotent');
        Route::get('addons', [BusinessAccountAdminController::class, 'addons']);
        Route::post('addons', [BusinessAccountAdminController::class, 'storeAddon'])
            ->middleware('idempotent');
        Route::patch('addons/{addon}', [BusinessAccountAdminController::class, 'updateAddon'])
            ->whereNumber('addon');
        Route::post('addons/{addon}/status', [BusinessAccountAdminController::class, 'addonStatus'])
            ->whereNumber('addon')
            ->middleware('idempotent');
        Route::get('subscriptions', [BusinessAccountAdminController::class, 'subscriptions']);
        Route::post('subscriptions/{subscription}/action', [BusinessAccountAdminController::class, 'subscriptionAction'])
            ->whereNumber('subscription')
            ->middleware('idempotent');
        Route::get('metrics', [BusinessAccountAdminController::class, 'metrics']);
        Route::get('export', [BusinessAccountAdminController::class, 'export']);
    });

    Route::prefix('admin/delivery')->middleware('admin.api')->group(function () {
        Route::get('couriers', [CourierPartnerAdminController::class, 'index']);
        Route::get('couriers/export', [CourierPartnerAdminController::class, 'export']);
        Route::post('couriers/{partner}/review', [CourierPartnerAdminController::class, 'review'])
            ->whereNumber('partner')
            ->middleware('idempotent');
    });

    /*
     * Work crews: a public crew directory, crew profiles, crew applications
     * and HireMe! bids, and crew earnings. The crew call is still a normal job
     * application or HireMe! bid underneath, so existing employer flows work.
     */
    Route::get('job-teams', [JobTeamController::class, 'index']);
    Route::get('job-teams/mine', [JobTeamController::class, 'mine']);
    Route::get('job-teams/earnings/mine', [JobTeamController::class, 'myEarnings']);
    Route::get('job-teams/slug/{slug}', [JobTeamController::class, 'showBySlug'])
        ->where('slug', '[a-z0-9-]+');
    Route::post('job-teams', [JobTeamController::class, 'store'])
        ->middleware('throttle:job-shares');
    Route::post('job-teams/join', [JobTeamController::class, 'join'])
        ->middleware('throttle:job-shares');
    Route::get('job-teams/{team}', [JobTeamController::class, 'show'])
        ->whereNumber('team');
    Route::patch('job-teams/{team}', [JobTeamController::class, 'update'])
        ->whereNumber('team')
        ->middleware('throttle:job-shares');
    Route::post('job-teams/{team}/leave', [JobTeamController::class, 'leave'])
        ->whereNumber('team');
    Route::patch('job-teams/{team}/members/{user}', [JobTeamController::class, 'updateMember'])
        ->whereNumber('team')
        ->whereNumber('user');
    Route::delete('job-teams/{team}/members/{user}', [JobTeamController::class, 'removeMember'])
        ->whereNumber('team')
        ->whereNumber('user');
    Route::get('job-teams/{team}/shares', [JobTeamController::class, 'shares'])
        ->whereNumber('team');
    Route::get('job-teams/{team}/dashboard', [JobTeamController::class, 'dashboard'])
        ->whereNumber('team');
    Route::get('job-teams/{team}/earnings', [JobTeamController::class, 'earnings'])
        ->whereNumber('team');
    Route::get('job-teams/{team}/reviews', [JobTeamController::class, 'reviews'])
        ->whereNumber('team');
    Route::get('job-teams/{team}/engagements', [TeamEngagementController::class, 'index'])
        ->whereNumber('team');
    Route::post('job-teams/{team}/jobs/{job}/apply', [TeamEngagementController::class, 'apply'])
        ->whereNumber('team')
        ->whereNumber('job')
        ->middleware('throttle:job-applications');
    Route::post('job-teams/{team}/hire-requests/{serviceRequest}/bids', [TeamEngagementController::class, 'bid'])
        ->whereNumber('team')
        ->whereNumber('serviceRequest')
        ->middleware('throttle:job-shares');

    Route::get('engagements/mine', [TeamEngagementController::class, 'mine']);
    Route::get('engagements/{engagement}', [TeamEngagementController::class, 'show'])
        ->whereNumber('engagement');
    Route::post('engagements/{engagement}/withdraw', [TeamEngagementController::class, 'withdraw'])
        ->whereNumber('engagement');
    Route::post('engagements/{engagement}/review', [TeamEngagementController::class, 'review'])
        ->whereNumber('engagement')
        ->middleware('throttle:job-shares');

    /*
     * The micro-gig board. Publishing debits the wage bill into escrow, so the
     * money-moving calls carry idempotency keys and a tighter throttle.
     */
    Route::get('gigs', [GigController::class, 'index']);
    Route::get('gigs/mine', [GigController::class, 'mine']);
    Route::post('gigs', [GigController::class, 'store'])
        ->middleware(['throttle:job-applications', 'idempotent']);
    Route::get('gigs/{gig}', [GigController::class, 'show'])
        ->whereNumber('gig');
    Route::post('gigs/{gig}/apply', [GigController::class, 'apply'])
        ->whereNumber('gig')
        ->middleware(['throttle:job-applications', 'idempotent']);
    Route::post('gigs/{gig}/cancel', [GigController::class, 'cancel'])
        ->whereNumber('gig')
        ->middleware('idempotent');
    Route::post('gig-applications/{application}/withdraw', [GigController::class, 'withdraw'])
        ->whereNumber('application');
    Route::post('gig-applications/{application}/accept', [GigController::class, 'accept'])
        ->whereNumber('application')
        ->middleware('idempotent');
    Route::post('gig-applications/{application}/decline', [GigController::class, 'decline'])
        ->whereNumber('application');
    Route::post('gig-applications/{application}/done', [GigController::class, 'done'])
        ->whereNumber('application');
    Route::post('gig-applications/{application}/release', [GigController::class, 'release'])
        ->whereNumber('application')
        ->middleware('idempotent');
    Route::post('gig-applications/{application}/rate', [GigController::class, 'rate'])
        ->whereNumber('application');

    /*
     * The income universe: every earning stream in one ledger-backed hub, a
     * public high-earner leaderboard, opt-in income profiles, and one search
     * that reaches every marketplace in the ecosystem.
     */
    Route::get('income/summary', [IncomeController::class, 'summary']);
    Route::get('income/leaderboard', [IncomeController::class, 'leaderboard']);
    Route::get('income/opportunities', [IncomeController::class, 'opportunities']);
    Route::get('income/profile', [IncomeController::class, 'profile']);
    Route::patch('income/profile', [IncomeController::class, 'updateProfile'])
        ->middleware('throttle:economy-writes');
    Route::get('discover', DiscoveryController::class);

    /*
     * The on-the-go cockpit: what a member can act on right now, across every
     * app that pays them, in one call.
     */
    Route::get('go/overview', [GoController::class, 'overview']);

    Route::get('jobs', [JobPostingController::class, 'index']);
    Route::post('jobs', [JobPostingController::class, 'store'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('jobs/meta', [JobPostingController::class, 'meta']);
    Route::get('jobs/postings/mine', [JobPostingController::class, 'mine']);
    Route::get('jobs/saved', [JobPostingController::class, 'saved']);
    Route::get('jobs/shares/mine', [JobShareController::class, 'mine']);
    Route::get('jobs/alerts', [JobPostingController::class, 'alerts']);
    Route::put('jobs/alerts', [JobPostingController::class, 'updateAlerts']);

    Route::get('jobs/recommended', [JobDiscoveryController::class, 'recommended']);
    Route::get('jobs/searches', [JobDiscoveryController::class, 'searches']);
    Route::post('jobs/searches', [JobDiscoveryController::class, 'storeSearch'])
        ->middleware('throttle:job-writes');
    Route::patch('jobs/searches/{search}', [JobDiscoveryController::class, 'updateSearch'])
        ->whereNumber('search');
    Route::delete('jobs/searches/{search}', [JobDiscoveryController::class, 'destroySearch'])
        ->whereNumber('search');
    Route::get('jobs/searches/{search}/results', [JobDiscoveryController::class, 'results'])
        ->whereNumber('search');
    Route::post('jobs/searches/{search}/seen', [JobDiscoveryController::class, 'seen'])
        ->whereNumber('search');

    Route::get('jobs/companies', [JobCompanyController::class, 'index']);
    Route::get('jobs/companies/mine', [JobCompanyController::class, 'mine']);
    Route::get('jobs/companies/{company}', [JobCompanyController::class, 'show'])
        ->whereNumber('company');
    Route::patch('jobs/companies/{company}', [JobCompanyController::class, 'update'])
        ->whereNumber('company')
        ->middleware('throttle:job-writes');
    Route::post('jobs/companies/{company}/media', [JobCompanyController::class, 'storeMedia'])
        ->whereNumber('company')
        ->middleware('throttle:job-writes');
    Route::get('jobs/companies/{company}/postings', [JobCompanyController::class, 'postings'])
        ->whereNumber('company');
    Route::get('jobs/companies/{company}/followers', [JobCompanyController::class, 'followers'])
        ->whereNumber('company');
    Route::post('jobs/companies/{company}/follow', [JobCompanyController::class, 'follow'])
        ->whereNumber('company');
    Route::delete('jobs/companies/{company}/follow', [JobCompanyController::class, 'unfollow'])
        ->whereNumber('company');

    Route::get('jobs/profile', [JobCandidateController::class, 'mine']);
    Route::patch('jobs/profile', [JobCandidateController::class, 'update'])
        ->middleware('throttle:job-writes');
    Route::get('jobs/profile/resume', [JobCandidateController::class, 'downloadResume']);
    Route::post('jobs/profile/resume', [JobCandidateController::class, 'storeResume'])
        ->middleware('throttle:job-writes');
    Route::delete('jobs/profile/resume', [JobCandidateController::class, 'destroyResume']);
    Route::post('jobs/profile/experiences', [JobCandidateController::class, 'addExperience'])
        ->middleware('throttle:job-writes');
    Route::patch('jobs/profile/experiences/{experience}', [JobCandidateController::class, 'updateExperience'])
        ->whereNumber('experience')
        ->middleware('throttle:job-writes');
    Route::delete('jobs/profile/experiences/{experience}', [JobCandidateController::class, 'destroyExperience'])
        ->whereNumber('experience');
    Route::post('jobs/profile/educations', [JobCandidateController::class, 'addEducation'])
        ->middleware('throttle:job-writes');
    Route::patch('jobs/profile/educations/{education}', [JobCandidateController::class, 'updateEducation'])
        ->whereNumber('education')
        ->middleware('throttle:job-writes');
    Route::delete('jobs/profile/educations/{education}', [JobCandidateController::class, 'destroyEducation'])
        ->whereNumber('education');

    Route::get('jobs/candidates', [JobCandidateController::class, 'talent']);
    Route::get('jobs/candidates/{member}', [JobCandidateController::class, 'show'])
        ->whereNumber('member');
    Route::get('jobs/applications/mine', [JobApplicationController::class, 'mine']);
    Route::get('jobs/applications/received', [JobApplicationController::class, 'received']);
    Route::get('jobs/applications/{application}', [JobApplicationController::class, 'show'])
        ->whereNumber('application');
    Route::patch('jobs/applications/{application}', [JobApplicationController::class, 'update'])
        ->whereNumber('application');
    Route::post('jobs/applications/{application}/withdraw', [JobApplicationController::class, 'withdraw'])
        ->whereNumber('application');
    Route::get('jobs/{job}', [JobPostingController::class, 'show'])
        ->whereNumber('job');
    Route::post('jobs/{job}/close', [JobPostingController::class, 'close'])
        ->whereNumber('job');
    Route::post('jobs/{job}/apply', [JobApplicationController::class, 'store'])
        ->whereNumber('job')
        ->middleware('throttle:job-applications');
    Route::post('jobs/{job}/share', [JobShareController::class, 'store'])
        ->whereNumber('job')
        ->middleware('throttle:job-shares');
    Route::post('jobs/{job}/renew', [JobPostingController::class, 'renew'])
        ->whereNumber('job')
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('jobs/{job}/repost', [JobPostingController::class, 'repost'])
        ->whereNumber('job')
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('jobs/{job}/feature', [JobPostingController::class, 'feature'])
        ->whereNumber('job')
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('jobs/{job}/save', [JobPostingController::class, 'save'])
        ->whereNumber('job');
    Route::delete('jobs/{job}/save', [JobPostingController::class, 'unsave'])
        ->whereNumber('job');
    Route::get('jobs/{job}/applications', [JobApplicationController::class, 'index'])
        ->whereNumber('job');
    Route::get('jobs/{job}/questions', [JobPostingController::class, 'questions'])
        ->whereNumber('job');
    Route::put('jobs/{job}/questions', [JobPostingController::class, 'updateQuestions'])
        ->whereNumber('job')
        ->middleware('throttle:job-writes');
    Route::get('jobs/{job}/pipeline', [JobPipelineController::class, 'board'])
        ->whereNumber('job');
    Route::get('jobs/{job}/insights', [JobPipelineController::class, 'insights'])
        ->whereNumber('job');
    Route::post('jobs/applications/{application}/stage', [JobPipelineController::class, 'move'])
        ->whereNumber('application')
        ->middleware('throttle:job-writes');
    Route::patch('jobs/applications/{application}/annotate', [JobPipelineController::class, 'annotate'])
        ->whereNumber('application')
        ->middleware('throttle:job-writes');
    Route::post('jobs/applications/{application}/chat', [JobPipelineController::class, 'connect'])
        ->whereNumber('application')
        ->middleware('throttle:job-writes');

    Route::prefix('hire')->group(function () {
        Route::get('meta', [HireProfileController::class, 'meta']);
        Route::get('matches', [HireProfileController::class, 'matches']);
        Route::get('professionals', [HireProfileController::class, 'index']);
        Route::get('professionals/{profile}', [HireProfileController::class, 'show'])
            ->whereNumber('profile');
        Route::get('professionals/{profile}/reviews', [HireReviewController::class, 'index'])
            ->whereNumber('profile');
        Route::get('profile', [HireProfileController::class, 'mine']);
        Route::put('profile', [HireProfileController::class, 'update']);
        Route::post('availability', [HireProfileController::class, 'availability']);
        Route::get('earnings', [HireEarningsController::class, 'show']);

        Route::get('requests', [HireRequestController::class, 'index']);
        Route::get('requests/mine', [HireRequestController::class, 'mine']);
        Route::get('requests/jobs', [HireRequestController::class, 'jobs']);
        Route::get('applications', [HireBidController::class, 'applications']);
        Route::post('requests', [HireRequestController::class, 'store'])
            ->middleware(['throttle:hire-posts', 'idempotent']);
        Route::get('requests/{serviceRequest}', [HireRequestController::class, 'show'])
            ->whereNumber('serviceRequest');
        Route::post('requests/{serviceRequest}/status', [HireRequestController::class, 'status'])
            ->whereNumber('serviceRequest')
            ->middleware('throttle:payments');
        Route::post('requests/{serviceRequest}/review', [HireRequestController::class, 'review'])
            ->whereNumber('serviceRequest');
        Route::post('requests/{serviceRequest}/cancel', [HireRequestController::class, 'cancel'])
            ->whereNumber('serviceRequest');
        Route::get('requests/{serviceRequest}/timeline', [HireRequestController::class, 'timeline'])
            ->whereNumber('serviceRequest');
        Route::get('requests/{serviceRequest}/applications', [HireBidController::class, 'forRequest'])
            ->whereNumber('serviceRequest');
        Route::post('requests/{serviceRequest}/work-completed', [HireRequestController::class, 'workCompleted'])
            ->whereNumber('serviceRequest');
        Route::post('requests/{serviceRequest}/approve', [HireRequestController::class, 'approveOneOff'])
            ->whereNumber('serviceRequest')
            ->middleware('idempotent');
        Route::post('requests/{serviceRequest}/dispute', [HireRequestController::class, 'dispute'])
            ->whereNumber('serviceRequest');

        Route::get('requests/{serviceRequest}/offers', [HireOfferController::class, 'index'])
            ->whereNumber('serviceRequest');
        Route::post('requests/{serviceRequest}/offers', [HireOfferController::class, 'store'])
            ->whereNumber('serviceRequest')
            ->middleware(['throttle:hire-offers', 'idempotent']);
        Route::post('offers/{offer}/accept', [HireOfferController::class, 'accept'])
            ->whereNumber('offer')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('offers/{offer}/reject', [HireOfferController::class, 'reject'])
            ->whereNumber('offer');
        Route::post('offers/{offer}/withdraw', [HireOfferController::class, 'withdraw'])
            ->whereNumber('offer');

        Route::get('requests/{serviceRequest}/sessions', [HireSessionController::class, 'index'])
            ->whereNumber('serviceRequest');
        Route::post('sessions/{session}/start', [HireSessionController::class, 'start'])
            ->whereNumber('session')
            ->middleware('throttle:payments');
        Route::post('sessions/{session}/complete', [HireSessionController::class, 'complete'])
            ->whereNumber('session')
            ->middleware('throttle:payments');
        Route::post('sessions/{session}/approve', [HireSessionController::class, 'approve'])
            ->whereNumber('session')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('sessions/{session}/rework', [HireSessionController::class, 'rework'])
            ->whereNumber('session');
        Route::post('sessions/{session}/cancel', [HireSessionController::class, 'cancel'])
            ->whereNumber('session');
        Route::post('sessions/{session}/reschedule', [HireSessionController::class, 'reschedule'])
            ->whereNumber('session');
        Route::patch('sessions/{session}/schedule', [HireSessionController::class, 'reschedule'])
            ->whereNumber('session');

        Route::post('requests/{serviceRequest}/bids', [HireBidController::class, 'store'])
            ->whereNumber('serviceRequest');
        Route::post('requests/{serviceRequest}/apply', [HireBidController::class, 'store'])
            ->whereNumber('serviceRequest')
            ->middleware('throttle:job-applications');
        Route::delete('bids/{bid}', [HireBidController::class, 'destroy'])
            ->whereNumber('bid');
        Route::delete('applications/{bid}', [HireBidController::class, 'destroy'])
            ->whereNumber('bid');
        Route::post('bids/{bid}/withdraw', [HireBidController::class, 'destroy'])
            ->whereNumber('bid');
        Route::post('bids/{bid}/accept', [HireBidController::class, 'accept'])
            ->whereNumber('bid')
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('invoices', [HireInvoiceController::class, 'index']);
        Route::get('invoices/{invoice}', [HireInvoiceController::class, 'show'])
            ->whereNumber('invoice');
        Route::post('invoices/{invoice}/pay', [HireInvoiceController::class, 'pay'])
            ->whereNumber('invoice')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::patch('invoices/{invoice}/payment', [HireInvoiceController::class, 'updatePayment'])
            ->whereNumber('invoice');
        Route::post('invoices/{invoice}/confirm', [HireInvoiceController::class, 'confirm'])
            ->whereNumber('invoice')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('invoices/{invoice}/confirm-received', [HireInvoiceController::class, 'confirm'])
            ->whereNumber('invoice')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('invoices/{invoice}/void', [HireInvoiceController::class, 'void'])
            ->whereNumber('invoice');
        Route::post('invoices/{invoice}/dispute', [HireInvoiceController::class, 'dispute'])
            ->whereNumber('invoice');
        Route::post('invoices/{invoice}/reviews', [HireReviewController::class, 'storeFromInvoice'])
            ->whereNumber('invoice')
            ->middleware('throttle:reviews');
        Route::get('reviews/pending', [HireReviewController::class, 'pending']);
        Route::post('reviews', [HireReviewController::class, 'storeStandalone'])
            ->middleware('throttle:reviews');
        Route::post('reviews/{review}/reply', [HireReviewController::class, 'reply'])
            ->whereNumber('review');
    });

    Route::prefix('admin/hire')->middleware('admin.api')->group(function () {
        Route::get('metrics', [HireAdminController::class, 'metrics']);
        Route::get('disputes', [HireAdminController::class, 'index']);
        Route::post('disputes/{invoice}/resolve', [HireAdminController::class, 'resolve'])
            ->whereNumber('invoice')
            ->middleware('idempotent');
        Route::post('invoices/{invoice}/void', [HireAdminController::class, 'voidInvoice'])
            ->whereNumber('invoice');
        Route::post('invoices/{invoice}/settle-offline', [HireAdminController::class, 'settleOffline'])
            ->whereNumber('invoice')
            ->middleware('idempotent');
        Route::post('professionals/{profile}/adjust', [HireAdminController::class, 'adjustWallet'])
            ->whereNumber('profile')
            ->middleware('idempotent');
        Route::patch('professionals/{profile}/commission', [HireAdminController::class, 'commission'])
            ->whereNumber('profile');
        Route::post('professionals/{profile}/unblock', [HireAdminController::class, 'unblock'])
            ->whereNumber('profile')
            ->middleware('idempotent');
    });

    Route::get('trades', [TradeController::class, 'index']);
    Route::get('trades/meta', [TradeController::class, 'meta']);
    Route::get('trades/mine', [TradeController::class, 'mine']);
    Route::get('trades/inquiries', [TradeInquiryController::class, 'index']);
    Route::patch('trades/inquiries/{inquiry}', [TradeInquiryController::class, 'update'])
        ->whereNumber('inquiry');
    Route::post('trades', [TradeController::class, 'store']);
    Route::get('trades/{trade}', [TradeController::class, 'show'])
        ->whereNumber('trade');
    Route::patch('trades/{trade}', [TradeController::class, 'update'])
        ->whereNumber('trade');
    Route::delete('trades/{trade}', [TradeController::class, 'destroy'])
        ->whereNumber('trade');
    Route::post('trades/{trade}/close', [TradeController::class, 'close'])
        ->whereNumber('trade');
    Route::post('trades/{trade}/images', [TradeController::class, 'uploadImages'])
        ->whereNumber('trade');
    Route::delete('trades/{trade}/images/{image}', [TradeController::class, 'destroyImage'])
        ->whereNumber('trade')
        ->whereNumber('image');
    Route::post('trades/{trade}/inquiries', [TradeInquiryController::class, 'store'])
        ->whereNumber('trade');

    Route::prefix('trade')->group(function () {
        Route::get('dashboard', [TradeDashboardController::class, 'show']);
        Route::get('meta', [TradeCatalogController::class, 'meta']);
        Route::get('search', [TradeSearchController::class, 'search']);
        Route::get('search/suggestions', [TradeSearchController::class, 'suggestions']);
        Route::get('recommendations', [TradeRecommendationController::class, 'index']);
        Route::get('analytics', [TradeAnalyticsController::class, 'show']);
        Route::get('fx/rates', [TradeFxController::class, 'rates']);
        Route::get('fx/convert', [TradeFxController::class, 'convert']);

        Route::get('catalog', [TradeCatalogController::class, 'index']);
        Route::get('catalog/compare', [TradeCatalogController::class, 'compare']);
        Route::get('catalog/{product}', [TradeCatalogController::class, 'show'])
            ->whereNumber('product');
        Route::get('suppliers', [TradeCatalogController::class, 'suppliers']);
        Route::get('suppliers/{organization}', [TradeCatalogController::class, 'supplierShow'])
            ->whereNumber('organization');
        Route::get('suppliers/{organization}/reviews', [TradeReviewController::class, 'index'])
            ->whereNumber('organization');
        Route::get('leads', [TradeLeadController::class, 'index']);
        Route::post('leads/{listing}/convert', [TradeLeadController::class, 'convert'])
            ->whereNumber('listing')
            ->middleware(['throttle:trade-writes', 'idempotent']);

        Route::get('organizations', [TradeOrganizationController::class, 'index']);
        Route::post('organizations', [TradeOrganizationController::class, 'store'])
            ->middleware('throttle:trade-writes');
        Route::get('organizations/{organization}', [TradeOrganizationController::class, 'show'])
            ->whereNumber('organization');
        Route::patch('organizations/{organization}', [TradeOrganizationController::class, 'update'])
            ->whereNumber('organization');
        Route::post('organizations/{organization}/members', [TradeOrganizationController::class, 'inviteMember'])
            ->whereNumber('organization');
        Route::patch('organizations/{organization}/members/{member}', [TradeOrganizationController::class, 'updateMember'])
            ->whereNumber('organization')
            ->whereNumber('member');
        Route::delete('organizations/{organization}/members/{member}', [TradeOrganizationController::class, 'removeMember'])
            ->whereNumber('organization')
            ->whereNumber('member');
        Route::post('memberships/{member}/accept', [TradeOrganizationController::class, 'acceptInvitation'])
            ->whereNumber('member');
        Route::put('organizations/{organization}/supplier-profile', [TradeOrganizationController::class, 'updateSupplierProfile'])
            ->whereNumber('organization');
        Route::get('organizations/{organization}/verifications', [TradeOrganizationController::class, 'verifications'])
            ->whereNumber('organization');
        Route::post('organizations/{organization}/verifications', [TradeOrganizationController::class, 'submitVerification'])
            ->whereNumber('organization')
            ->middleware('throttle:trade-writes');

        Route::get('organizations/{organization}/products', [TradeProductController::class, 'index'])
            ->whereNumber('organization');
        Route::post('organizations/{organization}/products', [TradeProductController::class, 'store'])
            ->whereNumber('organization')
            ->middleware('throttle:trade-writes');
        Route::get('products/{product}', [TradeProductController::class, 'show'])
            ->whereNumber('product');
        Route::patch('products/{product}', [TradeProductController::class, 'update'])
            ->whereNumber('product');
        Route::post('products/{product}/publish', [TradeProductController::class, 'publish'])
            ->whereNumber('product');
        Route::post('products/{product}/pause', [TradeProductController::class, 'pause'])
            ->whereNumber('product');
        Route::post('products/{product}/archive', [TradeProductController::class, 'archive'])
            ->whereNumber('product');

        Route::get('favorites', [TradeFavoriteController::class, 'index']);
        Route::post('favorites/toggle', [TradeFavoriteController::class, 'toggle']);

        Route::get('rfqs', [TradeRfqController::class, 'index']);
        Route::get('rfqs/mine', [TradeRfqController::class, 'mine']);
        Route::get('rfqs/invited', [TradeRfqController::class, 'invited']);
        Route::post('rfqs', [TradeRfqController::class, 'store'])
            ->middleware(['throttle:trade-writes', 'idempotent']);
        Route::get('rfqs/{rfq}', [TradeRfqController::class, 'show'])
            ->whereNumber('rfq');
        Route::patch('rfqs/{rfq}', [TradeRfqController::class, 'update'])
            ->whereNumber('rfq');
        Route::post('rfqs/{rfq}/publish', [TradeRfqController::class, 'publish'])
            ->whereNumber('rfq')
            ->middleware('idempotent');
        Route::post('rfqs/{rfq}/invite', [TradeRfqController::class, 'invite'])
            ->whereNumber('rfq');
        Route::post('rfqs/{rfq}/decline-invite', [TradeRfqController::class, 'declineInvite'])
            ->whereNumber('rfq');
        Route::post('rfqs/{rfq}/under-review', [TradeRfqController::class, 'underReview'])
            ->whereNumber('rfq');
        Route::post('rfqs/{rfq}/close', [TradeRfqController::class, 'close'])
            ->whereNumber('rfq');
        Route::post('rfqs/{rfq}/cancel', [TradeRfqController::class, 'cancel'])
            ->whereNumber('rfq');
        Route::get('rfqs/{rfq}/quotes', [TradeRfqController::class, 'quotes'])
            ->whereNumber('rfq');
        Route::post('rfqs/{rfq}/quotes', [TradeQuoteController::class, 'store'])
            ->whereNumber('rfq')
            ->middleware(['throttle:trade-writes', 'idempotent']);

        Route::get('quotes', [TradeQuoteController::class, 'index']);
        Route::get('quotes/{quote}', [TradeQuoteController::class, 'show'])
            ->whereNumber('quote');
        Route::patch('quotes/{quote}', [TradeQuoteController::class, 'update'])
            ->whereNumber('quote');
        Route::post('quotes/{quote}/send', [TradeQuoteController::class, 'send'])
            ->whereNumber('quote')
            ->middleware('idempotent');
        Route::post('quotes/{quote}/revise', [TradeQuoteController::class, 'revise'])
            ->whereNumber('quote');
        Route::post('quotes/{quote}/withdraw', [TradeQuoteController::class, 'withdraw'])
            ->whereNumber('quote');
        Route::post('quotes/{quote}/reject', [TradeQuoteController::class, 'reject'])
            ->whereNumber('quote');
        Route::post('quotes/{quote}/accept', [TradeQuoteController::class, 'accept'])
            ->whereNumber('quote')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('quotes/{quote}/negotiations', [TradeQuoteController::class, 'openNegotiation'])
            ->whereNumber('quote')
            ->middleware('idempotent');

        Route::get('negotiations', [TradeNegotiationController::class, 'index']);
        Route::get('negotiations/{negotiation}', [TradeNegotiationController::class, 'show'])
            ->whereNumber('negotiation');
        Route::post('negotiations/{negotiation}/offers', [TradeNegotiationController::class, 'addOffer'])
            ->whereNumber('negotiation')
            ->middleware('throttle:trade-writes');
        Route::post('negotiations/{negotiation}/offers/{offer}/accept', [TradeNegotiationController::class, 'acceptOffer'])
            ->whereNumber('negotiation')
            ->whereNumber('offer')
            ->middleware('idempotent');
        Route::post('negotiations/{negotiation}/offers/{offer}/decline', [TradeNegotiationController::class, 'declineOffer'])
            ->whereNumber('negotiation')
            ->whereNumber('offer');
        Route::post('negotiations/{negotiation}/close', [TradeNegotiationController::class, 'close'])
            ->whereNumber('negotiation');

        Route::get('tenders', [TradeTenderController::class, 'index']);
        Route::post('tenders', [TradeTenderController::class, 'store'])
            ->middleware(['throttle:trade-writes', 'idempotent']);
        Route::get('tenders/{tender}', [TradeTenderController::class, 'show'])
            ->whereNumber('tender');
        Route::patch('tenders/{tender}', [TradeTenderController::class, 'update'])
            ->whereNumber('tender');
        Route::post('tenders/{tender}/lots', [TradeTenderController::class, 'storeLot'])
            ->whereNumber('tender');
        Route::patch('tenders/{tender}/lots/{lot}', [TradeTenderController::class, 'updateLot'])
            ->whereNumber('tender')
            ->whereNumber('lot');
        Route::post('tenders/{tender}/publish', [TradeTenderController::class, 'publish'])
            ->whereNumber('tender')
            ->middleware('idempotent');
        Route::post('tenders/{tender}/close', [TradeTenderController::class, 'close'])
            ->whereNumber('tender')
            ->middleware('idempotent');
        Route::post('tenders/{tender}/open', [TradeTenderController::class, 'open'])
            ->whereNumber('tender')
            ->middleware('idempotent');
        Route::post('tenders/{tender}/cancel', [TradeTenderController::class, 'cancel'])
            ->whereNumber('tender')
            ->middleware('idempotent');
        Route::get('tenders/{tender}/clarifications', [TradeTenderController::class, 'clarifications'])
            ->whereNumber('tender');
        Route::post('tenders/{tender}/clarifications', [TradeTenderController::class, 'storeClarification'])
            ->whereNumber('tender')
            ->middleware('throttle:trade-writes');
        Route::post('tenders/{tender}/clarifications/{clarification}/answer', [TradeTenderController::class, 'answerClarification'])
            ->whereNumber('tender')
            ->whereNumber('clarification');
        Route::get('tenders/{tender}/bids', [TradeTenderController::class, 'bids'])
            ->whereNumber('tender');
        Route::post('tenders/{tender}/bids', [TradeTenderBidController::class, 'store'])
            ->whereNumber('tender')
            ->middleware(['throttle:trade-writes', 'idempotent']);
        Route::post('tenders/{tender}/evaluations', [TradeTenderEvaluationController::class, 'store'])
            ->whereNumber('tender')
            ->middleware('throttle:trade-writes');
        Route::post('tenders/{tender}/bids/{bid}/disqualify', [TradeTenderEvaluationController::class, 'disqualify'])
            ->whereNumber('tender')
            ->whereNumber('bid');
        Route::post('tenders/{tender}/bids/{bid}/shortlist', [TradeTenderEvaluationController::class, 'shortlist'])
            ->whereNumber('tender')
            ->whereNumber('bid');
        Route::post('tenders/{tender}/award', [TradeTenderAwardController::class, 'award'])
            ->whereNumber('tender')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('tenders/{tender}/fail', [TradeTenderAwardController::class, 'fail'])
            ->whereNumber('tender')
            ->middleware('idempotent');
        Route::get('tenders/{tender}/report', [TradeTenderController::class, 'report'])
            ->whereNumber('tender');
        Route::get('tender-bids/{bid}', [TradeTenderBidController::class, 'show'])
            ->whereNumber('bid');
        Route::patch('tender-bids/{bid}', [TradeTenderBidController::class, 'update'])
            ->whereNumber('bid');
        Route::post('tender-bids/{bid}/submit', [TradeTenderBidController::class, 'submit'])
            ->whereNumber('bid')
            ->middleware('idempotent');
        Route::post('tender-bids/{bid}/withdraw', [TradeTenderBidController::class, 'withdraw'])
            ->whereNumber('bid');
        Route::post('tender-bids/{bid}/bond', [TradeTenderBidController::class, 'bond'])
            ->whereNumber('bid');

        Route::get('agreements', [TradeG2gAgreementController::class, 'index']);
        Route::post('agreements', [TradeG2gAgreementController::class, 'store'])
            ->middleware(['throttle:trade-writes', 'idempotent']);
        Route::get('agreements/{agreement}', [TradeG2gAgreementController::class, 'show'])
            ->whereNumber('agreement');
        Route::post('agreements/{agreement}/approve', [TradeG2gAgreementController::class, 'approve'])
            ->whereNumber('agreement')
            ->middleware('idempotent');
        Route::post('agreements/{agreement}/suspend', [TradeG2gAgreementController::class, 'suspend'])
            ->whereNumber('agreement');
        Route::post('agreements/{agreement}/resume', [TradeG2gAgreementController::class, 'resume'])
            ->whereNumber('agreement');
        Route::post('agreements/{agreement}/terminate', [TradeG2gAgreementController::class, 'terminate'])
            ->whereNumber('agreement');
        Route::post('agreements/{agreement}/orders', [TradeG2gAgreementController::class, 'drawDown'])
            ->whereNumber('agreement')
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('orders', [TradeOrderController::class, 'index']);
        Route::get('orders/{order}', [TradeOrderController::class, 'show'])
            ->whereNumber('order');
        Route::post('orders/{order}/approve', [TradeOrderController::class, 'approve'])
            ->whereNumber('order')
            ->middleware('idempotent');
        Route::post('orders/{order}/cancel', [TradeOrderController::class, 'cancel'])
            ->whereNumber('order')
            ->middleware('idempotent');
        Route::post('orders/{order}/processing', [TradeOrderController::class, 'markProcessing'])
            ->whereNumber('order');
        Route::post('orders/{order}/ready-to-ship', [TradeOrderController::class, 'markReadyToShip'])
            ->whereNumber('order');
        Route::post('orders/{order}/confirm-delivery', [TradeOrderController::class, 'confirmDelivery'])
            ->whereNumber('order')
            ->middleware('idempotent');
        Route::post('orders/{order}/accept', [TradeOrderController::class, 'accept'])
            ->whereNumber('order')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('orders/{order}/counterparty-approve', [TradeOrderController::class, 'approveCounterparty'])
            ->whereNumber('order')
            ->middleware('idempotent');
        Route::post('orders/{order}/treasury-payment', [TradeOrderController::class, 'recordTreasuryPayment'])
            ->whereNumber('order')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('orders/{order}/grn', [TradeOrderController::class, 'recordGrn'])
            ->whereNumber('order')
            ->middleware('idempotent');
        Route::post('orders/{order}/complete', [TradeOrderController::class, 'complete'])
            ->whereNumber('order')
            ->middleware('idempotent');
        Route::post('orders/{order}/reviews', [TradeReviewController::class, 'store'])
            ->whereNumber('order')
            ->middleware(['throttle:trade-writes', 'idempotent']);
        Route::post('reviews/{review}/reply', [TradeReviewController::class, 'reply'])
            ->whereNumber('review')
            ->middleware(['throttle:trade-writes', 'idempotent']);
        Route::post('reviews/{review}/hide', [TradeReviewController::class, 'hide'])
            ->whereNumber('review')
            ->middleware(['admin.api', 'idempotent']);

        Route::post('orders/{order}/escrow/fund', [TradeOrderController::class, 'fundEscrow'])
            ->whereNumber('order')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('orders/{order}/escrow/release', [TradeOrderController::class, 'releaseEscrow'])
            ->whereNumber('order')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('orders/{order}/escrow/refund', [TradeOrderController::class, 'refundEscrow'])
            ->whereNumber('order')
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('orders/{order}/shipments', [TradeOrderController::class, 'shipments'])
            ->whereNumber('order');
        Route::post('orders/{order}/shipments', [TradeOrderController::class, 'storeShipment'])
            ->whereNumber('order')
            ->middleware('throttle:trade-writes');
        Route::get('shipments/{shipment}', [TradeShipmentController::class, 'show'])
            ->whereNumber('shipment');
        Route::patch('shipments/{shipment}', [TradeShipmentController::class, 'update'])
            ->whereNumber('shipment');
        Route::post('shipments/{shipment}/status', [TradeShipmentController::class, 'updateStatus'])
            ->whereNumber('shipment');

        Route::get('contracts', [TradeContractController::class, 'index']);
        Route::post('contracts', [TradeContractController::class, 'store'])
            ->middleware('throttle:trade-writes');
        Route::get('contracts/{contract}', [TradeContractController::class, 'show'])
            ->whereNumber('contract');
        Route::post('contracts/{contract}/sign', [TradeContractController::class, 'sign'])
            ->whereNumber('contract')
            ->middleware('idempotent');
        Route::post('contracts/{contract}/terminate', [TradeContractController::class, 'terminate'])
            ->whereNumber('contract');
        Route::post('contracts/{contract}/esign', [TradeESignatureController::class, 'store'])
            ->whereNumber('contract')
            ->middleware('throttle:trade-writes');
        Route::get('esign/{signature}', [TradeESignatureController::class, 'show'])
            ->whereNumber('signature');

        Route::post('orders/{order}/disputes', [TradeDisputeController::class, 'open'])
            ->whereNumber('order')
            ->middleware(['throttle:trade-writes', 'idempotent']);

        Route::get('samples', [TradeSampleController::class, 'index']);
        Route::post('samples', [TradeSampleController::class, 'store'])
            ->middleware('throttle:trade-writes');
        Route::get('samples/{sample}', [TradeSampleController::class, 'show'])
            ->whereNumber('sample');
        Route::post('samples/{sample}/decide', [TradeSampleController::class, 'decide'])
            ->whereNumber('sample')->middleware('throttle:trade-writes');
        Route::post('samples/{sample}/ship', [TradeSampleController::class, 'ship'])
            ->whereNumber('sample')->middleware('throttle:trade-writes');
        Route::post('samples/{sample}/deliver', [TradeSampleController::class, 'deliver'])
            ->whereNumber('sample')->middleware('throttle:trade-writes');
        Route::post('samples/{sample}/accept', [TradeSampleController::class, 'accept'])
            ->whereNumber('sample')->middleware('throttle:trade-writes');
        Route::post('samples/{sample}/cancel', [TradeSampleController::class, 'cancel'])
            ->whereNumber('sample')->middleware('throttle:trade-writes');

        Route::get('inspection-providers', [TradeInspectionController::class, 'providers']);
        Route::get('inspections', [TradeInspectionController::class, 'index']);
        Route::post('orders/{order}/inspections', [TradeInspectionController::class, 'store'])
            ->whereNumber('order')
            ->middleware('throttle:trade-writes');
        Route::get('inspections/{inspection}', [TradeInspectionController::class, 'show'])
            ->whereNumber('inspection');
        Route::post('inspections/{inspection}/schedule', [TradeInspectionController::class, 'schedule'])
            ->whereNumber('inspection')->middleware('throttle:trade-writes');
        Route::post('inspections/{inspection}/start', [TradeInspectionController::class, 'start'])
            ->whereNumber('inspection')->middleware('throttle:trade-writes');
        Route::post('inspections/{inspection}/complete', [TradeInspectionController::class, 'complete'])
            ->whereNumber('inspection')->middleware('throttle:trade-writes');
        Route::post('inspections/{inspection}/cancel', [TradeInspectionController::class, 'cancel'])
            ->whereNumber('inspection')->middleware('throttle:trade-writes');
        Route::get('disputes', [TradeDisputeController::class, 'index']);
        Route::get('disputes/{dispute}', [TradeDisputeController::class, 'show'])
            ->whereNumber('dispute');
        Route::post('disputes/{dispute}/evidence', [TradeDisputeController::class, 'addEvidence'])
            ->whereNumber('dispute')
            ->middleware('throttle:trade-writes');
        Route::post('disputes/{dispute}/resolve', [TradeDisputeController::class, 'resolve'])
            ->whereNumber('dispute')
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('disputes/{dispute}/cancel', [TradeDisputeController::class, 'cancel'])
            ->whereNumber('dispute')
            ->middleware('idempotent');
    });

    Route::get('marketplace', [MarketplaceListingController::class, 'index']);
    Route::get('marketplace/meta', [MarketplaceListingController::class, 'meta']);
    Route::get('marketplace/mine', [MarketplaceListingController::class, 'mine']);
    Route::get('marketplace/saved', [MarketplaceListingController::class, 'saved']);
    Route::get('marketplace/offers', [MarketplaceOfferController::class, 'index']);
    Route::patch('marketplace/offers/{offer}', [MarketplaceOfferController::class, 'update'])
        ->whereNumber('offer');
    Route::get('marketplace/users/{user}', [MarketplaceListingController::class, 'sellerListings'])
        ->whereNumber('user');
    Route::post('marketplace', [MarketplaceListingController::class, 'store']);
    Route::post('marketplace/{listing}/status', [MarketplaceListingController::class, 'updateStatus'])
        ->whereNumber('listing');
    Route::post('marketplace/{listing}/favorite', [MarketplaceListingController::class, 'favorite'])
        ->whereNumber('listing');
    Route::delete('marketplace/{listing}/favorite', [MarketplaceListingController::class, 'unfavorite'])
        ->whereNumber('listing');
    Route::post('marketplace/{listing}/images', [MarketplaceListingController::class, 'uploadImages'])
        ->whereNumber('listing')
        ->middleware('throttle:media');
    Route::delete('marketplace/{listing}/images/{image}', [MarketplaceListingController::class, 'destroyImage'])
        ->whereNumber('listing')
        ->whereNumber('image');
    Route::post('marketplace/{listing}/offers', [MarketplaceOfferController::class, 'store'])
        ->whereNumber('listing')
        ->middleware('throttle:marketplace-offers');
    Route::get('marketplace/{listing}', [MarketplaceListingController::class, 'show'])
        ->whereNumber('listing');
    Route::patch('marketplace/{listing}', [MarketplaceListingController::class, 'update'])
        ->whereNumber('listing');
    Route::delete('marketplace/{listing}', [MarketplaceListingController::class, 'destroy'])
        ->whereNumber('listing');

    // PointBid private mode: ascending auctions, sealed offers, price predictions and streaks.
    Route::get('pointbid/meta', PointBidMetaController::class);

    Route::get('pointbid/auctions', [PointBidAuctionController::class, 'index']);
    Route::get('pointbid/listings/{listing}/auctions', [PointBidAuctionController::class, 'forListing'])
        ->whereNumber('listing');
    Route::post('pointbid/listings/{listing}/auctions', [PointBidAuctionController::class, 'store'])
        ->whereNumber('listing')
        ->middleware('throttle:pointbid-writes');
    Route::get('pointbid/auctions/{auction}', [PointBidAuctionController::class, 'show'])
        ->whereNumber('auction');
    Route::get('pointbid/auctions/{auction}/bids', [PointBidAuctionController::class, 'bids'])
        ->whereNumber('auction');
    Route::post('pointbid/auctions/{auction}/bids', [PointBidAuctionController::class, 'bid'])
        ->whereNumber('auction')
        ->middleware('throttle:pointbid-writes');
    Route::post('pointbid/auctions/{auction}/cancel', [PointBidAuctionController::class, 'cancel'])
        ->whereNumber('auction')
        ->middleware('throttle:pointbid-writes');
    Route::post('pointbid/auctions/{auction}/buy-now', [PointBidAuctionController::class, 'buyNow'])
        ->whereNumber('auction')
        ->middleware(['throttle:pointbid-writes', 'idempotent']);
    Route::post('pointbid/auctions/{auction}/watch', [PointBidAuctionController::class, 'watch'])
        ->whereNumber('auction')
        ->middleware('throttle:pointbid-writes');
    Route::delete('pointbid/auctions/{auction}/watch', [PointBidAuctionController::class, 'unwatch'])
        ->whereNumber('auction');

    Route::get('pointbid/gamification', [PointBidGamificationController::class, 'show']);
    Route::get('pointbid/gamification/leaderboard', [PointBidGamificationController::class, 'leaderboard']);

    Route::get('pointbid/seller/summary', [PointBidSellerController::class, 'summary']);
    Route::get('pointbid/seller/analytics', [PointBidSellerController::class, 'analytics']);

    Route::get('pointbid/reviews', [PointBidReviewController::class, 'index']);
    Route::get('pointbid/trust/{user}', [PointBidReviewController::class, 'trust'])
        ->whereNumber('user');
    Route::get('pointbid/transactions/{transaction}/reviews', [PointBidReviewController::class, 'forTransaction'])
        ->whereNumber('transaction');
    Route::post('pointbid/transactions/{transaction}/reviews', [PointBidReviewController::class, 'store'])
        ->whereNumber('transaction')
        ->middleware(['throttle:pointbid-writes', 'idempotent']);
    Route::patch('pointbid/reviews/{review}', [PointBidReviewController::class, 'update'])
        ->whereNumber('review')
        ->middleware('throttle:pointbid-writes');
    Route::delete('pointbid/reviews/{review}', [PointBidReviewController::class, 'destroy'])
        ->whereNumber('review');

    Route::get('pointbid/disputes', [PointBidDisputeController::class, 'index']);
    Route::get('pointbid/disputes/{dispute}', [PointBidDisputeController::class, 'show'])
        ->whereNumber('dispute');
    Route::post('pointbid/disputes/{dispute}/messages', [PointBidDisputeController::class, 'message'])
        ->whereNumber('dispute')
        ->middleware('throttle:pointbid-writes');
    Route::get('pointbid/transactions/{transaction}/dispute', [PointBidDisputeController::class, 'forTransaction'])
        ->whereNumber('transaction');
    Route::post('pointbid/transactions/{transaction}/disputes', [PointBidDisputeController::class, 'store'])
        ->whereNumber('transaction')
        ->middleware(['throttle:pointbid-writes', 'idempotent']);

    Route::get('pointbid/offers', [PointBidOfferController::class, 'index']);
    Route::patch('pointbid/offers/{offer}', [PointBidOfferController::class, 'update'])
        ->whereNumber('offer');
    Route::get('pointbid/listings/{listing}/offers', [PointBidOfferController::class, 'forListing'])
        ->whereNumber('listing');
    Route::post('pointbid/listings/{listing}/offers', [PointBidOfferController::class, 'store'])
        ->whereNumber('listing')
        ->middleware('throttle:pointbid-writes');
    Route::post('pointbid/listings/{listing}/select-offer', [PointBidOfferController::class, 'select'])
        ->whereNumber('listing')
        ->middleware('throttle:pointbid-writes');

    Route::get('pointbid/transactions', [PointBidTransactionController::class, 'index']);
    Route::get('pointbid/transactions/{transaction}', [PointBidTransactionController::class, 'show'])
        ->whereNumber('transaction');
    Route::get('pointbid/transactions/{transaction}/ledger', [PointBidTransactionController::class, 'ledger'])
        ->whereNumber('transaction');
    Route::get('pointbid/transactions/{transaction}/settlement', [PointBidTransactionController::class, 'settlement'])
        ->whereNumber('transaction');
    Route::post('pointbid/transactions/{transaction}/confirm', [PointBidTransactionController::class, 'confirm'])
        ->whereNumber('transaction')
        ->middleware('throttle:pointbid-writes');
    Route::post('pointbid/transactions/{transaction}/cancel', [PointBidTransactionController::class, 'cancel'])
        ->whereNumber('transaction')
        ->middleware('throttle:pointbid-writes');

    Route::get('pointbid/predictions', [PointBidPredictionController::class, 'index']);
    Route::post('pointbid/listings/{listing}/predictions', [PointBidPredictionController::class, 'store'])
        ->whereNumber('listing')
        ->middleware('throttle:pointbid-writes');
    Route::get('pointbid/predictions/{prediction}', [PointBidPredictionController::class, 'show'])
        ->whereNumber('prediction');
    Route::post('pointbid/predictions/{prediction}/stake', [PointBidPredictionController::class, 'stake'])
        ->whereNumber('prediction')
        ->middleware('throttle:pointbid-writes');
    Route::post('pointbid/predictions/{prediction}/close', [PointBidPredictionController::class, 'close'])
        ->whereNumber('prediction')
        ->middleware('throttle:pointbid-writes');

    Route::get('courses/meta', [CourseController::class, 'meta']);
    Route::get('courses', [CourseController::class, 'index']);
    Route::get('courses/{course}', [CourseController::class, 'show'])
        ->whereNumber('course');
    Route::get('courses/{course}/reviews', [CourseController::class, 'reviews'])
        ->whereNumber('course');
    Route::post('courses/{course}/enroll', [EnrollmentController::class, 'store'])
        ->whereNumber('course')
        ->middleware(['throttle:enrollments', 'idempotent']);
    Route::get('courses/{course}/learn', [EnrollmentController::class, 'learn'])
        ->whereNumber('course');
    Route::post('courses/{course}/progress', [EnrollmentController::class, 'progress'])
        ->whereNumber('course');
    Route::post('courses/{course}/reviews', [EnrollmentController::class, 'storeReview'])
        ->whereNumber('course')
        ->middleware('throttle:reviews');
    Route::delete('courses/{course}/reviews', [EnrollmentController::class, 'destroyReview'])
        ->whereNumber('course');
    Route::get('learning/my-courses', [EnrollmentController::class, 'index']);
    Route::get('learning/certificates', [CertificateController::class, 'index']);
    Route::get('courses/{course}/certificate', [CertificateController::class, 'forCourse'])
        ->whereNumber('course');
    Route::get('certificates/{certificate}', [CertificateController::class, 'show'])
        ->whereNumber('certificate');
    Route::post('certificates/{certificate}/revoke', [CertificateController::class, 'revoke'])
        ->whereNumber('certificate')
        ->middleware('idempotent');

    Route::get('instructor/profile', [InstructorController::class, 'profile']);
    Route::put('instructor/profile', [InstructorController::class, 'updateProfile']);
    Route::get('instructor/overview', [InstructorController::class, 'overview']);
    Route::get('instructor/courses', [InstructorController::class, 'index']);
    Route::post('instructor/courses', [InstructorController::class, 'store']);
    Route::patch('instructor/courses/{course}', [InstructorController::class, 'update'])
        ->whereNumber('course');
    Route::delete('instructor/courses/{course}', [InstructorController::class, 'destroy'])
        ->whereNumber('course');
    Route::post('instructor/courses/{course}/publish', [InstructorController::class, 'publish'])
        ->whereNumber('course');
    Route::post('instructor/courses/{course}/unpublish', [InstructorController::class, 'unpublish'])
        ->whereNumber('course');
    Route::post('instructor/courses/{course}/sections', [InstructorCurriculumController::class, 'storeSection'])
        ->whereNumber('course');
    Route::patch('instructor/sections/{section}', [InstructorCurriculumController::class, 'updateSection'])
        ->whereNumber('section');
    Route::delete('instructor/sections/{section}', [InstructorCurriculumController::class, 'destroySection'])
        ->whereNumber('section');
    Route::post('instructor/sections/{section}/lessons', [InstructorCurriculumController::class, 'storeLesson'])
        ->whereNumber('section');
    Route::patch('instructor/lessons/{lesson}', [InstructorCurriculumController::class, 'updateLesson'])
        ->whereNumber('lesson');
    Route::delete('instructor/lessons/{lesson}', [InstructorCurriculumController::class, 'destroyLesson'])
        ->whereNumber('lesson');

    Route::get('mini-apps', [MiniAppController::class, 'index']);
    Route::get('mini-apps/status', [MiniAppController::class, 'status']);

    // Which apps this member keeps opening, kept on the server so the launcher
    // row survives them changing phone.
    Route::get('mini-apps/recent', [MiniAppController::class, 'recent']);
    Route::post('mini-apps/{app}/launch', [MiniAppController::class, 'launch'])
        ->where('app', '[a-z0-9-]+');

    // The interop kernel: what the mini apps declare, what they may ask of each
    // other, and the one door a phone uses to ask.
    Route::get('mini-apps/manifest', [MiniAppPlatformController::class, 'manifest']);
    Route::get('mini-apps/manifest/{app}', [MiniAppPlatformController::class, 'show'])->where('app', '[a-z0-9-]+');
    Route::get('mini-apps/capabilities', [MiniAppPlatformController::class, 'capabilities']);
    Route::get('mini-apps/related', [MiniAppPlatformController::class, 'related']);
    Route::get('mini-apps/search', [MiniAppPlatformController::class, 'search']);
    Route::get('mini-apps/entitlement', [MiniAppPlatformController::class, 'entitlement']);
    Route::post('mini-apps/{app}/intents', [MiniAppPlatformController::class, 'intent'])
        ->middleware('idempotent')
        ->where('app', '[a-z0-9-]+');

    // Delivery: the shelf a phone shops, the link it fetches a bundle over, and the
    // report it sends back. Every answer here is per-member — rollout bucket, host
    // build and entitlement all narrow it — so none of it may be publicly cached.
    Route::get('mini-apps/releases', [MiniAppReleaseController::class, 'index'])
        ->middleware('throttle:catalog-read');
    Route::get('mini-apps/{app}/release', [MiniAppReleaseController::class, 'show'])
        ->middleware('throttle:catalog-read')
        ->where('app', '[a-z0-9-]+');
    Route::get('mini-apps/{app}/ui', [MiniAppReleaseController::class, 'spec'])
        ->middleware('throttle:catalog-read')
        ->where('app', '[a-z0-9-]+');
    Route::post('mini-apps/{app}/release/download', [MiniAppReleaseController::class, 'download'])
        ->where('app', '[a-z0-9-]+');
    Route::post('mini-apps/{app}/installs', [MiniAppReleaseController::class, 'report'])
        ->where('app', '[a-z0-9-]+');

    Route::prefix('mini-apps')->middleware('admin.api')->group(function () {
        Route::get('connections', [MiniAppPlatformController::class, 'connections']);
        Route::post('connections/{connection}/pause', [MiniAppPlatformController::class, 'pause'])->whereNumber('connection');
        Route::post('connections/{connection}/resume', [MiniAppPlatformController::class, 'resume'])->whereNumber('connection');
    });
    // Music Player keeps the only parts a phone cannot keep for itself: the
    // playlists and listening ledger that survive changing device, the equalizer
    // settings that follow the member to a tablet, and the shelf of tracks bought
    // on Music. The audio itself never reaches this server.
    Route::prefix('music-player')->group(function () {
        Route::get('playlists', [MusicPlaylistController::class, 'index']);
        Route::post('playlists', [MusicPlaylistController::class, 'store']);
        Route::get('playlists/{playlist}', [MusicPlaylistController::class, 'show'])->whereNumber('playlist');
        Route::patch('playlists/{playlist}', [MusicPlaylistController::class, 'update'])->whereNumber('playlist');
        Route::delete('playlists/{playlist}', [MusicPlaylistController::class, 'destroy'])->whereNumber('playlist');
        Route::post('playlists/{playlist}/tracks', [MusicPlaylistController::class, 'addTracks'])->whereNumber('playlist');
        Route::delete('playlists/{playlist}/tracks', [MusicPlaylistController::class, 'removeTrack'])->whereNumber('playlist');
        Route::patch('playlists/{playlist}/order', [MusicPlaylistController::class, 'reorder'])->whereNumber('playlist');

        Route::get('history', [MusicLibraryController::class, 'history']);
        Route::post('plays', [MusicLibraryController::class, 'record']);
        Route::get('prefs', [MusicLibraryController::class, 'prefs']);
        Route::put('prefs', [MusicLibraryController::class, 'savePrefs']);
        Route::get('purchases', [MusicLibraryController::class, 'purchases']);
    });

    Route::get('bus-routes', [BusRouteController::class, 'index']);
    Route::get('bus-routes/plan', [BusJourneyController::class, 'plan']);
    Route::get('bus-network', [BusJourneyController::class, 'network']);
    Route::get('bus-stops', [BusJourneyController::class, 'stops']);
    Route::get('bus-stops/directory', [BusJourneyController::class, 'directory']);
    Route::get('bus-stops/popular', [BusJourneyController::class, 'popular']);
    Route::get('bus-stops/nearby', [BusJourneyController::class, 'nearby']);
    Route::get('bus-stops/detail', [BusJourneyController::class, 'showStop']);
    Route::get('bus-routes/{route}', [BusRouteController::class, 'show'])->whereNumber('route');
    Route::get('businesses', [BusinessController::class, 'index']);
    Route::get('businesses/taxonomy', [BusinessController::class, 'taxonomy']);
    Route::get('businesses/{business}', [BusinessController::class, 'show'])->whereNumber('business');
    Route::patch('businesses/{business}', [BusinessController::class, 'update'])->whereNumber('business');
    Route::post('businesses/{business}/claim', [BusinessController::class, 'claim'])->whereNumber('business');
    Route::get('businesses/{business}/reviews', [BusinessReviewController::class, 'index'])
        ->whereNumber('business');
    Route::post('businesses/{business}/reviews', [BusinessReviewController::class, 'store'])
        ->whereNumber('business')
        ->middleware('throttle:reviews');
    Route::delete('businesses/{business}/reviews', [BusinessReviewController::class, 'destroy'])
        ->whereNumber('business');
    Route::get('businesses/{business}/shop', [BusinessShopController::class, 'show']);
    Route::get('restaurants', [RestaurantController::class, 'index']);
    Route::get('restaurants/cuisines', [RestaurantController::class, 'cuisines']);
    Route::get('restaurants/dishes', [RestaurantController::class, 'dishes']);
    Route::get('restaurants/{restaurant}', [RestaurantController::class, 'show']);
    Route::get('promotions', [PromotionController::class, 'index']);
    Route::get('areas', [AreaController::class, 'index']);
    Route::get('nearby', [NearbyController::class, 'index']);

    /*
     * Voice Recorder. Every statement here is about the caller's own library: the
     * controller scopes by the authenticated user, so a recording that is not theirs
     * reads as "not found". The audio bytes are not served from this group at all —
     * an <audio> element cannot send a bearer token, so `voice.audio` in routes/web.php
     * answers on a short-lived URL signature instead.
     */
    Route::get('voice/recordings', [VoiceRecordingController::class, 'index']);
    Route::post('voice/recordings', [VoiceRecordingController::class, 'store'])
        ->middleware('throttle:media');
    Route::get('voice/recordings/{recording}', [VoiceRecordingController::class, 'show'])
        ->whereNumber('recording');
    Route::patch('voice/recordings/{recording}', [VoiceRecordingController::class, 'update'])
        ->whereNumber('recording');
    Route::put('voice/recordings/{recording}/trim', [VoiceRecordingController::class, 'trim'])
        ->whereNumber('recording')
        ->middleware('throttle:media');
    Route::delete('voice/recordings/{recording}', [VoiceRecordingController::class, 'destroy'])
        ->whereNumber('recording');
    Route::get('voice/preferences', [VoicePreferencesController::class, 'show']);
    Route::put('voice/preferences', [VoicePreferencesController::class, 'update']);

    /*
     * VPN. A member's own servers, held encrypted, and the tunnel shape they want on each.
     * The library routes are ordinary member CRUD; `servers/{server}/link` is the single
     * response that contains a password, so it is the one path with a tight limiter of its
     * own. There is no probe route on purpose — Atutu is not an exit node and will not be
     * made to open a socket to an address a caller typed.
     */
    Route::prefix('vpn')->middleware(EnsureVpnEnabled::class)->group(function () {
        Route::get('servers', [VpnServerController::class, 'index']);
        Route::post('servers', [VpnServerController::class, 'store'])->middleware('idempotent');
        Route::post('preview', [VpnServerController::class, 'preview'])
            ->middleware('throttle:30,1');
        Route::post('order', [VpnServerController::class, 'reorder']);
        Route::get('servers/{server}', [VpnServerController::class, 'show'])
            ->whereNumber('server');
        Route::patch('servers/{server}', [VpnServerController::class, 'update'])
            ->whereNumber('server');
        Route::delete('servers/{server}', [VpnServerController::class, 'destroy'])
            ->whereNumber('server');
        Route::get('servers/{server}/link', [VpnServerController::class, 'link'])
            ->whereNumber('server')
            ->middleware('throttle:20,1');
        Route::post('servers/{server}/default', [VpnServerController::class, 'setDefault'])
            ->whereNumber('server');
        Route::post('servers/{server}/connected', [VpnServerController::class, 'connected'])
            ->whereNumber('server');
    });

    Route::get('shop/categories', [CatalogController::class, 'categories']);
    Route::get('shop/products', [CatalogController::class, 'products']);
    Route::get('shop/products/suggestions', [CatalogController::class, 'suggestions']);
    Route::get('shop/home', ShopHomeController::class);
    Route::get('shop/library', [CatalogController::class, 'library']);
    Route::get('shop/account', ShopAccountController::class);
    Route::get('shop/recommendations', ShopRecommendationController::class);
    Route::get('shop/coupons', [ShopPromotionController::class, 'coupons']);
    Route::get('shop/coupons/best', [ShopPromotionController::class, 'bestCoupon'])
        ->middleware('throttle:30,1');
    Route::post('shop/coupons/validate', [ShopPromotionController::class, 'validateCoupon'])
        ->middleware('throttle:30,1');
    Route::get('shop/discounts', [ShopPromotionController::class, 'discounts']);
    Route::post('shop/checkout/quote', [ShopPromotionController::class, 'quote'])
        ->middleware('throttle:orders');
    Route::get('shop/music/artists', [MusicController::class, 'artists']);
    Route::get('shop/music/artists/{vendor}', [MusicController::class, 'artist'])
        ->whereNumber('vendor');
    Route::post('shop/music/artists/{vendor}/tip', [MusicController::class, 'tip'])
        ->whereNumber('vendor')
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('shop/products/{product}/preview', [MusicController::class, 'preview'])
        ->whereNumber('product')
        ->middleware('throttle:120,1');
    Route::post('shop/products/{product}/plays', [MusicController::class, 'play'])
        ->whereNumber('product')
        ->middleware('throttle:120,1');
    Route::get('shop/products/{product}/related', [CatalogController::class, 'related']);
    Route::get('shop/products/{product}/access', [CatalogController::class, 'access']);
    Route::get('shop/products/{product}/reviews', [ReviewController::class, 'index']);
    Route::post('shop/products/{product}/reviews', [ReviewController::class, 'store'])
        ->middleware('throttle:reviews');
    Route::delete('shop/products/{product}/reviews', [ReviewController::class, 'destroy']);
    Route::get('shop/products/{product}', [CatalogController::class, 'show']);

    Route::get('shop/cart', [CartController::class, 'index']);
    Route::post('shop/cart', [CartController::class, 'store']);
    Route::patch('shop/cart/{cartItem}', [CartController::class, 'update']);
    Route::delete('shop/cart/{cartItem}', [CartController::class, 'destroy']);
    Route::delete('shop/cart', [CartController::class, 'clear']);

    Route::get('shop/wishlist', [WishlistController::class, 'index']);
    Route::post('shop/wishlist', [WishlistController::class, 'store']);
    Route::delete('shop/wishlist', [WishlistController::class, 'clear']);
    Route::delete('shop/wishlist/{product}', [WishlistController::class, 'destroy'])
        ->whereNumber('product');
    Route::post('shop/wishlist/{product}/move-to-cart', [WishlistController::class, 'moveToCart'])
        ->whereNumber('product');

    Route::get('shop/brands', [CatalogController::class, 'brands']);
    Route::get('shop/recently-viewed', [CatalogController::class, 'recentlyViewed']);

    Route::get('shop/my-reviews', [MyReviewController::class, 'index']);
    Route::post('shop/reviews/{review}/helpful', [ReviewInteractionController::class, 'markHelpful'])
        ->whereNumber('review');
    Route::delete('shop/reviews/{review}/helpful', [ReviewInteractionController::class, 'unmarkHelpful'])
        ->whereNumber('review');
    Route::post('shop/reviews/{review}/report', [ReviewInteractionController::class, 'report'])
        ->whereNumber('review')
        ->middleware('throttle:reviews');

    Route::get('shop/following', [ShopFollowController::class, 'index']);
    Route::post('shop/vendors/{vendor}/follow', [ShopFollowController::class, 'store']);
    Route::delete('shop/vendors/{vendor}/follow', [ShopFollowController::class, 'destroy']);

    Route::get('orders', [OrderController::class, 'index']);
    Route::post('orders', [OrderController::class, 'store'])
        ->middleware(['throttle:orders', 'idempotent']);
    Route::get('orders/{order}', [OrderController::class, 'show']);
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::post('orders/{order}/reorder', [OrderController::class, 'reorder']);
    Route::post('orders/{order}/pay', [OrderController::class, 'pay'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('orders/{order}/tracking', [OrderTrackingController::class, 'show']);
    Route::get('orders/{order}/returns', [ReturnController::class, 'indexForOrder']);
    Route::post('orders/{order}/returns', [ReturnController::class, 'store'])
        ->middleware('throttle:orders');

    Route::get('shop/returns', [ReturnController::class, 'index']);
    Route::get('shop/returns/{return}', [ReturnController::class, 'show']);
    Route::post('shop/returns/{return}/cancel', [ReturnController::class, 'cancel']);
    Route::post('shop/returns/{return}/ship', [ReturnController::class, 'ship']);

    Route::get('shop/vendors/{vendor}', [VendorController::class, 'publicShow']);

    Route::get('reseller/overview', [ResellerController::class, 'overview']);
    Route::get('reseller/catalogue', [ResellerController::class, 'catalogue']);
    Route::post('reseller/programs/{program}/join', [ResellerController::class, 'join'])
        ->whereNumber('program')
        ->middleware('idempotent');
    Route::post('reseller/links/{link}', [ResellerController::class, 'stop'])
        ->whereNumber('link');

    Route::get('membership/plans', [MembershipController::class, 'plans']);
    Route::get('membership', [MembershipController::class, 'show']);
    Route::post('membership/subscribe', [MembershipController::class, 'subscribe'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('membership/cancel', [MembershipController::class, 'cancel']);
    Route::post('membership/auto-renew', [MembershipController::class, 'autoRenew'])
        ->middleware('idempotent');

    Route::prefix('mingalarpar')->group(function () {
        Route::get('overview', [MingalarparController::class, 'overview']);
        Route::get('offers', [MingalarparController::class, 'offers']);
        Route::get('partners', [MingalarparController::class, 'partners']);
        Route::get('redemptions', [MingalarparController::class, 'redemptions']);
        Route::post('cards', [MingalarparController::class, 'purchase'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('cards/{card}/renew', [MingalarparController::class, 'renew'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('cards/{card}/cancel', [MingalarparController::class, 'cancel']);
        Route::post('cards/{card}/qr', [MingalarparController::class, 'qr']);

        Route::prefix('market')->middleware(EnsureMarketEnabled::class)->group(function () {
            Route::get('offers/{offer}/eligibility', [MarketOfferController::class, 'eligibility'])
                ->whereNumber('offer');
            Route::post('offers/{offer}/redeem', [MarketOfferController::class, 'redeem'])
                ->whereNumber('offer')
                ->middleware(['throttle:mingalarpar-redeem', 'idempotent']);

            Route::get('wallet', [MarketWalletController::class, 'index']);
            Route::get('recently-viewed', [MarketCatalogController::class, 'recentlyViewed']);

            Route::get('redemptions', [MarketRedemptionController::class, 'index']);
            Route::get('redemptions/{reference}', [MarketRedemptionController::class, 'show']);
            Route::post('redemptions/{reference}/cancel', [MarketRedemptionController::class, 'cancel']);

            Route::get('favorites', [MarketFavoriteController::class, 'index']);
            Route::post('favorites', [MarketFavoriteController::class, 'store']);
            Route::delete('favorites/{offer}', [MarketFavoriteController::class, 'destroy'])
                ->whereNumber('offer');

            Route::get('savings', [MarketSavingsController::class, 'index']);

            Route::prefix('merchant')->group(function () {
                Route::get('status', [MarketMerchantController::class, 'applicationStatus']);
                Route::post('apply', [MarketMerchantController::class, 'apply']);
                Route::get('profile', [MarketMerchantController::class, 'profile']);
                Route::put('profile', [MarketMerchantController::class, 'updateProfile']);

                Route::get('locations', [MarketMerchantController::class, 'locations']);
                Route::post('locations', [MarketMerchantController::class, 'storeLocation']);
                Route::patch('locations/{location}', [MarketMerchantController::class, 'updateLocation'])
                    ->whereNumber('location');
                Route::delete('locations/{location}', [MarketMerchantController::class, 'destroyLocation'])
                    ->whereNumber('location');

                Route::get('offers', [MarketMerchantController::class, 'offers']);
                Route::post('offers', [MarketMerchantController::class, 'storeOffer']);
                Route::get('offers/{offer}', [MarketMerchantController::class, 'showOffer'])
                    ->whereNumber('offer');
                Route::patch('offers/{offer}', [MarketMerchantController::class, 'updateOffer'])
                    ->whereNumber('offer');
                Route::delete('offers/{offer}', [MarketMerchantController::class, 'destroyOffer'])
                    ->whereNumber('offer');
                Route::post('offers/{offer}/submit', [MarketMerchantController::class, 'submitOffer'])
                    ->whereNumber('offer');

                Route::get('redemptions', [MarketMerchantController::class, 'redemptions']);
                Route::post('redemptions/validate', [MarketMerchantController::class, 'validateCoupon'])
                    ->middleware(['throttle:mingalarpar-validate', 'idempotent']);
                Route::post('redemptions/{reference}/complete', [MarketMerchantController::class, 'completeRedemption'])
                    ->middleware(['throttle:mingalarpar-validate', 'idempotent']);
                Route::post('redemptions/{reference}/void', [MarketMerchantController::class, 'voidRedemption']);

                Route::get('stats', [MarketMerchantController::class, 'stats']);
            });
        });

        Route::prefix('admin/market')->middleware('admin.api')->group(function () {
            Route::get('stats', [MarketAdminController::class, 'stats']);

            Route::get('categories', [MarketAdminController::class, 'categories']);
            Route::post('categories', [MarketAdminController::class, 'storeCategory']);
            Route::patch('categories/{category}', [MarketAdminController::class, 'updateCategory'])
                ->whereNumber('category');
            Route::delete('categories/{category}', [MarketAdminController::class, 'destroyCategory'])
                ->whereNumber('category');

            Route::get('merchants', [MarketAdminController::class, 'merchants']);
            Route::get('merchants/{merchant}', [MarketAdminController::class, 'merchant'])
                ->whereNumber('merchant');
            Route::post('merchants/{merchant}/approve', [MarketAdminController::class, 'approveMerchant'])
                ->whereNumber('merchant');
            Route::post('merchants/{merchant}/reject', [MarketAdminController::class, 'rejectMerchant'])
                ->whereNumber('merchant');
            Route::post('merchants/{merchant}/suspend', [MarketAdminController::class, 'suspendMerchant'])
                ->whereNumber('merchant');
            Route::post('merchants/{merchant}/reactivate', [MarketAdminController::class, 'reactivateMerchant'])
                ->whereNumber('merchant');

            Route::get('offers', [MarketAdminController::class, 'offers']);
            Route::get('offers/{offer}', [MarketAdminController::class, 'offer'])
                ->whereNumber('offer');
            Route::post('offers/{offer}/review', [MarketAdminController::class, 'reviewOffer'])
                ->whereNumber('offer');
            Route::post('offers/{offer}/feature', [MarketAdminController::class, 'featureOffer'])
                ->whereNumber('offer');

            Route::get('redemptions', [MarketAdminController::class, 'redemptions']);
            Route::post('redemptions/{redemption}/bill/approve', [MarketAdminController::class, 'approveRedemptionBill'])
                ->whereNumber('redemption');
            Route::post('redemptions/{redemption}/bill/reject', [MarketAdminController::class, 'rejectRedemptionBill'])
                ->whereNumber('redemption');
        });

        Route::prefix('partner')->group(function () {
            Route::get('/', [MingalarparPartnerController::class, 'summary']);
            Route::get('redemptions', [MingalarparPartnerController::class, 'redemptions']);
            Route::post('quote', [MingalarparPartnerController::class, 'quote']);
            Route::post('redeem', [MingalarparPartnerController::class, 'redeem'])
                ->middleware(['throttle:payments', 'idempotent']);
            Route::post('redemptions/{redemption}/void', [MingalarparPartnerController::class, 'void']);
        });

        Route::prefix('admin')->middleware('admin.api')->group(function () {
            Route::post('cards', [MingalarparAdminController::class, 'grant']);
            Route::post('partners', [MingalarparAdminController::class, 'upsertPartner']);
        });
    });

    Route::get('artist/studio', [ArtistStudioController::class, 'show']);
    Route::post('artist/apply', [ArtistStudioController::class, 'apply'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::patch('artist/profile', [ArtistStudioController::class, 'updateProfile']);

    Route::get('vendor', [VendorController::class, 'show']);
    Route::get('vendor/registration', [VendorController::class, 'registration']);
    Route::get('vendor/coupons', [VendorCouponController::class, 'index']);
    Route::post('vendor/coupons', [VendorCouponController::class, 'store'])->middleware('dedupe');
    Route::match(['put', 'patch'], 'vendor/coupons/{coupon}', [VendorCouponController::class, 'update'])
        ->whereNumber('coupon');
    Route::delete('vendor/coupons/{coupon}', [VendorCouponController::class, 'destroy'])
        ->whereNumber('coupon');
    Route::post('vendor/coupons/{coupon}/toggle', [VendorCouponController::class, 'toggle'])
        ->whereNumber('coupon');
    Route::post('vendor', [VendorController::class, 'store']);
    Route::patch('vendor', [VendorController::class, 'update']);
    Route::post('vendor/logo', [VendorController::class, 'uploadLogo'])
        ->middleware('throttle:media');
    Route::delete('vendor/logo', [VendorController::class, 'destroyLogo']);
    Route::post('vendor/nrc', [VendorController::class, 'uploadNrc'])
        ->middleware('throttle:media');
    Route::delete('vendor/nrc', [VendorController::class, 'destroyNrc']);

    Route::get('vendor/publishers', [VendorRoyaltyController::class, 'publishers']);

    Route::get('books/submissions/publishers', [ContributorBookController::class, 'publishers']);
    Route::get('books/submissions', [ContributorBookController::class, 'index']);
    Route::post('books/submissions', [ContributorBookController::class, 'store'])->middleware('dedupe');
    Route::patch('books/submissions/{product}', [ContributorBookController::class, 'update'])->middleware('dedupe');
    Route::delete('books/submissions/{product}', [ContributorBookController::class, 'destroy']);
    Route::post('books/submissions/{product}/file', [ContributorBookController::class, 'uploadFile'])
        ->middleware('throttle:media');
    Route::delete('books/submissions/{product}/file', [ContributorBookController::class, 'deleteFile']);
    Route::post('books/submissions/{product}/cover', [ContributorBookController::class, 'uploadCover'])
        ->middleware('throttle:media');
    Route::post('books/submissions/{product}/submit', [ContributorBookController::class, 'submit'])
        ->middleware('dedupe');
    Route::get('books/submissions/{product}/royalty', [ContributorBookController::class, 'royalty']);
    Route::put('books/submissions/{product}/royalty', [ContributorBookController::class, 'updateRoyalty'])
        ->middleware('dedupe');

    // The reading doors: the shelved front page, a shelf or an author in full, one
    // book with its access and bookmark, the free claim and the recently viewed strip.
    Route::get('books/home', [EbookLibraryController::class, 'home']);
    Route::get('books/shelves/{shelf}', [EbookLibraryController::class, 'shelf'])->where('shelf', '[a-z0-9-]+');
    Route::get('books/authors', [EbookLibraryController::class, 'authors']);
    Route::get('books/authors/{author}', [EbookLibraryController::class, 'author'])->where('author', '[^/]+');
    Route::get('books/recent', [EbookLibraryController::class, 'recent']);
    Route::delete('books/recent', [EbookLibraryController::class, 'clearRecent']);
    Route::get('books/progress', [EbookLibraryController::class, 'libraryProgress']);
    Route::get('books/{product}', [EbookLibraryController::class, 'show'])->whereNumber('product');
    // Claiming is idempotent by the unique (user, product) grant, so a double tap is
    // simply the same answer twice rather than a request to swallow.
    Route::post('books/{product}/claim', [EbookLibraryController::class, 'claim'])
        ->whereNumber('product');
    Route::get('books/{product}/sample', [EbookLibraryController::class, 'sample'])
        ->whereNumber('product')
        ->middleware('throttle:120,1');
    Route::get('books/{product}/progress', [EbookLibraryController::class, 'progress'])->whereNumber('product');
    Route::put('books/{product}/progress', [EbookLibraryController::class, 'updateProgress'])
        ->whereNumber('product')
        ->middleware('throttle:120,1');

    // Everything the e-book shelf writes: borrowing (a wallet movement, so idempotent — a
    // double tap on "read this" must not charge a fortnight twice), the marks and positions a
    // reader leaves, the offline ledger, and following a serial. Page position is written on a
    // timer by some clients, so the reader's own calls get their own throttle rather than
    // sharing the general user-api budget.
    Route::prefix('ebooks')->middleware(EnsureEBooksEnabled::class)->group(function () {
        Route::get('shelf', [EBookStoreController::class, 'shelf']);
        Route::get('updates', [EBookSeriesController::class, 'updates']);
        Route::get('rentals', [EBookRentalController::class, 'index']);
        Route::get('offline', [EBookReaderController::class, 'offline']);
        Route::delete('offline/{download}', [EBookReaderController::class, 'forgetOffline'])
            ->whereNumber('download');

        Route::get('reader/settings', [EBookReaderController::class, 'settings']);
        Route::put('reader/settings', [EBookReaderController::class, 'saveSettings'])
            ->middleware('throttle:120,1');

        Route::patch('marks/{annotation}', [EBookReaderController::class, 'updateMark'])->whereNumber('annotation');
        Route::delete('marks/{annotation}', [EBookReaderController::class, 'deleteMark'])->whereNumber('annotation');

        Route::post('rentals/{rental}/renew', [EBookRentalController::class, 'renew'])
            ->whereNumber('rental')
            ->middleware('idempotent');
        Route::delete('rentals/{rental}', [EBookRentalController::class, 'destroy'])
            ->whereNumber('rental')
            ->middleware('idempotent');

        Route::get('{product}/marks', [EBookReaderController::class, 'marks'])->whereNumber('product');
        Route::post('{product}/marks', [EBookReaderController::class, 'addMark'])
            ->whereNumber('product')
            ->middleware('throttle:120,1');
        Route::get('{product}/progress', [EBookReaderController::class, 'progress'])->whereNumber('product');
        Route::put('{product}/progress', [EBookReaderController::class, 'saveProgress'])
            ->whereNumber('product')
            ->middleware('throttle:120,1');
        Route::get('{product}/listening', [EBookReaderController::class, 'listening'])->whereNumber('product');
        Route::put('{product}/listening', [EBookReaderController::class, 'saveListening'])
            ->whereNumber('product')
            ->middleware('throttle:120,1');
        Route::post('{product}/offline', [EBookReaderController::class, 'recordOffline'])
            ->whereNumber('product')
            ->middleware('throttle:120,1');
        Route::post('{product}/rentals', [EBookRentalController::class, 'store'])
            ->whereNumber('product')
            ->middleware('idempotent');
        Route::post('{product}/print/order', [EBookPrintController::class, 'order'])
            ->whereNumber('product')
            ->middleware('idempotent');
        Route::get('cart/print', [EBookPrintController::class, 'cart']);

        Route::post('series/{series}/follow', [EBookSeriesController::class, 'follow'])->whereNumber('series');
        Route::delete('series/{series}/follow', [EBookSeriesController::class, 'unfollow'])->whereNumber('series');
        Route::post('series/{series}/mute', [EBookSeriesController::class, 'mute'])->whereNumber('series');
        Route::post('episodes/{episode}/read', [EBookSeriesController::class, 'read'])
            ->whereNumber('episode')
            ->middleware('throttle:240,1');
    });

    Route::get('vendor/products', [VendorProductController::class, 'index']);
    Route::post('vendor/products', [VendorProductController::class, 'store']);
    Route::get('vendor/products/{product}/royalty', [VendorRoyaltyController::class, 'show']);
    Route::put('vendor/products/{product}/royalty', [VendorRoyaltyController::class, 'update']);
    Route::patch('vendor/products/{product}', [VendorProductController::class, 'update']);
    Route::delete('vendor/products/{product}', [VendorProductController::class, 'destroy']);
    Route::post('vendor/products/{product}/file', [VendorProductController::class, 'uploadFile'])
        ->middleware('throttle:media');
    Route::delete('vendor/products/{product}/file', [VendorProductController::class, 'deleteFile']);
    Route::post('vendor/products/{product}/preview', [VendorProductController::class, 'uploadPreview'])
        ->middleware('throttle:media');
    Route::delete('vendor/products/{product}/preview', [VendorProductController::class, 'deletePreview']);
    Route::post('vendor/products/{product}/image', [VendorProductController::class, 'uploadImage'])
        ->middleware('throttle:media');
    Route::delete('vendor/products/{product}/image', [VendorProductController::class, 'deleteImage']);
    Route::post('vendor/products/{product}/images', [VendorProductController::class, 'uploadGalleryImage'])
        ->middleware('throttle:media');
    Route::delete('vendor/products/{product}/images/{image}', [VendorProductController::class, 'deleteGalleryImage'])
        ->whereNumber('image');
    Route::post('vendor/products/{product}/variants', [VendorProductController::class, 'storeVariant']);
    Route::patch('vendor/products/{product}/variants/{variant}', [VendorProductController::class, 'updateVariant'])
        ->whereNumber('variant');
    Route::delete('vendor/products/{product}/variants/{variant}', [VendorProductController::class, 'destroyVariant'])
        ->whereNumber('variant');

    Route::get('vendor/products/{product}/option-groups', [VendorProductOptionController::class, 'index']);
    Route::post('vendor/products/{product}/option-groups', [VendorProductOptionController::class, 'storeGroup']);
    Route::patch('vendor/products/{product}/option-groups/{group}', [VendorProductOptionController::class, 'updateGroup'])
        ->whereNumber('group');
    Route::delete('vendor/products/{product}/option-groups/{group}', [VendorProductOptionController::class, 'destroyGroup'])
        ->whereNumber('group');
    Route::post('vendor/products/{product}/option-groups/{group}/options', [VendorProductOptionController::class, 'storeOption'])
        ->whereNumber('group');
    Route::patch('vendor/products/{product}/option-groups/{group}/options/{option}', [VendorProductOptionController::class, 'updateOption'])
        ->whereNumber(['group', 'option']);
    Route::delete('vendor/products/{product}/option-groups/{group}/options/{option}', [VendorProductOptionController::class, 'destroyOption'])
        ->whereNumber(['group', 'option']);

    Route::get('vendor/orders', [VendorOrderController::class, 'index']);
    Route::get('vendor/orders/{order}', [VendorOrderController::class, 'show']);

    Route::get('vendor/reseller', [VendorResellerController::class, 'index']);
    Route::post('vendor/reseller', [VendorResellerController::class, 'store'])
        ->middleware('idempotent');
    Route::patch('vendor/reseller/{program}', [VendorResellerController::class, 'update'])
        ->whereNumber('program');
    Route::post('vendor/reseller/{program}/close', [VendorResellerController::class, 'close'])
        ->whereNumber('program');
    Route::post('vendor/reseller/{program}/reopen', [VendorResellerController::class, 'reopen'])
        ->whereNumber('program');

    Route::get('vendor/menu-categories', [VendorMenuCategoryController::class, 'index']);
    Route::post('vendor/menu-categories', [VendorMenuCategoryController::class, 'store']);
    Route::patch('vendor/menu-categories/{menuCategory}', [VendorMenuCategoryController::class, 'update'])
        ->whereNumber('menuCategory');
    Route::delete('vendor/menu-categories/{menuCategory}', [VendorMenuCategoryController::class, 'destroy'])
        ->whereNumber('menuCategory');

    Route::get('vendor/restaurant', [VendorRestaurantController::class, 'show']);
    Route::patch('vendor/restaurant', [VendorRestaurantController::class, 'update']);
    Route::get('vendor/restaurant/stats', [VendorRestaurantController::class, 'stats']);
    Route::get('vendor/restaurant/orders', [VendorRestaurantController::class, 'queue']);
    Route::post('vendor/restaurant/orders/{order}/status', [VendorRestaurantController::class, 'transition']);
    Route::post('vendor/restaurant/orders/{order}/reject', [VendorRestaurantController::class, 'reject'])
        ->middleware('throttle:orders');

    Route::get('business/plans', [BusinessAccountController::class, 'plans']);
    Route::get('business/addons', [BusinessAccountController::class, 'addons']);
    Route::get('business/account', [BusinessAccountController::class, 'show']);
    Route::post('business/account/subscribe', [BusinessAccountController::class, 'subscribe'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('business/account/cancel', [BusinessAccountController::class, 'cancel']);
    Route::patch('business/account/auto-renew', [BusinessAccountController::class, 'updateAutoRenew']);
    Route::post('business/account/renew', [BusinessAccountController::class, 'renew'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('business/payments', [BusinessAccountController::class, 'payments']);
    Route::post('business/account/addons', [BusinessAccountController::class, 'purchaseAddon'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::get('business/broadcasts', [BusinessBroadcastController::class, 'index']);
    Route::post('business/broadcasts', [BusinessBroadcastController::class, 'store']);
    Route::patch('business/broadcasts/{broadcast}', [BusinessBroadcastController::class, 'update'])
        ->whereNumber('broadcast');
    Route::post('business/broadcasts/{broadcast}/send', [BusinessBroadcastController::class, 'send'])
        ->whereNumber('broadcast');
    Route::post('business/broadcasts/{broadcast}/cancel', [BusinessBroadcastController::class, 'cancel'])
        ->whereNumber('broadcast');
    Route::get('business/analytics', [BusinessAnalyticsController::class, 'show']);
    Route::get('business/analytics/export', [BusinessAnalyticsController::class, 'export']);
    Route::post('vendor/orders/{order}/fulfillment', [VendorOrderController::class, 'updateFulfillment'])
        ->middleware('throttle:orders');

    Route::get('vendor/returns', [VendorReturnController::class, 'index']);
    Route::get('vendor/returns/{return}', [VendorReturnController::class, 'show']);
    Route::post('vendor/returns/{return}/approve', [VendorReturnController::class, 'approve']);
    Route::post('vendor/returns/{return}/reject', [VendorReturnController::class, 'reject']);
    Route::post('vendor/returns/{return}/receive', [VendorReturnController::class, 'receive']);

    Route::get('vendor/inventory', [VendorInventoryController::class, 'index']);
    Route::get('vendor/products/{product}/inventory/history', [VendorInventoryController::class, 'history']);
    Route::get('vendor/products/{product}/inventory', [VendorInventoryController::class, 'show']);
    Route::post('vendor/products/{product}/inventory', [VendorInventoryController::class, 'adjust']);
    Route::get('vendor/analytics', [VendorAnalyticsController::class, 'show']);

    Route::middleware('admin.api')->group(function () {
        Route::get('admin/shop/returns', [AdminReturnController::class, 'index']);
        Route::get('admin/shop/returns/{return}', [AdminReturnController::class, 'show']);
        Route::post('admin/shop/returns/{return}/refund', [AdminReturnController::class, 'refund']);
        Route::post('admin/shop/returns/{return}/reject', [AdminReturnController::class, 'reject']);
        Route::post('admin/shop/returns/{return}/approve', [AdminReturnController::class, 'approve']);
        Route::post('admin/shop/returns/{return}/receive', [AdminReturnController::class, 'receive']);

        Route::prefix('admin/pointbid')->group(function () {
            Route::get('/', [PointBidAdminController::class, 'summary']);
            Route::get('offers', [PointBidAdminController::class, 'offers']);
            Route::get('transactions', [PointBidAdminController::class, 'transactions']);
            Route::get('transactions/{transaction}', [PointBidAdminController::class, 'transaction'])
                ->whereNumber('transaction');
            Route::get('predictions', [PointBidAdminController::class, 'predictions']);
            Route::get('predictions/{prediction}', [PointBidAdminController::class, 'prediction'])
                ->whereNumber('prediction');
            Route::get('auctions', [PointBidAdminController::class, 'auctions']);
            Route::get('auctions/{auction}', [PointBidAdminController::class, 'auction'])
                ->whereNumber('auction');
            Route::get('gamification', [PointBidAdminController::class, 'gamification']);
            Route::get('audit', [PointBidAdminController::class, 'audit']);
            Route::get('reviews', [PointBidReviewController::class, 'index']);
            Route::patch('reviews/{review}/visibility', [PointBidReviewController::class, 'visibility'])
                ->whereNumber('review');
            Route::get('disputes', [PointBidAdminController::class, 'disputes']);
            Route::get('disputes/{dispute}', [PointBidAdminController::class, 'dispute'])
                ->whereNumber('dispute');
            Route::post('disputes/{dispute}/claim', [PointBidAdminController::class, 'claimDispute'])
                ->whereNumber('dispute');
            Route::post('disputes/{dispute}/resolve', [PointBidAdminController::class, 'resolveDispute'])
                ->whereNumber('dispute')
                ->middleware(['throttle:payments', 'idempotent']);
            Route::post('disputes/{dispute}/dismiss', [PointBidAdminController::class, 'dismissDispute'])
                ->whereNumber('dispute')
                ->middleware('idempotent');
            Route::post('disputes/{dispute}/notes', [PointBidAdminController::class, 'disputeNote'])
                ->whereNumber('dispute');
            Route::patch('reviews/{review}/visibility', [PointBidReviewController::class, 'visibility'])
                ->whereNumber('review');
        });
    });

    Route::get('moments', [MomentController::class, 'feed']);
    Route::get('moments/new-count', [MomentController::class, 'newCount']);
    Route::get('moments/friends', [MomentController::class, 'friends']);
    Route::post('moments/seen', [MomentController::class, 'markSeen']);
    Route::get('moments/media/{media}', [MomentController::class, 'streamMedia'])
        ->whereNumber('media');
    Route::post('moments', [MomentController::class, 'store'])
        ->middleware('throttle:moments');
    Route::get('moments/{moment}', [MomentController::class, 'show']);
    Route::patch('moments/{moment}', [MomentController::class, 'update']);
    Route::post('moments/{moment}/edit', [MomentController::class, 'update'])
        ->middleware('throttle:moments');
    Route::delete('moments/{moment}', [MomentController::class, 'destroy']);
    Route::delete('moments/{moment}/media/{media}', [MomentController::class, 'destroyMedia']);
    Route::post('moments/{moment}/like', [MomentInteractionController::class, 'like'])
        ->middleware('throttle:moment-taps');
    Route::delete('moments/{moment}/like', [MomentInteractionController::class, 'unlike'])
        ->middleware('throttle:moment-taps');
    Route::post('moments/{moment}/view', [MomentInteractionController::class, 'view'])
        ->middleware('throttle:moment-taps');
    Route::get('moments/{moment}/viewers', [MomentInteractionController::class, 'viewers']);
    Route::get('moments/{moment}/comments', [MomentInteractionController::class, 'comments']);
    Route::post('moments/{moment}/comments', [MomentInteractionController::class, 'comment'])
        ->middleware('throttle:moments');
    Route::delete('moments/{moment}/comments/{comment}', [MomentInteractionController::class, 'deleteComment'])
        ->middleware('throttle:moments');
    Route::post('moments/{moment}/pin', [MomentController::class, 'pin'])
        ->middleware('throttle:moment-taps');
    Route::delete('moments/{moment}/pin', [MomentController::class, 'unpin'])
        ->middleware('throttle:moment-taps');
    Route::get('users/{user}/moments', [MomentController::class, 'userMoments']);

    // Publishing video costs storage and a moderation queue, so the upload door is
    // signed in, rate limited on its own, and the clip's own audience rules still
    // decide who may read the bytes back.
    Route::prefix('shorts')->middleware(EnsureShortsEnabled::class)->group(function () {
        Route::post('/', [ShortController::class, 'store'])
            ->middleware('throttle:shorts-writes');
        Route::patch('{short}', [ShortController::class, 'update'])
            ->whereNumber('short');
        Route::post('{short}/edit', [ShortController::class, 'update'])
            ->whereNumber('short')
            ->middleware('throttle:shorts-writes');
        Route::delete('{short}', [ShortController::class, 'destroy'])
            ->whereNumber('short');
        Route::post('{short}/like', [ShortInteractionController::class, 'like'])
            ->whereNumber('short');
        Route::delete('{short}/like', [ShortInteractionController::class, 'unlike'])
            ->whereNumber('short');
        Route::post('{short}/comments', [ShortInteractionController::class, 'comment'])
            ->whereNumber('short')
            ->middleware('throttle:shorts-comments');
        Route::delete('{short}/comments/{comment}', [ShortInteractionController::class, 'deleteComment'])
            ->whereNumber('short')
            ->whereNumber('comment');
        Route::post('{short}/share', [ShortInteractionController::class, 'share'])
            ->whereNumber('short');
        Route::post('creators/{creator}/follow', [ShortInteractionController::class, 'follow'])
            ->whereNumber('creator');
        Route::delete('creators/{creator}/follow', [ShortInteractionController::class, 'unfollow'])
            ->whereNumber('creator');

        // A tip leaves the fan's wallet the moment it is accepted, so it is signed in,
        // throttled harder than a comment, and answered with the new balance.
        Route::post('{short}/tip', [ShortEarningController::class, 'tip'])
            ->whereNumber('short')
            ->middleware('throttle:shorts-tips');
        Route::get('creator/earnings', [ShortEarningController::class, 'studio']);
    });

    // Atutu cannot see inside a game it does not host, so a number arrives as a claim
    // and waits for a human. Being signed in is what makes a claim checkable at all:
    // it is read against that member's own play sessions.
    Route::prefix('games')->middleware(EnsureGamesEnabled::class)->group(function () {
        Route::get('scores/mine', [GamesHubController::class, 'claims']);
        Route::post('{game:slug}/scores', [GamesHubController::class, 'claim'])
            ->where('game', '[a-z0-9-]+')
            ->middleware('throttle:games-claims');
    });

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/counts', [NotificationController::class, 'counts']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::get('notifications/{notification}', [NotificationController::class, 'show'])
        ->whereNumber('notification');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])
        ->whereNumber('notification');
    Route::delete('notifications/{notification}', [NotificationController::class, 'destroy'])
        ->whereNumber('notification');

    Route::get('reports', [ReportController::class, 'index']);
    Route::get('reports/mine', [ReportController::class, 'index']);
    Route::post('reports', [ReportController::class, 'store'])
        ->middleware('throttle:reports');

    Route::prefix('events')->middleware(EnsureLiveEnabled::class)->group(function () {
        Route::post('{event:slug}/live/cue', [EventLiveController::class, 'cue'])
            ->where('event', '[a-z0-9-]+')
            ->middleware('throttle:'.max(1, (int) config('atutu.live.cue_per_minute', 10)).',1');
    });

    Route::prefix('awards')->middleware(EnsureAwardsEnabled::class)->group(function () {
        // A member's own reads sit two segments deep on purpose: the public catalogue
        // answers `awards/{edition:slug}`, and a single word like `my-votes` is a valid
        // slug, so the router would hand it to a ceremony page that does not exist.
        Route::get('my/votes', [BallotController::class, 'mine']);
        Route::get('my/impact', [AwardFeedController::class, 'impact']);

        // The application pipeline is registered ahead of the `{edition:slug}` reads below:
        // `applications` is a legal slug, so a filing route declared after them would be
        // swallowed by a ceremony page that does not exist. The list reads are two segments
        // deep for the same reason — `GET awards/applications` alone is a slug the catalogue
        // claims first, and the member would be served a 404 for a screen they own.
        Route::prefix('applications')->group(function () {
            Route::get('meta', [AwardApplicationController::class, 'meta']);
            Route::get('mine', [AwardApplicationController::class, 'mine']);
            Route::post('/', [AwardApplicationController::class, 'store'])
                ->middleware(['throttle:awards-applications', 'idempotent']);

            Route::prefix('{application}')->whereNumber('application')->group(function () {
                Route::get('/', [AwardApplicationController::class, 'show']);
                Route::get('timeline', [AwardApplicationController::class, 'timeline']);
                // A correction is a new revision of the same filing, so the answer the
                // member first gave stays readable underneath the one they sent back.
                Route::patch('/', [AwardApplicationController::class, 'update'])
                    ->middleware(['throttle:awards-applications', 'idempotent']);
                Route::post('withdraw', [AwardApplicationController::class, 'withdraw'])
                    ->middleware(['throttle:awards-applications', 'idempotent']);
                Route::post('documents', [AwardApplicationController::class, 'addDocument'])
                    ->middleware(['throttle:awards-applications', 'idempotent']);
                Route::delete('documents/{document}', [AwardApplicationController::class, 'removeDocument'])
                    ->whereNumber('document')
                    ->middleware('idempotent');
                // One row per member per entry behind a unique index, so a retried click
                // returns the same count instead of a bigger one.
                Route::post('support', [AwardApplicationController::class, 'support'])
                    ->middleware(['throttle:awards-nominations', 'idempotent']);
                Route::delete('support', [AwardApplicationController::class, 'unsupport'])
                    ->middleware('idempotent');
            });
        });

        // Evidence has no public path — the disk is private and this is the only door.
        Route::get('applications/evidence/{document}', [AwardApplicationController::class, 'evidence'])
            ->whereNumber('document')
            ->name('awards.applications.evidence');

        Route::get('my/recognitions', [AwardApplicationController::class, 'recognitions']);

        Route::post('vote', [BallotController::class, 'vote'])
            ->middleware(['throttle:awards-votes', 'idempotent']);
        Route::get('{edition:slug}/ballot', [BallotController::class, 'ballot'])
            ->where('edition', '[a-z0-9-]+');
        Route::post('{edition:slug}/nominations', [BallotController::class, 'nominate'])
            ->where('edition', '[a-z0-9-]+')
            ->middleware(['throttle:awards-nominations', 'idempotent']);
        // Both of these answers are partly about the member reading them — which
        // nominations are mine, where I sit on the board — so they are never cached.
        Route::get('{edition:slug}/nominations', [AwardFeedController::class, 'nominations'])
            ->where('edition', '[a-z0-9-]+');
        Route::get('{edition:slug}/supporters', [AwardFeedController::class, 'supporters'])
            ->where('edition', '[a-z0-9-]+');
    });

    Route::prefix('stays')->middleware(EnsureBookingsEnabled::class)->group(function () {
        Route::get('bookings', [StayBookingController::class, 'index']);
        Route::get('provider/bookings', [StayBookingController::class, 'providerIndex']);
        Route::post('properties/{property:slug}/bookings', [StayBookingController::class, 'store'])
            ->where('property', '[a-z0-9-]+')
            ->middleware(['throttle:booking-writes', 'idempotent']);
        Route::get('bookings/{stay}', [StayBookingController::class, 'show'])
            ->whereNumber('stay');
        Route::post('bookings/{stay}/cancel', [StayBookingController::class, 'cancel'])
            ->whereNumber('stay')
            ->middleware(['throttle:booking-writes', 'idempotent']);
        Route::post('bookings/{stay}/review', [StayBookingController::class, 'review'])
            ->whereNumber('stay')
            ->middleware('throttle:booking-writes');
        Route::post('bookings/{stay}/check-in', [StayBookingController::class, 'checkIn'])
            ->whereNumber('stay')
            ->middleware('throttle:booking-writes');
        Route::post('bookings/{stay}/check-out', [StayBookingController::class, 'checkOut'])
            ->whereNumber('stay')
            ->middleware('throttle:booking-writes');
    });

    Route::prefix('tickets')->middleware(EnsureTicketsEnabled::class)->group(function () {
        Route::get('orders', [TicketOrderController::class, 'index']);
        Route::post('events/{event:slug}/orders', [TicketOrderController::class, 'store'])
            ->where('event', '[a-z0-9-]+')
            ->middleware(['throttle:ticket-writes', 'idempotent']);
        Route::get('orders/{order}', [TicketOrderController::class, 'show'])
            ->whereNumber('order');
        Route::post('orders/{order}/cancel', [TicketOrderController::class, 'cancel'])
            ->whereNumber('order')
            ->middleware(['throttle:ticket-writes', 'idempotent']);
        Route::get('mine', [TicketOrderController::class, 'tickets']);
        Route::get('codes/{code}', [TicketOrderController::class, 'showTicket'])
            ->where('code', '[A-Za-z0-9]{6,40}');

        Route::prefix('organizer')->group(function () {
            Route::get('events', [TicketOrganizerController::class, 'events']);
            Route::get('events/{event}', [TicketOrganizerController::class, 'event'])
                ->whereNumber('event');
            Route::get('events/{event}/orders', [TicketOrganizerController::class, 'orders'])
                ->whereNumber('event');
            Route::post('events/{event}/check-in', [TicketOrganizerController::class, 'checkIn'])
                ->whereNumber('event')
                ->middleware('throttle:ticket-writes');
            Route::post('events/{event}/settle', [TicketOrganizerController::class, 'settle'])
                ->whereNumber('event')
                ->middleware('throttle:ticket-writes');
            Route::post('orders/{order}/refund', [TicketOrganizerController::class, 'refund'])
                ->whereNumber('order')
                ->middleware(['throttle:ticket-writes', 'idempotent']);
        });
    });

    Route::prefix('dining')->middleware(EnsureDiningEnabled::class)->group(function () {
        Route::get('reservations', [DiningReservationController::class, 'index']);
        Route::get('provider/reservations', [DiningReservationController::class, 'providerIndex']);
        Route::post('venues/{venue:slug}/reservations', [DiningReservationController::class, 'store'])
            ->where('venue', '[a-z0-9-]+')
            ->middleware(['throttle:dining-writes', 'idempotent']);
        Route::get('reservations/{reservation}', [DiningReservationController::class, 'show'])
            ->whereNumber('reservation');
        Route::post('reservations/{reservation}/cancel', [DiningReservationController::class, 'cancel'])
            ->whereNumber('reservation')
            ->middleware(['throttle:dining-writes', 'idempotent']);
        Route::post('reservations/{reservation}/seat', [DiningReservationController::class, 'seat'])
            ->whereNumber('reservation')
            ->middleware('throttle:dining-writes');
        Route::post('reservations/{reservation}/complete', [DiningReservationController::class, 'complete'])
            ->whereNumber('reservation')
            ->middleware('throttle:dining-writes');
    });

    Route::prefix('cinema')->middleware(EnsureCinemaEnabled::class)->group(function () {
        Route::get('orders', [CinemaOrderController::class, 'index']);
        Route::post('showtimes/{showtime}/orders', [CinemaOrderController::class, 'store'])
            ->whereNumber('showtime')
            ->middleware(['throttle:cinema-writes', 'idempotent']);
        Route::get('orders/{order}', [CinemaOrderController::class, 'show'])
            ->whereNumber('order');
        Route::post('orders/{order}/cancel', [CinemaOrderController::class, 'cancel'])
            ->whereNumber('order')
            ->middleware(['throttle:cinema-writes', 'idempotent']);
        Route::get('tickets', [CinemaOrderController::class, 'tickets']);
        Route::get('tickets/{code}', [CinemaOrderController::class, 'showTicket'])
            ->where('code', '[A-Za-z0-9]{6,40}');

        Route::get('watchlist', [CinemaWatchlistController::class, 'index']);
        Route::post('watchlist', [CinemaWatchlistController::class, 'store'])
            ->middleware('throttle:cinema-writes');
        Route::post('watchlist/toggle', [CinemaWatchlistController::class, 'toggle'])
            ->middleware('throttle:cinema-writes');
        Route::delete('watchlist/{movie:slug}', [CinemaWatchlistController::class, 'destroy'])
            ->where('movie', '[a-z0-9-]+');

        Route::get('waitlist', [CinemaWaitlistController::class, 'index']);
        Route::post('showtimes/{showtime}/waitlist', [CinemaWaitlistController::class, 'store'])
            ->whereNumber('showtime')
            ->middleware('throttle:cinema-writes');
        Route::delete('showtimes/{showtime}/waitlist', [CinemaWaitlistController::class, 'destroy'])
            ->whereNumber('showtime')
            ->middleware('throttle:cinema-writes');

        Route::get('provider/dashboard', [CinemaProviderController::class, 'dashboard']);
        Route::post('provider/showtimes', [CinemaProviderController::class, 'storeShowtime'])
            ->middleware(['throttle:cinema-writes', 'idempotent']);
        Route::post('provider/showtimes/{showtime}/reschedule', [CinemaProviderController::class, 'reschedule'])
            ->whereNumber('showtime')
            ->middleware(['throttle:cinema-writes', 'idempotent']);
        Route::post('provider/showtimes/{showtime}/cancel', [CinemaProviderController::class, 'cancel'])
            ->whereNumber('showtime')
            ->middleware(['throttle:cinema-writes', 'idempotent']);

        Route::get('provider/showtimes', [CinemaOrderController::class, 'providerShowtimes']);
        Route::get('showtimes/{showtime}/orders', [CinemaOrderController::class, 'providerOrders'])
            ->whereNumber('showtime');
        Route::post('showtimes/{showtime}/check-in', [CinemaOrderController::class, 'checkIn'])
            ->whereNumber('showtime')
            ->middleware('throttle:cinema-writes');
        Route::post('showtimes/{showtime}/settle', [CinemaOrderController::class, 'settle'])
            ->whereNumber('showtime')
            ->middleware('throttle:cinema-writes');
    });

    Route::middleware(EnsureToursEnabled::class)->group(function () {
        Route::post('tours/{tour:slug}/bookings', [TourBookingController::class, 'store'])
            ->where('tour', '[a-z0-9-]+')
            ->middleware(['throttle:tour-writes', 'idempotent']);
        Route::get('tour-bookings', [TourBookingController::class, 'index']);
        Route::get('tour-bookings/provider', [TourBookingController::class, 'providerIndex']);
        Route::get('tour-bookings/{booking}', [TourBookingController::class, 'show'])
            ->whereNumber('booking');
        Route::post('tour-bookings/{booking}/cancel', [TourBookingController::class, 'cancel'])
            ->whereNumber('booking')
            ->middleware(['throttle:tour-writes', 'idempotent']);
        Route::post('tour-bookings/{booking}/complete', [TourBookingController::class, 'complete'])
            ->whereNumber('booking')
            ->middleware('throttle:tour-writes');
    });

    Route::prefix('wellness')->middleware(EnsureWellnessEnabled::class)->group(function () {
        Route::get('appointments', [WellnessAppointmentController::class, 'index']);
        Route::get('provider/appointments', [WellnessAppointmentController::class, 'providerIndex']);
        Route::post('venues/{venue:slug}/appointments', [WellnessAppointmentController::class, 'store'])
            ->where('venue', '[a-z0-9-]+')
            ->middleware(['throttle:wellness-writes', 'idempotent']);
        Route::get('appointments/{appointment}', [WellnessAppointmentController::class, 'show'])
            ->whereNumber('appointment');
        Route::post('appointments/{appointment}/cancel', [WellnessAppointmentController::class, 'cancel'])
            ->whereNumber('appointment')
            ->middleware(['throttle:wellness-writes', 'idempotent']);
        Route::post('appointments/{appointment}/check-in', [WellnessAppointmentController::class, 'checkIn'])
            ->whereNumber('appointment')
            ->middleware('throttle:wellness-writes');
        Route::post('appointments/{appointment}/complete', [WellnessAppointmentController::class, 'complete'])
            ->whereNumber('appointment')
            ->middleware('throttle:wellness-writes');
    });

    /*
     * Business Suite. A workspace is chosen from the caller's own seats — the
     * X-Atutu-Workspace header or workspace_id — so no route below ever trusts a
     * tenant id that arrived with the payload. Creating and listing workspaces sit
     * outside the middleware because the first call has no workspace yet.
     */
    Route::prefix('suite')->group(function () {
        Route::get('/', [SuiteController::class, 'index']);
        Route::get('apps', [SuiteController::class, 'apps']);
        Route::get('workspaces', [SuiteController::class, 'workspaces']);
        Route::post('workspaces', [SuiteController::class, 'storeWorkspace']);

        /*
         * The plans a workspace buys its apps with. Readable before a seat exists —
         * a price list is not tenant data — but writing needs one, checked below.
         */
        Route::get('plans', [SuiteBillingController::class, 'plans']);

        // The browser suite answers to a session, not to this token, so a desk
        // holding one asks for a ticket to hand its member over with.
        Route::post('web-entry', [SuiteController::class, 'webEntry']);

        /*
         * The built-in guide. On the plain workspace gate rather than an app gate:
         * an entitlement check would put a paywall between a person and the answer
         * to "how do I subscribe?". Nothing it says comes from outside this
         * codebase, and every link in an answer is refused unless the asking seat
         * may open it, so no reply can carry a figure that seat cannot already see.
         */
        Route::prefix('assistant')->middleware('suite.workspace')->group(function () {
            Route::get('topics', [AssistantApiController::class, 'topics']);
            Route::post('ask', [AssistantApiController::class, 'ask'])
                // Each answer reads its figures live, so a held-down key is worth
                // limiting on its own rather than on the whole user API's budget.
                ->middleware('throttle:40,1');
        });

        Route::middleware('suite.workspace')->group(function () {
            Route::get('subscription', [SuiteBillingController::class, 'show']);
            Route::post('subscription', [SuiteBillingController::class, 'subscribe'])
                ->middleware(['throttle:payments', 'idempotent']);
            Route::post('subscription/renew', [SuiteBillingController::class, 'renew'])
                ->middleware(['throttle:payments', 'idempotent']);
            Route::post('subscription/cancel', [SuiteBillingController::class, 'cancel'])
                ->middleware(['throttle:payments', 'idempotent']);

            Route::patch('workspace', [SuiteController::class, 'updateWorkspace']);
            Route::get('members', [SuiteController::class, 'members']);
            Route::post('members', [SuiteController::class, 'invite']);
            Route::patch('members/{member}', [SuiteController::class, 'updateMember'])
                ->whereNumber('member');
            Route::delete('members/{member}', [SuiteController::class, 'removeMember'])
                ->whereNumber('member');
            Route::post('leave', [SuiteController::class, 'leave']);
            Route::post('transfer', [SuiteController::class, 'transfer']);
            Route::patch('settings/{app}', [SuiteController::class, 'updateSettings'])
                ->where('app', '[a-z-]+');

            /*
             * The workspace's own app switches. Only an admin or the owner moves
             * them, because a closed app takes its data away from every seat at
             * once; the star is personal ordering, so any member may set it.
             */
            Route::patch('apps/{app}', [SuiteAppController::class, 'update'])
                ->where('app', '[a-z-]+');
            Route::post('apps/{app}/favorite', [SuiteAppController::class, 'favorite'])
                ->where('app', '[a-z-]+');
            Route::delete('apps/{app}/favorite', [SuiteAppController::class, 'unfavorite'])
                ->where('app', '[a-z-]+');
        });

        /*
         * The platform layer the four apps share: a file, an added column, a
         * tag, a saved list, a rule and the one activity trail. Which app's
         * permission each call needs comes from the record it touches, never
         * from a header the caller chose.
         */
        Route::middleware('suite.workspace')->group(function () {
            Route::get('attachments', [AttachmentController::class, 'index']);
            Route::post('attachments', [AttachmentController::class, 'store']);
            Route::get('attachments/{attachment}/file', [AttachmentController::class, 'file'])
                ->whereNumber('attachment');
            Route::delete('attachments/{attachment}', [AttachmentController::class, 'destroy'])
                ->whereNumber('attachment');

            Route::get('fields', [CustomFieldController::class, 'index']);
            Route::post('fields', [CustomFieldController::class, 'store']);
            Route::get('fields/values', [CustomFieldController::class, 'values']);
            Route::put('fields/values', [CustomFieldController::class, 'putValues']);
            Route::patch('fields/{field}', [CustomFieldController::class, 'update'])
                ->whereNumber('field');
            Route::delete('fields/{field}', [CustomFieldController::class, 'destroy'])
                ->whereNumber('field');

            Route::get('tags', [SuiteTagController::class, 'index']);
            Route::post('tags', [SuiteTagController::class, 'store']);
            Route::get('tags/on', [SuiteTagController::class, 'on']);
            Route::post('tags/{tag}/attach', [SuiteTagController::class, 'attach'])
                ->whereNumber('tag');
            Route::delete('tags/{tag}/detach', [SuiteTagController::class, 'detach'])
                ->whereNumber('tag');
            Route::patch('tags/{tag}', [SuiteTagController::class, 'update'])
                ->whereNumber('tag');
            Route::delete('tags/{tag}', [SuiteTagController::class, 'destroy'])
                ->whereNumber('tag');

            Route::get('views', [ViewController::class, 'index']);
            Route::post('views', [ViewController::class, 'store']);
            Route::get('views/columns', [ViewController::class, 'columns']);
            Route::patch('views/{view}', [ViewController::class, 'update'])
                ->whereNumber('view');
            Route::delete('views/{view}', [ViewController::class, 'destroy'])
                ->whereNumber('view');

            Route::get('automations', [AutomationController::class, 'index']);
            Route::post('automations', [AutomationController::class, 'store']);
            Route::get('automations/{automation}/runs', [AutomationController::class, 'runs'])
                ->whereNumber('automation');
            Route::patch('automations/{automation}', [AutomationController::class, 'update'])
                ->whereNumber('automation');
            Route::delete('automations/{automation}', [AutomationController::class, 'destroy'])
                ->whereNumber('automation');

            Route::get('activities', [ActivityFeedController::class, 'index']);
            Route::post('activities', [ActivityFeedController::class, 'store']);
            Route::get('activities/summary', [ActivityFeedController::class, 'summary']);
            Route::get('subjects/{subject}/{id}/trail', [ActivityFeedController::class, 'trail'])
                ->where('subject', '[a-z_]+')
                ->whereNumber('id');
            Route::patch('activities/{activity}', [ActivityFeedController::class, 'update'])
                ->whereNumber('activity');
            Route::post('activities/{activity}/complete', [ActivityFeedController::class, 'complete'])
                ->whereNumber('activity');
            Route::post('activities/{activity}/reopen', [ActivityFeedController::class, 'reopen'])
                ->whereNumber('activity');
            Route::delete('activities/{activity}', [ActivityFeedController::class, 'destroy'])
                ->whereNumber('activity');

            Route::get('reports', [SuiteReportController::class, 'index']);
            Route::get('reports/{report}', [SuiteReportController::class, 'show'])
                ->where('report', '[a-z_.]+');
            Route::get('reports/{report}/export', [SuiteReportController::class, 'export'])
                ->where('report', '[a-z_.]+');
        });

        /*
         * Books: the merchant's own ledger. Every route below runs inside the
         * workspace named by X-Atutu-Workspace, and a write first clears the Books
         * role floor — the tenant is never read from the payload.
         */
        Route::prefix('people')->middleware('suite.workspace:people')->group(function () {
            Route::get('/', [PeopleController::class, 'dashboard']);
            Route::get('options', [PeopleController::class, 'options']);
            Route::get('employees', [PeopleController::class, 'employees']);
            Route::post('employees', [PeopleController::class, 'createEmployee']);
            Route::get('employees/{employee}', [PeopleController::class, 'showEmployee'])->whereNumber('employee');
            Route::patch('employees/{employee}', [PeopleController::class, 'updateEmployee'])->whereNumber('employee');
            Route::get('attendance', [PeopleController::class, 'attendance']);
            Route::post('attendance/check-in', [PeopleController::class, 'checkIn']);
            Route::post('attendance/check-out', [PeopleController::class, 'checkOut']);
            Route::post('attendance/mark', [PeopleController::class, 'markAttendance']);
            Route::patch('attendance/settings', [PeopleController::class, 'updateAttendanceSettings']);
            Route::get('leave-types', [PeopleController::class, 'leaveTypes']);
            Route::post('leave-types', [PeopleController::class, 'createLeaveType']);
            Route::patch('leave-types/{type}', [PeopleController::class, 'updateLeaveType'])->whereNumber('type');
            Route::get('leave', [PeopleController::class, 'leaves']);
            Route::post('leave', [PeopleController::class, 'createLeave']);
            Route::get('leave/balances', [PeopleController::class, 'leaveBalances']);
            Route::post('leave/{leave}/review', [PeopleController::class, 'reviewLeave'])->whereNumber('leave');
        });

        Route::prefix('accounting')->middleware('suite.workspace:accounting')->group(function () {
            Route::get('/', [BookController::class, 'show']);
            Route::post('sync', [BookController::class, 'sync']);
            Route::post('mark-overdue', [DocumentController::class, 'markOverdue']);
            Route::get('accounts', [BookController::class, 'accounts']);
            Route::post('accounts', [BookController::class, 'storeAccount']);
            Route::patch('accounts/{account}', [BookController::class, 'updateAccount'])
                ->whereNumber('account');

            Route::get('parties', [PartyController::class, 'index']);
            Route::post('parties', [PartyController::class, 'store']);
            Route::get('parties/{party}', [PartyController::class, 'show'])->whereNumber('party');
            Route::patch('parties/{party}', [PartyController::class, 'update'])->whereNumber('party');
            Route::delete('parties/{party}', [PartyController::class, 'archive'])->whereNumber('party');

            /*
             * The item catalogue. A thing is described once — its accounts, its tax,
             * its prices — and every later line reads that entry instead of asking
             * the merchant again, which is the whole point of having one.
             */
            Route::get('items', [ItemController::class, 'index']);
            Route::post('items', [ItemController::class, 'store']);
            Route::get('items/options', [ItemController::class, 'options']);
            Route::get('item-master', [ItemController::class, 'masters']);
            Route::get('item-master/{item}/preview', [ItemController::class, 'preview'])->whereNumber('item');
            Route::get('items/{item}', [ItemController::class, 'show'])->whereNumber('item');
            Route::patch('items/{item}', [ItemController::class, 'update'])->whereNumber('item');
            Route::delete('items/{item}', [ItemController::class, 'archive'])->whereNumber('item');

            Route::get('price-lists', [PriceListController::class, 'index']);
            Route::post('price-lists', [PriceListController::class, 'store']);
            Route::get('price-lists/options', [PriceListController::class, 'options']);
            Route::get('price-lists/{priceList}', [PriceListController::class, 'show'])->whereNumber('priceList');
            Route::patch('price-lists/{priceList}', [PriceListController::class, 'update'])->whereNumber('priceList');
            Route::delete('price-lists/{priceList}', [PriceListController::class, 'archive'])->whereNumber('priceList');

            /*
             * The shelf beside the catalogue: what is on it, what moved it, and
             * the count that corrects it. The documents do the moving — an
             * invoice takes goods off, a receipt puts them on — so the only
             * write here is the one a merchant makes after standing in front of
             * the stock and counting it.
             */
            Route::get('stock', [StockController::class, 'index']);
            Route::get('items/{item}/stock-moves', [StockController::class, 'moves'])->whereNumber('item');
            Route::post('items/{item}/stock-adjustment', [StockController::class, 'adjust'])->whereNumber('item');

            Route::get('tax-rates', [TaxRateController::class, 'index']);
            Route::post('tax-rates', [TaxRateController::class, 'store']);
            Route::patch('tax-rates/{taxRate}', [TaxRateController::class, 'update'])->whereNumber('taxRate');
            Route::delete('tax-rates/{taxRate}', [TaxRateController::class, 'destroy'])->whereNumber('taxRate');

            Route::get('documents', [DocumentController::class, 'index']);
            Route::post('documents', [DocumentController::class, 'store']);
            Route::get('documents/{document}', [DocumentController::class, 'show'])->whereNumber('document');
            Route::patch('documents/{document}', [DocumentController::class, 'update'])->whereNumber('document');
            Route::post('documents/{document}/issue', [DocumentController::class, 'issue'])->whereNumber('document');
            Route::post('documents/{document}/void', [DocumentController::class, 'void'])->whereNumber('document');
            Route::post('documents/{document}/note', [DocumentController::class, 'note'])->whereNumber('document');
            Route::post('documents/{document}/accept', [DocumentController::class, 'accept'])->whereNumber('document');
            Route::post('documents/{document}/reject', [DocumentController::class, 'reject'])->whereNumber('document');
            Route::post('documents/{document}/convert', [DocumentController::class, 'convert'])->whereNumber('document');
            Route::post('documents/{document}/send', [DocumentController::class, 'send'])->whereNumber('document');
            Route::post('documents/{document}/remind', [DocumentController::class, 'remind'])->whereNumber('document');
            Route::get('documents/{document}/pdf', [DocumentController::class, 'pdf'])->whereNumber('document');
            Route::get('documents/{document}/events', [DocumentController::class, 'events'])->whereNumber('document');

            Route::get('templates', [TemplateController::class, 'index']);
            Route::post('templates', [TemplateController::class, 'store']);
            Route::patch('templates/{template}', [TemplateController::class, 'update'])->whereNumber('template');
            Route::delete('templates/{template}', [TemplateController::class, 'archive'])->whereNumber('template');
            Route::post('templates/{template}/preview', [TemplateController::class, 'preview'])->whereNumber('template');
            Route::get('documents/{document}/template', [TemplateController::class, 'chosen'])->whereNumber('document');

            /*
             * Budgets: what was meant to happen, filed beside what did. A plan
             * never posts, so these routes cannot move the ledger — the figures
             * a plan is judged against come from the variance report.
             */
            Route::get('budgets', [BudgetController::class, 'index']);
            Route::post('budgets', [BudgetController::class, 'store']);
            Route::get('budgets/{budget}', [BudgetController::class, 'show'])->whereNumber('budget');
            Route::patch('budgets/{budget}', [BudgetController::class, 'update'])->whereNumber('budget');
            Route::delete('budgets/{budget}', [BudgetController::class, 'destroy'])->whereNumber('budget');

            Route::get('payments', [PaymentController::class, 'index']);
            Route::post('payments', [PaymentController::class, 'store']);
            Route::get('payments/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
            Route::post('payments/{payment}/void', [PaymentController::class, 'void'])->whereNumber('payment');

            Route::get('journals', [JournalController::class, 'index']);
            Route::post('journals', [JournalController::class, 'store']);
            Route::get('journals/{journal}', [JournalController::class, 'show'])->whereNumber('journal');
            Route::delete('journals/{journal}', [JournalController::class, 'void'])->whereNumber('journal');

            Route::get('bank-accounts', [BankController::class, 'accounts']);
            Route::post('bank-accounts', [BankController::class, 'storeAccount']);
            Route::post('bank-accounts/{account}/import', [BankController::class, 'import'])->whereNumber('account');
            Route::post('bank-accounts/{account}/reconcile', [BankController::class, 'reconcile'])->whereNumber('account');
            Route::get('bank-transactions', [BankController::class, 'transactions']);
            Route::post('bank-transactions/{transaction}/match', [BankController::class, 'match'])->whereNumber('transaction');

            /*
             * Banking rules: the statement reads itself. A rule never moves money
             * on its own — it ends in the same matching call a person makes, which
             * is why `dry_run` is the default way to meet a new rule.
             */
            Route::get('bank-rules', [BankRuleController::class, 'index']);
            Route::post('bank-rules', [BankRuleController::class, 'store']);
            Route::post('bank-rules/sweep', [BankRuleController::class, 'sweep']);
            Route::patch('bank-rules/{rule}', [BankRuleController::class, 'update'])->whereNumber('rule');
            Route::delete('bank-rules/{rule}', [BankRuleController::class, 'destroy'])->whereNumber('rule');
            Route::get('bank-transactions/{transaction}/rule', [BankRuleController::class, 'preview'])->whereNumber('transaction');

            /*
             * Purchase orders. Asking, receiving, and the bill a receipt earns —
             * the only one of the three that touches the ledger.
             */
            Route::get('orders', [PurchaseOrderController::class, 'index']);
            Route::post('orders', [PurchaseOrderController::class, 'store']);
            Route::get('orders/{document}', [PurchaseOrderController::class, 'show'])->whereNumber('document');
            Route::patch('orders/{document}', [PurchaseOrderController::class, 'update'])->whereNumber('document');
            Route::post('orders/{document}/place', [PurchaseOrderController::class, 'place'])->whereNumber('document');
            Route::post('orders/{document}/receive', [PurchaseOrderController::class, 'receive'])->whereNumber('document');
            Route::post('orders/{document}/bill', [PurchaseOrderController::class, 'toBill'])->whereNumber('document');
            Route::post('orders/{document}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('document');

            Route::get('tax-periods', [TaxPeriodController::class, 'index']);
            Route::get('tax-periods/current', [TaxPeriodController::class, 'show']);
            Route::post('tax-periods/{period}/file', [TaxPeriodController::class, 'file'])->whereNumber('period');
            Route::post('tax-periods/{period}/reopen', [TaxPeriodController::class, 'reopen'])->whereNumber('period');

            /*
             * Recurring documents: the template plus a calendar. The nightly
             * schedule runs the same service these routes do.
             */
            Route::get('recurring', [RecurringController::class, 'index']);
            Route::post('recurring', [RecurringController::class, 'store']);
            Route::get('recurring/preview', [RecurringController::class, 'previewTemplate']);
            Route::post('recurring/run-due', [RecurringController::class, 'runDue']);
            Route::get('recurring/{rule}', [RecurringController::class, 'show'])->whereNumber('rule');
            Route::patch('recurring/{rule}', [RecurringController::class, 'update'])->whereNumber('rule');
            Route::post('recurring/{rule}/status', [RecurringController::class, 'setStatus'])->whereNumber('rule');
            Route::post('recurring/{rule}/run', [RecurringController::class, 'run'])->whereNumber('rule');

            /*
             * Customer portal links. The clear token appears once, in the response
             * that minted it; every later read shows only its shadow.
             */
            Route::get('portal-links', [PortalController::class, 'index']);
            Route::post('portal-links', [PortalController::class, 'issue']);
            Route::post('portal-links/{link}/revoke', [PortalController::class, 'revoke'])->whereNumber('link');

            Route::get('reports/trial-balance', [BooksReportController::class, 'trialBalance']);
            Route::get('reports/profit-and-loss', [BooksReportController::class, 'profitAndLoss']);
            Route::get('reports/balance-sheet', [BooksReportController::class, 'balanceSheet']);
            Route::get('reports/aged', [BooksReportController::class, 'aged']);
            Route::get('reports/cash-flow', [BooksReportController::class, 'cashFlow']);
            Route::get('reports/budget-vs-actual', [BooksReportController::class, 'budgetVsActual']);
            Route::get('reports/sales-by-item', [TradeReportController::class, 'salesByItem']);
            Route::get('reports/sales-by-customer', [TradeReportController::class, 'salesByCustomer']);
            Route::get('reports/purchases-by-vendor', [TradeReportController::class, 'purchasesByVendor']);
            Route::get('reports/expenses-by-account', [TradeReportController::class, 'expensesByAccount']);
            Route::get('reports/payments', [TradeReportController::class, 'paymentHistory']);
            Route::get('reports/wallet-reconciliation', [TradeReportController::class, 'walletReconciliation']);
        });

        /*
         * CRM: the pipeline from a stranger to an invoice. Leads become one contact
         * in Books, and a won deal becomes one invoice, so the money is only ever
         * counted in the ledger.
         */
        Route::prefix('crm')->middleware('suite.workspace:crm')->group(function () {
            Route::get('/', [CrmDashboardController::class, 'show']);

            Route::get('leads/options', [LeadController::class, 'options']);
            Route::get('leads/export', [LeadController::class, 'export']);
            Route::post('leads/import', [LeadController::class, 'import']);
            Route::get('leads/import/template', [LeadController::class, 'template']);
            Route::post('leads/rescore', [LeadController::class, 'rescore']);
            Route::post('leads/bulk/update', [LeadController::class, 'bulkUpdate']);
            Route::post('leads/bulk/delete', [LeadController::class, 'bulkDelete']);
            Route::get('leads/duplicates', [LeadController::class, 'duplicates']);

            Route::get('leads/settings', [LeadSettingController::class, 'show']);
            Route::post('leads/settings/{list}', [LeadSettingController::class, 'storeSetting'])
                ->where('list', 'status|source');
            Route::post('leads/settings/{list}/reorder', [LeadSettingController::class, 'reorder'])
                ->where('list', 'status|source');
            Route::patch('leads/settings/{list}/{row}', [LeadSettingController::class, 'updateSetting'])
                ->where('list', 'status|source')
                ->whereNumber('row');
            Route::delete('leads/settings/{list}/{row}', [LeadSettingController::class, 'destroySetting'])
                ->where('list', 'status|source')
                ->whereNumber('row');

            Route::get('leads', [LeadController::class, 'index']);
            Route::post('leads', [LeadController::class, 'store']);
            Route::get('leads/{lead}', [LeadController::class, 'show'])->whereNumber('lead');
            Route::patch('leads/{lead}', [LeadController::class, 'update'])->whereNumber('lead');
            Route::delete('leads/{lead}', [LeadController::class, 'destroy'])->whereNumber('lead');
            Route::post('leads/{lead}/restore', [LeadController::class, 'restore'])->whereNumber('lead');
            Route::post('leads/{lead}/convert', [LeadController::class, 'convert'])->whereNumber('lead');
            Route::post('leads/{lead}/duplicate', [LeadController::class, 'markDuplicate'])->whereNumber('lead');
            Route::post('leads/{lead}/merge', [LeadController::class, 'merge'])->whereNumber('lead');
            Route::patch('leads/{lead}/owner', [LeadController::class, 'assign'])->whereNumber('lead');

            Route::get('deals', [DealController::class, 'index']);
            Route::post('deals', [DealController::class, 'store']);
            Route::get('deals/{deal}', [DealController::class, 'show'])->whereNumber('deal');
            Route::patch('deals/{deal}', [DealController::class, 'update'])->whereNumber('deal');
            Route::post('deals/{deal}/move', [DealController::class, 'move'])->whereNumber('deal');
            Route::post('deals/{deal}/win', [DealController::class, 'win'])->whereNumber('deal');
            Route::post('deals/{deal}/lose', [DealController::class, 'lose'])->whereNumber('deal');
            Route::post('deals/{deal}/reopen', [DealController::class, 'reopen'])->whereNumber('deal');

            Route::get('pipelines', [PipelineController::class, 'index']);
            Route::post('pipelines', [PipelineController::class, 'store']);
            Route::get('pipelines/{pipeline}', [PipelineController::class, 'show'])->whereNumber('pipeline');
            Route::patch('pipelines/{pipeline}', [PipelineController::class, 'update'])->whereNumber('pipeline');
            Route::delete('pipelines/{pipeline}', [PipelineController::class, 'destroy'])->whereNumber('pipeline');
            Route::post('pipelines/{pipeline}/stages', [PipelineController::class, 'storeStage'])->whereNumber('pipeline');
            Route::post('pipelines/{pipeline}/reorder', [PipelineController::class, 'reorder'])->whereNumber('pipeline');
            Route::patch('stages/{stage}', [PipelineController::class, 'updateStage'])->whereNumber('stage');
            Route::delete('stages/{stage}', [PipelineController::class, 'destroyStage'])->whereNumber('stage');

            // What a stage demands before a deal may stand on it, and who the next
            // record goes to: the two pieces of a sales process that are policy
            // rather than data, so they are arranged here and enforced on save.
            Route::get('stage-gates', [StageGateController::class, 'index']);
            Route::post('stage-gates', [StageGateController::class, 'store']);
            Route::patch('stage-gates/{gate}', [StageGateController::class, 'update'])->whereNumber('gate');
            Route::delete('stage-gates/{gate}', [StageGateController::class, 'destroy'])->whereNumber('gate');

            Route::get('assignment-rules', [AssignmentRuleController::class, 'index']);
            Route::post('assignment-rules', [AssignmentRuleController::class, 'store']);
            Route::post('assignment-rules/reorder', [AssignmentRuleController::class, 'reorder']);
            Route::post('assignment-rules/balance', [AssignmentRuleController::class, 'balance']);
            Route::patch('assignment-rules/{rule}', [AssignmentRuleController::class, 'update'])->whereNumber('rule');
            Route::delete('assignment-rules/{rule}', [AssignmentRuleController::class, 'destroy'])->whereNumber('rule');

            // The month as it is expected and as it was promised.
            Route::get('forecast', [ForecastController::class, 'show']);
            Route::post('forecast/targets', [ForecastController::class, 'storeTarget']);
            Route::delete('forecast/targets/{target}', [ForecastController::class, 'destroyTarget'])->whereNumber('target');

            Route::get('activities', [ActivityController::class, 'index']);
            Route::get('activities/queue', [ActivityController::class, 'queue']);
            Route::post('activities', [ActivityController::class, 'store']);
            Route::get('activities/{activity}', [ActivityController::class, 'show'])->whereNumber('activity');
            Route::patch('activities/{activity}', [ActivityController::class, 'update'])->whereNumber('activity');
            Route::post('activities/{activity}/complete', [ActivityController::class, 'complete'])->whereNumber('activity');
            Route::post('activities/{activity}/reopen', [ActivityController::class, 'reopen'])->whereNumber('activity');
            Route::delete('activities/{activity}', [ActivityController::class, 'destroy'])->whereNumber('activity');

            Route::get('reports/funnel', [CrmReportController::class, 'funnel']);
            Route::get('reports/summary', [CrmReportController::class, 'summary']);
        });

        Route::prefix('desk')->middleware('suite.workspace:desk')->group(function () {
            Route::get('/', [DeskDashboardController::class, 'show']);

            Route::get('tickets', [TicketController::class, 'index']);
            Route::post('tickets', [TicketController::class, 'store']);
            Route::get('tickets/{ticket}', [TicketController::class, 'show'])->whereNumber('ticket');
            Route::patch('tickets/{ticket}', [TicketController::class, 'update'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/assign', [TicketController::class, 'assign'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/resolve', [TicketController::class, 'resolve'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/close', [TicketController::class, 'close'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/reopen', [TicketController::class, 'reopen'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/status', [TicketController::class, 'status'])->whereNumber('ticket');
            // The verdict travels with the ticket, whoever wrote it down.
            Route::post('tickets/{ticket}/satisfaction', [TicketController::class, 'satisfaction'])->whereNumber('ticket');

            // The answers worth writing once. Anyone who works the queue may add
            // one; taking somebody else's wording away needs the manage floor.
            Route::get('canned-responses', [CannedResponseController::class, 'index']);
            Route::post('canned-responses', [CannedResponseController::class, 'store']);
            Route::patch('canned-responses/{response}', [CannedResponseController::class, 'update'])->whereNumber('response');
            Route::delete('canned-responses/{response}', [CannedResponseController::class, 'destroy'])->whereNumber('response');

            // The promise the desk makes, and the hours it measures it by. Reading a
            // policy is every agent's business; writing one is not.
            Route::get('sla-policies', [SlaPolicyController::class, 'index']);
            Route::get('sla-policies/preview', [SlaPolicyController::class, 'preview']);
            Route::post('sla-policies', [SlaPolicyController::class, 'store']);
            Route::patch('sla-policies/{policy}', [SlaPolicyController::class, 'update'])->whereNumber('policy');
            Route::delete('sla-policies/{policy}', [SlaPolicyController::class, 'destroy'])->whereNumber('policy');
            Route::post('sla/sweep', [SlaPolicyController::class, 'sweep']);

            Route::get('tickets/{ticket}/threads', [ThreadController::class, 'index'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/threads', [ThreadController::class, 'store'])->whereNumber('ticket');
        });

        Route::prefix('help-center')->middleware('suite.workspace:help-center')->group(function () {
            Route::get('/', [HelpCenterDashboardController::class, 'show']);

            Route::get('categories', [CategoryController::class, 'index']);
            Route::post('categories', [CategoryController::class, 'store']);
            Route::post('categories/reorder', [CategoryController::class, 'reorder']);
            Route::patch('categories/{category}', [CategoryController::class, 'update'])->whereNumber('category');
            Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->whereNumber('category');

            Route::get('articles', [ArticleController::class, 'index']);
            Route::post('articles', [ArticleController::class, 'store']);
            Route::get('articles/{article}', [ArticleController::class, 'show'])->whereNumber('article');
            Route::patch('articles/{article}', [ArticleController::class, 'update'])->whereNumber('article');
            Route::delete('articles/{article}', [ArticleController::class, 'destroy'])->whereNumber('article');
            Route::post('articles/{article}/publish', [ArticleController::class, 'publish'])->whereNumber('article');
            Route::post('articles/{article}/unpublish', [ArticleController::class, 'unpublish'])->whereNumber('article');
            Route::post('articles/{article}/archive', [ArticleController::class, 'archive'])->whereNumber('article');
            Route::post('articles/{article}/view', [ArticleController::class, 'view'])->whereNumber('article');
            Route::post('articles/{article}/feedback', [ArticleController::class, 'feedback'])->whereNumber('article');
        });

        /*
         * Gold POS: the counter. A weight is a whole number of micrograms, a price
         * is a whole kyat per kyattha, and every ticket below posts itself into the
         * Books ledger — which is the only way a branch report and a trial balance
         * can be the same argument. Gold held as pawn is custody, not stock, and is
         * counted apart everywhere it appears.
         */
        Route::prefix('gold-pos')->middleware('suite.workspace:gold-pos')->group(function () {
            Route::get('/', [GoldCounterController::class, 'show']);

            Route::get('branches', [GoldBranchController::class, 'index']);
            Route::post('branches', [GoldBranchController::class, 'store']);
            Route::patch('branches/{branch}', [GoldBranchController::class, 'update'])->whereNumber('branch');
            Route::delete('branches/{branch}', [GoldBranchController::class, 'destroy'])->whereNumber('branch');

            Route::get('rates/{kind}', [GoldRateController::class, 'card'])->where('kind', 'buy|sell');
            Route::post('rates/{kind}', [GoldRateController::class, 'publish'])->where('kind', 'buy|sell');
            Route::get('rates/{kind}/history', [GoldRateController::class, 'history'])->where('kind', 'buy|sell');

            Route::get('stock', [GoldStockController::class, 'show']);
            Route::get('stock/movements', [GoldStockController::class, 'movements']);
            Route::get('stock/reconcile', [GoldStockController::class, 'reconcile']);

            Route::get('lots', [GoldLotController::class, 'index']);
            Route::get('lots/{lot}', [GoldLotController::class, 'show'])->whereNumber('lot');
            Route::get('lots/{lot}/ledger', [GoldLotController::class, 'ledger'])->whereNumber('lot');

            Route::get('tickets', [GoldTicketController::class, 'index']);
            Route::post('tickets', [GoldTicketController::class, 'store']);
            Route::get('tickets/{ticket}', [GoldTicketController::class, 'show'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/void', [GoldTicketController::class, 'void'])->whereNumber('ticket');

            Route::get('pawns', [GoldPawnController::class, 'index']);
            Route::get('pawns/offer', [GoldPawnController::class, 'offer']);
            Route::post('pawns', [GoldPawnController::class, 'store']);
            Route::get('pawns/{pawn}', [GoldPawnController::class, 'show'])->whereNumber('pawn');
            Route::post('pawns/{pawn}/payments', [GoldPawnController::class, 'pay'])->whereNumber('pawn');
            Route::post('pawns/{pawn}/extend', [GoldPawnController::class, 'extend'])->whereNumber('pawn');
            Route::post('pawns/{pawn}/redeem', [GoldPawnController::class, 'redeem'])->whereNumber('pawn');
            Route::post('pawns/{pawn}/forfeit', [GoldPawnController::class, 'forfeit'])->whereNumber('pawn');

            Route::get('reports/snapshot', [GoldReportController::class, 'snapshot']);
            Route::get('reports/turnover', [GoldReportController::class, 'turnover']);
            Route::get('reports/branches', [GoldReportController::class, 'branches']);
            Route::get('reports/wastage', [GoldReportController::class, 'wastage']);
            Route::get('reports/pawn-book', [GoldReportController::class, 'pawnBook']);
            Route::get('reports/methods', [GoldReportController::class, 'methods']);
            Route::get('reports/counter', [GoldReportController::class, 'counter']);
        });
    });
});

/*
 * The customer portal: no account, no seat and no workspace header. The key in
 * the query string is the whole credential — it names one contact in one Books
 * workspace, it carries read rights over that contact's own documents, and it
 * expires. It stays out of the path because the request logger records the path.
 */
Route::prefix('portal/books')->middleware('throttle:api')->group(function () {
    Route::get('/', [PortalAccessController::class, 'home']);
    Route::get('documents', [PortalAccessController::class, 'documents']);
    Route::get('statement', [PortalAccessController::class, 'statement']);
});

/*
 * A workspace's own public pages. No seat, no header and no tenant id in the
 * payload: the slug in the address names the shop, and each door — the published
 * answers, the ticket form, the lead form — is switched on inside that workspace
 * or answers 404, the same reply a workspace that does not exist gives.
 *
 * Reads are counted per address. Writes are counted per address against the shop
 * whose door they knocked on, so one noisy visitor cannot spend another's
 * patience, and every write form carries a field no person fills in.
 */
Route::prefix('suite/portal/{workspace}')->where(['workspace' => '[a-z0-9][a-z0-9-]{0,179}'])->group(function () {
    Route::get('/', [SuitePortalController::class, 'show'])->middleware('throttle:suite-portal');

    Route::middleware(['suite.portal:help-center', 'throttle:suite-portal'])->group(function () {
        Route::get('help/categories', [HelpPortalController::class, 'categories'])->middleware('cache.public:60');
        Route::get('help/articles', [HelpPortalController::class, 'articles'])->middleware('cache.public:60');
        Route::get('help/articles/{article}', [HelpPortalController::class, 'article'])
            ->where('article', '[0-9a-z][0-9a-z-]{0,239}')
            ->middleware('cache.public:60');
        Route::post('help/articles/{article}/feedback', [HelpPortalController::class, 'feedback'])
            ->whereNumber('article')
            ->middleware('throttle:suite-portal-write');
    });

    Route::middleware(['suite.portal:desk', 'throttle:suite-portal'])->group(function () {
        Route::post('desk/tickets', [DeskPortalController::class, 'store'])
            ->middleware('throttle:suite-portal-write');
        // A reference and an address are two halves of one credential, so the
        // lookup is budgeted like a write rather than like a page view.
        Route::get('desk/tickets/{ticket}', [DeskPortalController::class, 'show'])
            ->where('ticket', '[A-Za-z0-9-]{1,20}')
            ->middleware('throttle:suite-portal-write');
        // The same credential opens the same ticket, and the same page is where
        // the customer says whether the answer worked.
        Route::post('desk/tickets/{ticket}/satisfaction', [DeskPortalController::class, 'rate'])
            ->where('ticket', '[A-Za-z0-9-]{1,20}')
            ->middleware('throttle:suite-portal-write');
    });

    Route::prefix('crm')->middleware(['suite.portal:crm', 'throttle:suite-portal-write'])->group(function () {
        Route::post('leads', [WebToLeadController::class, 'store']);
    });
});

/*
 * Trade-expo support: the organiser and hall-staff desk. Registered before the public
 * fair reads so `expo/desk` cannot be swallowed by the `{slug}` wildcard.
 */
Route::prefix('expo/desk')->middleware([
    EnsureExpoEnabled::class,
    'auth:sanctum',
    'token.ability:mobile',
    RejectBannedUsers::class,
    'throttle:user-api',
])->group(function () {
    Route::get('/', [ExpoDeskController::class, 'index']);
    Route::get('{slug}/pulse', [ExpoDeskController::class, 'pulse'])
        ->where('slug', '[a-z0-9][a-z0-9-]{1,80}');
    // Uncached and staff-only: this is the wall a floor manager edits, and it is the only
    // place a booth's internal note is handed out.
    Route::get('{slug}/floor', [ExpoDeskController::class, 'floor'])
        ->where('slug', '[a-z0-9][a-z0-9-]{1,80}');
    Route::patch('{slug}/booths/{booth}', [ExpoDeskController::class, 'booth'])
        ->where(['slug' => '[a-z0-9][a-z0-9-]{1,80}', 'booth' => '[0-9]+'])
        ->middleware('throttle:booking-writes');
    Route::post('{slug}/announcements', [ExpoDeskController::class, 'announce'])
        ->where('slug', '[a-z0-9][a-z0-9-]{1,80}')
        ->middleware('throttle:booking-writes');
    Route::post('{slug}/gate', [ExpoDeskController::class, 'gate'])
        ->where('slug', '[a-z0-9][a-z0-9-]{1,80}')
        ->middleware('throttle:ticket-writes');
});

// What a visitor's browser reads with no account: the floor plan, the directory, the
// programme and the notices — one payload, publicly cacheable, so a hall full of phones
// costs the origin one read per TTL window rather than one per tap.
Route::prefix('expo')->middleware(EnsureExpoEnabled::class)->group(function () {
    Route::get('/', [ExpoPublicController::class, 'index'])
        ->middleware(['throttle:catalog-read', 'cache.public:300']);
    Route::get('{slug}', [ExpoPublicController::class, 'show'])
        ->where('slug', '[a-z0-9][a-z0-9-]{1,80}')
        ->middleware(['throttle:catalog-read', 'cache.public:120']);
    Route::get('{slug}/search', [ExpoPublicController::class, 'search'])
        ->where('slug', '[a-z0-9][a-z0-9-]{1,80}')
        ->middleware(['throttle:catalog-read', 'cache.public:60']);
    Route::post('{slug}/visit', [ExpoPublicController::class, 'beacon'])
        ->where('slug', '[a-z0-9][a-z0-9-]{1,80}')
        ->middleware('throttle:expo-beacon');
});

/*
 * The calendar: the Burmese almanac, the days the country stops, and every dated thing the
 * other verticals already hold, in the one shape the desk and the phone render alike.
 *
 * The almanac half is arithmetic that belongs to nobody, so it reads with no account and a
 * bearer token only personalises it — the same shape the marketplace browsing uses. Which
 * seat a personalised read answers for comes from the caller's own seats, never from a
 * tenant id that arrived with the query.
 */
Route::prefix('calendar')->middleware([
    'throttle:catalog-read',
    ResolveOptionalViewer::class,
    ResolveCalendarSeat::class,
])->group(function () {
    Route::get('summary', [CalendarController::class, 'summary']);
    Route::get('agenda', [CalendarController::class, 'agenda']);
    Route::get('month', [CalendarController::class, 'month']);
    Route::get('month/{year}/{month}', [CalendarController::class, 'month'])
        ->whereNumber('year')
        ->whereNumber('month');
    Route::get('day', [CalendarController::class, 'day']);
    Route::get('day/{date}', [CalendarController::class, 'day'])
        ->where('date', '\d{4}-\d{2}-\d{2}');
    Route::get('sources', [CalendarController::class, 'sources']);
    Route::get('holidays', [CalendarController::class, 'holidays']);

    /*
     * A year or a strip of days at a time is the hundred-year browser — one call per year
     * rather than twelve per month — and the moon arithmetic is the costly part. Nothing
     * here reads a row that belongs to the caller, so it is revalidate-able: a proclaimed
     * correction lands within a day of being written, and nobody plans a date on the hour.
     */
    Route::get('year/{year}', [CalendarController::class, 'year'])
        ->whereNumber('year')
        ->middleware('cache.public:86400');
    Route::get('almanac', [CalendarController::class, 'almanac'])
        ->middleware('cache.public:86400');
});

/*
 * Entries somebody typed themselves. Created on a phone, edited from a desk, and folded back
 * into every read above; a row written offline keeps its own uid so two devices settle on one
 * event instead of duplicating it.
 */
Route::prefix('calendar')->middleware([
    'auth:sanctum',
    'token.ability:mobile',
    RejectBannedUsers::class,
    'throttle:user-api',
    ResolveCalendarSeat::class,
])->group(function () {
    Route::get('events', [CalendarController::class, 'events']);
    Route::post('events', [CalendarController::class, 'storeEvent'])
        ->middleware('idempotent');
    Route::put('events/{event}', [CalendarController::class, 'updateEvent'])
        ->whereNumber('event');
    Route::patch('events/{event}', [CalendarController::class, 'updateEvent'])
        ->whereNumber('event');
    Route::post('events/{event}/complete', [CalendarController::class, 'completeEvent'])
        ->whereNumber('event')
        ->middleware('idempotent');
    Route::delete('events/{event}', [CalendarController::class, 'destroyEvent'])
        ->whereNumber('event');

    /*
     * The national holiday register is platform data, not tenant data: one proclamation
     * colours every calendar in the country, so only an operator writes it. Reading it stays
     * open above — a closure the gazette announced is public information.
     */
    Route::prefix('holidays')->middleware('admin.api')->group(function () {
        Route::post('/', [CalendarController::class, 'storeHoliday'])
            ->middleware('idempotent');
        Route::delete('{holiday}', [CalendarController::class, 'destroyHoliday'])
            ->whereNumber('holiday');
    });
});

/*
 * Mate: meeting people you have never met. Five surfaces behind one tile — the soul deck, a
 * timed voice date, party rooms, a feed and the avatar wardrobe — so the doors are grouped by
 * what the member is doing, not by the tables behind them.
 *
 * Everything here needs an account and a mobile token: a deck of strangers is only ever built
 * for one caller, and a diamond is only ever spent by someone who can be held to it. The
 * `MateAccess` gate behind these routes also answers 404 when the operator has switched the
 * tile off, which is the same answer a member sees on the launcher.
 *
 * Rate limits reuse the platform's own buckets rather than inventing new ones: chat traffic is
 * `messages`, spending is `payments`, a gift is an `order`, and uploads are `media`. Mate's own
 * per-member allowances (swipes a day, rooms a day) are enforced in `MateAccess::reserve()`, so
 * this layer stays the HTTP budget and not the rule book.
 */
Route::prefix('mate')->middleware([
    EnsureMateEnabled::class,
    'auth:sanctum',
    'token.ability:mobile',
    RejectBannedUsers::class,
    'throttle:user-api',
])->group(function () {
    // The tile's landing screen: what happened while the member was away, and nothing that
    // spends their daily budget. Dealing a deck is its own call for that reason.
    Route::get('/', [MateDeskController::class, 'index']);
    Route::patch('profile', [MateDeskController::class, 'update'])
        ->middleware('throttle:messages');
    Route::post('voice-intro', [MateDeskController::class, 'voiceIntro'])
        ->middleware('throttle:media');
    Route::delete('me', [MateDeskController::class, 'forget']);

    // Soul game: a face, a handle, a like or a pass.
    Route::get('deck', [MateSoulController::class, 'deck']);
    Route::post('deck', [MateSoulController::class, 'decide'])
        ->middleware('throttle:messages');
    Route::get('admirers', [MateSoulController::class, 'admirers']);
    Route::get('matches', [MateSoulController::class, 'matches']);
    Route::post('matches/{match}/archive', [MateSoulController::class, 'archive'])
        ->whereNumber('match');

    // Voice game. Queueing is idempotent so a client that retries on a dropped connection
    // cannot end up standing in line twice, and the read beside it lets a screen show the
    // seat a member left open without spending one of the hour's dates on a look.
    Route::get('voice', [MateVoiceController::class, 'status']);
    Route::post('voice', [MateVoiceController::class, 'queue'])
        ->middleware('throttle:messages');
    Route::post('voice/{session}/begin', [MateVoiceController::class, 'begin'])
        ->whereNumber('session');
    Route::post('voice/{session}/end', [MateVoiceController::class, 'end'])
        ->whereNumber('session');
    Route::post('voice/{session}/keep', [MateVoiceController::class, 'keep'])
        ->whereNumber('session');
    Route::delete('voice/{session}', [MateVoiceController::class, 'cancel'])
        ->whereNumber('session');

    // Party chat. `ping` is the socket-free refresh: the lines since a cursor, and who is
    // holding a microphone now.
    Route::get('rooms', [MateRoomController::class, 'index']);
    Route::post('rooms', [MateRoomController::class, 'store'])
        ->middleware('throttle:messages');
    Route::post('rooms/{room}/join', [MateRoomController::class, 'join'])
        ->whereNumber('room');
    Route::delete('rooms/{room}/join', [MateRoomController::class, 'leave'])
        ->whereNumber('room');
    Route::patch('rooms/{room}/mic', [MateRoomController::class, 'mic'])
        ->whereNumber('room');
    Route::patch('rooms/{room}/members/{member}', [MateRoomController::class, 'role'])
        ->where(['room' => '[0-9]+', 'member' => '[0-9]+']);
    Route::post('rooms/{room}/messages', [MateRoomController::class, 'say'])
        ->whereNumber('room')
        ->middleware('throttle:messages');
    Route::get('rooms/{room}/ping', [MateRoomController::class, 'ping'])
        ->whereNumber('room');
    Route::get('rooms/{room}', [MateRoomController::class, 'show'])
        ->whereNumber('room');
    Route::delete('rooms/{room}', [MateRoomController::class, 'close'])
        ->whereNumber('room');

    // Feed: words, up to four pictures, or a voice note. Publishing is multipart.
    Route::get('feed', [MateFeedController::class, 'index']);
    Route::post('feed', [MateFeedController::class, 'store'])
        ->middleware('throttle:media');
    Route::get('posts/{post}', [MateFeedController::class, 'show'])
        ->whereNumber('post');
    Route::post('posts/{post}/like', [MateFeedController::class, 'like'])
        ->whereNumber('post');
    Route::get('posts/{post}/comments', [MateFeedController::class, 'comments'])
        ->whereNumber('post');
    Route::post('posts/{post}/comments', [MateFeedController::class, 'comment'])
        ->whereNumber('post')
        ->middleware('throttle:messages');
    Route::delete('posts/{post}', [MateFeedController::class, 'destroy'])
        ->whereNumber('post');
    Route::get('members/{member}/posts', [MateFeedController::class, 'byMember'])
        ->whereNumber('member');

    // Avatar. `restyle` is registered before the numeric `{item}` door so the word is never
    // read as an id.
    Route::get('avatar', [MateAvatarController::class, 'index']);
    Route::post('avatar/restyle', [MateAvatarController::class, 'restyle'])
        ->middleware('throttle:messages');
    Route::patch('avatar', [MateAvatarController::class, 'equip'])
        ->middleware('throttle:messages');
    Route::post('avatar/{item}', [MateAvatarController::class, 'buy'])
        ->whereNumber('item');

    // Diamonds: bought with ATT, spent inside Mate, never withdrawn.
    Route::get('wallet', [MateWalletController::class, 'show']);
    Route::get('wallet/statement', [MateWalletController::class, 'statement']);
    Route::post('wallet/buy', [MateWalletController::class, 'buy'])
        ->middleware(['throttle:payments', 'idempotent']);
    Route::post('wallet/daily', [MateWalletController::class, 'daily']);
    Route::post('wallet/vip', [MateWalletController::class, 'vip'])
        ->middleware(['throttle:payments', 'idempotent']);

    // Gifts: the economy a party room runs on.
    Route::get('gifts', [MateGiftController::class, 'index']);
    Route::get('gifts/received', [MateGiftController::class, 'received']);
    Route::post('gifts', [MateGiftController::class, 'send'])
        ->middleware(['throttle:orders', 'idempotent']);
});

/*
 * The document scanner: a phone camera turned into a file worth sending.
 *
 * Two doors, deliberately apart. Everything under a signed-in member is the library — folders,
 * pages, signatures, extraction, exports, colleagues. `docscan/links/{token}` is the anonymous
 * one: the token is the whole credential there, so it carries its own throttle and reaches a
 * member's rows only through the share that issued it.
 */
Route::prefix('docscan/links')->middleware([EnsureDocScanEnabled::class, 'throttle:60,1'])->group(function () {
    Route::get('{token}', [DocScanLinkController::class, 'show'])
        ->where('token', '[0-9A-F]{16,40}');
    Route::get('{token}/pages/{page}/image', [DocScanLinkController::class, 'image'])
        ->where('token', '[0-9A-F]{16,40}')
        ->whereNumber('page')
        ->middleware('throttle:media');
    // A file leaves the building here, so the download door is counted as its own spend rather
    // than as part of the read.
    Route::get('{token}/download', [DocScanLinkController::class, 'download'])
        ->where('token', '[0-9A-F]{16,40}')
        ->middleware('throttle:10,1');
    // Reachable only with a member token attached. The route stays public so an anonymous reader
    // gets the sign-in message rather than a 401 on a link somebody handed them.
    Route::post('{token}/comments', [DocScanLinkController::class, 'comment'])
        ->where('token', '[0-9A-F]{16,40}')
        ->middleware([ResolveOptionalViewer::class, 'throttle:messages']);
});

Route::prefix('docscan')->middleware([
    EnsureDocScanEnabled::class,
    'auth:sanctum',
    'token.ability:mobile',
    RejectBannedUsers::class,
    TouchLastSeen::class,
    'throttle:user-api',
])->group(function () {
    // The ceilings, and the shelves a scan can sit on.
    Route::get('plan', [DocScanDocumentController::class, 'plan']);
    Route::get('folders', [DocScanFolderController::class, 'index']);
    Route::post('folders', [DocScanFolderController::class, 'store'])
        ->middleware('throttle:messages');
    Route::patch('folders/{folder}', [DocScanFolderController::class, 'update'])->whereNumber('folder');
    Route::delete('folders/{folder}', [DocScanFolderController::class, 'destroy'])->whereNumber('folder');

    // The signature pad: drawn once, kept on the server, stamped on many documents.
    Route::get('signatures', [DocScanSignatureController::class, 'index']);
    Route::post('signatures', [DocScanSignatureController::class, 'store'])
        ->middleware('throttle:media');
    Route::patch('signatures/{signature}', [DocScanSignatureController::class, 'update'])->whereNumber('signature');
    Route::delete('signatures/{signature}', [DocScanSignatureController::class, 'destroy'])->whereNumber('signature');
    Route::get('signatures/{signature}/image', [DocScanSignatureController::class, 'image'])->whereNumber('signature');

    // Exports. `bundle` is declared before the `{export}` doors so the word is never read as an id.
    Route::post('exports/bundle', [DocScanExportController::class, 'bundle'])
        ->middleware('throttle:10,1');
    Route::get('exports/{export}/download', [DocScanExportController::class, 'download'])->whereNumber('export');
    Route::delete('exports/{export}', [DocScanExportController::class, 'destroy'])->whereNumber('export');

    // The library itself.
    Route::get('documents', [DocScanDocumentController::class, 'index']);
    Route::post('documents', [DocScanDocumentController::class, 'store'])
        ->middleware('throttle:messages');
    Route::get('documents/{document}', [DocScanDocumentController::class, 'show'])->whereNumber('document');
    Route::patch('documents/{document}', [DocScanDocumentController::class, 'update'])->whereNumber('document');
    Route::delete('documents/{document}', [DocScanDocumentController::class, 'destroy'])->whereNumber('document');
    Route::get('documents/{document}/cover', [DocScanDocumentController::class, 'cover'])->whereNumber('document');

    // The lock. Typing the code opens a window for one member rather than changing the document.
    Route::post('documents/{document}/passcode', [DocScanDocumentController::class, 'setPasscode'])
        ->whereNumber('document')
        ->middleware('throttle:pay-code');
    Route::delete('documents/{document}/passcode', [DocScanDocumentController::class, 'clearPasscode'])->whereNumber('document');
    Route::post('documents/{document}/unlock', [DocScanDocumentController::class, 'unlock'])
        ->whereNumber('document')
        ->middleware('throttle:wallet-pin');
    Route::post('documents/{document}/lock', [DocScanDocumentController::class, 'lock'])->whereNumber('document');

    // Pages. `pages/order` comes before `{page}` for the same reason as `exports/bundle`.
    Route::post('documents/{document}/pages', [DocScanPageController::class, 'store'])
        ->whereNumber('document')
        ->middleware('throttle:media');
    Route::post('documents/{document}/pages/order', [DocScanPageController::class, 'reorder'])
        ->whereNumber('document')
        ->middleware('throttle:messages');
    Route::get('documents/{document}/pages/{page}', [DocScanPageController::class, 'show'])
        ->whereNumber('document')
        ->whereNumber('page');
    Route::patch('documents/{document}/pages/{page}', [DocScanPageController::class, 'update'])
        ->whereNumber('document')
        ->whereNumber('page')
        ->middleware('throttle:media');
    Route::delete('documents/{document}/pages/{page}', [DocScanPageController::class, 'destroy'])
        ->whereNumber('document')
        ->whereNumber('page');
    Route::get('documents/{document}/pages/{page}/image', [DocScanPageController::class, 'image'])
        ->whereNumber('document')
        ->whereNumber('page');

    // Words on the page. Every run spends part of the member's daily allowance, so the doors that
    // make the model look at an image are budgeted tighter than the doors that read a row.
    Route::post('documents/{document}/ocr', [DocScanTextController::class, 'runAll'])
        ->whereNumber('document')
        ->middleware('throttle:10,1');
    Route::post('documents/{document}/pages/{page}/ocr', [DocScanTextController::class, 'runPage'])
        ->whereNumber('document')
        ->whereNumber('page')
        ->middleware('throttle:10,1');
    Route::get('documents/{document}/text', [DocScanTextController::class, 'show'])->whereNumber('document');
    Route::patch('documents/{document}/pages/{page}/text', [DocScanTextController::class, 'update'])
        ->whereNumber('document')
        ->whereNumber('page');

    // Handing a scan to somebody else: a link, a colleague, a note.
    Route::get('documents/{document}/shares', [DocScanCollaborateController::class, 'links'])->whereNumber('document');
    Route::post('documents/{document}/shares', [DocScanCollaborateController::class, 'createLink'])
        ->whereNumber('document')
        ->middleware('throttle:20,1');
    Route::delete('shares/{share}', [DocScanCollaborateController::class, 'revokeLink'])->whereNumber('share');

    Route::get('documents/{document}/reviewers', [DocScanCollaborateController::class, 'reviewers'])->whereNumber('document');
    Route::post('documents/{document}/reviewers', [DocScanCollaborateController::class, 'invite'])
        ->whereNumber('document')
        ->middleware('throttle:messages');
    Route::get('reviews/mine', [DocScanCollaborateController::class, 'mine']);
    Route::patch('reviews/{review}', [DocScanCollaborateController::class, 'respond'])->whereNumber('review');
    Route::delete('reviews/{review}', [DocScanCollaborateController::class, 'removeReviewer'])->whereNumber('review');

    Route::get('documents/{document}/comments', [DocScanCollaborateController::class, 'comments'])->whereNumber('document');
    Route::post('documents/{document}/comments', [DocScanCollaborateController::class, 'addComment'])
        ->whereNumber('document')
        ->middleware('throttle:messages');
    Route::delete('comments/{comment}', [DocScanCollaborateController::class, 'removeComment'])->whereNumber('comment');

    Route::post('documents/{document}/exports', [DocScanExportController::class, 'store'])
        ->whereNumber('document')
        ->middleware('throttle:orders');
    Route::get('documents/{document}/exports', [DocScanExportController::class, 'index'])->whereNumber('document');
});
