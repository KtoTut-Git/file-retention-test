<?php

namespace Tests\Feature;

use App\Contracts\NotificationPublisher;
use App\Enums\DeletionReason;
use App\Enums\FileAction;
use App\Enums\OperationStatus;
use App\Models\FileOperationLog;
use App\Models\StoredFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakePublisher;
use Tests\TestCase;

class FileSyncEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-23 12:00:00');
        config(['files.delete_grace_seconds' => 120]);
        $this->app->instance(NotificationPublisher::class, new FakePublisher());
    }

    private function storedFile(string $name = 'file.pdf'): StoredFile
    {
        $file = StoredFile::create([
            'uuid' => (string) Str::uuid(),
            'original_name' => $name,
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size' => 2048,
            'expires_at' => now()->addHours(24),
        ]);
        Storage::disk('local')->put($file->path(), '%PDF-1.4');

        return $file;
    }

    private function operation(StoredFile $file, OperationStatus $status): FileOperationLog
    {
        return FileOperationLog::create([
            'batch_id' => (string) Str::uuid(),
            'file_uuid' => $file->uuid,
            'original_name' => $file->original_name,
            'size' => $file->size,
            'action' => FileAction::Delete,
            'reason' => DeletionReason::Manual,
            'status_id' => $status,
            'attempt' => 1,
            'uniq_key' => FileOperationLog::uniqKey(FileAction::Delete, $file->uuid),
        ]);
    }

    public function test_state_reports_active_scheduled_deleting_and_deleted_files(): void
    {
        $active = $this->storedFile('active.pdf');
        $scheduled = $this->storedFile('scheduled.pdf');
        $this->deleteJson(route('files.destroy', $scheduled))->assertStatus(202);
        $deleting = $this->storedFile('deleting.pdf');
        $this->operation($deleting, OperationStatus::InProcess);
        $deleted = $this->storedFile('deleted.pdf');
        $this->operation($deleted, OperationStatus::Done);
        $deleted->delete();
        $unknown = (string) Str::uuid();

        $response = $this->getJson(route('files.state', ['uuids' => [$active->uuid, $scheduled->uuid, $deleting->uuid, $deleted->uuid, $unknown]]))
            ->assertOk()
            ->assertJsonMissingPath('new');

        $this->assertSame([
            $active->uuid => ['state' => 'active', 'delete_at' => null, 'deleted_at' => null],
            $scheduled->uuid => ['state' => 'scheduled', 'delete_at' => '2026-12-23T12:02:00+00:00', 'deleted_at' => null],
            $deleting->uuid => ['state' => 'deleting', 'delete_at' => null, 'deleted_at' => null],
            $deleted->uuid => ['state' => 'deleted', 'delete_at' => null, 'deleted_at' => '2026-12-23T12:00:00+00:00'],
            $unknown => ['state' => 'deleted', 'delete_at' => null, 'deleted_at' => null],
        ], $response->json('files'));
    }

    public function test_state_returns_unknown_newer_files_newest_first_with_the_last_id(): void
    {
        $old = $this->storedFile('old.pdf');
        $known = $this->storedFile('known.pdf');
        $first = $this->storedFile('first-new.pdf');
        $second = $this->storedFile('second-new.pdf');

        $response = $this->getJson(route('files.state', ['uuids' => [$known->uuid], 'after_id' => $old->id]))->assertOk();

        $this->assertSame([
            ['uuid' => $second->uuid, 'row_url' => route('files.row', $second)],
            ['uuid' => $first->uuid, 'row_url' => route('files.row', $first)],
        ], $response->json('new'));
        $this->assertSame($second->id, $response->json('last_id'));

        $this->getJson(route('files.state', ['after_id' => $second->id]))
            ->assertOk()
            ->assertJson(['files' => [], 'new' => [], 'last_id' => $second->id]);
    }

    public function test_state_limits_the_number_of_new_files(): void
    {
        foreach (range(1, 25) as $i) {
            $this->storedFile("file-{$i}.pdf");
        }

        $new = $this->getJson(route('files.state', ['after_id' => 0]))->assertOk()->json('new');

        $this->assertCount(20, $new);
        $this->assertSame(StoredFile::orderByDesc('id')->value('uuid'), $new[0]['uuid']);
    }

    public function test_state_validates_its_input(): void
    {
        $this->getJson(route('files.state', ['uuids' => ['not-a-uuid']]))->assertUnprocessable();
        $this->getJson(route('files.state', ['uuids' => array_map(fn () => (string) Str::uuid(), range(1, 101))]))->assertUnprocessable();
    }

    public function test_row_renders_the_same_partial_as_the_page(): void
    {
        $file = $this->storedFile('report.pdf');

        $row = $this->get(route('files.row', $file))->assertOk()->getContent();

        $this->assertStringStartsWith('<tr data-uuid="'.$file->uuid.'"', trim($row));
        $this->assertStringContainsString('data-state="active"', $row);
        $this->assertStringContainsString('title="report.pdf"', $row);
        $this->assertStringContainsString(route('files.restore', $file->uuid), $row);
        $this->assertStringContainsString(trim($row), $this->get(route('files.index'))->getContent());
    }

    public function test_row_of_a_scheduled_file_shows_the_countdown_and_undo(): void
    {
        $file = $this->storedFile();
        $this->deleteJson(route('files.destroy', $file));

        $row = $this->get(route('files.row', $file))->assertOk()->getContent();

        $this->assertStringContainsString('data-state="scheduled"', $row);
        $this->assertStringContainsString('class="js-countdown" data-until="2026-12-23T12:02:00+00:00"', $row);
        $this->assertMatchesRegularExpression('/class="btn btn-sm btn-link link-danger p-0 js-delete d-none"/', $row);
        $this->assertMatchesRegularExpression('/class="btn btn-sm btn-link link-secondary p-0 js-restore"/', $row);
    }

    public function test_row_of_a_deleted_file_is_404(): void
    {
        $file = $this->storedFile();
        $file->delete();

        $this->get(route('files.row', $file->uuid))->assertNotFound();
    }
}
