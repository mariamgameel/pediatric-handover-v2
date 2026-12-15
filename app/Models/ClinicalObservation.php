<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ClinicalObservation extends Model
{
    use HasUlids;

    protected $table = 'clinical_observations';

    protected $primaryKey = 'observation_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'observation_id',
        'update_id',
        'patient_id',
        'doctor_id',
        'type',
        'value',
        'unit',
        'observed_at',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'observed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['observation_id'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Clinical observations are immutable and cannot be modified.');
        });

        static::deleting(function (): void {
            throw new LogicException('Clinical observations are retained permanently and cannot be deleted.');
        });
    }

    /**
     * @return BelongsTo<ClinicalUpdate, $this>
     */
    public function clinicalUpdate(): BelongsTo
    {
        return $this->belongsTo(ClinicalUpdate::class, 'update_id', 'update_id');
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
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id', 'doctor_id')->withTrashed();
    }
}
