<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\ListAuditLogsRequest;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Services\AuditService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class AuditLogController extends Controller
{
    public function __construct(
        protected AuditService $auditService,
    ) {
    }

    /**
     * List and filter structured audit logs (Admin only).
     */
    public function index(ListAuditLogsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', AuditLog::class);

        $paginator = $this->auditService->paginate($request->validated());

        /** @var list<array<string, mixed>> $items */
        $items = AuditLogResource::collection($paginator->items())->resolve();

        $meta = [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];

        return ApiResponse::success($items, null, 200, $meta);
    }

    /**
     * Export filtered structured audit logs as a formula-safe CSV (Admin only).
     */
    public function export(ListAuditLogsRequest $request): Response
    {
        Gate::authorize('export', AuditLog::class);

        $filters = $request->validated();
        $result = $this->auditService->exportCsv($filters);

        // Record the export AFTER querying so it does not create recursive export entries
        $this->auditService->record(
            event: 'admin.audit.exported',
            actorDoctorId: $request->user()?->doctor_id,
            targetType: 'audit_log',
            targetId: null,
            metadata: [
                'exported_count' => $result['count'],
                'filters' => array_keys(array_filter(
                    $filters,
                    static fn (mixed $v): bool => $v !== null && $v !== ''
                )),
            ],
            ipAddress: $request->ip(),
        );

        $filename = 'audit-logs-' . now()->utc()->format('Ymd-His') . '.csv';

        return response($result['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
