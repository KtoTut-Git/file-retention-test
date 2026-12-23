<?php

namespace Tests\Feature;

use App\Contracts\NotificationPublisher;
use App\Enums\DeletionReason;
use App\Enums\FileAction;
use App\Enums\OperationStatus;
use App\Models\FileOperationLog;
use App\Models\StoredFile;
use App\Services\FileDeletionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\FakePublisher;
use Tests\TestCase;

class DeletionTest extends TestCase
{
    use RefreshDatabase;

    private FakePublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-23 12:00:00');
        // These tests cover the deletion itself; the Undo window is covered by ScheduledDeletionTest.
        config(['files.delete_grace_seconds' => 0]);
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

    private function deleteLog(StoredFile $file): FileOperationLog
    {
        return FileOperationLog::where('uniq_key', FileOperationLog::uniqKey(FileAction::Delete, $file->uuid))->sole();
    }

    private function process(): void
    {
        $this->artisan('files:process')->assertSuccessful();
    }

    private function assertFullyDeleted(StoredFile $file): void
    {
        Storage::disk('local')->assertMissing($file->path());
        $this->assertDatabaseMissing('stored_files', ['uuid' => $file->uuid]);
    }

    public function test_manual_delete_removes_file_row_and_publishes_notification(): void
    {
        $file = $this->storedFile();

        $this->deleteJson(route('files.destroy', $file))
            ->assertOk()
            ->assertJson(['status' => 'done', 'file_deleted' => true, 'deleted_at' => '2026-12-23T12:00:00+00:00']);

        $this->assertFullyDeleted($file);
        $log = $this->deleteLog($file);
        $this->assertSame(OperationStatus::Done, $log->status_id);
        $this->assertSame(DeletionReason::Manual, $log->reason);
        $this->assertSame(1, $log->attempt);

        $this->assertCount(1, $this->publisher->published);
        $message = $this->publisher->published[0];
        $this->assertSame((string) $log->id, $message['id']);
        $this->assertSame('manual', $message['payload']['reason']);
        $this->assertSame($file->uuid, $message['payload']['file_uuid']);
        $this->assertSame('contract.pdf', $message['payload']['original_name']);
        $this->assertSame('notify@example.com', $message['payload']['notify_email']);
        $this->assertSame('file.deleted', $message['payload']['event']);
    }

    public function test_scheduler_deletes_only_expired_files_with_reason_expired(): void
    {
        $expired = $this->storedFile(['expires_at' => now()->subSecond()]);
        $fresh = $this->storedFile(['expires_at' => now()->addMinute()]);

        $this->process();

        $this->assertFullyDeleted($expired);
        Storage::disk('local')->assertExists($fresh->path());
        $this->assertDatabaseHas('stored_files', ['uuid' => $fresh->uuid]);

        $log = $this->deleteLog($expired);
        $this->assertSame(OperationStatus::Done, $log->status_id);
        $this->assertSame(DeletionReason::Expired, $log->reason);
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame((string) $log->id, $this->publisher->published[0]['id']);
        $this->assertSame('expired', $this->publisher->published[0]['payload']['reason']);
    }

    public function test_file_expires_exactly_24_hours_after_upload(): void
    {
        $file = $this->storedFile(['expires_at' => now()->addHours(StoredFile::TTL_HOURS)]);

        $this->travelTo(now()->addHours(24)->subSecond());
        $this->process();
        $this->assertDatabaseHas('stored_files', ['uuid' => $file->uuid]);

        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $this->process();
        $this->assertFullyDeleted($file);
    }

    public function test_publisher_failure_is_retried_after_backoff_and_then_done(): void
    {
        $file = $this->storedFile();
        $this->publisher->failuresLeft = 1;

        $this->deleteJson(route('files.destroy', $file))
            ->assertStatus(202)
            ->assertJson(['status' => 'error', 'file_deleted' => true, 'deleted_at' => '2026-12-23T12:00:00+00:00']);

        $log = $this->deleteLog($file);
        $this->assertSame(OperationStatus::Error, $log->status_id);
        $this->assertSame(1, $log->attempt);
        $this->assertEquals(now()->addSeconds(10), $log->next_attempt_at);
        $this->assertStringContainsString('attempt 1: Simulated broker failure', $log->details);
        $this->assertFullyDeleted($file);

        // Backoff not elapsed yet: nothing happens.
        $this->travel(9)->seconds();
        $this->process();
        $this->assertSame(1, $log->fresh()->attempt);

        $this->travel(1)->seconds();
        $this->process();

        $log->refresh();
        $this->assertSame(OperationStatus::Done, $log->status_id);
        $this->assertSame(2, $log->attempt);
        $this->assertNull($log->next_attempt_at);
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame((string) $log->id, $this->publisher->published[0]['id']);
    }

    public function test_operation_stays_error_after_four_runs_and_logs_error(): void
    {
        Log::spy();
        $file = $this->storedFile();
        $this->publisher->failuresLeft = PHP_INT_MAX;

        app(FileDeletionService::class)->delete($file, DeletionReason::Manual);
        $log = $this->deleteLog($file);

        foreach ([10, 60, 300] as $i => $backoff) {
            $this->assertEquals(now()->addSeconds($backoff), $log->fresh()->next_attempt_at, "backoff after run ".($i + 1));
            $this->travel($backoff)->seconds();
            $this->process();
        }

        $log->refresh();
        $this->assertSame(OperationStatus::Error, $log->status_id);
        $this->assertSame(1 + FileOperationLog::MAX_RETRIES, $log->attempt);
        $this->assertNull($log->next_attempt_at);
        foreach ([1, 2, 3, 4] as $attempt) {
            $this->assertStringContainsString("attempt {$attempt}: Simulated broker failure", $log->details);
        }

        $this->travel(1)->days();
        $this->process();
        $this->assertSame(4, $log->fresh()->attempt);
        $this->assertSame(4, $this->publisher->calls);

        Log::shouldHaveReceived('error')
            ->with('file.delete.retries_exhausted', Mockery::on(fn ($ctx) => $ctx['log_id'] === $log->id && $ctx['attempts'] === 4))
            ->once();
    }

    public function test_second_claim_of_the_same_operation_returns_false(): void
    {
        $file = $this->storedFile();
        $this->publisher->failuresLeft = 1;
        app(FileDeletionService::class)->delete($file, DeletionReason::Manual);
        $this->travel(10)->seconds();

        $workerA = $this->deleteLog($file);
        $workerB = $this->deleteLog($file);

        $this->assertTrue($workerA->claimForRetry());
        // Move the clock: MySQL reports *changed* rows, so with a frozen clock an identical second UPDATE
        // would return 0 even without the status condition and the test would pass by accident.
        $this->travel(1)->seconds();
        $this->assertFalse($workerB->claimForRetry());
        $this->assertSame(OperationStatus::InProcess, $workerA->status_id);
    }

    public function test_claim_is_refused_before_backoff_and_after_retries_are_exhausted(): void
    {
        $file = $this->storedFile();
        $this->publisher->failuresLeft = 1;
        app(FileDeletionService::class)->delete($file, DeletionReason::Manual);
        $log = $this->deleteLog($file);

        $this->assertFalse($log->claimForRetry(), 'backoff not elapsed');

        $log->forceFill(['attempt' => FileOperationLog::MAX_RETRIES + 1])->save();
        $this->travel(1)->hours();
        $this->assertFalse($log->claimForRetry(), 'retries exhausted');
    }

    public function test_uniq_key_prevents_a_second_delete_operation(): void
    {
        $file = $this->storedFile(['expires_at' => now()->subMinute()]);
        $this->publisher->failuresLeft = 1;
        $service = app(FileDeletionService::class);

        $service->delete($file, DeletionReason::Manual);
        $service->delete($file, DeletionReason::Manual);
        $this->deleteJson(route('files.destroy', $file))->assertNotFound(); // row already gone after the first run
        $this->travel(10)->seconds();
        $this->process(); // retries the existing operation; the expired file must not get a second one

        $this->assertSame(1, FileOperationLog::where('action', FileAction::Delete)->count());
        $this->assertSame(2, $this->publisher->calls, 'first run failed, scheduler retry is the only other run');

        $this->expectException(UniqueConstraintViolationException::class);
        FileOperationLog::create($this->deleteLog($file)->replicate()->getAttributes());
    }

    public function test_manual_click_does_not_bypass_backoff_of_a_failed_operation(): void
    {
        $file = $this->storedFile();
        $disk = Storage::disk('local');
        $this->publisher->failuresLeft = 1;

        // Simulate a failure before the DB row is deleted: publish fails, but restore the row to stay clickable.
        app(FileDeletionService::class)->delete($file, DeletionReason::Manual);
        $restored = $this->storedFile(['uuid' => $file->uuid]);

        $this->deleteJson(route('files.destroy', $restored))
            ->assertStatus(202)
            ->assertJson(['status' => 'error', 'file_deleted' => false, 'deleted_at' => null]);

        $this->assertSame(1, $this->deleteLog($file)->attempt);
        $this->assertTrue($disk->exists($restored->path()));
    }

    public function test_stuck_in_process_delete_is_picked_up(): void
    {
        $file = $this->storedFile();
        $log = FileOperationLog::create([
            'batch_id' => (string) Str::uuid(),
            'file_uuid' => $file->uuid,
            'original_name' => $file->original_name,
            'size' => $file->size,
            'action' => FileAction::Delete,
            'reason' => DeletionReason::Expired,
            'status_id' => OperationStatus::InProcess,
            'attempt' => 1,
            'uniq_key' => FileOperationLog::uniqKey(FileAction::Delete, $file->uuid),
        ]);

        $this->travel(9)->minutes();
        $this->process();
        $this->assertSame(OperationStatus::InProcess, $log->fresh()->status_id, 'not stuck yet');

        $this->travel(1)->minutes();
        $this->process();

        $log->refresh();
        $this->assertSame(OperationStatus::Done, $log->status_id);
        $this->assertSame(2, $log->attempt);
        $this->assertFullyDeleted($file);
        $this->assertSame((string) $log->id, $this->publisher->published[0]['id']);
    }

    public function test_stuck_upload_is_marked_as_error(): void
    {
        $log = FileOperationLog::create([
            'batch_id' => (string) Str::uuid(),
            'file_uuid' => $uuid = (string) Str::uuid(),
            'original_name' => 'x.pdf',
            'size' => 1,
            'action' => FileAction::Upload,
            'status_id' => OperationStatus::InProcess,
            'attempt' => 1,
            'uniq_key' => FileOperationLog::uniqKey(FileAction::Upload, $uuid),
        ]);

        $this->travel(11)->minutes();
        $this->process();

        $log->refresh();
        $this->assertSame(OperationStatus::Error, $log->status_id);
        $this->assertNull($log->next_attempt_at);
        $this->assertStringContainsString('Upload interrupted', $log->details);
    }

    public function test_delete_is_idempotent_when_the_file_is_already_gone(): void
    {
        $file = $this->storedFile();
        Storage::disk('local')->delete($file->path());

        $this->deleteJson(route('files.destroy', $file))->assertOk()->assertJson(['status' => 'done']);

        $this->assertDatabaseMissing('stored_files', ['uuid' => $file->uuid]);
        $this->assertCount(1, $this->publisher->published);
    }
}
