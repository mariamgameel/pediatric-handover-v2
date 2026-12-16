<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DoctorDeviceTokenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DoctorDeviceToken extends Model
{
    /** @use HasFactory<DoctorDeviceTokenFactory> */
    use HasFactory;

    public const PLATFORMS = ['android', 'ios', 'web'];

    protected $table = 'doctor_device_tokens';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'doctor_id',
        'token_hash',
        'token',
        'platform',
        'device_name',
        'last_used_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'token',
        'token_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id', 'doctor_id');
    }

    /**
     * Compute the deterministic SHA-256 hash used to index and deduplicate FCM tokens.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', trim($token));
    }
}
