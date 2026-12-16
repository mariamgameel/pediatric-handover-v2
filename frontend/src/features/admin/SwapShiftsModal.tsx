import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { ArrowLeftRight } from 'lucide-react';
import * as adminShiftsApi from '@/api/adminShifts';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type { DoctorShift, ShiftBulkConflict } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { Modal } from '@/components/Modal';
import { useToast } from '@/components/ToastProvider';
import { useI18n } from '@/i18n/I18nContext';
import { formatHospitalDateTime } from '@/lib/datetime';

interface SwapShiftsModalProps {
  open: boolean;
  onClose: () => void;
  shifts: DoctorShift[];
}

export function SwapShiftsModal({
  open,
  onClose,
  shifts,
}: SwapShiftsModalProps) {
  const { t, locale } = useI18n();
  const { showToast } = useToast();
  const queryClient = useQueryClient();

  const eligibleShifts = shifts.filter((s) => !s.doctor?.is_deactivated);

  const [shiftAId, setShiftAId] = useState('');
  const [shiftBId, setShiftBId] = useState('');
  const [formError, setFormError] = useState<string | null>(null);
  const [conflicts, setConflicts] = useState<ShiftBulkConflict[]>([]);

  useEffect(() => {
    if (!open) {
      return;
    }

    const first = eligibleShifts[0];
    const second = eligibleShifts.find(
      (s) => first && s.id !== first.id && s.doctor_id !== first.doctor_id,
    );
    setShiftAId(first?.id ?? '');
    setShiftBId(second?.id ?? '');
    setFormError(null);
    setConflicts([]);
  }, [open]);

  const swapMutation = useMutation({
    mutationFn: () =>
      adminShiftsApi.swapShifts({
        shift_a_id: shiftAId,
        shift_b_id: shiftBId,
      }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: queryKeys.adminShifts.all });
      showToast(t.admin.shifts.swappedToast, 'success');
      onClose();
    },
    onError: (error) => {
      if (isApiClientError(error)) {
        setFormError(getErrorMessage(error));
        const raw = error.meta?.conflicts;
        setConflicts(Array.isArray(raw) ? (raw as ShiftBulkConflict[]) : []);
        return;
      }
      setFormError(getErrorMessage(error));
    },
  });

  const shiftOptionLabel = (shift: DoctorShift): string => {
    const docName = shift.doctor?.full_name ?? shift.doctor_id;
    return `${docName} · ${t.admin.shifts.types[shift.type]} (${formatHospitalDateTime(shift.starts_at, locale)})`;
  };

  const handleSubmit = (event: FormEvent) => {
    event.preventDefault();
    setFormError(null);
    setConflicts([]);
    swapMutation.mutate();
  };

  const distinctDoctorCount = new Set(eligibleShifts.map((s) => s.doctor_id)).size;

  return (
    <Modal
      open={open}
      onClose={onClose}
      preventClose={swapMutation.isPending}
      title={t.admin.shifts.swapModalTitle}
      maxWidthClass="max-w-lg"
    >
      <form onSubmit={handleSubmit} className="space-y-4" noValidate>
        {formError && (
          <Alert variant="error" title={conflicts.length > 0 ? t.admin.shifts.overlapTitle : undefined}>
            <p>{formError}</p>
            {conflicts.length > 0 && (
              <ul className="mt-2 space-y-1 text-xs font-mono">
                {conflicts.map((c, idx) => (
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

        {distinctDoctorCount < 2 ? (
          <Alert variant="warning">{t.admin.shifts.swapNeedsTwoShifts}</Alert>
        ) : (
          <>
            <p className="text-sm text-slate-600 dark:text-slate-400">
              {t.admin.shifts.swapPreviewHint}
            </p>

            <div className="space-y-1.5">
              <label
                htmlFor="swap-shift-a"
                className="block text-sm font-medium text-slate-800 dark:text-slate-200"
              >
                {t.admin.shifts.shiftALabel}
              </label>
              <select
                id="swap-shift-a"
                value={shiftAId}
                onChange={(e) => setShiftAId(e.target.value)}
                disabled={swapMutation.isPending}
                className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
              >
                <option value="">{t.admin.shifts.shiftSelectPlaceholder}</option>
                {eligibleShifts.map((shift) => (
                  <option key={shift.id} value={shift.id}>
                    {shiftOptionLabel(shift)}
                  </option>
                ))}
              </select>
            </div>

            <div className="space-y-1.5">
              <label
                htmlFor="swap-shift-b"
                className="block text-sm font-medium text-slate-800 dark:text-slate-200"
              >
                {t.admin.shifts.shiftBLabel}
              </label>
              <select
                id="swap-shift-b"
                value={shiftBId}
                onChange={(e) => setShiftBId(e.target.value)}
                disabled={swapMutation.isPending}
                className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
              >
                <option value="">{t.admin.shifts.shiftSelectPlaceholder}</option>
                {eligibleShifts
                  .filter((s) => s.id !== shiftAId)
                  .map((shift) => (
                    <option key={shift.id} value={shift.id}>
                      {shiftOptionLabel(shift)}
                    </option>
                  ))}
              </select>
            </div>
          </>
        )}

        <div className="flex items-center justify-end gap-2 border-t border-slate-200 pt-4 dark:border-slate-800">
          <Button
            type="button"
            variant="secondary"
            disabled={swapMutation.isPending}
            onClick={onClose}
          >
            {t.app.cancel}
          </Button>
          <Button
            type="submit"
            disabled={swapMutation.isPending || !shiftAId || !shiftBId || distinctDoctorCount < 2}
          >
            <ArrowLeftRight className="h-4 w-4" aria-hidden="true" />
            <span>
              {swapMutation.isPending
                ? t.admin.shifts.swapping
                : t.admin.shifts.confirmSwap}
            </span>
          </Button>
        </div>
      </form>
    </Modal>
  );
}
