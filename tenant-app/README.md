# Starmax Tenant Services — Android App

Kotlin + MVVM tenant-facing mobile app for managing invoices and M-Pesa payments.

> 📱 **For End Users**: See [INSTALLATION_GUIDE.md](./INSTALLATION_GUIDE.md) for step-by-step download and setup instructions.

## Features

| Screen | Description |
|--------|-------------|
| **Login** | Sign in with email and password |
| **My Invoices** | List of all invoices for the authenticated tenant (pull-to-refresh) |
| **Pay via M-Pesa** | Triggers STK Push; optionally enter a partial amount |
| **Payment History** | Per-invoice payment records with M-Pesa receipt numbers |
| **Maintenance** | Submit requests, review activity, and add or view private photos when online |
| **Inspections** | Review move-in and move-out records, photos and meter readings; accept or dispute a record |

Maintenance requests can be queued offline. Once a queued request has synced, open
its activity screen to add photos; photo uploads and inspection responses require
an internet connection. Inspection responses cannot be changed in the app after
submission. Deploy the corresponding Laravel backend changes and run `php artisan migrate`
before using these workflows.

## Architecture

```
data/
  api/          — Retrofit ApiService + AuthInterceptor
  model/        — Kotlin data classes matching the Laravel API response shapes
  repository/   — AuthRepository, InvoiceRepository, PaymentRepository
di/             — Hilt NetworkModule
ui/
  auth/         — LoginFragment + ViewModels
  invoices/     — InvoicesFragment, InvoiceAdapter + ViewModel
  payment/      — PaymentFragment + ViewModel
  history/      — PaymentHistoryFragment, PaymentHistoryAdapter + ViewModel
utils/          — DataStoreManager, Resource<T>, Extension functions
```

**Stack**: Kotlin · MVVM · Hilt · Retrofit · OkHttp · Coroutines/Flow · Navigation Component · DataStore · Material 3

## Setup

### 1. Configure Backend IP Address (Automatic)

The app reads the backend server URL from `local.properties` at build time. When your IP address changes, run the helper before rebuilding the app:

**Windows (PowerShell):**
```powershell
.\update-backend-ip.ps1
```

**macOS/Linux:**
```bash
chmod +x update-backend-ip.sh
./update-backend-ip.sh
```

This will:
- ✅ Automatically detect your computer's network IP
- ✅ Update `local.properties` with the correct IP
  - ✅ Configure the app to connect to `http://YOUR_IP:8000/api/`

Because the API URL is compiled into `BuildConfig.BASE_URL`, rebuild and reinstall the app after this helper changes `local.properties`.

To update the URL and install the debug app in one step:

```powershell
.\update-backend-ip.ps1 -Install
```

For a physical device explicitly:

```powershell
.\update-backend-ip.ps1 -Target device -Install
```

**Manual Configuration (Alternative):**

Edit `local.properties` and set:
```properties
backend.host=192.168.0.104  # Your computer's IP
backend.port=8000
```

**For Android Emulator:**
```properties
backend.host=10.0.2.2
backend.port=8000
```

### 2. Open in Android Studio

```
File → Open → select the tenant-app/ folder
```

Android Studio will sync Gradle automatically.

### 3. Sync & Build

After updating the IP:
1. **File** → **Sync Project with Gradle Files**
2. **Build** → **Clean Project**
3. **Build** → **Rebuild Project**

### 4. Run

Click **Run ▶** or use:

```bash
./gradlew :app:installDebug
```

### 4. M-Pesa Sandbox

The backend uses Daraja STK Push. For local testing make sure:
- Your `.env` has valid `MPESA_CONSUMER_KEY`, `MPESA_CONSUMER_SECRET`, `MPESA_PASSKEY`, and `MPESA_SHORTCODE`  
- `MPESA_ENV=sandbox` for sandbox
- The Laravel API is reachable from the device / emulator on port 8000

## Sample login credentials

Use these seeded credentials for testing:

- Tenant: `tenant@example.com` / `Tenant@1234`
- Admin: `admin@example.com` / `Admin@1234`
- Landlord: `landlord@example.com` / `Pass@1234`

## Build variants

| Variant | BASE_URL |
|---------|----------|
  | `debug` | `http://192.168.0.104:8000/api/` |
| `release` | Update in `build.gradle.kts` to your production URL |
