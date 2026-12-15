import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import {
  AlertTriangle,
  ArrowUpRight,
  ChevronDown,
  ChevronUp,
  Clock,
  CornerDownRight,
  GitBranch,
  UserX,
} from 'lucide-react';
import { getErrorMessage } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type { ClinicalUpdate, Doctor } from '@/api/types';
import * as updatesApi from '@/api/updates';
import { Skeleton } from '@/components/StateViews';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';
import { formatHospitalDateTime } from '@/lib/datetime';
import { ObservationChips } from './ObservationChips';

export interface ClinicalUpdateCardProps {
  update: ClinicalUpdate;
  currentDoctor: Doctor | null;
  isHighlighted: boolean;
  loadedUpdateIds: ReadonlySet<string>;
  onStartCorrection: (update: ClinicalUpdate) => void;
  onJumpToUpdate: (updateId: string) => void;
  onFilterByAuthor: (doctorId: string) => void;
}

function LinkedUpdatePreview({
  updateId,
  heading,
}: {
  updateId: string;
  heading: string;
}) {
  const { t } = useI18n();
  const detailQuery = useQuery({
    queryKey: queryKeys.updates.detail(updateId),
    queryFn: () => updatesApi.getClinicalUpdate(updateId),
  });

  if (detailQuery.isLoading) {
    return (
      <div className="mt-2 space-y-2 rounded-lg border border-purple-200 bg-purple-50/50 p-3 dark:border-purple-800/70 dark:bg-purple-950/30">
        <Skeleton className="h-3.5 w-36" />
        <Skeleton className="h-4 w-full" />
      </div>
    );
  }

  if (detailQuery.isError || !detailQuery.data) {
    return (
      <p
        role="alert"
        className="mt-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 dark:border-red-900 dark:bg-red-950/50 dark:text-red-200"
      >
        {getErrorMessage(detailQuery.error)}
      </p>
    );
  }

  const fetched = detailQuery.data.data.update;

  return (
    <div className="mt-2 space-y-1.5 rounded-lg border border-purple-200 bg-purple-50/60 p-3 text-xs dark:border-purple-800/70 dark:bg-purple-950/30">
      <div className="flex flex-wrap items-center justify-between gap-2 text-purple-900 dark:text-purple-200">
        <span className="font-semibold">{heading}</span>
        <time dateTime={fetched.created_at} className="text-[11px] opacity-80">
          {formatHospitalDateTime(fetched.created_at)}
        </time>
      </div>
      <p className="font-medium text-slate-700 dark:text-slate-300">
        {fetched.author.full_name}{' '}
        <span className="font-mono text-[11px] text-slate-500 dark:text-slate-400">
          (<bdi dir="ltr">{fetched.author.doctor_id}</bdi>)
        </span>
      </p>
      {fetched.content ? (
        <p
          dir="auto"
          className="whitespace-pre-wrap break-words text-sm leading-relaxed text-slate-800 dark:text-slate-200"
        >
          {fetched.content}
        </p>
      ) : (
        <p className="italic text-slate-500 dark:text-slate-400">
          {t.updates.observationsOnlyBadge}
        </p>
      )}
      <ObservationChips observations={fetched.observations} />
    </div>
  );
}

function CorrectionsPanel({
  parentUpdateId,
  loadedUpdateIds,
  onJumpToUpdate,
}: {
  parentUpdateId: string;
  loadedUpdateIds: ReadonlySet<string>;
  onJumpToUpdate: (updateId: string) => void;
}) {
  const { t } = useI18n();
  const [expandedContentId, setExpandedContentId] = useState<string | null>(null);

  const detailQuery = useQuery({
    queryKey: queryKeys.updates.detail(parentUpdateId),
    queryFn: () => updatesApi.getClinicalUpdate(parentUpdateId),
  });

  if (detailQuery.isLoading) {
    return (
      <div
        aria-busy="true"
        className="mt-3 space-y-2 rounded-lg border border-purple-200 bg-purple-50/50 p-3 dark:border-purple-800/70 dark:bg-purple-950/30"
      >
        <p className="text-xs font-medium text-purple-800 dark:text-purple-300">
          {t.updates.loadingCorrections}
        </p>
        <Skeleton className="h-4 w-48" />
      </div>
    );
  }

  if (detailQuery.isError) {
    return (
      <div
        role="alert"
        className="mt-3 flex items-center justify-between gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 dark:border-red-900 dark:bg-red-950/50 dark:text-red-200"
      >
        <span>{t.updates.correctionsError}</span>
        <button
          type="button"
          onClick={() => void detailQuery.refetch()}
          className="font-semibold underline"
        >
          {t.app.retry}
        </button>
      </div>
    );
  }

  const corrections = detailQuery.data?.data.update.corrections ?? [];

  if (corrections.length === 0) {
    return (
      <p className="mt-3 text-xs text-slate-500 dark:text-slate-400">
        {t.updates.correctionsEmpty}
      </p>
    );
  }

  return (
    <div className="mt-3 space-y-2 rounded-lg border border-purple-200 bg-purple-50/50 p-3 dark:border-purple-800/70 dark:bg-purple-950/30">
      <p className="text-xs font-semibold uppercase tracking-wide text-purple-900 dark:text-purple-200">
        {t.updates.correctionListHeading}
      </p>
      <ul className="space-y-2">
        {corrections.map((item) => {
          const isLoaded = loadedUpdateIds.has(item.update_id);
          const isPreviewOpen = expandedContentId === item.update_id;

          return (
            <li
              key={item.update_id}
              className="rounded-md border border-purple-200/80 bg-white px-3 py-2 text-xs dark:border-purple-800/60 dark:bg-slate-900"
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="min-w-0 space-y-0.5">
                  <div className="flex flex-wrap items-center gap-1.5">
                    <p className="font-medium text-slate-900 dark:text-slate-100">
                      {item.author.full_name}{' '}
                      <span className="font-mono text-[11px] text-slate-500 dark:text-slate-400">
                        (<bdi dir="ltr">{item.author.doctor_id}</bdi>)
                      </span>
                    </p>
                    {item.is_urgent && (
                      <span className="inline-flex items-center gap-1 rounded-full bg-red-100 px-1.5 py-0.5 text-[10px] font-semibold text-red-800 dark:bg-red-950 dark:text-red-200">
                        <AlertTriangle className="h-3 w-3" aria-hidden="true" />
                        <span>{t.updates.urgentBadge}</span>
                      </span>
                    )}
                    {item.content === null && (
                      <span className="inline-flex items-center rounded-full bg-clinical-100 px-1.5 py-0.5 text-[10px] font-semibold text-clinical-800 dark:bg-clinical-900 dark:text-clinical-200">
                        {t.updates.observationsOnlyBadge}
                      </span>
                    )}
                  </div>
                  <p className="flex items-center gap-2 text-[11px] text-slate-500 dark:text-slate-400">
                    <bdi dir="ltr" className="font-mono">
                      {item.update_id}
                    </bdi>
                    <span aria-hidden="true">·</span>
                    <time dateTime={item.created_at}>
                      {formatHospitalDateTime(item.created_at)}
                    </time>
                  </p>
                </div>

                <div className="flex items-center gap-2">
                  {isLoaded ? (
                    <button
                      type="button"
                      onClick={() => onJumpToUpdate(item.update_id)}
                      className="inline-flex min-h-[32px] items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-purple-700 hover:bg-purple-100 dark:text-purple-300 dark:hover:bg-purple-900/50"
                    >
                      <span>{t.updates.jumpToUpdate}</span>
                      <ArrowUpRight className="h-3.5 w-3.5" aria-hidden="true" />
                    </button>
                  ) : (
                    <button
                      type="button"
                      onClick={() =>
                        setExpandedContentId((prev) =>
                          prev === item.update_id ? null : item.update_id,
                        )
                      }
                      className="inline-flex min-h-[32px] items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-purple-700 hover:bg-purple-100 dark:text-purple-300 dark:hover:bg-purple-900/50"
                    >
                      {isPreviewOpen
                        ? t.updates.hideContent
                        : t.updates.viewContent}
                    </button>
                  )}
                </div>
              </div>

              {isPreviewOpen && (
                <LinkedUpdatePreview
                  updateId={item.update_id}
                  heading={t.updates.correctionBadge}
                />
              )}
            </li>
          );
        })}
      </ul>
    </div>
  );
}

export function ClinicalUpdateCard({
  update,
  currentDoctor,
  isHighlighted,
  loadedUpdateIds,
  onStartCorrection,
  onJumpToUpdate,
  onFilterByAuthor,
}: ClinicalUpdateCardProps) {
  const { t } = useI18n();
  const [showCorrections, setShowCorrections] = useState(false);
  const [showOriginalPreview, setShowOriginalPreview] = useState(false);

  const isCorrection = update.corrects_update_id !== null;
  const isUrgent = Boolean(update.is_urgent);
  const correctionsCount = update.corrections_count ?? 0;

  // Correction rule: ONLY original author OR admin, and NEVER on an update that is itself a correction.
  const canCorrect =
    !isCorrection &&
    Boolean(
      currentDoctor &&
        (currentDoctor.is_admin ||
          currentDoctor.doctor_id === update.author.doctor_id),
    );

  const handleCorrectsLinkClick = () => {
    if (!update.corrects_update_id) return;
    if (loadedUpdateIds.has(update.corrects_update_id)) {
      onJumpToUpdate(update.corrects_update_id);
    } else {
      setShowOriginalPreview((prev) => !prev);
    }
  };

  return (
    <article
      id={`update-${update.update_id}`}
      tabIndex={-1}
      className={[
        'rounded-xl border bg-white p-4 shadow-2xs transition-all sm:p-5 dark:bg-slate-900',
        isUrgent
          ? 'border-s-4 border-red-300 border-s-red-600 dark:border-red-800 dark:border-s-red-500'
          : isCorrection
            ? 'border-s-4 border-slate-200 border-s-purple-500 dark:border-slate-800 dark:border-s-purple-400'
            : 'border-slate-200 dark:border-slate-800',
        isHighlighted
          ? 'ring-2 ring-clinical-500 ring-offset-2 dark:ring-clinical-400 dark:ring-offset-slate-950'
          : '',
      ].join(' ')}
    >
      {/* Prominent urgent attention banner */}
      {isUrgent && (
        <div
          role="status"
          className="mb-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-950 dark:border-red-800 dark:bg-red-950/60 dark:text-red-100"
        >
          <div className="flex items-center gap-1.5 font-bold uppercase tracking-wide text-red-800 dark:text-red-300">
            <AlertTriangle className="h-4 w-4 shrink-0" aria-hidden="true" />
            <span>{t.updates.urgentBadge}</span>
          </div>
          {update.urgency_reason && (
            <p dir="auto" className="mt-1 text-sm font-medium text-red-950 dark:text-red-100">
              <span className="font-semibold">{t.updates.urgentReasonPrefix}</span>{' '}
              {update.urgency_reason}
            </p>
          )}
        </div>
      )}

      {/* Header: author + badges + Cairo timestamp */}
      <div className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0 space-y-1">
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-sm font-semibold text-slate-900 dark:text-slate-100">
              {update.author.full_name}
            </span>

            <button
              type="button"
              onClick={() => onFilterByAuthor(update.author.doctor_id)}
              title={formatMessage(t.updates.filterByAuthor, {
                author: update.author.full_name,
              })}
              className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-600 transition-colors hover:bg-clinical-100 hover:text-clinical-800 dark:bg-slate-800 dark:text-slate-400 dark:hover:bg-clinical-900/60 dark:hover:text-clinical-200"
            >
              <bdi dir="ltr">{update.author.doctor_id}</bdi>
            </button>

            {update.author.is_deactivated && (
              <span className="inline-flex items-center gap-1 rounded-full bg-slate-200 px-2 py-0.5 text-[11px] font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                <UserX className="h-3 w-3" aria-hidden="true" />
                <span>{t.updates.authorDeactivatedBadge}</span>
              </span>
            )}

            {isCorrection && (
              <span className="inline-flex items-center gap-1 rounded-full bg-purple-100 px-2 py-0.5 text-[11px] font-semibold text-purple-800 dark:bg-purple-950 dark:text-purple-200">
                <GitBranch className="h-3 w-3" aria-hidden="true" />
                <span>{t.updates.correctionBadge}</span>
              </span>
            )}

            {!update.content && (
              <span className="inline-flex items-center rounded-full bg-clinical-100 px-2 py-0.5 text-[11px] font-semibold text-clinical-800 dark:bg-clinical-900 dark:text-clinical-200">
                {t.updates.observationsOnlyBadge}
              </span>
            )}
          </div>

          <p className="font-mono text-[11px] text-slate-600 dark:text-slate-400">
            <bdi dir="ltr">{update.update_id}</bdi>
          </p>
        </div>

        <time
          dateTime={update.created_at}
          className="inline-flex shrink-0 items-center gap-1.5 text-xs font-medium text-slate-600 dark:text-slate-400"
        >
          <Clock className="h-3.5 w-3.5" aria-hidden="true" />
          <span>{formatHospitalDateTime(update.created_at)}</span>
        </time>
      </div>

      {/* Corrects -> [original] link */}
      {update.corrects_update_id && (
        <div className="mt-2.5">
          <button
            type="button"
            onClick={handleCorrectsLinkClick}
            className="inline-flex min-h-[44px] items-center gap-1.5 rounded-md border border-purple-200 bg-purple-50 px-3 py-1.5 text-xs font-medium text-purple-900 transition-colors hover:bg-purple-100 sm:min-h-[36px] dark:border-purple-800 dark:bg-purple-950/60 dark:text-purple-200 dark:hover:bg-purple-900/60"
          >
            <CornerDownRight
              className="h-3.5 w-3.5 shrink-0 rtl:scale-x-[-1]"
              aria-hidden="true"
            />
            <span>
              {t.updates.correctsPrefix}{' '}
              <bdi dir="ltr" className="font-mono">
                {update.corrects_update_id}
              </bdi>
            </span>
          </button>

          {showOriginalPreview && (
            <LinkedUpdatePreview
              updateId={update.corrects_update_id}
              heading={formatMessage(t.updates.originalUpdateHeading, {
                updateId: update.corrects_update_id,
              })}
            />
          )}
        </div>
      )}

      {/* Clinical update body — PLAIN TEXT ONLY, never dangerouslySetInnerHTML */}
      {update.content && (
        <p
          dir="auto"
          className="mt-3 whitespace-pre-wrap break-words text-sm leading-relaxed text-slate-800 dark:text-slate-200"
        >
          {update.content}
        </p>
      )}

      {/* Structured clinical observations */}
      <ObservationChips observations={update.observations} />

      {/* Footer actions: Corrected (n) & Correct this update (never edit/delete) */}
      {(correctionsCount > 0 || canCorrect) && (
        <div className="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 dark:border-slate-800">
          <div>
            {correctionsCount > 0 && (
              <button
                type="button"
                onClick={() => setShowCorrections((prev) => !prev)}
                aria-expanded={showCorrections}
                className="inline-flex min-h-[44px] items-center gap-1.5 rounded-lg border border-purple-200 bg-purple-50 px-3 py-1.5 text-xs font-semibold text-purple-900 transition-colors hover:bg-purple-100 sm:min-h-[38px] dark:border-purple-800 dark:bg-purple-950/60 dark:text-purple-200 dark:hover:bg-purple-900/60"
              >
                <span>
                  {formatMessage(t.updates.correctedBadge, {
                    count: correctionsCount,
                  })}
                </span>
                {showCorrections ? (
                  <ChevronUp className="h-3.5 w-3.5" aria-hidden="true" />
                ) : (
                  <ChevronDown className="h-3.5 w-3.5" aria-hidden="true" />
                )}
              </button>
            )}
          </div>

          {canCorrect && (
            <button
              type="button"
              onClick={() => onStartCorrection(update)}
              className="inline-flex min-h-[44px] items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold text-clinical-700 transition-colors hover:bg-clinical-50 sm:min-h-[38px] dark:text-clinical-300 dark:hover:bg-clinical-950/60"
            >
              <GitBranch className="h-3.5 w-3.5" aria-hidden="true" />
              <span>{t.updates.correctThisUpdate}</span>
            </button>
          )}
        </div>
      )}

      {/* Expandable corrections list fetched via GET /updates/{id} */}
      {showCorrections && correctionsCount > 0 && (
        <CorrectionsPanel
          parentUpdateId={update.update_id}
          loadedUpdateIds={loadedUpdateIds}
          onJumpToUpdate={onJumpToUpdate}
        />
      )}
    </article>
  );
}
