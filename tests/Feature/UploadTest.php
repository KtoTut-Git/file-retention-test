<?php

namespace Tests\Feature;

use App\Enums\FileAction;
use App\Enums\OperationStatus;
use App\Models\FileOperationLog;
use App\Models\StoredFile;
use App\Rules\AllowedDocument;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Documents;
use Tests\TestCase;

class UploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-23 12:00:00');
    }

    private function upload(UploadedFile $file)
    {
        return $this->postJson(route('files.store'), ['file' => $file]);
    }

    public function test_pdf_is_stored_under_uuid_and_logged_as_done(): void
    {
        $response = $this->upload(Documents::pdf('Annual report.pdf'))->assertCreated();

        $uuid = $response->json('data.uuid');
        $response->assertJsonPath('data.name', 'Annual report.pdf')
            ->assertJsonPath('data.uploaded_at', '2026-12-23T12:00:00+00:00')
            ->assertJsonPath('data.expires_at', '2026-12-24T12:00:00+00:00')
            ->assertJsonPath('data.download_url', route('files.download', $uuid))
            ->assertJsonPath('data.delete_url', route('files.destroy', $uuid));

        Storage::disk('local')->assertExists('uploads/'.$uuid);
        $this->assertDatabaseHas('stored_files', [
            'uuid' => $uuid,
            'original_name' => 'Annual report.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'expires_at' => '2026-12-24 12:00:00',
        ]);
        $this->assertDatabaseHas('file_operation_logs', [
            'file_uuid' => $uuid,
            'action' => FileAction::Upload->value,
            'status_id' => OperationStatus::Done->value,
            'attempt' => 1,
            'uniq_key' => FileOperationLog::uniqKey(FileAction::Upload, $uuid),
        ]);
    }

    public function test_docx_is_accepted_and_stored_with_canonical_mime(): void
    {
        $uuid = $this->upload(Documents::docx())->assertCreated()->json('data.uuid');

        Storage::disk('local')->assertExists('uploads/'.$uuid);
        $this->assertDatabaseHas('stored_files', [
            'uuid' => $uuid,
            'extension' => 'docx',
            'mime_type' => AllowedDocument::DOCX_MIME,
        ]);
    }

    public function test_word_saved_docx_detected_as_octet_stream_is_accepted(): void
    {
        $file = Documents::wordSavedDocx();
        $this->assertSame('application/octet-stream', AllowedDocument::detectMime($file->getRealPath()),
            'Precondition: fileinfo must not recognise this layout, otherwise the test covers nothing.');

        $uuid = $this->upload($file)->assertCreated()->json('data.uuid');

        $this->assertDatabaseHas('stored_files', ['uuid' => $uuid, 'mime_type' => AllowedDocument::DOCX_MIME]);
    }

    public static function rejectedFiles(): array
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        return [
            'text renamed to .pdf' => [fn () => UploadedFile::fake()->createWithContent('fake.pdf', 'just text'), 'does not match the .pdf'],
            'pdf renamed to .docx' => [fn () => Documents::pdf('fake.docx'), 'does not match the .docx'],
            'text renamed to .docx' => [fn () => UploadedFile::fake()->createWithContent('fake.docx', 'just text'), 'does not match the .docx'],
            'png renamed to .docx' => [fn () => UploadedFile::fake()->createWithContent('fake.docx', $png), 'does not match the .docx'],
            'xlsx renamed to .docx' => [fn () => Documents::zip('sheet.docx', [
                '[Content_Types].xml' => '<Types/>', '_rels/.rels' => '<Relationships/>', 'xl/workbook.xml' => '<workbook/>',
            ]), 'does not match the .docx'],
            'zip without word/document.xml' => [fn () => Documents::zip('fake.docx', ['readme.txt' => 'hi']), 'not a valid DOCX'],
            'zip without [Content_Types].xml' => [fn () => Documents::zip('fake.docx', ['readme.txt' => 'hi', 'word/document.xml' => '<w/>']), 'not a valid DOCX'],
            'random bytes renamed to .docx' => [fn () => UploadedFile::fake()->createWithContent('fake.docx', str_repeat("\x00\x01\x02\xff", 64)), 'not a valid DOCX'],
            'wrong extension' => [fn () => Documents::pdf('report.txt'), 'Only PDF and DOCX'],
            'larger than 10 MB' => [fn () => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'), 'larger than 10 MB'],
        ];
    }

    #[DataProvider('rejectedFiles')]
    public function test_invalid_file_is_rejected_without_side_effects(callable $makeFile, string $message): void
    {
        $this->upload($makeFile())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => $message]);

        $this->assertDatabaseCount('stored_files', 0);
        $this->assertDatabaseCount('file_operation_logs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_exactly_10_mb_is_accepted(): void
    {
        $file = UploadedFile::fake()->createWithContent('limit.pdf', Documents::PDF.str_repeat('0', 10 * 1024 * 1024 - strlen(Documents::PDF)));

        $this->upload($file)->assertCreated();
    }

    public function test_disk_write_failure_leaves_error_log_with_details(): void
    {
        Sleep::fake();
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('putFileAs')->times(3)->andReturn(false);
        $disk->shouldReceive('delete')->once();
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->upload(Documents::pdf())->assertStatus(500)->assertJsonPath('message', 'The file could not be saved. Please try again.');

        Sleep::assertSleptTimes(2);
        $this->assertDatabaseCount('stored_files', 0);
        $log = FileOperationLog::sole();
        $this->assertSame(OperationStatus::Error, $log->status_id);
        $this->assertSame(1, $log->attempt);
        $this->assertNull($log->next_attempt_at, 'Uploads are not retried by the scheduler');
        $this->assertStringContainsString('Failed to write file to disk.', $log->details);
    }
}
