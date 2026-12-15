import { useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import * as adminPatientsApi from '@/api/adminPatients';
import {
  applyServerValidationErrors,
  getErrorMessage,
  isApiClientError,
} from '@/api/errors';
import type { Gender, Patient } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { en } from '@/i18n/en';
import { getHospitalTodayIsoDate } from '@/lib/datetime';
import {
  dateOfBirthSchema,
  fullNameSchema,
  patientIdSchema,
} from '@/lib/validation';

const createPatientFormSchema = z.object({
  patient_id: patientIdSchema,
  full_name: fullNameSchema,
  date_of_birth: dateOfBirthSchema,
  gender: z.enum(['male', 'female']),
});

const editPatientFormSchema = z.object({
  patient_id: z.string(),
  full_name: fullNameSchema,
  date_of_birth: dateOfBirthSchema,
  gender: z.enum(['male', 'female']),
});

type PatientFormValues = z.infer<typeof createPatientFormSchema>;

export interface PatientFormModalProps {
  open: boolean;
  editingPatient: Patient | null;
  onClose: () => void;
  onSaved: (patient: Patient, mode: 'create' | 'edit') => void;
}

export function PatientFormModal({
  open,
  editingPatient,
  onClose,
  onSaved,
}: PatientFormModalProps) {
  const isEdit = Boolean(editingPatient);
  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();
  const maxDate = getHospitalTodayIsoDate();

  const {
    register,
    handleSubmit,
    reset,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<PatientFormValues>({
    resolver: zodResolver(
      isEdit ? editPatientFormSchema : createPatientFormSchema,
    ),
    defaultValues: {
      patient_id: editingPatient?.patient_id ?? '',
      full_name: editingPatient?.full_name ?? '',
      date_of_birth: editingPatient?.date_of_birth ?? '',
      gender: editingPatient?.gender ?? 'male',
    },
  });

  useEffect(() => {
    if (open) {
      setFormError(null);
      cooldown.resetCooldown();
      reset({
        patient_id: editingPatient?.patient_id ?? '',
        full_name: editingPatient?.full_name ?? '',
        date_of_birth: editingPatient?.date_of_birth ?? '',
        gender: editingPatient?.gender ?? 'male',
      });
    }
  }, [open, editingPatient, reset, cooldown.resetCooldown]);

  const onSubmit = async (values: PatientFormValues) => {
    setFormError(null);

    try {
      if (isEdit && editingPatient) {
        // patient_id is immutable and must NEVER be sent in PUT body
        const response = await adminPatientsApi.updatePatient(
          editingPatient.patient_id,
          {
            full_name: values.full_name.trim(),
            date_of_birth: values.date_of_birth,
            gender: values.gender as Gender,
          },
        );
        onSaved(response.data.patient, 'edit');
      } else {
        const response = await adminPatientsApi.createPatient({
          patient_id: values.patient_id.trim(),
          full_name: values.full_name.trim(),
          date_of_birth: values.date_of_birth,
          gender: values.gender as Gender,
        });
        onSaved(response.data.patient, 'create');
      }
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, [
            'patient_id',
            'full_name',
            'date_of_birth',
            'gender',
          ]);
          if (mapped) return;
        }
      }
      setFormError(getErrorMessage(error));
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={
        isEdit
          ? en.admin.patients.editModalTitle
          : en.admin.patients.createModalTitle
      }
      preventClose={isSubmitting}
    >
      <div className="space-y-4">
        <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
        {formError && <Alert variant="error">{formError}</Alert>}

        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
          <FormField
            label={en.admin.patients.patientIdLabel}
            placeholder={en.admin.patients.patientIdPlaceholder}
            hint={
              isEdit
                ? en.admin.patients.patientIdImmutableNote
                : en.admin.patients.patientIdHint
            }
            readOnly={isEdit}
            disabled={isEdit}
            required={!isEdit}
            autoComplete="off"
            className="font-mono"
            error={errors.patient_id?.message}
            {...register('patient_id')}
          />

          <FormField
            label={en.admin.patients.fullNameLabel}
            placeholder={en.admin.patients.fullNamePlaceholder}
            required
            error={errors.full_name?.message}
            {...register('full_name')}
          />

          <FormField
            label={en.admin.patients.dobLabel}
            type="date"
            min="1900-01-01"
            max={maxDate}
            hint={en.admin.patients.dobHint}
            required
            error={errors.date_of_birth?.message}
            {...register('date_of_birth')}
          />

          <div className="space-y-1.5">
            <label
              htmlFor="admin-patient-gender"
              className="block text-sm font-medium text-slate-800 dark:text-slate-200"
            >
              {en.admin.patients.genderLabel}
              <span className="ms-1 text-red-600 dark:text-red-400" aria-hidden="true">
                *
              </span>
            </label>
            <select
              id="admin-patient-gender"
              aria-invalid={errors.gender ? 'true' : 'false'}
              className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:focus:border-clinical-400"
              {...register('gender')}
            >
              <option value="male">{en.patients.genderMale}</option>
              <option value="female">{en.patients.genderFemale}</option>
            </select>
            {errors.gender?.message && (
              <p
                role="alert"
                className="text-xs font-medium text-red-600 dark:text-red-400"
              >
                {errors.gender.message}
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
              {en.app.cancel}
            </Button>
            <Button
              type="submit"
              isLoading={isSubmitting}
              loadingText={
                isEdit
                  ? en.admin.patients.editingSubmit
                  : en.admin.patients.creatingSubmit
              }
              disabled={cooldown.isLocked}
            >
              {isEdit
                ? en.admin.patients.editSubmit
                : en.admin.patients.createSubmit}
            </Button>
          </div>
        </form>
      </div>
    </Modal>
  );
}
