<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CannotDeletePatientWithUpdatesException;
use App\Exceptions\ClinicalProfileConflictException;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientClinicalProfileEvent;
use App\Models\PatientStatusEvent;
use App\Support\DatabaseErrors;
use App\Support\IsoTimestamp;
use App\Support\PatientRules;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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
        $query = Patient::query()
            ->with(['responsibleDoctor' => fn ($q) => $q->withTrashed()]);

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $escapedTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);

            $query->where(function ($subQuery) use ($escapedTerm): void {
                $subQuery->whereRaw("patient_id LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("full_name LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("file_number LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"])
                    ->orWhereRaw("bed_number LIKE ? ESCAPE '!'", ["%{$escapedTerm}%"]);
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

        $paginator = $query->paginate($limit, ['*'], 'page', $page)->withQueryString();
        $this->hydrateClinicalProfileMeta($paginator->items());

        return $paginator;
    }

    /**
     * Find a patient by patient_id and hydrate clinical profile metadata (responsible doctor,
     * latest weight observation, and latest clinical profile event ID).
     */
    public function findOrFail(string $patientId): Patient
    {
        $patient = Patient::query()
            ->with(['responsibleDoctor' => fn ($q) => $q->withTrashed()])
            ->where('patient_id', $patientId)
            ->firstOrFail();

        return $this->hydratePatient($patient);
    }

    /**
     * Hydrate a single patient's clinical profile metadata without N+1 queries.
     */
    public function hydratePatient(Patient $patient): Patient
    {
        $this->hydrateClinicalProfileMeta([$patient]);

        return $patient;
    }

    /**
     * Batch-hydrate latest weight observation (respecting correction semantics) and
     * latest clinical profile event ID for a list of patients.
     *
     * @param  iterable<Patient>  $patients
     */
    public function hydrateClinicalProfileMeta(iterable $patients): void
    {
        /** @var list<Patient> $list */
        $list = [];
        $patientIds = [];

        foreach ($patients as $patient) {
            $list[] = $patient;
            $patientIds[] = $patient->patient_id;
        }

        if ($list === []) {
            return;
        }

        $uniqueIds = array_values(array_unique($patientIds));

        // Ensure responsibleDoctor relation is loaded in batch if missing
        $missingResponsible = array_values(array_filter(
            $list,
            static fn (Patient $p): bool => $p->responsible_doctor_id !== null && ! $p->relationLoaded('responsibleDoctor')
        ));
        if ($missingResponsible !== []) {
            (new Collection($missingResponsible))->load(['responsibleDoctor' => fn ($q) => $q->withTrashed()]);
        }

        // 1. Batch-load latest clinical profile event ID per patient
        $latestEventRows = DB::table('patient_clinical_profile_events')
            ->select(['patient_id', 'event_id'])
            ->whereIn('patient_id', $uniqueIds)
            ->orderBy('created_at', 'desc')
            ->orderBy('event_id', 'desc')
            ->get();

        /** @var array<string, string> $lastEventByPatient */
        $lastEventByPatient = [];
        foreach ($latestEventRows as $row) {
            $pid = (string) $row->patient_id;
            if (! isset($lastEventByPatient[$pid])) {
                $lastEventByPatient[$pid] = (string) $row->event_id;
            }
        }

        // 2. Batch-load latest eligible weight observation per patient:
        //    - An original update's weight is excluded if ANY correction of it has a weight observation.
        //    - If an original update has multiple weight-bearing corrections, ONLY the most recently
        //      created weight-bearing correction (created_at DESC, update_id DESC) is eligible.
        //    - If an original update was corrected WITHOUT a weight observation, it remains eligible
        //      with source_corrected = true.
        $weightRows = DB::table('clinical_observations as o')
            ->join('clinical_updates as u', 'u.update_id', '=', 'o.update_id')
            ->whereIn('o.patient_id', $uniqueIds)
            ->where('o.type', 'weight')
            ->where(function ($query): void {
                $query->where(function ($orig): void {
                    $orig->whereNull('u.corrects_update_id')
                        ->whereNotExists(function ($sub): void {
                            $sub->selectRaw('1')
                                ->from('clinical_updates as cw')
                                ->join('clinical_observations as cow', 'cow.update_id', '=', 'cw.update_id')
                                ->whereColumn('cw.corrects_update_id', 'u.update_id')
                                ->where('cow.type', 'weight');
                        });
                })->orWhere(function ($corr): void {
                    $corr->whereNotNull('u.corrects_update_id')
                        ->whereNotExists(function ($sub): void {
                            $sub->selectRaw('1')
                                ->from('clinical_updates as c2')
                                ->join('clinical_observations as co2', 'co2.update_id', '=', 'c2.update_id')
                                ->whereColumn('c2.corrects_update_id', 'u.corrects_update_id')
                                ->where('co2.type', 'weight')
                                ->where(function ($later): void {
                                    $later->whereColumn('c2.created_at', '>', 'u.created_at')
                                        ->orWhere(function ($tie): void {
                                            $tie->whereColumn('c2.created_at', '=', 'u.created_at')
                                                ->whereColumn('c2.update_id', '>', 'u.update_id');
                                        });
                                });
                        });
                });
            })
            ->select([
                'o.observation_id',
                'o.update_id',
                'o.patient_id',
                'o.value',
                'o.unit',
                'o.observed_at',
                DB::raw(
                    'CASE WHEN u.corrects_update_id IS NULL AND EXISTS ('
                    . 'SELECT 1 FROM clinical_updates as cc WHERE cc.corrects_update_id = u.update_id'
                    . ') THEN 1 ELSE 0 END as source_corrected'
                ),
            ])
            ->orderBy('o.observed_at', 'desc')
            ->orderBy('o.observation_id', 'desc')
            ->get();

        /** @var array<string, array{observation_id: string, update_id: string, value: float, unit: string, observed_at: string, source_corrected: bool}> $latestWeightByPatient */
        $latestWeightByPatient = [];
        foreach ($weightRows as $row) {
            $pid = (string) $row->patient_id;
            if (! isset($latestWeightByPatient[$pid])) {
                $latestWeightByPatient[$pid] = [
                    'observation_id' => (string) $row->observation_id,
                    'update_id' => (string) $row->update_id,
                    'value' => round((float) $row->value, 2),
                    'unit' => (string) $row->unit,
                    'observed_at' => Carbon::parse((string) $row->observed_at, 'UTC')->toIso8601ZuluString(),
                    'source_corrected' => (bool) $row->source_corrected,
                ];
            }
        }

        foreach ($list as $patient) {
            $pid = $patient->patient_id;
            $patient->hydratedLastClinicalProfileEventId = $lastEventByPatient[$pid] ?? null;
            $patient->hasHydratedLastClinicalProfileEventId = true;
            $patient->hydratedLatestWeight = $latestWeightByPatient[$pid] ?? null;
            $patient->hasHydratedLatestWeight = true;
        }
    }

    /**
     * Create a new patient record with optional initial admission status and clinical profile fields.
     *
     * When any non-default clinical profile value is provided, an initial immutable history event
     * is written in the same transaction; an actor doctor is required in that case.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?Doctor $actor = null): Patient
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

        $fileNumber = PatientRules::normalizeNullableString($data['file_number'] ?? null);
        $bedNumber = PatientRules::normalizeNullableString($data['bed_number'] ?? null);
        $mainDiagnosis = PatientRules::normalizeNullableString($data['main_diagnosis'] ?? null);
        $associatedDiagnoses = PatientRules::normalizeStringList($data['associated_diagnoses'] ?? []);
        $rawAllergyStatus = isset($data['allergy_status']) && is_string($data['allergy_status'])
            ? strtolower(trim($data['allergy_status']))
            : '';
        $allergyStatus = $rawAllergyStatus !== '' ? $rawAllergyStatus : 'unknown';
        $allergies = PatientRules::normalizeStringList($data['allergies'] ?? []);
        $responsibleDoctorId = PatientRules::normalizeNullableString($data['responsible_doctor_id'] ?? null);

        if ($allergyStatus === 'has_allergies' && $allergies === []) {
            throw ValidationException::withMessages([
                'allergies' => ['At least one allergy is required when allergy_status is has_allergies.'],
            ]);
        }

        if ($allergyStatus !== 'has_allergies' && $allergies !== []) {
            throw ValidationException::withMessages([
                'allergies' => ['Allergies must be empty unless allergy_status is has_allergies.'],
            ]);
        }

        $defaults = [
            'file_number' => null,
            'bed_number' => null,
            'main_diagnosis' => null,
            'associated_diagnoses' => [],
            'allergy_status' => 'unknown',
            'allergies' => [],
            'responsible_doctor_id' => null,
        ];

        $clinicalValues = [
            'file_number' => $fileNumber,
            'bed_number' => $bedNumber,
            'main_diagnosis' => $mainDiagnosis,
            'associated_diagnoses' => $associatedDiagnoses,
            'allergy_status' => $allergyStatus,
            'allergies' => $allergies,
            'responsible_doctor_id' => $responsibleDoctorId,
        ];

        $changedFields = [];
        $oldValues = [];
        $newValues = [];

        foreach (PatientRules::CLINICAL_PROFILE_FIELDS as $field) {
            if ($clinicalValues[$field] !== $defaults[$field]) {
                $changedFields[] = $field;
                $oldValues[$field] = $defaults[$field];
                $newValues[$field] = $clinicalValues[$field];
            }
        }

        if ($changedFields !== [] && $actor === null) {
            throw new InvalidArgumentException(
                'An actor doctor is required when creating a patient with clinical profile values.'
            );
        }

        return DB::transaction(function () use (
            $data,
            $status,
            $now,
            $admittedAt,
            $transferDestination,
            $statusNote,
            $clinicalValues,
            $responsibleDoctorId,
            $changedFields,
            $oldValues,
            $newValues,
            $actor,
        ): Patient {
            if ($responsibleDoctorId !== null) {
                $this->assertActiveDoctor($responsibleDoctorId);
            }

            $patient = Patient::create([
                'patient_id' => trim((string) $data['patient_id']),
                'file_number' => $clinicalValues['file_number'],
                'bed_number' => $clinicalValues['bed_number'],
                'full_name' => trim((string) $data['full_name']),
                'date_of_birth' => trim((string) $data['date_of_birth']),
                'gender' => trim((string) $data['gender']),
                'status' => $status,
                'admitted_at' => $admittedAt,
                'status_changed_at' => $status !== 'admitted' ? $now : null,
                'transfer_destination' => $transferDestination,
                'status_note' => $statusNote,
                'main_diagnosis' => $clinicalValues['main_diagnosis'],
                'associated_diagnoses' => $clinicalValues['associated_diagnoses'],
                'allergy_status' => $clinicalValues['allergy_status'],
                'allergies' => $clinicalValues['allergies'],
                'responsible_doctor_id' => $clinicalValues['responsible_doctor_id'],
            ]);

            $initialEvent = null;
            if ($changedFields !== [] && $actor !== null) {
                $initialEvent = PatientClinicalProfileEvent::create([
                    'patient_id' => $patient->patient_id,
                    'changed_by_doctor_id' => $actor->doctor_id,
                    'changed_fields' => $changedFields,
                    'old_values' => $oldValues,
                    'new_values' => $newValues,
                    'created_at' => $now,
                ]);
            }

            $patient->load(['responsibleDoctor' => fn ($q) => $q->withTrashed()]);
            $patient->initialClinicalProfileEvent = $initialEvent;
            $patient->hydratedLastClinicalProfileEventId = $initialEvent?->event_id;
            $patient->hasHydratedLastClinicalProfileEventId = true;
            $patient->hydratedLatestWeight = null;
            $patient->hasHydratedLatestWeight = true;

            return $patient;
        });
    }

    /**
     * Update an existing patient's demographic record (Admin only).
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

        $patient->load(['responsibleDoctor' => fn ($q) => $q->withTrashed()]);

        return $this->hydratePatient($patient);
    }

    /**
     * Update clinical profile fields for a patient with optimistic concurrency control
     * (`last_event_id` checked inside a row-locked transaction) and append-only change history.
     *
     * @param  array<string, mixed>  $data
     * @return array{patient: Patient, event: ?PatientClinicalProfileEvent}
     */
    public function updateClinicalProfile(string $patientId, Doctor $actor, array $data): array
    {
        return DB::transaction(function () use ($patientId, $actor, $data): array {
            $patient = Patient::where('patient_id', $patientId)->lockForUpdate()->firstOrFail();

            $currentLastEventId = PatientClinicalProfileEvent::query()
                ->where('patient_id', $patient->patient_id)
                ->orderBy('created_at', 'desc')
                ->orderBy('event_id', 'desc')
                ->value('event_id');
            $currentLastEventId = is_string($currentLastEventId) ? $currentLastEventId : null;

            $expectedLastEventId = array_key_exists('last_event_id', $data) && is_string($data['last_event_id']) && trim($data['last_event_id']) !== ''
                ? trim($data['last_event_id'])
                : null;

            if ($currentLastEventId !== $expectedLastEventId) {
                throw new ClinicalProfileConflictException(currentLastEventId: $currentLastEventId);
            }

            $currentValues = [
                'file_number' => $patient->file_number,
                'bed_number' => $patient->bed_number,
                'main_diagnosis' => $patient->main_diagnosis,
                'associated_diagnoses' => PatientRules::normalizeStringList($patient->associated_diagnoses ?? []),
                'allergy_status' => (string) ($patient->allergy_status ?? 'unknown'),
                'allergies' => PatientRules::normalizeStringList($patient->allergies ?? []),
                'responsible_doctor_id' => $patient->responsible_doctor_id,
            ];

            $nextValues = $currentValues;

            if (array_key_exists('file_number', $data)) {
                $nextValues['file_number'] = PatientRules::normalizeNullableString($data['file_number']);
            }
            if (array_key_exists('bed_number', $data)) {
                $nextValues['bed_number'] = PatientRules::normalizeNullableString($data['bed_number']);
            }
            if (array_key_exists('main_diagnosis', $data)) {
                $nextValues['main_diagnosis'] = PatientRules::normalizeNullableString($data['main_diagnosis']);
            }
            if (array_key_exists('associated_diagnoses', $data)) {
                $nextValues['associated_diagnoses'] = PatientRules::normalizeStringList($data['associated_diagnoses']);
            }

            $hasAllergyStatusKey = array_key_exists('allergy_status', $data);
            $hasAllergiesKey = array_key_exists('allergies', $data);

            $nextAllergyStatus = $hasAllergyStatusKey
                ? strtolower(trim((string) $data['allergy_status']))
                : $currentValues['allergy_status'];

            $incomingAllergies = $hasAllergiesKey
                ? PatientRules::normalizeStringList($data['allergies'])
                : $currentValues['allergies'];

            if ($nextAllergyStatus === 'has_allergies') {
                if ($incomingAllergies === []) {
                    throw ValidationException::withMessages([
                        'allergies' => ['At least one allergy is required when allergy_status is has_allergies.'],
                    ]);
                }
                $nextValues['allergy_status'] = 'has_allergies';
                $nextValues['allergies'] = $incomingAllergies;
            } else {
                if ($currentValues['allergy_status'] === 'has_allergies') {
                    // Explicit allergies: [] is required; never auto-clear recorded allergies.
                    $isExplicitEmptyArray = $hasAllergiesKey
                        && is_array($data['allergies'])
                        && count($data['allergies']) === 0;

                    if (! $isExplicitEmptyArray) {
                        throw ValidationException::withMessages([
                            'allergies' => ['Changing allergy_status from has_allergies requires explicitly sending allergies as an empty list ([]).'],
                        ]);
                    }
                } elseif ($hasAllergiesKey && $incomingAllergies !== []) {
                    throw ValidationException::withMessages([
                        'allergies' => ['Allergies must be empty unless allergy_status is has_allergies.'],
                    ]);
                }

                $nextValues['allergy_status'] = $nextAllergyStatus;
                $nextValues['allergies'] = [];
            }

            if (array_key_exists('responsible_doctor_id', $data)) {
                $nextResponsibleId = PatientRules::normalizeNullableString($data['responsible_doctor_id']);
                if ($nextResponsibleId !== null) {
                    $this->assertActiveDoctor($nextResponsibleId);
                }
                $nextValues['responsible_doctor_id'] = $nextResponsibleId;
            }

            $changedFields = [];
            $oldValues = [];
            $newValues = [];
            $updatePayload = [];

            foreach (PatientRules::CLINICAL_PROFILE_FIELDS as $field) {
                if ($nextValues[$field] !== $currentValues[$field]) {
                    $changedFields[] = $field;
                    $oldValues[$field] = $currentValues[$field];
                    $newValues[$field] = $nextValues[$field];
                    $updatePayload[$field] = $nextValues[$field];
                }
            }

            if ($changedFields === []) {
                $patient->load(['responsibleDoctor' => fn ($q) => $q->withTrashed()]);

                return [
                    'patient' => $this->hydratePatient($patient),
                    'event' => null,
                ];
            }

            $now = now()->utc()->startOfSecond();

            $patient->update($updatePayload);

            $event = PatientClinicalProfileEvent::create([
                'patient_id' => $patient->patient_id,
                'changed_by_doctor_id' => $actor->doctor_id,
                'changed_fields' => $changedFields,
                'old_values' => $oldValues,
                'new_values' => $newValues,
                'created_at' => $now,
            ]);

            $event->load(['changedBy' => fn ($q) => $q->withTrashed()]);

            $freshPatient = $patient->refresh();
            $freshPatient->load(['responsibleDoctor' => fn ($q) => $q->withTrashed()]);
            $this->hydratePatient($freshPatient);

            return [
                'patient' => $freshPatient,
                'event' => $event,
            ];
        });
    }

    /**
     * Retrieve chronological append-only clinical profile change history for a patient (newest first).
     *
     * @return Collection<int, PatientClinicalProfileEvent>
     */
    public function getClinicalProfileHistory(string $patientId): Collection
    {
        $patient = Patient::where('patient_id', $patientId)->firstOrFail();

        return PatientClinicalProfileEvent::query()
            ->where('patient_id', $patient->patient_id)
            ->with(['changedBy' => fn ($q) => $q->withTrashed()])
            ->orderBy('created_at', 'desc')
            ->orderBy('event_id', 'desc')
            ->get();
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

            $freshPatient = $patient->refresh();
            $freshPatient->load(['responsibleDoctor' => fn ($q) => $q->withTrashed()]);
            $this->hydratePatient($freshPatient);

            return [
                'patient' => $freshPatient,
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
     * Delete a patient record, preventing deletion if clinical updates, status events,
     * or clinical profile history events exist.
     *
     * @throws CannotDeletePatientWithUpdatesException
     */
    public function delete(Patient $patient): void
    {
        try {
            if (
                $patient->clinicalUpdates()->exists()
                || $patient->statusEvents()->exists()
                || $patient->clinicalProfileEvents()->exists()
            ) {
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

    /**
     * Lock and verify that the target doctor exists, is approved, and is not soft-deleted.
     */
    private function assertActiveDoctor(string $doctorId): void
    {
        $doctor = Doctor::withTrashed()
            ->where('doctor_id', $doctorId)
            ->lockForUpdate()
            ->first();

        if ($doctor === null || $doctor->trashed() || ! $doctor->isApproved()) {
            throw ValidationException::withMessages([
                'responsible_doctor_id' => ['The selected responsible doctor must be an active approved doctor.'],
            ]);
        }
    }
}
