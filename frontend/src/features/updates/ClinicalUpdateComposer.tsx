import { useEffect, useRef, useState, type FormEvent, type RefObject } from 'react';
import { FilePlus2, GitBranch, Info, Send, X } from 'lucide-react';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import * as updatesApi from '@/api/updates';
import type { ClinicalUpdate } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { en, formatMessage } from '@/i18n/en';
import { generateIdempotencyKey } from '@/lib/idempotency';

const MAX_CONTENT_LENGTH = 5000;
const WARN_CONTENT_LENGTH = 4500;

export interface ClinicalUpdateComposerProps {
  patientId: string;
  correctingUpdate: ClinicalUpdate | null;
  onCancelCorrection: () => void;
  onSubmitted: (update: ClinicalUpdate, meta: { replayed: boolean }) => void;
  onConflictRefresh: () => void;
  textareaRef?: RefObject<HTMLTextAreaElement>;
}

export function ClinicalUpdateComposer({
  patientId,
  correctingUpdate,
  onCancelCorrection,
  onSubmitted,
  onConflictRefresh,
  textareaRef,
}: ClinicalUpdateComposerProps) {
  const [content, setContent] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [fieldError, setFieldError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  // One Idempotency-Key per composed update, reused across retries on network/5xx/429 failures.
  const idempotencyKeyRef = useRef<string>(generateIdempotencyKey());
  const previousContextRef = useRef<string>(`${patientId}::${correctingUpdate?.update_id ?? ''}`);

  useEffect(() => {
    const nextContext = `${patientId}::${correctingUpdate?.update_id ?? ''}`;
    if (previousContextRef.current !== nextContext) {
      previousContextRef.current = nextContext;
      idempotencyKeyRef.current = generateIdempotencyKey();
      setFieldError(null);
      setFormError(null);
    }
  }, [patientId, correctingUpdate?.update_id]);

  const trimmedLength = content.trim().length;
  const isOverLimit = trimmedLength > MAX_CONTENT_LENGTH;
  const isNearLimit = trimmedLength >= WARN_CONTENT_LENGTH && !isOverLimit;
  const isCorrection = Boolean(correctingUpdate);

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setFieldError(null);
    setFormError(null);

    const trimmed = content.trim();
    if (trimmed.length === 0) {
      setFieldError(en.validation.updateContentRequired);
      return;
    }

    if (trimmed.length > MAX_CONTENT_LENGTH) {
      setFieldError(en.validation.updateContentMax);
      return;
    }

    setIsSubmitting(true);
    try {
      const response = await updatesApi.createClinicalUpdate(
        patientId,
        {
          content: trimmed,
          corrects_update_id: correctingUpdate?.update_id,
        },
        idempotencyKeyRef.current,
      );

      // Success (201 new or 200 idempotent replay): clear draft and rotate key for next update.
      setContent('');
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
          const correctsErr = error.fieldErrors.corrects_update_id?.[0];
          if (contentErr) {
            setFieldError(contentErr);
            return;
          }
          if (correctsErr) {
            setFormError(correctsErr);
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
              ? en.updates.correctUpdateTitle
              : en.updates.addUpdateTitle}
          </h2>
        </div>
      </div>

      {/* Immutability clinical notice */}
      <div className="mb-3 flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600 dark:bg-slate-800/60 dark:text-slate-300">
        <Info className="mt-0.5 h-3.5 w-3.5 shrink-0 text-clinical-600 dark:text-clinical-400" aria-hidden="true" />
        <p>{en.updates.immutabilityNote}</p>
      </div>

      {/* Active correction banner */}
      {correctingUpdate && (
        <div className="mb-3 rounded-lg border border-purple-200 bg-purple-50 px-3.5 py-2.5 text-xs text-purple-950 dark:border-purple-800 dark:bg-purple-950/50 dark:text-purple-100">
          <div className="flex items-start justify-between gap-2">
            <div className="min-w-0 space-y-1">
              <p className="font-semibold">
                {formatMessage(en.updates.correctingBanner, {
                  updateId: correctingUpdate.update_id,
                  author: correctingUpdate.author.full_name,
                })}
              </p>
              <p className="line-clamp-2 whitespace-pre-wrap text-purple-800 dark:text-purple-200">
                {correctingUpdate.content}
              </p>
            </div>
            <button
              type="button"
              onClick={onCancelCorrection}
              aria-label={en.updates.cancelCorrection}
              className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-purple-700 hover:bg-purple-100 dark:text-purple-300 dark:hover:bg-purple-900/60"
            >
              <X className="h-4 w-4" aria-hidden="true" />
            </button>
          </div>
        </div>
      )}

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} className="mb-3" />
      {formError && (
        <Alert variant="error" className="mb-3">
          {formError}
        </Alert>
      )}

      <form onSubmit={(e) => void handleSubmit(e)} className="space-y-3" noValidate>
        <div>
          <label htmlFor="clinical-update-content" className="sr-only">
            {en.updates.contentLabel}
          </label>
          <textarea
            ref={textareaRef}
            id="clinical-update-content"
            rows={4}
            value={content}
            onChange={(e) => {
              setContent(e.target.value);
              if (fieldError) setFieldError(null);
            }}
            disabled={isSubmitting}
            placeholder={
              isCorrection
                ? en.updates.correctionPlaceholder
                : en.updates.contentPlaceholder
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
              {formatMessage(en.updates.characterCount, {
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
                {en.updates.cancelCorrection}
              </Button>
            )}
            <Button
              type="submit"
              isLoading={isSubmitting}
              loadingText={
                isCorrection
                  ? en.updates.submittingCorrection
                  : en.updates.submittingUpdate
              }
              disabled={trimmedLength === 0 || isOverLimit || cooldown.isLocked}
              leftIcon={<Send className="h-4 w-4" aria-hidden="true" />}
              className="flex-1 sm:flex-initial"
            >
              {isCorrection
                ? en.updates.submitCorrection
                : en.updates.submitUpdate}
            </Button>
          </div>
        </div>
      </form>
    </section>
  );
}
