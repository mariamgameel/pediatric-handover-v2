<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'patient_id',
        'full_name',
        'date_of_birth',
        'gender',
        'status',
        'admitted_at',
        'status_changed_at',
        'transfer_destination',
        'status_note',
    ];

    /**
     * Default attribute values for newly instantiated models.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'admitted',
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
}
