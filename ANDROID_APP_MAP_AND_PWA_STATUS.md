# Android App Map and PWA Status (2026-12-02)

Goal: give iOS and web users the same tenant experience as the Android app, with automatic updates.
Decision: build a tenant PWA on Laravel and keep the native Android app.

## 1. Android app map (`tenant-app/app/src/main/java/com/tenantpro/app`)

| Area | Files | Purpose |
|---|---|---|
| `data/api` | `ApiService.kt`, `AuthInterceptor.kt`, `ApiErrorMapper.kt`, `ApiResponseConverterFactory.kt` | Retrofit API contract against `https://app.starmaxltd.com/api/` |
| `data/model` | `AuthModels`, `InvoiceModels`, `PaymentModels`, `TenantFeatureModels`, `AppUpdateInfo` | Request and response shapes |
| `data/repository` | `AuthRepository`, `InvoiceRepository`, `PaymentRepository`, `TenantFeatureRepository` | Business logic and caching |
| `data/local` | Room DAOs, `OfflineActionQueue`, `SafeResponseCache`, `OfflineFileStore` | Offline cache and queued actions |
| `ui/auth` | Login, Register, EmailVerification, Otp, ForgotPassword | Authentication flows |
| `ui/home` | HomeFragment, HomeViewModel | Dashboard |
| `ui/invoices` | InvoicesFragment, InvoiceAdapter | Invoice list and bill groups |
| `ui/payment` | PaymentFragment, PaymentViewModel | STK Push and manual instructions |
| `ui/history` | PaymentHistoryFragment | Payments and receipts |
| `ui/rental` | RentalInfoFragment | Unit, property, gallery, lease PDF |
| `ui/maintenance` | MaintenanceFragment | List and create requests |
| `ui/notifications` | NotificationsFragment | List, mark read, mark all read |
| `ui/queries` | QueriesFragment, QueriesViewModel | Support chat, attachments, AI replies |
| `ui/account` | AccountSettingsFragment | Profile, photo, password, biometric, notification toggles |
| `ui/update` | AppUpdateDialogFragment | Self-update dialog |
| `utils`, `workers` | AppUpdateManager, DeviceNotificationHelper, PdfDownloadHelper, sync workers | APK self-update, push display, PDFs, background sync |
| Root | MainActivity, TenantFirebaseMessagingService | Navigation, deep links, FCM |

## 2. Android feature list

- Email/password login, phone OTP, email OTP, registration, password reset
- Dashboard, invoices (rent, water, electricity), pay by STK Push or manual Paybill/Till instructions
- Payment history with receipts (PDF)
- My Rental with unit gallery and lease PDF, trust score and certificate endpoints
- Maintenance requests (list and create)
- Notifications (list, read, read all)
- Support chat by topic with attachments, heartbeat and typing, AI replies
- Profile, photo upload, change password, settings sync (notifications, email notifications, biometric)
- FCM push with deep links, offline queue and cache, self-update by APK download
- Deep links: `tenantpro://invite`, `tenantpro://open`, `https://app.starmaxltd.com/invite`

## 3. Backend status

Done:
- Every Android feature has an API endpoint (`laravel-app/routes/api.php`, protected by Sanctum and the `mobile.api.key` middleware).
- The default landlord payment channel is now Till, and STK Push uses the store number as `BusinessShortCode` with the Till as `PartyB`.
- C2B validation and confirmation endpoints exist at `/api/payments/c2b/*` (log only, no invoice matching yet).

Not done:
- No web or PWA tenant interface exists. The `/admin/*` portal allows only `SUPER_ADMIN`, `ADMIN` and `LANDLORD` (`EnsureAdminRole`), so tenants cannot use the website.
- No `manifest.webmanifest`, no service worker, no PWA icons or install metadata.
- A browser cannot call the API as-is, because the `mobile.api.key` is a shared secret and cannot be safely embedded in a web page.
- Web push (needed for iOS notifications) is not set up.

## 4. PWA plan

1. Expose the same API routes under a separate `/api/web/*` group (Sanctum token, throttled, no shared mobile key).
2. Serve a Blade shell at `/app` with `manifest.webmanifest`, `sw.js` and icons (reuse `public/images/starmax-app-icon.png`).
3. Build screens in the same dark-navy design as the Android app: login (email, OTP), register, forgot password, home, invoices, pay (STK and manual), payment history, rental, maintenance, notifications, support chat, account settings.
4. Add web push for iOS 16.4+ and Android Chrome after the core screens work.
5. Keep the native Android app and its APK self-update unchanged.

Status: planning complete, no PWA code written yet.
