import { useEffect, useRef, useState, type FormEvent, type RefObject } from 'react';
import {
  Activity,
  AlertTriangle,
  ChevronDown,
  ChevronUp,
  FilePlus2,
  GitBranch,
  Info,
  Plus,
  Send,
  Trash2,
  X,
} from 'lucide-react';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import * as updatesApi from '@/api/updates';
import type {
  ClinicalObservationInput,
  ClinicalUpdate,
  ObservationType,
} from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';
import { localDateTimeInputToIso } from '@/lib/datetime';
import { generateIdempotencyKey } from '@/lib/idempotency';
import { OBSERVATION_CATALOG, OBSERVATION_TYPES } from '@/lib/observations';

const MAX_CONTENT_LENGTH = 5000;
const WARN_CONTENT_LENGTH = 4500;
const MIN_URGENCY_REASON_LENGTH = 3;
const MAX_URGENCY_REASON_LENGTH = 500;

interface DraftObservationRow {
  rowId: string;
  type: ObservationType;
  value: string;
  observedAt: string;
  error?: string;
}

export interface ClinicalUpdateComposerProps {
  patientId: string;
  correctingUpdate: ClinicalUpdate | null;
  onCancelCorrection: () => void;
  onSubmitted: (update: ClinicalUpdate, meta: { replayed: boolean }) => void;
  onConflictRefresh: () => void;
  textareaRef?: RefObject<HTMLTextAreaElement>;
}

let draftRowCounter = 0;

function createDraftRow(type: ObservationType = 'temperature'): DraftObservationRow {
  draftRowCounter += 1;
  return {
    rowId: `obs-row-${draftRowCounter}`,
    type,
    value: '',
    observedAt: '',
  };
}

export function ClinicalUpdateComposer({
  patientId,
  correctingUpdate,
  onCancelCorrection,
  onSubmitted,
  onConflictRefresh,
  textareaRef,
}: ClinicalUpdateComposerProps) {
  const { t } = useI18n();

  const [content, setContent] = useState('');
  const [isUrgent, setIsUrgent] = useState(false);
  const [urgencyReason, setUrgencyReason] = useState('');
  const [urgencyError, setUrgencyError] = useState<string | null>(null);

  const [showObservations, setShowObservations] = useState(false);
  const [observationRows, setObservationRows] = useState<DraftObservationRow[]>([]);
  const [observationsError, setObservationsError] = useState<string | null>(null);

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fieldError, setFieldError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  // One Idempotency-Key per composed update, reused across retries on network/5xx/429 failures.
  const idempotencyKeyRef = useRef<string>(generateIdempotencyKey());
  const previousContextRef = useRef<string>(
    `${patientId}::${correctingUpdate?.update_id ?? ''}`,
  );

  useEffect(() => {
    const nextContext = `${patientId}::${correctingUpdate?.update_id ?? ''}`;
    if (previousContextRef.current !== nextContext) {
      previousContextRef.current = nextContext;
      idempotencyKeyRef.current = generateIdempotencyKey();
      setFieldError(null);
      setUrgencyError(null);
      setObservationsError(null);
      setFormError(null);
    }
  }, [patientId, correctingUpdate?.update_id]);

  const trimmedLength = content.trim().length;
  const isOverLimit = trimmedLength > MAX_CONTENT_LENGTH;
  const isNearLimit = trimmedLength >= WARN_CONTENT_LENGTH && !isOverLimit;
  const isCorrection = Boolean(correctingUpdate);

  const hasAnyObservationDraft = observationRows.some(
    (row) => row.value.trim().length > 0,
  );
  const canSubmitDraft = trimmedLength > 0 || hasAnyObservationDraft;

  const toggleObservationsPanel = () => {
    setShowObservations((prev) => {
      const next = !prev;
      if (next && observationRows.length === 0) {
        setObservationRows([createDraftRow('temperature')]);
      }
      return next;
    });
  };

  const addObservationRow = () => {
    const usedTypes = new Set(observationRows.map((r) => r.type));
    const nextType =
      OBSERVATION_TYPES.find((type) => !usedTypes.has(type)) ?? 'temperature';
    setObservationRows((prev) => [...prev, createDraftRow(nextType)]);
  };

  const updateObservationRow = (
    rowId: string,
    patch: Partial<Omit<DraftObservationRow, 'rowId'>>,
  ) => {
    setObservationRows((prev) =>
      prev.map((row) =>
        row.rowId === rowId ? { ...row, ...patch, error: undefined } : row,
      ),
    );
    if (observationsError) setObservationsError(null);
    if (fieldError) setFieldError(null);
  };

  const removeObservationRow = (rowId: string) => {
    setObservationRows((prev) => prev.filter((row) => row.rowId !== rowId));
    if (observationsError) setObservationsError(null);
  };

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setFieldError(null);
    setUrgencyError(null);
    setObservationsError(null);
    setFormError(null);

    const trimmedContent = content.trim();
    if (trimmedContent.length > MAX_CONTENT_LENGTH) {
      setFieldError(t.validation.updateContentMax);
      return;
    }

    // Validate urgency reason when urgent flag is checked
    const trimmedUrgencyReason = urgencyReason.trim();
    if (isUrgent) {
      if (trimmedUrgencyReason.length < MIN_URGENCY_REASON_LENGTH) {
        setUrgencyError(t.validation.urgencyReasonRequired);
        return;
      }
      if (trimmedUrgencyReason.length > MAX_URGENCY_REASON_LENGTH) {
        setUrgencyError(t.validation.urgencyReasonMax);
        return;
      }
    }

    // Validate structured observations (ignore completely blank rows if user has text)
    const activeRows = observationRows.filter(
      (row) => row.value.trim().length > 0 || row.observedAt.trim().length > 0,
    );

    const parsedObservations: ClinicalObservationInput[] = [];
    let hasRowError = false;
    const validatedRows = observationRows.map((row) => {
      if (row.value.trim().length === 0 && row.observedAt.trim().length === 0) {
        return { ...row, error: undefined };
      }

      const def = OBSERVATION_CATALOG[row.type];
      const trimmedVal = row.value.trim();
      const num = Number(trimmedVal);

      if (trimmedVal === '' || Number.isNaN(num) || !Number.isFinite(num)) {
        hasRowError = true;
        return { ...row, error: t.validation.observationValueRequired };
      }

      if (!/^-?(?:0|[1-9]\d{0,5})(?:\.\d{1,2})?$/.test(trimmedVal)) {
        hasRowError = true;
        return { ...row, error: t.validation.observationPrecisionError };
      }

      if (num < def.min || num > def.max) {
        hasRowError = true;
        return {
          ...row,
          error: formatMessage(t.validation.observationRangeError, {
            min: def.min,
            max: def.max,
            unit: def.unit,
          }),
        };
      }

      let observedAtIso: string | undefined;
      if (row.observedAt.trim()) {
        const converted = localDateTimeInputToIso(row.observedAt.trim());
        if (converted) {
          observedAtIso = converted;
        }
      }

      parsedObservations.push({
        type: row.type,
        value: num,
        unit: def.unit,
        ...(observedAtIso ? { observed_at: observedAtIso } : {}),
      });

      return { ...row, error: undefined };
    });

    if (hasRowError) {
      setObservationRows(validatedRows);
      return;
    }

    if (trimmedContent.length === 0 && parsedObservations.length === 0) {
      if (activeRows.length === 0) {
        setFieldError(t.validation.updateContentRequired);
      }
      return;
    }

    setIsSubmitting(true);
    try {
      const response = await updatesApi.createClinicalUpdate(
        patientId,
        {
          content: trimmedContent.length > 0 ? trimmedContent : null,
          corrects_update_id: correctingUpdate?.update_id,
          ...(isUrgent
            ? { is_urgent: true, urgency_reason: trimmedUrgencyReason }
            : {}),
          ...(parsedObservations.length > 0
            ? { observations: parsedObservations }
            : {}),
        },
        idempotencyKeyRef.current,
      );

      // Success (201 new or 200 idempotent replay): clear draft and rotate key for next update.
      setContent('');
      setIsUrgent(false);
      setUrgencyReason('');
      setObservationRows([]);
      setShowObservations(false);
      idempotencyKeyRef.current = generateIdempotencyKey();
      onSubmitted(response.data.update, {
        replayed: response.idempotentReplayed || response.status === 200,
      });
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          // Keep draft AND same Idempotency-Key so retry after cooldown is safe.
          return;
        }

        if (error.status === 409 && error.code === 'idempotency_key_conflict') {
          // Key was already consumed by a different payload; refresh timeline & rotate key.
          idempotencyKeyRef.current = generateIdempotencyKey();
          onConflictRefresh();
          setFormError(getErrorMessage(error));
          return;
        }

        if (error.status === 422 && error.code === 'validation_failed') {
          const contentErr = error.fieldErrors.content?.[0];
          const urgencyErr = error.fieldErrors.urgency_reason?.[0];
          const correctsErr = error.fieldErrors.corrects_update_id?.[0];
          const obsKey = Object.keys(error.fieldErrors).find((k) =>
            k.startsWith('observations'),
          );
          const obsErr = obsKey ? error.fieldErrors[obsKey]?.[0] : undefined;

          if (contentErr) setFieldError(contentErr);
          if (urgencyErr) setUrgencyError(urgencyErr);
          if (obsErr) setObservationsError(obsErr);
          if (correctsErr) setFormError(correctsErr);

          if (contentErr || urgencyErr || obsErr || correctsErr) {
            return;
          }
        }
      }

      // Network / server error: intentionally keep draft AND the exact same Idempotency-Key.
      setFormError(getErrorMessage(error));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <section
      id="clinical-update-composer"
      aria-labelledby="composer-heading"
      className={[
        'rounded-xl border bg-white p-4 shadow-2xs sm:p-5 dark:bg-slate-900',
        isCorrection
          ? 'border-purple-300 ring-1 ring-purple-200 dark:border-purple-700 dark:ring-purple-900/60'
          : 'border-slate-200 dark:border-slate-800',
      ].join(' ')}
    >
      <div className="mb-3 flex items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          {isCorrection ? (
            <GitBranch
              className="h-4 w-4 text-purple-700 dark:text-purple-400"
              aria-hidden="true"
            />
          ) : (
            <FilePlus2
              className="h-4 w-4 text-clinical-600 dark:text-clinical-400"
              aria-hidden="true"
            />
          )}
          <h2
            id="composer-heading"
            className="text-base font-semibold text-slate-900 dark:text-slate-100"
          >
            {isCorrection
              ? t.updates.correctUpdateTitle
              : t.updates.addUpdateTitle}
          </h2>
        </div>
      </div>

      {/* Immutability clinical notice */}
      <div className="mb-3 flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600 dark:bg-slate-800/60 dark:text-slate-300">
        <Info
          className="mt-0.5 h-3.5 w-3.5 shrink-0 text-clinical-600 dark:text-clinical-400"
          aria-hidden="true"
        />
        <p>{t.updates.immutabilityNote}</p>
      </div>

      {/* Active correction banner */}
      {correctingUpdate && (
        <div className="mb-3 rounded-lg border border-purple-200 bg-purple-50 px-3.5 py-2.5 text-xs text-purple-950 dark:border-purple-800 dark:bg-purple-950/50 dark:text-purple-100">
          <div className="flex items-start justify-between gap-2">
            <div className="min-w-0 space-y-1">
              <p className="font-semibold">
                {formatMessage(t.updates.correctingBanner, {
                  updateId: correctingUpdate.update_id,
                  author: correctingUpdate.author.full_name,
                })}
              </p>
              {correctingUpdate.content ? (
                <p
                  dir="auto"
                  className="line-clamp-2 whitespace-pre-wrap text-purple-800 dark:text-purple-200"
                >
                  {correctingUpdate.content}
                </p>
              ) : (
                <p className="italic text-purple-800 dark:text-purple-200">
                  {t.updates.observationsOnlyBadge}
                </p>
              )}
            </div>
            <button
              type="button"
              onClick={onCancelCorrection}
              aria-label={t.updates.cancelCorrection}
              className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-purple-700 hover:bg-purple-100 dark:text-purple-300 dark:hover:bg-purple-900/60"
            >
              <X className="h-4 w-4" aria-hidden="true" />
            </button>
          </div>
        </div>
      )}

      <RateLimitBanner
        secondsRemaining={cooldown.secondsRemaining}
        className="mb-3"
      />
      {formError && (
        <Alert variant="error" className="mb-3">
          {formError}
        </Alert>
      )}

      <form
        onSubmit={(e) => void handleSubmit(e)}
        className="space-y-3.5"
        noValidate
      >
        <div>
          <label htmlFor="clinical-update-content" className="sr-only">
            {t.updates.contentLabel}
          </label>
          <textarea
            ref={textareaRef}
            id="clinical-update-content"
            rows={4}
            dir="auto"
            value={content}
            onChange={(e) => {
              setContent(e.target.value);
              if (fieldError) setFieldError(null);
            }}
            disabled={isSubmitting}
            placeholder={
              isCorrection
                ? t.updates.correctionPlaceholder
                : t.updates.contentPlaceholder
            }
            aria-invalid={fieldError || isOverLimit ? 'true' : 'false'}
            aria-describedby="composer-char-counter composer-field-error"
            className={[
              'block w-full resize-y rounded-lg border bg-white px-3.5 py-2.5 text-sm leading-relaxed text-slate-900 placeholder:text-slate-400',
              'focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none',
              'disabled:cursor-not-allowed disabled:bg-slate-100 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500 dark:focus:border-clinical-400 dark:disabled:bg-slate-800',
              fieldError || isOverLimit
                ? 'border-red-500 dark:border-red-400'
                : 'border-slate-300 dark:border-slate-700',
            ].join(' ')}
          />
        </div>

        {/* Collapsible structured observations panel */}
        <div className="rounded-lg border border-slate-200 bg-slate-50/70 dark:border-slate-800 dark:bg-slate-950/40">
          <button
            type="button"
            onClick={toggleObservationsPanel}
            aria-expanded={showObservations}
            className="flex min-h-[44px] w-full items-center justify-between gap-2 px-3.5 py-2 text-start text-sm font-medium text-slate-800 transition-colors hover:bg-slate-100/80 dark:text-slate-200 dark:hover:bg-slate-800/60"
          >
            <span className="inline-flex items-center gap-2">
              <Activity
                className="h-4 w-4 text-clinical-600 dark:text-clinical-400"
                aria-hidden="true"
              />
              <span>{t.updates.observationsSectionToggle}</span>
              {observationRows.length > 0 && (
                <span className="rounded-full bg-clinical-100 px-2 py-0.5 text-xs font-semibold text-clinical-800 dark:bg-clinical-900 dark:text-clinical-200">
                  {observationRows.length}
                </span>
              )}
            </span>
            {showObservations ? (
              <ChevronUp className="h-4 w-4 text-slate-500" aria-hidden="true" />
            ) : (
              <ChevronDown className="h-4 w-4 text-slate-500" aria-hidden="true" />
            )}
          </button>

          {showObservations && (
            <div className="space-y-3 border-t border-slate-200 p-3.5 dark:border-slate-800">
              <p className="text-xs text-slate-600 dark:text-slate-400">
                {t.updates.observationsSectionHint}
              </p>

              {observationsError && (
                <p
                  role="alert"
                  className="text-xs font-medium text-red-600 dark:text-red-400"
                >
                  {observationsError}
                </p>
              )}

              <div className="space-y-2.5">
                {observationRows.map((row, index) => {
                  const def = OBSERVATION_CATALOG[row.type];
                  return (
                    <div
                      key={row.rowId}
                      className="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900"
                    >
                      <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-12 sm:items-end">
                        <div className="space-y-1 sm:col-span-4">
                          <label
                            htmlFor={`${row.rowId}-type`}
                            className="block text-xs font-medium text-slate-700 dark:text-slate-300"
                          >
                            {t.updates.observationsTypeLabel} #{index + 1}
                          </label>
                          <select
                            id={`${row.rowId}-type`}
                            value={row.type}
                            disabled={isSubmitting}
                            onChange={(e) =>
                              updateObservationRow(row.rowId, {
                                type: e.target.value as ObservationType,
                              })
                            }
                            className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
                          >
                            {OBSERVATION_TYPES.map((typeKey) => (
                              <option key={typeKey} value={typeKey}>
                                {t.updates.observationTypes[typeKey]} (
                                {OBSERVATION_CATALOG[typeKey].unit})
                              </option>
                            ))}
                          </select>
                        </div>

                        <div className="space-y-1 sm:col-span-3">
                          <label
                            htmlFor={`${row.rowId}-value`}
                            className="block text-xs font-medium text-slate-700 dark:text-slate-300"
                          >
                            {t.updates.observationsValueLabel} (
                            <bdi dir="ltr">{def.unit}</bdi>)
                          </label>
                          <input
                            id={`${row.rowId}-value`}
                            type="number"
                            dir="ltr"
                            inputMode="decimal"
                            step={def.step}
                            min={def.min}
                            max={def.max}
                            placeholder={def.placeholder}
                            value={row.value}
                            disabled={isSubmitting}
                            onChange={(e) =>
                              updateObservationRow(row.rowId, {
                                value: e.target.value,
                              })
                            }
                            aria-invalid={row.error ? 'true' : 'false'}
                            className={[
                              'min-h-[42px] w-full rounded-lg border bg-white px-3 py-2 font-mono text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:bg-slate-950 dark:text-slate-100',
                              row.error
                                ? 'border-red-500 dark:border-red-400'
                                : 'border-slate-300 dark:border-slate-700',
                            ].join(' ')}
                          />
                        </div>

                        <div className="space-y-1 sm:col-span-4">
                          <label
                            htmlFor={`${row.rowId}-time`}
                            className="block text-xs font-medium text-slate-700 dark:text-slate-300"
                          >
                            {t.updates.observationsTimeLabel}
                          </label>
                          <input
                            id={`${row.rowId}-time`}
                            type="datetime-local"
                            value={row.observedAt}
                            disabled={isSubmitting}
                            onChange={(e) =>
                              updateObservationRow(row.rowId, {
                                observedAt: e.target.value,
                              })
                            }
                            className="min-h-[42px] w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-xs text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
                          />
                        </div>

                        <div className="flex justify-end sm:col-span-1">
                          <button
                            type="button"
                            onClick={() => removeObservationRow(row.rowId)}
                            disabled={isSubmitting}
                            aria-label={t.updates.observationsRemoveRow}
                            className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-slate-500 hover:bg-red-50 hover:text-red-700 dark:text-slate-400 dark:hover:bg-red-950/60 dark:hover:text-red-300"
                          >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                          </button>
                        </div>
                      </div>

                      {row.error && (
                        <p
                          role="alert"
                          className="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400"
                        >
                          {row.error}
                        </p>
                      )}
                    </div>
                  );
                })}
              </div>

              <Button
                type="button"
                variant="secondary"
                size="sm"
                onClick={addObservationRow}
                disabled={isSubmitting || observationRows.length >= 20}
                leftIcon={<Plus className="h-4 w-4" aria-hidden="true" />}
              >
                {t.updates.observationsAddRow}
              </Button>
            </div>
          )}
        </div>

        {/* Explicit urgency marker */}
        <div
          className={[
            'rounded-lg border p-3.5 transition-colors',
            isUrgent
              ? 'border-red-300 bg-red-50/70 dark:border-red-800 dark:bg-red-950/30'
              : 'border-slate-200 bg-slate-50/50 dark:border-slate-800 dark:bg-slate-950/40',
          ].join(' ')}
        >
          <label className="flex cursor-pointer items-start gap-2.5">
            <input
              type="checkbox"
              checked={isUrgent}
              disabled={isSubmitting}
              onChange={(e) => {
                setIsUrgent(e.target.checked);
                if (!e.target.checked) {
                  setUrgencyReason('');
                  setUrgencyError(null);
                }
              }}
              className="mt-0.5 h-4 w-4 rounded border-slate-300 text-red-600 focus:ring-red-500 dark:border-slate-600"
            />
            <span className="space-y-0.5">
              <span className="flex items-center gap-1.5 text-sm font-semibold text-slate-900 dark:text-slate-100">
                <AlertTriangle
                  className={
                    isUrgent
                      ? 'h-4 w-4 text-red-600 dark:text-red-400'
                      : 'h-4 w-4 text-slate-500 dark:text-slate-400'
                  }
                  aria-hidden="true"
                />
                <span>{t.updates.flagUrgentLabel}</span>
              </span>
              <span className="block text-xs text-slate-600 dark:text-slate-400">
                {t.updates.flagUrgentHint}
              </span>
            </span>
          </label>

          {isUrgent && (
            <div className="mt-3 space-y-1.5">
              <label
                htmlFor="clinical-update-urgency-reason"
                className="block text-xs font-semibold text-red-900 dark:text-red-200"
              >
                {t.updates.urgencyReasonLabel}
                <span className="ms-0.5 text-red-600 dark:text-red-400" aria-hidden="true">
                  *
                </span>
              </label>
              <input
                id="clinical-update-urgency-reason"
                type="text"
                dir="auto"
                maxLength={MAX_URGENCY_REASON_LENGTH}
                value={urgencyReason}
                disabled={isSubmitting}
                onChange={(e) => {
                  setUrgencyReason(e.target.value);
                  if (urgencyError) setUrgencyError(null);
                }}
                placeholder={t.updates.urgencyReasonPlaceholder}
                aria-invalid={urgencyError ? 'true' : 'false'}
                className={[
                  'block min-h-[42px] w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-red-600 focus:ring-2 focus:ring-red-600/20 focus:outline-none dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500',
                  urgencyError
                    ? 'border-red-500 dark:border-red-400'
                    : 'border-red-300 dark:border-red-800',
                ].join(' ')}
              />
              {urgencyError && (
                <p
                  role="alert"
                  className="text-xs font-medium text-red-700 dark:text-red-400"
                >
                  {urgencyError}
                </p>
              )}
            </div>
          )}
        </div>

        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div className="space-y-1">
            <p
              id="composer-char-counter"
              className={[
                'font-mono text-xs',
                isOverLimit
                  ? 'font-semibold text-red-600 dark:text-red-400'
                  : isNearLimit
                    ? 'font-medium text-amber-700 dark:text-amber-400'
                    : 'text-slate-500 dark:text-slate-400',
              ].join(' ')}
            >
              {formatMessage(t.updates.characterCount, {
                count: trimmedLength.toLocaleString('en-US'),
                max: MAX_CONTENT_LENGTH.toLocaleString('en-US'),
              })}
            </p>

            {fieldError && (
              <p
                id="composer-field-error"
                role="alert"
                className="text-xs font-medium text-red-600 dark:text-red-400"
              >
                {fieldError}
              </p>
            )}
          </div>

          <div className="flex items-center gap-2">
            {isCorrection && (
              <Button
                type="button"
                variant="secondary"
                onClick={onCancelCorrection}
                disabled={isSubmitting}
              >
                {t.updates.cancelCorrection}
              </Button>
            )}
            <Button
              type="submit"
              isLoading={isSubmitting}
              loadingText={
                isCorrection
                  ? t.updates.submittingCorrection
                  : t.updates.submittingUpdate
              }
              disabled={!canSubmitDraft || isOverLimit || cooldown.isLocked}
              leftIcon={<Send className="h-4 w-4 rtl:rotate-180" aria-hidden="true" />}
              className="flex-1 sm:flex-initial"
            >
              {isCorrection
                ? t.updates.submitCorrection
                : t.updates.submitUpdate}
            </Button>
          </div>
        </div>
      </form>
    </section>
  );
}
