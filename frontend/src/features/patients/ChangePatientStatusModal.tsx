import { useEffect, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import * as patientsApi from '@/api/patients';
import { queryKeys } from '@/api/queryKeys';
import type { Patient, PatientAdmissionStatus } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useToast } from '@/components/ToastProvider';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { useI18n } from '@/i18n/I18nContext';
import { localDateTimeInputToIso } from '@/lib/datetime';

interface ChangePatientStatusModalProps {
  open: boolean;
  patient: Patient | null;
  onClose: () => void;
  onUpdated?: (patient: Patient) => void;
}

export function ChangePatientStatusModal({
  open,
  patient,
  onClose,
  onUpdated,
}: ChangePatientStatusModalProps) {
  const { t } = useI18n();
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const cooldown = useRateLimitCooldown();

  const [status, setStatus] = useState<PatientAdmissionStatus>('admitted');
  const [effectiveAt, setEffectiveAt] = useState('');
  const [transferDestination, setTransferDestination] = useState('');
  const [statusNote, setStatusNote] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);

  useEffect(() => {
    if (open && patient) {
      setStatus(patient.status ?? 'admitted');
      setEffectiveAt('');
      setTransferDestination(patient.transfer_destination ?? '');
      setStatusNote('');
      setFieldErrors({});
      setFormError(null);
    }
  }, [open, patient]);

  if (!patient) {
    return null;
  }

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);
    setFieldErrors({});

    const nextErrors: Record<string, string> = {};
    const trimmedDestination = transferDestination.trim();
    const trimmedNote = statusNote.trim();

    if (status === 'transferred' && trimmedDestination.length === 0) {
      nextErrors.transfer_destination = t.validation.transferDestinationRequired;
    }

    if (trimmedDestination.length > 255) {
      nextErrors.transfer_destination = t.validation.fullNameMax;
    }

    if (trimmedNote.length > 500) {
      nextErrors.status_note = t.validation.urgencyReasonMax;
    }

    let isoEffectiveAt: string | undefined;
    if (effectiveAt.trim()) {
      const converted = localDateTimeInputToIso(effectiveAt.trim());
      if (!converted) {
        nextErrors.effective_at = t.validation.required;
      } else {
        isoEffectiveAt = converted;
      }
    }

    if (Object.keys(nextErrors).length > 0) {
      setFieldErrors(nextErrors);
      return;
    }

    setIsSubmitting(true);
    try {
      const response = await patientsApi.changePatientStatus(patient.patient_id, {
        status,
        effective_at: isoEffectiveAt ?? null,
        transfer_destination:
          status === 'transferred' ? trimmedDestination : trimmedDestination || null,
        status_note: trimmedNote || null,
      });

      queryClient.setQueryData(queryKeys.patients.detail(patient.patient_id), {
        data: { patient: response.data.patient },
        message: null,
        meta: undefined,
        status: 200,
        idempotentReplayed: false,
      });

      void queryClient.invalidateQueries({ queryKey: queryKeys.patients.all });
      void queryClient.invalidateQueries({
        queryKey: queryKeys.patients.statusHistory(patient.patient_id),
      });

      showToast(t.patients.statusChangedToast, 'success');
      onUpdated?.(response.data.patient);
      onClose();
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped: Record<string, string> = {};
          for (const key of [
            'status',
            'effective_at',
            'transfer_destination',
            'status_note',
          ]) {
            const first = error.fieldErrors[key]?.[0];
            if (first) mapped[key] = first;
          }
          if (Object.keys(mapped).length > 0) {
            setFieldErrors(mapped);
            return;
          }
        }
      }
      setFormError(getErrorMessage(error));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={t.patients.changeStatusTitle}
      description={t.patients.changeStatusSubtitle}
      preventClose={isSubmitting}
    >
      <div className="mb-4 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-700 dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-300">
        <span className="font-semibold">{patient.full_name}</span>{' '}
        <span className="text-slate-500 dark:text-slate-400">
          (<bdi dir="ltr" className="font-mono">{patient.patient_id}</bdi>)
        </span>
      </div>

      <RateLimitBanner
        secondsRemaining={cooldown.secondsRemaining}
        className="mb-4"
      />
      {formError && (
        <Alert variant="error" className="mb-4">
          {formError}
        </Alert>
      )}

      <form onSubmit={(e) => void handleSubmit(e)} className="space-y-4" noValidate>
        <div className="space-y-1.5">
          <label
            htmlFor="change-patient-status-select"
            className="block text-sm font-medium text-slate-800 dark:text-slate-200"
          >
            {t.patients.newStatusLabel}
            <span className="ms-0.5 text-red-600 dark:text-red-400" aria-hidden="true">
              *
            </span>
          </label>
          <select
            id="change-patient-status-select"
            value={status}
            onChange={(e) => {
              setStatus(e.target.value as PatientAdmissionStatus);
              setFieldErrors((prev) => {
                const next = { ...prev };
                delete next.status;
                delete next.transfer_destination;
                return next;
              });
            }}
            className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
          >
            <option value="admitted">{t.patients.statusAdmitted}</option>
            <option value="transferred">{t.patients.statusTransferred}</option>
            <option value="discharged">{t.patients.statusDischarged}</option>
          </select>
          {fieldErrors.status && (
            <p className="text-xs font-medium text-red-700 dark:text-red-400" role="alert">
              {fieldErrors.status}
            </p>
          )}
        </div>

        {status === 'transferred' && (
          <FormField
            label={t.patients.transferDestinationLabel}
            value={transferDestination}
            onChange={(e) => {
              setTransferDestination(e.target.value);
              if (fieldErrors.transfer_destination) {
                setFieldErrors((prev) => {
                  const next = { ...prev };
                  delete next.transfer_destination;
                  return next;
                });
              }
            }}
            placeholder={t.patients.transferDestinationPlaceholder}
            maxLength={255}
            required
            error={fieldErrors.transfer_destination}
          />
        )}

        <FormField
          label={t.patients.effectiveAtLabel}
          type="datetime-local"
          value={effectiveAt}
          onChange={(e) => setEffectiveAt(e.target.value)}
          error={fieldErrors.effective_at}
        />

        <div className="space-y-1.5">
          <label
            htmlFor="change-patient-status-note"
            className="block text-sm font-medium text-slate-800 dark:text-slate-200"
          >
            {t.patients.statusNoteLabel}
          </label>
          <textarea
            id="change-patient-status-note"
            rows={3}
            maxLength={500}
            value={statusNote}
            onChange={(e) => setStatusNote(e.target.value)}
            placeholder={t.patients.statusNotePlaceholder}
            className="block w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:placeholder:text-slate-500"
          />
          {fieldErrors.status_note && (
            <p className="text-xs font-medium text-red-700 dark:text-red-400" role="alert">
              {fieldErrors.status_note}
            </p>
          )}
        </div>

        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <Button
            type="button"
            variant="secondary"
            onClick={onClose}
            disabled={isSubmitting}
          >
            {t.app.cancel}
          </Button>
          <Button
            type="submit"
            isLoading={isSubmitting}
            loadingText={t.patients.changingStatusSubmit}
            disabled={cooldown.isLocked}
          >
            {t.patients.changeStatusSubmit}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
