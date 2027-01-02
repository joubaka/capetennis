<?php

Route::middleware(['auth', 'throttle:15,1'])->prefix('integrations/jta/player-plus')->group(function () {
    Route::get('/link', [\App\Http\Controllers\Api\V1\JtaPlusLinkController::class, 'consent'])
        ->name('integrations.jta.plus.consent');
    Route::post('/link', [\App\Http\Controllers\Api\V1\JtaPlusLinkController::class, 'confirm'])
        ->name('integrations.jta.plus.confirm');
});

Route::post('/payments/payfast/onsite', \App\Http\Controllers\Frontend\PayfastOnsiteController::class)
    ->middleware(['auth', 'agreement', 'profile.updated', 'throttle:10,1'])->name('payfast.onsite');



Route::middleware(['auth', 'throttle:60,1'])->prefix('backend/events/{event}/ctr-planner')->name('backend.ctr-planner.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Backend\CtrDrawPlannerController::class, 'show'])->name('show');
    Route::post('/certify', [\App\Http\Controllers\Backend\CtrDrawPlannerController::class, 'certify'])->name('certify');
    Route::post('/preview', [\App\Http\Controllers\Backend\CtrDrawPlannerController::class, 'preview'])->name('preview');
    Route::post('/review', [\App\Http\Controllers\Backend\CtrDrawPlannerController::class, 'review'])->name('review');
    Route::post('/confirm', [\App\Http\Controllers\Backend\CtrDrawPlannerController::class, 'apply'])->name('apply');
});

use App\Http\Controllers\Backend\AnnouncementController;
use App\Http\Controllers\Backend\CategoryEventController;
use App\Http\Controllers\Backend\ChartController;
use App\Http\Controllers\Backend\ClothingOrderController;
use App\Http\Controllers\Backend\ConvenorController;
use App\Http\Controllers\Backend\DashboardController;
use App\Http\Controllers\Backend\DrawController;
use App\Http\Controllers\Backend\EmailController;
use App\Http\Controllers\Backend\UserPlayerController;
use App\Http\Controllers\Frontend\MyTennisController;
use App\Http\Controllers\Backend\EventSettingsController;
use App\Http\Controllers\Backend\EvaluationController;
use App\Http\Controllers\Backend\EventAdminController;
use App\Http\Controllers\Backend\RoundRobinController;
use App\Http\Controllers\Backend\EventPhotoController;
use App\Http\Controllers\Backend\EventRegionController;
use App\Http\Controllers\Backend\EventVenueController;
use App\Http\Controllers\Backend\FileController;
use App\Http\Controllers\Backend\FixtureController;
use App\Http\Controllers\Backend\GoalController;
use App\Http\Controllers\Backend\HeadOfficeController;
use App\Http\Controllers\Backend\BulkDrawPublicationController;
use App\Http\Controllers\Backend\ImportExportController;
use App\Http\Controllers\Backend\ManageDrawController;
use App\Http\Controllers\Backend\NominateController;
use App\Http\Controllers\Backend\OrderController;
use App\Http\Controllers\Backend\PhotoController;
use App\Http\Controllers\Backend\PhotoFolderController;
use App\Http\Controllers\Backend\PlayerController;
use App\Http\Controllers\Backend\EventCategoryController;
use App\Http\Controllers\Backend\PracticeController;
use App\Http\Controllers\Backend\RankingController;
use App\Http\Controllers\Backend\RegionController;
use App\Http\Controllers\Backend\EventCategoryResultController;
use App\Http\Controllers\Backend\EventResultsController;
use App\Http\Controllers\Backend\RegionTeamController;
use App\Http\Controllers\Backend\RegistrationController;
use App\Http\Controllers\Backend\ResultController;
use App\Http\Controllers\Backend\EventAnnouncementController;
use App\Http\Controllers\Backend\ScheduleController;
use App\Http\Controllers\Backend\EventVenueScheduleController;
use App\Http\Controllers\Backend\EventScheduleVisibilityController;
use App\Http\Controllers\Backend\ScoreboardController;
use App\Http\Controllers\Backend\SeriesController;
use App\Http\Controllers\Backend\SettingsController;
use App\Http\Controllers\Backend\TeamController;
use App\Http\Controllers\Backend\TeamDrawController;
use App\Http\Controllers\Backend\TeamFixtureController;
use App\Http\Controllers\Backend\TeamScheduleController;
use App\Http\Controllers\Backend\TeamSelectionController as BackendTeamSelectionController;
use App\Http\Controllers\Backend\UserController;
use App\Http\Controllers\Backend\VenueController;
use App\Http\Controllers\Backend\WalletController;
use App\Http\Controllers\Backend\WalletTransactionController;
use App\Http\Controllers\Frontend\RegistrationWithdrawController;
use App\Http\Controllers\Frontend\RegistrationRefundController;
use App\Http\Controllers\Frontend\RegistrationPaymentController;
use App\Http\Controllers\Frontend\RegistrationPaymentRecoveryController;
use App\Http\Controllers\Frontend\EventController;
use App\Http\Controllers\Frontend\FrontFixtureController;
use App\Http\Controllers\Frontend\HomeController;
use App\Http\Controllers\Frontend\PublicRoundRobinController;
use App\Http\Controllers\Backend\EventEntryController;
use App\Http\Controllers\Frontend\PhotoController as FrontendPhotoController;
use App\Http\Controllers\Frontend\PlayerController as FrontendPlayerController;
use App\Http\Controllers\Frontend\RegisterController;
use App\Http\Controllers\TeamSelectionController;
use App\Http\Controllers\Frontend\AgreementController as FrontendAgreementController;
use App\Http\Controllers\Backend\AgreementController as BackendAgreementController;
use App\Http\Controllers\Backend\DisciplinaryController;
use App\Http\Controllers\Backend\DisciplineSettingsController;
use App\Models\ClothingOrder;
use App\Models\Draw;
use Illuminate\Support\Facades\Route;

// Uploaded logos may live in the application public directory while shared
// hosting serves a separate public_html copy. Resolve missing static files here.
Route::get('/assets/img/logos/{filename}', \App\Http\Controllers\EventLogoController::class)
    ->where('filename', '[A-Za-z0-9_.-]+')
    ->name('event-logos.show');
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\DB;
use App\Models\Player;
use App\Http\Controllers\Backend\EventController as BackendEventController;
use App\Http\Controllers\Backend\EventTransactionController;
use App\Http\Controllers\Backend\SeriesRankingController;
use App\Http\Controllers\Backend\RankingReviewCirculationController;
// ✅ NEW: Region Clothing admin controller
use App\Http\Controllers\Backend\RegionClothingController;
use App\Http\Controllers\Frontend\TeamFixtureFrontendController;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

$controller_path = 'App\Http\Controllers';

// Temp: OPcache clear
// Main Page Route
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/ctr', \App\Http\Controllers\Frontend\CtrController::class)->name('ctr.index');

// Purchase disclosures are public; player selection and payment remain authenticated.
Route::get('/player-plus/purchase-details', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'terms'])->name('player-plus.terms');

// Payers must be able to review billing and stop renewal without unrelated player-profile gates.
Route::prefix('player-plus')->name('player-plus.')->middleware(['auth'])->group(function () {
  Route::get('/notifications', [\App\Http\Controllers\Frontend\PlusNotificationPreferencesController::class, 'show'])->name('notifications');
  Route::patch('/notifications', [\App\Http\Controllers\Frontend\PlusNotificationPreferencesController::class, 'update'])->middleware('throttle:20,1')->name('notifications.update');
  Route::get('/orders', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'orders'])->name('orders.index');
  Route::get('/orders/{order}', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'show'])->name('orders.show');
  Route::get('/orders/{order}/return', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'paymentReturn'])->name('orders.return');
  Route::get('/orders/{order}/payment-status', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'paymentStatus'])->middleware('throttle:30,1,plus-return-status:')->name('orders.payment-status');
  Route::post('/orders/{order}/stop-renewal', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'cancelSubscription'])->middleware('throttle:5,1')->name('orders.stop-renewal');
});
Route::prefix('player-plus')->name('player-plus.')->middleware(['auth', 'agreement', 'profile.updated'])->group(function () {
  Route::get('/', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'index'])->name('index');
  Route::get('/players/{player}', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'player'])->name('player');
  Route::post('/players/{player}', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'store'])->middleware('throttle:10,1')->name('store');
  Route::post('/orders/{order}/pay', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'pay'])->middleware('throttle:10,1')->name('orders.pay');
  Route::post('/orders/{order}/cancel', [\App\Http\Controllers\Frontend\PlayerPlusController::class, 'cancel'])->name('orders.cancel');
});
// Campaigns remain draft-only. Host submissions queue operational review alerts only.
Route::get('host-an-event', [\App\Http\Controllers\HostEventApplicationController::class, 'landing'])->name('host-events.index');
Route::controller(\App\Http\Controllers\HostingEnquiryController::class)->name('hosting-enquiries.')->group(function () {
    Route::get('host-an-event/enquire', 'create')->name('create');
    Route::post('host-an-event/enquire', 'store')->middleware('throttle:5,60,hosting-enquiries')->name('store');
    Route::middleware(['auth', 'role:super-user'])->prefix('superadmin/marketing/hosting-enquiries')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{enquiry}', 'show')->whereNumber('enquiry')->name('show');
        Route::post('{enquiry}/reply', 'reply')->whereNumber('enquiry')->name('reply');
        Route::patch('{enquiry}', 'update')->whereNumber('enquiry')->name('update');
    });
});
Route::middleware(['auth', 'role:super-user|admin', 'throttle:60,1', \App\Http\Middleware\CampActionFeedback::class])->prefix('backend/practice-camps')->name('backend.practice-camps.')->group(function () {
  Route::get('/', [\App\Http\Controllers\Backend\PracticeCampPlannerController::class, 'index'])->name('index');
  Route::post('/', [\App\Http\Controllers\Backend\PracticeCampPlannerController::class, 'store'])->name('store');
  Route::get('/{plan}', [\App\Http\Controllers\Backend\PracticeCampPlannerController::class, 'show'])->name('show');
  Route::post('/{plan}/candidates', [\App\Http\Controllers\Backend\PracticeCampPlannerController::class, 'add'])->name('add');
  Route::delete('/{plan}/candidates', [\App\Http\Controllers\Backend\PracticeCampPlannerController::class, 'remove'])->name('remove');
});

Route::middleware(['auth', 'role:super-user|admin', 'throttle:60,1', \App\Http\Middleware\CampActionFeedback::class])->prefix('backend/camps')->name('backend.camps.')->group(function () {
  $c = \App\Http\Controllers\Backend\CampManagementController::class;
  Route::post('/events/{event}', [$c, 'attach'])->name('attach');
  Route::get('/{plan}', [$c, 'show'])->name('show');
  Route::put('/{plan}/settings', [$c, 'settings'])->name('settings');
  Route::post('/{plan}/ranking-preview', [$c, 'rankingPreview'])->name('ranking-preview');
  Route::post('/{plan}/ranking-approval', [$c, 'rankingApprove'])->name('ranking-approve');
  Route::get('/{plan}/attendance/{activity}', [$c, 'attendance'])->whereIn('activity', ['camp', 'capping'])->name('attendance');
  Route::post('/{plan}/nominees', [$c, 'approve'])->name('approve');
  Route::post('/{plan}/roster-approval', [$c, 'approveRoster'])->name('approve-roster');
  Route::post('/{plan}/nominees/{nominee}/revoke', [$c, 'revokeNominee'])->name('revoke-nominee');
  Route::post('/{plan}/coaches', [$c, 'coach'])->name('coach');
  Route::post('/{plan}/coaches/{link}/revoke', [$c, 'revokeCoach'])->name('revoke-coach');
  Route::post('/{plan}/submissions/{submission}', [$c, 'reviewCoach'])->name('review-coach');
  Route::post('/{plan}/mail-review', [$c, 'mailReview'])->name('mail-review');
  Route::post('/{plan}/mail-reviews/{review}/queue', [$c, 'mailQueue'])->name('mail-queue');
});
Route::get('/camp-coaches/{token}', [\App\Http\Controllers\Frontend\CampController::class, 'coach'])->middleware('throttle:30,1')->name('camp.coach.show');
Route::post('/camp-coaches/{token}', [\App\Http\Controllers\Frontend\CampController::class, 'submit'])->middleware(['throttle:10,1', \App\Http\Middleware\CampActionFeedback::class])->name('camp.coach.submit');
Route::get('/camp-invitations/{token}', [\App\Http\Controllers\Frontend\CampController::class, 'invitation'])->middleware('throttle:30,1')->name('camp.invitation.show');
Route::post('/camp-invitations/{token}/decline', [\App\Http\Controllers\Frontend\CampController::class, 'decline'])->middleware(['auth', 'throttle:10,1', \App\Http\Middleware\CampActionFeedback::class])->name('camp.invitation.decline');
Route::get('/camp-invitations/{token}/decline', [\App\Http\Controllers\Frontend\CampController::class, 'declineInvitationPreview'])->middleware(['auth', 'throttle:30,1'])->name('camp.invitation.decline.preview');
Route::get('/events/{event}/camp-nominees/{nominee}', [\App\Http\Controllers\Frontend\CampController::class, 'nominee'])->whereNumber('nominee')->middleware('throttle:60,1')->name('camp.nominee.show');
Route::post('/events/{event}/camp-nominees/{nominee}/decline', [\App\Http\Controllers\Frontend\CampController::class, 'declineNominee'])->whereNumber('nominee')->middleware(['auth', 'throttle:10,1', \App\Http\Middleware\CampActionFeedback::class])->name('camp.nominee.decline');
Route::get('/events/{event}/camp-nominees/{nominee}/decline', [\App\Http\Controllers\Frontend\CampController::class, 'declineNomineePreview'])->whereNumber('nominee')->middleware(['auth', 'throttle:30,1'])->name('camp.nominee.decline.preview');

Route::middleware('auth')->prefix('host-an-event')->name('host-events.')->group(function () {
    Route::get('create', [\App\Http\Controllers\HostEventApplicationController::class, 'create'])->name('create');
    Route::post('suggestions', [\App\Http\Controllers\HostEventApplicationController::class, 'suggestions'])->middleware('throttle:30,1,host-capacity')->name('suggestions');
    Route::post('/', [\App\Http\Controllers\HostEventApplicationController::class, 'store'])->middleware('throttle:5,60,host-proposals')->name('store');
    Route::get('{application}', [\App\Http\Controllers\HostEventApplicationController::class, 'show'])->name('show');
});

$weeklyInstagram = \App\Http\Controllers\Backend\WeeklyInstagramWrapController::class;
Route::post('instagram-events/click', [\App\Http\Controllers\Backend\InstagramGrowthController::class, 'click'])
    ->middleware('throttle:10,1,instagram-growth-click')->name('instagram-growth.click');
Route::get('ig/{placement}', [\App\Http\Controllers\Backend\InstagramGrowthController::class, 'follow'])
    ->whereIn('placement', array_keys(\App\Http\Controllers\Backend\InstagramGrowthController::PLACEMENTS))
    ->name('instagram-growth.follow');
Route::get('instagram-events', [$weeklyInstagram, 'linkInBio'])->name('instagram-wrap.events');
Route::get('instagram-events/graphic/{wrap}', [$weeklyInstagram, 'image'])
    ->whereNumber('wrap')->middleware('signed')->name('instagram-wrap.image');
Route::get('instagram-events/monthly-graphic/{wrap}', [$weeklyInstagram, 'monthlyImage'])
    ->whereNumber('wrap')->middleware('signed')->name('instagram-movers.image');
Route::get('instagram-events/friday-graphic/{wrap}', [$weeklyInstagram, 'fridayImage'])
    ->whereNumber('wrap')->middleware('signed')->name('instagram-friday-entries.image');

Route::middleware(['auth', 'role:super-user', 'throttle:60,1'])->prefix('superadmin/marketing')->name('superadmin.marketing.')->group(function () use ($weeklyInstagram) {
    Route::get('instagram/growth', [\App\Http\Controllers\Backend\InstagramGrowthController::class, 'index'])->name('growth.index');
    Route::post('instagram/growth', [\App\Http\Controllers\Backend\InstagramGrowthController::class, 'sync'])->middleware('throttle:2,10,instagram-growth-sync')->name('growth.sync');
    Route::get('instagram-event-wraps', [\App\Http\Controllers\Backend\InstagramEventWrapController::class, 'index'])->name('instagram-event-wraps.index');
    Route::get('instagram/events', [\App\Http\Controllers\Backend\InstagramEventWrapController::class, 'index'])->name('instagram.events');
    Route::get('instagram/scheduled/{kind}', [\App\Http\Controllers\Backend\InstagramSchedulePreviewController::class, 'show'])
        ->whereIn('kind', ['weekly-auto', 'monthly', 'friday'])->name('instagram.scheduled');
    Route::get('instagram', [$weeklyInstagram, 'index'])->name('instagram.index');
    Route::post('instagram', [$weeklyInstagram, 'generate'])->name('instagram.generate');
    Route::post('instagram/{wrap}/recalculate', [$weeklyInstagram, 'recalculate'])->whereNumber('wrap')->name('instagram.recalculate');
    Route::get('instagram/{wrap}/preview', [$weeklyInstagram, 'preview'])->whereNumber('wrap')->name('instagram.preview');
    Route::get('instagram/{wrap}/rankings', [$weeklyInstagram, 'rankings'])->whereNumber('wrap')->name('instagram.rankings');
    Route::post('instagram/{wrap}/approve', [$weeklyInstagram, 'approve'])->whereNumber('wrap')->name('instagram.approve');
    Route::post('instagram/{wrap}/check', [$weeklyInstagram, 'check'])->whereNumber('wrap')->name('instagram.check');
    Route::get('applications', [\App\Http\Controllers\Backend\HostEventReviewController::class, 'index'])->name('applications.index');
    Route::get('applications/{application}', [\App\Http\Controllers\Backend\HostEventReviewController::class, 'show'])->name('applications.show');
    Route::post('applications/{application}/review', [\App\Http\Controllers\Backend\HostEventReviewController::class, 'review'])->name('applications.review');
    $controller = \App\Http\Controllers\Backend\MarketingPortalController::class;
    Route::get('/', [$controller, 'index'])->name('index');
    Route::get('contacts', [$controller, 'contacts'])->name('contacts.index');
    Route::get('contacts/create', [$controller, 'contactForm'])->name('contacts.create');
    Route::post('contacts', [$controller, 'saveContact'])->name('contacts.store');
    Route::get('contacts/{contact}/edit', [$controller, 'contactForm'])->name('contacts.edit');
    Route::put('contacts/{contact}', [$controller, 'saveContact'])->name('contacts.update');
    Route::delete('contacts/{contact}', [$controller, 'deleteContact'])->name('contacts.destroy');
    Route::get('campaigns', [$controller, 'campaigns'])->name('campaigns.index');
    Route::get('campaigns/create', [$controller, 'campaignForm'])->name('campaigns.create');
    Route::post('campaigns', [$controller, 'saveCampaign'])->name('campaigns.store');
    Route::get('campaigns/{campaign}/edit', [$controller, 'campaignForm'])->name('campaigns.edit');
    Route::put('campaigns/{campaign}', [$controller, 'saveCampaign'])->name('campaigns.update');
    Route::delete('campaigns/{campaign}', [$controller, 'deleteCampaign'])->name('campaigns.destroy');
    Route::get('calculator', [$controller, 'calculator'])->name('calculator');
    Route::post('calculator', [$controller, 'calculator'])->name('calculate');
});

Route::middleware(['auth', 'role:super-user', 'throttle:30,1'])->prefix('superadmin/player-plus')->name('superadmin.player-plus.')->group(function () {
  Route::get('/test-checkout/players/{player}', [\App\Http\Controllers\Backend\PlayerPlusTestCheckoutController::class, 'show'])->name('test-checkout.show');
  Route::post('/test-checkout/players/{player}', [\App\Http\Controllers\Backend\PlayerPlusTestCheckoutController::class, 'store'])->middleware(['agreement', 'profile.updated', 'throttle:5,1'])->name('test-checkout.store');
  Route::get('/manage', [\App\Http\Controllers\Backend\PlayerPlusManagementController::class, 'index'])->name('manage.index');
  Route::get('/manage/players/{player}', [\App\Http\Controllers\Backend\PlayerPlusManagementController::class, 'show'])->name('manage.show');
  Route::post('/manage/players/{player}', [\App\Http\Controllers\Backend\PlayerPlusManagementController::class, 'update'])->name('manage.update');
  Route::post('/manage/players/{player}/orders/{order}', [\App\Http\Controllers\Backend\PlayerPlusManagementController::class, 'orderAction'])->middleware('throttle:5,1,player-plus-admin-orders')->name('manage.order-action');
  Route::get('/', [\App\Http\Controllers\Backend\PlayerPlusReviewController::class, 'index'])->name('index');
  Route::get('/{order}', [\App\Http\Controllers\Backend\PlayerPlusReviewController::class, 'show'])->name('show');
  Route::post('/{order}/review', [\App\Http\Controllers\Backend\PlayerPlusReviewController::class, 'store'])->name('store');
});
Route::get('/account/statement', \App\Http\Controllers\AccountStatementController::class)
  ->middleware(['auth', 'throttle:30,1'])->name('account.statement');
Route::middleware(['auth', 'role:super-user', 'throttle:30,1'])->prefix('superadmin/account-statements')->name('superadmin.account-statements.')->group(function () {
  Route::get('/', [\App\Http\Controllers\Backend\AccountStatementController::class, 'index'])->name('index');
  Route::get('/{user}', [\App\Http\Controllers\Backend\AccountStatementController::class, 'show'])->name('show');
});
Route::get('/page-2', $controller_path . '\pages\Page2@index')->name('pages-page-2');
Route::get(
  '/events/ajax/home',
  [HomeController::class, 'get_events']
)->name('events.ajax.home');

Route::post('audit/interactions', [\App\Http\Controllers\AuditInteractionController::class, 'store'])
  ->middleware('throttle:60,1')
  ->name('audit.interactions.store');

// pages
Route::get('/pages/misc-error', $controller_path . '\pages\MiscError@index')->name('pages-misc-error');

//schedule controller

// authentication
Route::get('/auth/login-basic', $controller_path . '\authentications\LoginBasic@index')->name('auth-login-basic');
Route::get('/auth/register-basic', $controller_path . '\authentications\RegisterBasic@index')->name('auth-register-basic');

Route::get('/home/get_events', [HomeController::class, 'get_events'])->name('home.events.get');

//register
Route::get('registration/private/{link}', [\App\Http\Controllers\PrivateRegistrationLinkController::class, 'show'])->whereNumber('link')->middleware(['auth', 'agreement', 'profile.updated', 'throttle:30,1'])->name('registration.private.show');
Route::get('register/register/{id}', [RegisterController::class, 'register'])->middleware(['auth', 'agreement', 'profile.updated'])->name('register.register');
Route::middleware(['auth', 'throttle:15,1'])->prefix('cavaliers/events/{event}/categories/{categoryEvent}/nominations/{nomination}')->name('cavaliers.nominations.')->group(function () {
  Route::get('/decline', [\App\Http\Controllers\Frontend\CavaliersNominationController::class, 'decline'])->whereNumber('nomination')->name('decline');
  Route::post('/decline', [\App\Http\Controllers\Frontend\CavaliersNominationController::class, 'confirm'])->whereNumber('nomination')->name('decline.confirm');
});
Route::get('register/search-players', [RegisterController::class, 'searchPlayers'])->middleware('auth')->name('register.search.players');
Route::post('register/player-details', [RegisterController::class, 'getPlayerDetails'])->middleware('auth')->name('register.player.details');
Route::post('register/update-player-details', [RegisterController::class, 'updatePlayerDetails'])->middleware('auth')->name('register.update.player.details');
Route::post('register/registerAdmin', [RegisterController::class, 'registerPlayerInCategoryFromAdmin'])->middleware(['auth', 'role:super-user|admin'])->name('register.admin');
Route::post('register/payNowPayfast', [RegisterController::class, 'payNowPayfast'])->middleware(['auth', 'agreement', 'profile.updated'])->name('pay.now.payfast');
Route::post('register/payNowPayfastOrder', [RegisterController::class, 'payOrderPayfast'])->middleware(['auth', 'agreement', 'profile.updated'])->name('pay.order.payfast');

Route::middleware('auth')->prefix('masters')->name('masters.')->group(function () {
  Route::get('invitations', [\App\Http\Controllers\Frontend\MastersInvitationController::class, 'index'])->name('invitations.index');
  Route::get('invitations/{invitation}', [\App\Http\Controllers\Frontend\MastersInvitationController::class, 'show'])->name('invitations.show');
  Route::post('invitations/{invitation}/accept', [\App\Http\Controllers\Frontend\MastersInvitationController::class, 'accept'])->name('invitations.accept');
  Route::post('invitations/{invitation}/decline', [\App\Http\Controllers\Frontend\MastersInvitationController::class, 'decline'])->name('invitations.decline');
});

Route::middleware('auth')->prefix('interprovincial-trials')->name('interprovincial-trials.')->group(function () {
  Route::post('events/{event}/squad-slots/{slot}/participation', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'begin'])->middleware(['agreement', 'profile.updated', 'throttle:10,1'])->name('participation.begin');
  Route::get('events/{event}/participations/{participation}', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'show'])->name('participation.show');
  Route::post('events/{event}/participations/{participation}/payfast', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'payfast'])->middleware(['agreement', 'profile.updated', 'throttle:10,1'])->name('participation.payfast');
  Route::post('events/{event}/participations/{participation}/proof', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'proof'])->middleware(['agreement', 'profile.updated', 'throttle:10,1'])->name('participation.proof');
  Route::post('events/{event}/participations/{participation}/cancel', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'cancel'])->name('participation.cancel');
  Route::post('events/{event}/participations/{participation}/withdraw', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'withdraw'])->name('participation.withdraw');
  Route::get('events/{event}/participations/{participation}/refund', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'refund'])->name('participation.refund');
  Route::post('events/{event}/participations/{participation}/refund', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'requestRefund'])->name('participation.request-refund');
  Route::get('events/{event}/participation-proofs/{proof}', [\App\Http\Controllers\Frontend\TrialParticipationController::class, 'download'])->name('participation.download');
  Route::post('events/{event}/squad-slots/{slot}/respond', [\App\Http\Controllers\Frontend\TrialRegistrationController::class, 'respond'])->middleware(['agreement', 'profile.updated', 'throttle:10,1'])->name('squads.respond');
  Route::post('events/{event}/orders/{order}/proof', [\App\Http\Controllers\Frontend\TrialRegistrationController::class, 'upload'])->middleware(['agreement', 'profile.updated', 'throttle:10,1'])->name('proof.upload');
  Route::get('proofs/{proof}', [\App\Http\Controllers\Frontend\TrialRegistrationController::class, 'proof'])->name('proof.download');
  Route::get('events/{event}/categories/{categoryEvent}/nominations/{nomination}/profile', [\App\Http\Controllers\Frontend\InterprovincialTrialInvitationController::class, 'createNomineeProfile'])->middleware('throttle:10,1')->name('nominations.profile');
  Route::post('events/{event}/categories/{categoryEvent}/nominations/{nomination}/register', [\App\Http\Controllers\Frontend\InterprovincialTrialInvitationController::class, 'registerNomination'])->middleware(['agreement', 'profile.updated', 'throttle:10,1'])->name('nominations.register');
  Route::get('invitations', [\App\Http\Controllers\Frontend\InterprovincialTrialInvitationController::class, 'index'])->name('invitations.index');
  Route::get('invitations/{invitation}', [\App\Http\Controllers\Frontend\InterprovincialTrialInvitationController::class, 'show'])->middleware(['signed', 'throttle:30,1'])->name('invitations.show');
  Route::post('invitations/{invitation}/register', [\App\Http\Controllers\Frontend\InterprovincialTrialInvitationController::class, 'register'])->middleware(['agreement', 'profile.updated', 'throttle:10,1'])->name('invitations.register');
  Route::post('invitations/{invitation}/decline', [\App\Http\Controllers\Frontend\InterprovincialTrialInvitationController::class, 'decline'])->middleware('throttle:10,1')->name('invitations.decline');
});

Route::middleware('auth')->prefix('team-selection')->name('team-selection.')->group(function () {
  Route::get('invitations', [\App\Http\Controllers\Frontend\TeamSelectionInvitationController::class, 'index'])->name('invitations.index');
  Route::get('invitations/{invitation}', [\App\Http\Controllers\Frontend\TeamSelectionInvitationController::class, 'show'])->name('invitations.show');
  Route::get('invitations/{invitation}/clothing', [\App\Http\Controllers\Frontend\TeamSelectionInvitationController::class, 'clothing'])->name('invitations.clothing');
  Route::post('invitations/{invitation}/accept', [\App\Http\Controllers\Frontend\TeamSelectionInvitationController::class, 'accept'])->name('invitations.accept');
  Route::post('invitations/{invitation}/decline', [\App\Http\Controllers\Frontend\TeamSelectionInvitationController::class, 'decline'])->name('invitations.decline');
  Route::post('invitations/{invitation}/clothing-decision', [\App\Http\Controllers\Frontend\TeamSelectionInvitationController::class, 'clothingDecision'])->name('invitations.clothing-decision');
});

Route::get('masters/invitations/{invitation}/confirm-decline', [\App\Http\Controllers\Frontend\MastersInvitationController::class, 'confirmDecline'])
  ->middleware('signed')->name('masters.invitations.confirm-decline');

// Player Profile Update (frontend)
Route::middleware('auth')->group(function () {
  Route::get('/events/{event}/scoring/draws/{draw}/lucky-prize', [\App\Http\Controllers\Frontend\LuckyPrizeController::class, 'pool'])->name('frontend.scoring.lucky-prize.pool');
  Route::post('/events/{event}/scoring/draws/{draw}/lucky-prize', [\App\Http\Controllers\Frontend\LuckyPrizeController::class, 'spin'])->middleware('throttle:20,1')->name('frontend.scoring.lucky-prize.spin');
  Route::get('/player/profiles/pending', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'pending'])->name('player.profiles.pending');
  Route::get('/player/profile/create', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'create'])->name('player.profile.create');
  Route::post('/player/profile/create', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'storeNew'])->name('player.profile.store');
  Route::get('/player/{player}/profile/edit', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'edit'])->name('player.profile.edit');
  Route::put('/player/{player}/profile', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'update'])->name('player.profile.update');
  Route::post('/player/{player}/profile/confirm', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'confirm'])->name('player.profile.confirm');
  Route::get('/player/{player}/profile/status', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'status'])->name('player.profile.status');
  Route::delete('/player/{player}/remove', [\App\Http\Controllers\Frontend\PlayerProfileController::class, 'remove'])->name('player.profile.remove');
});

// Code of Conduct / Agreements (frontend)
Route::middleware('auth')->group(function () {
  Route::get('/agreements', [FrontendAgreementController::class, 'show'])->name('agreements.show');
  Route::post('/agreements/accept', [FrontendAgreementController::class, 'accept'])->name('agreements.accept');
  Route::post('/agreements/check', [FrontendAgreementController::class, 'check'])->name('agreements.check');
});
Route::get('/register/success/{order}', [RegisterController::class, 'registrationSuccess'])
  ->middleware('auth')
  ->name('frontend.registration.success');
Route::post(
  '/registration/hybrid/pay',
  [RegistrationPaymentController::class, 'hybridPay']
)->middleware(['auth', 'agreement', 'profile.updated'])->name('registration.hybrid.pay');

Route::post(
  '/registration/payfast-only/{order}',
  [RegistrationPaymentController::class, 'payfastOnly']
)->middleware(['auth', 'agreement', 'profile.updated'])->name('registration.payfast-only');

Route::post(
  '/registration/hybrid/apply-wallet',
  [RegistrationPaymentController::class, 'applyWallet']
)->middleware('auth')->name('registration.hybrid.apply-wallet');

Route::get(
  '/registration/checkout/{order}',
  [RegistrationPaymentController::class, 'checkout']
)->middleware(['auth', 'agreement', 'profile.updated'])->name('registration.checkout');

Route::get('/registration/payment-recovery/{recovery}', [RegistrationPaymentRecoveryController::class, 'show'])
  ->middleware(['auth', 'signed'])
  ->name('registration.recovery.show');
Route::post('/registration/payment-recovery/{recovery}/payfast', [RegistrationPaymentRecoveryController::class, 'payfast'])
  ->middleware(['auth', 'signed'])
  ->name('registration.recovery.payfast');

Route::post(
  '/registration/hybrid/complete/{orderId}',
  [RegistrationPaymentController::class, 'hybridComplete']
)->middleware('auth')->name('registration.hybrid.complete');

Route::get(
  '/registration/hybrid/cancel/{orderId}',
  [RegistrationPaymentController::class, 'hybridCancel']
)->middleware('auth')->name('registration.hybrid.cancel');

// Bank details submission (signed URL — no auth required, link sent by email)
Route::get(
  '/refund/bank-details/{user}',
  [\App\Http\Controllers\Frontend\BankDetailsController::class, 'show']
)->name('refund.bank-details.show');
Route::post(
  '/refund/bank-details/{user}',
  [\App\Http\Controllers\Frontend\BankDetailsController::class, 'store']
)->name('refund.bank-details.store');

Route::get(
  '/team/checkout/{order}',
  [TeamController::class, 'checkout']
)->name('team.checkout')->middleware('auth');
Route::prefix('team')->middleware('auth')->group(function () {

  Route::post(
    '/hybrid/pay',
    [\App\Http\Controllers\Frontend\RegistrationPaymentController::class, 'teamHybridPay']
  )->name('team.hybrid.pay');

  Route::post(
    '/hybrid/complete/{order}',
    [\App\Http\Controllers\Frontend\RegistrationPaymentController::class, 'teamHybridComplete']
  )->name('team.hybrid.complete');

  Route::get(
    '/hybrid/cancel/{order}',
    [\App\Http\Controllers\Frontend\RegistrationPaymentController::class, 'teamHybridCancel']
  )->name('team.hybrid.cancel');

});

  // Team Fixtures — Admin HQ routes
Route::get('backend/team-fixtures/create', [TeamFixtureController::class, 'create'])
  ->middleware('auth')
  ->name('backend.team-fixtures.create');

Route::post('backend/team-fixtures', [TeamFixtureController::class, 'store'])
  ->middleware('auth')
  ->name('backend.team-fixtures.store');

Route::post('backend/team-fixtures/{team_fixture}/insert-score', [TeamFixtureController::class, 'insertScore'])
  ->middleware('auth')
  ->name('backend.team-fixtures.insertScore');




// Registration creation is public by design. The unused resource update and
// delete endpoints must not be exposed.
Route::resource('reg', RegisterController::class)->only(['store']);

//event
Route::get('events/success/{id}', [EventController::class, 'success'])->name('event.success');


Route::post('notify', [RegisterController::class, 'notify'])->name('notify');

Route::post('notifyClothing', [RegisterController::class, 'notifyClothing'])->name('notify.clothing');
Route::post('notify_order', [RegisterController::class, 'notify_order'])->name('notify_order');
Route::post('notify_team', [RegisterController::class, 'notify_team'])->name('notify.team');
Route::get('events/cancel', [EventController::class, 'cancel'])->name('event.cancel');
Route::get('events/ajax/series', [RankingController::class, 'seriesAllAjax'])->name('ajax.series.all');
// Event viewing remains public. Every event-management action requires an
// authenticated user and is additionally authorized in EventController.
Route::resource('events', EventController::class)->only(['index', 'show']);
Route::get('announcement-inbox', \App\Http\Controllers\Frontend\AnnouncementInboxController::class)
  ->middleware('auth')->name('announcement-inbox');
Route::post('announcement-reads', \App\Http\Controllers\Frontend\AnnouncementReadController::class)
  ->middleware(['auth', 'throttle:60,1'])->name('announcement-reads');
Route::get('events/{event}/documents/{file}', [FileController::class, 'publicShow'])
  ->name('events.documents.show');
Route::resource('events', EventController::class)
  ->only(['create', 'store', 'edit', 'update', 'destroy'])
  ->middleware('auth');
Route::get('events/{event}/results', [EventController::class, 'results'])->name('events.results');
Route::post(
  '/registrations/{registration}/refund/process',
  [\App\Http\Controllers\Frontend\RegistrationRefundController::class, 'process']
)->middleware('auth')
  ->name('registrations.refund.process');
Route::post(
  '/registrations/{registration}/withdraw',
  [RegistrationWithdrawController::class, 'withdraw']
)
  ->middleware('auth')
  ->name('registrations.withdraw');

Route::get(
  '/registrations/{registration}/refund/choose',
  [\App\Http\Controllers\Frontend\RegistrationRefundController::class, 'choose']
)->middleware('auth')
  ->name('registrations.refund.choose');
Route::post(
  '/registrations/{registration}/refund/request',
  [\App\Http\Controllers\Frontend\RegistrationRefundController::class, 'store']
)->middleware('auth')
  ->name('registrations.refund.request');

Route::get(
  '/my/refunds',
  [\App\Http\Controllers\Frontend\RegistrationRefundController::class, 'myRefunds']
)->middleware('auth')
  ->name('my.refunds');

Route::post(
  '/registrations/{entry}/move-category',
  [\App\Http\Controllers\Frontend\RegistrationCategoryMoveController::class, 'move']
)->middleware('auth')
  ->name('registrations.moveCategory');

Route::middleware('auth')->controller(\App\Http\Controllers\Frontend\RegistrationCategoryMoveController::class)->group(function () {
  Route::post('/registrations/{entry}/category-quote', 'quote')->name('registrations.categoryQuote');
  Route::get('/category-changes/{adjustment}', 'show')->name('registrations.categoryAdjustment.show');
  Route::post('/category-changes/{adjustment}/pay', 'pay')->name('registrations.categoryAdjustment.pay');
  Route::post('/category-changes/{adjustment}/cancel', 'cancel')->name('registrations.categoryAdjustment.cancel');
});

// routes/web.php (admin section)




Route::middleware(['auth', 'role:super-user'])
  ->prefix('admin/refunds')
  ->group(function () {

    Route::get(
      '/bank',
      [RegistrationRefundController::class, 'bankIndex']
    )->name('admin.registration.refunds.bank.index');

    Route::get(
      '/bank/{registration}',
      [RegistrationRefundController::class, 'bankShow']
    )->name('admin.registration.refunds.bank.show');

    Route::post(
      '/bank/{registration}/complete',
      [RegistrationRefundController::class, 'bankComplete']
    )->name('admin.registration.refunds.bank.complete');

    // Mark team bank refund as completed (admin)
    Route::post(
      '/bank/team/{order}/complete',
      [RegistrationRefundController::class, 'bankCompleteTeam']
    )->name('admin.registration.refunds.bank.complete.team');
  });




Route::middleware(['auth', 'role:super-user'])
  ->prefix('backend/refunds')
  ->name('admin.refunds.')
  ->group(function () {

    Route::get('bank', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'index'
    ])->name('bank.index');

    Route::get('bank/{registration}', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'show'
    ])->name('bank.show');

    Route::post('events/{event}/bank/{registration}/wallet-conversion/preview', [
      App\Http\Controllers\Backend\BankRefundController::class, 'walletConversionPreview'
    ])->name('bank.wallet-conversion.preview');

    Route::post('events/{event}/bank/{registration}/wallet-conversion/complete', [
      App\Http\Controllers\Backend\BankRefundController::class, 'walletConversionComplete'
    ])->name('bank.wallet-conversion.complete');

    Route::post('{registration}/complete', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'complete'
    ])->name('bank.complete');

    Route::post('{registration}/waive', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'waive'
    ])->name('bank.waive');
    
    // Mark a team refund as completed
    Route::post('team/{order}/complete', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'completeTeam'
    ])->name('bank.complete.team');

    Route::post('team/{order}/waive', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'waiveTeam'
    ])->name('bank.waive.team');

    Route::get('{registration}/payfast-query', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'queryPayfast'
    ])->name('bank.payfast-query');

    Route::post('{registration}/request-bank-details', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'requestBankDetails'
    ])->name('bank.request-bank-details');

    Route::post('{registration}/save-bank-details', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'saveBankDetails'
    ])->name('bank.save-bank-details');

    // Bulk: mark all selected pending bank refunds as completed (manual)
    Route::post('bulk-complete', [
      App\Http\Controllers\Backend\BankRefundController::class,
      'bulkComplete'
    ])->name('bank.bulk-complete');
  });



Route::middleware([
  'auth:sanctum',
  config('jetstream.auth_session'),
  'verified'
])->group(function () {
});

//backend
Route::prefix('backend')->middleware('auth')->group(function () {

  Route::prefix('interprovincial-trials')->name('backend.interprovincial-trials.')->group(function () {
    Route::get('events/{event}/communications', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'index'])->name('communications.index');
    Route::post('events/{event}/communications/preview', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'preview'])->name('communications.preview');
    Route::post('events/{event}/communications/send', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'send'])->name('communications.send');
    Route::get('events/{event}/nominations/email', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'composeNomineeEmail'])->name('communications.nominees.compose');
    Route::post('events/{event}/nominations/email/preview', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'previewNomineeEmail'])->name('communications.nominees.preview');
    Route::post('events/{event}/communications/templates', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'templates'])->name('communications.templates');
    Route::post('events/{event}/communications/schedules', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'schedules'])->name('communications.schedules');
    Route::post('events/{event}/communications/schedules/{schedule}/pause', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'pause'])->name('communications.pause');
    Route::post('events/{event}/communications/logs/{log}/retry', [\App\Http\Controllers\Backend\TrialCommunicationController::class, 'retry'])->name('communications.retry');
    Route::get('events/{event}/programme', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'index'])->name('programme.index');
    Route::post('events/{event}/squad-slots/{slot}/respond', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'respond'])->name('programme.respond');
    Route::post('events/{event}/squad-slots/{slot}/remove', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'remove'])->name('programme.remove');
    Route::post('events/{event}/squad-slots/{slot}/propose', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'propose'])->name('programme.propose');
    Route::post('events/{event}/proposals/{proposal}/approve', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'approve'])->name('programme.approve');
    Route::post('events/{event}/players/{player}/colour', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'colour'])->name('programme.colour');
    Route::post('events/{event}/entries/{entry}/ranking-disposition', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'disposition'])->name('programme.disposition');
    Route::post('events/{event}/entries/{entry}/refund', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'refundRequest'])->name('programme.refund-request');
    Route::post('events/{event}/entries/{entry}/refund/complete', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'refundComplete'])->name('programme.refund-complete');
    Route::put('events/{event}/programme', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'settings'])->name('programme.settings');
    Route::post('events/{event}/programme/teams', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'generate'])->name('programme.generate');
    Route::post('events/{event}/drafts/{draft}/swap', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'swap'])->name('programme.swap');
    Route::post('events/{event}/drafts/{draft}/finalise', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'finalise'])->name('programme.finalise');
    Route::post('events/{event}/drafts/{draft}/review', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'review'])->name('programme.review');
    Route::post('events/{event}/proofs/{proof}/verify', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'verify'])->name('proof.verify');
    Route::post('events/{event}/proofs/{proof}/reject', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'rejectProof'])->name('proof.reject');
    Route::post('events/{event}/orders/{order}/mark-paid', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'markPaid'])->name('orders.mark-paid');
    Route::post('events/{event}/participations/{participation}/mark-paid', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'participationPaid'])->name('participations.mark-paid');
    Route::post('events/{event}/squad-slots/{slot}/collect', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'participationCollect'])->name('participations.collect');
    Route::post('events/{event}/participation-proofs/{proof}/verify', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'participationVerify'])->name('participations.verify');
    Route::post('events/{event}/participations/{participation}/refund', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'participationRefund'])->name('participations.refund');
    Route::post('events/{event}/participation-proofs/{proof}/reject', [\App\Http\Controllers\Backend\TrialRefundRecoveryController::class, 'rejectProof'])->name('participations.reject-proof');
    Route::get('events/{event}/refund-recovery', [\App\Http\Controllers\Backend\TrialRefundRecoveryController::class, 'index'])->name('refund-recovery.index');
    Route::post('events/{event}/participations/{participation}/refund-recovery', [\App\Http\Controllers\Backend\TrialRefundRecoveryController::class, 'recover'])->name('refund-recovery.recover');
    Route::post('events/{event}/participations/{participation}/refund/complete', [\App\Http\Controllers\Backend\TrialProgrammeController::class, 'participationRefundComplete'])->name('participations.refund-complete');
    Route::get('events/{event}/invitations', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'index'])->name('invitations.index');
    Route::get('events/{event}/players', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'players'])
      ->middleware('throttle:30,1')->name('players.index');
    Route::post('events/{event}/nominations/previous-results/preview', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'previewPreviousResults'])->middleware('throttle:30,1')->name('nominations.previous-results.preview');
    Route::post('events/{event}/nominations/previous-results', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'importPreviousResults'])->middleware('throttle:30,1')->name('nominations.previous-results.store');
    Route::post('events/{event}/nominations', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'nominateForCategory'])->name('nominations.bulk-store');
    Route::post('events/{event}/nominations/no-profile', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'nominateWithoutProfile'])->name('nominations.no-profile');
    Route::put('events/{event}/categories/{categoryEvent}/nominations/{nomination}/email', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'updateNomineeEmail'])->name('nominations.email');
    Route::put('events/{event}/nominations/publication', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'publication'])->name('nominations.publication');
    Route::post('events/{event}/categories/{categoryEvent}/nominations', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'nominate'])->name('nominations.store');
    Route::delete('events/{event}/categories/{categoryEvent}/nominations/{nomination}', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'removeNomination'])->name('nominations.destroy');
    Route::post('events/{event}/categories/{categoryEvent}/nominations/{nominationId}/reactivate', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'reactivateNomination'])->whereNumber('nominationId')->name('nominations.reactivate');
    Route::post('events/{event}/categories/{categoryEvent}/nominations/{nomination}/administer', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'administerNomination'])->name('nominations.administer');
    Route::post('events/{event}/invitations/prepare', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'prepare'])->name('invitations.prepare');
    Route::post('events/{event}/invitations/send', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'sendCurrent'])->name('invitations.send-current');
    Route::post('events/{event}/invitations/send-preview', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'previewSend'])
      ->middleware('throttle:30,1')->name('invitations.send-preview');
    Route::post('events/{event}/invitations/send-preview/queue', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'queuePreviewedSend'])
      ->middleware('throttle:10,1')->name('invitations.send-preview.queue');
    Route::put('events/{event}/batches/{batch}/message', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'saveMessage'])->name('batches.message');
    Route::post('events/{event}/batches/{batch}/review', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'review'])->name('batches.review');
    Route::post('events/{event}/batches/{batch}/send', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'send'])->name('batches.send');
    Route::post('events/{event}/batches/{batch}/invitations/{invitation}/retry', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'retry'])->name('invitations.retry');
    Route::post('events/{event}/invitations/{invitation}/retry-follow-up', [\App\Http\Controllers\Backend\InterprovincialTrialInvitationController::class, 'retryFollowUp'])
      ->middleware('throttle:10,1')->name('invitations.retry-follow-up');
  });

  Route::middleware('role:super-user|admin')->prefix('masters')->name('backend.masters.')->group(function () {
    Route::get('events/{event}/setup', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'setup'])->name('setup');
    Route::post('events/{event}/sync-categories', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'syncCategories'])->name('sync-categories');
    Route::post('events/{event}/categories', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'updateCategories'])->name('categories.update');
    Route::patch('events/{event}/categories/{link}', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'updateCategory'])->name('category.update');
    Route::post('events/{event}/generate', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'generate'])->name('generate');
    Route::get('batches/{batch}', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'show'])->name('show');
    Route::get('batches/{batch}/review', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'review'])->name('review');
    Route::delete('batches/{batch}/ranking-lists/{rankingListId}', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'removeRankingList'])->name('remove-ranking-list');
    Route::post('batches/{batch}/restart', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'restart'])->name('restart');
    Route::get('batches/{batch}/restart', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'restartPage'])->name('restart.page');
    Route::get('batches/{batch}/readiness', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'readiness'])->name('readiness');
    Route::patch('batches/{batch}/details', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'updateDetails'])->name('details.update');
    Route::patch('batches/{batch}/deadlines/extend', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'extendDeadlines'])->name('deadlines.extend');
    Route::post('batches/{batch}/send-invitations', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'sendInvitations'])->name('send-invitations');
    Route::post('batches/{batch}/send-invitations/preview', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'previewInitial'])->name('send-invitations.preview');
    Route::post('batches/{batch}/publish-names', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'publishNamesOnly'])->name('publish-names');
    Route::post('batches/{batch}/public-list', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'togglePublicList'])->name('public-list.toggle');
    Route::post('batches/{batch}/registration', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'toggleRegistration'])->name('registration.toggle');
    Route::patch('invitations/{invitation}', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'updateInvitation'])->name('invitation.update');
    Route::delete('invitations/{invitation}', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'removeInvitation'])->name('invitation.remove');
    Route::post('invitations/{invitation}/remove', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'removeInvitation'])->name('invitation.remove.post');
    Route::post('invitations/{invitation}/restore', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'restoreInvitation'])->name('invitation.restore');
    Route::post('invitations/{invitation}/mark-paid', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'markPaid'])->name('invitation.mark-paid');
    Route::get('invitations/{invitation}/preview', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'previewInvitation'])->name('invitation.preview');
    Route::post('batches/{batch}/auto-replacement', [\App\Http\Controllers\Backend\MastersInvitationController::class, 'toggleAutoReplacement'])->name('toggle-auto');
  });

  Route::get('email/issues', [\App\Http\Controllers\Backend\EventMailLogController::class, 'issues'])->name('backend.email-issues');
  Route::post('email/issues/clear', [\App\Http\Controllers\Backend\EventMailLogController::class, 'clearIssues'])->name('backend.email-issues.clear');
  Route::prefix('event/{event}/email-log')->name('backend.event-mail-log.')->group(function () {
    Route::post('/clear', [\App\Http\Controllers\Backend\EventMailLogController::class, 'clear'])->name('clear');
    Route::get('/{log}/retry-preview', [\App\Http\Controllers\Backend\EventMailLogController::class, 'retryPreview'])->name('retry-preview');
    Route::post('/{log}/retry', [\App\Http\Controllers\Backend\EventMailLogController::class, 'retry'])->name('retry');
    Route::get('/', [\App\Http\Controllers\Backend\EventMailLogController::class, 'index'])->name('index');
    Route::get('/{log}', [\App\Http\Controllers\Backend\EventMailLogController::class, 'show'])->name('show');
    Route::post('/issues/{issue}/acknowledge', [\App\Http\Controllers\Backend\EventMailLogController::class, 'acknowledge'])->name('acknowledge');
  });
  Route::prefix('event/{event}/communications')->name('backend.event-communications.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Backend\EventCommunicationController::class, 'index'])->name('index');
    Route::post('/preview', [\App\Http\Controllers\Backend\EventCommunicationController::class, 'preview'])->name('preview');
    Route::get('/review/{batch}', [\App\Http\Controllers\Backend\EventCommunicationController::class, 'review'])->name('review');
    Route::post('/send', [\App\Http\Controllers\Backend\EventCommunicationController::class, 'send'])->name('send');
    Route::post('/drafts/{draft}/preview', [\App\Http\Controllers\Backend\EventCommunicationController::class, 'reviewDraft'])->name('drafts.preview');
    Route::post('/logs/{log}/retry-preview', [\App\Http\Controllers\Backend\EventCommunicationController::class, 'retryPreview'])->name('retry-preview');
  });

  Route::prefix('team-selection')->name('backend.team-selection.')->group(function () {
    Route::get('events/{event}/regions/{region}/profile-matches', [\App\Http\Controllers\Backend\ImportedRosterProfileMatchController::class, 'regionIndex'])->name('region-profile-matches.index');
    Route::post('events/{event}/regions/{region}/profile-matches', [\App\Http\Controllers\Backend\ImportedRosterProfileMatchController::class, 'regionStore'])->name('region-profile-matches.store');
    Route::get('events/{event}/teams/{team}/profile-matches', [\App\Http\Controllers\Backend\ImportedRosterProfileMatchController::class, 'index'])->name('profile-matches.index');
    Route::post('events/{event}/teams/{team}/profile-matches', [\App\Http\Controllers\Backend\ImportedRosterProfileMatchController::class, 'store'])->name('profile-matches.store');
    Route::get('events/{event}', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'index'])->name('index');
    Route::get('events/{event}/regions/{eventRegion}/manager-preview', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'managerPreview'])->name('manager.preview');
    Route::get('events/{event}/users', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'searchUsers'])->name('users.search');
    Route::post('events/{event}/regions/{eventRegion}/link', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'link'])->name('link');
    Route::delete('events/{event}/sources/{source}', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'unlink'])->name('unlink');
    Route::post('events/{event}/sources/{source}/teams', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'createTeams'])->name('teams.create');
    Route::get('events/{event}/sources/{source}/preview', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'preview'])->name('preview');
    Route::post('events/{event}/sources/{source}/import', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'import'])->name('import');
    Route::post('events/{event}/imports/{selectionImport}/send', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'send'])->name('send');
    Route::post('events/{event}/imports/{selectionImport}/email-preview', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'previewEmail'])->name('email.preview');
    Route::post('events/{event}/imports/{selectionImport}/restart', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'restart'])->name('restart');
    Route::patch('events/{event}/imports/{selectionImport}/deadlines', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'extendDeadlines'])->name('deadlines.extend');
    Route::patch('events/{event}/imports/{selectionImport}/replacement-mode', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'updateReplacementMode'])->name('replacement-mode.update');
    Route::post('events/{event}/imports/{selectionImport}/emails/retry', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'retryFailed'])->name('emails.retry');
    Route::put('events/{event}/regions/{eventRegion}/manager', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'assignManager'])->name('manager.assign');
    Route::post('events/{event}/regions/{eventRegion}/announcements', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'storeAnnouncement'])->name('announcements.store');
    Route::delete('events/{event}/regions/{eventRegion}/announcements/{announcement}', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'destroyAnnouncement'])->name('announcements.destroy');
    Route::post('events/{event}/regions/{eventRegion}/announcements/{announcement}/retry', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'retryAnnouncement'])->name('announcements.retry');
    Route::patch('events/{event}/regions/{eventRegion}/teams/{team}', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'updateTeam'])->name('teams.update');
    Route::patch('events/{event}/regions/{eventRegion}/teams/{team}/publication', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'updateTeamPublication'])->name('teams.publication.update');
    Route::post('events/{event}/regions/{eventRegion}/teams/publish', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'publishAllTeams'])->name('teams.publish-all');
    Route::patch('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/{noProfileTeamPlayer}', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'updateImportedPlayer'])->name('imported-players.update');
    Route::patch('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/{noProfileTeamPlayer}/email', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'updateImportedPlayerEmail'])->name('imported-players.email.update');
    Route::get('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/{noProfileTeamPlayer}/profiles', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'searchImportedPlayerProfiles'])->name('imported-players.profiles.search');
    Route::patch('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/{noProfileTeamPlayer}/profile', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'relinkImportedPlayer'])->name('imported-players.profile.update');
    Route::delete('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/{noProfileTeamPlayer}/profile', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'unlinkImportedPlayer'])->name('imported-players.profile.destroy');
    Route::post('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/{noProfileTeamPlayer}/payment-transfer', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'transferImportedPayment'])->name('imported-players.payment.transfer');
    Route::post('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/{noProfileTeamPlayer}/move', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'moveImportedPlayer'])->name('imported-players.move');
    Route::put('events/{event}/regions/{eventRegion}/teams/{team}/imported-players/order', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'reorderImportedPlayers'])->name('imported-players.reorder');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/unavailable', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'markUnavailable'])->name('invitations.unavailable');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/replace', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'replace'])->name('invitations.replace');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/restore', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'restoreDeclined'])->name('invitations.restore');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/email/send-restored', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'sendRestoredInvitation'])->name('invitations.email.send-restored');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/mark-paid-privately', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'markPaidPrivately'])->name('invitations.mark-paid-privately');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/undo-private-payment', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'undoPrivatePayment'])->name('invitations.undo-private-payment');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/cash-refund', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'recordCashRefund'])->name('invitations.cash-refund');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/payment-transfer', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'transferInvitationPayment'])->name('invitations.payment.transfer');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/move', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'moveRosterRank'])->name('invitations.move');
    Route::put('events/{event}/imports/{selectionImport}/teams/{team}/order', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'reorderRoster'])->name('teams.order');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/promote-reserve', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'promoteReserveManually'])->name('invitations.promote-reserve');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/activate', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'activateReserve'])->name('invitations.activate');
    Route::post('events/{event}/imports/{selectionImport}/invitations/email/send-pending-activated', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'sendPendingActivatedInvitations'])->name('invitations.email.send-pending-activated');
    Route::post('events/{event}/imports/{selectionImport}/invitations/email/custom-preview', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'previewCustomPendingActivatedInvitations'])->name('invitations.email.custom-preview');
    Route::post('events/{event}/imports/{selectionImport}/invitations/email/custom-send', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'sendCustomPendingActivatedInvitations'])->name('invitations.email.custom-send');
    Route::get('events/{event}/imports/{selectionImport}/teams/{team}/players', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'searchPlayers'])->name('players.search');
    Route::post('events/{event}/imports/{selectionImport}/teams/{team}/players', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'addPlayer'])->name('players.add');
    Route::get('events/{event}/imports/{selectionImport}/invitations/{invitation}/email', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'viewSentInvitation'])->name('invitations.email.view');
    Route::post('events/{event}/imports/{selectionImport}/invitations/{invitation}/email/resend', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'resendInvitation'])->name('invitations.email.resend');
    Route::post('events/{event}/regions/{eventRegion}/roster-email', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'sendRosterMessage'])->name('roster-email.send');
    Route::post('events/{event}/regions/{eventRegion}/roster-email/preview', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'previewRosterAudience'])->name('roster-email.preview');
    Route::post('events/{event}/roster-email', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'sendEventRosterMessage'])->name('event-roster-email.send');
    Route::post('events/{event}/roster-email/preview', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'previewEventRosterAudience'])->name('event-roster-email.preview');
    Route::post('events/{event}/regions/{eventRegion}/final-reminders', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'sendFinalReminder'])->name('final-reminders.send');
    Route::post('events/{event}/regions/{eventRegion}/imported-contacts', [\App\Http\Controllers\Backend\TeamSelectionInvitationController::class, 'enrichImportedContacts'])->name('imported-contacts.enrich');
  });

  // Add these inside the backend/authenticated group (apply same middleware as other admin routes)
  Route::post('backend/users/{user}/add-role', [\App\Http\Controllers\Backend\UserController::class, 'addRole'])
    ->name('backend.users.addRole')
    ->middleware(['auth', 'role:super-user']);

  Route::post('backend/users/{user}/remove-role', [\App\Http\Controllers\Backend\UserController::class, 'removeRole'])
    ->name('backend.users.removeRole')
    ->middleware(['auth', 'role:super-user']);

  // Role management (create/delete roles)
  Route::post('backend/roles', [\App\Http\Controllers\Backend\RoleController::class, 'store'])
    ->name('backend.roles.store')
    ->middleware(['auth', 'role:super-user']);

  Route::delete('backend/roles/{role}', [\App\Http\Controllers\Backend\RoleController::class, 'destroy'])
    ->name('backend.roles.destroy')
    ->middleware(['auth', 'role:super-user']);

  // Code of Conduct / Agreements (admin)
  Route::prefix('agreements')->middleware('role:super-user|admin')->group(function () {
    Route::get('/', [BackendAgreementController::class, 'index'])->name('backend.agreements.index');
    Route::get('/create', [BackendAgreementController::class, 'create'])->name('backend.agreements.create');
    Route::post('/', [BackendAgreementController::class, 'store'])->name('backend.agreements.store');
    Route::get('/{agreement}', [BackendAgreementController::class, 'show'])->name('backend.agreements.show');
    Route::get('/{agreement}/edit', [BackendAgreementController::class, 'edit'])->name('backend.agreements.edit');
    Route::put('/{agreement}', [BackendAgreementController::class, 'update'])->name('backend.agreements.update');
    Route::post('/{agreement}/duplicate', [BackendAgreementController::class, 'duplicate'])->name('backend.agreements.duplicate');
    Route::post('/{agreement}/set-active', [BackendAgreementController::class, 'setActive'])->name('backend.agreements.setActive');
  });

  // Disciplinary & Suspension Tracker
  // Legacy points tracker is retained for historical compatibility and is now
  // super-user only. Event administrators use the scoped case workflow below.
  Route::prefix('disciplinary')->middleware('role:super-user')->group(function () {
    Route::get('/', [DisciplinaryController::class, 'index'])->name('backend.disciplinary.index');
    Route::get('/create', [DisciplinaryController::class, 'create'])->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)->name('backend.disciplinary.create');
    Route::post('/', [DisciplinaryController::class, 'store'])->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)->name('backend.disciplinary.store');
    Route::get('/player/{playerId}', [DisciplinaryController::class, 'playerProfile'])->name('backend.disciplinary.player');
    Route::get('/violation/{id}/edit', [DisciplinaryController::class, 'editViolation'])->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)->name('backend.disciplinary.violation.edit');
    Route::put('/violation/{id}', [DisciplinaryController::class, 'updateViolation'])->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)->name('backend.disciplinary.violation.update');
    Route::delete('/violation/{id}', [DisciplinaryController::class, 'destroyViolation'])->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)->name('backend.disciplinary.violation.destroy');
    Route::post('/suspension/{suspensionId}/lift', [DisciplinaryController::class, 'liftSuspension'])->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)->name('backend.disciplinary.suspension.lift');
    // Settings
    Route::get('/settings', [DisciplineSettingsController::class, 'index'])->name('backend.disciplinary.settings');
    Route::post('/settings', [DisciplineSettingsController::class, 'updateSettings'])->name('backend.disciplinary.settings.update');
    Route::post('/violation-type', [DisciplineSettingsController::class, 'storeViolationType'])->name('backend.disciplinary.violation-type.store');
    Route::put('/violation-type/{violationType}', [DisciplineSettingsController::class, 'updateViolationType'])->name('backend.disciplinary.violation-type.update');
    Route::delete('/violation-type/{violationType}', [DisciplineSettingsController::class, 'destroyViolationType'])->name('backend.disciplinary.violation-type.destroy');
  });

  Route::prefix('player-performance/membership-preview')->middleware('role:super-user')->name('backend.player-performance.membership-preview.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Backend\PlayerMembershipPreviewController::class, 'directory'])->name('directory');
    Route::get('/leaderboard', [\App\Http\Controllers\Backend\PlayerMembershipPreviewController::class, 'leaderboard'])->name('leaderboard');
    Route::get('/membership', [\App\Http\Controllers\Backend\PlayerMembershipPreviewController::class, 'membership'])->name('membership');
    Route::get('/alerts', [\App\Http\Controllers\Backend\PlayerMembershipPreviewController::class, 'alerts'])->name('alerts');
    Route::get('/compare', [\App\Http\Controllers\Backend\PlayerMembershipPreviewController::class, 'compare'])->name('compare');
    Route::get('/players/{player}', [\App\Http\Controllers\Backend\PlayerMembershipPreviewController::class, 'detail'])->whereNumber('player')->name('detail');
  });

  Route::get('player-performance/name-ratings', \App\Http\Controllers\Backend\PlayerRatingBadgeController::class)->name('backend.player-performance.badges');
  Route::get('player-performance/ratings', [\App\Http\Controllers\Backend\PlayerRatingLeaderboardController::class, 'site'])->middleware('role:super-user')->name('backend.player-performance.ratings');
  Route::get('player-performance/ctr-approvals', [BackendEventController::class, 'ctrApprovals'])->middleware('role:super-user')->name('backend.events.ctr-approvals');
  Route::get('player-performance/ratings/movements', \App\Http\Controllers\Backend\PlayerRatingMovementsController::class)->middleware('role:super-user')->name('backend.player-performance.movements');
  Route::get('player-performance/masters-review', [\App\Http\Controllers\Backend\MastersQualificationReviewController::class, 'index'])->middleware('role:super-user')->name('backend.player-performance.masters-review');
  Route::post('player-performance/ratings/refresh', [\App\Http\Controllers\Backend\PlayerRatingLeaderboardController::class, 'refresh'])->middleware('role:super-user')->name('backend.player-performance.ratings.refresh');
  Route::get('player-performance/ratings/status', [\App\Http\Controllers\Backend\PlayerRatingLeaderboardController::class, 'status'])->middleware('role:super-user')->name('backend.player-performance.ratings.status');
  Route::get('events/{event}/player-ratings', [\App\Http\Controllers\Backend\PlayerRatingLeaderboardController::class, 'event'])->middleware('role:super-user')->name('backend.player-performance.event-ratings');
  Route::get('events/{event}/rating-identity-review', [\App\Http\Controllers\Backend\HistoricalIdentityReviewController::class, 'index'])->middleware('role:super-user')->name('backend.player-performance.identity-review');
  Route::post('events/{event}/rating-identity-review/proposals', [\App\Http\Controllers\Backend\HistoricalIdentityReviewController::class, 'store'])->middleware('role:super-user')->name('backend.player-performance.identity-proposals');
  Route::post('events/{event}/rating-identity-review/preview', [\App\Http\Controllers\Backend\HistoricalIdentityReviewController::class, 'preview'])->middleware('role:super-user')->name('backend.player-performance.identity-preview');
  Route::get('player-performance', [\App\Http\Controllers\Backend\PlayerPerformancePilotController::class, 'index'])->middleware('role:super-user')->name('backend.player-performance.index');
  Route::get('player-performance/players', [\App\Http\Controllers\Backend\PlayerPerformancePilotController::class, 'directory'])->middleware('role:super-user')->name('backend.player-performance.directory');
  Route::get('player-performance/players/{player}', [\App\Http\Controllers\Backend\PlayerPerformancePilotController::class, 'show'])->middleware('role:super-user')->name('backend.player-performance.show');

  // Super Admin Dashboard
  // Platform Health Dashboard
  Route::middleware('role:super-user')->group(function () {
    Route::prefix('superadmin/calendar-regions')->name('superadmin.calendar-regions.')->controller(\App\Http\Controllers\Backend\CalendarRegionController::class)->group(function () {
      Route::get('/', 'index')->name('index');
      Route::post('/', 'store')->name('store');
      Route::patch('{calendarRegion}', 'update')->whereNumber('calendarRegion')->name('update');
    });
    Route::get('superadmin/player-plus/addons', [\App\Http\Controllers\Backend\PlayerPlusAddonController::class, 'index'])->name('superadmin.player-plus.addons');
    Route::patch('superadmin/player-plus/addons', [\App\Http\Controllers\Backend\PlayerPlusAddonController::class, 'update'])->name('superadmin.player-plus.addons.update');
    Route::post('settings/player-plus-price', [SettingsController::class, 'storePlusPrice'])->name('settings.player-plus-price');
    Route::post('settings/player-plus-monthly', [SettingsController::class, 'storePlusMonthly'])->name('settings.player-plus-monthly');
    Route::get('superadmin/mail-history', [\App\Http\Controllers\Backend\SuperAdminController::class, 'mailHistory'])
      ->name('backend.superadmin.mail-history');

    Route::get('superadmin/api-integrations', [\App\Http\Controllers\Backend\ApiIntegrationController::class, 'index'])
      ->name('superadmin.api-integrations.index');

    Route::get('superadmin/audit', [\App\Http\Controllers\Backend\AuditEventController::class, 'index'])
      ->name('superadmin.audit.index');
    Route::get('superadmin/audit/export', [\App\Http\Controllers\Backend\AuditEventController::class, 'export'])
      ->name('superadmin.audit.export');
    Route::get('superadmin/audit/{auditEvent}', [\App\Http\Controllers\Backend\AuditEventController::class, 'show'])
      ->whereNumber('auditEvent')
      ->name('superadmin.audit.show');

    Route::get('platform/health',     [\App\Http\Controllers\Backend\PlatformHealthController::class, 'index'])
      ->name('platform.health');
    Route::get('platform/health/api', [\App\Http\Controllers\Backend\PlatformHealthController::class, 'api'])
      ->name('platform.health.api');
  });

  Route::get('superadmin', [\App\Http\Controllers\Backend\SuperAdminController::class, 'index'])
    ->middleware('role:super-user')
    ->name('backend.superadmin.index');

  Route::get('superadmin/balance', [\App\Http\Controllers\Backend\SuperAdminController::class, 'balance'])
    ->middleware('role:super-user')
    ->name('backend.superadmin.balance');

  Route::get('superadmin/workspace', [\App\Http\Controllers\Backend\SuperAdminController::class, 'workspace'])
    ->middleware('role:super-user')
    ->name('backend.superadmin.workspace');

  Route::middleware('role:super-user')->prefix('superadmin/payfast-handoffs')->name('backend.payfast-handoffs.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Backend\PayfastHandoffController::class, 'events'])->name('events');
    Route::get('/{event}', [\App\Http\Controllers\Backend\PayfastHandoffController::class, 'index'])->name('index');
    Route::post('/{event}/{order}/release', [\App\Http\Controllers\Backend\PayfastHandoffController::class, 'release'])->middleware('throttle:10,1')->name('release');
  });

  Route::middleware('role:super-user')->prefix('superadmin/late-team-payments')->name('backend.late-team-payments.')->group(function () {
    Route::get('/{event}', [\App\Http\Controllers\Backend\TeamLatePaymentController::class, 'index'])->name('index');
    Route::post('/{event}/{order}/preview', [\App\Http\Controllers\Backend\TeamLatePaymentController::class, 'preview'])->middleware('throttle:10,1')->name('preview');
    Route::post('/{event}/{order}/apply', [\App\Http\Controllers\Backend\TeamLatePaymentController::class, 'apply'])->middleware('throttle:10,1')->name('apply');
  });

  // PayFast signature debug tool (super-user only)
  Route::get('superadmin/payfast-signature-check', [\App\Http\Controllers\Backend\SuperAdminController::class, 'payfastSignatureCheck'])
    ->middleware('role:super-user')
    ->name('backend.superadmin.payfast-signature-check');

  // Super Admin Financial Dashboard
  Route::middleware('role:super-user')->group(function () {
    Route::get('superadmin/player-numbers', [\App\Http\Controllers\Backend\PlayerNumberReviewController::class, 'index'])
      ->name('superadmin.player-numbers.index');
    Route::post('superadmin/player-numbers/requirement', [\App\Http\Controllers\Backend\PlayerNumberReviewController::class, 'requirement'])
      ->middleware('throttle:10,1')->name('superadmin.player-numbers.requirement');
    Route::get('superadmin/player-numbers/reminders', [\App\Http\Controllers\Backend\PlayerNumberReminderController::class, 'index'])
      ->name('superadmin.player-numbers.reminders');
    Route::post('superadmin/player-numbers/reminders', [\App\Http\Controllers\Backend\PlayerNumberReminderController::class, 'send'])
      ->middleware('throttle:10,1')->name('superadmin.player-numbers.reminders.send');
    Route::post('superadmin/player-numbers/{player}/confirm', [\App\Http\Controllers\Backend\PlayerNumberReviewController::class, 'confirm'])
      ->middleware('throttle:30,1')->name('superadmin.player-numbers.confirm');
    Route::post('superadmin/player-numbers/{player}/replace', [\App\Http\Controllers\Backend\PlayerNumberReviewController::class, 'replace'])
      ->middleware('throttle:30,1')->name('superadmin.player-numbers.replace');
    Route::get('superadmin/player-duplicates', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'index'])
      ->name('superadmin.player-duplicates.index');

    Route::get('superadmin/player-duplicates/{first}/{second}/quick-review', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'quickReview'])
      ->whereNumber(['first', 'second'])
      ->name('superadmin.player-duplicates.quick-review');

    Route::post('superadmin/player-duplicates/bulk-review', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'bulkReview'])
      ->name('superadmin.player-duplicates.bulk-review');

    Route::post('superadmin/player-duplicates/bulk-merge', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'bulkMerge'])
      ->name('superadmin.player-duplicates.bulk-merge');

    Route::get('superadmin/player-duplicates/{first}/{second}', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'review'])
      ->whereNumber(['first', 'second'])
      ->name('superadmin.player-duplicates.review');

    Route::post('superadmin/player-duplicates/{first}/{second}/decision', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'decision'])
      ->whereNumber(['first', 'second'])
      ->name('superadmin.player-duplicates.decision');

    Route::post('superadmin/player-duplicates/merge', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'merge'])
      ->name('superadmin.player-duplicates.merge');

    Route::post('superadmin/player-duplicates/merge-published', [\App\Http\Controllers\Backend\PlayerDuplicateController::class, 'mergePublished'])
      ->name('superadmin.player-duplicates.merge-published');

    Route::get('superadmin/finances', [\App\Http\Controllers\Backend\SuperAdminFinanceController::class, 'index'])
      ->name('superadmin.finances');

    Route::get('superadmin/finances/event/{event}', [\App\Http\Controllers\Backend\SuperAdminFinanceController::class, 'show'])
      ->name('superadmin.finances.event');

    Route::post('superadmin/finances/event/{event}/payout', [\App\Http\Controllers\Backend\SuperAdminFinanceController::class, 'storePayout'])
      ->name('superadmin.finances.payout.store');

    Route::delete('superadmin/finances/payout/{payout}', [\App\Http\Controllers\Backend\SuperAdminFinanceController::class, 'destroyPayout'])
      ->name('superadmin.finances.payout.destroy');

    Route::post('superadmin/finances/event/{event}/full-refund/registration/{registration}', [\App\Http\Controllers\Backend\SuperAdminFinanceController::class, 'storeFullRefund'])
      ->name('superadmin.finances.full-refund.registration');

    Route::post('superadmin/finances/event/{event}/full-refund/registration/{registration}/preview', [\App\Http\Controllers\Backend\SuperAdminFinanceController::class, 'previewFullRefund'])
      ->name('superadmin.finances.full-refund.registration.preview');

    Route::post('superadmin/finances/event/{event}/full-refund/team-order/{order}', [\App\Http\Controllers\Backend\SuperAdminFinanceController::class, 'storeFullRefundTeam'])
      ->name('superadmin.finances.full-refund.team');

    Route::get('superadmin/orphaned-registrations', [\App\Http\Controllers\Backend\OrphanedRegistrationController::class, 'index'])
      ->name('superadmin.orphans.index');

    Route::post('superadmin/orphaned-registrations/{order}/repair', [\App\Http\Controllers\Backend\OrphanedRegistrationController::class, 'repair'])
      ->name('superadmin.orphans.repair');

    Route::delete('superadmin/orphaned-registrations/{order}/purge', [\App\Http\Controllers\Backend\OrphanedRegistrationController::class, 'purge'])
      ->name('superadmin.orphans.purge');

    Route::delete('superadmin/orphaned-registrations/{order}/delete-real', [\App\Http\Controllers\Backend\OrphanedRegistrationController::class, 'deleteReal'])
      ->name('superadmin.orphans.delete-real');

    // Super Admin Wallet CRUD
    Route::post('superadmin/wallets/users/{user}/transaction', [\App\Http\Controllers\Backend\SuperAdminWalletController::class, 'storeTransaction'])
      ->name('superadmin.wallets.transaction.store');

    Route::put('superadmin/wallets/transactions/{transaction}', [\App\Http\Controllers\Backend\SuperAdminWalletController::class, 'updateTransaction'])
      ->name('superadmin.wallets.transaction.update');

    Route::delete('superadmin/wallets/transactions/{transaction}', [\App\Http\Controllers\Backend\SuperAdminWalletController::class, 'destroyTransaction'])
      ->name('superadmin.wallets.transaction.destroy');

    Route::delete('superadmin/wallets/{wallet}', [\App\Http\Controllers\Backend\SuperAdminWalletController::class, 'destroyWallet'])
      ->name('superadmin.wallets.destroy');
  });


  Route::prefix('announcement')->group(function () {

    // List announcements for an event
    Route::get(
      'event/{event}',
      [EventAnnouncementController::class, 'index']
    )->name('admin.events.announcements');

    // Create announcement
    Route::post(
      'event/{event}',
      [EventAnnouncementController::class, 'store']
    )->name('admin.events.announcements.store');

    // Toggle hide / show (soft delete / restore)
    Route::patch(
      '{announcement}/toggle',
      [EventAnnouncementController::class, 'toggle']
    )->name('admin.announcements.toggle');

    // Fetch single announcement (edit)
    Route::get(
      '{announcement}',
      [EventAnnouncementController::class, 'show']
    )->name('admin.announcements.show');

    // Update announcement
    Route::patch(
      '{announcement}',
      [EventAnnouncementController::class, 'update']
    )->name('admin.announcements.update');

    // Delete announcement
    Route::delete(
      '{announcement}',
      [EventAnnouncementController::class, 'destroy']
    )->name('admin.announcements.destroy');
  });
  /*
 |--------------------------------------------------------------------------
 | EVENT ADMIN
 |--------------------------------------------------------------------------
 */
  Route::prefix('event')->group(function () {

    Route::get('{event}/categories/{categoryEvent}/private-registration-link', [\App\Http\Controllers\PrivateRegistrationLinkController::class, 'create'])->name('admin.category.private-link.create');
    Route::post('{event}/categories/{categoryEvent}/private-registration-link', [\App\Http\Controllers\PrivateRegistrationLinkController::class, 'store'])->middleware('throttle:10,1')->name('admin.category.private-link.store');
    Route::get('{event}/categories/{categoryEvent}/private-registration-link/players/{player}', [\App\Http\Controllers\PrivateRegistrationLinkController::class, 'recipient'])->middleware('throttle:30,1')->name('admin.category.private-link.recipient');

    Route::controller(\App\Http\Controllers\Backend\CavaliersRosterReportController::class)
      ->prefix('{event}/cavaliers-report')->name('backend.cavaliers-report.')->middleware('throttle:20,1')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/preview', 'preview')->name('preview');
        Route::get('/{token}/pdf', 'pdf')->whereUuid('token')->name('pdf');
        Route::post('/{token}/send', 'send')->whereUuid('token')->name('send');
      });

    Route::controller(\App\Http\Controllers\Backend\CavaliersTrialRosterController::class)
      ->prefix('{event}/categories/{categoryEvent}/cavaliers-roster')
      ->name('backend.cavaliers-roster.')->group(function () {
        Route::get('/candidates', 'candidates')->middleware('throttle:20,1')->name('candidates');
        Route::get('/pdf', 'exportPdf')->middleware('throttle:10,1')->name('pdf');
        Route::get('/setup', 'setup')->name('setup');
        Route::put('/setup', 'updateSetup')->name('setup.update');
        Route::get('/', 'show')->name('show');
        Route::get('/players', 'players')->middleware('throttle:60,1')->name('players');
        Route::put('/', 'update')->name('update');
        Route::post('/nominations', 'transferNominations')->name('nominations');
        Route::post('/players/{player}/wallet-refund/preview', [\App\Http\Controllers\Backend\CavaliersNominationWalletRefundController::class, 'preview'])
          ->middleware('role:super-user')->name('wallet-refund.preview');
        Route::post('/players/{player}/wallet-refund', [\App\Http\Controllers\Backend\CavaliersNominationWalletRefundController::class, 'confirm'])
          ->middleware('role:super-user')->name('wallet-refund.confirm');
      });

    Route::get('{event}/selection-import', [\App\Http\Controllers\Backend\EventSelectionRosterImportController::class, 'index'])->name('backend.selection-import.index');
    Route::post('{event}/selection-import', [\App\Http\Controllers\Backend\EventSelectionRosterImportController::class, 'store'])->name('backend.selection-import.store');

    Route::get('{event}/team-result-selection', [\App\Http\Controllers\Backend\TeamResultSelectionDraftController::class, 'show'])
      ->name('backend.team-result-selection.show');
    Route::get('{event}/selection-region-mail', [\App\Http\Controllers\Backend\SelectionRegionMailController::class, 'compose'])->name('backend.selection-region-mail.compose');
    Route::get('{event}/regional-registration-mail', [\App\Http\Controllers\Backend\RegionalRegistrationMailController::class, 'compose'])->name('backend.regional-registration-mail.compose');
    Route::post('{event}/regional-registration-mail', [\App\Http\Controllers\Backend\RegionalRegistrationMailController::class, 'preview'])->name('backend.regional-registration-mail.preview');
    Route::post('{event}/selection-region-mail', [\App\Http\Controllers\Backend\SelectionRegionMailController::class, 'preview'])->name('backend.selection-region-mail.preview');
    Route::get('{event}/selection-preview', [\App\Http\Controllers\Backend\TeamSelectionPreviewController::class, 'show'])
      ->name('backend.selection-preview.show');
    Route::post('{event}/selection-finalization', [\App\Http\Controllers\Backend\EventSelectionFinalizationController::class, 'store'])
      ->name('backend.selection-finalization.store');
    Route::post('{event}/selection-finalization/reopen', [\App\Http\Controllers\Backend\EventSelectionFinalizationController::class, 'reopen'])
      ->name('backend.selection-finalization.reopen');
    Route::get('{event}/selection-preview-comments', [\App\Http\Controllers\Backend\SelectionPreviewCommentController::class, 'show'])
      ->name('backend.selection-preview-comments.show');
    Route::post('{event}/selection-preview-comments', [\App\Http\Controllers\Backend\SelectionPreviewCommentController::class, 'store'])
      ->middleware('throttle:20,1')->name('backend.selection-preview-comments.store');
    Route::get('{event}/selection-preview-share', [\App\Http\Controllers\Backend\SelectionPreviewShareController::class, 'index'])
      ->name('backend.selection-preview-share.index');
    Route::post('{event}/selection-preview-share', [\App\Http\Controllers\Backend\SelectionPreviewShareController::class, 'store'])
      ->middleware('throttle:5,1')->name('backend.selection-preview-share.store');
    Route::delete('{event}/selection-preview-share/{user}', [\App\Http\Controllers\Backend\SelectionPreviewShareController::class, 'destroy'])
      ->name('backend.selection-preview-share.destroy');
    Route::put('{event}/team-result-settings', [\App\Http\Controllers\Backend\TeamResultSettingsController::class, 'store'])
      ->name('backend.team-result-settings.store');
    Route::put('{event}/team-selection-criteria', [\App\Http\Controllers\Backend\TeamResultSettingsController::class, 'storeCriteria'])
      ->name('backend.team-selection-criteria.store');
    Route::put('{event}/team-selection-size', [\App\Http\Controllers\Backend\TeamResultSettingsController::class, 'storeTeamSize'])
      ->name('backend.team-selection-size.store');
    Route::put('{event}/team-result-selection', [\App\Http\Controllers\Backend\TeamResultSelectionDraftController::class, 'store'])
      ->name('backend.team-result-selection.store');

 

    // 🔹 NEW: create single TEAM draw via HeadOfficeController
    Route::post('{event}/create-team-draw', [HeadOfficeController::class, 'createSingleDrawTeam'])
      ->name('headoffice.createSingleDraw.team');
  });

  Route::get('event/{event}/team/{team}/slot/{slot}/withdrawal', [\App\Http\Controllers\Backend\AdminTeamWithdrawalController::class, 'show'])
    ->middleware('role:super-user')->name('backend.team.withdrawal.show');
  Route::post('event/{event}/team/{team}/slot/{slot}/withdrawal', [\App\Http\Controllers\Backend\AdminTeamWithdrawalController::class, 'store'])
    ->middleware('role:super-user')->name('backend.team.withdrawal.store');
  Route::get('events/{event}/team-withdrawal-refunds/{order}', [\App\Http\Controllers\Backend\AdminTeamWithdrawalController::class, 'refundShow'])
    ->middleware('role:super-user')->name('backend.team.withdrawal.refund.show');
  Route::post('events/{event}/team-withdrawal-refunds/{order}', [\App\Http\Controllers\Backend\AdminTeamWithdrawalController::class, 'refundRecover'])
    ->middleware('role:super-user')->name('backend.team.withdrawal.refund.recover');

  Route::get(
    'team/available-players',
    [TeamController::class, 'availablePlayers']
  )->name('backend.team.availablePlayers');

  Route::post(
    'team/add-players',
    [TeamController::class, 'addPlayers']
  )->name('backend.team.addPlayers');
  Route::get(
    'team/roster/edit',
    [TeamController::class, 'editRoster']
  )->name('backend.team.roster.edit');

  Route::post(
    'team/roster/update',
    [TeamController::class, 'updateRoster']
  )->name('backend.team.roster.update');

  // Update no-profile player (name + surname only)
  Route::patch('team/noprofile/update/{id}', [TeamController::class, 'updateNoProfile'])
    ->name('backend.team.noprofile.update');



  Route::get('team-schedule/{draw}', [TeamFixtureController::class, 'schedulePage'])
    ->name('backend.team-schedule.page');

  ///new admin routes

  Route::get(
    'event/{event}/draws',
    [EventAdminController::class, 'draws']
  )->name('admin.events.draws');


  Route::get(
    'event/{event}/categories',
    [EventCategoryController::class, 'index']
  )->name('admin.events.categories');

  Route::delete(
    'event/category/{categoryEvent}',
    [EventCategoryController::class, 'destroy']
  )->name('admin.category.delete');

  Route::delete(
    'event/{event}/categories/cleanup',
    [EventCategoryController::class, 'cleanup']
  )->name('admin.categories.cleanup');


 
  Route::post(
    'event/{event}/categories/attach',
    [EventCategoryController::class, 'attach']
  )->name('admin.categories.attach');

  Route::post(
    'event/{event}/categories/create',
    [EventCategoryController::class, 'createAndAttach']
  )->name('admin.categories.create');

 

  //
  // Event Settings
  //

  Route::get(
    'event/{event}/settings',
    [EventSettingsController::class, 'index']
  )->name('admin.events.settings');

  Route::patch(
    'event/{event}/settings',
    [EventSettingsController::class, 'update']
  )->name('admin.events.settings.update');
  Route::put('event/{event}/settings/point-sharing', [\App\Http\Controllers\Backend\EventPointSharingController::class, 'update'])
    ->name('admin.events.point-sharing.update');
  Route::get(
    'event/{event}/settings/users',
    [EventSettingsController::class, 'searchUsers']
  )->name('admin.events.settings.users');
  Route::patch(
    'event/category/{categoryEvent}/fee',
    [EventSettingsController::class, 'updateCategoryFee']
  )->name('admin.events.category-fee.update');
  Route::patch('event/category/{categoryEvent}/entry-limit', [EventCategoryController::class, 'updateLimit'])
    ->name('admin.events.category-limit.update');
  Route::patch('event/category/{categoryEvent}/pathway', [EventCategoryController::class, 'updatePathway'])
    ->name('admin.events.category-pathway.update');
  Route::patch('event/{event}/pathway', [EventCategoryController::class, 'updateEventPathway'])
    ->name('admin.events.pathway.update');
  Route::patch('event/{event}/category-entry-limits', [EventCategoryController::class, 'updateLimits'])
    ->name('admin.events.category-limits.update');
  Route::patch(
    'event/{event}/information',
    [EventController::class, 'updateInformation']
  )->name('admin.events.information.update');


  Route::post('events/{event}/settings/logo', [EventSettingsController::class, 'uploadLogo'])
    ->name('admin.events.settings.logo');

  /////////////////////////event transactions


Route::get(
  'event/{event}/transactions',
  [EventTransactionController::class, 'index']
)->middleware('role:super-user|admin|convenor')->name('admin.events.transactions');

/////////////////////////event finances (convenor)
Route::middleware('auth')->group(function () {
  Route::get('event/{event}/payout-requests', [\App\Http\Controllers\Backend\EventPayoutRequestController::class, 'show'])->name('admin.events.payout-requests');
  Route::post('event/{event}/payout-requests', [\App\Http\Controllers\Backend\EventPayoutRequestController::class, 'store'])->name('admin.events.payout-requests.store');
  Route::post('event/{event}/payout-completion', [\App\Http\Controllers\Backend\EventPayoutRequestController::class, 'complete'])->name('admin.events.payout-requests.complete');
  Route::get('superadmin/payout-requests', [\App\Http\Controllers\Backend\EventPayoutRequestController::class, 'index'])->name('superadmin.payout-requests');
  Route::post('superadmin/payout-requests/{event}/{payoutRequest}', [\App\Http\Controllers\Backend\EventPayoutRequestController::class, 'review'])->name('superadmin.payout-requests.review');
});

Route::get('event/{event}/finances/report.pdf', [\App\Http\Controllers\Backend\EventFinanceController::class, 'downloadReport'])->name('admin.events.finances.report.pdf');
Route::post('event/{event}/finances/report/email', [\App\Http\Controllers\Backend\EventFinanceController::class, 'emailReport'])->middleware('throttle:10,1')->name('admin.events.finances.report.email');

Route::get('event/{event}/expenses/edit', [\App\Http\Controllers\Backend\EventExpenseBatchController::class, 'index'])->name('admin.events.expenses.edit');
Route::post('event/{event}/expenses/finalize', [\App\Http\Controllers\Backend\EventFinanceController::class, 'finalizeExpenses'])->middleware('role:super-user')->name('admin.events.expenses.finalize');
Route::put('event/{event}/expenses', [\App\Http\Controllers\Backend\EventExpenseBatchController::class, 'update'])->name('admin.events.expenses.update');
Route::post('event/{event}/expense-reimbursements', [\App\Http\Controllers\Backend\EventExpenseReimbursementController::class, 'store'])->name('admin.events.expense-reimbursements.store');
Route::get('event/{event}/director-payments/{payout}/clothing-allocation', [\App\Http\Controllers\Backend\DirectorPaymentClothingAllocationController::class, 'show'])->middleware('role:super-user')->name('admin.events.director-clothing-allocations.show');
Route::post('event/{event}/director-payments/{payout}/clothing-allocation/preview', [\App\Http\Controllers\Backend\DirectorPaymentClothingAllocationController::class, 'preview'])->middleware('role:super-user')->name('admin.events.director-clothing-allocations.preview');
Route::post('event/{event}/director-payments/{payout}/clothing-allocation', [\App\Http\Controllers\Backend\DirectorPaymentClothingAllocationController::class, 'store'])->middleware('role:super-user')->name('admin.events.director-clothing-allocations.store');
Route::get('event/{event}/clothing-settlement-users', [\App\Http\Controllers\Backend\RegionalClothingSettlementController::class, 'users'])->name('admin.events.clothing-settlements.users');
Route::post('event/{event}/clothing-settlements', [\App\Http\Controllers\Backend\RegionalClothingSettlementController::class, 'store'])->name('admin.events.clothing-settlements.store');
Route::post('event/{event}/clothing-supplier-invoices', [\App\Http\Controllers\Backend\ClothingSupplierCostController::class, 'store'])->name('admin.events.clothing-suppliers.store');
Route::get('event/{event}/clothing-supplier-history/{region}', [\App\Http\Controllers\Backend\ClothingSupplierCostController::class, 'history'])->name('admin.events.clothing-suppliers.history');
Route::post('event/{event}/clothing-supplier-invoices/{invoice}/payment', [\App\Http\Controllers\Backend\ClothingSupplierCostController::class, 'pay'])->name('admin.events.clothing-suppliers.pay');
Route::post('event/{event}/clothing-supplier-invoices/{invoice}/reverse', [\App\Http\Controllers\Backend\ClothingSupplierCostController::class, 'reverse'])->name('admin.events.clothing-suppliers.reverse');
Route::post('event/{event}/director-profit-shares', [\App\Http\Controllers\Backend\EventDirectorProfitShareController::class, 'store'])->name('admin.events.director-profit-shares.store');
Route::get('event/{event}/finances/director/{director}', [\App\Http\Controllers\Backend\EventFinanceController::class, 'directorBreakdown'])->name('admin.events.director-breakdown');

Route::get(
  'event/{event}/finances',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'index']
)->name('admin.events.finances');

Route::post(
  'event/{event}/finances/expense',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'storeExpense']
)->name('admin.events.finances.expense.store');

Route::patch(
  'event/finances/expense/{expense}',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'updateExpense']
)->name('admin.events.finances.expense.update');

Route::delete(
  'event/finances/expense/{expense}',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'destroyExpense']
)->name('admin.events.finances.expense.destroy');

Route::post(
  'event/finances/expense/{expense}/reimburse',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'reimburseExpense']
)->name('admin.events.finances.expense.reimburse');

// Income items CRUD
Route::post(
  'event/{event}/finances/income',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'storeIncomeItem']
)->name('admin.events.finances.income.store');

Route::patch(
  'event/finances/income/{item}',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'updateIncomeItem']
)->name('admin.events.finances.income.update');

Route::delete(
  'event/finances/income/{item}',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'destroyIncomeItem']
)->name('admin.events.finances.income.destroy');

// Convenors CRUD (per-event, from finance page)
Route::post(
  'event/{event}/finances/convenor',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'storeConvenor']
)->name('admin.events.finances.convenor.store');

Route::patch(
  'event/finances/convenor/{convenor}',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'updateConvenor']
)->name('admin.events.finances.convenor.update');

Route::delete(
  'event/finances/convenor/{convenor}',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'destroyConvenor']
)->name('admin.events.finances.convenor.destroy');

// Venue Convenors CRUD (per-event, from finance page)
Route::post(
  'event/{event}/finances/venue-convenor',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'storeVenueConvenor']
)->name('admin.events.finances.venue-convenor.store');

Route::delete(
  'event/finances/venue-convenor/{venueConvenor}',
  [\App\Http\Controllers\Backend\EventFinanceController::class, 'destroyVenueConvenor']
)->name('admin.events.finances.venue-convenor.destroy');

// Expense Types CRUD (user-managed)
Route::get(
  'expense-types',
  [\App\Http\Controllers\Backend\ExpenseTypeController::class, 'index']
)->name('admin.expense-types.index');

Route::post(
  'expense-types',
  [\App\Http\Controllers\Backend\ExpenseTypeController::class, 'store']
)->name('admin.expense-types.store');

Route::patch(
  'expense-types/{expenseType}',
  [\App\Http\Controllers\Backend\ExpenseTypeController::class, 'update']
)->name('admin.expense-types.update');

Route::delete(
  'expense-types/{expenseType}',
  [\App\Http\Controllers\Backend\ExpenseTypeController::class, 'destroy']
)->name('admin.expense-types.destroy');


/////////////////result

  // Save final positions for a category (individual event)
// 🔹 View final results page (Blade)
  Route::get(
    'events/{event}/results/individual',
    [EventResultsController::class, 'individual']
  )->name('admin.events.results.individual');


  // 🔹 Save final positions for a category
// Save final positions for a category (individual event)
  Route::post(
    'events/{event}/categories/{categoryEvent}/results',
    [EventCategoryResultController::class, 'store']
  )->name('admin.events.categories.results.store');

  /////////////////////

  Route::get(
    'event/entry/{entry}/details',
    [EventEntryController::class, 'entryDetails']
  )->name('admin.entry.details');

  // =========================
  // EVENT ENTRIES (PAGE)
  // =========================

  Route::get(
    'event/{event}/entries',
    [EventEntryController::class, 'index']
  )->name('admin.events.entries.new');
  Route::get('events/{event}/registration-assistance', \App\Http\Controllers\Backend\EventRegistrationAssistanceController::class)
    ->middleware('throttle:20,1')->name('admin.events.registration-assistance');
  Route::post('event/{event}/categories/{categoryEvent}/nominees/{nomination}/action',
    [EventEntryController::class, 'nomineeAction'])->name('admin.events.nominees.action');
  Route::get(
    '/category/{categoryEvent}/available-registrations',
    [EventEntryController::class, 'availableRegistrations']
  )->name('admin.category.availableRegistrations');

  Route::post(
    '/category/move/{entry}',
    [EventEntryController::class, 'movePlayer']
  )->name('admin.category.movePlayer');


  // =========================
  // CATEGORY ENTRY MANAGEMENT
  // =========================

  Route::get('event/{event}/category/{categoryEvent}/cancel', [\App\Http\Controllers\Backend\CategoryCancellationController::class, 'show'])->name('admin.category.cancel.show');
  Route::post('event/{event}/category/{categoryEvent}/cancel/preview', [\App\Http\Controllers\Backend\CategoryCancellationController::class, 'preview'])->name('admin.category.cancel.preview');
  Route::post('event/{event}/category/{categoryEvent}/cancel', [\App\Http\Controllers\Backend\CategoryCancellationController::class, 'store'])->name('admin.category.cancel.store');

  Route::post(
    'event/category/{categoryEvent}/lock',
    [EventEntryController::class, 'lock']
  )->name('admin.category.lock');

  Route::post(
    'event/category/{categoryEvent}/unlock',
    [EventEntryController::class, 'unlock']
  )->name('admin.category.unlock');

  Route::post(
    'event/category/{categoryEvent}/add-player',
    [EventEntryController::class, 'addPlayer']
  )->name('admin.category.addPlayer');

  Route::patch(
    'event/entry/{entry}/admin-payment-status',
    [EventEntryController::class, 'updateAdminPaymentStatus']
  )->name('admin.entry.admin-payment-status');

  Route::delete(
    'event/category/{categoryEvent}/remove-player/{registration}',
    [EventEntryController::class, 'removePlayer']
  )->name('admin.category.removePlayer');


  // =========================
  // EXPORTS
  // =========================

  Route::get(
    'event/{event}/entries/export',
    [EventEntryController::class, 'exportEvent']
  )->name('admin.events.entries.export');

  Route::get(
    'event/category/{categoryEvent}/entries/export',
    [EventEntryController::class, 'exportCategory']
  )->name('admin.category.entries.export');


  // =========================
  // EMAIL
  // =========================

  Route::post(
    'event/email',
    [EventEntryController::class, 'sendEmail']
  )->name('admin.events.email.send');




  //////////////////////////////

  Route::get('team-schedule/{draw}/data', [TeamFixtureController::class, 'scheduleData'])
    ->name('backend.team-schedule.data');

  Route::post('team-schedule/{draw}/save', [TeamFixtureController::class, 'scheduleSave'])
    ->name('backend.team-schedule.save');

  Route::post('team-schedule/{draw}/auto', [TeamFixtureController::class, 'scheduleAuto'])
    ->name('backend.team-schedule.auto');

  Route::post('draw/schedule/clear/{draw}', [TeamFixtureController::class, 'scheduleClear'])
    ->name('backend.draw.schedule.clear');

  Route::post('draw/schedule/reset/{draw}', [TeamFixtureController::class, 'scheduleReset'])
    ->name('backend.draw.schedule.reset');

  Route::post('draw/{draw}/rankvenues/save', [TeamFixtureController::class, 'saveRankVenues'])
    ->name('backend.draw.rankvenues.save');
  Route::post('draw/{draw}/venues', [DrawController::class, 'storeVenues'])
    ->name('backend.draw.venues.store');
  Route::get('draw/{draw}/venues/json', [DrawController::class, 'getVenues'])
    ->name('backend.draw.venues.json');


  Route::prefix('events/{event}/capester')->name('backend.capester.')->middleware(['role:super-user', 'throttle:20,1'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Backend\CapesterSupportController::class, 'index'])->name('index');
    Route::post('/', [\App\Http\Controllers\Backend\CapesterSupportController::class, 'store'])->name('store');
  });

  // Restricted pilot: widening access requires an explicit reviewed change after approval.
  Route::prefix('events/{event}/assistant')->name('backend.event-assistant.')->middleware(['role:super-user', 'throttle:40,1'])->group(function () {
    $controller = \App\Http\Controllers\Backend\EventAssistantController::class;
    Route::get('/', [$controller, 'workspace'])->name('workspace');
    Route::get('context', [$controller, 'context'])->name('context');
    Route::get('conversation/{uuid}', [$controller, 'conversation'])->name('conversation');
    Route::post('timing-observations', [\App\Http\Controllers\Backend\EventAssistantTimingController::class, 'store'])->name('timing-observations');
    Route::get('timing-matches', [\App\Http\Controllers\Backend\EventAssistantTimingController::class, 'matches'])->name('timing-matches');
    Route::get('duration-suggestion', [\App\Http\Controllers\Backend\EventAssistantTimingController::class, 'suggestion'])->name('duration-suggestion');
    Route::post('message', [$controller, 'message'])->name('message');
    Route::post('preview', [$controller, 'preview'])->name('preview');
    Route::post('publication-preview', [$controller, 'publicationPreview'])->name('publication-preview');
    Route::post('generation-preview', [$controller, 'generationPreview'])->name('generation-preview');
    Route::post('confirm', [$controller, 'confirm'])->name('confirm');
    Route::post('feedback', [$controller, 'feedback'])->name('feedback');
    Route::put('preferences', [$controller, 'preferences'])->name('preferences');
    Route::post('transcribe', [$controller, 'transcribe'])->name('transcribe');
    Route::get('improvements', [$controller, 'improvements'])->name('improvements');
  });

  // Individual schedule
// Individual schedule
  Route::get('events/{event}/venue-schedule/calendar', [EventVenueScheduleController::class, 'calendar'])->name('backend.event-venue-schedule.calendar');
  Route::match(['get', 'post'], 'events/{event}/venue-schedule/rain-delay', [\App\Http\Controllers\Backend\RainDelayController::class, 'show'])->name('backend.event-venue-schedule.rain-delay');
  Route::post('events/{event}/venue-schedule/rain-delay/apply', [\App\Http\Controllers\Backend\RainDelayController::class, 'apply'])->name('backend.event-venue-schedule.rain-delay.apply');
  Route::get('events/{event}/venue-schedule/calendar/audit', [EventVenueScheduleController::class, 'auditSchedule'])->name('backend.event-venue-schedule.calendar.audit');
  Route::match(['get', 'post'], 'events/{event}/venue-schedule/calendar/edit-day', [EventVenueScheduleController::class, 'editDay'])->name('backend.event-venue-schedule.calendar.edit-day');
  Route::match(['get', 'post'], 'events/{event}/venue-schedule/calendar/full-day', [EventVenueScheduleController::class, 'fullDay'])->name('backend.event-venue-schedule.calendar.full-day');
  Route::post('events/{event}/venue-schedule/calendar/clear', [EventVenueScheduleController::class, 'clearDay'])->name('backend.event-venue-schedule.calendar.clear');
  Route::post('events/{event}/venue-schedule/calendar/publish', [EventVenueScheduleController::class, 'publishScope'])->name('backend.event-venue-schedule.calendar.publish');
  Route::get('events/{event}/venue-schedule/calendar/publication-status', [EventVenueScheduleController::class, 'publicationStatus'])->name('backend.event-venue-schedule.calendar.publication-status');
  Route::post('events/{event}/venue-schedule/calendar/hide', [EventVenueScheduleController::class, 'hideScope'])->name('backend.event-venue-schedule.calendar.hide');
  Route::get('events/{event}/venue-schedule/calendar/public-preview', [EventVenueScheduleController::class, 'publicPreview'])->name('backend.event-venue-schedule.calendar.preview');
  Route::get('events/{event}/venue-schedule', [EventVenueScheduleController::class, 'index'])
    ->name('backend.event-venue-schedule.index');
  Route::post('events/{event}/venue-schedule/generation/start', [EventVenueScheduleController::class, 'startGeneration'])->name('backend.event-venue-schedule.generation.start');
  Route::post('events/{event}/venue-schedule/generation/step', [EventVenueScheduleController::class, 'continueGeneration'])->name('backend.event-venue-schedule.generation.step');
  Route::post('events/{event}/venue-schedule/preview', [EventVenueScheduleController::class, 'preview'])
    ->name('backend.event-venue-schedule.preview');
  Route::post('events/{event}/venue-schedule/prepare-playoffs', [EventVenueScheduleController::class, 'preparePlayoffs'])
    ->name('backend.event-venue-schedule.prepare-playoffs');
  Route::post('events/{event}/venue-schedule/apply', [EventVenueScheduleController::class, 'apply'])
    ->name('backend.event-venue-schedule.apply');
  Route::post('events/{event}/venue-schedule/unapply', [EventVenueScheduleController::class, 'unapply'])
    ->name('backend.event-venue-schedule.unapply');
  Route::post('events/{event}/venue-schedule/manual-assignment', [EventVenueScheduleController::class, 'assignFixture'])
    ->name('backend.event-venue-schedule.manual-assignment');
  Route::post('events/{event}/venue-schedule/timing-settings', [EventVenueScheduleController::class, 'saveTimingSettings'])
    ->name('backend.event-venue-schedule.timing-settings');
  Route::post('events/{event}/venue-schedule/manual-options', [EventVenueScheduleController::class, 'manualOptions'])
    ->name('backend.event-venue-schedule.manual-options');
  Route::post('events/{event}/venue-schedule/assignments', [EventVenueScheduleController::class, 'updateAssignments'])
    ->name('backend.event-venue-schedule.assignments');
  Route::post('events/{event}/venue-schedule/venues', [EventVenueScheduleController::class, 'addVenue'])
    ->name('backend.event-venue-schedule.venues');
  Route::delete('events/{event}/venue-schedule/venues/{venue}', [EventVenueScheduleController::class, 'removeVenue'])
    ->name('backend.event-venue-schedule.venues.remove');
  Route::delete('events/{event}/venue-schedule/draws/{draw}/venues/{venue}', [EventVenueScheduleController::class, 'removeDrawVenue'])
    ->name('backend.event-venue-schedule.draw-venues.remove');
  Route::delete('events/{event}/venue-schedule/venues/{venue}/courts', [EventVenueScheduleController::class, 'removeCourt'])
    ->name('backend.event-venue-schedule.courts.remove');
  Route::post('events/{event}/venue-schedule/courts', [EventVenueScheduleController::class, 'addCourt'])
    ->name('backend.event-venue-schedule.courts');
  Route::post('events/{event}/draws/bulk-publication', BulkDrawPublicationController::class)
    ->name('backend.event-draws.bulk-publication');
  Route::post('events/{event}/draws/delete-preview', \App\Http\Controllers\Backend\BulkDrawDeletionController::class)->name('backend.event-draws.delete-preview');
  Route::delete('events/{event}/draws/bulk-delete', \App\Http\Controllers\Backend\BulkDrawDeletionController::class)->name('backend.event-draws.bulk-delete');
  Route::get('events/{event}/draws/publication-status', [BulkDrawPublicationController::class, 'status'])
    ->name('backend.event-draws.publication-status');
  Route::post('events/{event}/schedule-visibility', EventScheduleVisibilityController::class)
    ->name('backend.events.schedule-visibility');
  Route::post('events/{event}/venue-schedule/venues/{venue}/courts', [EventVenueScheduleController::class, 'configureCourts'])
    ->name('backend.event-venue-schedule.courts.configure');

  Route::get('individual-schedule/{draw}', [ScheduleController::class, 'schedulePage'])
    ->name('backend.individual-schedule.page');

  Route::get('individual-schedule/{draw}/data', [ScheduleController::class, 'scheduleData'])
    ->name('backend.individual-schedule.data');

  Route::get('individual-schedule/{draw}/audit', [ScheduleController::class, 'auditData'])
    ->name('backend.individual-schedule.audit');

  Route::get('individual-schedule/{draw}/show-data', [ScheduleController::class, 'showData'])
    ->name('backend.individual-schedule.show-data');

  Route::post('individual-schedule/{draw}/save', [ScheduleController::class, 'saveFixture'])
    ->name('backend.individual-schedule.save');

  Route::post('individual-schedule/{draw}/auto', [ScheduleController::class, 'autoSchedule'])
    ->name('backend.individual-schedule.auto');

  Route::post('individual-schedule/{draw}/clear', [ScheduleController::class, 'clearSchedule'])
    ->name('backend.individual-schedule.clear');

  Route::post('individual-schedule/{draw}/reset', [ScheduleController::class, 'resetSchedule'])
    ->name('backend.individual-schedule.reset');


  // Cavaliers Trials auto-schedule (NEW)
  Route::post('cavaliers-trials/{draw}/auto', [ScheduleController::class, 'autoScheduleTrials'])
    ->name('backend.trials.auto');
  Route::delete(
    '/draw/{draw}/trials/reset',
    [ScheduleController::class, 'resetTrials']
  )
    ->name('backend.trials.reset');







  // routes/web.php
  Route::get('draw/{draw}/venues/edit', [DrawController::class, 'editVenues'])
    ->name('backend.draw.venues.edit');
  Route::patch('/teams/{id}/toggle-noprofile', [TeamController::class, 'toggleNoProfile'])
    ->name('backend.teams.toggle-noprofile');
  // Add inside your authenticated backend routes (prefix 'backend'):

  Route::post('team-fixtures/replace-player', [\App\Http\Controllers\Backend\TeamFixtureController::class, 'replacePlayerInEvent'])
    ->name('backend.team-fixtures.replacePlayer')
    ->middleware(['auth', 'role:super-user|admin']);

  Route::get('teams/{team}/substitutions', [\App\Http\Controllers\Backend\TeamSubstitutionController::class, 'show'])->name('backend.team-substitutions.show')->middleware(['auth', 'role:super-user|admin']);
  Route::get('teams/{team}/substitutions/players', [\App\Http\Controllers\Backend\TeamSubstitutionController::class, 'players'])->name('backend.team-substitutions.players')->middleware(['auth', 'role:super-user|admin']);
  Route::post('teams/{team}/substitutions/preview', [\App\Http\Controllers\Backend\TeamSubstitutionController::class, 'preview'])->name('backend.team-substitutions.preview')->middleware(['auth', 'role:super-user|admin']);
  Route::post('teams/{team}/substitutions', [\App\Http\Controllers\Backend\TeamSubstitutionController::class, 'store'])->name('backend.team-substitutions.store')->middleware(['auth', 'role:super-user|admin']);
  // Add this GET route (inside your backend prefix/middleware group) so admin can open the replace form.
// Place it near other backend/team-fixtures routes.

  Route::get('team-fixtures/replace-player', [\App\Http\Controllers\Backend\TeamFixtureController::class, 'replacePlayerForm'])
    ->name('backend.team-fixtures.replacePlayerForm')
    ->middleware(['auth', 'role:super-user|admin']);

  // Add this route inside your backend prefix/middleware group (where other backend/team-fixtures routes live)
  Route::post('team-fixtures/no-profile', [\App\Http\Controllers\Backend\TeamFixtureController::class, 'createNoProfile'])
    ->name('backend.team-fixtures.noProfile.create')
    ->middleware(['auth', 'role:super-user|admin']);

  // Add this route inside your backend prefix/middleware group (near other team-fixtures routes)

  Route::get('team-fixtures/player-fixtures', [\App\Http\Controllers\Backend\TeamFixtureController::class, 'playerFixtures'])
    ->name('backend.team-fixtures.playerFixtures')
    ->middleware(['auth']);

  Route::name('backend.')->middleware('auth')->group(function () {
    Route::resource('team-fixtures', \App\Http\Controllers\Backend\TeamFixtureController::class)
      ->only(['index', 'show', 'edit', 'update', 'destroy'])
      ->names([
        'index' => 'team-fixtures.index',
        'show' => 'team-fixtures.show',
        'edit' => 'team-fixtures.edit',
        'update' => 'team-fixtures.update',
        'destroy' => 'team-fixtures.destroy',
      ]);
    Route::delete(
      'team-fixtures/{team_fixture}/result',
      [App\Http\Controllers\Backend\TeamFixtureController::class, 'destroyResult']
    )->name('team-fixtures.destroyResult');
    Route::put(
      'team-fixtures/{team_fixture}/players',
      [\App\Http\Controllers\Backend\TeamFixtureController::class, 'updatePlayers']
    )->name('team-fixtures.updatePlayers');

  });

  Route::get('roundrobin/{draw}/admin-scores', [RoundRobinController::class, 'adminScoresPage'])
    ->name('backend.roundrobin.admin.scores');

  Route::get('events/{event}/draws/{draw}/continue', [\App\Http\Controllers\Backend\DrawSetupGuideController::class, 'show'])->name('draw.guide.show');
  Route::post('events/{event}/draws/{draw}/continue/category', [\App\Http\Controllers\Backend\DrawSetupGuideController::class, 'category'])->name('draw.guide.category');
  Route::post('events/{event}/draws/{draw}/continue/generate-team', [\App\Http\Controllers\Backend\DrawSetupGuideController::class, 'generateTeam'])->name('draw.guide.generate-team');
  Route::get('draw/{draw}/alternate', [\App\Http\Controllers\Backend\DrawAlternateController::class, 'show'])->name('draw.alternate.show');
  Route::get('draw/{draw}/playoff-lucky-loser', [\App\Http\Controllers\Backend\PlayoffLuckyLoserController::class, 'show'])->name('draw.playoff-lucky-loser.show');
  Route::post('draw/{draw}/playoff-lucky-loser', [\App\Http\Controllers\Backend\PlayoffLuckyLoserController::class, 'store'])->name('draw.playoff-lucky-loser.store');
  Route::post('draw/{draw}/alternate', [\App\Http\Controllers\Backend\DrawAlternateController::class, 'store'])->name('draw.alternate.store');
  Route::get('draw/{draw}/setup', [\App\Http\Controllers\Backend\DrawSetupController::class, 'show'])->name('draw.setup.show');
  Route::post('draw/{draw}/setup', [\App\Http\Controllers\Backend\DrawSetupController::class, 'store'])->name('draw.setup.store');
  Route::get('draw/{draw}/fourth-place-playout', [\App\Http\Controllers\Backend\FourthPlacePlayoutController::class, 'review'])->name('draw.fourth-place-playout.review');
  Route::post('draw/{draw}/fourth-place-playout', [\App\Http\Controllers\Backend\FourthPlacePlayoutController::class, 'store'])->name('draw.fourth-place-playout.store');
  Route::get('draw/{draw}/qualification/setup', [\App\Http\Controllers\Backend\QualificationDrawController::class, 'setup'])->name('draw.qualification.setup');
  Route::post('draw/{draw}/qualification/setup', [\App\Http\Controllers\Backend\QualificationDrawController::class, 'store'])->name('draw.qualification.store');
  Route::get('draw/{draw}/qualification', [\App\Http\Controllers\Backend\QualificationDrawController::class, 'review'])->name('draw.qualification.review');
  Route::post('draw/{draw}/qualification/confirm', [\App\Http\Controllers\Backend\QualificationDrawController::class, 'confirm'])->name('draw.qualification.confirm');
  Route::post('draw/{draw}/interpro-challenges', \App\Http\Controllers\Backend\InterproChallengeSelectionController::class)->name('draw.interpro-challenges.append');
  Route::post('draw/{draw}/position-challenges', \App\Http\Controllers\Backend\PositionChallengeController::class)->name('draw.position-challenges.append');
  Route::get('draw/{draw}/interpro-scoring-correction',[\App\Http\Controllers\Backend\InterproScoringCorrectionController::class,'show'])->name('draw.interpro-scoring-correction.show');
  Route::post('draw/{draw}/interpro-scoring-correction',[\App\Http\Controllers\Backend\InterproScoringCorrectionController::class,'store'])->name('draw.interpro-scoring-correction.store');
  Route::get('draw/{draw}/flexible-monrad', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'show'])->name('flexible-monrad.show');
  Route::get('draw/{draw}/flexible-monrad/live', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'liveState'])->name('flexible-monrad.live');
  Route::put('draw/{draw}/flexible-monrad', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'save'])->name('flexible-monrad.save');
  Route::post('draw/{draw}/flexible-monrad/swap-players', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'swapPlayers'])->name('flexible-monrad.players.swap');
  Route::get('draw/{draw}/flexible-monrad/players', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'searchPlayers'])->name('flexible-monrad.players.search');
  Route::post('draw/{draw}/flexible-monrad/players', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'addPlayer'])->name('flexible-monrad.players.add');
  Route::post('draw/{draw}/flexible-monrad/generate', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'generate'])->name('flexible-monrad.generate');
  Route::post('draw/{draw}/flexible-monrad/publish', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'publish'])->name('flexible-monrad.publish');
  Route::put('draw/{draw}/flexible-monrad/seed-visibility', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'seedVisibility'])->name('flexible-monrad.seed-visibility');
  Route::post('draw/{draw}/flexible-monrad/rolling-challenges', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'enableRollingChallenges'])->name('flexible-monrad.rolling-challenges');
  Route::post('draw/{draw}/flexible-monrad/rolling-challenges/configure', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'configureRollingChallenges'])->name('flexible-monrad.rolling-challenges.configure');
  Route::post('draw/{draw}/flexible-monrad/reopen', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'reopen'])->name('flexible-monrad.reopen');
  Route::post('draw/{draw}/flexible-monrad/withdrawal-redraw', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'prepareWithdrawalRedraw'])->name('flexible-monrad.withdrawal-redraw');
  Route::post('draw/{draw}/flexible-monrad/withdrawals', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'reconcileWithdrawals'])->name('flexible-monrad.withdrawals');
  Route::put('draw/{draw}/flexible-monrad/score/{fixture}', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'score'])->name('flexible-monrad.score');

  Route::post('draw/{draw}/roundrobin/{fixture}/void-retired-player', [RoundRobinController::class, 'voidRetiredPlayer'])->name('backend.roundrobin.void-retired-player');

  // Store score for round-robin fixture
  Route::post('roundrobin/score/{fixture}', [RoundRobinController::class, 'saveScore'])
    ->name('backend.roundrobin.score.store');

  // Delete score for round-robin fixture
  Route::delete('roundrobin/score/{fixture}', [RoundRobinController::class, 'deleteScore'])
    ->name('backend.roundrobin.score.delete');

  // Show round-robin draw (backend)
  Route::post('draw/{draw}/save-order', [RoundRobinController::class, 'savePlayOrder'])->name('backend.draw.save-order');

  Route::get('draw/roundrobin/{draw}', [RoundRobinController::class, 'show'])
    ->name('backend.draw.roundrobin.show');

  // Round-robin bracket views (AJAX loaded)
  Route::get('draw/{draw}/main-bracket', [RoundRobinController::class, 'mainBracket'])
    ->name('backend.draw.main-bracket');

  Route::post('draw/{draw}/generate-main-bracket', [RoundRobinController::class, 'generateMainBracket'])
    ->name('backend.draw.generate-main-bracket');

  Route::post('draw/{draw}/progress', [RoundRobinController::class, 'progress'])
    ->name('backend.draw.progress');

  Route::get('draw/{draw}/progress-review', [RoundRobinController::class, 'progressReview'])
    ->name('backend.draw.progress-review');

  Route::post('draw/{draw}/odd-player-playoff', [\App\Http\Controllers\Backend\OddPlayerPlayoffController::class, 'store'])
    ->name('backend.draw.odd-player-playoff');

  Route::post('draw/{draw}/recovery/preview', [\App\Http\Controllers\Backend\DrawRecoveryController::class, 'preview'])
    ->name('backend.draw.recovery.preview');
  Route::post('draw/{draw}/recovery/apply', [\App\Http\Controllers\Backend\DrawRecoveryController::class, 'apply'])
    ->name('backend.draw.recovery.apply');
  Route::post('draw/{draw}/recovery/{recoveryCase}/restore', [\App\Http\Controllers\Backend\DrawRecoveryController::class, 'restore'])
    ->name('backend.draw.recovery.restore');

  Route::get('draw/{draw}/plate-bracket', [RoundRobinController::class, 'plateBracket'])
    ->name('backend.draw.plate-bracket');

  Route::post('draw/{draw}/generate-second-third-bracket', [RoundRobinController::class, 'generateSecondThirdBracket'])
    ->name('backend.draw.generate-second-third-bracket');

  //wallet
  Route::post('/wallet/refund', [WalletController::class, 'refund'])->middleware('role:super-user|admin|convenor')->name('wallet.refund');
  Route::post('/wallet/refund/bulk', [WalletController::class, 'refundBulk'])->middleware('role:super-user|admin|convenor')->name('wallet.refund.bulk');
  Route::get('/wallet/{id}/transaction/create', [WalletTransactionController::class, 'create'])->middleware('role:super-user')->name('transaction.create');
  Route::get('/wallet/{id}', [WalletController::class, 'show'])->middleware('role:super-user|admin')->name('wallet.show');
  Route::post('/wallet/{id}/transaction', [WalletTransactionController::class, 'store'])->middleware('role:super-user')->name('wallet.transaction.store');

  //event
  Route::post('event/saveCategories', [BackendEventController::class, 'saveCategories'])->name('save.categories');
  Route::get('event/getEventCategories/{id}', [BackendEventController::class, 'getEventCategories'])->name('get.event.categories');
  Route::get('/event/{event}/transactions/download-pdf', [BackendEventController::class, 'downloadTransactionsPDF'])->name('transactions.pdf');
  Route::post('/event/saveTeams', [BackendEventController::class, 'saveTeams'])
    ->name('backend.event.saveTeams');

  //Photo
  Route::post('photo/moveSelected', [PhotoController::class, 'moveSelected'])->name('move.selected.photos');
  Route::post('photo/deleteSelected', [PhotoController::class, 'deleteSelected'])->name('delete.elected.photos');
  Route::resource('photo', PhotoController::class);

  //PhotoFolder
  Route::resource('photoFolder', PhotoFolderController::class);

  // Event Photos
  Route::resource('eventPhoto', EventPhotoController::class);

  //dashboard
  Route::get('dashboard', [DashboardController::class, 'dashboard'])->name('dashboard');

  //user
  Route::get('user/addRole/{id}', fn () => abort(410, 'Use the authorised role-management form.'))->name('user.add.role');
  Route::get('user/removeRole/{id}', fn () => abort(410, 'Use the authorised role-management form.'))->name('user.remove.role');
  Route::get('user/search', [UserController::class, 'search'])
    ->middleware('role:super-user')
    ->name('backend.user.search');
  // Register static directory data before the resource's user/{user} binding.
  Route::get('user/data', [UserController::class, 'data'])->name('user.data');
  Route::resource('user', UserController::class);

  Route::get('export-clothing-orders-excel/{id}', [ClothingOrderController::class, 'exportExcel'])->name('export.excel.clothing');
  Route::get('clothingOrder/exportClothingOrdersPdf/{id}', [ClothingOrderController::class, 'exportPdf'])->name('export.pdf.clothing.order');
  Route::get('clothingOrder/showRegionClothes/{id}', [ClothingOrderController::class, 'showRegionClothing'])->name('region.clothing.order');
  Route::patch('/region/{region}/clothing-order', [ClothingOrderController::class, 'toggleClothingOrder'])
    ->name('backend.region.clothing.toggle');

  Route::post('clothingOrder', [ClothingOrderController::class, 'store'])->name('clothingOrder.store');

  // region
  Route::post('region/getRegionClothingItems', [RegionController::class, 'getRegionClothingItems'])->name('get.region.clothing.items');
  Route::resource('region', RegionController::class);

  // ✅ Region Clothing Management (items, prices, sizes per region)
  Route::get('event/{event}/clothing', [RegionClothingController::class, 'eventSetup'])
    ->name('backend.event.clothing.index');
  Route::patch('event/{event}/clothing/regions', [RegionClothingController::class, 'updateEventRegions'])
    ->name('backend.event.clothing.regions.update');
  Route::get('region/{region}/clothing', [RegionClothingController::class, 'edit'])
    ->name('backend.region.clothing.edit');
  Route::post('region/{region}/clothing/copy', [RegionClothingController::class, 'copyFromRegion'])
    ->name('backend.region.clothing.copy');

  // Items
  Route::post('region/{region}/clothing/items', [RegionClothingController::class, 'storeItem'])
    ->name('backend.region.clothing.items.store');
  Route::patch('region/{region}/clothing/items/bulk', [RegionClothingController::class, 'bulkUpdate'])
    ->name('backend.region.clothing.items.bulkUpdate');
  Route::delete('region/{region}/clothing/items/{item}', [RegionClothingController::class, 'destroyItem'])
    ->name('backend.region.clothing.items.destroy');

  // Sizes
  Route::post('region/{region}/clothing/{item}/sizes', [RegionClothingController::class, 'storeSize'])
    ->name('backend.region.clothing.sizes.store');
  Route::delete('region/{region}/clothing/{item}/sizes/{size}', [RegionClothingController::class, 'destroySize'])
    ->name('backend.region.clothing.sizes.destroy');
  // ✅ Region Clothing Orders view (list & export orders per region)
  Route::patch('region/{region}/clothing/event/{event}/orders/{order}/items/{orderItem}/size', [RegionClothingController::class, 'changeOrderSize'])->name('backend.region.clothing.orders.size');
  Route::get('region/{region}/clothing/orders', [RegionClothingController::class, 'orders'])
    ->name('backend.region.clothing.orders');

  Route::post('event/{event}/clothing/regions/{region}/deadline', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'deadline'])->name('backend.clothing.deadline');
  Route::post('event/{event}/clothing/orders/{order}/refunds/{refund}/reconcile', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'reconcile'])->name('backend.clothing.refunds.reconcile');
  Route::get('event/{event}/clothing/orders/{order}/refunds', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'show'])->name('backend.clothing.refunds.show');
  Route::post('event/{event}/clothing/orders/{order}/refunds/review', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'review'])->name('backend.clothing.refunds.review');
  Route::get('event/{event}/clothing/orders/{order}/refunds/review', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'reviewPage'])->name('backend.clothing.refunds.review.show');
  Route::post('event/{event}/clothing/orders/{order}/refunds', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'store'])->name('backend.clothing.refunds.store');
  Route::post('event/{event}/clothing/orders/{order}/refunds/{refund}/check-payfast', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'checkPayfast'])->name('backend.clothing.refunds.check-payfast');
  Route::post('event/{event}/clothing/orders/{order}/refunds/{refund}/wallet/review', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'walletReview'])->name('backend.clothing.refunds.wallet.review');
  Route::post('event/{event}/clothing/orders/{order}/refunds/{refund}/wallet', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'walletConfirm'])->name('backend.clothing.refunds.wallet.confirm');
  Route::post('event/{event}/clothing/orders/{order}/refunds/{refund}/retry', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'retry'])->name('backend.clothing.refunds.retry');
  Route::post('event/{event}/clothing/orders/{order}/refunds/{refund}/complete', [\App\Http\Controllers\Backend\ClothingRefundController::class, 'complete'])->name('backend.clothing.refunds.complete');

  //event region
  Route::resource('eventRegion', EventRegionController::class);

  //order
  Route::resource('order', OrderController::class);

  Route::get('/event/{event}/team-rules', [\App\Http\Controllers\Backend\TeamEventRulesController::class, 'edit'])->name('backend.team-rules.edit');
  Route::put('/event/{event}/team-rules', [\App\Http\Controllers\Backend\TeamEventRulesController::class, 'update'])->name('backend.team-rules.update');
  Route::get('/team-draw/{draw}/standings', [\App\Http\Controllers\Backend\TeamEventRulesController::class, 'standings'])->name('backend.team-draw.standings');
  Route::get('/team-draw/{draw}/operations', [\App\Http\Controllers\Backend\TeamEventRulesController::class, 'operations'])->name('backend.team-draw.operations');

  Route::post('/event/{event}/preview-team-draw', [HeadOfficeController::class, 'previewSingleDrawTeam'])
     ->name('headoffice.previewTeamDraw');

  // Team event scoreboard (admin/backend view)
  Route::get('event/{event}/standings', [\App\Http\Controllers\Backend\EventStandingsController::class, 'show'])
    ->name('admin.events.standings');
  Route::get('event/{event}/standings/preview', [\App\Http\Controllers\Backend\EventStandingsController::class, 'preview'])
    ->name('admin.events.standings.preview');
  Route::patch('event/{event}/standings/publication', [\App\Http\Controllers\Backend\EventStandingsController::class, 'publication'])
    ->name('admin.events.standings.publication');
  Route::get('event/{event}/team-scoreboard', [ScoreboardController::class, 'showScoreboard'])
    ->name('backend.scoreboard.team.show');



  //email
  // 📧 EmailController AJAX data routes
  Route::get('email/players/{event}', [EmailController::class, 'getPlayers'])->name('backend.email.players');
  Route::get('email/teams/{event}', [EmailController::class, 'getTeams'])->name('backend.email.teams');
  Route::get('email/regions/{event}', [EmailController::class, 'getRegions'])->name('backend.email.regions');
  // 🟠 Unregistered players (email sending)
  Route::post('email/send-unregistered-event', [EmailController::class, 'sendToAllUnregisteredInEvent'])
    ->name('backend.email.sendUnregisteredEvent');

  Route::post('email/send-unregistered-region', [EmailController::class, 'sendToUnregisteredInRegion'])
    ->name('backend.email.sendUnregisteredRegion');



  //team



  Route::post('team/publishTeam/{id}', [TeamController::class, 'publishTeam'])->name('publish.team');
  Route::post('event/{event}/region/{region}/teams/publish', [TeamController::class, 'publishRegionTeams'])
    ->name('backend.region.teams.publish');
  Route::post('team/category/change/{id}', [TeamController::class, 'changeCategory'])->name('team.change.category');
  Route::patch('event/{event}/team/{team}/name', [TeamController::class, 'rename'])->name('backend.team.name.update');
  Route::get('team/payment/{team}/{player}/{event}', [TeamController::class, 'team_payment_payfast'])->middleware('auth')->name('team.payment.payfast');
  Route::post('team/payment/{team}/{player}/{event}/payfast-handoff', [TeamController::class, 'team_payment_payfast'])->middleware('auth')->name('team.payment.payfast.handoff');
  Route::post('team/payment/{team}/{player}/{event}/restart', [TeamController::class, 'restartTeamPayment'])->middleware(['auth', 'signed'])->name('team.payment.restart');
  Route::post('team/orderPlayerList', [TeamController::class, 'order_player_list'])->name('team.order.player.list');
  Route::post('team/remove-player', [TeamController::class, 'removePlayer'])->name('backend.team.removePlayer');
  Route::post('team/change-player', [TeamController::class, 'changePlayer'])->name('backend.team.changePlayer');
  Route::post('team/edit-player-name', [TeamController::class, 'editPlayerName'])->name('backend.team.editPlayerName');
  Route::post('team/insertPlayer', [TeamController::class, 'insertPlayer'])->name('team.insert.player');
  Route::get('team/import/view', [TeamController::class, 'importView'])->name('team.import.view');
  Route::post('event/{event}/team/{team}/external-roster/import', [TeamController::class, 'importNoProfile'])->name('backend.team.import.no.profile');
  Route::post('event/{event}/region/{region}/external-teams/import', [TeamController::class, 'importNoProfileTeams'])
    ->name('backend.region.teams.import.no.profile');
  Route::get('event/{event}/team/{team}/external-roster/template', [TeamController::class, 'downloadTemplate'])
    ->name('team.import.no.profile.template');
  Route::get('team/{team}/players-table', [TeamController::class, 'teamPlayersTable']);

  Route::post('team/change/payStatus', [TeamController::class, 'changePayStatus'])->middleware('role:super-user|admin|convenor')->name('team.change.pay.status');
  Route::post('team/addToRegion', [TeamController::class, 'addToRegion'])->name('team.addToRegion');
  Route::post('/team/replacePlayer', [TeamController::class, 'replacePlayer'])
    ->name('backend.team.replace.player');
  
  // Team player refund routes
  Route::get('/team/{team}/player/{player}/{event}/refund/choose', [\App\Http\Controllers\Frontend\TeamPlayerWithdrawController::class, 'chooseRefund'])
    ->name('team.player.refund.choose')->middleware('auth');

  Route::post('/team/{team}/player/{player}/{event}/refund/request', [\App\Http\Controllers\Frontend\TeamPlayerWithdrawController::class, 'storeRefund'])
    ->name('team.player.refund.request')->middleware('auth');

  Route::get(
    '/team/player/replace-form',
    [TeamController::class, 'replaceForm']
  )->name('backend.team.player.replace.form');


  Route::resource('team', TeamController::class);

  //fixtures
  Route::get('fixture/pdf/create', [FixtureController::class, 'fixtures_create_pdf'])->name('fixture.create.pdf');
  Route::get('fixture/pdf/create/venue', [FixtureController::class, 'fixtures_create_pdf_venue'])->name('fixture.create.pdf.venue');
  Route::post('fixture/insertResult', [FixtureController::class, 'insertResult'])->name('draw.insert.result');
  Route::post('fixture/updateResult', [FixtureController::class, 'updateResult'])->name('draw.update.result');
  Route::post('fixture/deleteResult/{id}', [FixtureController::class, 'deleteResult'])->name('draw.delete.result');
  Route::post('fixture/deleteIndResult/{id}', [FixtureController::class, 'deleteIndResult'])->name('draw.delete.ind.result');
  Route::post('fixture/update/player/names/{id}', [FixtureController::class, 'updatePlayersNames'])->name('update-player-names');

  Route::get('fixture/ajax/{id}', [FixtureController::class, 'ajax'])->name('fixture.ajax');
  Route::get('fixture/rounds', [FixtureController::class, 'rounds'])->name('fixture.rounds');
  Route::get('fixture/ties', [FixtureController::class, 'ties'])->name('fixture.ties');
  Route::post('fixture/updatePlayers', [FixtureController::class, 'updatePlayer'])->name('fixture.update.players');
  Route::post('fixtures/create/auto/{draw_id}', [FixtureController::class, 'autoScheduleFixtures'])->name('fixtures.auto.schedule');
  Route::resource('fixture', FixtureController::class);
  Route::get('/nomination/players/category/{id}', [\App\Http\Controllers\backend\NominateController::class, 'playersForCategory']);
  Route::get(
    '/admin/headoffice/{event}/venue/{venue}',
    [\App\Http\Controllers\Backend\HeadOfficeController::class, 'venueFixtures']
  )->name('headoffice.venue.fixtures');
  // nominations
  Route::get('nomination/players/category/{id}', [NominateController::class, 'nominationInCategory'])->name('nomination.category.players');
  Route::post('nomination/publish/toggle/{id}', [NominateController::class, 'togglePublish'])->name('nomination.publish.toggle');
  // 🟢 NEW: get already selected players for category (for Select2 preselect)
  Route::get('nomination/selected/{categoryId}', [NominateController::class, 'getSelected'])
    ->name('nomination.selected');
  Route::post('nomination/save', [NominateController::class, 'save']);
  Route::get('nominations/partial/{id}', [NominateController::class, 'partialTable'])->name('nomination.partial');
  Route::patch('nomination/publish/{id}', [NominateController::class, 'togglePublish'])
    ->name('backend.nomination.publish');
  Route::post('/nomination/remove', [NominateController::class, 'remove'])
    ->name('backend.nomination.remove');


  Route::resource('nominate', NominateController::class);

  //eventAdmin
  Route::post('eventAdmin/eventCategory/data', [EventAdminController::class, 'getEventCategoryData'])->name('get.event.category.data');
  Route::get('eventAdmin/main/{id}', [EventAdminController::class, 'main'])->name('event.admin.main');
  Route::resource('eventAdmin', EventAdminController::class);

  //schedule
  Route::resource('teamSchedule', TeamScheduleController::class);

  //venue
  Route::get('venue/list', [VenueController::class, 'venue_list'])->name('venue.list');
  Route::post('venue/save/draw/venue', [VenueController::class, 'saveDrawVenues'])->name('save.draw.venues');
  Route::resource('venue', VenueController::class);

  //eventVenue
  Route::resource('eventVenue', EventVenueController::class);

  //headOffice
  Route::post('headOffice/update/region/order', [HeadOfficeController::class, 'updateRegionOrder'])->name('update.region.order');
  Route::post('headOffice/create/team/fixtures', [HeadOfficeController::class, 'createFormatFixturesTeam'])->name('create.team.fixtures');



  Route::post('headOffice/createFixtures/{event}', [EventAdminController::class, 'generateFixtures'])
    ->name('headoffice.createFixtures');



  Route::post('/event/{event}/create-individual-draw', [EventAdminController::class, 'createIndividualDraw'])
    ->name('headoffice.createSingleDraw');

  Route::get('/event/{event}/print-options', [HeadOfficeController::class, 'printOptions'])
    ->name('headoffice.printOptions');

  Route::get('/event/{event}/venue-print-pack', [HeadOfficeController::class, 'venuePrintPack'])
    ->name('headoffice.venuePrintPack');

  Route::get('/event/{event}/print-draws-data', [HeadOfficeController::class, 'printDrawsData'])
    ->name('headoffice.printDrawsData');

  Route::get('/event/{event}/print-draws-pdf', [HeadOfficeController::class, 'printDrawsPdf'])
    ->name('headoffice.printDrawsPdf');

  Route::get('/event/{event}/draw-pack', [HeadOfficeController::class, 'printDrawPack'])
    ->name('headoffice.drawPack');


  Route::post('/backend/headoffice/recreateFixtures/{draw}', [TeamFixtureController::class, 'recreateFixturesForDraw'])
    ->name('headoffice.recreateFixturesForDraw');

  // ─── Team Draw v2 routes ─────────────────────────────────────────────────
  // Protected by the 'auth' middleware inherited from the outer backend group.
  // Every action additionally enforces object-level authorization via
  // TeamDrawPolicy / Gate::define abilities (see TeamDrawController).
  Route::prefix('team-draw')->name('team-draw.')->middleware('auth')->group(function () {
    Route::get('{event}/competition', [\App\Http\Controllers\Backend\TeamPlacementCompetitionController::class, 'setup'])->name('competition.setup');
    Route::post('{event}/competition', [\App\Http\Controllers\Backend\TeamPlacementCompetitionController::class, 'store'])->name('competition.store');
    Route::match(['get', 'post'], '{draw}/competition-scoring', [\App\Http\Controllers\Backend\TeamPlacementCompetitionController::class, 'scoring'])->name('competition.scoring');
    Route::post('{draw}/placement-playoffs', [\App\Http\Controllers\Backend\TeamPlacementCompetitionController::class, 'playoffs'])->name('competition.playoffs');
    Route::post('{draw}/draft-placement-playoffs', [\App\Http\Controllers\Backend\TeamPlacementCompetitionController::class, 'draft'])->name('competition.draft-playoffs');
    Route::post('{draw}/standings-decision', [\App\Http\Controllers\Backend\TeamCompetitionDecisionController::class, 'standings'])->name('decision.standings');
    Route::post('{draw}/ties/{tie}/deciding-result', [\App\Http\Controllers\Backend\TeamCompetitionDecisionController::class, 'playoff'])->name('decision.playoff');
    // Format management
    Route::get('{event}/formats',    [TeamDrawController::class, 'listFormats'])->name('formats.index');
    Route::post('{event}/formats',   [TeamDrawController::class, 'storeFormat'])->name('formats.store');
    // Draw-level operations
    Route::post('{draw}/attach-format',  [TeamDrawController::class, 'attachFormat'])->name('attach-format');
    Route::post('{draw}/sync-teams',     [TeamDrawController::class, 'syncTeams'])->name('sync-teams');
    Route::post('{draw}/generate-ties',  [TeamDrawController::class, 'generateTies'])->name('generate-ties');
    Route::post('{draw}/generate-rubbers', [TeamDrawController::class, 'generateRubbers'])->name('generate-rubbers');
    Route::post('{draw}/regenerate',     [TeamDrawController::class, 'regenerate'])->name('regenerate');
    // Tie-level operations
    Route::post('ties/{tie}/generate-rubbers', [TeamDrawController::class, 'generateRubbersForTie'])->name('ties.generate-rubbers');
    Route::post('ties/{tie}/validate',         [TeamDrawController::class, 'validateTie'])->name('ties.validate');
    Route::post('ties/{tie}/publish',          [TeamDrawController::class, 'publishTie'])->name('ties.publish');
  });

  Route::post(
    'draw/{draw}/save-groups',
    [RoundRobinController::class, 'saveGroups']
  )->name('backend.draw.save-groups');

  Route::get(
    'draw/{draw}/groups-data',
    [RoundRobinController::class, 'groupsData']
  )->name('backend.draw.groups-data');

  Route::get(
    'draw/{draw}/available-players',
    [RoundRobinController::class, 'availablePlayersData']
  )->name('backend.draw.available-players');

  Route::post(
    'draw/{draw}/regenerate-rr',
    [RoundRobinController::class, 'regenerateRR']
  )->name('backend.draw.regenerate-rr');

  Route::post(
    'draw/{draw}/toggle-lock',
    [RoundRobinController::class, 'toggleLock']
  )->name('backend.draw.toggle-lock');

  // Draw settings update (used by settings tab)
  Route::post('draw/{draw}/name', [\App\Http\Controllers\Backend\ManageDrawController::class, 'rename'])
    ->name('backend.draw.rename');

  Route::post('draw/{draw}/settings', [\App\Http\Controllers\Backend\ManageDrawController::class, 'updateSettings'])
    ->name('backend.draw.update-settings');

  // Playoff configuration update
  Route::post('draw/{draw}/playoff-config', [\App\Http\Controllers\Backend\ManageDrawController::class, 'updatePlayoffConfig'])
    ->name('backend.draw.update-playoff-config');

  // Draw notes/rules update
  Route::post('draw/{draw}/notes', [\App\Http\Controllers\Backend\ManageDrawController::class, 'updateNotes'])
    ->name('backend.draw.update-notes');

  // Generate playoff brackets from RR standings
  Route::post('draw/{draw}/generate-playoffs', [\App\Http\Controllers\Backend\ManageDrawController::class, 'generatePlayoffBrackets'])
    ->name('backend.draw.generate-playoffs');

  // Get playoff brackets data for display
  Route::get('draw/{draw}/playoff-brackets', [\App\Http\Controllers\Backend\ManageDrawController::class, 'getPlayoffBrackets'])
    ->name('backend.draw.playoff-brackets');

  Route::post(
    '/event/{event}/import-teams',
    [EventAdminController::class, 'importTeamCategoryEvents']
  );

  Route::post(
    '/fixture/{fixture}/save-score',
    [RoundRobinController::class, 'saveScore']
  )->name('rr.fixture.saveScore');



  Route::resource('headOffice', HeadOfficeController::class);

  //registration

  Route::post('registration/delete', [RegistrationController::class, 'delete'])->name('registration.delete');
  Route::post('registration/addPlayerToCategory', [RegistrationController::class, 'addPlayerToCategory'])
    ->name('registration.addPlayerToCategory');

  Route::resource('registration', RegistrationController::class);
  // Withdraw player from event
 




  //convenor
  Route::get('convenor/search-users', [ConvenorController::class, 'searchUsers'])->name('convenor.search-users');
  Route::resource('convenor', ConvenorController::class);

  /*
   |-----------------------------------------------------------------------
   | RANKING (UPDATED)
   |-----------------------------------------------------------------------
   */
  Route::prefix('ranking')->name('ranking.')->group(function () {
      Route::post(
        'lists/{rankingList}/add-category',
        [RankingController::class, 'add_category_to_ranklist']
      )->name('lists.add-category');

      Route::post(
        'lists/{rankingList}/order',
        [RankingController::class, 'updateListOrder']
      )->name('lists.order');

    Route::delete('/ranking/lists/{list}/remove-category', [RankingController::class, 'removeCategory'])
      ->name('backend.ranking.lists.remove-category');
    /*
    |--------------------------------------------------------------------------
    | Frontend leaderboard
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Series settings (SERIES responsibility)
    |--------------------------------------------------------------------------
    */
    Route::get(
      'series/{series}/settings',
      [SeriesController::class, 'settings']
    )->name('series.settings');

    Route::post(
      'series/{series}/settings',
      [SeriesController::class, 'update']
    )->name('series.update');


    /*
    |--------------------------------------------------------------------------
    | Points template (RANKING responsibility)
    |--------------------------------------------------------------------------
    */
    Route::get(
      'series/{series}/points',
      [RankingController::class, 'points']
    )->name('points');

    Route::post(
      'series/{series}/points',
      [RankingController::class, 'updatePoints']
    )->name('points.update');


    Route::get('series/{series}/list', [SeriesRankingController::class, 'index'])
      ->name('series.list');

    Route::get('series/{series}/audit', [SeriesRankingController::class, 'audit'])
      ->name('series.audit');

    Route::get('series/{series}/audit-report', [SeriesRankingController::class, 'auditReport'])
      ->name('series.audit-report');

    Route::post('series/{series}/rebuild', [SeriesRankingController::class, 'rebuild'])
      ->name('series.rebuild');

    Route::post('series/{series}/review', [SeriesRankingController::class, 'review'])
      ->name('series.ranking.review');

    Route::post('series/{series}/head-to-head/{fixture}/confirm', [SeriesRankingController::class, 'confirmHeadToHead'])
      ->whereNumber('fixture')
      ->name('series.ranking.head-to-head.confirm');

    Route::post('series/{series}/ties/{tieKey}/confirm', [SeriesRankingController::class, 'confirmTieDecision'])
      ->where('tieKey', '[a-f0-9]{64}')
      ->name('series.ranking.tie-decision.confirm');

    Route::post('series/{series}/publish', [SeriesRankingController::class, 'publish'])
      ->name('series.ranking.publish');

    Route::post('series/{series}/rollback', [SeriesRankingController::class, 'rollback'])
      ->name('series.ranking.rollback');

    Route::get('series/{series}/review-circulation/preview', [RankingReviewCirculationController::class, 'preview'])
      ->name('series.review-circulation.preview');
    Route::post('series/{series}/review-circulation/email-preview', [RankingReviewCirculationController::class, 'emailPreview'])
      ->name('series.review-circulation.email-preview');
    Route::post('series/{series}/review-circulation/send', [RankingReviewCirculationController::class, 'send'])
      ->name('series.review-circulation.send');
    Route::get('series/{series}/review-circulation/{campaign}/status', [RankingReviewCirculationController::class, 'status'])
      ->name('series.review-circulation.status');
    Route::post('series/{series}/review-circulation/{campaign}/retry', [RankingReviewCirculationController::class, 'retry'])
      ->name('series.review-circulation.retry');


    /*
    |--------------------------------------------------------------------------
    | Ranking calculation
    |--------------------------------------------------------------------------
    */
    Route::post(
      'calculate/{series}',
      [RankingController::class, 'calculate']
    )->name('calculate');


    /*
    |--------------------------------------------------------------------------
    | Player ranking details
    |--------------------------------------------------------------------------
    */
    Route::get(
      'details/{player}',
      [RankingController::class, 'details']
    )->name('details');


    /*
    |--------------------------------------------------------------------------
    | Ranking lists management
    |--------------------------------------------------------------------------
    */
    Route::post(
      'lists/{series}',
      [RankingController::class, 'add_ranking_list']
    )->name('lists.store');

    Route::post(
      'lists/category/add/{rankingList}',
      [RankingController::class, 'add_category_to_ranklist']
    )->name('lists.addCategory');

    Route::post(
      'lists/category/delete/{rankingList}',
      [RankingController::class, 'delete_category_from_ranklist']
    )->name('lists.deleteCategory');

  });

  // ❌ REMOVE THIS if not strictly required
// Route::resource('ranking', RankingController::class);



  //draw
  Route::post('draw/publishToggle/{id}', [DrawController::class, 'togglePublish'])->name('draw.toggle.publish');
  Route::post('draw/{draw}/enable-scoring', [DrawController::class, 'enableScoring'])->name('draw.enable-scoring');
  Route::post('draw/{draw}/disable-scoring', [DrawController::class, 'disableScoring'])->name('draw.disable-scoring');
  Route::get('draw/{draw}/scoring-readiness', [DrawController::class, 'scoringReadiness'])->name('draw.scoring-readiness');
  Route::post('draw/publishToggleSchedule/{id}', [DrawController::class, 'togglePublishSchedule'])->name('draw.toggle.publish.schedule');
  Route::post('draw/registration/addPlayer/{id}', [DrawController::class, 'add_draw_registration'])->name('add.draw.registration');
  Route::post('draw/registration/removePlayer/{id}', [DrawController::class, 'remove_draw_registration'])->name('remove.draw.registration');
  Route::post('draw/changeSeed/{id}', [DrawController::class, 'change_seed'])->name('change.seed');
  Route::post('draw/changeAllSeed', [DrawController::class, 'changeAllSeeds'])->name('change.all.seeds');
  Route::post('draw/registration/addCategory/{id}', [DrawController::class, 'add_draw_registration_category'])->name('add.draw.registration.category');
  Route::get('draw/index/{id}', [DrawController::class, 'draw_index'])->name('event.draw.index');
  Route::get('draw/getPdf/{id}', [DrawController::class, 'getPDF'])->name('event.draw.get.pdf');
  Route::get('draw/ajax/venues/{eventId}', [DrawController::class, 'getAjaxVenues'])->name('get.ajax.venues');
  Route::post('draw/venue/add/{drawId}', [DrawController::class, 'addVenueDraw'])->name('add.venue.draw');
  Route::delete('draw/venue/remove/{drawId}', [DrawController::class, 'removeVenueDraw'])->name('remove.venue.draw');

  Route::post('draw/{event}/create', [DrawController::class, 'createDraw'])
    ->name('backend.draw.create');




  Route::post('/draws/{draw}/import-category', [DrawController::class, 'importFromCategory'])->name('draws.import-category');
  Route::post('/draws/{draw}/add-player', [DrawController::class, 'addPlayerDraw'])->name('draws.add-player');
  Route::get('/admin/draws/{id}/preview', [DrawController::class, 'getDrawPreview']);

  Route::delete('/draws/clear-all-players', [DrawController::class, 'clearPlayers'])->name('draws.clear-players');
  Route::get('/draws/box-matrix/{draw}/{box}', [DrawController::class, 'getBoxMatrix'])->name('draw.box.matrix');
  Route::get('/draws/box-matrix/{draw}', [DrawController::class, 'boxMatrix'])->name('draw.box.matrix.single');
  Route::get('/draw/{draw}/group-standings', [DrawController::class, 'groupStandings']);
  Route::get('/draw/{draw}/preview', [DrawController::class, 'drawPreview']);
  Route::get('/draw/{draw}/json', [DrawController::class, 'json'])->name('json');

  // new draw stuff
  Route::get('/admin/draws/{id}', [DrawController::class, 'showBracket'])->name('draws.show');
  Route::get('/admin/draws/{id}/manage', [DrawController::class, 'manage'])->name('draws.manage');
  Route::post('/admin/draws/{id}/players/update', [DrawController::class, 'updatePlayers'])->name('draws.players.update');
  Route::post('/admin/draws/{id}/update', [DrawController::class, 'update'])->name('draws.update');
  Route::get('/admin/draws/{id}/settings', [DrawController::class, 'settings'])->name('draws.settings');

  Route::post('/admin/draws/{draw}/players', [DrawController::class, 'addPlayers'])->name('draws.addPlayers');

  Route::post('/category-events/{categoryEvent}/generate-draw', [DrawController::class, 'generate'])->name('draws.generate');
  Route::post('/draw/{draw}/add-player', [DrawController::class, 'addPlayer'])->name('draw.addPlayer');

  Route::delete('/draws/{id}', [DrawController::class, 'destroy'])->name('draws.destroy');
  Route::post('/draws/generate-from-modal', [DrawController::class, 'generateFromModal'])->name('draws.generate.from.modal');

  Route::post('/admin/draws/add-category-players', [DrawController::class, 'addCategoryPlayers'])->name('admin.draws.addCategoryPlayers');
  Route::post('/admin/draws/add-player', [DrawController::class, 'addPlayerToDraw'])->name('admin.draws.addPlayerToDraw');
  Route::delete('/admin/draws/remove-player', [DrawController::class, 'removePlayer'])->name('admin.draws.removePlayer');

  Route::get('/admin/draws/{draw}/players', [DrawController::class, 'getDrawPlayers'])->name('get.draws.players');
  Route::post('/admin/draws/{id}/update-seeds', [DrawController::class, 'updateSeeds']);
  Route::post('/admin/draws/{id}/assign-boxes', [DrawController::class, 'assignBoxNumbers']);

  Route::get('/draws/{id}/players', [DrawController::class, 'players'])->name('draws.players');
  Route::get('/admin/draws/{id}/split-boxes', [DrawController::class, 'getSplitBoxes'])->name('admin.draws.split-boxes');
  Route::post('/admin/draws/{draw}/generate-roundrobin', [DrawController::class, 'generateRoundRobinFixtures'])->name('admin.draws.generateRoundRobin');

  //managedrawcontroller
  Route::put('/admin/draws/{draw}/update-settings', [DrawController::class, 'updateSettings'])->name('admin.draws.update-settings');
  Route::resource('draw', DrawController::class)->except(['destroy']);

  //category Events
  Route::get('/admin/category/{category_event_id}/manage', [CategoryEventController::class, 'manage'])->name('category.manage');
  Route::get('/admin/category/{categoryEvent}/entries', [EventAdminController::class, 'showEntries'])->name('category.entries');

  // Admin manual withdrawal for individual registration
  Route::post(
    '/admin/category-registration/{registration}/withdraw',
    [CategoryEventController::class, 'withdraw']
  )->middleware('role:super-user|admin|convenor')->name('admin.category.registration.withdraw');

  // Admin refund chooser (after admin withdrawal)
  Route::get(
    '/admin/event/{event}/registration/{registration}/refund',
    [\App\Http\Controllers\Backend\AdminRegistrationRefundController::class, 'chooseRefund']
  )->name('admin.registration.refund.choose');

  Route::post(
    '/admin/event/{event}/registration/{registration}/refund',
    [\App\Http\Controllers\Backend\AdminRegistrationRefundController::class, 'storeRefund']
  )->name('admin.registration.refund.store');

  Route::delete(
    '/admin/event/{event}/registration/{registration}/refund/cancel',
    [\App\Http\Controllers\Backend\AdminRegistrationRefundController::class, 'cancelWithdraw']
  )->name('admin.registration.refund.cancel');

  Route::get('selection/index/{id}', [BackendTeamSelectionController::class, 'selection_index'])->name('selection.index');

  //scoreboard

  Route::get('/scoreboard/showScoreboard/{event}', [ScoreboardController::class, 'showScoreboard'])->name('scoreboard.teams.show');

  Route::resource('scoreboard', ScoreboardController::class);

  //Player
  Route::get('player/search', [PlayerController::class, 'search'])->name('player.search');
  Route::post('player/attachNoProfile', [PlayerController::class, 'attachNoProfile'])->name('player.attach');
  Route::get('player/claim-profile/review', [PlayerController::class, 'reviewNoProfileClaim'])->name('player.claim.review');
  Route::put('player/claim-profile/review', [PlayerController::class, 'completeNoProfileClaim'])->name('player.claim.complete');
  Route::post('player/attach', [PlayerController::class, 'attach'])->name('backend.user.player.attach');

  Route::post(
    'user/{user}/players',
    [UserPlayerController::class, 'store']
  )->name('backend.user.players.store');
  Route::delete(
    'user/{user}/players/{player}',
    [UserPlayerController::class, 'destroy']
  )->name('backend.user.players.destroy');
  Route::delete(
    'user/{user}/players',
    [UserPlayerController::class, 'bulkDestroy']
  )->name('backend.user.players.bulk-destroy');

  Route::get('player/details/{id}', [PlayerController::class, 'details'])->name('player.details');
  Route::get('player/removeProfileFromUser/{id}', [PlayerController::class, 'removeProfileFromUser'])->name('player.remove.profile');
  Route::get('player/addToProfile', [PlayerController::class, 'addToProfile'])->name('player.add.profile');
  Route::get('player/profile/{id}', [PlayerController::class, 'profile'])->name('backend.player.profile');
  Route::get('player/results/{id}', [PlayerController::class, 'results'])->name('player.results');
  Route::get('player/events/results/{id}', [PlayerController::class, 'playerEventResults'])->name('player.events.results');
  Route::get('player/data', [PlayerController::class, 'data'])->name('player.data');
  Route::resource('player', PlayerController::class);

  //Player
  Route::resource('regionTeam', RegionTeamController::class);

  //settings
  Route::middleware('role:super-user')->group(function () {
    Route::post('settings/single', [SettingsController::class, 'storeSingle'])->name('settings.store.single');
    Route::post('settings/template', [SettingsController::class, 'storeTemplate'])->name('settings.store.template');
    Route::post('settings/content', [SettingsController::class, 'storeContent'])->name('settings.store.content');
    Route::resource('settings', SettingsController::class);
  });

  //email
  Route::post('email/send', [EmailController::class, 'sendEmail'])->name('email.send');





    

    // Series → Events
    Route::get(
      'series/{series}/events',
      [SeriesController::class, 'events']
    )->name('series.events');

    Route::post('series/{series}/events/wilson', [SeriesController::class, 'createWilsonEvent'])
      ->name('series.events.wilson');

    Route::post(
      'series/{series}/events/add',
      [SeriesController::class, 'addEvent']
    )->name('series.events.add');

    Route::delete(
      'series/{series}/events/{event}',
      [SeriesController::class, 'removeEvent']
    )->name('series.events.remove');
  Route::post('/series/{series}/events/{event}/copy', [
    SeriesController::class,
    'copyEvent'
  ])->name('series.events.copy');





  Route::post(
      'series/{series}/events/create',
      [SeriesController::class, 'createEvent']
    )->name('series.events.create');


  Route::post('series/{series}/coordinators', [SeriesController::class, 'saveCoordinators'])->name('series.coordinators');
  Route::resource('series', SeriesController::class);
 

  
 Route::get(
  'backend/events/create',
  [\App\Http\Controllers\Backend\EventController::class, 'create']
)->name('backend.events.create');

  Route::post(
    'backend/events/preview-brief',
    [\App\Http\Controllers\Backend\EventController::class, 'previewBrief']
  )->middleware('throttle:10,1')->name('backend.events.preview-brief');

  Route::post(
    'backend/events',
    [\App\Http\Controllers\Backend\EventController::class, 'store']
  )->name('backend.events.store');

 Route::get(
  'backend/events/{event}/edit',
  [\App\Http\Controllers\Backend\EventController::class, 'edit']
)->name('backend.events.edit');

  Route::put('events/{event}/ctr-public-approval', [BackendEventController::class, 'setCtrPublicApproval'])
    ->middleware(['auth', 'role:super-user'])->name('backend.events.ctr-public-approval');


  Route::patch(
    'backend/events/{event}',
    [\App\Http\Controllers\Backend\EventController::class, 'update']
  )->name('backend.events.update');




  Route::get('/{series}/rankings', [SeriesController::class, 'rankingsOverberg'])->name('series.rankings'); // Rankings view
  Route::get('/{series}/settings', [SeriesController::class, 'settings'])->name('series.settings'); // Settings form
  Route::patch('/series/{series}/category-best-num', [SeriesController::class, 'updateCategoryBestNum'])->name('series.category-best-num');

  Route::post('/series/{series}/email-players', [EmailController::class, 'sendToSeriesPlayers'])->name('series.email.players');
  Route::get('/series/{series}/email-review', [\App\Http\Controllers\Backend\SeriesCommunicationController::class, 'review'])->name('series.email.review');
  Route::post('/series/{series}/email-review', [\App\Http\Controllers\Backend\SeriesCommunicationController::class, 'send'])->name('series.email.approve');

  //import export
  Route::get('exportRegistrations/{id}', [ImportExportController::class, 'exportRegistrations'])->name('export.registrations');

  // result
  Route::post('result/saveOrder/{id}', [ResultController::class, 'saveOrder'])->name('result.save.order');
  Route::post('result/reset/', [ResultController::class, 'resetPositions'])->name('positions.reset');
  Route::get('result/show/{id}', [ResultController::class, 'show'])->name('result.show');
  Route::post('result/publish/{id}', [ResultController::class, 'publishResults'])->name('result.publish');
  Route::get('result/details/{id}', [RankingController::class, 'details'])->name('result.details'); // legacy link kept

  //point (left as-is)
  Route::resource('point', RankingController::class);

  //goal
  Route::get('goal/create-general-goal/{id}', [GoalController::class, 'create_general_goal'])->name('create.general.goal');
  Route::get('goal/create-career-goal/{id}', [GoalController::class, 'create_career_goal'])->name('create.career.goal');
  Route::resource('goal', GoalController::class);

  //evaluation
  Route::resource('evaluation', EvaluationController::class);

  //practice
  Route::resource('practice', PracticeController::class);

  // charts
  Route::get('chart/test/{id}', [ChartController::class, 'test'])->name('chart.test');
  Route::get('chart/physical/{id}', [ChartController::class, 'physical'])->name('chart.physical');
});

// Frontend (auth)
Route::prefix('frontend')->middleware('auth')->group(function () {
  Route::get('my-tennis/players', [\App\Http\Controllers\Frontend\MyTennisController::class, 'players'])->name('my.tennis.players');
  Route::get('player/profile/{id}', [FrontendPlayerController::class, 'player_profile'])->name('frontend.player.profile');
  //Photo
  Route::get('frontPhoto/showFolder/{id}', [FrontendPhotoController::class, 'show_folder'])->name('frontend.event.show.folder');
  Route::get('frontPhoto/eventPhoto/{id}', [FrontendPhotoController::class, 'folders'])->name('frontend.event.photos');
  Route::resource('frontPhoto', FrontendPhotoController::class);
});

//Frotend fixtures (public)
Route::get('/team-draw/{draw}/standings', [\App\Http\Controllers\Backend\TeamEventRulesController::class, 'publicStandings'])->name('frontend.team-draw.standings');
Route::get('/events/{event}/standings', \App\Http\Controllers\Frontend\PublicEventStandingsController::class)->name('frontend.events.standings');
Route::get('/events/{event}/private-standings', [\App\Http\Controllers\Frontend\PublicEventStandingsController::class, 'privateStandings'])
  ->middleware('can:event-standings.viewPrivateOnFrontPage,event')->name('frontend.events.private-standings');
Route::get('/events/{event}/convener-standings/{age}', \App\Http\Controllers\Frontend\AgeGroupConvenerStandingsController::class)
  ->middleware('auth')->name('frontend.events.convener-standings');
Route::get('frontend/fixtures/draw/index/{id}', [FrontFixtureController::class, 'drawFixtures'])->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('frontend.fixtures.index');
Route::get('frontend/fixtures/draw/show/{id}', [FrontFixtureController::class, 'show'])->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('frontend.fixtures.show');
Route::get('frontend/fixtures/draw/indexRound/{event}/{round}/{type}', [FrontFixtureController::class, 'drawFixturesRound'])->name('frontend.fixtures.indexRound');
Route::get('frontend/fixtures/draw/bracket/{id}', [FrontFixtureController::class, 'bracketFixtures'])->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('frontend.bracket.fixtures');
Route::resource('file', FileController::class)
  ->middleware(['auth', 'role:super-user|admin']);

//draw (frontend)
Route::get('frontend/draw/show/{id}', [EventController::class, 'showDraw'])->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('frontend.showDraw');

Route::prefix('eventAdmin/tabs')->group(function () {
  Route::get('entries/{id}', [EventAdminController::class, 'entries'])->name('event.tab.entries');
  Route::get('draws/{id}', [EventAdminController::class, 'draws'])->name('event.tab.draws');
  Route::get('results/{id}', [EventAdminController::class, 'results'])->name('event.tab.results');
  Route::get('settings/{id}', [EventAdminController::class, 'settings'])->name('event.tab.settings');
});

Route::get('/hoodie-order', [OrderController::class, 'showHoodieForm'])->name('hoodie.form');
Route::post('/hoodie-order/submit', [OrderController::class, 'submitHoodieForm'])->name('hoodie.submit');
// web.php
Route::get('/hoodie/sizes/{item_id}', [OrderController::class, 'getSizesForItem'])->name('hoodie.sizes');
Route::post('notify_hoodie', [OrderController::class, 'notifyHoodie'])->name('notify.hoodie');
Route::get('/hoodie/orders/paid', [OrderController::class, 'paidOrders'])->name('hoodie.orders.paid');

Route::get('/admin/draws/format-options/{id}', function ($id) {
  $option = \App\Models\DrawFormatOption::where('draw_format_id', $id)->first();
  return response()->json($option);
});
Route::middleware('auth')->group(function () {
  Route::get('/my-tennis', [MyTennisController::class, 'index'])->name('my.tennis');
  Route::get('/my-tennis/players/{player}/achievements', \App\Http\Controllers\Frontend\PlayerAchievementController::class)
    ->whereNumber('player')->middleware('throttle:30,1,achievement-cards')->name('my.tennis.achievements');
  Route::get('/my-tennis/players/{player}/number', [\App\Http\Controllers\Frontend\PlayerNumberController::class, 'show'])
    ->whereNumber('player')->name('my.tennis.player-number.show');
  Route::post('/my-tennis/players/{player}/number', [\App\Http\Controllers\Frontend\PlayerNumberController::class, 'store'])
    ->whereNumber('player')->middleware('throttle:10,1')->name('my.tennis.player-number.store');
  Route::get('/my-tennis/matches-today', \App\Http\Controllers\Frontend\MatchesTodayController::class)
    ->middleware('throttle:30,1,matches-today:')->name('my.tennis.matches-today');
  Route::prefix('/my-tennis/player-access')->name('player-access.')->middleware('throttle:30,1')->controller(\App\Http\Controllers\Frontend\PlayerFamilyAccessController::class)->group(function () {
    Route::post('/by-ct-number', 'requestByNumber')->middleware('throttle:5,1')->name('by-ct-number');
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:5,1')->name('store');
    Route::post('/verify', 'verify')->name('verify');
    Route::get('/{access}/confirm', 'showConfirmation')->name('confirm');
    Route::post('/{access}/confirm', 'confirm')->name('confirm.store');
    Route::post('/{access}/decision', 'decide')->name('decide');
    Route::delete('/{access}', 'cancel')->name('cancel');
  });
  Route::get('/my-tennis/players/{player}/preview/{feature}', [MyTennisController::class, 'featurePreview'])->where('feature', 'record|opponents|pathway|events|rating')->middleware('throttle:60,1')->name('my.tennis.feature-preview');
  Route::post('/my-tennis/rating-history/refresh', [\App\Http\Controllers\Frontend\PlayerRatingHistoryRefreshController::class, 'store'])->middleware(['role:super-user', 'throttle:5,1,history-refresh:'])->name('my.tennis.rating.refresh');
  Route::post('/my-tennis/players/{player}/pathway/stage', [\App\Http\Controllers\Frontend\PlayerPathwayController::class, 'stage'])->middleware(['role:super-user', 'throttle:30,1'])->name('my.tennis.pathway.stage');
  Route::post('/my-tennis/players/{player}/pathway/move', [\App\Http\Controllers\Frontend\PlayerPathwayController::class, 'move'])->middleware(['role:super-user', 'throttle:30,1'])->name('my.tennis.pathway.move');
  Route::post('/my-tennis/players/{player}/pathway/milestones', [\App\Http\Controllers\Frontend\PlayerPathwayController::class, 'milestones'])->middleware(['role:super-user', 'throttle:30,1'])->name('my.tennis.pathway.milestones');
  Route::get('/my-tennis/rating-history/refresh-status', [\App\Http\Controllers\Frontend\PlayerRatingHistoryRefreshController::class, 'status'])->middleware(['role:super-user', 'throttle:120,1,history-status:'])->name('my.tennis.rating.refresh-status');
  Route::get('/my-tennis/players/{player}/rating', [MyTennisController::class, 'rating'])->middleware('throttle:30,1')->name('my.tennis.rating');
  Route::get('/my-tennis/players/{player}/record/{section?}', [MyTennisController::class, 'playingRecord'])->where('section', 'record|opponents')->middleware('throttle:30,1')->name('my.tennis.record');
  Route::get('/my-tennis/players/{player}/live-results', [MyTennisController::class, 'liveResults'])->middleware('throttle:20,1,my-tennis-live-results:')->name('my.tennis.record.live');
  Route::get('/my-tennis/players/{player}/pathway', [MyTennisController::class, 'pathway'])->middleware('throttle:30,1')->name('my.tennis.pathway');
  Route::get('/my-tennis/players/{player}/pathway/info/{stage}', [MyTennisController::class, 'pathwayInfo'])->middleware('throttle:60,1')->name('my.tennis.pathway.info');
  Route::get('/my-tennis/match-reminder', \App\Http\Controllers\Frontend\MatchReminderController::class)->name('my.tennis.match-reminder');
  Route::get('backend/ranking/{series}', [RankingController::class, 'show'])
    ->name('backend.ranking.show');
  Route::get('backend/ranking/{series}/results', [RankingController::class, 'results'])
    ->name('backend.ranking.results');
  Route::get('backend/ranking/{series}/getSeriesData', [SeriesController::class, 'seriesRankings'])
    ->name('backend.ranking.series.data');
});



Route::prefix('region/{region}')->name('frontend.clothing.')->group(function () {
  Route::get('clothing/sheet', [ClothingOrderController::class, 'sheet'])->name('sheet');
});
Route::post(
  'backend/ranking-scores/{id}/school',
  [App\Http\Controllers\Backend\RankingController::class, 'setSchool']
)->middleware('auth')->name('ranking-scores.school');

Route::get('/backend/team-fixtures/{fixture}/json', [TeamFixtureController::class, 'showJson'])
  ->middleware('auth')
  ->name('backend.team-fixtures.json');


// routes/web.php
Route::post('/fixtures/{fixture}/save-score', [FrontFixtureController::class, 'saveScore'])
  ->middleware('auth')
  ->name('frontend.fixtures.saveScore');

// routes/web.php
Route::get('/event/{event_id}/venue/{venue_id}', [TeamFixtureController::class, 'byVenue'])
  ->name('fixtures.venue');
Route::get(
  '/event/{eventId}/venue/{venueId}/order/{date}',
  [TeamFixtureController::class, 'orderOfPlay']
)->name('fixtures.order');

Route::get('/backend/event/{event}/players/export-pdf', [EventAdminController::class, 'exportAllPlayersPdf'])->name('event.players.exportPdf');
Route::get('/backend/event/{event}/players/exportExcel',[EventAdminController::class, 'exportPlayersExcel'])->name('event.players.exportExcel');

Route::post('/backend/user/update', [UserController::class, 'update'])
  ->middleware('auth')
  ->name('backend.user.update');

Route::match(['patch', 'post'], '/backend/player/{id}', [PlayerController::class, 'update'])
  ->middleware('auth')
  ->name('backend.player.update');
Route::get('/backend/team-schedule/all/{event}', [TeamScheduleController::class, 'indexAll'])
  ->middleware('auth')->name('backend.team-schedule.all');
Route::get('/backend/team-schedule/all-data/{event}', [TeamScheduleController::class, 'dataAll'])
  ->middleware('auth')->name('backend.team-schedule.all.data');
Route::post('/backend/team-schedule/all-auto/{event}', [TeamScheduleController::class, 'autoAll'])
  ->middleware('auth')->name('backend.team-schedule.all.auto');
Route::post('/backend/team-schedule/all-clear/{event}', [TeamScheduleController::class, 'clearAll'])
  ->middleware('auth')->name('backend.team-schedule.all.clear');

// backend/team-fixtures/admin/{event}
Route::get('backend/team-fixtures/admin/{event}', [\App\Http\Controllers\Backend\TeamFixtureController::class, 'admin'])
  ->middleware('auth')
  ->name('backend.team-fixtures.admin');

Route::prefix('backend')->middleware('auth')->group(function () {

  /*
  |--------------------------------------------------------------------------
  | DASHBOARD
  |--------------------------------------------------------------------------
  */
  Route::get('dashboard', [DashboardController::class, 'dashboard'])
    ->name('backend.dashboard');

  /*
  |--------------------------------------------------------------------------
  | USERS & PLAYERS DATA ENDPOINTS (for DataTables)
  |--------------------------------------------------------------------------
  */

  /*
  |--------------------------------------------------------------------------
  | EVENT ADMIN
  |--------------------------------------------------------------------------
  */
  Route::prefix('event')->group(function () {

    Route::get('{event}/teams', [EventAdminController::class, 'show'])
      ->name('admin.events.teams');
    Route::get('{event}/withdrawal-review', [\App\Http\Controllers\Backend\EventWithdrawalReviewController::class, 'index'])->name('admin.events.withdrawal-review');
    Route::post('{event}/withdrawal-review', [\App\Http\Controllers\Backend\EventWithdrawalReviewController::class, 'acknowledge'])->name('admin.events.withdrawal-review.acknowledge');
    Route::get('{event}/overview', [EventAdminController::class, 'overview'])
      ->name('admin.events.overview');

    Route::get('{event}/fixtures', [EventAdminController::class, 'fixtures'])
      ->name('admin.events.individual.hq');

    Route::get('{event}/copy', [BackendEventController::class, 'copyEvent'])
      ->middleware('role:super-user')
      ->name('admin.events.copy');
  });

  // Panel-led disciplinary case management. Event access is enforced by policy;
  // global rule/settings routes above remain a separate super-user concern.
  Route::middleware('role:super-user|admin')->group(function () {
    Route::get('disciplinary-cases', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'index'])
      ->name('backend.disciplinary.cases.index');
    Route::get('events/{event}/discipline', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'eventIndex'])
      ->name('backend.events.disciplinary.index');
    Route::get('events/{event}/discipline/report', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'create'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.events.disciplinary.create');
    Route::post('events/{event}/discipline', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'store'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.events.disciplinary.store');
    Route::get('disciplinary-cases/{case}', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'show'])
      ->name('backend.disciplinary.cases.show');
    Route::post('disciplinary-cases/{case}/triage', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'triage'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.disciplinary.cases.triage');
    Route::post('disciplinary-cases/{case}/panel', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'appointPanel'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.disciplinary.cases.panel');
    Route::post('disciplinary-cases/{case}/panel/{assignment}/conflict', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'declareConflict'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.disciplinary.cases.panel.conflict');
    Route::post('disciplinary-cases/{case}/decision', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'decide'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.disciplinary.cases.decision');
    Route::post('disciplinary-cases/{case}/evidence', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'uploadEvidence'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.disciplinary.cases.evidence.store');
    Route::get('disciplinary-cases/{case}/evidence/{evidence}', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'downloadEvidence'])
      ->name('backend.disciplinary.cases.evidence.download');
    Route::post('disciplinary-appeals/{appeal}/decision', [\App\Http\Controllers\Backend\DisciplinaryCaseController::class, 'decideAppeal'])
      ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
      ->name('backend.disciplinary.appeals.decision');
  });

  Route::get('my-disciplinary-cases', [\App\Http\Controllers\Frontend\PlayerDisciplinaryCaseController::class, 'index'])
    ->name('disciplinary.my-cases');
  Route::get('my-disciplinary-cases/{case}', [\App\Http\Controllers\Frontend\PlayerDisciplinaryCaseController::class, 'show'])
    ->name('disciplinary.my-cases.show');
  Route::post('my-disciplinary-cases/{case}/response', [\App\Http\Controllers\Frontend\PlayerDisciplinaryCaseController::class, 'respond'])
    ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
    ->name('disciplinary.my-cases.respond');
  Route::post('my-disciplinary-cases/{case}/appeal', [\App\Http\Controllers\Frontend\PlayerDisciplinaryCaseController::class, 'appeal'])
    ->middleware(\App\Http\Middleware\EnsureDisciplinarySystemEnabled::class)
    ->name('disciplinary.my-cases.appeal');

  /*
  |--------------------------------------------------------------------------
  | DRAWS & FIXTURES
  |--------------------------------------------------------------------------
  */
  Route::post('draw/{draw}/lock', [DrawController::class, 'lock_draw'])
    ->name('draw.lock');

  Route::post('draw/{draw}/unlock', [DrawController::class, 'unlock_draw'])
    ->name('draw.unlock');

  // Local diagnostic only: production must not register these routes at all.
  if (! app()->environment('production')) {
    Route::get('/admin/engine/debug', [\App\Http\Controllers\Backend\EngineDebugController::class, 'index'])
      ->middleware(['auth', 'role:super-user'])
      ->name('engine.debug');
    Route::delete('/admin/engine/debug/clear', [\App\Http\Controllers\Backend\EngineDebugController::class, 'clearLogs'])
      ->middleware(['auth', 'role:super-user'])
      ->name('engine.debug.clear');
  }

  // Per-draw engine mode management
  Route::get('/admin/engine/draw/{draw}', [\App\Http\Controllers\Backend\DrawEngineModeController::class, 'show'])
    ->name('engine.draw.show');
  Route::patch('/admin/engine/draw/{draw}', [\App\Http\Controllers\Backend\DrawEngineModeController::class, 'update'])
    ->name('engine.draw.update');
  Route::post('/admin/engine/draw/{draw}/rollback', [\App\Http\Controllers\Backend\DrawEngineModeController::class, 'rollback'])
    ->name('engine.draw.rollback');
  Route::patch('/admin/engine/event/{event}', [\App\Http\Controllers\Backend\DrawEngineModeController::class, 'updateEvent'])
    ->name('engine.event.update');

  // Team player withdraw / refund (frontend)
  Route::post(
    '/team/{team}/player/{player}/withdraw/{event}',
    [\App\Http\Controllers\Frontend\TeamPlayerWithdrawController::class, 'withdraw']
  )->middleware('auth')->name('team.player.withdraw');

  Route::post('/team/{team}/player/{player}/refund/{event}', [\App\Http\Controllers\Frontend\TeamPlayerWithdrawController::class, 'storeRefund'])
    ->middleware('auth')->name('team.player.refund.store');

});


Route::get('/fixtures/{draw}', [TeamFixtureFrontendController::class, 'index'])
  ->name('frontend.fixtures.draw');

Route::middleware('auth')->prefix('events/{event}/position-rankings')->name('event-position-rankings.')->group(function () {
  $controller = \App\Http\Controllers\EventPositionRankingController::class;
  Route::get('/', [$controller, 'manage'])->name('manage');
  Route::post('/', [$controller, 'store'])->name('store');
  Route::get('{ranking}/edit', [$controller, 'edit'])->name('edit');
  Route::put('{ranking}', [$controller, 'update'])->name('update');
  Route::put('{ranking}/publication', [$controller, 'publication'])->name('publication');
  Route::get('{ranking}/preview', [$controller, 'preview'])->name('preview');
});
Route::get('position-rankings/{ranking}', [\App\Http\Controllers\EventPositionRankingController::class, 'show'])->name('event-position-rankings.show');
Route::get('position-rankings/{ranking}/live', [\App\Http\Controllers\EventPositionRankingController::class, 'live'])->name('event-position-rankings.live');

// Public rankings index (series selection)
Route::get('rankings', [\App\Http\Controllers\Backend\RankingController::class, 'rankingsIndex'])
  ->name('rankings.index');

// Public frontend ranking view
Route::get('ranking/{series}', [\App\Http\Controllers\Backend\RankingController::class, 'ranking_frontend_show'])
  ->name('frontend.ranking.show');

// Public player ranking detail view
Route::get('ranking/{series}/player/{player}', [\App\Http\Controllers\Backend\RankingController::class, 'playerDetail'])
  ->name('frontend.ranking.player-detail');

Route::get('ranking-review/{campaign}', [\App\Http\Controllers\Frontend\RankingReviewController::class, 'show'])
  ->middleware(['signed', 'throttle:60,1'])
  ->name('ranking.review.public');

// Public round-robin draw view
Route::get('flexible-monrad/demo', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'demo'])->name('flexible-monrad.demo');
Route::post('flexible-monrad/demo-preview', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'demoPreview'])->middleware('throttle:60,1')->name('flexible-monrad.demo-preview');
Route::get('flexible-monrad/{draw}', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'publicShow'])->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('public.flexible-monrad.show');
Route::get('flexible-monrad/{draw}/live', [\App\Http\Controllers\Backend\FlexibleMonradController::class, 'publicLiveState'])->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('public.flexible-monrad.live');
Route::get('players/{player}/public-profile', \App\Http\Controllers\Frontend\PublicPlayerProfileController::class)
  ->middleware(['signed', 'throttle:60,1'])->name('public.player.profile');
Route::get('roundrobin/{draw}', [PublicRoundRobinController::class, 'show'])
  ->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('public.roundrobin.show');

// Public bracket view (AJAX loaded, no auth required)
Route::get('roundrobin/{draw}/main-bracket', [PublicRoundRobinController::class, 'mainBracket'])
  ->middleware(\App\Http\Middleware\PrivateDrawPlayerOverview::class)->name('public.roundrobin.main-bracket');

// Allow convenor, superadmin, and superuser roles to access score entry and management
Route::middleware(['auth', 'role:convenor|admin|super-user|score-keeper'])->group(function () {
  // Enter scores for a specific draw
  Route::get('/convenor/fixtures/enter-scores/{draw}', [\App\Http\Controllers\Frontend\TeamFixtureFrontendController::class, 'enterScores'])
    ->name('frontend.fixtures.enter-scores');
  // Store a score for a fixture
  Route::post('/frontend/fixtures/score/store/{fixture}', [TeamFixtureFrontendController::class, 'storeScore'])
    ->name('frontend.fixtures.score.store');
  // Delete a score for a fixture
  Route::delete('/convenor/fixtures/{fixture}/score', [\App\Http\Controllers\Frontend\TeamFixtureFrontendController::class, 'deleteScore'])
    ->name('frontend.fixtures.score.delete');
  // View all fixtures for a venue
  Route::get('/convenor/fixtures/venue/{venue}', [\App\Http\Controllers\Frontend\TeamFixtureFrontendController::class, 'venueFixtures'])
    ->name('frontend.fixtures.venue');

  // Convenor: Enter scores for all fixtures at a given event and venue
  Route::get('/convenor/fixtures/venue/{event}/{venue}/enter', [\App\Http\Controllers\Frontend\TeamFixtureFrontendController::class, 'enterScoresByEventVenue'])
    ->name('frontend.fixtures.enter-scores.venue');

});

Route::middleware('auth')->group(function () {
  Route::get('/events/{event}/scoring', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'index'])
    ->name('frontend.scoring.workspace');
  Route::get('/events/{event}/scoring/venues/{venue}/print', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'printVenue'])
    ->name('frontend.scoring.print');
  Route::get('/events/{event}/scoring/venues/{venue}/email', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'emailOrderOfPlay'])
    ->name('frontend.scoring.email');
  Route::get('/events/{event}/scoring/venues/{venue}/email/preview', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'previewOrderOfPlayEmail'])
    ->name('frontend.scoring.email.preview');
  Route::post('/events/{event}/scoring/venues/{venue}/email', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'sendOrderOfPlayEmail'])
    ->middleware('throttle:10,1')->name('frontend.scoring.email.send');
  Route::post('/events/{event}/scoring/operator', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'operator'])
    ->name('frontend.scoring.operator');
  Route::post('/events/{event}/scoring/fixtures/{fixture}/playing', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'setFixturePlaying'])
    ->name('frontend.scoring.fixtures.playing');
  Route::put('/events/{event}/scoring/fixtures/{fixture}/challenge-decline', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'setChallengeDeclined'])
    ->name('frontend.scoring.fixtures.challenge-decline');
  Route::post('/events/{event}/scoring/team-fixtures/{fixture}/playing', [\App\Http\Controllers\Frontend\VenueScoringController::class, 'setTeamFixturePlaying'])
    ->name('frontend.scoring.team-fixtures.playing');
});

require __DIR__.'/plus-draw-player-overview.php';
