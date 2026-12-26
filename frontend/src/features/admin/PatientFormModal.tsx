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
import type { Gender, Patient, PatientAdmissionStatus } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { getCurrentDictionary, useI18n } from '@/i18n/I18nContext';
import {
  getHospitalTodayIsoDate,
  localDateTimeInputToIso,
} from '@/lib/datetime';
import {
  dateOfBirthSchema,
  fullNameSchema,
  patientIdSchema,
} from '@/lib/validation';

const createPatientFormSchema = z
  .object({
    patient_id: patientIdSchema,
    full_name: fullNameSchema,
    date_of_birth: dateOfBirthSchema,
    gender: z.enum(['male', 'female']),
    status: z.enum(['admitted', 'transferred', 'discharged']).optional(),
    admitted_at: z.string().optional(),
    transfer_destination: z.string().max(255).optional(),
    status_note: z.string().max(500).optional(),
  })
  .refine(
    (data) =>
      data.status !== 'transferred' ||
      Boolean(data.transfer_destination?.trim()),
    {
      error: () =>
        getCurrentDictionary().validation.transferDestinationRequired,
      path: ['transfer_destination'],
    },
  );

const editPatientFormSchema = z.object({
  patient_id: z.string(),
  full_name: fullNameSchema,
  date_of_birth: dateOfBirthSchema,
  gender: z.enum(['male', 'female']),
  status: z.enum(['admitted', 'transferred', 'discharged']).optional(),
  admitted_at: z.string().optional(),
  transfer_destination: z.string().optional(),
  status_note: z.string().optional(),
});

type PatientFormValues = z.infer<typeof createPatientFormSchema>;

export interface PatientFormModalProps {
  open: boolean;
  editingPatient: Patient | null;
  onClose: () => void;
  onSaved: (patient: Patient, mode: 'create' | 'edit') => void;
  createPatientFn?: typeof adminPatientsApi.createPatient;
}

export function PatientFormModal({
  open,
  editingPatient,
  onClose,
  onSaved,
  createPatientFn = adminPatientsApi.createPatient,
}: PatientFormModalProps) {
  const { t } = useI18n();
  const isEdit = Boolean(editingPatient);
  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();
  const maxDate = getHospitalTodayIsoDate();

  const {
    register,
    handleSubmit,
    watch,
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
      status: editingPatient?.status ?? 'admitted',
      admitted_at: '',
      transfer_destination: '',
      status_note: '',
    },
  });

  const watchedStatus = watch('status') ?? 'admitted';

  useEffect(() => {
    if (open) {
      setFormError(null);
      cooldown.resetCooldown();
      reset({
        patient_id: editingPatient?.patient_id ?? '',
        full_name: editingPatient?.full_name ?? '',
        date_of_birth: editingPatient?.date_of_birth ?? '',
        gender: editingPatient?.gender ?? 'male',
        status: editingPatient?.status ?? 'admitted',
        admitted_at: '',
        transfer_destination: '',
        status_note: '',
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
        const admittedAtIso = values.admitted_at?.trim()
          ? localDateTimeInputToIso(values.admitted_at.trim())
          : null;
        const statusValue = (values.status ?? 'admitted') as PatientAdmissionStatus;
        const response = await createPatientFn({
          patient_id: values.patient_id.trim(),
          full_name: values.full_name.trim(),
          date_of_birth: values.date_of_birth,
          gender: values.gender as Gender,
          ...(statusValue !== 'admitted' ? { status: statusValue } : {}),
          ...(admittedAtIso ? { admitted_at: admittedAtIso } : {}),
          ...(values.transfer_destination?.trim()
            ? { transfer_destination: values.transfer_destination.trim() }
            : {}),
          ...(values.status_note?.trim()
            ? { status_note: values.status_note.trim() }
            : {}),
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
            'status',
            'admitted_at',
            'transfer_destination',
            'status_note',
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
          ? t.admin.patients.editModalTitle
          : t.admin.patients.createModalTitle
      }
      preventClose={isSubmitting}
    >
      <div className="space-y-4">
        <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
        {formError && <Alert variant="error">{formError}</Alert>}

        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
          <FormField
            label={t.admin.patients.patientIdLabel}
            placeholder={t.admin.patients.patientIdPlaceholder}
            hint={
              isEdit
                ? t.admin.patients.patientIdImmutableNote
                : t.admin.patients.patientIdHint
            }
            dir="ltr"
            readOnly={isEdit}
            disabled={isEdit}
            required={!isEdit}
            autoComplete="off"
            className="font-mono"
            error={errors.patient_id?.message}
            {...register('patient_id')}
          />

          <FormField
            label={t.admin.patients.fullNameLabel}
            placeholder={t.admin.patients.fullNamePlaceholder}
            required
            error={errors.full_name?.message}
            {...register('full_name')}
          />

          <FormField
            label={t.admin.patients.dobLabel}
            type="date"
            min="1900-01-01"
            max={maxDate}
            hint={t.admin.patients.dobHint}
            required
            error={errors.date_of_birth?.message}
            {...register('date_of_birth')}
          />

          <div className="space-y-1.5">
            <label
              htmlFor="admin-patient-gender"
              className="block text-sm font-medium text-slate-800 dark:text-slate-200"
            >
              {t.admin.patients.genderLabel}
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
              <option value="male">{t.patients.genderMale}</option>
              <option value="female">{t.patients.genderFemale}</option>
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

          {!isEdit && (
            <div className="space-y-3 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 dark:border-slate-800 dark:bg-slate-800/40">
              <div className="space-y-1.5">
                <label
                  htmlFor="admin-patient-initial-status"
                  className="block text-sm font-medium text-slate-800 dark:text-slate-200"
                >
                  {t.admin.patients.initialStatusLabel}
                </label>
                <select
                  id="admin-patient-initial-status"
                  className="block min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
                  {...register('status')}
                >
                  <option value="admitted">{t.patients.statusAdmitted}</option>
                  <option value="transferred">
                    {t.patients.statusTransferred}
                  </option>
                  <option value="discharged">
                    {t.patients.statusDischarged}
                  </option>
                </select>
              </div>

              <FormField
                label={t.admin.patients.initialAdmittedAtLabel}
                type="datetime-local"
                error={errors.admitted_at?.message}
                {...register('admitted_at')}
              />

              {watchedStatus === 'transferred' && (
                <FormField
                  label={t.patients.transferDestinationLabel}
                  placeholder={t.patients.transferDestinationPlaceholder}
                  required
                  error={errors.transfer_destination?.message}
                  {...register('transfer_destination')}
                />
              )}

              <FormField
                label={t.patients.statusNoteLabel}
                placeholder={t.patients.statusNotePlaceholder}
                error={errors.status_note?.message}
                {...register('status_note')}
              />
            </div>
          )}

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
              loadingText={
                isEdit
                  ? t.admin.patients.editingSubmit
                  : t.admin.patients.creatingSubmit
              }
              disabled={cooldown.isLocked}
            >
              {isEdit
                ? t.admin.patients.editSubmit
                : t.admin.patients.createSubmit}
            </Button>
          </div>
        </form>
      </div>
    </Modal>
  );
}
