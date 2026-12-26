<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class ClinicalProfileConflictException extends RuntimeException
{
    public function __construct(
        string $message = 'The patient clinical profile was updated by another clinician. Reload the latest data and try again.',
        public readonly ?string $currentLastEventId = null,
    ) {
        parent::__construct($message);
    }
}
