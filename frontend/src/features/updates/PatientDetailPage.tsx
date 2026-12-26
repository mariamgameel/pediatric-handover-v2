import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import {
  type InfiniteData,
  useInfiniteQuery,
  useQuery,
  useQueryClient,
} from '@tanstack/react-query';
import {
  AlertTriangle,
  ArrowLeft,
  ArrowRightLeft,
  BedDouble,
  Calendar,
  ChevronDown,
  ChevronUp,
  ClipboardList,
  FilePlus2,
  FileText,
  Filter,
  History,
  Info,
  MessageSquareText,
  Pencil,
  Scale,
  Stethoscope,
  X,
} from 'lucide-react';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import * as patientsApi from '@/api/patients';
import { queryKeys } from '@/api/queryKeys';
import type {
  ApiResponseResult,
  ClinicalUpdate,
  CursorPaginationMeta,
  DoctorDirectoryEntry,
  Patient,
  PatientAdmissionStatus,
} from '@/api/types';
import * as updatesApi from '@/api/updates';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useToast } from '@/components/ToastProvider';
import { useAuth } from '@/features/auth/AuthContext';
import { ChangePatientStatusModal } from '@/features/patients/ChangePatientStatusModal';
import { EditClinicalProfileModal } from '@/features/patients/EditClinicalProfileModal';
import { PatientAllergyBanner } from '@/features/patients/PatientAllergyBanner';
import { PatientStatusBadge } from '@/features/patients/PatientStatusBadge';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';
import {
  formatHospitalDate,
  formatHospitalDateTime,
  formatPediatricAge,
} from '@/lib/datetime';
import { env } from '@/lib/env';
import { ClinicalUpdateCard } from './ClinicalUpdateCard';
import { ClinicalUpdateComposer } from './ClinicalUpdateComposer';
import { DoctorDirectoryFilter } from './DoctorDirectoryFilter';

const UPDATES_PER_PAGE = 20;

type SincePreset = 'all' | '24h' | '7d' | 'custom';
type UpdatesPage = ApiResponseResult<ClinicalUpdate[], CursorPaginationMeta>;

function PatientHeaderSkeleton() {
  return (
    <div
      aria-busy="true"
      className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
    >
      <div className="space-y-3">
        <Skeleton className="h-7 w-56" />
        <div className="flex flex-wrap gap-3">
          <Skeleton className="h-5 w-28" />
          <Skeleton className="h-5 w-24" />
          <Skeleton className="h-5 w-36" />
        </div>
      </div>
    </div>
  );
}

function TimelineSkeleton() {
  const { t } = useI18n();
  return (
    <div className="space-y-3" aria-busy="true" aria-label={t.app.loading}>
      {Array.from({ length: 3 }).map((_, idx) => (
        <div
          key={idx}
          className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
          <div className="flex items-center justify-between gap-4">
            <Skeleton className="h-4 w-44" />
            <Skeleton className="h-4 w-28" />
          </div>
          <Skeleton className="h-4 w-full" />
          <Skeleton className="h-4 w-5/6" />
        </div>
      ))}
    </div>
  );
}

function StatusHistoryPanel({ patientId }: { patientId: string }) {
  const { t } = useI18n();
  const historyQuery = useQuery({
    queryKey: queryKeys.patients.statusHistory(patientId),
    queryFn: () => patientsApi.getPatientStatusHistory(patientId),
  });

  const statusLabel = (status: PatientAdmissionStatus | null): string => {
    if (!status) return t.patients.statusInitialLabel;
    switch (status) {
      case 'admitted':
        return t.patients.statusAdmitted;
      case 'transferred':
        return t.patients.statusTransferred;
      case 'discharged':
        return t.patients.statusDischarged;
    }
  };

  if (historyQuery.isLoading) {
    return (
      <div className="mt-3 space-y-2 border-t border-slate-100 pt-3 dark:border-slate-800">
        <Skeleton className="h-4 w-48" />
        <Skeleton className="h-12 w-full" />
      </div>
    );
  }

  if (historyQuery.isError) {
    return (
      <div
        role="alert"
        className="mt-3 flex items-center justify-between gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 dark:border-red-900 dark:bg-red-950/50 dark:text-red-200"
      >
        <span>{t.patients.statusHistoryError}</span>
        <button
          type="button"
          onClick={() => void historyQuery.refetch()}
          className="font-semibold underline"
        >
          {t.app.retry}
        </button>
      </div>
    );
  }

  const events = historyQuery.data?.data ?? [];

  return (
    <div className="mt-3 space-y-2.5 border-t border-slate-100 pt-3 dark:border-slate-800">
      <div className="space-y-1">
        <h3 className="text-xs font-semibold uppercase tracking-wide text-slate-600 dark:text-slate-400">
          {t.patients.statusHistoryTitle}
        </h3>
        <p className="flex items-start gap-1.5 text-xs text-slate-600 dark:text-slate-400">
          <Info className="mt-0.5 h-3.5 w-3.5 shrink-0 text-slate-500" aria-hidden="true" />
          <span>{t.patients.statusHistoryCoverageNote}</span>
        </p>
      </div>

      {events.length === 0 ? (
        <p className="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2.5 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-800/40 dark:text-slate-400">
          {t.patients.statusHistoryEmpty}
        </p>
      ) : (
        <ol className="space-y-2">
          {events.map((ev) => (
            <li
              key={ev.event_id}
              className="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2 text-xs dark:border-slate-800 dark:bg-slate-800/40"
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-semibold text-slate-900 dark:text-slate-100">
                  {formatMessage(t.patients.statusTransitionArrow, {
                    from: statusLabel(ev.from_status),
                    to: statusLabel(ev.to_status),
                  })}
                </span>
                <time
                  dateTime={ev.effective_at}
                  className="text-slate-600 dark:text-slate-400"
                >
                  {formatHospitalDateTime(ev.effective_at)}
                </time>
              </div>
              <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-slate-600 dark:text-slate-400">
                <span>
                  {formatMessage(t.patients.statusChangedBy, {
                    doctor: ev.changed_by.full_name || ev.changed_by.doctor_id,
                  })}{' '}
                  (<bdi dir="ltr" className="font-mono">{ev.changed_by.doctor_id}</bdi>)
                </span>
                {ev.destination && (
                  <span>
                    {t.patients.transferDestinationLabel}:{' '}
                    <strong className="text-slate-800 dark:text-slate-200">
                      {ev.destination}
                    </strong>
                  </span>
                )}
              </div>
              {ev.note && (
                <p
                  dir="auto"
                  className="mt-1 whitespace-pre-wrap text-slate-700 dark:text-slate-300"
                >
                  {ev.note}
                </p>
              )}
            </li>
          ))}
        </ol>
      )}
    </div>
  );
}

function ClinicalProfileHistoryPanel({ patientId }: { patientId: string }) {
  const { t } = useI18n();
  const historyQuery = useQuery({
    queryKey: queryKeys.patients.clinicalProfileHistory(patientId),
    queryFn: () => patientsApi.getPatientClinicalProfileHistory(patientId),
  });

  const fieldLabel = (field: string): string => {
    const names = t.patients.clinicalFieldNames as Record<string, string>;
    return names[field] ?? field;
  };

  const formatFieldValue = (field: string, value: unknown): string => {
    if (value === null || value === undefined || value === '') {
      return t.patients.clinicalProfileValueEmpty;
    }
    if (Array.isArray(value)) {
      return value.length > 0
        ? value.map(String).join(', ')
        : t.patients.clinicalProfileValueEmpty;
    }
    if (field === 'allergy_status') {
      if (value === 'unknown') return t.patients.allergyUnknownBadge;
      if (value === 'none_known') return t.patients.allergyNoneKnownBadge;
      if (value === 'has_allergies') return t.patients.allergyHasAllergiesTitle;
    }
    return String(value);
  };

  if (historyQuery.isLoading) {
    return (
      <div className="mt-3 space-y-2 border-t border-slate-100 pt-3 dark:border-slate-800">
        <Skeleton className="h-4 w-48" />
        <Skeleton className="h-12 w-full" />
      </div>
    );
  }

  if (historyQuery.isError) {
    return (
      <div
        role="alert"
        className="mt-3 flex items-center justify-between gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 dark:border-red-900 dark:bg-red-950/50 dark:text-red-200"
      >
        <span>{t.patients.clinicalProfileHistoryError}</span>
        <button
          type="button"
          onClick={() => void historyQuery.refetch()}
          className="font-semibold underline"
        >
          {t.app.retry}
        </button>
      </div>
    );
  }

  const events = historyQuery.data?.data ?? [];

  return (
    <div className="mt-3 space-y-2.5 border-t border-slate-100 pt-3 dark:border-slate-800">
      <h3 className="text-xs font-semibold uppercase tracking-wide text-slate-600 dark:text-slate-400">
        {t.patients.clinicalProfileHistoryTitle}
      </h3>

      {events.length === 0 ? (
        <p className="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2.5 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-800/40 dark:text-slate-400">
          {t.patients.clinicalProfileHistoryEmpty}
        </p>
      ) : (
        <ol className="space-y-2">
          {events.map((ev) => (
            <li
              key={ev.event_id}
              className="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2 text-xs dark:border-slate-800 dark:bg-slate-800/40"
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-semibold text-slate-900 dark:text-slate-100">
                  {formatMessage(t.patients.clinicalProfileChangedBy, {
                    doctor: ev.changed_by.full_name || ev.changed_by.doctor_id,
                  })}{' '}
                  (<bdi dir="ltr" className="font-mono font-normal">{ev.changed_by.doctor_id}</bdi>)
                </span>
                <time
                  dateTime={ev.created_at}
                  className="text-slate-600 dark:text-slate-400"
                >
                  {formatHospitalDateTime(ev.created_at)}
                </time>
              </div>
              <ul className="mt-1.5 space-y-1 text-slate-700 dark:text-slate-300">
                {ev.changed_fields.map((field) => (
                  <li key={field} className="flex flex-wrap items-baseline gap-1.5">
                    <span className="font-medium text-slate-800 dark:text-slate-200">
                      {fieldLabel(field)}:
                    </span>
                    <span className="text-slate-500 line-through dark:text-slate-400" dir="auto">
                      {formatFieldValue(field, ev.old_values[field])}
                    </span>
                    <span aria-hidden="true">→</span>
                    <span className="font-semibold text-slate-900 dark:text-slate-100" dir="auto">
                      {formatFieldValue(field, ev.new_values[field])}
                    </span>
                  </li>
                ))}
              </ul>
            </li>
          ))}
        </ol>
      )}
    </div>
  );
}

function isProxyAdmissionDate(patient: Patient): boolean {
  if (!patient.admitted_at || patient.status_changed_at) {
    return false;
  }
  const admittedMs = Date.parse(patient.admitted_at);
  const createdMs = Date.parse(patient.created_at);
  if (Number.isNaN(admittedMs) || Number.isNaN(createdMs)) {
    return false;
  }
  return Math.abs(admittedMs - createdMs) <= 1000;
}

function PatientHeader({
  patient,
  onOpenChangeStatus,
  onOpenEditClinicalProfile,
}: {
  patient: Patient;
  onOpenChangeStatus: () => void;
  onOpenEditClinicalProfile: () => void;
}) {
  const { t } = useI18n();
  const [showStatusHistory, setShowStatusHistory] = useState(false);
  const [showProfileHistory, setShowProfileHistory] = useState(false);

  const isMale = patient.gender === 'male';
  const age = formatPediatricAge(patient.date_of_birth);
  const dob = formatHospitalDate(patient.date_of_birth);
  const isProxyAdmittedAt = isProxyAdmissionDate(patient);
  const associatedDiagnoses = Array.isArray(patient.associated_diagnoses)
    ? patient.associated_diagnoses
    : [];

  return (
    <header className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:p-5 dark:border-slate-800 dark:bg-slate-900">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0 space-y-1.5">
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-xl font-semibold tracking-tight text-slate-900 sm:text-2xl dark:text-slate-50">
              {patient.full_name}
            </h1>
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
            <PatientStatusBadge status={patient.status} />
          </div>

          <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-600 dark:text-slate-400">
            <bdi
              dir="ltr"
              className="font-mono text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {patient.patient_id}
            </bdi>
            {patient.file_number && (
              <span className="inline-flex items-center gap-1 text-xs">
                <FileText className="h-3.5 w-3.5 text-slate-400" aria-hidden="true" />
                <span>{t.patients.fileNumberLabel}:</span>{' '}
                <bdi dir="ltr" className="font-mono font-semibold text-slate-800 dark:text-slate-200">
                  {patient.file_number}
                </bdi>
              </span>
            )}
            {patient.bed_number && (
              <span className="inline-flex items-center gap-1 rounded-md bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-800 dark:bg-slate-800 dark:text-slate-200">
                <BedDouble className="h-3.5 w-3.5 text-slate-500" aria-hidden="true" />
                <span>
                  {t.patients.bedNumberLabel}: {patient.bed_number}
                </span>
              </span>
            )}
            <span>
              {t.patients.ageLabel}:{' '}
              <strong className="font-semibold text-slate-900 dark:text-slate-100">
                {age}
              </strong>
            </span>
            <span>
              {t.patients.dobPrefix}: {dob}
            </span>
          </div>

          {/* Admission status metadata */}
          {(patient.admitted_at ||
            patient.transfer_destination ||
            patient.status_note) && (
            <div className="space-y-1 pt-1 text-xs text-slate-600 dark:text-slate-400">
              <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                {patient.admitted_at && (
                  <span>
                    {isProxyAdmittedAt
                      ? t.patients.admittedAtProxyLabel
                      : t.patients.admittedAtLabel}
                    :{' '}
                    <strong className="font-medium text-slate-800 dark:text-slate-200">
                      {formatHospitalDateTime(patient.admitted_at)}
                    </strong>
                  </span>
                )}
                {patient.status_changed_at && (
                  <span>
                    {t.patients.statusChangedAtLabel}:{' '}
                    {formatHospitalDateTime(patient.status_changed_at)}
                  </span>
                )}
                {patient.transfer_destination && (
                  <span>
                    {t.patients.transferDestinationLabel}:{' '}
                    <strong className="font-medium text-slate-800 dark:text-slate-200">
                      {patient.transfer_destination}
                    </strong>
                  </span>
                )}
                {patient.status_note && (
                  <span dir="auto">
                    {t.patients.statusNoteLabel}: {patient.status_note}
                  </span>
                )}
              </div>

              {isProxyAdmittedAt && (
                <p className="flex items-start gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                  <Info
                    className="mt-0.5 h-3.5 w-3.5 shrink-0"
                    aria-hidden="true"
                  />
                  <span>{t.patients.admittedAtProxyHint}</span>
                </p>
              )}
            </div>
          )}
        </div>

        <div className="flex flex-col items-start gap-2 sm:items-end">
          <div className="flex flex-wrap items-center gap-2">
            <Button
              type="button"
              variant="secondary"
              size="sm"
              onClick={onOpenEditClinicalProfile}
              leftIcon={<Pencil className="h-4 w-4" aria-hidden="true" />}
            >
              {t.patients.editClinicalProfileAction}
            </Button>

            <Button
              type="button"
              variant="secondary"
              size="sm"
              onClick={onOpenChangeStatus}
              leftIcon={<ArrowRightLeft className="h-4 w-4" aria-hidden="true" />}
            >
              {t.patients.changeStatusAction}
            </Button>

            <Button
              type="button"
              variant="ghost"
              size="sm"
              aria-expanded={showProfileHistory}
              onClick={() => setShowProfileHistory((prev) => !prev)}
              leftIcon={<ClipboardList className="h-4 w-4" aria-hidden="true" />}
            >
              <span>
                {showProfileHistory
                  ? t.patients.clinicalProfileHistoryToggleHide
                  : t.patients.clinicalProfileHistoryToggleShow}
              </span>
              {showProfileHistory ? (
                <ChevronUp className="ms-1 h-3.5 w-3.5" aria-hidden="true" />
              ) : (
                <ChevronDown className="ms-1 h-3.5 w-3.5" aria-hidden="true" />
              )}
            </Button>

            <Button
              type="button"
              variant="ghost"
              size="sm"
              aria-expanded={showStatusHistory}
              onClick={() => setShowStatusHistory((prev) => !prev)}
              leftIcon={<History className="h-4 w-4" aria-hidden="true" />}
            >
              <span>
                {showStatusHistory
                  ? t.patients.statusHistoryToggleHide
                  : t.patients.statusHistoryToggleShow}
              </span>
              {showStatusHistory ? (
                <ChevronUp className="ms-1 h-3.5 w-3.5" aria-hidden="true" />
              ) : (
                <ChevronDown className="ms-1 h-3.5 w-3.5" aria-hidden="true" />
              )}
            </Button>
          </div>

          <p className="text-xs text-slate-500 dark:text-slate-400">
            {formatMessage(t.patients.hospitalTimeNotice, {
              timezone: env.hospitalTimezone,
            })}
          </p>
        </div>
      </div>

      {/* Prominent allergy safety banner */}
      <PatientAllergyBanner
        status={patient.allergy_status}
        allergies={patient.allergies}
      />

      {/* Clinical profile summary cards: Latest Weight, Responsible Doctor, Diagnoses */}
      <div className="grid grid-cols-1 gap-3 border-t border-slate-100 pt-3.5 sm:grid-cols-2 lg:grid-cols-3 dark:border-slate-800">
        {/* Latest weight (derived from clinical observations) */}
        <div
          data-testid="patient-latest-weight-card"
          className="rounded-lg border border-slate-200 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-800/40"
        >
          <div className="flex items-center gap-1.5 text-xs font-medium text-slate-600 dark:text-slate-400">
            <Scale className="h-3.5 w-3.5 text-clinical-600 dark:text-clinical-400" aria-hidden="true" />
            <span>{t.patients.latestWeightLabel}</span>
          </div>
          {patient.latest_weight ? (
            <div className="mt-1 space-y-1">
              <div className="flex flex-wrap items-baseline gap-2">
                <span
                  dir="ltr"
                  className="text-base font-bold text-slate-900 dark:text-slate-50"
                >
                  {patient.latest_weight.value} {patient.latest_weight.unit}
                </span>
                <time
                  dateTime={patient.latest_weight.observed_at}
                  title={formatHospitalDateTime(patient.latest_weight.observed_at)}
                  className="text-xs text-slate-600 dark:text-slate-400"
                >
                  {formatMessage(t.patients.latestWeightRecordedOn, {
                    date: formatHospitalDate(patient.latest_weight.observed_at),
                  })}
                </time>
              </div>
              {patient.latest_weight.source_corrected && (
                <div
                  role="alert"
                  data-testid="verify-weight-warning"
                  className="inline-flex items-start gap-1.5 rounded-md border border-amber-300 bg-amber-50 px-2 py-1 text-xs font-semibold text-amber-950 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-100"
                  title={t.patients.latestWeightVerifyHint}
                >
                  <AlertTriangle
                    className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-600 dark:text-amber-400"
                    aria-hidden="true"
                  />
                  <span>{t.patients.latestWeightVerifyWarning}</span>
                </div>
              )}
            </div>
          ) : (
            <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
              {t.patients.latestWeightEmpty}
            </p>
          )}
        </div>

        {/* Responsible doctor */}
        <div className="rounded-lg border border-slate-200 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-800/40">
          <div className="flex items-center gap-1.5 text-xs font-medium text-slate-600 dark:text-slate-400">
            <Stethoscope className="h-3.5 w-3.5 text-clinical-600 dark:text-clinical-400" aria-hidden="true" />
            <span>{t.patients.responsibleDoctorLabel}</span>
          </div>
          {patient.responsible_doctor ? (
            <div className="mt-1 space-y-0.5">
              <div className="flex flex-wrap items-center gap-1.5">
                <span className="text-sm font-semibold text-slate-900 dark:text-slate-100">
                  {patient.responsible_doctor.full_name}
                </span>
                {!patient.responsible_doctor.is_active && (
                  <span className="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-900 dark:bg-amber-950/60 dark:text-amber-200">
                    {t.patients.responsibleDoctorInactiveBadge}
                  </span>
                )}
              </div>
              <p className="font-mono text-xs text-slate-500 dark:text-slate-400">
                <bdi dir="ltr">{patient.responsible_doctor.doctor_id}</bdi>
              </p>
            </div>
          ) : (
            <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
              {t.patients.responsibleDoctorUnassigned}
            </p>
          )}
        </div>

        {/* Diagnoses */}
        <div className="rounded-lg border border-slate-200 bg-slate-50/70 p-3 sm:col-span-2 lg:col-span-1 dark:border-slate-800 dark:bg-slate-800/40">
          <div className="text-xs font-medium text-slate-600 dark:text-slate-400">
            {t.patients.mainDiagnosisLabel}
          </div>
          <p
            dir="auto"
            className="mt-1 text-sm font-semibold text-slate-900 dark:text-slate-100"
          >
            {patient.main_diagnosis || t.patients.clinicalProfileValueEmpty}
          </p>
          {associatedDiagnoses.length > 0 && (
            <div className="mt-2 space-y-1">
              <p className="text-[11px] font-medium text-slate-500 dark:text-slate-400">
                {t.patients.associatedDiagnosesLabel}
              </p>
              <ul className="flex flex-wrap gap-1">
                {associatedDiagnoses.map((diag) => (
                  <li
                    key={diag}
                    dir="auto"
                    className="inline-flex items-center rounded-full border border-slate-300 bg-white px-2 py-0.5 text-xs text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                  >
                    {diag}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>
      </div>

      {showProfileHistory && (
        <ClinicalProfileHistoryPanel patientId={patient.patient_id} />
      )}

      {showStatusHistory && <StatusHistoryPanel patientId={patient.patient_id} />}
    </header>
  );
}

export function PatientDetailPage() {
  const { t } = useI18n();
  const { patientId = '' } = useParams<{ patientId: string }>();
  const { doctor } = useAuth();
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const cooldown = useRateLimitCooldown();

  const composerTextareaRef = useRef<HTMLTextAreaElement>(null);

  const [correctingUpdate, setCorrectingUpdate] = useState<ClinicalUpdate | null>(
    null,
  );
  const [highlightedUpdateId, setHighlightedUpdateId] = useState<string | null>(
    null,
  );
  const [statusModalOpen, setStatusModalOpen] = useState(false);
  const [clinicalProfileModalOpen, setClinicalProfileModalOpen] = useState(false);

  // Timeline filters
  const [sincePreset, setSincePreset] = useState<SincePreset>('all');
  const [presetSinceIso, setPresetSinceIso] = useState<string>('');
  const [customSinceInput, setCustomSinceInput] = useState<string>('');
  const [selectedAuthor, setSelectedAuthor] =
    useState<DoctorDirectoryEntry | null>(null);
  const [urgentOnly, setUrgentOnly] = useState(false);

  const effectiveDoctorId = selectedAuthor?.doctor_id;

  const effectiveSinceIso = useMemo(() => {
    if (sincePreset === 'all') return undefined;
    if (sincePreset === '24h' || sincePreset === '7d') {
      return presetSinceIso || undefined;
    }
    if (!customSinceInput) return undefined;
    const parsed = new Date(customSinceInput);
    return Number.isNaN(parsed.getTime()) ? undefined : parsed.toISOString();
  }, [sincePreset, presetSinceIso, customSinceInput]);

  // Reset local state when switching patient
  useEffect(() => {
    setCorrectingUpdate(null);
    setHighlightedUpdateId(null);
    setStatusModalOpen(false);
    setClinicalProfileModalOpen(false);
  }, [patientId]);

  const patientQuery = useQuery({
    queryKey: queryKeys.patients.detail(patientId),
    queryFn: () => patientsApi.getPatient(patientId),
    enabled: Boolean(patientId),
  });

  const timelineFilters = useMemo(
    () => ({
      per_page: UPDATES_PER_PAGE,
      since: effectiveSinceIso,
      doctor_id: effectiveDoctorId,
      urgent_only: urgentOnly ? true : undefined,
    }),
    [effectiveSinceIso, effectiveDoctorId, urgentOnly],
  );

  const timelineQueryKey = useMemo(
    () => queryKeys.updates.byPatient(patientId, timelineFilters),
    [patientId, timelineFilters],
  );

  const timelineQuery = useInfiniteQuery<
    UpdatesPage,
    Error,
    InfiniteData<UpdatesPage, string | undefined>,
    ReturnType<typeof queryKeys.updates.byPatient>,
    string | undefined
  >({
    queryKey: timelineQueryKey,
    queryFn: ({ pageParam }) =>
      updatesApi.listPatientUpdates(patientId, {
        ...timelineFilters,
        cursor: pageParam,
      }),
    initialPageParam: undefined,
    getNextPageParam: (lastPage) =>
      lastPage.meta?.has_more && lastPage.meta.next_cursor
        ? lastPage.meta.next_cursor
        : undefined,
    enabled: Boolean(patientId) && !patientQuery.isError,
  });

  useEffect(() => {
    const err = patientQuery.error ?? timelineQuery.error;
    if (err && isApiClientError(err) && err.status === 429) {
      cooldown.startCooldown(err.retryAfterSeconds);
    }
  }, [patientQuery.error, timelineQuery.error, cooldown.startCooldown]);

  const updates = useMemo(() => {
    const seen = new Set<string>();
    const list: ClinicalUpdate[] = [];
    for (const page of timelineQuery.data?.pages ?? []) {
      for (const item of page.data) {
        if (!seen.has(item.update_id)) {
          seen.add(item.update_id);
          list.push(item);
        }
      }
    }
    return list;
  }, [timelineQuery.data]);

  const loadedUpdateIds = useMemo(
    () => new Set(updates.map((item) => item.update_id)),
    [updates],
  );

  const hasActiveFilters = Boolean(
    sincePreset !== 'all' || selectedAuthor || urgentOnly,
  );

  const handleSincePresetChange = (next: SincePreset) => {
    setSincePreset(next);
    if (next === '24h') {
      setPresetSinceIso(new Date(Date.now() - 24 * 60 * 60 * 1000).toISOString());
    } else if (next === '7d') {
      setPresetSinceIso(
        new Date(Date.now() - 7 * 24 * 60 * 60 * 1000).toISOString(),
      );
    } else {
      setPresetSinceIso('');
    }
  };

  const clearFilters = () => {
    setSincePreset('all');
    setPresetSinceIso('');
    setCustomSinceInput('');
    setSelectedAuthor(null);
    setUrgentOnly(false);
  };

  const focusComposer = useCallback(() => {
    const el = composerTextareaRef.current;
    if (!el) return;
    if (typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    el.focus();
  }, []);

  const handleStartCorrection = useCallback(
    (update: ClinicalUpdate) => {
      setCorrectingUpdate(update);
      window.setTimeout(() => {
        focusComposer();
      }, 0);
    },
    [focusComposer],
  );

  const handleJumpToUpdate = useCallback((targetUpdateId: string) => {
    const targetEl = document.getElementById(`update-${targetUpdateId}`);
    if (targetEl) {
      if (typeof targetEl.scrollIntoView === 'function') {
        targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
      targetEl.focus({ preventScroll: true });
      setHighlightedUpdateId(targetUpdateId);
      window.setTimeout(() => {
        setHighlightedUpdateId((current) =>
          current === targetUpdateId ? null : current,
        );
      }, 2500);
    }
  }, []);

  const handleUpdateSubmitted = useCallback(
    (createdUpdate: ClinicalUpdate, meta: { replayed: boolean }) => {
      const wasCorrection = Boolean(createdUpdate.corrects_update_id);

      // Immediately prepend into the active timeline query cache (deduplicated)
      queryClient.setQueryData<InfiniteData<UpdatesPage, string | undefined>>(
        timelineQueryKey,
        (existing) => {
          if (!existing || existing.pages.length === 0) {
            return existing;
          }

          const alreadyPresent = existing.pages.some((page) =>
            page.data.some((item) => item.update_id === createdUpdate.update_id),
          );

          const nextPages = existing.pages.map((page, index) => {
            let nextItems = page.data;

            if (createdUpdate.corrects_update_id && !alreadyPresent) {
              nextItems = nextItems.map((item) =>
                item.update_id === createdUpdate.corrects_update_id
                  ? {
                      ...item,
                      corrections_count: (item.corrections_count ?? 0) + 1,
                    }
                  : item,
              );
            }

            if (
              index === 0 &&
              !alreadyPresent &&
              (!urgentOnly || createdUpdate.is_urgent)
            ) {
              nextItems = [
                {
                  ...createdUpdate,
                  corrections_count: createdUpdate.corrections_count ?? 0,
                },
                ...nextItems,
              ];
            }

            return {
              ...page,
              data: nextItems,
            };
          });

          return {
            ...existing,
            pages: nextPages,
          };
        },
      );

      void queryClient.invalidateQueries({
        queryKey: ['updates', 'patient', patientId],
        refetchType: 'inactive',
      });
      void queryClient.invalidateQueries({
        queryKey: ['updates', 'recent'],
        refetchType: 'inactive',
      });
      if (createdUpdate.corrects_update_id) {
        void queryClient.invalidateQueries({
          queryKey: queryKeys.updates.detail(createdUpdate.corrects_update_id),
        });
      }

      const hasWeightObservation = Boolean(
        createdUpdate.observations?.some((obs) => obs.type === 'weight'),
      );
      if (hasWeightObservation || wasCorrection) {
        void queryClient.invalidateQueries({
          queryKey: queryKeys.patients.detail(patientId),
        });
        void queryClient.invalidateQueries({
          queryKey: queryKeys.patients.all,
          refetchType: 'inactive',
        });
      }

      setCorrectingUpdate(null);

      if (meta.replayed) {
        showToast(t.updates.replayedToast, 'info');
      } else if (wasCorrection) {
        showToast(t.updates.correctionCreatedToast, 'success');
      } else {
        showToast(t.updates.createdToast, 'success');
      }
    },
    [patientId, queryClient, showToast, t.updates, timelineQueryKey, urgentOnly],
  );

  const handleConflictRefresh = useCallback(() => {
    void queryClient.invalidateQueries({
      queryKey: ['updates', 'patient', patientId],
    });
  }, [patientId, queryClient]);

  const isPatientNotFound =
    patientQuery.isError &&
    isApiClientError(patientQuery.error) &&
    patientQuery.error.status === 404;

  const isOnlyMineActive =
    Boolean(doctor?.doctor_id) &&
    selectedAuthor?.doctor_id === doctor?.doctor_id;

  const patient = patientQuery.data?.data.patient ?? null;

  return (
    <div className="space-y-5 pb-20 lg:pb-6">
      <div>
        <Link
          to="/patients"
          className="inline-flex min-h-[44px] items-center gap-1.5 rounded-lg px-2 py-1.5 text-sm font-medium text-clinical-700 transition-colors hover:bg-clinical-50 sm:min-h-[38px] dark:text-clinical-300 dark:hover:bg-clinical-950/60"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" aria-hidden="true" />
          <span>{t.patients.backToPatients}</span>
        </Link>
      </div>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />

      {/* Patient header */}
      {patientQuery.isLoading ? (
        <PatientHeaderSkeleton />
      ) : isPatientNotFound ? (
        <EmptyState
          title={t.patients.notFoundTitle}
          description={t.patients.notFoundDescription}
          action={
            <Link
              to="/patients"
              className="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-clinical-600 px-4 py-2 text-sm font-semibold text-white hover:bg-clinical-700 dark:bg-clinical-500 dark:text-slate-950"
            >
              {t.patients.backToPatients}
            </Link>
          }
        />
      ) : patientQuery.isError ? (
        <ErrorState
          title={t.patients.errorTitle}
          message={getErrorMessage(patientQuery.error)}
          onRetry={() => void patientQuery.refetch()}
          retryDisabled={cooldown.isLocked}
        />
      ) : patient ? (
        <>
          <PatientHeader
            patient={patient}
            onOpenChangeStatus={() => setStatusModalOpen(true)}
            onOpenEditClinicalProfile={() => setClinicalProfileModalOpen(true)}
          />

          <EditClinicalProfileModal
            open={clinicalProfileModalOpen}
            patient={patient}
            onClose={() => setClinicalProfileModalOpen(false)}
          />

          <ChangePatientStatusModal
            open={statusModalOpen}
            patient={patient}
            onClose={() => setStatusModalOpen(false)}
          />

          {/* Add update / correction composer */}
          <ClinicalUpdateComposer
            patientId={patientId}
            correctingUpdate={correctingUpdate}
            onCancelCorrection={() => setCorrectingUpdate(null)}
            onSubmitted={handleUpdateSubmitted}
            onConflictRefresh={handleConflictRefresh}
            textareaRef={composerTextareaRef}
          />

          {/* Timeline section */}
          <section aria-labelledby="timeline-heading" className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2
                id="timeline-heading"
                className="text-lg font-semibold text-slate-900 dark:text-slate-100"
              >
                {t.updates.timelineTitle}
              </h2>

              {hasActiveFilters && (
                <button
                  type="button"
                  onClick={clearFilters}
                  className="inline-flex min-h-[36px] items-center gap-1 rounded-lg px-2.5 py-1 text-xs font-medium text-clinical-700 hover:bg-clinical-50 dark:text-clinical-300 dark:hover:bg-clinical-950/60"
                >
                  <X className="h-3.5 w-3.5" aria-hidden="true" />
                  <span>{t.updates.filterClear}</span>
                </button>
              )}
            </div>

            {/* Filters */}
            <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
              <div className="flex flex-col gap-3 md:flex-row md:flex-wrap md:items-end">
                {/* Since filter */}
                <div className="min-w-[160px] flex-1 space-y-1">
                  <label
                    htmlFor="timeline-since-preset"
                    className="flex items-center gap-1.5 text-xs font-medium text-slate-700 dark:text-slate-300"
                  >
                    <Calendar className="h-3.5 w-3.5" aria-hidden="true" />
                    <span>{t.updates.filterSinceLabel}</span>
                  </label>
                  <select
                    id="timeline-since-preset"
                    value={sincePreset}
                    onChange={(e) =>
                      handleSincePresetChange(e.target.value as SincePreset)
                    }
                    className="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-clinical-400"
                  >
                    <option value="all">{t.updates.filterSinceAll}</option>
                    <option value="24h">{t.updates.filterSince24h}</option>
                    <option value="7d">{t.updates.filterSince7d}</option>
                    <option value="custom">{t.updates.filterSinceCustom}</option>
                  </select>
                </div>

                {sincePreset === 'custom' && (
                  <div className="min-w-[200px] flex-1 space-y-1">
                    <label
                      htmlFor="timeline-since-custom"
                      className="block text-xs font-medium text-slate-700 dark:text-slate-300"
                    >
                      {t.updates.filterSinceInputLabel}
                    </label>
                    <input
                      id="timeline-since-custom"
                      type="datetime-local"
                      value={customSinceInput}
                      onChange={(e) => setCustomSinceInput(e.target.value)}
                      className="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-clinical-400"
                    />
                  </div>
                )}

                {/* Author searchable dropdown backed by GET /doctors/directory */}
                <DoctorDirectoryFilter
                  selectedDoctorId={selectedAuthor?.doctor_id ?? ''}
                  selectedDoctorLabel={
                    selectedAuthor
                      ? `${selectedAuthor.full_name} (${selectedAuthor.doctor_id})`
                      : undefined
                  }
                  onSelect={setSelectedAuthor}
                />

                <div className="flex flex-wrap items-center gap-2">
                  {/* Urgent only filter */}
                  <Button
                    type="button"
                    variant={urgentOnly ? 'danger' : 'secondary'}
                    aria-pressed={urgentOnly}
                    onClick={() => setUrgentOnly((prev) => !prev)}
                    leftIcon={
                      <AlertTriangle className="h-4 w-4" aria-hidden="true" />
                    }
                  >
                    {t.updates.filterUrgentOnly}
                  </Button>

                  {/* Quick "My updates only" toggle */}
                  {doctor && (
                    <Button
                      type="button"
                      variant={isOnlyMineActive ? 'primary' : 'secondary'}
                      aria-pressed={isOnlyMineActive}
                      onClick={() =>
                        setSelectedAuthor(
                          isOnlyMineActive
                            ? null
                            : {
                                doctor_id: doctor.doctor_id,
                                full_name: doctor.full_name,
                                is_deactivated: false,
                              },
                        )
                      }
                      leftIcon={<Filter className="h-4 w-4" aria-hidden="true" />}
                    >
                      {t.updates.filterOnlyMine}
                    </Button>
                  )}
                </div>
              </div>
            </div>

            {/* Updates list */}
            {timelineQuery.isLoading ? (
              <TimelineSkeleton />
            ) : timelineQuery.isError ? (
              <ErrorState
                title={t.updates.errorTitle}
                message={getErrorMessage(timelineQuery.error)}
                onRetry={() => void timelineQuery.refetch()}
                retryDisabled={cooldown.isLocked}
              />
            ) : updates.length === 0 ? (
              <EmptyState
                icon={
                  <MessageSquareText className="h-6 w-6" aria-hidden="true" />
                }
                title={
                  hasActiveFilters
                    ? t.updates.emptyFilteredTitle
                    : t.updates.emptyTitle
                }
                description={
                  hasActiveFilters
                    ? t.updates.emptyFilteredDescription
                    : t.updates.emptyDescription
                }
                action={
                  hasActiveFilters ? (
                    <Button variant="secondary" onClick={clearFilters}>
                      {t.updates.filterClear}
                    </Button>
                  ) : undefined
                }
              />
            ) : (
              <div className="space-y-3">
                <ol
                  className="space-y-3"
                  aria-label={t.updates.timelineTitle}
                >
                  {updates.map((update) => (
                    <li key={update.update_id}>
                      <ClinicalUpdateCard
                        update={update}
                        currentDoctor={doctor}
                        isHighlighted={highlightedUpdateId === update.update_id}
                        loadedUpdateIds={loadedUpdateIds}
                        onStartCorrection={handleStartCorrection}
                        onJumpToUpdate={handleJumpToUpdate}
                        onFilterByAuthor={(docId) =>
                          setSelectedAuthor({
                            doctor_id: docId,
                            full_name: update.author.full_name,
                            is_deactivated: update.author.is_deactivated,
                          })
                        }
                      />
                    </li>
                  ))}
                </ol>

                {/* Cursor pagination Load More */}
                <div className="flex justify-center pt-2">
                  {timelineQuery.hasNextPage ? (
                    <Button
                      variant="secondary"
                      onClick={() => void timelineQuery.fetchNextPage()}
                      isLoading={timelineQuery.isFetchingNextPage}
                      loadingText={t.updates.loadingMore}
                      disabled={cooldown.isLocked}
                    >
                      {t.updates.loadMore}
                    </Button>
                  ) : (
                    <p className="text-xs text-slate-500 dark:text-slate-400">
                      {t.updates.endOfTimeline}
                    </p>
                  )}
                </div>
              </div>
            )}
          </section>

          {/* Sticky mobile "Add update" action */}
          <div className="fixed bottom-4 end-4 z-30 lg:hidden">
            <Button
              type="button"
              size="lg"
              onClick={focusComposer}
              leftIcon={<FilePlus2 className="h-5 w-5" aria-hidden="true" />}
              className="rounded-full shadow-lg"
            >
              {t.updates.addUpdateMobileButton}
            </Button>
          </div>
        </>
      ) : null}
    </div>
  );
}
