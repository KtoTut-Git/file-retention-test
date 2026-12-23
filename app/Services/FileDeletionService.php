<?php

namespace App\Services;

use App\Contracts\NotificationPublisher;
use App\Enums\DeletionReason;
use App\Enums\FileAction;
use App\Enums\OperationStatus;
use App\Models\FileOperationLog;
use App\Models\StoredFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The single path for manual and automatic deletion.
 * Each run: log in_process -> delete file (idempotent) -> delete DB row -> publish notification -> done/error.
 */
class FileDeletionService
{
    public function __construct(private readonly NotificationPublisher $publisher)
    {
    }

    /**
     * Registers the delete operation (one per file thanks to uniq_key) and runs it only if this call created it.
     * An existing operation is left to files:process, which claims retries atomically and respects the backoff.
     */
    public function delete(StoredFile $file, DeletionReason $reason, ?string $batchId = null): FileOperationLog
    {
        $log = FileOperationLog::createOrFirst(
            ['uniq_key' => FileOperationLog::uniqKey(FileAction::Delete, $file->uuid)],
            [
                'batch_id' => $batchId ?? (string) Str::uuid(),
                'file_uuid' => $file->uuid,
                'original_name' => $file->original_name,
                'size' => $file->size,
                'action' => FileAction::Delete,
                'reason' => $reason,
                'status_id' => OperationStatus::InProcess,
                'attempt' => 0,
            ],
        );

        if (! $log->wasRecentlyCreated) {
            return $log;
        }

        return $this->run($log);
    }

    /**
     * Manual deletion from the UI: with an Undo window the operation is only registered as scheduled
     * (run time in next_attempt_at) and files:process executes it later; without a window it runs now.
     * An existing operation for the file is returned unchanged.
     */
    public function scheduleManual(StoredFile $file): FileOperationLog
    {
        $grace = (int) config('files.delete_grace_seconds');
        if ($grace <= 0) {
            return $this->delete($file, DeletionReason::Manual);
        }

        $log = FileOperationLog::createOrFirst(
            ['uniq_key' => FileOperationLog::uniqKey(FileAction::Delete, $file->uuid)],
            [
                'batch_id' => (string) Str::uuid(),
                'file_uuid' => $file->uuid,
                'original_name' => $file->original_name,
                'size' => $file->size,
                'action' => FileAction::Delete,
                'reason' => DeletionReason::Manual,
                'status_id' => OperationStatus::Scheduled,
                'attempt' => 0,
                'next_attempt_at' => now()->addSeconds($grace),
            ],
        );

        if ($log->wasRecentlyCreated) {
            Log::info('file.delete.scheduled', ['log_id' => $log->id, 'uuid' => $file->uuid, 'run_at' => $log->next_attempt_at->toDateTimeString()]);
        }

        return $log;
    }

    /**
     * Undo: removes the scheduled operation in one statement, and only while its run time is in the future,
     * so it cannot race with files:process (which claims the same row only once that time has come).
     * Removing the row also frees uniq_key, so the file can be deleted again later.
     */
    public function restore(string $uuid): bool
    {
        $restored = FileOperationLog::query()
            ->where('file_uuid', $uuid)
            ->where('action', FileAction::Delete)
            ->where('status_id', OperationStatus::Scheduled)
            ->where('next_attempt_at', '>', now())
            ->delete() === 1;

        Log::info($restored ? 'file.delete.restored' : 'file.delete.restore_refused', ['uuid' => $uuid]);

        return $restored;
    }

    /** Executes (or re-executes) a delete operation; used directly by the scheduler for retries and stuck rows. */
    public function run(FileOperationLog $log): FileOperationLog
    {
        $log->startAttempt();
        Log::info('file.delete.start', ['log_id' => $log->id, 'uuid' => $log->file_uuid, 'attempt' => $log->attempt, 'reason' => $log->reason?->value]);

        try {
            $this->deleteFile($log->file_uuid);
            StoredFile::where('uuid', $log->file_uuid)->delete();
            $this->publisher->publish((string) $log->id, $this->payload($log));
        } catch (Throwable $e) {
            $log->markFailed($e->getMessage());
            Log::error('file.delete.error', ['log_id' => $log->id, 'attempt' => $log->attempt, 'error' => $e->getMessage(), 'next_attempt_at' => $log->next_attempt_at?->toDateTimeString()]);
            if ($log->next_attempt_at === null) {
                Log::error('file.delete.retries_exhausted', ['log_id' => $log->id, 'uuid' => $log->file_uuid, 'attempts' => $log->attempt]);
            }

            return $log;
        }

        $log->markDone();
        Log::info('file.delete.done', ['log_id' => $log->id, 'uuid' => $log->file_uuid]);

        return $log;
    }

    /** A file that is already gone counts as deleted, so a retry only repeats the publish. */
    private function deleteFile(string $uuid): void
    {
        $disk = Storage::disk(FileUploadService::DISK);
        $path = StoredFile::pathFor($uuid);

        if ($disk->exists($path) && ! $disk->delete($path)) {
            throw new RuntimeException("Failed to delete {$path} from disk.");
        }
    }

    /** @return array<string, mixed> */
    private function payload(FileOperationLog $log): array
    {
        return [
            'event' => 'file.deleted',
            'operation_id' => $log->id,
            'file_uuid' => $log->file_uuid,
            'original_name' => $log->original_name,
            'size' => $log->size,
            'reason' => $log->reason?->value,
            'deleted_at' => now()->toIso8601String(),
            'notify_email' => config('notifications.email'),
        ];
    }
}
