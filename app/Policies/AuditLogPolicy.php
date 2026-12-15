<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\Doctor;

class AuditLogPolicy
{
    public function viewAny(Doctor $user): bool
    {
        return $user->isAdmin();
    }

    public function export(Doctor $user): bool
    {
        return $user->isAdmin();
    }

    public function update(Doctor $user, ?AuditLog $auditLog = null): bool
    {
        return false;
    }

    public function delete(Doctor $user, ?AuditLog $auditLog = null): bool
    {
        return false;
    }
}
