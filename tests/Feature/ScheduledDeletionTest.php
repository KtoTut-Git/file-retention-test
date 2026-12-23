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

class ScheduledDeletionTest extends TestCase
{
    use RefreshDatabase;

    private FakePublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-23 12:00:00');
        config(['files.delete_grace_seconds' => 120]);
        $this->publisher = new FakePublisher();
        $this->app->instance(NotificationPublisher::class, $this->publisher);
    }

    private function storedFile(array $attributes = []): StoredFile
    {
        $file = StoredFile::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'original_name' => 'contract.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size' => 1234,
            'expires_at' => now()->addHours(24),
        ], $attributes));
        Storage::disk('local')->put($file->path(), '%PDF-1.4');

        return $file;
    }

    private function deleteLog(StoredFile $file): ?FileOperationLog
    {
        return FileOperationLog::where('uniq_key', FileOperationLog::uniqKey(FileAction::Delete, $file->uuid))->first();
    }

    private function process(): void
    {
        $this->artisan('files:process')->assertSuccessful();
    }

    public function test_delete_click_schedules_the_deletion_and_keeps_the_file(): void
    {
        $file = $this->storedFile();

        $this->deleteJson(route('files.destroy', $file))
            ->assertStatus(202)
            ->assertExactJson([
                'status' => 'scheduled',
                'file_deleted' => false,
                'delete_at' => '2026-12-23T12:02:00+00:00',
                'deleted_at' => null,
                'message' => 'Deletion scheduled; it can be undone until then.',
            ]);

        $log = $this->deleteLog($file);
        $this->assertSame(OperationStatus::Scheduled, $log->status_id);
        $this->assertSame(DeletionReason::Manual, $log->reason);
        $this->assertSame(0, $log->attempt);
        $this->assertSame('2026-12-23 12:02:00', $log->next_attempt_at->toDateTimeString());
        $this->assertDatabaseHas('stored_files', ['uuid' => $file->uuid]);
        Storage::disk('local')->assertExists($file->path());
        $this->assertSame([], $this->publisher->published, 'the notification is sent only when the file is really deleted');
    }

    public function test_second_click_returns_the_same_schedule(): void
    {
        $file = $this->storedFile();
        $this->deleteJson(route('files.destroy', $file));
        $this->travel(30)->seconds();

        $this->deleteJson(route('files.destroy', $file))
            ->assertStatus(202)
            ->assertJsonPath('delete_at', '2026-12-23T12:02:00+00:00');
        $this->assertSame(1, FileOperationLog::count());
    }

    public function test_undo_before_the_run_time_removes_the_operation(): void
    {
        $file = $this->storedFile();
        $this->deleteJson(route('files.destroy', $file));
        $this->travel(119)->seconds();

        $this->postJson(route('files.restore', $file->uuid))
            ->assertOk()
            ->assertJson(['status' => 'restored']);

        $this->assertNull($this->deleteLog($file));
        $this->travel(10)->seconds();
        $this->process();
        $this->assertDatabaseHas('stored_files', ['uuid' => $file->uuid]);
        Storage::disk('local')->assertExists($file->path());
        $this->assertSame([], $this->publisher->published);
    }

    public function test_undo_at_or_after_the_run_time_is_refused_with_409(): void
    {
        $file = $this->storedFile();
        $this->deleteJson(route('files.destroy', $file));
        $this->travel(120)->seconds(); // next_attempt_at == now: the window is over

        $this->postJson(route('files.restore', $file->uuid))
            ->assertStatus(409)
            ->assertJson(['status' => 'scheduled', 'message' => 'Deletion has already started; the file can no longer be restored.']);

        $this->assertSame(OperationStatus::Scheduled, $this->deleteLog($file)->status_id);
    }

    public function test_undo_without_a_scheduled_deletion_is_refused_with_409(): void
    {
        $file = $this->storedFile();

        $this->postJson(route('files.restore', $file->uuid))
            ->assertStatus(409)
            ->assertJson(['status' => null, 'message' => 'This file is not scheduled for deletion.']);
    }

    public function test_undo_after_the_scheduler_has_claimed_the_operation_is_refused(): void
    {
        $file = $this->storedFile();
        $this->deleteJson(route('files.destroy', $file));
        $this->travel(121)->seconds();
        $this->process();

        $this->postJson(route('files.restore', $file->uuid))
            ->assertStatus(409)
            ->assertJson(['status' => 'done']);
    }

    public function test_scheduler_runs_the_deletion_only_after_the_run_time_with_reason_manual(): void
    {
        $file = $this->storedFile();
        $this->deleteJson(route('files.destroy', $file));

        $this->travel(119)->seconds();
        $this->process();
        $this->assertDatabaseHas('stored_files', ['uuid' => $file->uuid]);
        $this->assertSame([], $this->publisher->published);

        $this->travel(1)->seconds();
        $this->process();

        $this->assertDatabaseMissing('stored_files', ['uuid' => $file->uuid]);
        Storage::disk('local')->assertMissing($file->path());
        $log = $this->deleteLog($file);
        $this->assertSame(OperationStatus::Done, $log->status_id);
        $this->assertSame(DeletionReason::Manual, $log->reason);
        $this->assertSame(1, $log->attempt);
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame((string) $log->id, $this->publisher->published[0]['id']);
        $this->assertSame('manual', $this->publisher->published[0]['payload']['reason']);
        $this->assertSame('2026-12-23T12:02:00+00:00', $this->publisher->published[0]['payload']['deleted_at']);
    }

    public function test_due_scheduled_deletions_run_before_expired_files(): void
    {
        $expired = $this->storedFile(['original_name' => 'expired.pdf', 'expires_at' => now()->subMinute()]);
        $this->travel(-200)->seconds();
        $scheduled = $this->storedFile(['original_name' => 'scheduled.pdf']);
        $this->deleteJson(route('files.destroy', $scheduled));
        $this->travelBack();
        Carbon::setTestNow('2026-12-23 12:00:00');

        $this->process();

        $this->assertSame(['scheduled.pdf', 'expired.pdf'], array_map(
            fn (array $message) => $message['payload']['original_name'],
            $this->publisher->published,
        ));
        $this->assertSame(['manual', 'expired'], array_map(
            fn (array $message) => $message['payload']['reason'],
            $this->publisher->published,
        ));
    }

    public function test_after_undo_the_file_can_be_scheduled_again(): void
    {
        $file = $this->storedFile();
        $this->deleteJson(route('files.destroy', $file));
        $firstId = $this->deleteLog($file)->id;
        $this->postJson(route('files.restore', $file->uuid))->assertOk();

        $this->travel(5)->minutes();
        $this->deleteJson(route('files.destroy', $file))
            ->assertStatus(202)
            ->assertJsonPath('delete_at', '2026-12-23T12:07:00+00:00');

        $log = $this->deleteLog($file);
        $this->assertNotSame($firstId, $log->id);
        $this->assertSame(OperationStatus::Scheduled, $log->status_id);
    }

    public function test_grace_zero_deletes_immediately(): void
    {
        config(['files.delete_grace_seconds' => 0]);
        $file = $this->storedFile();

        $this->deleteJson(route('files.destroy', $file))
            ->assertOk()
            ->assertJson(['status' => 'done', 'file_deleted' => true, 'deleted_at' => '2026-12-23T12:00:00+00:00']);

        $this->assertDatabaseMissing('stored_files', ['uuid' => $file->uuid]);
        $this->assertCount(1, $this->publisher->published);
    }

    public function test_a_scheduled_file_that_expires_meanwhile_is_deleted_once_as_manual(): void
    {
        $file = $this->storedFile(['expires_at' => now()->addMinute()]);
        $this->deleteJson(route('files.destroy', $file));

        $this->travel(90)->seconds();
        $this->process(); // expired, but it already has a (scheduled) delete operation
        $this->assertDatabaseHas('stored_files', ['uuid' => $file->uuid]);

        $this->travel(30)->seconds();
        $this->process();

        $this->assertSame(1, FileOperationLog::where('action', FileAction::Delete)->count());
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame('manual', $this->publisher->published[0]['payload']['reason']);
    }
}
