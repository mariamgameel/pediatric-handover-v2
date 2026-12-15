import type { PatientAdmissionStatus } from '@/api/types';
import { useI18n } from '@/i18n/I18nContext';

interface PatientStatusBadgeProps {
  status?: PatientAdmissionStatus | null;
}

export function PatientStatusBadge({ status }: PatientStatusBadgeProps) {
  const { t } = useI18n();
  const resolved: PatientAdmissionStatus = status ?? 'admitted';

  const styleMap: Record<PatientAdmissionStatus, string> = {
    admitted:
      'bg-emerald-100 text-emerald-900 dark:bg-emerald-950/70 dark:text-emerald-200',
    transferred:
      'bg-blue-100 text-blue-900 dark:bg-blue-950/70 dark:text-blue-200',
    discharged:
      'bg-slate-200 text-slate-800 dark:bg-slate-800 dark:text-slate-300',
  };

  const labelMap: Record<PatientAdmissionStatus, string> = {
    admitted: t.patients.statusAdmitted,
    transferred: t.patients.statusTransferred,
    discharged: t.patients.statusDischarged,
  };

  return (
    <span
      className={[
        'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold',
        styleMap[resolved],
      ].join(' ')}
    >
      {labelMap[resolved]}
    </span>
  );
}
