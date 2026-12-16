import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';
import * as adminShiftsApi from '@/api/adminShifts';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type {
  AdminDoctor,
  RepeatShiftResponseData,
  ShiftBulkConflict,
  ShiftType,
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
} from '@/lib/datetime';

interface RepeatShiftModalProps {
  open: boolean;
  onClose: () => void;
  doctors: AdminDoctor[];
  defaultStartDate?: string;
}

const SHIFT_TYPES: ReadonlyArray<ShiftType> = [
  'morning',
  'evening',
  'night',
  'custom',
];

function selectClass(hasError: boolean): string {
  return [
    'block w-full min-h-[44px] rounded-lg border bg-white px-3.5 py-2.5 text-sm text-slate-900',
    'focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none',
    'disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-500',
    'dark:bg-slate-900 dark:text-slate-100 dark:focus:border-clinical-400 dark:disabled:bg-slate-800',
    hasError
      ? 'border-red-500 dark:border-red-400'
      : 'border-slate-300 dark:border-slate-700',
  ].join(' ');
}

export function RepeatShiftModal({
  open,
  onClose,
  doctors,
  defaultStartDate,
}: RepeatShiftModalProps) {
  const { t, formatMessage, locale } = useI18n();
  const { showToast } = useToast();
  const queryClient = useQueryClient();

  const initialStart = defaultStartDate || getHospitalTodayIsoDate();

  const [doctorId, setDoctorId] = useState('');
  const [shiftType, setShiftType] = useState<ShiftType>('morning');
  const [startDate, setStartDate] = useState(initialStart);
  const [untilDate, setUntilDate] = useState(addCalendarDays(initialStart, 21));
  const [startTime, setStartTime] = useState('09:00');
  const [endTime, setEndTime] = useState('17:00');
  const [notes, setNotes] = useState('');

  const [preview, setPreview] = useState<RepeatShiftResponseData | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [commitConflicts, setCommitConflicts] = useState<ShiftBulkConflict[]>([]);

  useEffect(() => {
    if (!open) {
      return;
    }

    const base = defaultStartDate || getHospitalTodayIsoDate();
    setDoctorId(doctors[0]?.doctor_id ?? '');
    setShiftType('morning');
    setStartDate(base);
    setUntilDate(addCalendarDays(base, 21));
    setStartTime('09:00');
    setEndTime('17:00');
    setNotes('');
    setPreview(null);
    setFormError(null);
    setFieldErrors({});
    setCommitConflicts([]);
  }, [open, defaultStartDate, doctors]);

  const invalidatePreview = () => {
    setPreview(null);
    setCommitConflicts([]);
    setFormError(null);
  };

  const buildPayload = (dryRun: boolean): adminShiftsApi.RepeatShiftPayload => ({
    doctor_id: doctorId,
    type: shiftType,
    start_date: startDate,
    until_date: untilDate,
    start_time: shiftType === 'custom' ? startTime : undefined,
    end_time: shiftType === 'custom' ? endTime : undefined,
    notes: notes.trim() !== '' ? notes.trim() : null,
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
    mutationFn: () => adminShiftsApi.repeatShifts(buildPayload(true)),
    onSuccess: (res) => {
      setFormError(null);
      setFieldErrors({});
      setCommitConflicts([]);
      setPreview(res.data);
    },
    onError: handleError,
  });

  const commitMutation = useMutation({
    mutationFn: () => adminShiftsApi.repeatShifts(buildPayload(false)),
    onSuccess: async (res) => {
      await queryClient.invalidateQueries({ queryKey: queryKeys.adminShifts.all });
      showToast(
        formatMessage(t.admin.shifts.seriesCreatedToast, {
          count: res.data.occurrences_count,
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
      title={t.admin.shifts.repeatModalTitle}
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

        <div className="space-y-1.5">
          <label htmlFor="repeat-doctor" className="block text-sm font-medium text-slate-800 dark:text-slate-200">
            {t.admin.shifts.doctorLabel}
          </label>
          <select
            id="repeat-doctor"
            value={doctorId}
            onChange={(e) => {
              setDoctorId(e.target.value);
              invalidatePreview();
            }}
            disabled={isBusy}
            className={selectClass(Boolean(fieldErrors.doctor_id))}
          >
            <option value="">{t.admin.shifts.doctorPlaceholder}</option>
            {doctors.map((doc) => (
              <option key={doc.doctor_id} value={doc.doctor_id}>
                {doc.full_name} ({doc.doctor_id})
              </option>
            ))}
          </select>
          {fieldErrors.doctor_id && (
            <p role="alert" className="text-xs font-medium text-red-600 dark:text-red-400">
              {fieldErrors.doctor_id}
            </p>
          )}
        </div>

        <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label={t.admin.shifts.shiftTypeLabel}>
          {SHIFT_TYPES.map((typeOption) => {
            const selected = shiftType === typeOption;
            return (
              <button
                key={typeOption}
                type="button"
                role="radio"
                aria-checked={selected}
                disabled={isBusy}
                onClick={() => {
                  setShiftType(typeOption);
                  invalidatePreview();
                }}
                className={[
                  'flex flex-col items-start rounded-lg border px-3 py-2 text-start text-sm transition-colors',
                  selected
                    ? 'border-clinical-600 bg-clinical-50 text-clinical-950 ring-1 ring-clinical-600 dark:border-clinical-400 dark:bg-clinical-950/60 dark:text-clinical-100'
                    : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300',
                ].join(' ')}
              >
                <span className="font-semibold">{t.admin.shifts.types[typeOption]}</span>
                <span className="text-xs text-slate-500 dark:text-slate-400">
                  <bdi dir="ltr">{t.admin.shifts.presetHours[typeOption]}</bdi>
                </span>
              </button>
            );
          })}
        </div>

        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <FormField
            id="repeat-start-date"
            type="date"
            label={t.admin.shifts.startDateLabel}
            required
            value={startDate}
            onChange={(e) => {
              setStartDate(e.target.value);
              invalidatePreview();
            }}
            disabled={isBusy}
            error={fieldErrors.start_date}
          />
          <FormField
            id="repeat-until-date"
            type="date"
            label={t.admin.shifts.untilDateLabel}
            required
            value={untilDate}
            onChange={(e) => {
              setUntilDate(e.target.value);
              invalidatePreview();
            }}
            disabled={isBusy}
            error={fieldErrors.until_date}
          />
        </div>
        <p className="text-xs text-slate-500 dark:text-slate-400">
          {t.admin.shifts.repeatLimitHint}
        </p>

        {shiftType === 'custom' && (
          <div className="grid grid-cols-2 gap-3">
            <FormField
              id="repeat-start-time"
              type="time"
              label={t.admin.shifts.customStartTimeLabel}
              required
              value={startTime}
              onChange={(e) => {
                setStartTime(e.target.value);
                invalidatePreview();
              }}
              disabled={isBusy}
              error={fieldErrors.start_time}
            />
            <FormField
              id="repeat-end-time"
              type="time"
              label={t.admin.shifts.customEndTimeLabel}
              required
              value={endTime}
              onChange={(e) => {
                setEndTime(e.target.value);
                invalidatePreview();
              }}
              disabled={isBusy}
              error={fieldErrors.end_time}
            />
          </div>
        )}

        <FormField
          id="repeat-notes"
          label={t.admin.shifts.notesLabel}
          value={notes}
          onChange={(e) => setNotes(e.target.value)}
          placeholder={t.admin.shifts.notesPlaceholder}
          disabled={isBusy}
          error={fieldErrors.notes}
        />

        {preview && (
          <div
            data-testid="repeat-preview-result"
            className={[
              'rounded-lg border p-3 text-sm',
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
                      count: preview.occurrences_count,
                    })
                  : formatMessage(t.admin.shifts.previewConflictsSummary, {
                      count: previewConflicts.length,
                    })}
              </span>
            </div>

            {previewConflicts.length > 0 && (
              <ul className="mt-2 space-y-1 text-xs font-mono">
                {previewConflicts.map((c, idx) => (
                  <li key={`${c.id}-${idx}`}>
                    <bdi dir="ltr">
                      {c.date ? `${c.date}: ` : ''}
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
          <Button type="submit" variant="secondary" disabled={isBusy || !doctorId}>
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
                ? t.admin.shifts.creatingSeries
                : formatMessage(t.admin.shifts.confirmCreateSeries, {
                    count: preview.occurrences_count,
                  })}
            </Button>
          )}
        </div>
      </form>
    </Modal>
  );
}
