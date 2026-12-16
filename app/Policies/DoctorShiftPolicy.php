<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Doctor;
use App\Models\DoctorShift;

class DoctorShiftPolicy
{
    public function viewAny(Doctor $user): bool
    {
        return $user->isAdmin();
    }

    public function view(Doctor $user, DoctorShift $shift): bool
    {
        return $user->isAdmin();
    }

    public function create(Doctor $user): bool
    {
        return $user->isAdmin();
    }

    public function update(Doctor $user, DoctorShift $shift): bool
    {
        return $user->isAdmin();
    }

    public function delete(Doctor $user, DoctorShift $shift): bool
    {
        return $user->isAdmin();
    }
}
