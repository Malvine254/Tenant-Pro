<?php

use App\Http\Controllers\Admin\AdminAuditLogController;
use App\Http\Controllers\Admin\AuthAdminController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeploymentToolsController;
use App\Http\Controllers\Admin\InvitationAdminController;
use App\Http\Controllers\Admin\InvoiceAdminController;
use App\Http\Controllers\Admin\LandlordAdminController;
use App\Http\Controllers\Admin\MaintenanceAdminController;
use App\Http\Controllers\Admin\LandlordTeamController;
use App\Http\Controllers\Admin\MpesaSandboxTestController;
use App\Http\Controllers\Admin\NotificationAdminController;
use App\Http\Controllers\Admin\PaymentAdminController;
use App\Http\Controllers\Admin\PropertyAdminController;
use App\Http\Controllers\Admin\PropertyExpenseAdminController;
use App\Http\Controllers\Admin\PropertyInspectionAdminController;
use App\Http\Controllers\Admin\PropertyUnitAdminController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SupportChatAdminController;
use App\Http\Controllers\Admin\TenantAdminController;
use App\Http\Controllers\DownloadsController;
use App\Http\Controllers\InvitationAcceptanceController;
use App\Http\Controllers\InspectionController;
use App\Http\Controllers\MaintenanceRequestController;
use App\Http\Controllers\TenantMarketplace\MarketplaceController;
use App\Http\Controllers\TenantMarketplace\DiscoveryController;
use App\Http\Controllers\TenantMarketplace\ListingReportController;
use App\Http\Controllers\TenantMarketplace\MarketplaceEnquiryController;
use App\Http\Controllers\TenantMarketplace\MarketplaceContactController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/invite', function (Request $request) {
    $code = strtoupper(trim((string) $request->query('code')));
    abort_if($code === '' || ! preg_match('/^[A-Z0-9]+$/', $code), 404);

    $downloadUrl = env('TENANT_APP_DOWNLOAD_URL', rtrim(config('app.url'), '/').'/download/apk');
    $deepLink = 'tenantpro://invite?code='.urlencode($code);

    return view('site.invite-app', [
        'code' => $code,
        'downloadUrl' => $downloadUrl,
        'deepLink' => $deepLink,
    ]);
})->name('tenant.invite.open');

Route::get('/invite/{code}',
    [InvitationAcceptanceController::class, 'show']
)->name('invitation.show');

Route::post('/invite/{code}',
    [InvitationAcceptanceController::class, 'accept']
)->name('invitation.accept');

// Public download endpoint (no auth required)
Route::get('/download/apk', [DownloadsController::class, 'publicDownloadApk'])
    ->name('downloads.apk.public');
Route::get('/download/latest-version', [DownloadsController::class, 'latestVersion'])
    ->name('downloads.apk.latest-version');

// Tenant PWA (installable web app for iOS and browsers). Talks to /api/web/*.
Route::view('/app', 'pwa.app')->name('pwa.app');
Route::view('/app/{path}', 'pwa.app')->where('path', '.*');

// Public tenant marketplace. This remains separate from the corporate site and
// the authenticated operations console under /admin.
Route::get('/', [MarketplaceController::class, 'home'])->name('marketplace.home');
Route::get('/homes', [MarketplaceController::class, 'index'])->name('marketplace.index');
Route::get('/saved-homes', [DiscoveryController::class, 'saved'])->name('marketplace.saved');
Route::get('/neighbourhoods', [DiscoveryController::class, 'neighbourhoods'])->name('marketplace.neighbourhoods');
Route::get('/neighbourhoods/{slug}', [DiscoveryController::class, 'neighbourhood'])->name('marketplace.neighbourhood');
Route::post('/homes/{property}/reports', [ListingReportController::class, 'store'])->middleware('throttle:3,10')->name('marketplace.reports.store');
Route::get('/sitemap.xml', [MarketplaceController::class, 'sitemap'])->name('marketplace.sitemap');
Route::get('/robots.txt', function () {
    return response("User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /invite\nDisallow: /deployment-tools-once\nSitemap: ".route('marketplace.sitemap')."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
});
Route::view('/cookies', 'tenant-marketplace.cookies')->name('marketplace.cookies');
Route::view('/how-it-works', 'tenant-marketplace.how-it-works')->name('marketplace.how-it-works');
Route::view('/rent-safely', 'tenant-marketplace.safety')->name('marketplace.safety');
Route::view('/advertise', 'tenant-marketplace.advertise')->name('marketplace.advertise');
Route::get('/contact', [MarketplaceContactController::class, 'index'])->name('marketplace.contact');
Route::post('/contact', [MarketplaceContactController::class, 'submit'])->middleware('throttle:5,10')->name('marketplace.contact.submit');
Route::get('/homes/{property}', [MarketplaceController::class, 'show'])->name('marketplace.show');
Route::post('/homes/{property}/enquiries', [MarketplaceEnquiryController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('marketplace.enquiries.store');
Route::redirect('/login', '/admin/login')->name('login');
Route::get('/deployment-tools-once', [DeploymentToolsController::class, 'once'])
    ->middleware(['admin.security', 'throttle:10,1'])->name('deployment-tools.once');
Route::post('/deployment-tools-once/run', [DeploymentToolsController::class, 'runOnce'])
    ->middleware(['admin.security', 'throttle:5,1'])->name('deployment-tools.once.run');

// Admin auth routes
Route::prefix('admin')->name('admin.')->middleware('admin.security')->group(function () {
    Route::redirect('/', '/admin/login')->name('home');

    Route::get('/login', [AuthAdminController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthAdminController::class, 'login'])->middleware('throttle:10,1')->name('login.post');
    Route::get('/forgot-password', [AuthAdminController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthAdminController::class, 'sendPasswordResetLink'])->middleware('throttle:3,1')->name('password.email');
    Route::post('/reset-password', [AuthAdminController::class, 'resetPassword'])->name('password.update');
    Route::post('/logout', [AuthAdminController::class, 'logout'])->name('logout');

    // Protected admin routes
    Route::middleware(['auth', 'admin.role:SUPER_ADMIN,ADMIN,LANDLORD', 'admin.audit', 'admin.readiness'])->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::middleware('admin.role:SUPER_ADMIN,ADMIN')->group(function () {
            Route::get('/listing-reports', [ListingReportController::class, 'index'])->name('listing-reports.index');
            Route::patch('/listing-reports/{report}', [ListingReportController::class, 'resolve'])->name('listing-reports.resolve');
            Route::patch('/landlords/{landlord}/status', [LandlordAdminController::class, 'updateStatus'])->name('landlords.status');
            Route::post('/landlords/{landlord}/payments', [LandlordAdminController::class, 'recordPayment'])->name('landlords.payments.record');
            Route::resource('/landlords', LandlordAdminController::class)->only(['index', 'create', 'store', 'edit', 'update']);
        });

        Route::middleware('admin.role:SUPER_ADMIN')->group(function () {
            Route::get('/deployment-tools', [DeploymentToolsController::class, 'index'])->name('deployment-tools.index');
            Route::post('/deployment-tools', [DeploymentToolsController::class, 'run'])->name('deployment-tools.run');
            Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->name('audit-logs.index');
            if (app()->environment(['local', 'testing'])) {
                Route::get('/mpesa-sandbox-test', [MpesaSandboxTestController::class, 'index'])->name('mpesa.sandbox-test.index');
                Route::post('/mpesa-sandbox-test', [MpesaSandboxTestController::class, 'store'])->name('mpesa.sandbox-test.store');
            }
        });

        Route::get('/units', [PropertyUnitAdminController::class, 'index'])->name('units.index');
        Route::get('/properties/{property}/units/create', [PropertyUnitAdminController::class, 'create'])->name('properties.units.create');
        Route::post('/properties/{property}/units', [PropertyUnitAdminController::class, 'store'])->name('properties.units.store');
        Route::get('/properties/{property}/units/{unit}/edit', [PropertyUnitAdminController::class, 'edit'])->name('properties.units.edit');
        Route::put('/properties/{property}/units/{unit}', [PropertyUnitAdminController::class, 'update'])->name('properties.units.update');
        Route::delete('/properties/{property}/units/{unit}', [PropertyUnitAdminController::class, 'destroy'])->name('properties.units.destroy');
        Route::resource('/properties', PropertyAdminController::class);
        Route::get('/tenants/create', [TenantAdminController::class, 'create'])->name('tenants.create');
        Route::post('/tenants', [TenantAdminController::class, 'store'])->name('tenants.store');
        Route::get('/tenants/assign', [TenantAdminController::class, 'assign'])->name('tenants.assign');
        Route::post('/tenants/assign', [TenantAdminController::class, 'assignStore'])->name('tenants.assign.store');
        Route::get('/tenants', [TenantAdminController::class, 'index'])->name('tenants.index');
        Route::get('/tenants/{tenant}', [TenantAdminController::class, 'show'])->name('tenants.show');
        Route::get('/tenants/{tenant}/trust-certificate', [TenantAdminController::class, 'trustCertificate'])->name('tenants.trust-certificate');
        Route::get('/tenants/{tenant}/lease-pdf', [TenantAdminController::class, 'leasePdf'])->name('tenants.lease-pdf');
        Route::patch('/tenants/{tenant}/unassign', [TenantAdminController::class, 'unassign'])->name('tenants.unassign');
        Route::get('/maintenance', [MaintenanceAdminController::class, 'index'])->name('maintenance.index');
        Route::get('/maintenance/{maintenanceRequest}', [MaintenanceAdminController::class, 'show'])->name('maintenance.show');
        Route::get('/maintenance/{maintenanceRequest}/photos/{photo}', [MaintenanceRequestController::class, 'photo'])->name('maintenance.photo');
        Route::patch('/maintenance/{maintenanceRequest}/assign', [MaintenanceAdminController::class, 'assignCaretaker'])->name('maintenance.assign');
        Route::patch('/maintenance/{maintenanceRequest}/status', [MaintenanceAdminController::class, 'updateStatus'])->name('maintenance.status');
        Route::get('/invitations', [InvitationAdminController::class, 'index'])->name('invitations.index');
        Route::post('/invitations/tenants', [InvitationAdminController::class, 'storeTenant'])->name('invitations.tenants.store');
        Route::post('/invitations/landlords', [InvitationAdminController::class, 'storeLandlord'])->name('invitations.landlords.store');
        Route::patch('/invitations/{invitation}', [InvitationAdminController::class, 'update'])->name('invitations.update');
        Route::patch('/invitations/{invitation}/resend', [InvitationAdminController::class, 'resend'])->name('invitations.resend');
        Route::patch('/invitations/{invitation}/cancel', [InvitationAdminController::class, 'cancel'])->name('invitations.cancel');
        Route::get('/invoices', [InvoiceAdminController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/create', [InvoiceAdminController::class, 'create'])->name('invoices.create');
        Route::post('/invoices', [InvoiceAdminController::class, 'store'])->name('invoices.store');
        Route::get('/invoices/{invoice}', [InvoiceAdminController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{invoice}/pdf', [InvoiceAdminController::class, 'pdf'])->name('invoices.pdf');
        Route::post('/invoices/{invoice}/remind', [InvoiceAdminController::class, 'sendReminder'])->name('invoices.remind');
        Route::get('/payments', [PaymentAdminController::class, 'index'])->name('payments.index');
        Route::get('/payments/{payment}/receipt-pdf', [PaymentAdminController::class, 'receiptPdf'])->name('payments.receipt-pdf');
        Route::get('/financials', [PropertyExpenseAdminController::class, 'index'])->name('financials.index');
        Route::post('/expenses', [PropertyExpenseAdminController::class, 'store'])->name('expenses.store');
        Route::delete('/expenses/{expense}', [PropertyExpenseAdminController::class, 'destroy'])->name('expenses.destroy');
        Route::get('/inspections', [PropertyInspectionAdminController::class, 'index'])->name('inspections.index');
        Route::get('/inspections/create', [PropertyInspectionAdminController::class, 'create'])->name('inspections.create');
        Route::post('/inspections', [PropertyInspectionAdminController::class, 'store'])->name('inspections.store');
        Route::get('/inspections/{inspection}', [PropertyInspectionAdminController::class, 'show'])->name('inspections.show');
        Route::get('/inspections/{inspection}/pdf', [PropertyInspectionAdminController::class, 'pdf'])->name('inspections.pdf');
        Route::get('/inspections/{inspection}/photos/{photo}', [InspectionController::class, 'photo'])->name('inspections.photo');
        Route::get('/notifications', [NotificationAdminController::class, 'index'])->name('notifications.index');
        Route::get('/notifications/summary', [NotificationAdminController::class, 'summary'])->name('notifications.summary');
        Route::patch('/notifications/read-all', [NotificationAdminController::class, 'markAllRead'])->name('notifications.read-all');
        Route::patch('/notifications/{notification}/read', [NotificationAdminController::class, 'markRead'])->name('notifications.read');
        Route::get('/chats', [SupportChatAdminController::class, 'index'])->name('chats.index');
        Route::post('/chats/{supportConversation}/reply', [SupportChatAdminController::class, 'reply'])->name('chats.reply');
        Route::patch('/chats/{supportConversation}/toggle', [SupportChatAdminController::class, 'toggle'])->name('chats.toggle');
        Route::post('/chats/{supportConversation}/resume-ai', [SupportChatAdminController::class, 'resumeAi'])->name('chats.resume-ai');
        Route::get('/chats/{supportConversation}/state', [SupportChatAdminController::class, 'state'])->name('chats.state');
        Route::post('/chats/{supportConversation}/typing', [SupportChatAdminController::class, 'typing'])->name('chats.typing');
        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::get('/team', [LandlordTeamController::class, 'index'])->name('team.index');
        Route::post('/team', [LandlordTeamController::class, 'store'])->name('team.store');
        Route::put('/team/{member}', [LandlordTeamController::class, 'update'])->name('team.update');
        Route::post('/team/{member}/setup-link', [LandlordTeamController::class, 'sendSetupLink'])->name('team.setup-link');
        Route::put('/settings/account', [SettingsController::class, 'updateAccount'])->name('settings.account');
        Route::put('/settings/password', [SettingsController::class, 'updatePassword'])->name('settings.password');
        Route::put('/settings/tenant-preferences', [SettingsController::class, 'updateTenantPreferences'])->name('settings.tenant-preferences');
        Route::put('/settings/payment', [SettingsController::class, 'updatePayment'])->name('settings.payment');
        Route::middleware('admin.role:SUPER_ADMIN')->group(function () {
            Route::put('/settings/daraja', [SettingsController::class, 'updateDaraja'])->name('settings.daraja');
            Route::post('/settings/daraja/test', [SettingsController::class, 'testDaraja'])->name('settings.daraja.test');
            Route::put('/settings/maintenance', [SettingsController::class, 'updateMaintenance'])->name('settings.maintenance');
        });
        Route::get('/downloads', [DownloadsController::class, 'index'])->name('downloads.index');
        Route::get('/downloads/apk/download', [DownloadsController::class, 'downloadApk'])
            ->name('downloads.apk.download');
        Route::get('/downloads/releases/{release}/download', [DownloadsController::class, 'downloadRelease'])
            ->name('downloads.release.download');
        Route::middleware('admin.role:SUPER_ADMIN')->group(function () {
            Route::post('/downloads/releases', [DownloadsController::class, 'store'])->name('downloads.releases.store');
            Route::patch('/downloads/releases/{release}/current', [DownloadsController::class, 'makeCurrent'])->name('downloads.releases.current');
            Route::post('/downloads/releases/{release}/notify', [DownloadsController::class, 'notify'])->name('downloads.releases.notify');
            Route::delete('/downloads/releases/{release}', [DownloadsController::class, 'destroy'])->name('downloads.releases.destroy');
        });
    });
});

// Laravel's password-reset notification resolves this conventional route name.
Route::get('/admin/reset-password/{token}', [AuthAdminController::class, 'showResetPassword'])
    ->middleware(['guest', 'admin.security'])
    ->name('password.reset');
