<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AdminAccountService
{
    /**
     * Get a paginated list of doctors filtered by status and search query.
     *
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<Doctor>
     */
    public function paginateDoctors(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $status = (string) ($filters['status'] ?? 'active');

        $query = match ($status) {
            'deleted', 'deactivated' => Doctor::onlyTrashed(),
            'pending' => Doctor::query()->whereNull('approved_at'),
            'all' => Doctor::withTrashed(),
            default => Doctor::query()->whereNotNull('approved_at'),
        };

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $escapedTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);

            $query->where(function ($subQuery) use ($escapedTerm): void {
                $subQuery->whereRaw("doctor_id LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("full_name LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"]);
            });
        }

        $direction = strtolower((string) ($filters['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy('full_name', $direction)->orderBy('doctor_id', 'asc');

        $query->withCount('clinicalUpdates');

        $limit = isset($filters['per_page']) ? (int) $filters['per_page'] : $perPage;
        $page = isset($filters['page']) ? (int) $filters['page'] : null;

        return $query->paginate($limit, ['*'], 'page', $page)->withQueryString();
    }

    /**
     * Find a doctor by ID, including soft-deleted ones.
     */
    public function getDoctor(string $doctorId): Doctor
    {
        return Doctor::withTrashed()
            ->withCount('clinicalUpdates')
            ->where('doctor_id', $doctorId)
            ->firstOrFail();
    }

    /**
     * Get a paginated list of clinical updates authored by the given doctor.
     *
     * @return LengthAwarePaginator<ClinicalUpdate>
     */
    public function getDoctorClinicalUpdates(Doctor $doctor, int $perPage = 15): LengthAwarePaginator
    {
        return $doctor->clinicalUpdates()
            ->with('patient')
            ->latest('created_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Soft delete a doctor account within a locked transaction, preserving at least one active admin.
     */
    public function deleteDoctor(Doctor $doctor): void
    {
        DB::transaction(function () use ($doctor): void {
            $locked = Doctor::withTrashed()
                ->where('doctor_id', $doctor->doctor_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isAdmin() && ! $locked->trashed()) {
                $otherActiveAdmins = Doctor::query()
                    ->where('is_admin', true)
                    ->whereNotNull('approved_at')
                    ->where('doctor_id', '!=', $locked->doctor_id)
                    ->lockForUpdate()
                    ->count();

                if ($otherActiveAdmins === 0) {
                    throw new ConflictHttpException('Cannot deactivate the last remaining active administrator.');
                }
            }

            $locked->delete();
        });

        $doctor->refresh();
    }

    /**
     * Restore a soft-deleted doctor account within a locked transaction.
     */
    public function restoreDoctor(Doctor $doctor): void
    {
        DB::transaction(function () use ($doctor): void {
            $locked = Doctor::withTrashed()
                ->where('doctor_id', $doctor->doctor_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->restore();
        });

        $doctor->refresh();
    }

    /**
     * Approve a pending doctor account within a locked transaction.
     */
    public function approveDoctor(Doctor $doctor): void
    {
        DB::transaction(function () use ($doctor): void {
            $locked = Doctor::withTrashed()
                ->where('doctor_id', $doctor->doctor_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->approve();
        });

        $doctor->refresh();
    }
}
