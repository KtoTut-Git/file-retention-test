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

    public function code(): string
    {
        return match ($this) {
            self::InProcess => 'in_process',
            self::Done => 'done',
            self::Error => 'error',
        };
    }
}
