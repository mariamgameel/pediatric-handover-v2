<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Doctor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class DoctorDirectoryService
{
    /**
     * Get a paginated minimal directory of approved and deactivated doctors.
     *
     * Pending (unapproved) doctor accounts are always excluded.
     *
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<Doctor>
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = Doctor::withTrashed()
            ->select(['doctor_id', 'full_name', 'deleted_at'])
            ->whereNotNull('approved_at');

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $escapedTerm = addcslashes($term, '%_\\');
            $driver = $query->getConnection()->getDriverName();

            if ($driver === 'sqlite') {
                $query->where(function ($subQuery) use ($escapedTerm): void {
                    $subQuery->whereRaw("doctor_id LIKE ? ESCAPE '\\'", ["%{$escapedTerm}%"])
                        ->orWhereRaw("full_name LIKE ? ESCAPE '\\'", ["%{$escapedTerm}%"]);
                });
            } else {
                $query->where(function ($subQuery) use ($escapedTerm): void {
                    $subQuery->where('doctor_id', 'LIKE', "%{$escapedTerm}%")
                        ->orWhere('full_name', 'LIKE', "%{$escapedTerm}%");
                });
            }
        }

        $query->orderBy('full_name', 'asc')->orderBy('doctor_id', 'asc');

        $limit = isset($filters['per_page']) ? (int) $filters['per_page'] : $perPage;
        $page = isset($filters['page']) ? (int) $filters['page'] : null;

        return $query->paginate($limit, ['doctor_id', 'full_name', 'deleted_at'], 'page', $page)
            ->withQueryString();
    }
}
