<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PruneImportPreviewsTest extends TestCase
{
    public function test_cleanup_is_dry_run_by_default_and_only_deletes_expired_generated_preview_files(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $expired = 'employee-import-previews/'.Str::uuid().'.xlsx';
        $recent = 'employee-import-previews/'.Str::uuid().'.xlsx';
        $permanent = 'data-diri/'.Str::uuid().'.xlsx';
        $unrecognised = 'employee-import-previews/manual-backup.xlsx';
        $nested = 'employee-import-previews/archive/'.Str::uuid().'.xlsx';
        foreach ([$expired, $recent, $permanent, $unrecognised, $nested] as $path) {
            $disk->put($path, 'fixture');
            touch($disk->path($path), now()->subDays(2)->timestamp);
        }
        touch($disk->path($recent), now()->subHours(2)->timestamp);
        clearstatcache();
        $this->artisan('imports:prune-previews')->expectsOutputToContain('Dry-run')->assertSuccessful();
        $disk->assertExists($expired);
        $this->artisan('imports:prune-previews', ['--execute' => true, '--hours' => 1])->assertSuccessful();
        $disk->assertMissing($expired);
        foreach ([$recent, $permanent, $unrecognised, $nested] as $path) { $disk->assertExists($path); }
    }

    public function test_cleanup_is_bounded_and_does_not_require_any_preview_directories_to_exist(): void
    {
        Storage::fake('local');
        $this->artisan('imports:prune-previews', ['--execute' => true])->assertSuccessful();
        $disk = Storage::disk('local');
        foreach (range(1, 3) as $i) {
            $path = 'jabatan-import-previews/'.Str::uuid().'.xlsx';
            $disk->put($path, 'fixture');
            touch($disk->path($path), now()->subDays(2)->timestamp);
        }
        clearstatcache();
        $this->artisan('imports:prune-previews', ['--execute' => true, '--batch' => 2])->assertSuccessful();
        $this->assertCount(1, $disk->files('jabatan-import-previews'));
    }
}
