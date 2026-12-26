<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\IdempotencyKeyConflictException;
use App\Models\ClinicalObservation;
use App\Models\ClinicalUpdate;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\DatabaseErrors;
use App\Support\DecimalValue;
use App\Support\IsoTimestamp;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ClinicalUpdateService
{
    /**
     * Create a new clinical update (with optional observations and urgency marker) or replay an idempotent request.
     *
     * @param  array<string, mixed>  $data
     * @return array{update: ClinicalUpdate, replayed: bool}
     *
     * @throws ValidationException
     * @throws IdempotencyKeyConflictException
     */
    public function create(Doctor $author, string $patientId, array $data, ?string $idempotencyKey = null): array
    {
        return DB::transaction(function () use ($author, $patientId, $data, $idempotencyKey): array {
            $patient = Patient::where('patient_id', $patientId)->firstOrFail();

            $content = isset($data['content']) && is_string($data['content']) && trim($data['content']) !== ''
                ? trim($data['content'])
                : null;
            $correctsUpdateId = ! empty($data['corrects_update_id']) ? (string) $data['corrects_update_id'] : null;
            $isUrgent = (bool) ($data['is_urgent'] ?? false);
            $urgencyReason = $isUrgent && isset($data['urgency_reason']) && trim((string) $data['urgency_reason']) !== ''
                ? trim((string) $data['urgency_reason'])
                : null;

            /** @var list<array{type: string, value: numeric-string|int|float, unit: string, observed_at?: string|null}> $incomingObservations */
            $incomingObservations = isset($data['observations']) && is_array($data['observations'])
                ? array_values($data['observations'])
                : [];

            $originalWeightObservedAt = $this->resolveOriginalWeightObservedAt($correctsUpdateId);

            if ($idempotencyKey !== null) {
                $existing = ClinicalUpdate::with(['doctor' => fn ($q) => $q->withTrashed(), 'observations'])
                    ->where('doctor_id', $author->doctor_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    if ($this->payloadMatchesExisting(
                        $existing,
                        $patient->patient_id,
                        $content,
                        $correctsUpdateId,
                        $isUrgent,
                        $urgencyReason,
                        $incomingObservations,
                        $originalWeightObservedAt,
                    )) {
                        return ['update' => $existing, 'replayed' => true];
                    }

                    throw new IdempotencyKeyConflictException();
                }
            }

            if ($correctsUpdateId !== null) {
                $original = ClinicalUpdate::where('update_id', $correctsUpdateId)->first();

                if ($original === null) {
                    throw ValidationException::withMessages([
                        'corrects_update_id' => ['The referenced clinical update does not exist.'],
                    ]);
                }

                if ($original->patient_id !== $patient->patient_id) {
                    throw ValidationException::withMessages([
                        'corrects_update_id' => ['The referenced update does not belong to this patient.'],
                    ]);
                }

                if ($original->corrects_update_id !== null) {
                    throw ValidationException::withMessages([
                        'corrects_update_id' => ['A correction cannot correct another correction. Please correct the original update.'],
                    ]);
                }

                Gate::forUser($author)->authorize('correct', $original);
            }

            try {
                $now = now()->utc()->startOfSecond();

                $update = new ClinicalUpdate();
                $update->patient_id = $patient->patient_id;
                $update->doctor_id = $author->doctor_id;
                $update->content = $content;
                $update->corrects_update_id = $correctsUpdateId;
                $update->is_urgent = $isUrgent;
                $update->urgency_reason = $urgencyReason;
                $update->idempotency_key = $idempotencyKey;
                $update->created_at = $now;
                $update->updated_at = $now;
                $update->save();

                foreach ($incomingObservations as $obs) {
                    $obsType = strtolower(trim((string) $obs['type']));
                    if (! empty($obs['observed_at'])) {
                        $observedAt = IsoTimestamp::parseToUtcSecond((string) $obs['observed_at']);
                    } elseif ($correctsUpdateId !== null && $obsType === 'weight' && $originalWeightObservedAt !== null) {
                        $observedAt = $originalWeightObservedAt->copy();
                    } else {
                        $observedAt = $now;
                    }

                    ClinicalObservation::create([
                        'update_id' => $update->update_id,
                        'patient_id' => $patient->patient_id,
                        'doctor_id' => $author->doctor_id,
                        'type' => $obsType,
                        'value' => DecimalValue::formatTwoDecimals($obs['value']),
                        'unit' => trim((string) $obs['unit']),
                        'observed_at' => $observedAt,
                        'created_at' => $now,
                    ]);
                }

                $update->load([
                    'doctor' => fn ($q) => $q->withTrashed(),
                    'observations' => fn ($q) => $q->orderBy('observation_id', 'asc'),
                ]);

                return ['update' => $update, 'replayed' => false];
            } catch (QueryException $e) {
                if ($idempotencyKey !== null && DatabaseErrors::isUniqueConstraintViolation($e)) {
                    $existing = ClinicalUpdate::with(['doctor' => fn ($q) => $q->withTrashed(), 'observations'])
                        ->where('doctor_id', $author->doctor_id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing !== null) {
                        if ($this->payloadMatchesExisting(
                            $existing,
                            $patient->patient_id,
                            $content,
                            $correctsUpdateId,
                            $isUrgent,
                            $urgencyReason,
                            $incomingObservations,
                            $originalWeightObservedAt,
                        )) {
                            return ['update' => $existing, 'replayed' => true];
                        }

                        throw new IdempotencyKeyConflictException();
                    }
                }

                throw $e;
            }
        });
    }

    /**
     * Get cursor-paginated updates for a patient.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<ClinicalUpdate>
     */
    public function paginateForPatient(string $patientId, array $filters): CursorPaginator
    {
        $patient = Patient::where('patient_id', $patientId)->firstOrFail();

        $query = ClinicalUpdate::query()
            ->where('patient_id', $patient->patient_id)
            ->with([
                'doctor' => fn ($q) => $q->withTrashed(),
                'observations' => fn ($q) => $q->orderBy('observation_id', 'asc'),
            ])
            ->withCount('corrections');

        if (! empty($filters['since'])) {
            $since = Carbon::parse((string) $filters['since']);
            $query->where('created_at', '>', $since);
        }

        if (! empty($filters['doctor_id'])) {
            $query->where('doctor_id', (string) $filters['doctor_id']);
        }

        if (! empty($filters['urgent_only'])) {
            $query->where('is_urgent', true);
        }

        $query->orderBy('created_at', 'desc')->orderBy('update_id', 'desc');

        $perPage = (int) ($filters['per_page'] ?? 20);

        return $query->cursorPaginate($perPage);
    }

    /**
     * Get cursor-paginated recent updates across all patients for shift handover.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<ClinicalUpdate>
     */
    public function paginateRecent(array $filters): CursorPaginator
    {
        $query = ClinicalUpdate::query()
            ->with([
                'doctor' => fn ($q) => $q->withTrashed(),
                'patient',
                'observations' => fn ($q) => $q->orderBy('observation_id', 'asc'),
            ])
            ->withCount('corrections');

        if (! empty($filters['since'])) {
            $since = Carbon::parse((string) $filters['since']);
            $query->where('created_at', '>', $since);
        }

        if (! empty($filters['doctor_id'])) {
            $query->where('doctor_id', (string) $filters['doctor_id']);
        }

        if (! empty($filters['urgent_only'])) {
            $query->where('is_urgent', true);
        }

        $query->orderBy('created_at', 'desc')->orderBy('update_id', 'desc');

        $perPage = (int) ($filters['per_page'] ?? 20);

        return $query->cursorPaginate($perPage);
    }

    /**
     * Get a single clinical update by its ULID.
     */
    public function getUpdate(string $updateId): ClinicalUpdate
    {
        return ClinicalUpdate::with([
            'doctor' => fn ($q) => $q->withTrashed(),
            'observations' => fn ($q) => $q->orderBy('observation_id', 'asc'),
            'corrections' => fn ($q) => $q->with([
                'doctor' => fn ($dq) => $dq->withTrashed(),
                'observations' => fn ($oq) => $oq->orderBy('observation_id', 'asc'),
            ])->orderBy('created_at', 'asc'),
        ])->where('update_id', $updateId)->firstOrFail();
    }

    /**
     * Resolve the original update's weight observed_at timestamp (if any) so weight corrections
     * without an explicit observed_at inherit the original weight observation time.
     */
    private function resolveOriginalWeightObservedAt(?string $correctsUpdateId): ?Carbon
    {
        if ($correctsUpdateId === null) {
            return null;
        }

        $raw = ClinicalObservation::query()
            ->where('update_id', $correctsUpdateId)
            ->where('type', 'weight')
            ->orderBy('observed_at', 'desc')
            ->orderBy('observation_id', 'desc')
            ->value('observed_at');

        if ($raw === null) {
            return null;
        }

        return Carbon::parse((string) $raw)->utc()->startOfSecond();
    }

    /**
     * Verify whether an incoming create payload matches an existing idempotent clinical update,
     * including urgency markers and structured observations.
     *
     * @param  list<array<string, mixed>>  $incomingObservations
     */
    private function payloadMatchesExisting(
        ClinicalUpdate $existing,
        string $patientId,
        ?string $content,
        ?string $correctsUpdateId,
        bool $isUrgent,
        ?string $urgencyReason,
        array $incomingObservations,
        ?Carbon $originalWeightObservedAt = null,
    ): bool {
        if (
            $existing->patient_id !== $patientId
            || $existing->content !== $content
            || $existing->corrects_update_id !== $correctsUpdateId
            || (bool) $existing->is_urgent !== $isUrgent
            || $existing->urgency_reason !== $urgencyReason
        ) {
            return false;
        }

        $existingObs = $existing->observations->sortBy('observation_id')->values();
        if ($existingObs->count() !== count($incomingObservations)) {
            return false;
        }

        foreach ($incomingObservations as $idx => $obs) {
            /** @var ClinicalObservation $saved */
            $saved = $existingObs[$idx];
            $incomingType = strtolower(trim((string) ($obs['type'] ?? '')));
            $incomingValue = DecimalValue::formatTwoDecimals($obs['value'] ?? '0');
            $savedValue = DecimalValue::formatTwoDecimals($saved->value);
            $incomingUnit = trim((string) ($obs['unit'] ?? ''));

            if (
                $saved->type !== $incomingType
                || $savedValue !== $incomingValue
                || $saved->unit !== $incomingUnit
            ) {
                return false;
            }

            if (! empty($obs['observed_at'])) {
                $incomingObservedAt = IsoTimestamp::parseToUtcSecond((string) $obs['observed_at']);
                if (
                    $saved->observed_at === null
                    || ! $saved->observed_at->copy()->utc()->startOfSecond()->equalTo($incomingObservedAt)
                ) {
                    return false;
                }
            } else {
                $expectedDefaultObservedAt = ($correctsUpdateId !== null && $incomingType === 'weight' && $originalWeightObservedAt !== null)
                    ? $originalWeightObservedAt->copy()->utc()->startOfSecond()
                    : $existing->created_at?->copy()->utc()->startOfSecond();

                if (
                    $saved->observed_at !== null
                    && $expectedDefaultObservedAt !== null
                    && ! $saved->observed_at->copy()->utc()->startOfSecond()->equalTo($expectedDefaultObservedAt)
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
