import { Activity } from 'lucide-react';
import type { ClinicalObservation } from '@/api/types';
import { useI18n } from '@/i18n/I18nContext';
import { formatHospitalDateTime } from '@/lib/datetime';

interface ObservationChipsProps {
  observations?: ClinicalObservation[];
}

export function ObservationChips({ observations }: ObservationChipsProps) {
  const { t } = useI18n();

  if (!observations || observations.length === 0) {
    return null;
  }

  return (
    <div
      className="mt-3 rounded-lg border border-clinical-200/80 bg-clinical-50/50 p-3 dark:border-clinical-900/70 dark:bg-clinical-950/30"
      aria-label={t.updates.observationsHeading}
    >
      <div className="mb-2 flex items-center gap-1.5 text-xs font-semibold text-clinical-900 dark:text-clinical-200">
        <Activity className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
        <span>{t.updates.observationsHeading}</span>
      </div>

      <ul className="flex flex-wrap gap-2">
        {observations.map((obs) => {
          const typeLabel =
            t.updates.observationTypes[obs.type] ?? obs.type;

          return (
            <li
              key={obs.observation_id}
              className="inline-flex flex-col rounded-lg border border-clinical-200 bg-white px-2.5 py-1.5 text-xs shadow-2xs dark:border-clinical-800 dark:bg-slate-900"
            >
              <div className="flex items-baseline gap-1.5">
                <span className="font-medium text-slate-700 dark:text-slate-300">
                  {typeLabel}:
                </span>
                <bdi
                  dir="ltr"
                  className="font-mono font-semibold text-slate-900 dark:text-slate-100"
                >
                  {obs.value} {obs.unit}
                </bdi>
              </div>
              {obs.observed_at && (
                <time
                  dateTime={obs.observed_at}
                  className="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400"
                >
                  {formatHospitalDateTime(obs.observed_at)}
                </time>
              )}
            </li>
          );
        })}
      </ul>
    </div>
  );
}
