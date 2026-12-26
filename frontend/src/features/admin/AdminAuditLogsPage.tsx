import { useEffect, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import {
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ChevronUp,
  Download,
  Info,
  ScrollText,
  X,
} from 'lucide-react';
import * as adminAuditLogsApi from '@/api/adminAuditLogs';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type { AuditLogEntry, AuditTargetType } from '@/api/types';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useToast } from '@/components/ToastProvider';
import { useDebounce } from '@/hooks/useDebounce';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';
import { formatHospitalDateTime, localDateTimeInputToIso } from '@/lib/datetime';

const PER_PAGE = 25;

const COMMON_EVENTS = [
  'auth.login.succeeded',
  'auth.login.failed',
  'auth.logout',
  'auth.logout_all',
  'auth.registered',
  'auth.password_reset.requested',
  'auth.password_reset.completed',
  'profile.updated',
  'profile.password_changed',
  'profile.google_linked',
  'admin.doctor.approved',
  'admin.doctor.deactivated',
  'admin.doctor.restored',
  'admin.patient.created',
  'admin.patient.updated',
  'admin.patient.deleted',
  'patient.created',
  'patient.status.changed',
  'patient.clinical_profile.updated',
  'clinical_update.flagged_urgent',
  'admin.shift.created',
  'admin.shift.updated',
  'admin.shift.deleted',
  'admin.shift.series_created',
  'admin.shift.week_copied',
  'admin.shift.swapped',
  'admin.shift.monthly_report_exported',
  'admin.audit.exported',
] as const;

function AuditLogsSkeleton() {
  const { t } = useI18n();
  return (
    <div className="space-y-2.5" aria-busy="true" aria-label={t.app.loading}>
      {Array.from({ length: 6 }).map((_, idx) => (
        <div
          key={idx}
          className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"
        >
          <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <Skeleton className="h-4 w-56" />
            <Skeleton className="h-4 w-36" />
          </div>
          <Skeleton className="mt-2 h-3.5 w-64" />
        </div>
      ))}
    </div>
  );
}

function AuditLogRow({ entry }: { entry: AuditLogEntry }) {
  const { t } = useI18n();
  const [metadataOpen, setMetadataOpen] = useState(false);

  const hasMetadata =
    entry.metadata !== null && Object.keys(entry.metadata).length > 0;

  const targetTypeLabel = (type: AuditTargetType | null): string => {
    switch (type) {
      case 'doctor':
        return t.admin.auditLogs.targetTypeDoctor;
      case 'patient':
        return t.admin.auditLogs.targetTypePatient;
      case 'clinical_update':
        return t.admin.auditLogs.targetTypeClinicalUpdate;
      case 'audit_log':
        return t.admin.auditLogs.targetTypeAuditLog;
      case 'doctor_shift':
        return t.admin.auditLogs.targetTypeDoctorShift;
      default:
        return '';
    }
  };

  return (
    <li
      data-testid={`audit-row-${entry.audit_id}`}
      className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900"
    >
      <div className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0 space-y-1">
          <div className="flex flex-wrap items-center gap-2">
            <bdi
              dir="ltr"
              className="rounded bg-clinical-50 px-2 py-0.5 font-mono text-xs font-semibold text-clinical-900 dark:bg-clinical-950/70 dark:text-clinical-200"
            >
              {entry.event}
            </bdi>
            {entry.target_type && (
              <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                <span>{targetTypeLabel(entry.target_type)}</span>
                {entry.target_id && (
                  <bdi dir="ltr" className="font-mono font-semibold">
                    {entry.target_id}
                  </bdi>
                )}
              </span>
            )}
          </div>

          <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
            <span>
              {t.admin.auditLogs.columnActor}:{' '}
              {entry.actor_doctor_id ? (
                <>
                  {entry.actor_name && (
                    <strong className="font-medium text-slate-900 dark:text-slate-100">
                      {entry.actor_name}{' '}
                    </strong>
                  )}
                  <bdi dir="ltr" className="font-mono">
                    ({entry.actor_doctor_id})
                  </bdi>
                </>
              ) : (
                <span className="italic">{t.admin.auditLogs.systemActor}</span>
              )}
            </span>

            {entry.ip_address && (
              <span>
                IP: <bdi dir="ltr" className="font-mono">{entry.ip_address}</bdi>
              </span>
            )}

            {entry.request_id && (
              <span>
                Req: <bdi dir="ltr" className="font-mono">{entry.request_id}</bdi>
              </span>
            )}
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2 sm:flex-col sm:items-end">
          <time
            dateTime={entry.created_at}
            className="text-xs font-medium text-slate-600 dark:text-slate-400"
          >
            {formatHospitalDateTime(entry.created_at)}
          </time>

          {hasMetadata && (
            <button
              type="button"
              onClick={() => setMetadataOpen((prev) => !prev)}
              aria-expanded={metadataOpen}
              className="inline-flex min-h-[32px] items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-clinical-700 hover:bg-clinical-50 dark:text-clinical-300 dark:hover:bg-clinical-950/60"
            >
              <span>
                {metadataOpen
                  ? t.admin.auditLogs.hideMetadata
                  : t.admin.auditLogs.viewMetadata}
              </span>
              {metadataOpen ? (
                <ChevronUp className="h-3.5 w-3.5" aria-hidden="true" />
              ) : (
                <ChevronDown className="h-3.5 w-3.5" aria-hidden="true" />
              )}
            </button>
          )}
        </div>
      </div>

      {metadataOpen && hasMetadata && (
        <pre
          dir="ltr"
          className="mt-3 overflow-x-auto rounded-lg border border-slate-200 bg-slate-50 p-3 font-mono text-xs text-slate-800 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200"
        >
          {JSON.stringify(entry.metadata, null, 2)}
        </pre>
      )}
    </li>
  );
}

export function AdminAuditLogsPage() {
  const { t } = useI18n();
  const { showToast } = useToast();
  const cooldown = useRateLimitCooldown();

  const [eventInput, setEventInput] = useState('');
  const [actorInput, setActorInput] = useState('');
  const [targetType, setTargetType] = useState<AuditTargetType | ''>('');
  const [targetIdInput, setTargetIdInput] = useState('');
  const [fromInput, setFromInput] = useState('');
  const [toInput, setToInput] = useState('');
  const [page, setPage] = useState(1);
  const [isExporting, setIsExporting] = useState(false);

  const debouncedEvent = useDebounce(eventInput, 300);
  const debouncedActor = useDebounce(actorInput, 300);
  const debouncedTargetId = useDebounce(targetIdInput, 300);

  useEffect(() => {
    setPage(1);
  }, [
    debouncedEvent,
    debouncedActor,
    targetType,
    debouncedTargetId,
    fromInput,
    toInput,
  ]);

  const fromIso = fromInput ? localDateTimeInputToIso(fromInput) ?? undefined : undefined;
  const toIso = toInput ? localDateTimeInputToIso(toInput) ?? undefined : undefined;

  const filterParams = {
    event: debouncedEvent.trim() || undefined,
    actor_doctor_id: debouncedActor.trim() || undefined,
    target_type: targetType || undefined,
    target_id: debouncedTargetId.trim() || undefined,
    from: fromIso,
    to: toIso,
  };

  const queryParams = {
    ...filterParams,
    per_page: PER_PAGE,
    page,
  };

  const auditQuery = useQuery({
    queryKey: queryKeys.adminAuditLogs.list(queryParams),
    queryFn: () => adminAuditLogsApi.listAuditLogs(queryParams),
    placeholderData: keepPreviousData,
  });

  useEffect(() => {
    if (
      auditQuery.error &&
      isApiClientError(auditQuery.error) &&
      auditQuery.error.status === 429
    ) {
      cooldown.startCooldown(auditQuery.error.retryAfterSeconds);
    }
  }, [auditQuery.error, cooldown.startCooldown]);

  const hasFilters = Boolean(
    eventInput.trim() ||
      actorInput.trim() ||
      targetType ||
      targetIdInput.trim() ||
      fromInput ||
      toInput,
  );

  const clearFilters = () => {
    setEventInput('');
    setActorInput('');
    setTargetType('');
    setTargetIdInput('');
    setFromInput('');
    setToInput('');
    setPage(1);
  };

  const handleExportCsv = async () => {
    setIsExporting(true);
    try {
      const { blob, filename } =
        await adminAuditLogsApi.exportAuditLogsCsv(filterParams);
      const objectUrl = URL.createObjectURL(blob);
      const anchor = document.createElement('a');
      anchor.href = objectUrl;
      anchor.download = filename;
      document.body.appendChild(anchor);
      anchor.click();
      anchor.remove();
      URL.revokeObjectURL(objectUrl);

      showToast(t.admin.auditLogs.exportedToast, 'success');
      void auditQuery.refetch();
    } catch (error) {
      if (isApiClientError(error) && error.status === 429) {
        cooldown.startCooldown(error.retryAfterSeconds);
        return;
      }
      showToast(t.admin.auditLogs.exportErrorToast, 'error');
    } finally {
      setIsExporting(false);
    }
  };

  const entries = auditQuery.data?.data ?? [];
  const meta = auditQuery.data?.meta;

  return (
    <div className="space-y-5">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="space-y-1">
          <h1 className="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            {t.admin.auditLogs.title}
          </h1>
          <p className="text-sm text-slate-600 dark:text-slate-400">
            {t.admin.auditLogs.subtitle}
          </p>
        </div>

        <Button
          type="button"
          variant="secondary"
          onClick={() => void handleExportCsv()}
          isLoading={isExporting}
          loadingText={t.admin.auditLogs.exportingCsv}
          disabled={cooldown.isLocked}
          leftIcon={<Download className="h-4 w-4" aria-hidden="true" />}
        >
          {t.admin.auditLogs.exportCsvButton}
        </Button>
      </div>

      {/* Immutability + minimization note */}
      <div className="flex items-start gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
        <Info
          className="mt-0.5 h-4 w-4 shrink-0 text-clinical-600 dark:text-clinical-400"
          aria-hidden="true"
        />
        <p>{t.admin.auditLogs.immutabilityNote}</p>
      </div>

      {/* Filters toolbar */}
      <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <div className="space-y-1">
            <label
              htmlFor="audit-filter-event"
              className="block text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {t.admin.auditLogs.eventFilterLabel}
            </label>
            <input
              id="audit-filter-event"
              type="text"
              dir="ltr"
              list="audit-common-events"
              value={eventInput}
              onChange={(e) => setEventInput(e.target.value)}
              placeholder={t.admin.auditLogs.eventFilterPlaceholder}
              maxLength={80}
              className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
            />
            <datalist id="audit-common-events">
              {COMMON_EVENTS.map((ev) => (
                <option key={ev} value={ev} />
              ))}
            </datalist>
          </div>

          <div className="space-y-1">
            <label
              htmlFor="audit-filter-actor"
              className="block text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {t.admin.auditLogs.actorFilterLabel}
            </label>
            <input
              id="audit-filter-actor"
              type="text"
              dir="ltr"
              value={actorInput}
              onChange={(e) => setActorInput(e.target.value)}
              placeholder={t.admin.auditLogs.actorFilterPlaceholder}
              maxLength={64}
              className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
            />
          </div>

          <div className="space-y-1">
            <label
              htmlFor="audit-filter-target-type"
              className="block text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {t.admin.auditLogs.targetTypeFilterLabel}
            </label>
            <select
              id="audit-filter-target-type"
              value={targetType}
              onChange={(e) =>
                setTargetType(e.target.value as AuditTargetType | '')
              }
              className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
            >
              <option value="">{t.admin.auditLogs.targetTypeAll}</option>
              <option value="doctor">{t.admin.auditLogs.targetTypeDoctor}</option>
              <option value="patient">{t.admin.auditLogs.targetTypePatient}</option>
              <option value="clinical_update">
                {t.admin.auditLogs.targetTypeClinicalUpdate}
              </option>
              <option value="audit_log">
                {t.admin.auditLogs.targetTypeAuditLog}
              </option>
            </select>
          </div>

          <div className="space-y-1">
            <label
              htmlFor="audit-filter-target-id"
              className="block text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {t.admin.auditLogs.targetIdFilterLabel}
            </label>
            <input
              id="audit-filter-target-id"
              type="text"
              dir="ltr"
              value={targetIdInput}
              onChange={(e) => setTargetIdInput(e.target.value)}
              placeholder={t.admin.auditLogs.targetIdFilterPlaceholder}
              maxLength={64}
              className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
            />
          </div>

          <div className="space-y-1">
            <label
              htmlFor="audit-filter-from"
              className="block text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {t.admin.auditLogs.fromDateLabel}
            </label>
            <input
              id="audit-filter-from"
              type="datetime-local"
              value={fromInput}
              onChange={(e) => setFromInput(e.target.value)}
              className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
            />
          </div>

          <div className="space-y-1">
            <label
              htmlFor="audit-filter-to"
              className="block text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {t.admin.auditLogs.toDateLabel}
            </label>
            <input
              id="audit-filter-to"
              type="datetime-local"
              value={toInput}
              onChange={(e) => setToInput(e.target.value)}
              className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
            />
          </div>
        </div>

        {hasFilters && (
          <div className="mt-3 flex justify-end">
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={clearFilters}
              leftIcon={<X className="h-4 w-4" aria-hidden="true" />}
            >
              {t.admin.auditLogs.clearFilters}
            </Button>
          </div>
        )}
      </div>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />

      {/* Audit rows */}
      {auditQuery.isLoading ? (
        <AuditLogsSkeleton />
      ) : auditQuery.isError ? (
        <ErrorState
          title={t.admin.auditLogs.errorTitle}
          message={getErrorMessage(auditQuery.error)}
          onRetry={() => void auditQuery.refetch()}
          retryDisabled={cooldown.isLocked}
        />
      ) : entries.length === 0 ? (
        <EmptyState
          icon={<ScrollText className="h-6 w-6" aria-hidden="true" />}
          title={t.admin.auditLogs.emptyTitle}
          description={t.admin.auditLogs.emptyDescription}
          action={
            hasFilters ? (
              <Button variant="secondary" onClick={clearFilters}>
                {t.admin.auditLogs.clearFilters}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <div
          className={[
            'space-y-3 transition-opacity',
            auditQuery.isPlaceholderData ? 'opacity-70' : 'opacity-100',
          ].join(' ')}
        >
          <ul className="space-y-2.5" aria-label={t.admin.auditLogs.title}>
            {entries.map((entry) => (
              <AuditLogRow key={entry.audit_id} entry={entry} />
            ))}
          </ul>

          {meta && (
            <nav
              aria-label="Pagination"
              className="flex flex-col items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 sm:flex-row dark:border-slate-800 dark:bg-slate-900"
            >
              <p className="text-xs font-medium text-slate-600 dark:text-slate-400">
                {formatMessage(
                  meta.total === 1
                    ? t.admin.auditLogs.paginationSummarySingle
                    : t.admin.auditLogs.paginationSummary,
                  {
                    page: meta.current_page,
                    lastPage: meta.last_page,
                    total: meta.total,
                  },
                )}
              </p>

              <div className="flex items-center gap-2">
                <Button
                  variant="secondary"
                  size="sm"
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  disabled={meta.current_page <= 1 || auditQuery.isFetching}
                  leftIcon={
                    <ChevronLeft
                      className="h-4 w-4 rtl:rotate-180"
                      aria-hidden="true"
                    />
                  }
                >
                  {t.patients.previousPage}
                </Button>
                <Button
                  variant="secondary"
                  size="sm"
                  onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
                  disabled={
                    meta.current_page >= meta.last_page || auditQuery.isFetching
                  }
                >
                  <span>{t.patients.nextPage}</span>
                  <ChevronRight
                    className="h-4 w-4 rtl:rotate-180"
                    aria-hidden="true"
                  />
                </Button>
              </div>
            </nav>
          )}
        </div>
      )}
    </div>
  );
}
