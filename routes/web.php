<?php

use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\Web\AccessControlController;
use App\Http\Controllers\Web\AddonController;
use App\Http\Controllers\Web\BillingController;
use App\Http\Controllers\Web\BlocklistController;
use App\Http\Controllers\Web\CollectionRunController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\DataTransferController;
use App\Http\Controllers\Web\FinancesController;
use App\Http\Controllers\Web\GymController;
use App\Http\Controllers\Web\GymInvitationController;
use App\Http\Controllers\Web\MemberAccessController;
use App\Http\Controllers\Web\MemberCollectionController;
use App\Http\Controllers\Web\MemberController;
use App\Http\Controllers\Web\MemberDocumentController;
use App\Http\Controllers\Web\MemberExportController;
use App\Http\Controllers\Web\MemberNfcTagController;
use App\Http\Controllers\Web\MemberPaymentController;
use App\Http\Controllers\Web\MemberQuickSearchController;
use App\Http\Controllers\Web\MembershipController;
use App\Http\Controllers\Web\MembershipPlanController;
use App\Http\Controllers\Web\NotificationController;
use App\Http\Controllers\Web\PaymentController;
use App\Http\Controllers\Web\PaymentMethodController;
use App\Http\Controllers\Web\PaymentReturnController;
use App\Http\Controllers\Web\ProfileController;
use App\Http\Controllers\Web\SavedFilterController;
use App\Http\Controllers\Web\SettingController;
use App\Http\Controllers\Web\Settings\EmailTemplateController;
use App\Http\Controllers\Web\Settings\GuestPortalController;
use App\Http\Controllers\Web\Settings\InkassoController as InkassoSettingsController;
use App\Http\Controllers\Web\Settings\PaymentMethodsController;
use App\Models\MembershipPlan;
use App\Rules\WidgetOrigin;
use App\Services\WidgetOriginService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
| Web Routes
*/

// Public routes
Route::get('/', function () {
    return redirect('/login');
});

// Payment return route (public, no auth required)
Route::get('/payment/return/{organization}', PaymentReturnController::class)->name('payment.return');

// Team invitation acceptance (public, signed link from the invitation email).
Route::get('/team-invitations/{invitation}/accept', [GymInvitationController::class, 'accept'])
    ->middleware('signed')
    ->name('gym-invitations.accept');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);

    // Password Reset Routes
    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLinkEmail'])->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.update');
});

// Blocked user route (accessible without auth)
Route::get('/blocked', [AuthController::class, 'blocked'])->name('blocked');

// Email verification
Route::middleware(['auth', 'blocked.check'])->group(function () {
    Route::get('/email/verify', [AuthController::class, 'showVerifyEmail'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('/email/verification-notification', [AuthController::class, 'resendVerificationEmail'])->middleware('throttle:6,1')->name('verification.send');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
});

// Billing-Routen
Route::middleware(['auth', 'verified', 'blocked.check'])->group(function () {
    // Billing Management
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::post('/billing/subscribe', [BillingController::class, 'subscribeToProfessional'])->name('billing.subscribe');
    Route::post('/billing/cancel', [BillingController::class, 'cancelSubscription'])->name('billing.cancel');
});

// Paddle Webhook (ohne Auth-Middleware, aber mit IP-Adresse)
Route::post('/billing/webhook/paddle', [BillingController::class, 'paddleWebhook'])->name('billing.webhook')->middleware('paddleIp');

// Protected routes
Route::middleware(['auth:web', 'verified', 'subscription', 'blocked.check'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/members/search', [MemberController::class, 'search'])->name('members.search');
    Route::get('/members/quick-search', MemberQuickSearchController::class)->name('members.quick-search');
    Route::post('/members/export', MemberExportController::class)->name('members.export');
    Route::post('/saved-filters', [SavedFilterController::class, 'store'])->name('saved-filters.store');
    Route::put('/saved-filters/{savedFilter}', [SavedFilterController::class, 'update'])->name('saved-filters.update');
    Route::delete('/saved-filters/{savedFilter}', [SavedFilterController::class, 'destroy'])->middleware('can:delete,savedFilter')->name('saved-filters.destroy');
    Route::post('/members/check-email', [MemberController::class, 'checkEmail'])->name('members.check-email');
    Route::post('/members/check-member-number', [MemberController::class, 'checkMemberNumber'])->name('members.check-member-number');
    Route::resource('members', MemberController::class)->except('edit');
    Route::put('/members/{member}/update-status', [MemberController::class, 'updateStatus'])->name('members.update-status');
    Route::post('/members/{member}/send-welcome', [MemberController::class, 'sendWelcome'])->name('members.send-welcome');
    Route::post('/members/{member}/toggle-age-verification', [MemberController::class, 'toggleAgeVerification'])->name('members.toggle-age-verification');
    Route::post('/members/{member}/toggle-guest-access', [MemberController::class, 'toggleGuestAccess'])->name('members.toggle-guest-access');
    Route::post('/members/{member}/toggle-checkin', [MemberController::class, 'toggleCheckin'])->name('members.toggle-checkin');
    Route::get('/members/{member}/check-ins', [MemberController::class, 'checkIns'])->name('members.check-ins');
    Route::post('/members/{member}/memberships', [MemberController::class, 'storeMembership'])->name('members.memberships.store');
    Route::post('/members/{member}/memberships/free-period', [MembershipController::class, 'storeFreePeriod'])->name('members.memberships.store-free-period');
    Route::prefix('members/{member}/memberships/{membership}')->scopeBindings()->group(function () {
        Route::put('/activate', [MembershipController::class, 'activate'])->name('members.memberships.activate');
        Route::put('/pause', [MembershipController::class, 'pause'])->name('members.memberships.pause');
        Route::put('/resume', [MembershipController::class, 'resume'])->name('members.memberships.resume');
        Route::put('/cancel', [MembershipController::class, 'cancel'])->name('members.memberships.cancel');
        Route::put('/revoke-cancellation', [MembershipController::class, 'revokeCancellation'])->name('members.memberships.revoke-cancellation');
        Route::put('/abort', [MembershipController::class, 'abort'])->name('members.memberships.abort');
        Route::put('/withdraw', [MembershipController::class, 'withdraw'])->name('members.memberships.withdraw');
        Route::put('/force-status', [MembershipController::class, 'forceStatus'])->name('members.memberships.force-status');
        Route::delete('/', [MembershipController::class, 'destroy'])->name('members.memberships.destroy');
        Route::post('/addons', [MembershipController::class, 'storeMembershipAddon'])->name('members.memberships.addons.store');
        Route::put('/addons/{addon}/toggle-completion', [MembershipController::class, 'toggleAddonCompletion'])->name('members.memberships.addons.toggle-completion');
        Route::put('/addons/{addon}/toggle-cancellation', [MembershipController::class, 'toggleAddonCancellation'])->name('members.memberships.addons.toggle-cancellation');
    });
    Route::prefix('members/{member}/payment-methods')->name('members.payment-methods.')->scopeBindings()->group(function () {
        Route::post('/', [PaymentMethodController::class, 'store'])->name('store');
        Route::put('/{paymentMethod}', [PaymentMethodController::class, 'update'])->name('update');
        Route::put('/{paymentMethod}/set-default', [PaymentMethodController::class, 'setAsDefault'])->name('set-default');
        Route::put('/{paymentMethod}/deactivate', [PaymentMethodController::class, 'deactivate'])->name('deactivate');
        // Neue SEPA-Mandat Routen
        Route::put('/{paymentMethod}/mark-signed', [PaymentMethodController::class, 'markSepaMandateAsSigned'])->name('mark-signed');
        Route::put('/{paymentMethod}/activate-mandate', [PaymentMethodController::class, 'activateSepaMandate'])->name('activate-mandate');
        Route::put('/{paymentMethod}/sync-mollie-mandate', [PaymentMethodController::class, 'syncMollieMandate'])->name('sync-mollie-mandate');
        Route::get('/{paymentMethod}/mollie-iban', [PaymentMethodController::class, 'mollieIban'])->name('mollie-iban');
        Route::get('/{paymentMethod}/mollie-iban/reveal', [PaymentMethodController::class, 'revealMollieIban'])->name('mollie-iban.reveal')->middleware('throttle:20,1');
        Route::delete('/{paymentMethod}', [PaymentMethodController::class, 'destroy'])->name('destroy');
    });
    Route::prefix('members/{member}/payments')->name('members.payments.')->scopeBindings()->group(function () {
        Route::post('/', [MemberPaymentController::class, 'store'])->name('store');
        Route::post('/{payment}/execute', [MemberPaymentController::class, 'execute'])->name('execute');
        Route::post('/execute-batch', [MemberPaymentController::class, 'executeBatch'])->name('execute-batch');
        Route::get('/{payment}/invoice', [MemberPaymentController::class, 'invoice'])->name('invoice');
    });
    Route::prefix('members/{member}/documents')->name('members.documents.')->scopeBindings()->group(function () {
        Route::get('/', [MemberDocumentController::class, 'index'])->name('index');
        Route::get('/{membership}/download', [MemberDocumentController::class, 'download'])->name('download');
        Route::post('/{membership}/generate', [MemberDocumentController::class, 'generateContract'])->name('generate');
    });
    Route::prefix('members/{member}/access')->name('members.access.')->scopeBindings()->group(function () {
        Route::put('/', [MemberAccessController::class, 'update'])->name('update');
        Route::post('/invalidate-qr', [MemberAccessController::class, 'invalidateQr'])->name('invalidate-qr');
        Route::post('/send-app-link', [MemberAccessController::class, 'sendAppLink'])->name('send-app-link');
        Route::post('/static-login-code', [MemberAccessController::class, 'setStaticLoginCode'])->name('static-login-code.store');
        Route::delete('/static-login-code', [MemberAccessController::class, 'removeStaticLoginCode'])->name('static-login-code.destroy');
        Route::delete('/guest-pass', [MemberAccessController::class, 'revokeGuestPass'])->name('guest-pass.destroy');
        Route::put('/aggregator', [MemberAccessController::class, 'updateAggregator'])->name('aggregator.update');
        Route::delete('/aggregator', [MemberAccessController::class, 'removeAggregator'])->name('aggregator.destroy');
        Route::get('/logs', [MemberAccessController::class, 'logs'])->name('logs');
        Route::post('/consume-credit', [MemberAccessController::class, 'consumeCredit'])->name('consume-credit');
        Route::delete('/devices/{device}', [MemberAccessController::class, 'removeDevice'])->name('remove-device');
        Route::post('/nfc-tags', [MemberNfcTagController::class, 'store'])->name('nfc-tags.store');
        Route::delete('/nfc-tags/{nfcTag}', [MemberNfcTagController::class, 'destroy'])->name('nfc-tags.destroy');
    });
    // Registered before the contracts group so "addons" is not captured by the
    // contracts "/{membershipPlan}" wildcard route.
    Route::prefix('contracts/addons')->name('contracts.addons.')->group(function () {
        Route::get('/', [AddonController::class, 'index'])->name('index');
        Route::get('/create', [AddonController::class, 'create'])->name('create');
        Route::post('/', [AddonController::class, 'store'])->name('store');
        Route::get('/{addon}/edit', [AddonController::class, 'edit'])->name('edit');
        Route::put('/{addon}', [AddonController::class, 'update'])->name('update');
        Route::delete('/{addon}', [AddonController::class, 'destroy'])->name('destroy');
    });
    Route::prefix('contracts')->name('contracts.')->group(function () {
        Route::get('/', [MembershipPlanController::class, 'index'])->name('index');
        Route::get('/create', [MembershipPlanController::class, 'create'])->name('create');
        Route::post('/', [MembershipPlanController::class, 'store'])->name('store');
        Route::get('/{membershipPlan}', [MembershipPlanController::class, 'show'])->name('show');
        Route::get('/{membershipPlan}/edit', [MembershipPlanController::class, 'edit'])->name('edit');
        Route::put('/{membershipPlan}', [MembershipPlanController::class, 'update'])->name('update');
        Route::delete('/{membershipPlan}', [MembershipPlanController::class, 'destroy'])->name('destroy');
        Route::get('/{membershipPlan}/check-deletion', [MembershipPlanController::class, 'checkDeletion'])->name('check-deletion');
        Route::put('/{membershipPlan}/locations', [MembershipPlanController::class, 'updateLocations'])->name('locations.update');
    });
    Route::get('/finances', [FinancesController::class, 'index'])->name('finances.index');
    Route::post('/finances/export', [FinancesController::class, 'export'])->name('finances.export');

    // Dunning and debt collection runs ("Mahn- & Inkassoläufe")
    Route::prefix('finances/inkasso')->name('finances.inkasso.')->group(function () {
        Route::get('/', [CollectionRunController::class, 'index'])->name('index');
        Route::post('/', [CollectionRunController::class, 'store'])->name('store');
        Route::get('/{run}', [CollectionRunController::class, 'show'])->name('show');
        Route::get('/{run}/export', [CollectionRunController::class, 'export'])->name('export');
        Route::delete('/{run}', [CollectionRunController::class, 'undo'])->name('undo');
    });

    // Collection cases per member
    Route::prefix('members/{member}/inkasso')->name('members.inkasso.')->group(function () {
        Route::get('/', [MemberCollectionController::class, 'show'])->name('show');
        Route::post('/handover', [MemberCollectionController::class, 'handover'])->name('handover');
    });
    Route::prefix('inkasso/cases/{case}')->name('inkasso.cases.')->group(function () {
        Route::post('/payments', [MemberCollectionController::class, 'bookPayment'])->name('payments.store');
        Route::post('/close', [MemberCollectionController::class, 'close'])->name('close');
        Route::post('/cancel', [MemberCollectionController::class, 'cancel'])->name('cancel');
        Route::put('/reference', [MemberCollectionController::class, 'updateReference'])->name('reference.update');
    });
    Route::prefix('payments')->name('payments.')->group(function () {
        Route::get('/{payment}', [PaymentController::class, 'show'])->name('show');
        Route::patch('/{payment}/mark-paid', [PaymentController::class, 'markAsPaid'])->name('mark-paid');
        Route::patch('/{payment}/mark-failed', [PaymentController::class, 'markAsFailed'])->name('mark-failed');
        Route::delete('/{payment}/cancel', [PaymentController::class, 'cancel'])->name('cancel');
        Route::post('/{payment}/refund', [PaymentController::class, 'refund'])->name('refund');
        Route::post('/{payment}/create-payment-link', [PaymentController::class, 'createPaymentLink'])->name('create-payment-link');
        Route::patch('/{payment}/notes', [PaymentController::class, 'updateNotes'])->name('update-notes');
        Route::patch('/{payment}/execution-date', [PaymentController::class, 'updateExecutionDate'])->name('update-execution-date');
    });
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');

    // Access Control / Scanner Management
    Route::prefix('access-control')->name('access-control.')->group(function () {
        Route::get('/', [AccessControlController::class, 'index'])->name('index');
        Route::get('/logs', [AccessControlController::class, 'logs'])->name('logs');
        Route::get('/statistics', [AccessControlController::class, 'statistics'])->name('statistics');

        // Scanner CRUD
        Route::post('/scanners', [AccessControlController::class, 'storeScanner'])->name('scanners.store');
        Route::put('/scanners/{scanner}', [AccessControlController::class, 'updateScanner'])->name('scanners.update');
        Route::delete('/scanners/{scanner}', [AccessControlController::class, 'destroyScanner'])->name('scanners.destroy');
        Route::post('/scanners/{scanner}/toggle', [AccessControlController::class, 'toggleScanner'])->name('scanners.toggle');
        Route::post('/scanners/{scanner}/regenerate-token', [AccessControlController::class, 'regenerateToken'])->name('scanners.regenerate-token');
        Route::get('/scanners/{scanner}/download-config', [AccessControlController::class, 'downloadConfig'])->name('scanners.download-config');

        // Gym Secret Key
        Route::post('/regenerate-secret-key', [AccessControlController::class, 'regenerateSecretKey'])->name('regenerate-secret-key');

        // Rolling QR-Code Settings
        Route::put('/rolling-qr-settings', [AccessControlController::class, 'updateRollingQrSettings'])->name('rolling-qr-settings.update');

        // Standortübergreifender Check-in
        Route::put('/cross-location', [AccessControlController::class, 'updateCrossLocation'])->name('cross-location.update');

        // Check-in-Aufsteller (gedruckter QR-Code, Scan per Mitglieder-Smartphone)
        Route::put('/checkin-station', [AccessControlController::class, 'updateCheckinStation'])->name('checkin-station.update');
        Route::post('/checkin-station/regenerate', [AccessControlController::class, 'regenerateCheckinStationToken'])->name('checkin-station.regenerate');

        // Google Sheet Integration
        Route::post('/google-sheet-settings', [AccessControlController::class, 'updateGoogleSheetSettings'])->name('google-sheet-settings.update');
        Route::delete('/google-sheet-settings', [AccessControlController::class, 'removeGoogleSheetSettings'])->name('google-sheet-settings.destroy');
        Route::post('/google-sheet-settings/test', [AccessControlController::class, 'testGoogleSheetSync'])->name('google-sheet-settings.test');

        // be-in (third-party access pods, replaces the member QR code)
        Route::put('/be-in-settings', [AccessControlController::class, 'updateBeInSettings'])->name('be-in-settings.update');
        Route::delete('/be-in-settings', [AccessControlController::class, 'removeBeInSettings'])->name('be-in-settings.destroy');
        Route::post('/be-in-settings/locations', [AccessControlController::class, 'beInLocations'])->name('be-in-settings.locations');
    });

    // Sperrliste / Betrugsprävention
    Route::prefix('blocklist')->name('blocklist.')->group(function () {
        Route::get('/', [BlocklistController::class, 'index'])->name('index');
        Route::post('/manual', [BlocklistController::class, 'storeManual'])->name('store-manual');
        Route::post('/member/{member}/block', [BlocklistController::class, 'blockMember'])->name('block-member');
        Route::post('/{entry}/unblock', [BlocklistController::class, 'unblock'])->name('unblock');
    });

    // Data Transfer (Import/Export)
    Route::prefix('data-transfer')->name('data-transfer.')->group(function () {
        Route::get('/', [DataTransferController::class, 'index'])->name('index');
        Route::get('/export', [DataTransferController::class, 'export'])->name('export');
        Route::post('/validate', [DataTransferController::class, 'validateImport'])->name('validate');
        Route::post('/import', [DataTransferController::class, 'import'])->name('import');
        Route::post('/validate-csv', [DataTransferController::class, 'validateCsvImport'])->name('validate-csv');
        Route::post('/import-csv', [DataTransferController::class, 'importCsv'])->name('import-csv');
        Route::post('/upload-archive-chunk', [DataTransferController::class, 'uploadArchiveChunk'])->name('upload-archive-chunk');
        Route::post('/validate-archive', [DataTransferController::class, 'validateArchiveImport'])->name('validate-archive');
        Route::post('/import-archive', [DataTransferController::class, 'importArchive'])->name('import-archive');
    });

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingController::class, 'index'])->name('index');
        Route::put('/gym/{gym}', [SettingController::class, 'updateGym'])->name('gym.update');
        Route::put('/gym/{gym}/symbol', [SettingController::class, 'updateGymSymbol'])->name('gym.symbol.update');
        Route::post('/gym/logo/upload', [SettingController::class, 'uploadLogo'])->name('gym.logo.upload');
        Route::delete('/gym/logo/delete', [SettingController::class, 'deleteLogo'])->name('gym.logo.delete');
        Route::put('/gym-users/{gymUser}', [SettingController::class, 'updateGymUser'])->name('gym-users.update');
        Route::put('/gym-users/{gymUser}/name', [SettingController::class, 'updateGymUserName'])->name('gym-users.update-name');
        Route::delete('/gym-users/{gymUser}', [SettingController::class, 'destroyGymUser'])->name('gym-users.destroy');
        // Team invitations (pending invites for the current gym)
        Route::post('/gym-invitations', [GymInvitationController::class, 'store'])->name('gym-invitations.store');
        Route::post('/gym-invitations/{invitation}/resend', [GymInvitationController::class, 'resend'])->name('gym-invitations.resend');
        Route::delete('/gym-invitations/{invitation}', [GymInvitationController::class, 'destroy'])->name('gym-invitations.destroy');
        // Legal URLs
        Route::get('/legal-urls', [SettingController::class, 'getLegalUrls'])->name('legal-urls.index');
        Route::post('/legal-urls', [SettingController::class, 'storeLegalUrl'])->name('legal-urls.store');
        Route::delete('/legal-urls/{legalUrl}', [SettingController::class, 'destroyLegalUrl'])->name('legal-urls.destroy');
        // PWA Settings
        Route::put('/pwa/{gym}', [SettingController::class, 'updatePwaSettings'])->name('pwa.update');
        // Guest portal (day passes, visit cards, solarium minutes)
        Route::get('/guest-portal', [GuestPortalController::class, 'index'])->name('guest-portal.index');
        Route::put('/guest-portal', [GuestPortalController::class, 'update'])->name('guest-portal.update');
        Route::post('/guest-portal/products', [GuestPortalController::class, 'storeProduct'])->name('guest-portal.products.store');
        Route::put('/guest-portal/products/{guestProduct}', [GuestPortalController::class, 'updateProduct'])->name('guest-portal.products.update');
        // Contract Settings
        Route::put('/contract-settings', [SettingController::class, 'updateContractSettings'])->name('contract-settings.update');
        Route::post('/contract-template/preview', [SettingController::class, 'previewContractTemplate'])->name('contract-template.preview');
        Route::prefix('payment-methods')->name('payment-methods.')->group(function () {
            Route::get('/', [PaymentMethodsController::class, 'index'])->name('index');
            Route::get('/overview', [PaymentMethodsController::class, 'overview'])->name('overview');
            Route::put('/update', [PaymentMethodsController::class, 'update'])->name('update');
            // Execution dates of the payments (per gym overrides)
            Route::get('/execution-settings', [PaymentMethodsController::class, 'executionSettings'])->name('execution-settings.index');
            Route::put('/execution-settings', [PaymentMethodsController::class, 'updateExecutionSettings'])->name('execution-settings.update');
            Route::delete('/execution-settings', [PaymentMethodsController::class, 'resetExecutionSettings'])->name('execution-settings.reset');
        });
        // Debt collection ("Inkasso") partner configuration
        Route::prefix('inkasso')->name('inkasso.')->group(function () {
            Route::get('/', [InkassoSettingsController::class, 'index'])->name('index');
            Route::put('/', [InkassoSettingsController::class, 'update'])->name('update');
            Route::post('/activate', [InkassoSettingsController::class, 'activate'])->name('activate');
            Route::post('/deactivate', [InkassoSettingsController::class, 'deactivate'])->name('deactivate');
            Route::post('/test-connection', [InkassoSettingsController::class, 'testConnection'])->name('test-connection');
        });
        Route::prefix('mollie')->name('mollie.')->group(function () {
            Route::get('/status', [PaymentMethodsController::class, 'mollieStatus'])->name('status');
            Route::delete('/remove', [PaymentMethodsController::class, 'removeMollieConfig'])->name('remove');
        });
        // Email Templates Routes
        Route::prefix('email-templates')->name('email-templates.')->group(function () {
            // Basic CRUD operations
            Route::get('/', [EmailTemplateController::class, 'index'])->name('index');
            Route::get('/{emailTemplate}', [EmailTemplateController::class, 'show'])->name('show');
            Route::post('/', [EmailTemplateController::class, 'store'])->name('store');
            Route::put('/{emailTemplate}', [EmailTemplateController::class, 'update'])->name('update');
            Route::delete('/{emailTemplate}', [EmailTemplateController::class, 'destroy'])->name('destroy');

            // Additional operations
            Route::post('/{emailTemplate}/duplicate', [EmailTemplateController::class, 'duplicate'])->name('duplicate');
            Route::get('/{emailTemplate}/preview', [EmailTemplateController::class, 'preview'])->name('preview');
            Route::post('/{emailTemplate}/render', [EmailTemplateController::class, 'render'])->name('render');

            // Attachments
            Route::post('/{emailTemplate}/attachments', [EmailTemplateController::class, 'uploadAttachment'])->name('upload-attachment');
            Route::delete('/{emailTemplate}/attachments/{attachment}', [EmailTemplateController::class, 'deleteAttachment'])->name('delete-attachment');

            // Bulk operations
            Route::post('/bulk-update', [EmailTemplateController::class, 'bulkUpdate'])->name('bulk-update');

            // Utility routes
            Route::get('/placeholders/all', [EmailTemplateController::class, 'placeholders'])->name('placeholders');
            Route::get('/type/{type}', [EmailTemplateController::class, 'byType'])->name('by-type');
            Route::get('/type/{type}/default', [EmailTemplateController::class, 'getDefault'])->name('get-default');
        });
    });
    Route::post('/gyms', [GymController::class, 'store'])->name('gyms.store');
    Route::get('/gyms/create', [GymController::class, 'create'])->name('gyms.create');
    Route::delete('/gyms/remove/{gym}', [GymController::class, 'remove'])->name('gyms.remove');
    Route::post('/user/switch-organization', [GymController::class, 'switchOrganization'])->name('user.switch-organization');

    // Profile routes
    Route::prefix('profile')->name('profile.')->group(function () {
        Route::get('/', [ProfileController::class, 'index'])->name('index');
        Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password.update');
        Route::put('/appearance', [ProfileController::class, 'updateAppearance'])->name('appearance.update');
        Route::delete('/', [ProfileController::class, 'destroy'])->name('destroy');
    });
});

// Benutzer-Simulation
Route::middleware(['auth:web', 'basic.auth'])->prefix('admin')->group(function () {
    Route::get('/impersonate', [ImpersonationController::class, 'index'])->name('impersonate.index');
    Route::post('/impersonate/{user}', [ImpersonationController::class, 'impersonate'])->name('impersonate.start');
    Route::delete('/impersonate/stop', [ImpersonationController::class, 'stopImpersonating'])->name('impersonate.stop');
    Route::get('/impersonate/status', [ImpersonationController::class, 'status'])->name('impersonate.status');

    // User management (block / delete)
    Route::post('/users/{user}/block', [AdminUserController::class, 'block'])->name('admin.users.block');
    Route::delete('/users/{user}/block', [AdminUserController::class, 'unblock'])->name('admin.users.unblock');
    Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->name('admin.users.destroy');
});

// Zusätzliche Widget-Admin-Routes für AJAX-Calls
Route::prefix('admin/widget')->name('admin.widget.')->middleware('auth')->group(function () {
    Route::get('/contracts', function () {
        /** @var User $user */
        $user = Auth::user();

        $contracts = MembershipPlan::where('gym_id', $user->current_gym_id)
            ->where('is_active', true)
            ->get(['id', 'name', 'price', 'billing_cycle', 'is_active']);

        return response()->json(['contracts' => $contracts]);
    })->name('contracts');

    Route::put('/update', function (Request $request) {
        /** @var User $user */
        $user = Auth::user();
        $currentGym = $user?->currentGym;

        if (! $currentGym) {
            return response()->json([
                'success' => false,
                'message' => 'Kein Fitnessstudio ausgewählt.',
            ], 400);
        }

        $request->validate([
            'widget_enabled' => 'required|boolean',
            'widget_settings' => 'required|array',
            'widget_settings.colors' => 'required|array',
            'widget_settings.colors.primary' => 'required|string',
            'widget_settings.texts' => 'required|array',
            'widget_settings.texts.title' => 'required|string|max:255',
            'widget_settings.features.min_age' => 'sometimes|integer|min:0|max:120',
            'widget_settings.security' => 'sometimes|array',
            'widget_settings.security.allowed_origins' => 'sometimes|required|array|min:1|max:'.WidgetOriginService::MAX_ORIGINS,
            'widget_settings.security.allowed_origins.*' => ['required', 'string', 'max:255', new WidgetOrigin],
        ], [
            'widget_settings.security.allowed_origins.required' => 'Bitte hinterlegen Sie mindestens eine Domain oder lassen Sie alle Domains zu.',
            'widget_settings.security.allowed_origins.min' => 'Bitte hinterlegen Sie mindestens eine Domain oder lassen Sie alle Domains zu.',
            'widget_settings.security.allowed_origins.max' => 'Sie können höchstens '.WidgetOriginService::MAX_ORIGINS.' Domains hinterlegen.',
        ]);

        $widgetSettings = $request->widget_settings;

        if (isset($widgetSettings['security']['allowed_origins'])) {
            $widgetSettings['security']['allowed_origins'] = app(WidgetOriginService::class)
                ->normalizeList($widgetSettings['security']['allowed_origins']);
        }

        try {
            $currentGym->update([
                'widget_enabled' => $request->widget_enabled,
                'widget_settings' => $widgetSettings,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Einstellungen erfolgreich gespeichert.',
                'gym' => [
                    'id' => $currentGym->id,
                    'name' => $currentGym->name,
                    'api_key' => $currentGym->api_key,
                    'widget_enabled' => $currentGym->widget_enabled,
                    'widget_settings' => $currentGym->widget_settings,
                ],
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Fehler beim Speichern der Einstellungen: '.$e->getMessage(),
            ], 500);
        }
    })->name('update');

    Route::post('/regenerate-api-key', function () {
        /** @var User $user */
        $user = Auth::user();

        try {
            return response()->json([
                'success' => true,
                'api_key' => $user->currentGym->regenerateApiKey(),
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Fehler beim Generieren des API-Keys: '.$e->getMessage(),
            ], 500);
        }
    })->name('regenerate-api-key');

    Route::get('/api-keys', function () {
        /** @var User $user */
        $user = Auth::user();

        try {
            return response()->json([
                'success' => true,
                'public_key' => $user->currentGym->api_key,
                'private_key' => 'sk_live_notimplementedyet',
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Fehler beim Laden der API-Keys: '.$e->getMessage(),
            ], 500);
        }
    })->name('api-keys');
});

Route::prefix('embed')->name('embed.')->group(function () {
    Route::get('gymportal-widget.css', function () {
        $response = response()->file(public_path('css/widget.css'));
        $response->headers->set('Content-Type', 'text/css');
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $response;
    })->name('widget.css')->withoutMiddleware(['web']);

    Route::get('widget.js', function () {
        $response = response()->file(public_path('js/widget.js'));
        $response->headers->set('Content-Type', 'application/javascript');
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $response;
    })->name('widget.js')->withoutMiddleware(['web']);
});

if (App::environment('local', 'development', 'staging')) {
    Route::get('/debug/widget-assets', function () {
        return [
            'js_file_exists' => file_exists(public_path('js/widget.js')),
            'css_file_exists' => file_exists(public_path('css/widget.css')),
            'js_path' => public_path('js/widget.js'),
            'css_path' => public_path('css/widget.css'),
            'js_readable' => is_readable(public_path('js/widget.js')),
            'css_readable' => is_readable(public_path('css/widget.css')),
            'js_size' => file_exists(public_path('js/widget.js')) ? filesize(public_path('js/widget.js')) : 0,
            'css_size' => file_exists(public_path('css/widget.css')) ? filesize(public_path('css/widget.css')) : 0,
            'public_path' => public_path(),
            'laravel_version' => app()->version(),
            'available_routes' => [
                'embed_widget_js' => route('embed.widget.js'),
                'embed_widget_css' => route('embed.widget.css'),
            ],
        ];
    });
}

Route::get('/widget-test', function () {
    return view('widget-test');
});
