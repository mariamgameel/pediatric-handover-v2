import { useEffect, useState, type FormEvent } from 'react';
import * as adminPatientsApi from '@/api/adminPatients';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import type { Patient } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { useI18n } from '@/i18n/I18nContext';

export interface DeletePatientModalProps {
  patient: Patient | null;
  onClose: () => void;
  onDeleted: (patient: Patient) => void;
}

export function DeletePatientModal({
  patient,
  onClose,
  onDeleted,
}: DeletePatientModalProps) {
  const { t, formatMessage } = useI18n();
  const [typedId, setTypedId] = useState('');
  const [isDeleting, setIsDeleting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  useEffect(() => {
    if (patient) {
      setTypedId('');
      setErrorMessage(null);
      cooldown.resetCooldown();
    }
  }, [patient, cooldown.resetCooldown]);

  const matchesId = Boolean(patient && typedId.trim() === patient.patient_id);

  const handleConfirm = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!patient || !matchesId) return;

    setErrorMessage(null);
    setIsDeleting(true);

    try {
      await adminPatientsApi.deletePatient(patient.patient_id);
      onDeleted(patient);
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
      }
      setErrorMessage(getErrorMessage(error));
    } finally {
      setIsDeleting(false);
    }
  };

  return (
    <Modal
      open={Boolean(patient)}
      onClose={onClose}
      title={t.admin.patients.deleteModalTitle}
      description={
        patient
          ? formatMessage(t.admin.patients.deleteConfirmDescription, {
              name: patient.full_name,
              patientId: patient.patient_id,
            })
          : undefined
      }
      preventClose={isDeleting}
    >
      <form onSubmit={(e) => void handleConfirm(e)} className="space-y-4">
        <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
        {errorMessage && <Alert variant="error">{errorMessage}</Alert>}

        {patient && (
          <FormField
            label={formatMessage(t.admin.patients.deleteConfirmTypeLabel, {
              patientId: patient.patient_id,
            })}
            dir="ltr"
            value={typedId}
            onChange={(e) => setTypedId(e.target.value)}
            placeholder={t.admin.patients.deleteConfirmPlaceholder}
            autoComplete="off"
            className="font-mono"
            disabled={isDeleting}
          />
        )}

        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <Button
            type="button"
            variant="secondary"
            onClick={onClose}
            disabled={isDeleting}
          >
            {t.app.cancel}
          </Button>
          <Button
            type="submit"
            variant="danger"
            isLoading={isDeleting}
            loadingText={t.admin.patients.deletingAction}
            disabled={!matchesId || cooldown.isLocked}
          >
            {t.admin.patients.deleteConfirmAction}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
