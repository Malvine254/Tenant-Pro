# App Downloads

This folder contains the Android APK file for Starmax Tenant Services.

## Updating the APK

When you rebuild the Android app and want to update the download available in the admin panel:

### On Windows:
```powershell
cd tenant-app
./gradlew assembleDebug
```

### On Linux/Mac:
```bash
cd tenant-app
./gradlew assembleDebug
```

`assembleDebug` automatically copies the build output to
`laravel-app/public/downloads/app-debug.apk`. This is a fallback download only
when no database-managed release is current; it does not advertise an update.
The file is tracked by Git, so inspect it before committing. Debug builds may
contain a mobile API key from `local.properties`; do not commit credentials.

To offer an in-app update, upload the APK in the super-admin Downloads page
using its actual version name and code, mark it current, and verify the public
update endpoint. The version code must exceed the installed version, and the
APK must use the same signing certificate as the installed app. Debug APKs use
the local machine's debug key, so another machine's build may not upgrade an
existing installation.

## Why is the APK here?

The Android `build/` folder is ignored by Git (`.gitignore`), so we store the APK in this version-controlled folder instead. This ensures:
- The fallback APK can be deployed alongside the application.
- `/download/apk` serves the current managed release when one exists, otherwise
  it serves this fallback file.
- Visitors can also open `/app` and select **Download Android app (APK)** without
  signing in. The tenant web app remains available on the same page.

## File Size

Keep an eye on the APK size. If it grows too large, consider alternatives like storing it in a cloud storage service (AWS S3, Azure Blob Storage) and linking to it instead.
