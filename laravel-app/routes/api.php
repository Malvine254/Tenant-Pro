<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\C2bController;
use App\Http\Controllers\DownloadsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InspectionController;
use App\Http\Controllers\MaintenanceRequestController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\SupportConversationController;
use App\Http\Controllers\SupportMessageController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

Route::get('/', fn () => response()->json([
	'status' => 'ok',
	'service' => 'tenantpro-api',
]));

Route::get('/health', fn () => response()->json([
	'status' => 'ok',
	'service' => 'tenantpro-api',
	'mobile_api_key_configured' => (string) config('deployment.mobile_api_key', '') !== '',
	'timestamp' => now()->toISOString(),
]));

Route::get('/app/latest-version', [DownloadsController::class, 'latestVersion']);

// Safaricom cannot provide the mobile API key or a user access token.
Route::post('/payments/mpesa/callback', [PaymentController::class, 'mpesaCallback']);
Route::post('/payments/c2b/validation', [C2bController::class, 'validation']);
Route::post('/payments/c2b/confirmation', [C2bController::class, 'confirmation']);

// Shared by the native app (mobile key) and the PWA (/api/web, no embedded secret).
$tenantApiRoutes = function () {
	// Public auth routes
	Route::post('/auth/register', [AuthController::class, 'register']);
	Route::post('/auth/login', [AuthController::class, 'login']);
	Route::post('/auth/otp/request', [AuthController::class, 'requestPhoneOtp']);
	Route::post('/auth/otp/verify', [AuthController::class, 'verifyPhoneOtp']);
	Route::post('/auth/email-otp/request', [AuthController::class, 'requestEmailOtp']);
	Route::post('/auth/email-otp/verify', [AuthController::class, 'verifyEmailOtp']);
	Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
	Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);

	// Protected routes
		Route::middleware(['auth:sanctum', 'platform.access'])->group(function () {
		Route::get('/auth/me', [AuthController::class, 'me']);
		Route::get('/users/me/profile', [AuthController::class, 'profile']);
		Route::patch('/users/me/profile', [AuthController::class, 'updateProfile']);
		Route::post('/users/me/password', [AuthController::class, 'changePassword']);
		Route::post('/users/me/profile-image', [AuthController::class, 'uploadProfileImage']);
		Route::post('/users/device-token', [AuthController::class, 'saveDeviceToken']);
		Route::get('/push/key', [PushSubscriptionController::class, 'key']);
		Route::post('/push/subscribe', [PushSubscriptionController::class, 'subscribe']);
		Route::post('/push/unsubscribe', [PushSubscriptionController::class, 'unsubscribe']);
		Route::post('/auth/logout', [AuthController::class, 'logout']);
		Route::post('/invitations/accept', [InvitationController::class, 'accept']);
		Route::post('/invitations/claim', [InvitationController::class, 'claim']);
		Route::post('/payments/pay', [PaymentController::class, 'pay']);
		Route::post('/payments/manual-instructions', [PaymentController::class, 'manualInstructions']);
		Route::get('/payments/invoice/{invoice}', [PaymentController::class, 'forInvoice']);
		Route::get('/payments/{payment}/status', [PaymentController::class, 'status']);
		Route::get('/payments/{payment}/receipt-pdf', [PaymentController::class, 'receiptPdf']);
		Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf']);
        Route::get('/inspections', [InspectionController::class, 'index']);
        Route::post('/inspections/{inspection}/response', [InspectionController::class, 'respond']);
        Route::get('/inspections/{inspection}/photos/{photo}', [InspectionController::class, 'photo']);
		Route::get('/users/me/trust-score', function (Request $request) {
			$user = $request->user();
			$score = app(\App\Services\TenantTrustScoreService::class)->calculateScore($user);
			return response()->json($score);
		});
		Route::get('/users/me/trust-certificate', function (Request $request) {
			$user = $request->user();
			$trustData = app(\App\Services\TenantTrustScoreService::class)->calculateScore($user);
			return app(\App\Services\PdfService::class)->generateTrustScoreCertificate($user, $trustData);
		});
		Route::get('/users/me/lease-pdf', function (Request $request) {
			$user = $request->user();
			$propertyId = $request->query('property_id');
			$tenancyQuery = $user->tenancies()->with(['unit.property.landlord']);
			if ($propertyId) {
				$tenancyQuery->whereHas('unit', fn ($u) => $u->where('property_id', $propertyId));
			}
			$activeTenancy = (clone $tenancyQuery)->where('is_active', true)->first() 
				?? $tenancyQuery->latest('move_in_date')->first();
			abort_unless($activeTenancy, 404, 'No active lease agreement found for this property.');
			return app(\App\Services\PdfService::class)->generateLeaseAgreement($activeTenancy);
		});
		Route::post('/support/upload', [SupportMessageController::class, 'upload']);
		Route::post('/support/heartbeat', [SupportMessageController::class, 'heartbeat']);
		Route::post('/support/typing', [SupportMessageController::class, 'typing']);

		Route::apiResource('properties', PropertyController::class);
		Route::apiResource('units', UnitController::class);
		Route::apiResource('tenants', TenantController::class);
		Route::apiResource('invoices', InvoiceController::class);
		Route::apiResource('payments', PaymentController::class)->except(['update']);
		Route::apiResource('maintenance', MaintenanceRequestController::class)
			->parameters(['maintenance' => 'maintenanceRequest']);
		Route::post('/maintenance/{maintenanceRequest}/photos', [MaintenanceRequestController::class, 'uploadPhoto']);
		Route::get('/maintenance/{maintenanceRequest}/photos/{photo}', [MaintenanceRequestController::class, 'photo']);
		Route::apiResource('invitations', InvitationController::class);
		Route::apiResource('support/conversations', SupportConversationController::class)
			->parameters(['conversations' => 'supportConversation']);
		Route::apiResource('support/messages', SupportMessageController::class)
			->parameters(['messages' => 'supportMessage']);

		Route::get('/notifications', [NotificationController::class, 'index']);
		Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
		Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
		Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
		Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);
	});
};

Route::middleware('mobile.api.key')->group($tenantApiRoutes);
Route::prefix('web')->name('web.')->middleware('throttle:120,1')->group($tenantApiRoutes);
