<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Doctors\ListDoctorDirectoryRequest;
use App\Http\Resources\DoctorDirectoryResource;
use App\Models\Doctor;
use App\Services\DoctorDirectoryService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class DoctorDirectoryController extends Controller
{
    public function __construct(
        protected DoctorDirectoryService $doctorDirectoryService,
    ) {
    }

    /**
     * List minimal doctor directory entries for clinical update author filtering.
     *
     * Returns only doctor_id, full_name, and is_deactivated for approved doctors
     * (including deactivated historical authors). Pending accounts are excluded.
     *
     * @response 200 {
     *   "success": true,
     *   "message": null,
     *   "data": [
     *     {
     *       "doctor_id": "DOC-10001",
     *       "full_name": "Dr. Sarah Connor",
     *       "is_deactivated": false
     *     }
     *   ],
     *   "meta": {
     *     "current_page": 1,
     *     "per_page": 20,
     *     "total": 1,
     *     "last_page": 1
     *   }
     * }
     * @response 401 {
     *   "success": false,
     *   "message": "Unauthenticated.",
     *   "error": { "code": "unauthenticated" }
     * }
     * @response 422 {
     *   "success": false,
     *   "message": "Validation failed.",
     *   "error": { "code": "validation_failed" }
     * }
     * @response 429 {
     *   "success": false,
     *   "message": "Too many requests.",
     *   "error": { "code": "too_many_requests" }
     * }
     */
    public function index(ListDoctorDirectoryRequest $request): JsonResponse
    {
        Gate::authorize('viewDirectory', Doctor::class);

        $filters = $request->validated();
        $perPage = (int) ($filters['per_page'] ?? 20);

        $paginator = $this->doctorDirectoryService->paginate($filters, $perPage);

        /** @var list<array<string, mixed>> $items */
        $items = DoctorDirectoryResource::collection($paginator->items())->resolve();

        $meta = [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];

        return ApiResponse::success($items, null, 200, $meta);
    }
}
