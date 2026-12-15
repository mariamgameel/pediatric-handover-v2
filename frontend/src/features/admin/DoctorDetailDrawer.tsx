import { useQuery } from '@tanstack/react-query';
import { Check, KeyRound, Mail, RotateCcw, ShieldCheck, UserX } from 'lucide-react';
import * as adminDoctorsApi from '@/api/adminDoctors';
import { getErrorMessage } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type { AdminDoctor, AdminDoctorStatus } from '@/api/types';
import { Button } from '@/components/Button';
import { Modal } from '@/components/Modal';
import { ErrorState, Skeleton } from '@/components/StateViews';
import { useI18n } from '@/i18n/I18nContext';
import { formatHospitalDateTime } from '@/lib/datetime';

export function DoctorStatusBadge({ status }: { status: AdminDoctorStatus }) {
  const { t } = useI18n();
  const styles: Record<AdminDoctorStatus, string> = {
    pending:
      'bg-amber-100 text-amber-900 dark:bg-amber-950/70 dark:text-amber-200',
    active:
      'bg-emerald-100 text-emerald-900 dark:bg-emerald-950/70 dark:text-emerald-200',
    deactivated:
      'bg-slate-200 text-slate-800 dark:bg-slate-800 dark:text-slate-300',
  };

  return (
    <span
      className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ${styles[status]}`}
    >
      {t.admin.doctors.statusBadges[status]}
    </span>
  );
}

export interface DoctorDetailDrawerProps {
  doctorId: string | null;
  currentDoctorId: string | null;
  busyDoctorId: string | null;
  onClose: () => void;
  onApprove: (doctor: AdminDoctor) => void;
  onRequestDeactivate: (doctor: AdminDoctor) => void;
  onRestore: (doctor: AdminDoctor) => void;
}

export function DoctorDetailDrawer({
  doctorId,
  currentDoctorId,
  busyDoctorId,
  onClose,
  onApprove,
  onRequestDeactivate,
  onRestore,
}: DoctorDetailDrawerProps) {
  const { t, locale } = useI18n();
  const detailQuery = useQuery({
    queryKey: queryKeys.adminDoctors.detail(doctorId ?? ''),
    queryFn: () => adminDoctorsApi.getAdminDoctor(doctorId ?? ''),
    enabled: Boolean(doctorId),
  });

  const doctor = detailQuery.data?.data.doctor;
  const isSelf = Boolean(doctor && doctor.doctor_id === currentDoctorId);
  const isBusy = Boolean(doctor && busyDoctorId === doctor.doctor_id);

  return (
    <Modal
      open={Boolean(doctorId)}
      onClose={onClose}
      variant="drawer"
      title={doctor ? doctor.full_name : t.admin.doctors.detailTitle}
      description={doctor ? doctor.doctor_id : undefined}
    >
      {detailQuery.isLoading ? (
        <div className="space-y-4" aria-busy="true">
          <Skeleton className="h-6 w-32" />
          <Skeleton className="h-24 w-full" />
          <Skeleton className="h-24 w-full" />
        </div>
      ) : detailQuery.isError ? (
        <ErrorState
          title={t.admin.doctors.detailError}
          message={getErrorMessage(detailQuery.error)}
          onRetry={() => void detailQuery.refetch()}
        />
      ) : doctor ? (
        <div className="space-y-5">
          <div className="flex flex-wrap items-center gap-2">
            <DoctorStatusBadge status={doctor.status} />
            {doctor.is_admin && (
              <span className="inline-flex items-center gap-1 rounded-full bg-clinical-100 px-2.5 py-0.5 text-xs font-semibold text-clinical-800 dark:bg-clinical-900 dark:text-clinical-200">
                <ShieldCheck className="h-3.5 w-3.5" aria-hidden="true" />
                <span>{t.nav.adminBadge}</span>
              </span>
            )}
          </div>

          <dl className="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-slate-50/70 text-sm dark:divide-slate-800 dark:border-slate-800 dark:bg-slate-800/30">
            <div className="flex justify-between gap-4 px-4 py-3">
              <dt className="text-slate-500 dark:text-slate-400">
                {t.admin.doctors.emailLabel}
              </dt>
              <dd className="min-w-0 truncate font-medium text-slate-900 dark:text-slate-100">
                <bdi dir="ltr">{doctor.email}</bdi>
              </dd>
            </div>

            <div className="flex justify-between gap-4 px-4 py-3">
              <dt className="text-slate-500 dark:text-slate-400">
                {t.admin.doctors.phoneLabel}
              </dt>
              <dd className="font-medium text-slate-900 dark:text-slate-100">
                {doctor.phone_number ? <bdi dir="ltr">{doctor.phone_number}</bdi> : t.admin.doctors.notProvided}
              </dd>
            </div>

            <div className="flex justify-between gap-4 px-4 py-3">
              <dt className="text-slate-500 dark:text-slate-400">
                {t.admin.doctors.signInMethodsLabel}
              </dt>
              <dd className="flex flex-wrap justify-end gap-1.5">
                {doctor.has_password && (
                  <span className="inline-flex items-center gap-1 rounded-md bg-white px-2 py-0.5 text-xs font-medium text-slate-700 ring-1 ring-slate-200 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700">
                    <KeyRound className="h-3 w-3" aria-hidden="true" />
                    <span>{t.admin.doctors.signInPassword}</span>
                  </span>
                )}
                {doctor.has_google && (
                  <span className="inline-flex items-center gap-1 rounded-md bg-white px-2 py-0.5 text-xs font-medium text-slate-700 ring-1 ring-slate-200 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-700">
                    <Mail className="h-3 w-3" aria-hidden="true" />
                    <span>{t.admin.doctors.signInGoogle}</span>
                  </span>
                )}
              </dd>
            </div>

            <div className="flex justify-between gap-4 px-4 py-3">
              <dt className="text-slate-500 dark:text-slate-400">
                {t.admin.doctors.clinicalUpdatesLabel}
              </dt>
              <dd className="font-mono font-semibold text-slate-900 dark:text-slate-100">
                {doctor.clinical_updates_count}
              </dd>
            </div>

            <div className="flex justify-between gap-4 px-4 py-3">
              <dt className="text-slate-500 dark:text-slate-400">
                {t.admin.doctors.createdLabel}
              </dt>
              <dd className="text-slate-800 dark:text-slate-200">
                {formatHospitalDateTime(doctor.created_at, locale)}
              </dd>
            </div>

            <div className="flex justify-between gap-4 px-4 py-3">
              <dt className="text-slate-500 dark:text-slate-400">
                {t.admin.doctors.approvedLabel}
              </dt>
              <dd className="text-slate-800 dark:text-slate-200">
                {doctor.approved_at
                  ? formatHospitalDateTime(doctor.approved_at, locale)
                  : t.admin.doctors.never}
              </dd>
            </div>

            <div className="flex justify-between gap-4 px-4 py-3">
              <dt className="text-slate-500 dark:text-slate-400">
                {t.admin.doctors.lastLoginLabel}
              </dt>
              <dd className="text-slate-800 dark:text-slate-200">
                {doctor.last_login_at
                  ? formatHospitalDateTime(doctor.last_login_at, locale)
                  : t.admin.doctors.never}
              </dd>
            </div>

            {doctor.deleted_at && (
              <div className="flex justify-between gap-4 px-4 py-3">
                <dt className="text-slate-500 dark:text-slate-400">
                  {t.admin.doctors.deactivatedLabel}
                </dt>
                <dd className="text-slate-800 dark:text-slate-200">
                  {formatHospitalDateTime(doctor.deleted_at, locale)}
                </dd>
              </div>
            )}
          </dl>

          <div className="flex flex-wrap gap-2 pt-2">
            {doctor.status === 'pending' && (
              <Button
                fullWidth
                onClick={() => onApprove(doctor)}
                isLoading={isBusy}
                loadingText={t.admin.doctors.approvingAction}
                leftIcon={<Check className="h-4 w-4" aria-hidden="true" />}
              >
                {t.admin.doctors.approveAction}
              </Button>
            )}

            {doctor.status === 'active' && (
              <Button
                fullWidth
                variant="danger"
                onClick={() => onRequestDeactivate(doctor)}
                disabled={isSelf || isBusy}
                title={isSelf ? t.admin.doctors.cannotDeactivateSelfHint : undefined}
                leftIcon={<UserX className="h-4 w-4" aria-hidden="true" />}
              >
                {t.admin.doctors.deactivateAction}
              </Button>
            )}

            {doctor.status === 'deactivated' && (
              <Button
                fullWidth
                variant="secondary"
                onClick={() => onRestore(doctor)}
                isLoading={isBusy}
                loadingText={t.admin.doctors.restoringAction}
                leftIcon={<RotateCcw className="h-4 w-4" aria-hidden="true" />}
              >
                {t.admin.doctors.restoreAction}
              </Button>
            )}
          </div>
        </div>
      ) : null}
    </Modal>
  );
}
