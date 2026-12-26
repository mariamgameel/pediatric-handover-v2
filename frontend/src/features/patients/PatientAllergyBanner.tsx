import { HelpCircle, ShieldAlert, ShieldCheck } from 'lucide-react';
import type { AllergyStatus } from '@/api/types';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';

interface PatientAllergyDisplayProps {
  status?: AllergyStatus | null;
  allergies?: string[] | null;
}

export function PatientAllergyBanner({
  status,
  allergies,
}: PatientAllergyDisplayProps) {
  const { t } = useI18n();
  const resolvedStatus: AllergyStatus = status ?? 'unknown';
  const items = Array.isArray(allergies) ? allergies.filter(Boolean) : [];

  if (resolvedStatus === 'has_allergies') {
    return (
      <div
        role="region"
        aria-label={t.patients.allergyHasAllergiesTitle}
        data-testid="patient-allergy-banner"
        data-allergy-status="has_allergies"
        className="rounded-xl border-2 border-red-400 bg-red-50 px-4 py-3 text-red-950 shadow-2xs dark:border-red-700 dark:bg-red-950/60 dark:text-red-100"
      >
        <div className="flex items-start gap-2.5">
          <ShieldAlert
            className="mt-0.5 h-5 w-5 shrink-0 text-red-600 dark:text-red-400"
            aria-hidden="true"
          />
          <div className="min-w-0 flex-1 space-y-2">
            <p className="text-sm font-bold tracking-tight text-red-900 dark:text-red-100">
              {t.patients.allergyHasAllergiesTitle}
            </p>
            {items.length > 0 && (
              <ul className="flex flex-wrap gap-1.5" aria-label={t.patients.allergiesListLabel}>
                {items.map((item) => (
                  <li
                    key={item}
                    dir="auto"
                    className="inline-flex items-center rounded-full bg-red-600 px-2.5 py-0.5 text-xs font-semibold text-white shadow-2xs dark:bg-red-500 dark:text-slate-950"
                  >
                    {item}
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      </div>
    );
  }

  if (resolvedStatus === 'none_known') {
    return (
      <div
        role="region"
        aria-label={t.patients.allergyNoneKnownTitle}
        data-testid="patient-allergy-banner"
        data-allergy-status="none_known"
        className="rounded-xl border border-emerald-300 bg-emerald-50/80 px-4 py-2.5 text-emerald-950 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-100"
      >
        <div className="flex items-start gap-2.5">
          <ShieldCheck
            className="mt-0.5 h-5 w-5 shrink-0 text-emerald-600 dark:text-emerald-400"
            aria-hidden="true"
          />
          <div className="min-w-0 space-y-0.5">
            <p className="text-sm font-semibold text-emerald-900 dark:text-emerald-100">
              {t.patients.allergyNoneKnownTitle}
            </p>
            <p className="text-xs text-emerald-800/90 dark:text-emerald-200/80">
              {t.patients.allergyNoneKnownHint}
            </p>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div
      role="region"
      aria-label={t.patients.allergyUnknownTitle}
      data-testid="patient-allergy-banner"
      data-allergy-status="unknown"
      className="rounded-xl border-2 border-dashed border-amber-400 bg-amber-50 px-4 py-2.5 text-amber-950 dark:border-amber-600 dark:bg-amber-950/40 dark:text-amber-100"
    >
      <div className="flex items-start gap-2.5">
        <HelpCircle
          className="mt-0.5 h-5 w-5 shrink-0 text-amber-600 dark:text-amber-400"
          aria-hidden="true"
        />
        <div className="min-w-0 space-y-0.5">
          <p className="text-sm font-semibold text-amber-950 dark:text-amber-100">
            {t.patients.allergyUnknownTitle}
          </p>
          <p className="text-xs text-amber-900/90 dark:text-amber-200/80">
            {t.patients.allergyUnknownHint}
          </p>
        </div>
      </div>
    </div>
  );
}

export function PatientAllergyBadge({
  status,
  allergies,
}: PatientAllergyDisplayProps) {
  const { t } = useI18n();
  const resolvedStatus: AllergyStatus = status ?? 'unknown';
  const items = Array.isArray(allergies) ? allergies.filter(Boolean) : [];

  if (resolvedStatus === 'has_allergies') {
    return (
      <span
        data-allergy-status="has_allergies"
        className="inline-flex items-center gap-1 rounded-full border border-red-300 bg-red-100 px-2.5 py-0.5 text-xs font-semibold text-red-900 dark:border-red-800 dark:bg-red-950/70 dark:text-red-200"
      >
        <ShieldAlert className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
        <span>
          {formatMessage(t.patients.allergyHasAllergiesBadge, {
            count: items.length,
          })}
        </span>
      </span>
    );
  }

  if (resolvedStatus === 'none_known') {
    return (
      <span
        data-allergy-status="none_known"
        className="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-200"
      >
        <ShieldCheck className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
        <span>{t.patients.allergyNoneKnownBadge}</span>
      </span>
    );
  }

  return (
    <span
      data-allergy-status="unknown"
      className="inline-flex items-center gap-1 rounded-full border border-dashed border-amber-400 bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-950 dark:border-amber-600 dark:bg-amber-950/60 dark:text-amber-200"
    >
      <HelpCircle className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
      <span>{t.patients.allergyUnknownBadge}</span>
    </span>
  );
}
