<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\QueryException;

class DatabaseErrors
{
    /**
     * Determine if a QueryException was caused by a unique constraint violation.
     */
    public static function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = $e->errorInfo[1] ?? null;
        $message = strtolower($e->getMessage());

        if ($driverCode === 1062) {
            return true;
        }

        if ($driverCode === 19 && str_contains($message, 'unique')) {
            return true;
        }

        return $sqlState === '23000' && (
            str_contains($message, 'duplicate')
            || str_contains($message, 'unique')
            || str_contains($message, '1062')
        );
    }

    /**
     * Determine if a QueryException was caused by a foreign key constraint violation.
     */
    public static function isForeignKeyViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = $e->errorInfo[1] ?? null;
        $message = strtolower($e->getMessage());

        if ($driverCode === 1451) {
            return true;
        }

        if ($driverCode === 19 && str_contains($message, 'foreign key')) {
            return true;
        }

        return $sqlState === '23000' && (
            str_contains($message, '1451')
            || str_contains($message, 'foreign key')
        );
    }
}
