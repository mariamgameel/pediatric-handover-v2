<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AuditLog extends Model
{
    use HasUlids;

    protected $table = 'audit_logs';

    protected $primaryKey = 'audit_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'audit_id',
        'event',
        'actor_doctor_id',
        'target_type',
        'target_id',
        'metadata',
        'ip_address',
        'request_id',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['audit_id'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Audit logs are immutable and cannot be modified.');
        });

        static::deleting(function (): void {
            throw new LogicException('Audit logs are retained permanently and cannot be deleted.');
        });
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'actor_doctor_id', 'doctor_id')->withTrashed();
    }
}
