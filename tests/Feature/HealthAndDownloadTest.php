<?php

namespace Tests\Feature;

use App\Models\StoredFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class HealthAndDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_is_ok_when_database_answers(): void
    {
        $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok', 'database' => 'ok']);
    }

    public function test_health_is_503_when_database_is_unreachable(): void
    {
        $default = config('database.default');
        config(['database.connections.unreachable' => array_merge(config("database.connections.{$default}"), ['host' => '127.0.0.1', 'port' => 1])]);
        config(['database.default' => 'unreachable']);

        try {
            $this->getJson('/health')->assertStatus(503)->assertJson(['status' => 'error', 'database' => 'unavailable']);
        } finally {
            config(['database.default' => $default]);
            DB::purge('unreachable');
        }
    }

    public function test_download_returns_file_with_sanitized_name_and_stored_mime(): void
    {
        Storage::fake('local');
        $file = StoredFile::create([
            'uuid' => (string) Str::uuid(),
            'original_name' => '../../Звіт <2026>.docx',
            'extension' => 'docx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'size' => 4,
            'expires_at' => now()->addDay(),
        ]);
        Storage::disk('local')->put($file->path(), 'DOCX');

        $this->get(route('files.download', $file))
            ->assertOk()
            ->assertDownload('Zvit _2026.docx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    }

    public function test_download_returns_404_for_unknown_uuid_or_missing_file(): void
    {
        Storage::fake('local');
        $this->get('/files/'.Str::uuid().'/download')->assertNotFound();

        $file = StoredFile::create([
            'uuid' => (string) Str::uuid(),
            'original_name' => 'gone.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size' => 1,
            'expires_at' => now()->addDay(),
        ]);
        $this->get(route('files.download', $file))->assertNotFound();
    }

    public function test_files_page_lists_uploaded_files(): void
    {
        $file = StoredFile::create([
            'uuid' => (string) Str::uuid(),
            'original_name' => 'listed.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size' => 2048,
            'expires_at' => now()->addDay(),
        ]);

        $this->get(route('files.index'))
            ->assertOk()
            ->assertSee('listed.pdf')
            ->assertSee('2 KB')
            ->assertSee(route('files.destroy', $file), false)
            ->assertSee('title="listed.pdf"', false)
            ->assertSee('PDF &middot; 2 KB', false)
            ->assertSee('<th class="text-end d-none d-md-table-cell">Size</th>', false)
            ->assertSee('<th class="d-none d-md-table-cell">Uploaded</th>', false);
    }

    public function test_files_page_renders_machine_readable_utc_times_with_fallback_text(): void
    {
        Carbon::setTestNow('2026-12-23 13:33:05');
        StoredFile::create([
            'uuid' => (string) Str::uuid(),
            'original_name' => 'timed.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size' => 10,
            'expires_at' => now()->addDay(),
        ]);

        $this->get(route('files.index'))
            ->assertOk()
            ->assertSee('<time class="js-time text-nowrap" datetime="2026-12-23T13:33:05+00:00" title="2026.12.23 13:33:05 UTC">2026.12.23 13:33:05 UTC</time>', false)
            ->assertSee('<time class="js-time text-nowrap" datetime="2026-12-24T13:33:05+00:00" title="2026.12.24 13:33:05 UTC">2026.12.24 13:33:05 UTC</time>', false)
            ->assertSee('data-until="2026-12-24T13:33:05+00:00"', false)
            ->assertDontSee('from now');
    }
}
