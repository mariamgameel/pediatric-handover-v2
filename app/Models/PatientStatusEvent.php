<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PatientStatusEvent extends Model
{
    use HasUlids;

    protected $table = 'patient_status_events';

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
        'from_status',
        'to_status',
        'effective_at',
        'destination',
        'note',
        'changed_by_doctor_id',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_at' => 'datetime',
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
            throw new LogicException('Patient status events are immutable and cannot be modified.');
        });

        static::deleting(function (): void {
            throw new LogicException('Patient status events are retained permanently and cannot be deleted.');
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
