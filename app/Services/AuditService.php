<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuditService
{
    /**
     * Metadata keys that must never be persisted to structured audit records.
     *
     * @var list<string>
     */
    private const BLOCKED_METADATA_KEYS = [
        'content',
        'clinical_content',
        'urgency_reason',
        'password',
        'current_password',
        'password_confirmation',
        'token',
        'id_token',
        'full_name',
        'patient_name',
        'email',
        'phone_number',
        'date_of_birth',
        'note',
        'status_note',
        'destination',
        'transfer_destination',
    ];

    /**
     * Record a minimized audit event in both the immutable audit_logs table and daily audit log file.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $event,
        ?string $actorDoctorId = null,
        ?string $targetType = null,
        ?string $targetId = null,
        array $metadata = [],
        ?string $ipAddress = null,
        ?string $requestId = null,
        string $level = 'info',
    ): ?AuditLog {
        $sanitizedMetadata = $this->sanitizeMetadata($metadata);
        $resolvedRequestId = $requestId ?? (is_string(Context::get('request_id')) ? Context::get('request_id') : null);
        $resolvedIp = $ipAddress;

        if ($resolvedIp === null && ! app()->runningInConsole()) {
            try {
                $resolvedIp = request()?->ip();
            } catch (Throwable) {
                $resolvedIp = null;
            }
        }

        $logContext = array_filter([
            'doctor_id' => $actorDoctorId,
            'actor_doctor_id' => $actorDoctorId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip' => $resolvedIp,
            'metadata' => $sanitizedMetadata !== [] ? $sanitizedMetadata : null,
        ], static fn (mixed $v): bool => $v !== null);

        try {
            $logger = Log::channel('audit');
            if ($level === 'warning') {
                $logger->warning($event, $logContext);
            } elseif ($level === 'error') {
                $logger->error($event, $logContext);
            } else {
                $logger->info($event, $logContext);
            }
        } catch (Throwable) {
            // Never allow file logger failure to interrupt clinical operations
        }

        try {
            return AuditLog::create([
                'event' => $event,
                'actor_doctor_id' => $actorDoctorId,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'metadata' => $sanitizedMetadata !== [] ? $sanitizedMetadata : null,
                'ip_address' => $resolvedIp,
                'request_id' => $resolvedRequestId,
                'created_at' => now()->utc(),
            ]);
        } catch (Throwable $e) {
            try {
                Log::error('Failed to persist structured audit log entry.', [
                    'event' => $event,
                    'exception' => $e::class,
                ]);
            } catch (Throwable) {
                // Swallow secondary log failures
            }

            return null;
        }
    }

    /**
     * Paginate audit logs for admin review.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<AuditLog>
     */
    public function paginate(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->buildFilteredQuery($filters);
        $limit = isset($filters['per_page']) ? (int) $filters['per_page'] : $perPage;
        $page = isset($filters['page']) ? (int) $filters['page'] : null;

        return $query->paginate($limit, ['*'], 'page', $page)->withQueryString();
    }

    /**
     * Export filtered audit logs as a formula-injection-safe CSV string.
     *
     * @param  array<string, mixed>  $filters
     * @return array{csv: string, count: int}
     */
    public function exportCsv(array $filters, int $maxRows = 5000): array
    {
        $rows = $this->buildFilteredQuery($filters)
            ->limit($maxRows)
            ->get();

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return ['csv' => '', 'count' => 0];
        }

        fputcsv($handle, [
            'audit_id',
            'created_at_utc',
            'event',
            'actor_doctor_id',
            'target_type',
            'target_id',
            'ip_address',
            'request_id',
            'metadata_json',
        ]);

        foreach ($rows as $row) {
            $metadataJson = $row->metadata !== null
                ? (json_encode($row->metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '')
                : '';

            fputcsv($handle, [
                $this->sanitizeCsvCell((string) $row->audit_id),
                $this->sanitizeCsvCell((string) ($row->created_at?->toIso8601ZuluString() ?? '')),
                $this->sanitizeCsvCell((string) $row->event),
                $this->sanitizeCsvCell((string) ($row->actor_doctor_id ?? '')),
                $this->sanitizeCsvCell((string) ($row->target_type ?? '')),
                $this->sanitizeCsvCell((string) ($row->target_id ?? '')),
                $this->sanitizeCsvCell((string) ($row->ip_address ?? '')),
                $this->sanitizeCsvCell((string) ($row->request_id ?? '')),
                $this->sanitizeCsvCell($metadataJson),
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return ['csv' => $csv, 'count' => $rows->count()];
    }

    /**
     * Neutralize spreadsheet formula injection characters (=, +, -, @, tab, CR).
     */
    public function sanitizeCsvCell(string $value): string
    {
        $trimmedLeft = ltrim($value, " \t\r\n");
        if ($trimmedLeft !== '' && in_array($trimmedLeft[0], ['=', '+', '-', '@'], true)) {
            return "'" . $value;
        }

        if ($value !== '' && in_array($value[0], ["\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<AuditLog>
     */
    private function buildFilteredQuery(array $filters): Builder
    {
        $query = AuditLog::query()
            ->with(['actor' => fn ($q) => $q->withTrashed()]);

        if (! empty($filters['event'])) {
            $eventTerm = trim((string) $filters['event']);
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $eventTerm);
            $query->whereRaw("event LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
        }

        if (! empty($filters['actor_doctor_id'])) {
            $query->where('actor_doctor_id', trim((string) $filters['actor_doctor_id']));
        }

        if (! empty($filters['target_type'])) {
            $query->where('target_type', trim((string) $filters['target_type']));
        }

        if (! empty($filters['target_id'])) {
            $query->where('target_id', trim((string) $filters['target_id']));
        }

        if (! empty($filters['from'])) {
            $from = Carbon::parse((string) $filters['from'])->utc();
            $query->where('created_at', '>=', $from);
        }

        if (! empty($filters['to'])) {
            $to = Carbon::parse((string) $filters['to'])->utc();
            $query->where('created_at', '<=', $to);
        }

        return $query->orderBy('created_at', 'desc')->orderBy('audit_id', 'desc');
    }

    /**
     * Strip blocked sensitive keys recursively so audit metadata stays strictly minimized.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function sanitizeMetadata(array $metadata): array
    {
        $clean = [];
        foreach ($metadata as $key => $value) {
            if (in_array(strtolower((string) $key), self::BLOCKED_METADATA_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->sanitizeMetadata($value);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
