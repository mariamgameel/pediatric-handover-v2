<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Doctor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Minimal doctor representation for the author-filter directory.
 *
 * Never exposes email, phone number, admin status, or approval metadata.
 *
 * @mixin Doctor
 */
class DoctorDirectoryResource extends JsonResource
{
    /**
     * Disable data wrapping inside the resource itself
     * as our outer envelope handles the wrapping.
     *
     * @var string|null
     */
    public static $wrap = null;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'doctor_id' => $this->doctor_id,
            'full_name' => $this->full_name,
            'is_deactivated' => $this->trashed(),
        ];
    }
}
