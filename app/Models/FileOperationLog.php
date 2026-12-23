<?php

namespace App\Models;

use App\Enums\DeletionReason;
use App\Enums\FileAction;
use App\Enums\OperationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'batch_id', 'file_uuid', 'original_name', 'size', 'action', 'reason',
    'status_id', 'attempt', 'next_attempt_at', 'details', 'uniq_key',
])]
class FileOperationLog extends Model
{
    /** Retries after the first run, so an operation is executed at most 1 + MAX_RETRIES times. */
    public const MAX_RETRIES = 3;
    /** Delay before the next run after the N-th failed run (index = attempt - 1). */
    public const BACKOFF_SECONDS = [10, 60, 300];
    public const STUCK_AFTER_MINUTES = 10;

    protected function casts(): array
    {
        return [
            'action' => FileAction::class,
            'reason' => DeletionReason::class,
            'status_id' => OperationStatus::class,
            'size' => 'integer',
            'attempt' => 'integer',
            'next_attempt_at' => 'datetime',
        ];
    }

    /** Marks the beginning of a run: written BEFORE the actual work, so a crash leaves an in_process trace. */
    public function startAttempt(): void
    {
        $this->status_id = OperationStatus::InProcess;
        $this->attempt++;
        $this->next_attempt_at = null;
        $this->save();
    }

    public function markDone(): void
    {
        $this->status_id = OperationStatus::Done;
        $this->next_attempt_at = null;
        $this->save();
    }

    /** Keeps every error in details; schedules the next run only while retries are left. */
    public function markFailed(string $error, bool $retryable = true): void
    {
        $line = sprintf('[%s] attempt %d: %s', now()->toDateTimeString(), $this->attempt, $error);

        $this->status_id = OperationStatus::Error;
        $this->details = ltrim(($this->details ?? '')."\n".$line);
        $this->next_attempt_at = $retryable && $this->attempt <= self::MAX_RETRIES
            ? now()->addSeconds(self::BACKOFF_SECONDS[$this->attempt - 1])
            : null;
        $this->save();
    }

    /**
     * Atomically moves a due failed operation back to in_process. Only the worker whose UPDATE changed
     * exactly one row may run it, so parallel schedulers or a manual click never execute it twice.
     */
    public function claimForRetry(): bool
    {
        $claimed = static::whereKey($this->id)
            ->where('status_id', OperationStatus::Error)
            ->where('attempt', '<=', self::MAX_RETRIES)
            ->where('next_attempt_at', '<=', now())
            ->update(['status_id' => OperationStatus::InProcess, 'updated_at' => now()]) === 1;

        if ($claimed) {
            $this->refresh();
        }

        return $claimed;
    }

    /** Atomically starts a scheduled deletion whose Undo window is over; Undo deletes the same row only before that time. */
    public function claimScheduled(): bool
    {
        $claimed = static::whereKey($this->id)
            ->where('status_id', OperationStatus::Scheduled)
            ->where('next_attempt_at', '<=', now())
            ->update(['status_id' => OperationStatus::InProcess, 'updated_at' => now()]) === 1;

        if ($claimed) {
            $this->refresh();
        }

        return $claimed;
    }

    /** Same idea for in_process rows left behind by a crashed worker (not touched for STUCK_AFTER_MINUTES). */
    public function claimStuck(): bool
    {
        $claimed = static::whereKey($this->id)
            ->where('status_id', OperationStatus::InProcess)
            ->where('updated_at', '<=', now()->subMinutes(self::STUCK_AFTER_MINUTES))
            ->update(['updated_at' => now()]) === 1;

        if ($claimed) {
            $this->refresh();
        }

        return $claimed;
    }

    public static function uniqKey(FileAction $action, string $fileUuid): string
    {
        return md5($action->value.':'.$fileUuid);
    }

    /** Failed operations whose backoff has elapsed and that still have retries left (attempt = runs so far). */
    public function scopeRetryable(Builder $query): Builder
    {
        return $query->where('status_id', OperationStatus::Error)
            ->where('attempt', '<=', self::MAX_RETRIES)
            ->where('next_attempt_at', '<=', now());
    }

    /** Scheduled operations whose Undo window is over. */
    public function scopeDueScheduled(Builder $query): Builder
    {
        return $query->where('status_id', OperationStatus::Scheduled)
            ->where('next_attempt_at', '<=', now());
    }

    /** in_process operations not updated for too long (e.g. the worker died mid-way). */
    public function scopeStuck(Builder $query): Builder
    {
        return $query->where('status_id', OperationStatus::InProcess)
            ->where('updated_at', '<=', now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }
}
