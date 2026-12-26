import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  ArrowDownAZ,
  ArrowUpZA,
  ChevronLeft,
  ChevronRight,
  Plus,
  Search,
  Users,
  X,
} from 'lucide-react';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import * as patientsApi from '@/api/patients';
import { queryKeys } from '@/api/queryKeys';
import type { Gender, Patient, PatientAdmissionStatus } from '@/api/types';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useToast } from '@/components/ToastProvider';
import { PatientFormModal } from '@/features/admin/PatientFormModal';
import { useDebounce } from '@/hooks/useDebounce';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';
import { formatHospitalDate, formatPediatricAge } from '@/lib/datetime';
import { PatientAllergyBadge } from './PatientAllergyBanner';
import { PatientStatusBadge } from './PatientStatusBadge';

const PER_PAGE = 20;

function GenderBadge({ gender }: { gender: Gender }) {
  const { t } = useI18n();
  const isMale = gender === 'male';
  return (
    <span
      className={[
        'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium',
        isMale
          ? 'bg-sky-100 text-sky-900 dark:bg-sky-950/70 dark:text-sky-200'
          : 'bg-rose-100 text-rose-900 dark:bg-rose-950/70 dark:text-rose-200',
      ].join(' ')}
    >
      {isMale ? t.patients.genderMale : t.patients.genderFemale}
    </span>
  );
}

function PatientsListSkeleton() {
  const { t } = useI18n();
  return (
    <div className="space-y-3" aria-busy="true" aria-label={t.app.loading}>
      {Array.from({ length: 6 }).map((_, index) => (
        <div
          key={index}
          className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"
        >
          <div className="flex items-center justify-between gap-4">
            <div className="space-y-2">
              <Skeleton className="h-5 w-44" />
              <Skeleton className="h-4 w-32" />
            </div>
            <Skeleton className="h-6 w-20 rounded-full" />
          </div>
        </div>
      ))}
    </div>
  );
}

function PatientRow({ patient }: { patient: Patient }) {
  const { t } = useI18n();
  const age = formatPediatricAge(patient.date_of_birth);
  const dob = formatHospitalDate(patient.date_of_birth);

  return (
    <Link
      to={`/patients/${encodeURIComponent(patient.patient_id)}`}
      className="group block rounded-xl border border-slate-200 bg-white p-4 shadow-2xs transition-colors hover:border-clinical-400 hover:bg-clinical-50/30 focus-visible:border-clinical-600 dark:border-slate-800 dark:bg-slate-900 dark:hover:border-clinical-600 dark:hover:bg-clinical-950/30"
    >
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="min-w-0 flex-1 space-y-1">
          <div className="flex flex-wrap items-center gap-2">
            <h2 className="truncate text-base font-semibold text-slate-900 group-hover:text-clinical-700 dark:text-slate-100 dark:group-hover:text-clinical-300">
              {patient.full_name}
            </h2>
            <GenderBadge gender={patient.gender} />
            <PatientStatusBadge status={patient.status} />
            <PatientAllergyBadge
              status={patient.allergy_status}
              allergies={patient.allergies}
            />
          </div>
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
            <bdi dir="ltr" className="font-mono">
              {patient.patient_id}
            </bdi>
            {patient.file_number && (
              <span>
                {t.patients.fileNumberLabel}:{' '}
                <bdi dir="ltr" className="font-mono font-medium">
                  {patient.file_number}
                </bdi>
              </span>
            )}
            {patient.bed_number && (
              <span className="font-medium text-slate-800 dark:text-slate-200">
                {t.patients.bedNumberLabel}: {patient.bed_number}
              </span>
            )}
            {patient.main_diagnosis && (
              <span dir="auto" className="truncate">
                {patient.main_diagnosis}
              </span>
            )}
          </div>
        </div>

        <div className="flex items-center justify-between gap-4 border-t border-slate-100 pt-2.5 sm:border-t-0 sm:pt-0 dark:border-slate-800">
          <div className="text-start sm:text-end">
            <p className="text-sm font-semibold text-slate-900 dark:text-slate-100">
              {age}
            </p>
            <p className="text-xs text-slate-500 dark:text-slate-400">
              {t.patients.dobPrefix}: {dob}
            </p>
          </div>
          <ChevronRight
            className="h-5 w-5 shrink-0 text-slate-400 transition-transform group-hover:translate-x-0.5 group-hover:text-clinical-600 rtl:rotate-180 rtl:group-hover:-translate-x-0.5 dark:text-slate-500 dark:group-hover:text-clinical-400"
            aria-hidden="true"
          />
        </div>
      </div>
    </Link>
  );
}

export function PatientsPage() {
  const { t } = useI18n();
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const [searchInput, setSearchInput] = useState('');
  const [gender, setGender] = useState<Gender | ''>('');
  const [status, setStatus] = useState<PatientAdmissionStatus | ''>('');
  const [direction, setDirection] = useState<'asc' | 'desc'>('asc');
  const [page, setPage] = useState(1);
  const [createOpen, setCreateOpen] = useState(false);

  const debouncedSearch = useDebounce(searchInput, 300);
  const cooldown = useRateLimitCooldown();

  useEffect(() => {
    setPage(1);
  }, [debouncedSearch, gender, status, direction]);

  const queryParams = {
    search: debouncedSearch.trim() || undefined,
    gender: gender || undefined,
    status: status || undefined,
    direction,
    per_page: PER_PAGE,
    page,
  };

  const patientsQuery = useQuery({
    queryKey: queryKeys.patients.list(queryParams),
    queryFn: () => patientsApi.listPatients(queryParams),
    placeholderData: keepPreviousData,
  });

  useEffect(() => {
    if (
      patientsQuery.error &&
      isApiClientError(patientsQuery.error) &&
      patientsQuery.error.status === 429
    ) {
      cooldown.startCooldown(patientsQuery.error.retryAfterSeconds);
    }
  }, [patientsQuery.error, cooldown.startCooldown]);

  const patients = patientsQuery.data?.data ?? [];
  const meta = patientsQuery.data?.meta;
  const hasFilters = Boolean(searchInput.trim() || gender || status);

  const clearFilters = () => {
    setSearchInput('');
    setGender('');
    setStatus('');
    setPage(1);
  };

  const toggleSortDirection = () => {
    setDirection((prev) => (prev === 'asc' ? 'desc' : 'asc'));
  };

  const handleCreated = (patient: Patient) => {
    setCreateOpen(false);
    void queryClient.invalidateQueries({ queryKey: queryKeys.patients.all });
    showToast(
      formatMessage(t.admin.patients.createdToast, { name: patient.full_name }),
      'success',
    );
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="space-y-1">
          <h1 className="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            {t.patients.title}
          </h1>
          <p className="text-sm text-slate-600 dark:text-slate-400">
            {t.patients.subtitle}
          </p>
        </div>

        <Button
          onClick={() => setCreateOpen(true)}
          leftIcon={<Plus className="h-4 w-4" aria-hidden="true" />}
        >
          {t.admin.patients.createButton}
        </Button>
      </div>

      {/* Filters toolbar */}
      <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
          {/* Debounced search */}
          <div className="relative flex-1">
            <label htmlFor="patient-search" className="sr-only">
              {t.patients.searchLabel}
            </label>
            <Search
              className="pointer-events-none absolute start-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"
              aria-hidden="true"
            />
            <input
              id="patient-search"
              type="search"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder={t.patients.searchPlaceholder}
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

          <div className="flex flex-wrap items-center gap-2 sm:flex-nowrap">
            {/* Admission status filter */}
            <div className="flex-1 sm:flex-initial">
              <label htmlFor="patient-status-filter" className="sr-only">
                {t.patients.statusLabel}
              </label>
              <select
                id="patient-status-filter"
                value={status}
                onChange={(e) =>
                  setStatus(e.target.value as PatientAdmissionStatus | '')
                }
                className="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none sm:w-auto dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-clinical-400"
              >
                <option value="">{t.patients.statusAll}</option>
                <option value="admitted">{t.patients.statusAdmitted}</option>
                <option value="transferred">{t.patients.statusTransferred}</option>
                <option value="discharged">{t.patients.statusDischarged}</option>
              </select>
            </div>

            {/* Gender filter */}
            <div className="flex-1 sm:flex-initial">
              <label htmlFor="patient-gender-filter" className="sr-only">
                {t.patients.genderLabel}
              </label>
              <select
                id="patient-gender-filter"
                value={gender}
                onChange={(e) => setGender(e.target.value as Gender | '')}
                className="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none sm:w-auto dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-clinical-400"
              >
                <option value="">{t.patients.genderAll}</option>
                <option value="male">{t.patients.genderMale}</option>
                <option value="female">{t.patients.genderFemale}</option>
              </select>
            </div>

            {/* Sort direction toggle */}
            <Button
              variant="secondary"
              onClick={toggleSortDirection}
              aria-label={t.patients.sortLabel}
              leftIcon={
                direction === 'asc' ? (
                  <ArrowDownAZ className="h-4 w-4" aria-hidden="true" />
                ) : (
                  <ArrowUpZA className="h-4 w-4" aria-hidden="true" />
                )
              }
              className="flex-1 sm:flex-initial"
            >
              {direction === 'asc' ? t.patients.sortAsc : t.patients.sortDesc}
            </Button>
          </div>
        </div>
      </div>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />

      {/* Results area */}
      {patientsQuery.isLoading ? (
        <PatientsListSkeleton />
      ) : patientsQuery.isError ? (
        <ErrorState
          title={t.patients.errorTitle}
          message={getErrorMessage(patientsQuery.error)}
          onRetry={() => void patientsQuery.refetch()}
          retryDisabled={cooldown.isLocked}
        />
      ) : patients.length === 0 ? (
        <EmptyState
          icon={<Users className="h-6 w-6" aria-hidden="true" />}
          title={
            hasFilters ? t.patients.emptyFilteredTitle : t.patients.emptyTitle
          }
          description={
            hasFilters
              ? t.patients.emptyFilteredDescription
              : t.patients.emptyDescription
          }
          action={
            hasFilters ? (
              <Button variant="secondary" onClick={clearFilters}>
                {t.patients.clearFilters}
              </Button>
            ) : (
              <Button
                onClick={() => setCreateOpen(true)}
                leftIcon={<Plus className="h-4 w-4" aria-hidden="true" />}
              >
                {t.admin.patients.createButton}
              </Button>
            )
          }
        />
      ) : (
        <div
          className={[
            'space-y-3 transition-opacity',
            patientsQuery.isPlaceholderData ? 'opacity-70' : 'opacity-100',
          ].join(' ')}
        >
          <ul className="space-y-2.5" aria-label={t.patients.title}>
            {patients.map((patient) => (
              <li key={patient.patient_id}>
                <PatientRow patient={patient} />
              </li>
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
                    ? t.patients.paginationSummarySingle
                    : t.patients.paginationSummary,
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
                  disabled={meta.current_page <= 1 || patientsQuery.isFetching}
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
                    meta.current_page >= meta.last_page || patientsQuery.isFetching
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

      <PatientFormModal
        open={createOpen}
        editingPatient={null}
        onClose={() => setCreateOpen(false)}
        onSaved={handleCreated}
        createPatientFn={patientsApi.createPatient}
      />
    </div>
  );
}
