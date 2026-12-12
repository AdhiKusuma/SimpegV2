<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthorizationController;
use App\Http\Controllers\EmployeeController;
use App\Models\Legacy\TbEditPending;
use App\Services\ProfileImageService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProfileImageWebpTest extends TestCase
{
    private string $directory;
    private string $originalPublicPath;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('imagewebp') || ! (gd_info()['WebP Support'] ?? false)) {
            $this->markTestSkipped('GD WebP is required for image encoding tests.');
        }
        $this->directory = sys_get_temp_dir().'/simpeg-profile-test-'.bin2hex(random_bytes(6));
        $this->originalPublicPath = public_path();
        $this->app->usePublicPath($this->directory.'/public');
        config(['uploads.profile_photo.format' => 'webp', 'uploads.profile_photo.max_dimension' => 600, 'uploads.profile_photo.quality' => 78]);
    }

    protected function tearDown(): void
    {
        if (isset($this->originalPublicPath)) { $this->app->usePublicPath($this->originalPublicPath); }
        if (isset($this->directory)) { File::deleteDirectory($this->directory); }
        parent::tearDown();
    }

    public function test_upload_is_reencoded_to_webp_with_bounded_dimensions_and_served_as_an_image(): void
    {
        $input = UploadedFile::fake()->image('portrait.png', 1200, 600);
        $name = app(ProfileImageService::class)->store($input, public_path('uploads/pegawai'), 'portrait');
        $this->assertSame('portrait.webp', $name);
        $info = getimagesize(public_path('uploads/pegawai/'.$name));
        $this->assertSame('image/webp', $info['mime']);
        $this->assertSame([600, 300], [$info[0], $info[1]]);
        $this->assertGreaterThan(0, filesize(public_path('uploads/pegawai/'.$name)));
        $this->assertFileExists($input->getRealPath());
        $response = app(EmployeeController::class)->photo($name);
        $this->assertSame(public_path('uploads/pegawai/'.$name), $response->getFile()->getPathname());
        $this->assertSame($response->getFile()->getPathname(), app(EmployeeController::class)->photo('portrait')->getFile()->getPathname());
    }

    public function test_webp_input_is_supported_and_small_photos_are_not_upscaled(): void
    {
        $canvas = imagecreatetruecolor(120, 80);
        ob_start();
        imagewebp($canvas, null, 80);
        $bytes = ob_get_clean();
        unset($canvas);
        $name = app(ProfileImageService::class)->store(UploadedFile::fake()->createWithContent('photo.webp', $bytes), $this->directory, 'small');
        $info = getimagesize($this->directory.'/'.$name);
        $this->assertSame([120, 80], [$info[0], $info[1]]);
        $this->assertSame('image/webp', $info['mime']);
    }

    public function test_jpeg_compatibility_mode_and_legacy_photo_serving_remain_available(): void
    {
        config(['uploads.profile_photo.format' => 'jpeg']);
        $name = app(ProfileImageService::class)->store(UploadedFile::fake()->image('old.png', 200, 100), public_path('uploads/pegawai'), 'legacy');
        $this->assertSame('legacy.jpg', $name);
        $this->assertSame('image/jpeg', getimagesize(public_path('uploads/pegawai/'.$name))['mime']);
        $this->assertFileExists(app(EmployeeController::class)->photo($name)->getFile()->getPathname());
    }

    public function test_invalid_photo_is_rejected_without_writing_an_output(): void
    {
        try {
            app(ProfileImageService::class)->store(UploadedFile::fake()->createWithContent('bad.png', 'not an image'), $this->directory, 'bad');
            $this->fail('Invalid image must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('foto', $exception->errors());
            $this->assertDirectoryDoesNotExist($this->directory);
        }
    }

    public function test_approval_copies_pending_webp_and_preserves_old_photo_until_approval(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Storage::fake('local');
        Schema::create('tb_pegawai', function (Blueprint $table): void {
            $table->string('id_peg')->primary(); $table->string('foto')->nullable();
            $table->timestamp('updated_at')->nullable(); $table->string('updated_by')->nullable();
        });
        DB::table('tb_pegawai')->insert(['id_peg' => 'TEST-001', 'foto' => 'old.jpg']);
        $pendingName = app(ProfileImageService::class)->store(UploadedFile::fake()->image('new.png', 200, 100), Storage::disk('local')->path('pending-profile-photos'), 'pending');
        $this->assertSame('old.jpg', DB::table('tb_pegawai')->value('foto'));
        $pending = new TbEditPending(['id_peg' => 'TEST-001']);
        (new \ReflectionMethod(AuthorizationController::class, 'applyBiodata'))->invoke(app(AuthorizationController::class), $pending, ['foto_pending' => $pendingName], 'test-admin');
        $savedName = DB::table('tb_pegawai')->value('foto');
        $this->assertStringEndsWith('.webp', $savedName);
        $this->assertSame('image/webp', getimagesize(public_path('uploads/pegawai/'.$savedName))['mime']);
        $this->assertSame('test-admin', DB::table('tb_pegawai')->value('updated_by'));
        $this->assertSame(hash_file('sha256', Storage::disk('local')->path('pending-profile-photos/'.$pendingName)), hash_file('sha256', public_path('uploads/pegawai/'.$savedName)));
    }
}
