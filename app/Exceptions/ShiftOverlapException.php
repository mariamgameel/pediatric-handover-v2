<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class ShiftOverlapException extends RuntimeException
{
    /**
     * @param  list<array{id: string, doctor_id: string, starts_at: string, ends_at: string, type: string}>  $conflicts
     */
    public function __construct(
        string $message = 'This shift overlaps with an existing shift for the selected doctor.',
        public readonly array $conflicts = [],
    ) {
        parent::__construct($message);
    }
}
