<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CannotDeletePatientWithUpdatesException;
use App\Models\Patient;
use App\Support\DatabaseErrors;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;

class PatientService
{
    /**
     * Get a paginated list of patients filtered and sorted.
     *
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator<Patient>
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = Patient::query();

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $escapedTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);

            $query->where(function ($subQuery) use ($escapedTerm): void {
                $subQuery->whereRaw("patient_id LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("full_name LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"]);
            });
        }

        if (!empty($filters['gender'])) {
            $gender = trim((string) $filters['gender']);
            /** @var list<string> $allowedGenders */
            $allowedGenders = config('hospital.genders', ['male', 'female']);

            if (in_array($gender, $allowedGenders, true)) {
                $query->where('gender', $gender);
            }
        }

        $direction = strtolower((string) ($filters['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy('full_name', $direction)->orderBy('patient_id', 'asc');

        $limit = isset($filters['per_page']) ? (int) $filters['per_page'] : $perPage;
        $page = isset($filters['page']) ? (int) $filters['page'] : null;

        return $query->paginate($limit, ['*'], 'page', $page)->withQueryString();
    }

    /**
     * Create a new patient record.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): Patient
    {
        return Patient::create([
            'patient_id' => trim((string) $data['patient_id']),
            'full_name' => trim((string) $data['full_name']),
            'date_of_birth' => trim((string) $data['date_of_birth']),
            'gender' => trim((string) $data['gender']),
        ]);
    }

    /**
     * Update an existing patient record.
     *
     * @param array<string, mixed> $data
     */
    public function update(Patient $patient, array $data): Patient
    {
        $patient->update([
            'full_name' => trim((string) $data['full_name']),
            'date_of_birth' => trim((string) $data['date_of_birth']),
            'gender' => trim((string) $data['gender']),
        ]);

        return $patient;
    }

    /**
     * Delete a patient record, preventing deletion if clinical updates exist.
     *
     * @throws CannotDeletePatientWithUpdatesException
     */
    public function delete(Patient $patient): void
    {
        try {
            if ($patient->clinicalUpdates()->exists()) {
                throw new CannotDeletePatientWithUpdatesException();
            }

            $patient->delete();
        } catch (QueryException $e) {
            if (DatabaseErrors::isForeignKeyViolation($e)) {
                throw new CannotDeletePatientWithUpdatesException(
                    'Cannot delete patient because clinical updates exist for this patient.',
                    0,
                    $e
                );
            }

            throw $e;
        }
    }
}
