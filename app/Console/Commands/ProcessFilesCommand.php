<?php

namespace App\Console\Commands;

use App\Enums\DeletionReason;
use App\Enums\FileAction;
use App\Models\FileOperationLog;
use App\Models\StoredFile;
use App\Services\FileDeletionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

#[Signature('files:process {--limit=500 : Max operations of each kind per run}')]
#[Description('Run scheduled manual deletions, delete expired files, retry failed deletions, recover stuck operations')]
class ProcessFilesCommand extends Command
{
    public function handle(FileDeletionService $deletions): int
    {
        $limit = (int) $this->option('limit');
        $batchId = (string) Str::uuid();

        // Scheduled manual deletions first: their Undo window is over and the user is waiting for them.
        $scheduled = $this->runScheduled($deletions, $limit);
        $expired = $this->deleteExpired($deletions, $batchId, $limit);
        $retried = $this->retryFailed($deletions, $limit);
        $recovered = $this->recoverStuck($deletions, $limit);

        $summary = compact('batchId', 'scheduled', 'expired', 'retried', 'recovered');
        Log::info('files.process.done', $summary);
        $this->info(json_encode($summary));

        return self::SUCCESS;
    }

    private function runScheduled(FileDeletionService $deletions, int $limit): int
    {
        $count = 0;
        foreach (FileOperationLog::dueScheduled()->where('action', FileAction::Delete)->orderBy('next_attempt_at')->limit($limit)->get() as $log) {
            if (! $log->claimScheduled()) {
                continue;
            }
            $deletions->run($log);
            $count++;
        }

        return $count;
    }

    /** Creates (and runs) a delete operation for every expired file that does not have one yet. */
    private function deleteExpired(FileDeletionService $deletions, string $batchId, int $limit): int
    {
        $files = StoredFile::query()
            ->where('expires_at', '<=', now())
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('file_operation_logs')
                ->whereColumn('file_operation_logs.file_uuid', 'stored_files.uuid')
                ->where('file_operation_logs.action', FileAction::Delete->value))
            ->orderBy('expires_at')
            ->limit($limit)
            ->get();

        foreach ($files as $file) {
            $deletions->delete($file, DeletionReason::Expired, $batchId);
        }

        return $files->count();
    }

    private function retryFailed(FileDeletionService $deletions, int $limit): int
    {
        $count = 0;
        $candidates = FileOperationLog::retryable()->where('action', FileAction::Delete)->orderBy('next_attempt_at')->limit($limit)->get();

        foreach ($candidates as $log) {
            if (! $log->claimForRetry()) {
                continue;
            }
            $deletions->run($log);
            $count++;
        }

        return $count;
    }

    private function recoverStuck(FileDeletionService $deletions, int $limit): int
    {
        $count = 0;
        foreach (FileOperationLog::stuck()->orderBy('updated_at')->limit($limit)->get() as $log) {
            if (! $log->claimStuck()) {
                continue;
            }
            $count++;
            Log::warning('file.operation.stuck', ['log_id' => $log->id, 'action' => $log->action->value, 'attempt' => $log->attempt]);

            // An interrupted upload cannot be resumed: the temporary upload file is gone.
            if ($log->action === FileAction::Upload) {
                $log->markFailed('Upload interrupted (stuck in_process).', false);
                continue;
            }

            if ($log->attempt > FileOperationLog::MAX_RETRIES) {
                $log->markFailed('Stuck in_process after the last allowed attempt.', false);
                Log::error('file.delete.retries_exhausted', ['log_id' => $log->id, 'uuid' => $log->file_uuid, 'attempts' => $log->attempt]);
                continue;
            }

            $deletions->run($log);
        }

        return $count;
    }
}
