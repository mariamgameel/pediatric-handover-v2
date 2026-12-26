<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PatientClinicalProfileEvent extends Model
{
    use HasUlids;

    protected $table = 'patient_clinical_profile_events';

    protected $primaryKey = 'event_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_id',
        'patient_id',
        'changed_by_doctor_id',
        'changed_fields',
        'old_values',
        'new_values',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['event_id'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Patient clinical profile events are immutable and cannot be modified.');
        });

        static::deleting(function (): void {
            throw new LogicException('Patient clinical profile events are retained permanently and cannot be deleted.');
        });
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id', 'patient_id');
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'changed_by_doctor_id', 'doctor_id')->withTrashed();
    }
}
