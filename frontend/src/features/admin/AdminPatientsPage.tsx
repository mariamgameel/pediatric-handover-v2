import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  ArrowDownAZ,
  ArrowUpZA,
  ChevronLeft,
  ChevronRight,
  ExternalLink,
  Pencil,
  Plus,
  Search,
  Trash2,
  Users,
  X,
} from 'lucide-react';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import * as patientsApi from '@/api/patients';
import { queryKeys } from '@/api/queryKeys';
import type { Gender, Patient } from '@/api/types';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useToast } from '@/components/ToastProvider';
import { useDebounce } from '@/hooks/useDebounce';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { en, formatMessage } from '@/i18n/en';
import { formatHospitalDate, formatPediatricAge } from '@/lib/datetime';
import { DeletePatientModal } from './DeletePatientModal';
import { PatientFormModal } from './PatientFormModal';

const PER_PAGE = 20;

function AdminPatientsSkeleton() {
  return (
    <div className="space-y-3" aria-busy="true" aria-label={en.app.loading}>
      {Array.from({ length: 5 }).map((_, idx) => (
        <div
          key={idx}
          className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"
        >
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div className="space-y-2">
              <Skeleton className="h-5 w-48" />
              <Skeleton className="h-4 w-36" />
            </div>
            <Skeleton className="h-9 w-40" />
          </div>
        </div>
      ))}
    </div>
  );
}

export function AdminPatientsPage() {
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const cooldown = useRateLimitCooldown();

  const [searchInput, setSearchInput] = useState('');
  const [gender, setGender] = useState<Gender | ''>('');
  const [direction, setDirection] = useState<'asc' | 'desc'>('asc');
  const [page, setPage] = useState(1);

  const [formOpen, setFormOpen] = useState(false);
  const [editingPatient, setEditingPatient] = useState<Patient | null>(null);
  const [deletingPatient, setDeletingPatient] = useState<Patient | null>(null);

  const debouncedSearch = useDebounce(searchInput, 300);

  useEffect(() => {
    setPage(1);
  }, [debouncedSearch, gender, direction]);

  const queryParams = {
    search: debouncedSearch.trim() || undefined,
    gender: gender || undefined,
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

  const openCreateModal = () => {
    setEditingPatient(null);
    setFormOpen(true);
  };

  const openEditModal = (patient: Patient) => {
    setEditingPatient(patient);
    setFormOpen(true);
  };

  const handleSaved = (patient: Patient, mode: 'create' | 'edit') => {
    setFormOpen(false);
    setEditingPatient(null);
    void queryClient.invalidateQueries({ queryKey: queryKeys.patients.all });
    showToast(
      formatMessage(
        mode === 'create'
          ? en.admin.patients.createdToast
          : en.admin.patients.updatedToast,
        { name: patient.full_name },
      ),
      'success',
    );
  };

  const handleDeleted = (patient: Patient) => {
    setDeletingPatient(null);
    void queryClient.invalidateQueries({ queryKey: queryKeys.patients.all });
    showToast(
      formatMessage(en.admin.patients.deletedToast, {
        patientId: patient.patient_id,
      }),
      'success',
    );
  };

  const patients = patientsQuery.data?.data ?? [];
  const meta = patientsQuery.data?.meta;
  const hasFilters = Boolean(searchInput.trim() || gender);

  return (
    <div className="space-y-5">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="space-y-1">
          <h1 className="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            {en.admin.patients.title}
          </h1>
          <p className="text-sm text-slate-600 dark:text-slate-400">
            {en.admin.patients.subtitle}
          </p>
        </div>

        <Button
          onClick={openCreateModal}
          leftIcon={<Plus className="h-4 w-4" aria-hidden="true" />}
        >
          {en.admin.patients.createButton}
        </Button>
      </div>

      {/* Filters toolbar */}
      <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
          <div className="relative flex-1">
            <label htmlFor="admin-patient-search" className="sr-only">
              {en.patients.searchLabel}
            </label>
            <Search
              className="pointer-events-none absolute start-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"
              aria-hidden="true"
            />
            <input
              id="admin-patient-search"
              type="search"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder={en.patients.searchPlaceholder}
              maxLength={100}
              className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white py-2.5 pe-10 ps-10 text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500 dark:focus:border-clinical-400"
            />
            {searchInput && (
              <button
                type="button"
                onClick={() => setSearchInput('')}
                aria-label={en.patients.clearSearch}
                className="absolute end-2 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-md text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 dark:hover:text-slate-200"
              >
                <X className="h-4 w-4" aria-hidden="true" />
              </button>
            )}
          </div>

          <div className="flex flex-wrap items-center gap-2 sm:flex-nowrap">
            <div className="flex-1 sm:flex-initial">
              <label htmlFor="admin-patient-gender-filter" className="sr-only">
                {en.patients.genderLabel}
              </label>
              <select
                id="admin-patient-gender-filter"
                value={gender}
                onChange={(e) => setGender(e.target.value as Gender | '')}
                className="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none sm:w-auto dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-clinical-400"
              >
                <option value="">{en.patients.genderAll}</option>
                <option value="male">{en.patients.genderMale}</option>
                <option value="female">{en.patients.genderFemale}</option>
              </select>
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
              className="flex-1 sm:flex-initial"
            >
              {direction === 'asc' ? en.patients.sortAsc : en.patients.sortDesc}
            </Button>
          </div>
        </div>
      </div>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />

      {patientsQuery.isLoading ? (
        <AdminPatientsSkeleton />
      ) : patientsQuery.isError ? (
        <ErrorState
          title={en.patients.errorTitle}
          message={getErrorMessage(patientsQuery.error)}
          onRetry={() => void patientsQuery.refetch()}
          retryDisabled={cooldown.isLocked}
        />
      ) : patients.length === 0 ? (
        <EmptyState
          icon={<Users className="h-6 w-6" aria-hidden="true" />}
          title={
            hasFilters
              ? en.patients.emptyFilteredTitle
              : en.patients.emptyTitle
          }
          description={
            hasFilters
              ? en.patients.emptyFilteredDescription
              : en.patients.emptyDescription
          }
          action={
            hasFilters ? (
              <Button
                variant="secondary"
                onClick={() => {
                  setSearchInput('');
                  setGender('');
                }}
              >
                {en.patients.clearFilters}
              </Button>
            ) : (
              <Button onClick={openCreateModal}>
                {en.admin.patients.createButton}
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
          <ul className="space-y-2.5" aria-label={en.admin.patients.title}>
            {patients.map((patient) => {
              const isMale = patient.gender === 'male';
              return (
                <li
                  key={patient.patient_id}
                  data-testid={`admin-patient-row-${patient.patient_id}`}
                  className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900"
                >
                  <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <Link
                          to={`/patients/${encodeURIComponent(patient.patient_id)}`}
                          className="truncate text-base font-semibold text-slate-900 hover:text-clinical-700 hover:underline dark:text-slate-100 dark:hover:text-clinical-300"
                        >
                          {patient.full_name}
                        </Link>
                        <span
                          className={[
                            'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium',
                            isMale
                              ? 'bg-sky-100 text-sky-900 dark:bg-sky-950/70 dark:text-sky-200'
                              : 'bg-rose-100 text-rose-900 dark:bg-rose-950/70 dark:text-rose-200',
                          ].join(' ')}
                        >
                          {isMale
                            ? en.patients.genderMale
                            : en.patients.genderFemale}
                        </span>
                      </div>

                      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
                        <span className="font-mono font-medium text-slate-800 dark:text-slate-200">
                          {patient.patient_id}
                        </span>
                        <span>
                          {en.patients.ageLabel}:{' '}
                          <strong className="text-slate-900 dark:text-slate-100">
                            {formatPediatricAge(patient.date_of_birth)}
                          </strong>
                        </span>
                        <span>
                          {en.patients.dobPrefix}:{' '}
                          {formatHospitalDate(patient.date_of_birth)}
                        </span>
                      </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3 lg:border-t-0 lg:pt-0 dark:border-slate-800">
                      <Link
                        to={`/patients/${encodeURIComponent(patient.patient_id)}`}
                        className="inline-flex min-h-[38px] items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium text-clinical-700 transition-colors hover:bg-clinical-50 dark:text-clinical-300 dark:hover:bg-clinical-950/60"
                      >
                        <ExternalLink className="h-4 w-4" aria-hidden="true" />
                        <span>{en.admin.patients.timelineAction}</span>
                      </Link>

                      <Button
                        variant="secondary"
                        size="sm"
                        onClick={() => openEditModal(patient)}
                        leftIcon={<Pencil className="h-4 w-4" aria-hidden="true" />}
                      >
                        {en.admin.patients.editAction}
                      </Button>

                      <Button
                        variant="danger"
                        size="sm"
                        onClick={() => setDeletingPatient(patient)}
                        leftIcon={<Trash2 className="h-4 w-4" aria-hidden="true" />}
                      >
                        {en.admin.patients.deleteAction}
                      </Button>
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
                    ? en.patients.paginationSummarySingle
                    : en.patients.paginationSummary,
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
                  leftIcon={<ChevronLeft className="h-4 w-4" aria-hidden="true" />}
                >
                  {en.patients.previousPage}
                </Button>
                <Button
                  variant="secondary"
                  size="sm"
                  onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
                  disabled={
                    meta.current_page >= meta.last_page || patientsQuery.isFetching
                  }
                >
                  <span>{en.patients.nextPage}</span>
                  <ChevronRight className="h-4 w-4" aria-hidden="true" />
                </Button>
              </div>
            </nav>
          )}
        </div>
      )}

      <PatientFormModal
        open={formOpen}
        editingPatient={editingPatient}
        onClose={() => {
          setFormOpen(false);
          setEditingPatient(null);
        }}
        onSaved={handleSaved}
      />

      <DeletePatientModal
        patient={deletingPatient}
        onClose={() => setDeletingPatient(null)}
        onDeleted={handleDeleted}
      />
    </div>
  );
}
