<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    protected $table = 'patients';

    protected $primaryKey = 'patient_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * Non-persistent hydrated latest weight summary (derived from clinical_observations).
     *
     * @var array{observation_id: string, update_id: string, value: float, unit: string, observed_at: string, source_corrected: bool}|null
     */
    public ?array $hydratedLatestWeight = null;

    /**
     * Whether $hydratedLatestWeight has been populated for this instance.
     */
    public bool $hasHydratedLatestWeight = false;

    /**
     * Non-persistent hydrated latest clinical profile event ID (ULID or null).
     */
    public ?string $hydratedLastClinicalProfileEventId = null;

    /**
     * Whether $hydratedLastClinicalProfileEventId has been populated for this instance.
     */
    public bool $hasHydratedLastClinicalProfileEventId = false;

    /**
     * Initial clinical profile history event created during patient registration, if any.
     */
    public ?PatientClinicalProfileEvent $initialClinicalProfileEvent = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'patient_id',
        'file_number',
        'bed_number',
        'full_name',
        'date_of_birth',
        'gender',
        'status',
        'admitted_at',
        'status_changed_at',
        'transfer_destination',
        'status_note',
        'main_diagnosis',
        'associated_diagnoses',
        'allergy_status',
        'allergies',
        'responsible_doctor_id',
    ];

    /**
     * Default attribute values for newly instantiated models.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'admitted',
        'allergy_status' => 'unknown',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date:Y-m-d',
            'admitted_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'associated_diagnoses' => 'array',
            'allergies' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $patient): void {
            if ($patient->isDirty('patient_id')) {
                throw new InvalidArgumentException('patient_id is immutable and cannot be updated.');
            }
        });
    }

    /**
     * @return HasMany<ClinicalUpdate, $this>
     */
    public function clinicalUpdates(): HasMany
    {
        return $this->hasMany(ClinicalUpdate::class, 'patient_id', 'patient_id');
    }

    /**
     * @return HasMany<PatientStatusEvent, $this>
     */
    public function statusEvents(): HasMany
    {
        return $this->hasMany(PatientStatusEvent::class, 'patient_id', 'patient_id');
    }

    /**
     * @return HasMany<ClinicalObservation, $this>
     */
    public function clinicalObservations(): HasMany
    {
        return $this->hasMany(ClinicalObservation::class, 'patient_id', 'patient_id');
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function responsibleDoctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'responsible_doctor_id', 'doctor_id')->withTrashed();
    }

    /**
     * @return HasMany<PatientClinicalProfileEvent, $this>
     */
    public function clinicalProfileEvents(): HasMany
    {
        return $this->hasMany(PatientClinicalProfileEvent::class, 'patient_id', 'patient_id');
    }
}
