<?php

namespace App\Enums;

/**
 * Mirrors the operation_statuses lookup table (ids are seeded by its migration).
 */
enum OperationStatus: int
{
    case InProcess = 1;
    case Done = 2;
    case Error = 3;
    /** A manual deletion waiting for its Undo window to end (run time in next_attempt_at). */
    case Scheduled = 4;

    public function code(): string
    {
        return match ($this) {
            self::InProcess => 'in_process',
            self::Done => 'done',
            self::Error => 'error',
            self::Scheduled => 'scheduled',
        };
    }
}
