<?php

namespace App\Support;

use App\Enums\OperationStatus;
use App\Models\FileOperationLog;

/**
 * State of a file as the UI shows it, derived from the stored_files row and its delete operation (if any).
 */
final class FileState
{
    public const ACTIVE = 'active';
    public const SCHEDULED = 'scheduled';
    public const DELETING = 'deleting';
    public const DELETED = 'deleted';

    /** @return array{state: string, delete_at: ?string, deleted_at: ?string} */
    public static function of(bool $fileExists, ?FileOperationLog $deleteOperation): array
    {
        $state = match (true) {
            ! $fileExists => self::DELETED,
            $deleteOperation === null => self::ACTIVE,
            $deleteOperation->status_id === OperationStatus::Scheduled => self::SCHEDULED,
            default => self::DELETING,
        };

        return [
            'state' => $state,
            'delete_at' => $state === self::SCHEDULED ? $deleteOperation->next_attempt_at->toIso8601String() : null,
            'deleted_at' => $state === self::DELETED && $deleteOperation?->status_id === OperationStatus::Done
                ? $deleteOperation->updated_at->toIso8601String()
                : null,
        ];
    }
}
