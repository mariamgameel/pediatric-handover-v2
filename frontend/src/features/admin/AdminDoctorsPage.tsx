import { useEffect, useState } from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  ArrowDownAZ,
  ArrowUpZA,
  Check,
  ChevronLeft,
  ChevronRight,
  Eye,
  KeyRound,
  Mail,
  RotateCcw,
  Search,
  ShieldCheck,
  UserX,
  Users,
  X,
} from 'lucide-react';
import * as adminDoctorsApi from '@/api/adminDoctors';
import type { AdminDoctorStatusFilter } from '@/api/adminDoctors';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type {
  AdminDoctor,
  ApiResponseResult,
  PagePaginationMeta,
} from '@/api/types';
import { Button } from '@/components/Button';
import { Modal } from '@/components/Modal';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useToast } from '@/components/ToastProvider';
import { useAuth } from '@/features/auth/AuthContext';
import { useDebounce } from '@/hooks/useDebounce';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';
import { formatHospitalDateTime } from '@/lib/datetime';
import { DoctorDetailDrawer, DoctorStatusBadge } from './DoctorDetailDrawer';

const PER_PAGE = 20;

const CONFLICT_CODES = new Set([
  'doctor_already_approved',
  'doctor_already_deactivated',
  'doctor_not_deactivated',
  'doctor_is_deactivated',
]);

function DoctorsListSkeleton() {
  const { t } = useI18n();
  return (
    <div className="space-y-3" aria-busy="true" aria-label={t.app.loading}>
      {Array.from({ length: 5 }).map((_, idx) => (
        <div
          key={idx}
          className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"
        >
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div className="space-y-2">
              <Skeleton className="h-5 w-48" />
              <Skeleton className="h-4 w-64" />
            </div>
            <Skeleton className="h-10 w-28" />
          </div>
        </div>
      ))}
    </div>
  );
}

export function AdminDoctorsPage() {
  const { t } = useI18n();
  const { doctor: currentDoctor } = useAuth();
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const cooldown = useRateLimitCooldown();

  const tabs: ReadonlyArray<{
    key: AdminDoctorStatusFilter;
    label: string;
  }> = [
    { key: 'pending', label: t.admin.doctors.tabs.pending },
    { key: 'active', label: t.admin.doctors.tabs.active },
    { key: 'deactivated', label: t.admin.doctors.tabs.deactivated },
    { key: 'all', label: t.admin.doctors.tabs.all },
  ];

  const [selectedTab, setSelectedTab] = useState<AdminDoctorStatusFilter | null>(
    null,
  );
  const [searchInput, setSearchInput] = useState('');
  const [direction, setDirection] = useState<'asc' | 'desc'>('asc');
  const [page, setPage] = useState(1);

  const [detailDoctorId, setDetailDoctorId] = useState<string | null>(null);
  const [confirmDeactivate, setConfirmDeactivate] = useState<AdminDoctor | null>(
    null,
  );
  const [busyDoctorId, setBusyDoctorId] = useState<string | null>(null);

  const debouncedSearch = useDebounce(searchInput, 300);

  // Share the same pending-count query used by AppShell nav badge
  const pendingCountQuery = useQuery({
    queryKey: queryKeys.adminDoctors.pendingCount(),
    queryFn: () => adminDoctorsApi.getPendingDoctorsCount(),
    refetchOnWindowFocus: true,
    staleTime: 30_000,
  });

  // Default to Pending when there are pending accounts, otherwise Active
  const activeTab: AdminDoctorStatusFilter =
    selectedTab ??
    ((pendingCountQuery.data ?? 0) > 0 ? 'pending' : 'active');

  const tabReady =
    selectedTab !== null ||
    pendingCountQuery.isSuccess ||
    pendingCountQuery.isError;

  useEffect(() => {
    setPage(1);
  }, [activeTab, debouncedSearch, direction]);

  const listParams = {
    search: debouncedSearch.trim() || undefined,
    status: activeTab,
    direction,
    per_page: PER_PAGE,
    page,
  };

  const listQueryKey = queryKeys.adminDoctors.list(listParams);

  const doctorsQuery = useQuery({
    queryKey: listQueryKey,
    queryFn: () => adminDoctorsApi.listAdminDoctors(listParams),
    enabled: tabReady,
    placeholderData: keepPreviousData,
  });

  useEffect(() => {
    if (
      doctorsQuery.error &&
      isApiClientError(doctorsQuery.error) &&
      doctorsQuery.error.status === 429
    ) {
      cooldown.startCooldown(doctorsQuery.error.retryAfterSeconds);
    }
  }, [doctorsQuery.error, cooldown.startCooldown]);

  const updateRowInCache = (updated: AdminDoctor) => {
    queryClient.setQueryData<
      ApiResponseResult<AdminDoctor[], PagePaginationMeta>
    >(listQueryKey, (existing) => {
      if (!existing) return existing;
      return {
        ...existing,
        data: existing.data.map((item) =>
          item.doctor_id === updated.doctor_id ? updated : item,
        ),
      };
    });

    queryClient.setQueryData(
      queryKeys.adminDoctors.detail(updated.doctor_id),
      {
        data: { doctor: updated },
        message: null,
        meta: undefined,
        status: 200,
        idempotentReplayed: false,
      },
    );
  };

  const invalidateAdminDoctors = () => {
    void queryClient.invalidateQueries({ queryKey: queryKeys.adminDoctors.all });
    void queryClient.invalidateQueries({
      queryKey: queryKeys.adminDoctors.pendingCount(),
    });
  };

  const handleActionError = (error: unknown) => {
    if (isApiClientError(error)) {
      if (error.status === 429) {
        cooldown.startCooldown(error.retryAfterSeconds);
        return;
      }
      if (error.status === 409 && CONFLICT_CODES.has(error.code)) {
        showToast(getErrorMessage(error), 'warning');
        invalidateAdminDoctors();
        return;
      }
    }
    showToast(getErrorMessage(error), 'error');
  };

  const handleApprove = async (target: AdminDoctor) => {
    setBusyDoctorId(target.doctor_id);
    try {
      const response = await adminDoctorsApi.approveDoctor(target.doctor_id);
      updateRowInCache(response.data.doctor);
      invalidateAdminDoctors();
      showToast(
        formatMessage(t.admin.doctors.approvedToast, {
          name: target.full_name,
        }),
        'success',
      );
    } catch (error) {
      handleActionError(error);
    } finally {
      setBusyDoctorId(null);
    }
  };

  const handleConfirmDeactivate = async () => {
    if (!confirmDeactivate) return;
    const target = confirmDeactivate;
    setBusyDoctorId(target.doctor_id);
    try {
      await adminDoctorsApi.deactivateDoctor(target.doctor_id);
      invalidateAdminDoctors();
      setConfirmDeactivate(null);
      showToast(
        formatMessage(t.admin.doctors.deactivatedToast, {
          name: target.full_name,
        }),
        'success',
      );
    } catch (error) {
      handleActionError(error);
      setConfirmDeactivate(null);
    } finally {
      setBusyDoctorId(null);
    }
  };

  const handleRestore = async (target: AdminDoctor) => {
    setBusyDoctorId(target.doctor_id);
    try {
      const response = await adminDoctorsApi.restoreDoctor(target.doctor_id);
      updateRowInCache(response.data.doctor);
      invalidateAdminDoctors();
      showToast(
        formatMessage(t.admin.doctors.restoredToast, {
          name: target.full_name,
        }),
        'success',
      );
    } catch (error) {
      handleActionError(error);
    } finally {
      setBusyDoctorId(null);
    }
  };

  const doctors = doctorsQuery.data?.data ?? [];
  const meta = doctorsQuery.data?.meta;
  const pendingCount = pendingCountQuery.data ?? 0;

  const emptyDescriptionByTab: Record<AdminDoctorStatusFilter, string> = {
    pending: t.admin.doctors.emptyPendingDescription,
    active: t.admin.doctors.emptyActiveDescription,
    deactivated: t.admin.doctors.emptyDeactivatedDescription,
    all: t.admin.doctors.emptyAllDescription,
  };

  return (
    <div className="space-y-5">
      <div className="space-y-1">
        <h1 className="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
          {t.admin.doctors.title}
        </h1>
        <p className="text-sm text-slate-600 dark:text-slate-400">
          {t.admin.doctors.subtitle}
        </p>
      </div>

      {/* Status tabs */}
      <div
        role="tablist"
        aria-label={t.admin.doctors.title}
        className="flex flex-wrap gap-1.5 rounded-xl border border-slate-200 bg-white p-1.5 dark:border-slate-800 dark:bg-slate-900"
      >
        {tabs.map((tab) => {
          const isSelected = activeTab === tab.key;
          return (
            <button
              key={tab.key}
              type="button"
              role="tab"
              aria-selected={isSelected}
              onClick={() => setSelectedTab(tab.key)}
              className={[
                'inline-flex min-h-[40px] flex-1 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium transition-colors sm:flex-initial',
                isSelected
                  ? 'bg-clinical-600 text-white shadow-2xs dark:bg-clinical-500 dark:text-slate-950'
                  : 'text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
              ].join(' ')}
            >
              <span>{tab.label}</span>
              {tab.key === 'pending' && pendingCount > 0 && (
                <span
                  className={[
                    'inline-flex min-w-[20px] items-center justify-center rounded-full px-1.5 py-0.5 text-xs font-semibold',
                    isSelected
                      ? 'bg-white/20 text-white dark:bg-slate-950/20 dark:text-slate-950'
                      : 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
                  ].join(' ')}
                >
                  {pendingCount}
                </span>
              )}
            </button>
          );
        })}
      </div>

      {/* Search & sort toolbar */}
      <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
          <div className="relative flex-1">
            <label htmlFor="admin-doctor-search" className="sr-only">
              {t.admin.doctors.searchLabel}
            </label>
            <Search
              className="pointer-events-none absolute start-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"
              aria-hidden="true"
            />
            <input
              id="admin-doctor-search"
              type="search"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder={t.admin.doctors.searchPlaceholder}
              maxLength={100}
              className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white py-2.5 pe-10 ps-10 text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500 dark:focus:border-clinical-400"
            />
            {searchInput && (
              <button
                type="button"
                onClick={() => setSearchInput('')}
                aria-label={t.patients.clearSearch}
                className="absolute end-2 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-md text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 dark:hover:text-slate-200"
              >
                <X className="h-4 w-4" aria-hidden="true" />
              </button>
            )}
          </div>

          <Button
            variant="secondary"
            onClick={() => setDirection((d) => (d === 'asc' ? 'desc' : 'asc'))}
            leftIcon={
              direction === 'asc' ? (
                <ArrowDownAZ className="h-4 w-4" aria-hidden="true" />
              ) : (
                <ArrowUpZA className="h-4 w-4" aria-hidden="true" />
              )
            }
          >
            {direction === 'asc' ? t.patients.sortAsc : t.patients.sortDesc}
          </Button>
        </div>
      </div>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />

      {/* Doctors list */}
      {!tabReady || doctorsQuery.isLoading ? (
        <DoctorsListSkeleton />
      ) : doctorsQuery.isError ? (
        <ErrorState
          title={t.admin.doctors.errorTitle}
          message={getErrorMessage(doctorsQuery.error)}
          onRetry={() => void doctorsQuery.refetch()}
          retryDisabled={cooldown.isLocked}
        />
      ) : doctors.length === 0 ? (
        <EmptyState
          icon={<Users className="h-6 w-6" aria-hidden="true" />}
          title={t.admin.doctors.emptyTitle}
          description={emptyDescriptionByTab[activeTab]}
          action={
            searchInput.trim() ? (
              <Button variant="secondary" onClick={() => setSearchInput('')}>
                {t.patients.clearFilters}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <div
          className={[
            'space-y-3 transition-opacity',
            doctorsQuery.isPlaceholderData ? 'opacity-70' : 'opacity-100',
          ].join(' ')}
        >
          <ul className="space-y-3" aria-label={t.admin.doctors.title}>
            {doctors.map((item) => {
              const isSelf = item.doctor_id === currentDoctor?.doctor_id;
              const isBusy = busyDoctorId === item.doctor_id;

              return (
                <li
                  key={item.doctor_id}
                  data-testid={`doctor-row-${item.doctor_id}`}
                  className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900"
                >
                  <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-2">
                      <div className="flex flex-wrap items-center gap-2">
                        <button
                          type="button"
                          onClick={() => setDetailDoctorId(item.doctor_id)}
                          className="text-start text-base font-semibold text-slate-900 hover:text-clinical-700 hover:underline dark:text-slate-100 dark:hover:text-clinical-300"
                        >
                          {item.full_name}
                        </button>
                        <DoctorStatusBadge status={item.status} />
                        {item.is_admin && (
                          <span className="inline-flex items-center gap-1 rounded-full bg-clinical-100 px-2 py-0.5 text-[11px] font-semibold text-clinical-800 dark:bg-clinical-900 dark:text-clinical-200">
                            <ShieldCheck className="h-3 w-3" aria-hidden="true" />
                            <span>{t.nav.adminBadge}</span>
                          </span>
                        )}
                      </div>

                      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
                        <bdi
                          dir="ltr"
                          className="font-mono font-medium text-slate-800 dark:text-slate-200"
                        >
                          {item.doctor_id}
                        </bdi>
                        <bdi dir="ltr" className="break-all">
                          {item.email}
                        </bdi>
                        {item.phone_number && (
                          <bdi dir="ltr">{item.phone_number}</bdi>
                        )}
                      </div>

                      <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-500 dark:text-slate-400">
                        <span className="inline-flex items-center gap-1.5">
                          {item.has_password && (
                            <span className="inline-flex items-center gap-1 rounded bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                              <KeyRound className="h-3 w-3" aria-hidden="true" />
                              <span>{t.admin.doctors.signInPassword}</span>
                            </span>
                          )}
                          {item.has_google && (
                            <span className="inline-flex items-center gap-1 rounded bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                              <Mail className="h-3 w-3" aria-hidden="true" />
                              <span>{t.admin.doctors.signInGoogle}</span>
                            </span>
                          )}
                        </span>

                        <span>
                          {formatMessage(
                            item.clinical_updates_count === 1
                              ? t.admin.doctors.updatesCountSingle
                              : t.admin.doctors.updatesCount,
                            { count: item.clinical_updates_count },
                          )}
                        </span>

                        <span>
                          {t.admin.doctors.createdLabel}:{' '}
                          {formatHospitalDateTime(item.created_at)}
                        </span>

                        <span>
                          {t.admin.doctors.lastLoginLabel}:{' '}
                          {item.last_login_at
                            ? formatHospitalDateTime(item.last_login_at)
                            : t.admin.doctors.never}
                        </span>
                      </div>
                    </div>

                    {/* Contextual row actions */}
                    <div className="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3 lg:border-t-0 lg:pt-0 dark:border-slate-800">
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setDetailDoctorId(item.doctor_id)}
                        leftIcon={<Eye className="h-4 w-4" aria-hidden="true" />}
                      >
                        {t.admin.doctors.viewDetails}
                      </Button>

                      {item.status === 'pending' && (
                        <Button
                          size="sm"
                          onClick={() => void handleApprove(item)}
                          isLoading={isBusy}
                          loadingText={t.admin.doctors.approvingAction}
                          disabled={cooldown.isLocked}
                          leftIcon={<Check className="h-4 w-4" aria-hidden="true" />}
                        >
                          {t.admin.doctors.approveAction}
                        </Button>
                      )}

                      {item.status === 'active' && (
                        <Button
                          variant="danger"
                          size="sm"
                          onClick={() => setConfirmDeactivate(item)}
                          disabled={isSelf || isBusy || cooldown.isLocked}
                          title={
                            isSelf
                              ? t.admin.doctors.cannotDeactivateSelfHint
                              : undefined
                          }
                          leftIcon={<UserX className="h-4 w-4" aria-hidden="true" />}
                        >
                          {t.admin.doctors.deactivateAction}
                        </Button>
                      )}

                      {item.status === 'deactivated' && (
                        <Button
                          variant="secondary"
                          size="sm"
                          onClick={() => void handleRestore(item)}
                          isLoading={isBusy}
                          loadingText={t.admin.doctors.restoringAction}
                          disabled={cooldown.isLocked}
                          leftIcon={<RotateCcw className="h-4 w-4" aria-hidden="true" />}
                        >
                          {t.admin.doctors.restoreAction}
                        </Button>
                      )}
                    </div>
                  </div>
                </li>
              );
            })}
          </ul>

          {meta && (
            <nav
              aria-label="Pagination"
              className="flex flex-col items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 sm:flex-row dark:border-slate-800 dark:bg-slate-900"
            >
              <p className="text-xs font-medium text-slate-600 dark:text-slate-400">
                {formatMessage(
                  meta.total === 1
                    ? t.admin.doctors.paginationSummarySingle
                    : t.admin.doctors.paginationSummary,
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
                  disabled={meta.current_page <= 1 || doctorsQuery.isFetching}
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
                    meta.current_page >= meta.last_page || doctorsQuery.isFetching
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

      {/* Doctor detail drawer */}
      <DoctorDetailDrawer
        doctorId={detailDoctorId}
        currentDoctorId={currentDoctor?.doctor_id ?? null}
        busyDoctorId={busyDoctorId}
        onClose={() => setDetailDoctorId(null)}
        onApprove={(doc) => void handleApprove(doc)}
        onRequestDeactivate={(doc) => setConfirmDeactivate(doc)}
        onRestore={(doc) => void handleRestore(doc)}
      />

      {/* Deactivate confirm dialog */}
      <Modal
        open={Boolean(confirmDeactivate)}
        onClose={() => setConfirmDeactivate(null)}
        title={t.admin.doctors.deactivateConfirmTitle}
        description={
          confirmDeactivate
            ? formatMessage(t.admin.doctors.deactivateConfirmDescription, {
                name: confirmDeactivate.full_name,
                doctorId: confirmDeactivate.doctor_id,
              })
            : undefined
        }
        preventClose={Boolean(
          confirmDeactivate && busyDoctorId === confirmDeactivate.doctor_id,
        )}
      >
        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <Button
            variant="secondary"
            onClick={() => setConfirmDeactivate(null)}
            disabled={Boolean(
              confirmDeactivate && busyDoctorId === confirmDeactivate.doctor_id,
            )}
          >
            {t.app.cancel}
          </Button>
          <Button
            variant="danger"
            onClick={() => void handleConfirmDeactivate()}
            isLoading={Boolean(
              confirmDeactivate && busyDoctorId === confirmDeactivate.doctor_id,
            )}
            loadingText={t.admin.doctors.deactivatingAction}
          >
            {t.admin.doctors.deactivateConfirmAction}
          </Button>
        </div>
      </Modal>
    </div>
  );
}
