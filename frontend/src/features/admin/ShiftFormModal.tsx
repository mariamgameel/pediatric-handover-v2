import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, Trash2 } from 'lucide-react';
import * as adminShiftsApi from '@/api/adminShifts';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type { AdminDoctor, DoctorShift, ShiftType } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { useToast } from '@/components/ToastProvider';
import { useI18n } from '@/i18n/I18nContext';
import {
  formatHospitalDateTime,
  getHospitalDateTimeParts,
  getHospitalTodayIsoDate,
} from '@/lib/datetime';
import { env } from '@/lib/env';

interface ShiftFormModalProps {
  open: boolean;
  onClose: () => void;
  doctors: AdminDoctor[];
  editingShift: DoctorShift | null;
  defaultDate?: string;
}

interface OverlapConflict {
  id: string;
  doctor_id: string;
  starts_at: string;
  ends_at: string;
  type: string;
}

const SHIFT_TYPES: ReadonlyArray<ShiftType> = [
  'morning',
  'evening',
  'night',
  'custom',
];

function fieldInputClass(hasError: boolean): string {
  return [
    'block w-full min-h-[44px] rounded-lg border bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400',
    'transition-colors focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none',
    'disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-500',
    'dark:bg-slate-900 dark:text-slate-100 dark:placeholder:text-slate-500 dark:focus:border-clinical-400 dark:focus:ring-clinical-400/20 dark:disabled:bg-slate-800',
    hasError
      ? 'border-red-500 dark:border-red-400'
      : 'border-slate-300 dark:border-slate-700',
  ].join(' ');
}

export function ShiftFormModal({
  open,
  onClose,
  doctors,
  editingShift,
  defaultDate,
}: ShiftFormModalProps) {
  const { t, formatMessage, locale } = useI18n();
  const { showToast } = useToast();
  const queryClient = useQueryClient();

  const isEdit = editingShift !== null;
  const fallbackDate = defaultDate || getHospitalTodayIsoDate();

  const [doctorId, setDoctorId] = useState('');
  const [shiftType, setShiftType] = useState<ShiftType>('morning');
  const [date, setDate] = useState(fallbackDate);
  const [localStartsAt, setLocalStartsAt] = useState(`${fallbackDate}T08:00`);
  const [localEndsAt, setLocalEndsAt] = useState(`${fallbackDate}T16:00`);
  const [notes, setNotes] = useState('');
  const [confirmingDelete, setConfirmingDelete] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [conflicts, setConflicts] = useState<OverlapConflict[]>([]);

  useEffect(() => {
    if (!open) {
      return;
    }

    setConfirmingDelete(false);
    setFormError(null);
    setFieldErrors({});
    setConflicts([]);

    if (editingShift) {
      const startParts = getHospitalDateTimeParts(editingShift.starts_at);
      const endParts = getHospitalDateTimeParts(editingShift.ends_at);
      setDoctorId(editingShift.doctor_id);
      setShiftType(editingShift.type);
      setDate(startParts.date);
      setLocalStartsAt(startParts.localInput);
      setLocalEndsAt(endParts.localInput);
      setNotes(editingShift.notes ?? '');
    } else {
      const initialDate = defaultDate || getHospitalTodayIsoDate();
      setDoctorId(doctors[0]?.doctor_id ?? '');
      setShiftType('morning');
      setDate(initialDate);
      setLocalStartsAt(`${initialDate}T08:00`);
      setLocalEndsAt(`${initialDate}T16:00`);
      setNotes('');
    }
  }, [open, editingShift, defaultDate, doctors]);

  const handleMutationError = (error: unknown) => {
    if (isApiClientError(error)) {
      setFormError(getErrorMessage(error));
      const mapped: Record<string, string> = {};
      for (const [key, messages] of Object.entries(error.fieldErrors)) {
        if (messages[0]) {
          mapped[key] = messages[0];
        }
      }
      setFieldErrors(mapped);

      const metaConflicts = error.meta?.conflicts;
      if (Array.isArray(metaConflicts)) {
        setConflicts(metaConflicts as OverlapConflict[]);
      } else {
        setConflicts([]);
      }
      return;
    }

    setFormError(getErrorMessage(error));
    setFieldErrors({});
    setConflicts([]);
  };

  const createMutation = useMutation({
    mutationFn: (payload: adminShiftsApi.StoreShiftPayload) =>
      adminShiftsApi.createShift(payload),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: queryKeys.adminShifts.all });
      showToast(t.admin.shifts.createdToast, 'success');
      onClose();
    },
    onError: handleMutationError,
  });

  const updateMutation = useMutation({
    mutationFn: ({
      id,
      payload,
    }: {
      id: string;
      payload: adminShiftsApi.UpdateShiftPayload;
    }) => adminShiftsApi.updateShift(id, payload),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: queryKeys.adminShifts.all });
      showToast(t.admin.shifts.updatedToast, 'success');
      onClose();
    },
    onError: handleMutationError,
  });

  const deleteMutation = useMutation({
    mutationFn: ({ id, scope }: { id: string; scope: 'single' | 'following' }) =>
      adminShiftsApi.deleteShift(id, scope),
    onSuccess: async (res) => {
      await queryClient.invalidateQueries({ queryKey: queryKeys.adminShifts.all });
      const kept = res.data?.kept_started_count ?? 0;
      const deleted = res.data?.deleted_count ?? 1;
      if (res.data?.scope === 'following' && kept > 0 && deleted === 0) {
        showToast(
          formatMessage(t.admin.shifts.seriesKeptAllStartedToast, { kept }),
          'info',
        );
      } else if (res.data?.scope === 'following' && kept > 0) {
        showToast(
          formatMessage(t.admin.shifts.seriesDeletedWithKeptToast, {
            deleted,
            kept,
          }),
          'success',
        );
      } else if (res.data?.scope === 'following' && deleted > 1) {
        showToast(
          formatMessage(t.admin.shifts.seriesDeletedToast, {
            count: deleted,
          }),
          'success',
        );
      } else {
        showToast(t.admin.shifts.deletedToast, 'success');
      }
      onClose();
    },
    onError: handleMutationError,
  });

  const isBusy =
    createMutation.isPending ||
    updateMutation.isPending ||
    deleteMutation.isPending;

  const handleSubmit = (event: FormEvent) => {
    event.preventDefault();
    setFormError(null);
    setFieldErrors({});
    setConflicts([]);

    const trimmedNotes = notes.trim();
    const normalizedNotes = trimmedNotes !== '' ? trimmedNotes : null;

    if (editingShift) {
      const initialStartParts = getHospitalDateTimeParts(editingShift.starts_at);
      const initialEndParts = getHospitalDateTimeParts(editingShift.ends_at);
      const typeChanged = shiftType !== editingShift.type;
      const dateChanged = shiftType !== 'custom' && date !== initialStartParts.date;
      const customTimesChanged =
        shiftType === 'custom' &&
        (localStartsAt !== initialStartParts.localInput ||
          localEndsAt !== initialEndParts.localInput);
      const timeOrTypeChanged = typeChanged || dateChanged || customTimesChanged;

      const updatePayload: adminShiftsApi.UpdateShiftPayload = {
        doctor_id: doctorId,
        notes: normalizedNotes,
      };

      if (timeOrTypeChanged) {
        updatePayload.type = shiftType;
        if (shiftType === 'custom') {
          updatePayload.local_starts_at = localStartsAt;
          updatePayload.local_ends_at = localEndsAt;
        } else {
          updatePayload.date = date;
        }
      }

      updateMutation.mutate({ id: editingShift.id, payload: updatePayload });
    } else {
      const createPayload: adminShiftsApi.StoreShiftPayload =
        shiftType === 'custom'
          ? {
              doctor_id: doctorId,
              type: shiftType,
              local_starts_at: localStartsAt,
              local_ends_at: localEndsAt,
              notes: normalizedNotes,
            }
          : {
              doctor_id: doctorId,
              type: shiftType,
              date,
              notes: normalizedNotes,
            };

      createMutation.mutate(createPayload);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      preventClose={isBusy}
      title={isEdit ? t.admin.shifts.editModalTitle : t.admin.shifts.createModalTitle}
      maxWidthClass="max-w-lg"
    >
      <form onSubmit={handleSubmit} className="space-y-4" noValidate>
        {formError && (
          <Alert variant="error" title={conflicts.length > 0 ? t.admin.shifts.overlapTitle : undefined}>
            <p>{formError}</p>
            {conflicts.length > 0 && (
              <ul className="mt-2 space-y-1 text-xs">
                {conflicts.map((conflict) => (
                  <li key={conflict.id} className="font-mono">
                    <bdi dir="ltr">
                      {formatHospitalDateTime(conflict.starts_at, locale)} →{' '}
                      {formatHospitalDateTime(conflict.ends_at, locale)}
                    </bdi>
                  </li>
                ))}
              </ul>
            )}
          </Alert>
        )}

        {doctors.length === 0 && (
          <Alert variant="warning">{t.admin.shifts.noActiveDoctorsWarning}</Alert>
        )}

        <div className="space-y-1.5">
          <label
            htmlFor="shift-doctor"
            className="block text-sm font-medium text-slate-800 dark:text-slate-200"
          >
            {t.admin.shifts.doctorLabel}
            <span className="ms-1 text-red-600 dark:text-red-400" aria-hidden="true">
              *
            </span>
          </label>
          <select
            id="shift-doctor"
            value={doctorId}
            onChange={(e) => setDoctorId(e.target.value)}
            disabled={isBusy}
            aria-invalid={fieldErrors.doctor_id ? 'true' : 'false'}
            className={fieldInputClass(Boolean(fieldErrors.doctor_id))}
          >
            <option value="">{t.admin.shifts.doctorPlaceholder}</option>
            {doctors.map((doc) => (
              <option key={doc.doctor_id} value={doc.doctor_id}>
                {doc.full_name} ({doc.doctor_id})
              </option>
            ))}
            {editingShift &&
              !doctors.some((d) => d.doctor_id === editingShift.doctor_id) && (
                <option value={editingShift.doctor_id}>
                  {editingShift.doctor?.full_name ?? editingShift.doctor_id} (
                  {editingShift.doctor_id} — {t.admin.shifts.deactivatedDoctorTag})
                </option>
              )}
          </select>
          {fieldErrors.doctor_id && (
            <p role="alert" className="text-xs font-medium text-red-600 dark:text-red-400">
              {fieldErrors.doctor_id}
            </p>
          )}
        </div>

        <div className="space-y-1.5">
          <span className="block text-sm font-medium text-slate-700 dark:text-slate-200">
            {t.admin.shifts.shiftTypeLabel}
          </span>
          <div
            role="radiogroup"
            aria-label={t.admin.shifts.shiftTypeLabel}
            className="grid grid-cols-2 gap-2"
          >
            {SHIFT_TYPES.map((typeOption) => {
              const selected = shiftType === typeOption;
              return (
                <button
                  key={typeOption}
                  type="button"
                  role="radio"
                  aria-checked={selected}
                  disabled={isBusy}
                  onClick={() => setShiftType(typeOption)}
                  className={[
                    'flex flex-col items-start rounded-lg border px-3 py-2 text-start text-sm transition-colors',
                    selected
                      ? 'border-clinical-600 bg-clinical-50 text-clinical-950 ring-1 ring-clinical-600 dark:border-clinical-400 dark:bg-clinical-950/60 dark:text-clinical-100'
                      : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800',
                  ].join(' ')}
                >
                  <span className="font-semibold">
                    {t.admin.shifts.types[typeOption]}
                  </span>
                  <span className="text-xs text-slate-500 dark:text-slate-400">
                    <bdi dir="ltr">{t.admin.shifts.presetHours[typeOption]}</bdi>
                  </span>
                </button>
              );
            })}
          </div>
          {fieldErrors.type && (
            <p className="text-xs font-medium text-red-600 dark:text-red-400">
              {fieldErrors.type}
            </p>
          )}
        </div>

        {shiftType !== 'custom' ? (
          <FormField
            id="shift-date"
            type="date"
            label={t.admin.shifts.dateLabel}
            required
            value={date}
            onChange={(e) => setDate(e.target.value)}
            disabled={isBusy}
            error={fieldErrors.date ?? fieldErrors.starts_at ?? fieldErrors.ends_at}
          />
        ) : (
          <div className="space-y-3">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <FormField
                id="shift-local-start"
                type="datetime-local"
                label={t.admin.shifts.customStartLabel}
                required
                value={localStartsAt}
                onChange={(e) => setLocalStartsAt(e.target.value)}
                disabled={isBusy}
                error={fieldErrors.local_starts_at ?? fieldErrors.starts_at}
              />

              <FormField
                id="shift-local-end"
                type="datetime-local"
                label={t.admin.shifts.customEndLabel}
                required
                value={localEndsAt}
                onChange={(e) => setLocalEndsAt(e.target.value)}
                disabled={isBusy}
                error={fieldErrors.local_ends_at ?? fieldErrors.ends_at}
              />
            </div>
            <p className="text-xs text-slate-500 dark:text-slate-400">
              {formatMessage(t.admin.shifts.customHint, {
                tz: env.hospitalTimezone,
              })}
            </p>
          </div>
        )}

        <div className="space-y-1.5">
          <label
            htmlFor="shift-notes"
            className="block text-sm font-medium text-slate-800 dark:text-slate-200"
          >
            {t.admin.shifts.notesLabel}
          </label>
          <textarea
            id="shift-notes"
            rows={2}
            maxLength={1000}
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            placeholder={t.admin.shifts.notesPlaceholder}
            disabled={isBusy}
            aria-invalid={fieldErrors.notes ? 'true' : 'false'}
            className={fieldInputClass(Boolean(fieldErrors.notes))}
          />
          {fieldErrors.notes && (
            <p role="alert" className="text-xs font-medium text-red-600 dark:text-red-400">
              {fieldErrors.notes}
            </p>
          )}
        </div>

        {isEdit && confirmingDelete && (
          <div className="rounded-lg border border-red-200 bg-red-50 p-3 dark:border-red-900/60 dark:bg-red-950/40">
            <div className="flex items-start gap-2 text-sm text-red-900 dark:text-red-200">
              <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
              <div className="flex-1 space-y-2">
                <p className="font-medium">{t.admin.shifts.deleteConfirmPrompt}</p>
                <div className="flex flex-wrap gap-2">
                  <Button
                    type="button"
                    variant="danger"
                    size="sm"
                    disabled={isBusy}
                    onClick={() =>
                      editingShift &&
                      deleteMutation.mutate({ id: editingShift.id, scope: 'single' })
                    }
                  >
                    {deleteMutation.isPending
                      ? t.admin.shifts.deleting
                      : editingShift?.series_id
                        ? t.admin.shifts.deleteOnlyThis
                        : t.admin.shifts.deleteConfirmYes}
                  </Button>
                  {editingShift?.series_id && (
                    <Button
                      type="button"
                      variant="danger"
                      size="sm"
                      disabled={isBusy}
                      onClick={() =>
                        deleteMutation.mutate({
                          id: editingShift.id,
                          scope: 'following',
                        })
                      }
                    >
                      {deleteMutation.isPending
                        ? t.admin.shifts.deleting
                        : t.admin.shifts.deleteThisAndFollowing}
                    </Button>
                  )}
                  <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    disabled={isBusy}
                    onClick={() => setConfirmingDelete(false)}
                  >
                    {t.app.cancel}
                  </Button>
                </div>
              </div>
            </div>
          </div>
        )}

        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-4 dark:border-slate-800">
          <div>
            {isEdit && !confirmingDelete && (
              <Button
                type="button"
                variant="danger"
                size="sm"
                disabled={isBusy}
                onClick={() => setConfirmingDelete(true)}
              >
                <Trash2 className="h-4 w-4" aria-hidden="true" />
                <span>{t.admin.shifts.deleteButton}</span>
              </Button>
            )}
          </div>

          <div className="flex items-center gap-2">
            <Button
              type="button"
              variant="secondary"
              disabled={isBusy}
              onClick={onClose}
            >
              {t.app.cancel}
            </Button>
            <Button type="submit" disabled={isBusy || !doctorId}>
              {isEdit
                ? updateMutation.isPending
                  ? t.admin.shifts.savingEdit
                  : t.admin.shifts.saveEdit
                : createMutation.isPending
                  ? t.admin.shifts.savingCreate
                  : t.admin.shifts.saveCreate}
            </Button>
          </div>
        </div>
      </form>
    </Modal>
  );
}
