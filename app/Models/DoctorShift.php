<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DoctorShiftFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DoctorShift extends Model
{
    /** @use HasFactory<DoctorShiftFactory> */
    use HasFactory;
    use HasUlids;

    public const TYPES = ['morning', 'evening', 'night', 'custom'];

    protected $table = 'doctor_shifts';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'doctor_id',
        'starts_at',
        'ends_at',
        'type',
        'notes',
        'series_id',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['id'];
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id', 'doctor_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'created_by', 'doctor_id')->withTrashed();
    }

    /**
     * Snapshot fields recorded in audit logs (old/new values).
     *
     * @return array{
     *     doctor_id: string,
     *     type: string,
     *     starts_at: ?string,
     *     ends_at: ?string,
     *     notes: ?string,
     *     series_id: ?string
     * }
     */
    public function toAuditSnapshot(): array
    {
        return [
            'doctor_id' => (string) $this->doctor_id,
            'type' => (string) $this->type,
            'starts_at' => $this->starts_at?->copy()->utc()->toIso8601ZuluString(),
            'ends_at' => $this->ends_at?->copy()->utc()->toIso8601ZuluString(),
            'notes' => $this->notes,
            'series_id' => $this->series_id,
        ];
    }
}
