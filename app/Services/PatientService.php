<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CannotDeletePatientWithUpdatesException;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientStatusEvent;
use App\Support\DatabaseErrors;
use App\Support\IsoTimestamp;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class PatientService
{
    /**
     * Get a paginated list of patients filtered and sorted.
     *
     * @param  array<string, mixed>  $filters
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

        if (! empty($filters['gender'])) {
            $gender = trim((string) $filters['gender']);
            /** @var list<string> $allowedGenders */
            $allowedGenders = config('hospital.genders', ['male', 'female']);

            if (in_array($gender, $allowedGenders, true)) {
                $query->where('gender', $gender);
            }
        }

        if (! empty($filters['status'])) {
            $status = strtolower(trim((string) $filters['status']));
            /** @var list<string> $allowedStatuses */
            $allowedStatuses = config('hospital.patient_statuses', ['admitted', 'transferred', 'discharged']);

            if (in_array($status, $allowedStatuses, true)) {
                $query->where('status', $status);
            }
        }

        $direction = strtolower((string) ($filters['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy('full_name', $direction)->orderBy('patient_id', 'asc');

        $limit = isset($filters['per_page']) ? (int) $filters['per_page'] : $perPage;
        $page = isset($filters['page']) ? (int) $filters['page'] : null;

        return $query->paginate($limit, ['*'], 'page', $page)->withQueryString();
    }

    /**
     * Create a new patient record with optional initial admission status fields.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Patient
    {
        $status = ! empty($data['status']) ? strtolower(trim((string) $data['status'])) : 'admitted';
        $now = now()->utc()->startOfSecond();
        $admittedAt = ! empty($data['admitted_at'])
            ? IsoTimestamp::parseToUtcSecond((string) $data['admitted_at'])
            : ($status === 'admitted' ? $now : null);

        $transferDestination = $status === 'transferred' && isset($data['transfer_destination']) && trim((string) $data['transfer_destination']) !== ''
            ? trim((string) $data['transfer_destination'])
            : null;

        $statusNote = isset($data['status_note']) && trim((string) $data['status_note']) !== ''
            ? trim((string) $data['status_note'])
            : null;

        return Patient::create([
            'patient_id' => trim((string) $data['patient_id']),
            'full_name' => trim((string) $data['full_name']),
            'date_of_birth' => trim((string) $data['date_of_birth']),
            'gender' => trim((string) $data['gender']),
            'status' => $status,
            'admitted_at' => $admittedAt,
            'status_changed_at' => $status !== 'admitted' ? $now : null,
            'transfer_destination' => $transferDestination,
            'status_note' => $statusNote,
        ]);
    }

    /**
     * Update an existing patient's demographic record.
     *
     * @param  array<string, mixed>  $data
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
     * Record an append-only patient admission status transition and update current status fields.
     *
     * @param  array<string, mixed>  $data
     * @return array{patient: Patient, event: PatientStatusEvent}
     */
    public function changeStatus(string $patientId, Doctor $actor, array $data): array
    {
        return DB::transaction(function () use ($patientId, $actor, $data): array {
            $patient = Patient::where('patient_id', $patientId)->lockForUpdate()->firstOrFail();

            $fromStatus = $patient->status;
            $toStatus = strtolower(trim((string) $data['status']));
            $now = now()->utc()->startOfSecond();
            $effectiveAt = ! empty($data['effective_at'])
                ? IsoTimestamp::parseToUtcSecond((string) $data['effective_at'])
                : $now;

            $destination = $toStatus === 'transferred' && isset($data['transfer_destination']) && trim((string) $data['transfer_destination']) !== ''
                ? trim((string) $data['transfer_destination'])
                : null;

            $note = isset($data['status_note']) && trim((string) $data['status_note']) !== ''
                ? trim((string) $data['status_note'])
                : null;

            $event = PatientStatusEvent::create([
                'patient_id' => $patient->patient_id,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'effective_at' => $effectiveAt,
                'destination' => $destination,
                'note' => $note,
                'changed_by_doctor_id' => $actor->doctor_id,
                'created_at' => $now,
            ]);

            $updates = [
                'status' => $toStatus,
                'status_changed_at' => $effectiveAt,
                'transfer_destination' => $destination,
                'status_note' => $note,
            ];

            if ($toStatus === 'admitted') {
                $updates['admitted_at'] = $effectiveAt;
            }

            $patient->update($updates);
            $event->load(['changedBy' => fn ($q) => $q->withTrashed()]);

            return [
                'patient' => $patient->refresh(),
                'event' => $event,
            ];
        });
    }

    /**
     * Retrieve chronological append-only status transition history for a patient (newest first).
     *
     * @return Collection<int, PatientStatusEvent>
     */
    public function getStatusHistory(string $patientId): Collection
    {
        $patient = Patient::where('patient_id', $patientId)->firstOrFail();

        return PatientStatusEvent::query()
            ->where('patient_id', $patient->patient_id)
            ->with(['changedBy' => fn ($q) => $q->withTrashed()])
            ->orderBy('effective_at', 'desc')
            ->orderBy('event_id', 'desc')
            ->get();
    }

    /**
     * Delete a patient record, preventing deletion if clinical updates or status events exist.
     *
     * @throws CannotDeletePatientWithUpdatesException
     */
    public function delete(Patient $patient): void
    {
        try {
            if ($patient->clinicalUpdates()->exists() || $patient->statusEvents()->exists()) {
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
