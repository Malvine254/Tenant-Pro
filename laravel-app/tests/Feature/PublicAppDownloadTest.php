<?php

namespace Tests\Feature;

use App\Models\AppRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicAppDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_open_app_and_follow_the_public_download_link(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('app-releases/current.apk', 'test apk contents');
        $release = AppRelease::create([
            'platform' => 'ANDROID',
            'version_name' => '1.5.1',
            'version_code' => 8,
            'channel' => 'PRODUCTION',
            'file_path' => 'app-releases/current.apk',
            'file_name' => 'current.apk',
            'file_size' => 17,
            'checksum' => hash('sha256', 'test apk contents'),
            'is_current' => true,
        ]);

        $this->get('/app')->assertOk()
            ->assertSee('Download Android app (APK)')
            ->assertSee('href="'.route('downloads.apk.public').'"', false);

        $this->get(route('downloads.apk.public'))->assertOk()
            ->assertDownload('current.apk');
        $this->assertSame(1, $release->fresh()->download_count);
    }

    public function test_web_app_subpaths_remain_available_to_guests(): void
    {
        $this->get('/app/login')->assertOk()->assertSee('Starmax Tenant Services');
    }

    public function test_guest_can_download_fallback_when_no_release_is_current(): void
    {
        $this->get(route('downloads.apk.public'))->assertOk()
            ->assertDownload('Starmax-Tenant-Services.apk')
            ->assertHeader('Content-Type', 'application/vnd.android.package-archive');
    }
}
