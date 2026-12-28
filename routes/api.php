<?php

use App\Http\Controllers\Api\ScannerController;
use App\Http\Controllers\Api\V1\MembershipSignupController;
use App\Http\Controllers\Api\V1\MollieSetupController;
use App\Http\Controllers\Api\V1\Public\BeInWebhookController;
use App\Http\Controllers\Api\V1\Public\MollieWebhookController;
use App\Http\Controllers\Api\WidgetController;
use App\Http\Controllers\Guest\GuestAuthController;
use App\Http\Controllers\Guest\GuestGymController;
use App\Http\Controllers\Guest\GuestProfileController;
use App\Http\Controllers\Guest\GuestShopController;
use App\Http\Controllers\Guest\GuestSolariumController;
use App\Http\Controllers\Guest\GuestWalletController;
use App\Http\Controllers\Pwa\AuthController;
use App\Http\Controllers\Pwa\CheckInController;
use App\Http\Controllers\Pwa\GymController;
use App\Http\Controllers\Pwa\MemberAddonController;
use App\Http\Controllers\Pwa\MemberController;
use App\Http\Controllers\Web\NotificationController;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
| API Routes
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::middleware([
        'auth:sanctum',
    ])->group(static function (): void {
        Route::name('notifications.')->group(static function (): void {
            Route::get('/notifications/unread', [NotificationController::class, 'unread'])->name('unread');
            Route::post('/notifications/{notification}/mark-read', [NotificationController::class, 'markAsRead'])->name('mark-read');
            Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('mark-all-read');
        });
        Route::name('mollie.')->group(static function (): void {
            Route::post('/mollie/validate-credentials', [MollieSetupController::class, 'validateCredentials'])->name('validate-credentials');
            Route::post('/mollie/save-config', [MollieSetupController::class, 'saveConfiguration'])->name('save-config');
            Route::post('/mollie/test-payment', [MollieSetupController::class, 'testIntegration'])->name('test-integration');
            Route::post('/mollie/webhook-status', [MollieSetupController::class, 'checkWebhookStatus'])->name('check-webhook-status');
            Route::post('/mollie/webhook-lookup', [MollieSetupController::class, 'lookupWebhook'])->name('lookup-webhook');
        });
    });

    // Public routes
    Route::name('public.')->prefix('/public')->group(static function (): void {
        Route::post('/mollie/webhook', [MollieWebhookController::class, 'handle'])->name('mollie.webhook');
        Route::post('/be-in/webhook/{token}', [BeInWebhookController::class, 'handle'])
            // No throttle: all deliveries come from be-in's servers and are never retried.
            ->where('token', '[A-Za-z0-9]{48}')
            ->name('be-in.webhook');
    });

    // Agent API: automations acting for one gym, authenticated by a token per gym
    Route::prefix('agent')->name('agent.')->group(base_path('routes/agent.php'));

    // Membership sign-up REST API, the technical base of server-side widget
    // integrations. Reading needs the public or the
    // secret key (Authorization: Bearer sk_live_…), concluding a contract the
    // secret key. Described in docs/api/specs/signup.yaml.
    Route::prefix('signup')->name('signup.')->middleware('widget')->group(static function (): void {
        Route::get('/plans', [MembershipSignupController::class, 'plans'])->name('plans');
        Route::get('/payment-methods', [MembershipSignupController::class, 'paymentMethods'])->name('payment-methods');
        Route::get('/legal-documents', [MembershipSignupController::class, 'legalDocuments'])->name('legal-documents');
        Route::get('/checkout-summary', [MembershipSignupController::class, 'checkoutSummary'])->name('checkout-summary');
        Route::get('/form-settings', [MembershipSignupController::class, 'formSettings'])->name('form-settings');
        Route::post('/contracts', [MembershipSignupController::class, 'createContract'])
            ->middleware('widget.write')
            ->name('contracts.store');
    });
});

/*
| PWA Routes - Mit separatem Guard
*/
Route::group(['prefix' => 'pwa'], function () {
    Route::prefix('gyms')->group(function () {
        Route::get('/', [GymController::class, 'index']);
        Route::get('{slug}', [GymController::class, 'show']);
        Route::get('{slug}/theme', [GymController::class, 'theme']);
        Route::get('{slug}/manifest', [GymController::class, 'manifest']);
        Route::get('{slug}/related', [GymController::class, 'related']);
    });
    Route::prefix('auth')->group(function () {
        Route::post('send-code', [AuthController::class, 'sendLoginCode']);
        Route::post('verify-code', [AuthController::class, 'verifyCode']);
        Route::post('link-contract-anonymous', [AuthController::class, 'linkContractAnonymous']);
    });
    Route::middleware(['auth:member-pwa', 'abilities:member-pwa'])->prefix('member')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('profile', [MemberController::class, 'profile']);
        Route::get('contract', [MemberController::class, 'contract']);
        Route::get('memberships', [MemberController::class, 'memberships']);
        Route::get('memberships/{membershipId}/addons', [MemberAddonController::class, 'index'])->whereNumber('membershipId');
        Route::get('gyms', [MemberController::class, 'gyms']);
        Route::prefix('checkin')->group(function () {
            Route::get('latest', [CheckInController::class, 'getLatest']);
            Route::post('{id}/end', [CheckInController::class, 'endCheckin'])->where('id', '[0-9]+');

            // Printed check-in station: member scans the counter's static QR
            // code with their own phone. Placed before the {id} route would be
            // ambiguous, so it stays a distinct literal segment.
            Route::post('toggle', [CheckInController::class, 'toggleAtStation']);
        });

        // Auth upgrade routes (require anonymous or full session)
        Route::post('upgrade-session', [AuthController::class, 'upgradeSession']);

        // Routes requiring full session verification
        Route::middleware(['full.session'])->group(function () {
            Route::put('profile', [MemberController::class, 'updateProfile']);
            Route::put('contract', [MemberController::class, 'updateContract']);
            Route::delete('contract', [MemberController::class, 'cancelContract']);
            Route::get('qr-code', [MemberController::class, 'generateQrCode']);

            // Contract withdrawal under § 356a BGB
            Route::post('contract/withdraw', [MemberController::class, 'withdrawContract']);

            Route::post('memberships/{membershipId}/addons', [MemberAddonController::class, 'store'])->whereNumber('membershipId')->middleware('throttle:10,1');
            Route::delete('memberships/{membershipId}/addons/{addonId}', [MemberAddonController::class, 'destroy'])->whereNumber(['membershipId', 'addonId'])->middleware('throttle:10,1');
        });
    });
});

/*
| Scanner Routes
|
| The scanner client (gymportal-qr-scanner) calls `ping`, `verify-membership`
| and `verify-member` (devices/saas.py); solarium terminals additionally poll
| and acknowledge pending redemptions (services/solarium-service.py).
*/
Route::prefix('scanner')->group(function () {
    Route::middleware(['scanner.auth'])->group(function () {
        Route::get('ping', [ScannerController::class, 'ping']);
        Route::get('verify-membership', [ScannerController::class, 'verifyMembership']);
        Route::get('verify-member', [ScannerController::class, 'verifyMember']);
        Route::get('pending-solarium-redemptions', [ScannerController::class, 'pendingSolariumRedemptions']);
        Route::post('pending-solarium-redemptions/{id}/acknowledge', [ScannerController::class, 'acknowledgeSolariumRedemption']);

        // @deprecated No scanner client calls these; the scan is validated
        // on the device itself (qr-scanner-server.py).
        // Route::post('validate', [ScannerController::class, 'validateAccess']);
        // Route::post('test', [ScannerController::class, 'validateAccess']); // Alias
    });
});

// @deprecated Superseded by the scanner routes above.
// Route::prefix('api/v1')->group(function () {
//     Route::post('/access/validate', [MemberAccessController::class, 'validateAccess'])
//         ->middleware('throttle:60,1')
//         ->name('api.access.validate');
// });

/*
| Widget API Routes
*/
// Embedded widget only (public key, X-API-Key; origin checked against the
// allowed domains). Server integrations use the REST API under /api/v1/signup.
Route::group(['prefix' => 'widget', 'middleware' => ['widget.embed']], function () {
    Route::get('/markup/plans', [WidgetController::class, 'getPlansMarkup']);
    Route::get('/markup/form', [WidgetController::class, 'getFormMarkup']);
    Route::get('/markup/checkout', [WidgetController::class, 'getCheckoutMarkup']);
    Route::post('/save-form-data', [WidgetController::class, 'saveFormData']);
    Route::post('/contracts', [WidgetController::class, 'createContract']);
    Route::post('/analytics', [WidgetController::class, 'trackAnalytics']);
    Route::post('/mollie/check-status', [WidgetController::class, 'checkMolliePaymentStatus']);
});
Route::prefix('widget')->group(function () {
    Route::get('/mollie/return/{gym}/{session}', [WidgetController::class, 'handleMollieReturn'])->name('widget.mollie.return');
});

/*
| Guest Routes
*/
Route::group(['prefix' => 'guests'], function () {
    // Public routes
    Route::get('gyms/{slug}', [GuestGymController::class, 'show']);
    Route::prefix('auth')->middleware('throttle:10,1')->group(function () {
        Route::post('register', [GuestAuthController::class, 'register']);
        Route::post('send-code', [GuestAuthController::class, 'sendLoginCode']);
        Route::post('verify-code', [GuestAuthController::class, 'verifyCode']);
    });

    // Authenticated routes; guest tokens only, member PWA tokens are rejected
    Route::middleware(['auth:member-pwa', 'abilities:guest-pwa'])->group(function () {
        Route::post('auth/logout', [GuestAuthController::class, 'logout']);
        Route::get('profile', [GuestProfileController::class, 'show']);
        Route::post('age-verification', [GuestProfileController::class, 'initiateAgeVerification']);
        Route::get('qr-code', [GuestProfileController::class, 'generateQrCode']);
        Route::get('purchases', [GuestProfileController::class, 'purchases']);
        Route::get('entitlements', [GuestProfileController::class, 'entitlements']);

        // Solarium minutes (redeeming requires age verification)
        Route::post('solarium/redeem', [GuestSolariumController::class, 'redeem'])->middleware('age.verified');
        Route::get('solarium/redemption/{id}/status', [GuestSolariumController::class, 'status']);
        Route::delete('solarium/redemption/{id}', [GuestSolariumController::class, 'cancel']);

        // Wallet passes
        Route::get('wallet/apple-pass', [GuestWalletController::class, 'applePass']);
        Route::get('wallet/google-pass', [GuestWalletController::class, 'googlePass']);

        // Shop (solarium minutes are only sold after age verification, see GuestProduct::isAvailableTo)
        Route::get('shop/products', [GuestShopController::class, 'products']);
        Route::get('shop/payment-methods', [GuestShopController::class, 'paymentMethods']);
        Route::post('shop/checkout', [GuestShopController::class, 'checkout']);
        Route::get('shop/payment-status/{paymentId}', [GuestShopController::class, 'paymentStatus']);
    });
});

/**
 * Fallback routes
 */
Route::get('/', function (): void {
    throw new NotFoundHttpException('API resource not found');
});
Route::fallback(function (): void {
    throw new NotFoundHttpException('API resource not found');
});
