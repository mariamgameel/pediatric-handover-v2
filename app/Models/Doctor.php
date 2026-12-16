<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\AuditService;
use Database\Factories\DoctorFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use InvalidArgumentException;
use Laravel\Sanctum\HasApiTokens;

class Doctor extends Authenticatable
{
    /** @use HasFactory<DoctorFactory> */
    use HasApiTokens;
    use HasFactory;
    use Notifiable;
    use SoftDeletes;

    protected $table = 'doctors';

    protected $primaryKey = 'doctor_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'doctor_id',
        'full_name',
        'email',
        'password',
        'google_id',
        'phone_number',
        'profile_image',
        'last_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'last_login_at' => 'datetime',
            'approved_at' => 'datetime',
            'is_admin' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $doctor): void {
            if ($doctor->isDirty('doctor_id')) {
                throw new InvalidArgumentException('doctor_id is immutable and cannot be updated.');
            }
        });

        static::deleted(function (self $doctor): void {
            $deletedAt = ($doctor->deleted_at ?? now())->copy()->utc()->startOfSecond();

            $doctor->tokens()->delete();
            $doctor->deviceTokens()->delete();

            // Remove shifts that have not started yet
            $doctor->shifts()
                ->where('starts_at', '>=', $deletedAt)
                ->delete();

            // Truncate any in-progress shifts to the deletion time in the same transaction
            // and record the old and new values in the audit log.
            $inProgressShifts = $doctor->shifts()
                ->where('starts_at', '<', $deletedAt)
                ->where('ends_at', '>', $deletedAt)
                ->lockForUpdate()
                ->get();

            if ($inProgressShifts->isNotEmpty()) {
                $auditService = app(AuditService::class);
                $request = app()->bound('request') ? request() : null;
                $actor = $request?->user();
                $actorDoctorId = $actor instanceof self ? $actor->doctor_id : null;
                $ipAddress = $request?->ip();

                foreach ($inProgressShifts as $shift) {
                    $oldSnapshot = $shift->toAuditSnapshot();
                    $shift->forceFill(['ends_at' => $deletedAt])->save();

                    $auditService->record(
                        event: 'admin.shift.updated',
                        actorDoctorId: $actorDoctorId,
                        targetType: 'doctor_shift',
                        targetId: $shift->id,
                        metadata: [
                            'reason' => 'doctor_deactivated',
                            'old' => $oldSnapshot,
                            'new' => $shift->toAuditSnapshot(),
                        ],
                        ipAddress: $ipAddress,
                    );
                }
            }
        });
    }

    /**
     * @return HasMany<ClinicalUpdate, $this>
     */
    public function clinicalUpdates(): HasMany
    {
        return $this->hasMany(ClinicalUpdate::class, 'doctor_id', 'doctor_id');
    }

    /**
     * @return HasMany<DoctorDeviceToken, $this>
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DoctorDeviceToken::class, 'doctor_id', 'doctor_id');
    }

    /**
     * @return HasMany<DoctorShift, $this>
     */
    public function shifts(): HasMany
    {
        return $this->hasMany(DoctorShift::class, 'doctor_id', 'doctor_id');
    }

    /**
     * Get the doctor's display name.
     *
     * @return Attribute<string, never>
     */
    protected function displayName(): Attribute
    {
        return Attribute::make(
            get: fn (): string => $this->trashed()
                ? "{$this->full_name} (deleted)"
                : (string) $this->full_name,
        );
    }

    /**
     * Normalize email addresses to trimmed lowercase on assignment.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => strtolower(trim($value)),
        );
    }

    /**
     * Determine whether the doctor account has been approved by an administrator.
     */
    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /**
     * Explicitly approve the doctor account.
     */
    public function approve(): self
    {
        $this->forceFill(['approved_at' => now()])->save();

        return $this;
    }

    /**
     * Determine whether the doctor has administrator privileges.
     */
    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    /**
     * Explicitly grant administrator privileges to the doctor.
     */
    public function makeAdmin(): self
    {
        $this->forceFill([
            'is_admin' => true,
            'approved_at' => $this->approved_at ?? now(),
        ])->save();

        return $this;
    }
}
