# Deploy Starmax Tenant Services on GoDaddy Shared Hosting

## 0. If You Have No Terminal Access
Use the built-in admin page:
- `https://starmaxltd.com/admin/deployment-tools`

From there, you can run:
- Clear all caches
- Rebuild config/routes/views cache
- Create storage symlink
- Run migrations and seeders
- Generate APP_KEY
- Validate vendor folder presence

Set `DEPLOYMENT_TOOL_TOKEN` in `.env` to protect this page.

## 1. Prepare Local Build
1. In `laravel-app`, copy `.env.godaddy.example` to `.env` and set database credentials.
2. Generate key:
   ```bash
   php artisan key:generate
   ```
3. Run migrations + seeders:
   ```bash
   php artisan migrate --force
   php artisan db:seed --force
   ```
4. Optional optimization:
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
5. Build dependencies locally and upload with project:
   ```bash
   composer install --no-dev --optimize-autoloader
   ```

## 2. Upload to GoDaddy (cPanel)
1. Create folder `laravel` in your account root (one level above `public_html`).
2. Upload all files from `laravel-app` into that `laravel` folder.
3. Copy contents of `laravel/public` into `public_html`.
4. Edit `public_html/index.php` paths:
   - `../vendor/autoload.php` -> `../laravel/vendor/autoload.php`
   - `../bootstrap/app.php` -> `../laravel/bootstrap/app.php`
5. Copy `laravel/.env` to `laravel/.env` on server and set production values.
   The app subdomain must use clean public URLs:
   ```dotenv
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://app.starmaxltd.com
   SESSION_DOMAIN=app.starmaxltd.com
   SESSION_SECURE_COOKIE=true
   ```
6. Ensure `laravel/storage` and `laravel/bootstrap/cache` are writable (755/775 depending on host policy).

## 3. Run Database Migrations on Host
Use cPanel Terminal (if available) or SSH:
```bash
cd ~/laravel
php artisan migrate --force
php artisan db:seed --force
```

If terminal is unavailable, run these from `/admin/deployment-tools`.

## 4. Default Admin Login
- Email: `admin@starmaxltd.com`
- Password: `ChangeMe123!`

Change password immediately after first login.

## 5. Verify
- Public site: `https://starmaxltd.com/`
- Admin login: `https://starmaxltd.com/admin/login`
- API auth login: `POST https://starmaxltd.com/api/auth/login`

## 6. Required Scheduler Cron

Subscription expiry enforcement and reminders require Laravel's scheduler. In
cPanel Cron Jobs, add this command to run every minute (replace `USERNAME` and
the PHP path with the values shown by your host):

```cron
* * * * * /usr/local/bin/php /home/USERNAME/laravel/artisan schedule:run > /dev/null 2>&1
```

Verify it from a terminal with:

```bash
cd ~/laravel
php artisan schedule:list
php artisan tenantpro:sync-landlord-subscriptions
```

The synchronization command applies an expiry lock at the exact stored time;
the daily reminder command sends catch-up-safe notices at seven, three, one and
zero days before renewal.

## 7. Important Notes
- Android app can keep using API endpoints under `/api/*`.
- If Sanctum migration is missing, ensure `personal_access_tokens` table exists.
- Keep `APP_DEBUG=false` in production.

## 8. Android API and APK verification pages

Native apps cannot complete a browser JavaScript verification challenge. If the
hosting security layer returns an HTML verification page (even with HTTP 200)
for `/api/*` or `/download/apk`, configure that layer to let these endpoints
reach Laravel without a browser challenge. Keep Laravel authentication,
authorization, rate limits, and other applicable protections enabled. Contact
the hosting/security provider if the responsible setting is not available.

Verify from a network outside the server:

```bash
curl -i https://app.starmaxltd.com/api/app/latest-version
curl -I https://app.starmaxltd.com/download/apk
```

The first response must be JSON, and the second must identify an Android APK,
not `text/html`. A browser verification page must be fixed on the server for
already-installed older app versions; changing the new APK cannot repair them.
