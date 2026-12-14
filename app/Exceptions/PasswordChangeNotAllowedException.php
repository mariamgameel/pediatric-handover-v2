<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class PasswordChangeNotAllowedException extends HttpException
{
    public function __construct(string $message = 'Password cannot be changed for accounts that sign in only with Google.')
    {
        parent::__construct(403, $message);
    }
}
