import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';
import * as adminShiftsApi from '@/api/adminShifts';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type {
  AdminDoctor,
  CopyWeekResponseData,
  ShiftBulkConflict,
} from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { useToast } from '@/components/ToastProvider';
import { useI18n } from '@/i18n/I18nContext';
import {
  addCalendarDays,
  formatHospitalDateTime,
  getHospitalTodayIsoDate,
  getWeekDates,
} from '@/lib/datetime';

interface CopyWeekModalProps {
  open: boolean;
  onClose: () => void;
  doctors: AdminDoctor[];
  defaultSourceWeekStart?: string;
}

export function CopyWeekModal({
  open,
  onClose,
  doctors,
  defaultSourceWeekStart,
}: CopyWeekModalProps) {
  const { t, formatMessage, locale } = useI18n();
  const { showToast } = useToast();
  const queryClient = useQueryClient();

  const defaultMonday =
    defaultSourceWeekStart || getWeekDates(getHospitalTodayIsoDate())[0]!;

  const [sourceWeekStart, setSourceWeekStart] = useState(defaultMonday);
  const [targetWeekStart, setTargetWeekStart] = useState(
    addCalendarDays(defaultMonday, 7),
  );
  const [doctorId, setDoctorId] = useState('');

  const [preview, setPreview] = useState<CopyWeekResponseData | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [commitConflicts, setCommitConflicts] = useState<ShiftBulkConflict[]>([]);

  useEffect(() => {
    if (!open) {
      return;
    }

    const src =
      defaultSourceWeekStart || getWeekDates(getHospitalTodayIsoDate())[0]!;
    setSourceWeekStart(src);
    setTargetWeekStart(addCalendarDays(src, 7));
    setDoctorId('');
    setPreview(null);
    setFormError(null);
    setFieldErrors({});
    setCommitConflicts([]);
  }, [open, defaultSourceWeekStart]);

  const invalidatePreview = () => {
    setPreview(null);
    setCommitConflicts([]);
    setFormError(null);
  };

  const buildPayload = (dryRun: boolean): adminShiftsApi.CopyWeekPayload => ({
    source_week_start: sourceWeekStart,
    target_week_start: targetWeekStart,
    doctor_id: doctorId || undefined,
    dry_run: dryRun,
  });

  const handleError = (error: unknown) => {
    if (isApiClientError(error)) {
      setFormError(getErrorMessage(error));
      const mapped: Record<string, string> = {};
      for (const [k, msgs] of Object.entries(error.fieldErrors)) {
        if (msgs[0]) mapped[k] = msgs[0];
      }
      setFieldErrors(mapped);
      const rawConflicts = error.meta?.conflicts;
      setCommitConflicts(Array.isArray(rawConflicts) ? (rawConflicts as ShiftBulkConflict[]) : []);
      return;
    }
    setFormError(getErrorMessage(error));
  };

  const previewMutation = useMutation({
    mutationFn: () => adminShiftsApi.copyWeekShifts(buildPayload(true)),
    onSuccess: (res) => {
      setFormError(null);
      setFieldErrors({});
      setCommitConflicts([]);
      setPreview(res.data);
    },
    onError: handleError,
  });

  const commitMutation = useMutation({
    mutationFn: () => adminShiftsApi.copyWeekShifts(buildPayload(false)),
    onSuccess: async (res) => {
      await queryClient.invalidateQueries({ queryKey: queryKeys.adminShifts.all });
      showToast(
        formatMessage(t.admin.shifts.weekCopiedToast, {
          count: res.data.copied_count,
        }),
        'success',
      );
      onClose();
    },
    onError: handleError,
  });

  const isBusy = previewMutation.isPending || commitMutation.isPending;
  const previewConflicts = preview?.conflicts ?? [];
  const canCommit = preview !== null && previewConflicts.length === 0;

  const handlePreviewSubmit = (event: FormEvent) => {
    event.preventDefault();
    setFormError(null);
    setFieldErrors({});
    setCommitConflicts([]);
    previewMutation.mutate();
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      preventClose={isBusy}
      title={t.admin.shifts.copyWeekModalTitle}
      maxWidthClass="max-w-lg"
    >
      <form onSubmit={handlePreviewSubmit} className="space-y-4" noValidate>
        {formError && (
          <Alert variant="error" title={commitConflicts.length > 0 ? t.admin.shifts.overlapTitle : undefined}>
            <p>{formError}</p>
            {commitConflicts.length > 0 && (
              <ul className="mt-2 space-y-1 text-xs font-mono">
                {commitConflicts.map((c, idx) => (
                  <li key={`${c.id}-${idx}`}>
                    {c.doctor_name ?? c.doctor_id}:{' '}
                    <bdi dir="ltr">
                      {formatHospitalDateTime(c.starts_at, locale)} →{' '}
                      {formatHospitalDateTime(c.ends_at, locale)}
                    </bdi>
                  </li>
                ))}
              </ul>
            )}
          </Alert>
        )}

        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <FormField
            id="copy-source-week"
            type="date"
            label={t.admin.shifts.sourceWeekLabel}
            required
            value={sourceWeekStart}
            onChange={(e) => {
              setSourceWeekStart(e.target.value);
              invalidatePreview();
            }}
            disabled={isBusy}
            error={fieldErrors.source_week_start}
          />
          <FormField
            id="copy-target-week"
            type="date"
            label={t.admin.shifts.targetWeekLabel}
            required
            value={targetWeekStart}
            onChange={(e) => {
              setTargetWeekStart(e.target.value);
              invalidatePreview();
            }}
            disabled={isBusy}
            error={fieldErrors.target_week_start}
          />
        </div>

        <div className="space-y-1.5">
          <label
            htmlFor="copy-doctor"
            className="block text-sm font-medium text-slate-800 dark:text-slate-200"
          >
            {t.admin.shifts.copyDoctorLabel}
          </label>
          <select
            id="copy-doctor"
            value={doctorId}
            onChange={(e) => {
              setDoctorId(e.target.value);
              invalidatePreview();
            }}
            disabled={isBusy}
            className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
          >
            <option value="">{t.admin.shifts.allDoctors}</option>
            {doctors.map((doc) => (
              <option key={doc.doctor_id} value={doc.doctor_id}>
                {doc.full_name} ({doc.doctor_id})
              </option>
            ))}
          </select>
        </div>

        {preview && (
          <div
            data-testid="copy-week-preview-result"
            className={[
              'space-y-2 rounded-lg border p-3 text-sm',
              previewConflicts.length === 0
                ? 'border-emerald-200 bg-emerald-50 text-emerald-950 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-100'
                : 'border-rose-200 bg-rose-50 text-rose-950 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-100',
            ].join(' ')}
          >
            <div className="flex items-center gap-2 font-semibold">
              {previewConflicts.length === 0 ? (
                <CheckCircle2 className="h-4 w-4 shrink-0" aria-hidden="true" />
              ) : (
                <AlertTriangle className="h-4 w-4 shrink-0" aria-hidden="true" />
              )}
              <span>
                {previewConflicts.length === 0
                  ? formatMessage(t.admin.shifts.previewReadySummary, {
                      count: preview.copied_count,
                    })
                  : formatMessage(t.admin.shifts.previewConflictsSummary, {
                      count: previewConflicts.length,
                    })}
              </span>
            </div>

            {preview.skipped_inactive_count > 0 && (
              <p
                data-testid="copy-skipped-inactive-notice"
                className="flex items-center gap-1.5 rounded-md border border-amber-300 bg-amber-50 px-2.5 py-1.5 text-xs font-medium text-amber-950 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
              >
                <AlertTriangle className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                <span>
                  {formatMessage(t.admin.shifts.copySkippedInactive, {
                    count: preview.skipped_inactive_count,
                  })}
                </span>
              </p>
            )}

            {previewConflicts.length > 0 && (
              <ul className="space-y-1 text-xs font-mono">
                {previewConflicts.map((c, idx) => (
                  <li key={`${c.id}-${idx}`}>
                    {c.doctor_name ?? c.doctor_id}:{' '}
                    <bdi dir="ltr">
                      {formatHospitalDateTime(c.starts_at, locale)} →{' '}
                      {formatHospitalDateTime(c.ends_at, locale)}
                    </bdi>
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}

        <div className="flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 pt-4 dark:border-slate-800">
          <Button type="button" variant="secondary" disabled={isBusy} onClick={onClose}>
            {t.app.cancel}
          </Button>
          <Button type="submit" variant="secondary" disabled={isBusy}>
            {previewMutation.isPending
              ? t.admin.shifts.checkingPreview
              : t.admin.shifts.previewConflicts}
          </Button>
          {canCommit && (
            <Button
              type="button"
              disabled={isBusy}
              onClick={() => commitMutation.mutate()}
            >
              {commitMutation.isPending
                ? t.admin.shifts.copyingWeek
                : formatMessage(t.admin.shifts.confirmCopyWeek, {
                    count: preview.copied_count,
                  })}
            </Button>
          )}
        </div>
      </form>
    </Modal>
  );
}
