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

    /** in_process operations not updated for too long (e.g. the worker died mid-way). */
    public function scopeStuck(Builder $query): Builder
    {
        return $query->where('status_id', OperationStatus::InProcess)
            ->where('updated_at', '<=', now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }
}
